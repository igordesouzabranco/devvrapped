<?php
declare(strict_types=1);

/**
 * Cliente da API GraphQL do GitHub usando cURL puro (sem framework).
 *
 * Por que GraphQL: na versão REST, cada repositório custava pelo menos 2
 * requisições sequenciais (commits + linguagens), mais uma por página extra
 * de commits. Aqui vários repositórios viajam na MESMA requisição, usando
 * aliases (r0, r1, r2...), e cada uma traz linguagens + commits de uma vez.
 *
 * Por que curl_multi: os lotes não dependem uns dos outros, então até
 * MAX_CONCURRENT deles rodam ao mesmo tempo em vez de em fila.
 *
 * Fluxo de requisições:
 *   1) user(login)  → id do usuário + repositórios públicos (ordenados por push,
 *                     então paramos de paginar ao chegar nos repositórios de anos
 *                     anteriores). Sequencial: o resto depende deste resultado.
 *   2) lotes de BATCH_SIZE repositórios → linguagens + commits do ano (em paralelo)
 *   3) rodadas de acompanhamento só para repositórios com mais de 100 commits
 *
 * Toda requisição passa por requestMany(), que centraliza o envio, a nova
 * tentativa em falha momentânea, a decodificação do JSON e o tratamento de
 * erros (401, rate limit, 5xx).
 *
 * O GraphQL do GitHub exige token em toda chamada (diferente do REST).
 *
 * Log de tempo: com a variável de ambiente DEVVRAPPED_LOG_TIMING=1, cada
 * requisição e o total são gravados com error_log() (na Vercel, aparecem nos
 * logs da função). Se "soma das requisições" for bem maior que "total", o
 * paralelismo está funcionando.
 */
final class GitHubClient
{
    private const ENDPOINT = 'https://api.github.com/graphql';
    private const BATCH_SIZE = 8;
    private const MAX_CONCURRENT = 4;
    private const MAX_REQUESTS = 100;

    private string $token;
    private string $endpoint;
    private bool $logTimings;
    private int $requestCount = 0;

    /** @var callable(array<int|string, string>): array<int|string, array{0: int, 1: array<string, string>, 2: string, 3?: float}> */
    private $transport;

    /**
     * Repositórios que o GitHub não deixou ler (bloqueados, removidos, etc.).
     * Em vez de derrubar o Wrapped inteiro, pulamos o repositório e avisamos.
     *
     * @var list<string>
     */
    private array $skippedRepositories = [];

    /** @var list<float> duração (s) de cada requisição, só preenchido com o log ligado */
    private array $durations = [];

    /**
     * @param (callable(array<int|string, string>): array<int|string, array{0: int, 1: array<string, string>, 2: string, 3?: float}>)|null $transport
     *        Recebe os corpos JSON (chave => corpo) e devolve, com as MESMAS chaves,
     *        [status, headers, body, segundos?]. Existe para permitir testes sem
     *        rede; em produção fica nulo e usa curl_multi.
     * @param string|null $endpoint  só para testes (servidor local); em produção usa o GitHub
     * @param bool|null $logTimings  nulo = liga se DEVVRAPPED_LOG_TIMING=1
     */
    public function __construct(
        string $token,
        ?callable $transport = null,
        ?string $endpoint = null,
        ?bool $logTimings = null,
    ) {
        // Quebras de linha no token permitiriam injetar headers extras na requisição.
        $this->token = trim((string) preg_replace('/[\r\n]+/', '', $token));
        $this->endpoint = $endpoint ?? self::ENDPOINT;
        $this->logTimings = $logTimings ?? (getenv('DEVVRAPPED_LOG_TIMING') === '1');
        $this->transport = $transport ?? $this->curlMultiTransport(...);
    }

    /**
     * Busca tudo: repositórios → (linguagens + commits do ano) em lotes paralelos.
     *
     * Só entram repositórios em que o usuário fez commits no ano pedido.
     * O contrato de retorno é o mesmo da versão REST, então o Statistics
     * e o result.php continuam iguais.
     *
     * @return array{
     *     username: string,
     *     year: int,
     *     repositories: list<array{name: string, owner: string, url: string, stars: int, pushed_at: string}>,
     *     languages: array<string, int>,
     *     commits: list<array{repository: string, email: string, date: string}>,
     *     skipped: list<string>
     * }
     * @throws GitHubApiException
     */
    public function collect(string $username, int $year): array
    {
        $startedAt = microtime(true);
        $this->skippedRepositories = [];
        $this->durations = [];

        if ($this->token === '') {
            throw new GitHubApiException(
                'O GITHUB_TOKEN não está configurado. A API GraphQL do GitHub exige token.',
                401,
            );
        }

        $since = sprintf('%04d-01-01T00:00:00Z', $year);
        $until = sprintf('%04d-12-31T23:59:59Z', $year);

        // 1) Usuário + repositórios com push no ano.
        [$userId, $candidates] = $this->getUserAndRepositories($username, $since);

        // 2) Linguagens + commits, vários repositórios por requisição, lotes em paralelo.
        [$commits, $languagesByRepo] = $this->getRepositoryData($candidates, $userId, $since, $until);

        // 3) Só repositórios com pelo menos um commit no ano contam.
        $withCommits = array_flip(array_column($commits, 'repository'));
        $repositories = array_values(array_filter(
            $candidates,
            static fn (array $repo): bool => isset($withCommits[$repo['name']]),
        ));

        $totals = [];
        foreach ($repositories as $repo) {
            foreach ($languagesByRepo[$repo['name']] ?? [] as $language => $bytes) {
                $totals[$language] = ($totals[$language] ?? 0) + $bytes;
            }
        }
        arsort($totals);

        if ($this->logTimings) {
            error_log(sprintf(
                '[devvrapped] total=%.2fs requisicoes=%d soma_das_requisicoes=%.2fs repos_candidatos=%d',
                microtime(true) - $startedAt,
                count($this->durations),
                array_sum($this->durations),
                count($candidates),
            ));
        }

        return [
            'username' => $username,
            'year' => $year,
            'repositories' => $repositories,
            'languages' => $totals,
            'commits' => $commits,
            'skipped' => array_values(array_unique($this->skippedRepositories)),
        ];
    }

    /**
     * Descobre o id do usuário e lista seus repositórios públicos (sem forks)
     * com push a partir de $since.
     *
     * Os repositórios vêm ordenados por data de push (mais recente primeiro):
     * ao encontrar o primeiro anterior a $since, todo o resto também é, então
     * paramos de paginar. `privacy: PUBLIC` garante que repositórios privados
     * do dono do token nunca apareçam no Wrapped de outra pessoa.
     *
     * @return array{0: string, 1: list<array{name: string, owner: string, url: string, stars: int, pushed_at: string}>}
     * @throws GitHubApiException
     */
    private function getUserAndRepositories(string $username, string $since): array
    {
        $query = <<<'GRAPHQL'
        query ($login: String!, $after: String) {
          user(login: $login) {
            id
            repositories(
              first: 100
              after: $after
              privacy: PUBLIC
              isFork: false
              ownerAffiliations: OWNER
              orderBy: {field: PUSHED_AT, direction: DESC}
            ) {
              nodes {
                name
                url
                stargazerCount
                pushedAt
                owner { login }
              }
              pageInfo { hasNextPage endCursor }
            }
          }
        }
        GRAPHQL;

        $userId = '';
        $repositories = [];
        $cursor = null;

        do {
            $data = $this->request($query, ['login' => $username, 'after' => $cursor], ['NOT_FOUND'], 'user');
            $user = $data['user'] ?? null;

            if (!is_array($user)) {
                throw new GitHubApiException(
                    'Usuário do GitHub não encontrado: @' . $username . '. Confira a URL digitada.',
                    404,
                );
            }

            $userId = (string) ($user['id'] ?? '');
            $connection = is_array($user['repositories'] ?? null) ? $user['repositories'] : [];
            $reachedOlder = false;

            foreach ($connection['nodes'] ?? [] as $node) {
                $pushedAt = (string) ($node['pushedAt'] ?? '');

                // Repositório vazio/recém-criado pode vir sem push: ignora e segue.
                if ($pushedAt === '') {
                    continue;
                }

                // Ordenado por push desc: daqui para baixo, tudo é anterior ao ano.
                if ($pushedAt < $since) {
                    $reachedOlder = true;
                    break;
                }

                $repositories[] = [
                    'name' => (string) ($node['name'] ?? ''),
                    'owner' => (string) ($node['owner']['login'] ?? $username),
                    'url' => (string) ($node['url'] ?? ''),
                    'stars' => (int) ($node['stargazerCount'] ?? 0),
                    'pushed_at' => $pushedAt,
                ];
            }

            $pageInfo = is_array($connection['pageInfo'] ?? null) ? $connection['pageInfo'] : [];
            $hasNext = ($pageInfo['hasNextPage'] ?? false) === true;
            $cursor = $hasNext ? (string) ($pageInfo['endCursor'] ?? '') : null;
        } while (!$reachedOlder && $cursor !== null && $cursor !== '');

        if ($userId === '') {
            throw new GitHubApiException('Resposta inesperada vinda do GitHub.');
        }

        return [$userId, $repositories];
    }

    /**
     * Busca linguagens e commits do ano dos repositórios, em lotes paralelos.
     *
     * Rodada 1: todos os repositórios, BATCH_SIZE por requisição, todos os lotes
     * ao mesmo tempo (até MAX_CONCURRENT). Rodadas seguintes: só repositórios que
     * ainda têm mais páginas de commits (mesma ideia, de novo em paralelo).
     *
     * @param list<array{name: string, owner: string, url: string, stars: int, pushed_at: string}> $repositories
     * @return array{0: list<array{repository: string, email: string, date: string}>, 1: array<string, array<string, int>>}
     * @throws GitHubApiException
     */
    private function getRepositoryData(array $repositories, string $userId, string $since, string $until): array
    {
        $commits = [];
        $languagesByRepo = [];

        // Repositórios que ainda precisam de uma requisição: [repo, cursor de commits ou null].
        /** @var list<array{0: array{name: string, owner: string, url: string, stars: int, pushed_at: string}, 1: ?string}> $pending */
        $pending = array_map(static fn (array $repo): array => [$repo, null], $repositories);

        while ($pending !== []) {
            $batches = array_chunk($pending, self::BATCH_SIZE);
            $pending = [];

            $calls = [];
            foreach ($batches as $batch) {
                $calls[] = [
                    'label' => 'lote(' . count($batch) . ' repos)',
                    'query' => $this->buildBatchQuery($batch),
                    'variables' => $this->buildBatchVariables($batch, $userId, $since, $until),
                ];
            }

            // NOT_FOUND/FORBIDDEN/UNAVAILABLE = repositório que o GitHub não deixou ler:
            // o campo vem null e pulamos só ele. Qualquer outro erro derruba a consulta,
            // para um timeout momentâneo não parecer "repositório bloqueado".
            $responses = $this->requestMany($calls, ['NOT_FOUND', 'FORBIDDEN', 'UNAVAILABLE']);

            foreach ($batches as $batchIndex => $batch) {
                $data = $responses[$batchIndex];

                foreach ($batch as $index => [$repo, $cursor]) {
                    $node = $data['r' . $index] ?? null;

                    // null = o GitHub não deixou ler este repositório (bloqueado/removido).
                    if (!is_array($node)) {
                        $this->skippedRepositories[] = $repo['name'];
                        continue;
                    }

                    // Linguagens só vêm na primeira passagem do repositório.
                    if ($cursor === null) {
                        $languagesByRepo[$repo['name']] = $this->readLanguages($node);
                    }

                    // Repositório vazio não tem branch padrão: sem commits, segue.
                    $history = $node['defaultBranchRef']['target']['history'] ?? null;
                    if (!is_array($history)) {
                        continue;
                    }

                    foreach ($history['nodes'] ?? [] as $item) {
                        $commits[] = [
                            'repository' => $repo['name'],
                            'email' => (string) ($item['author']['email'] ?? ''),
                            'date' => (string) ($item['author']['date'] ?? ''),
                        ];
                    }

                    $pageInfo = is_array($history['pageInfo'] ?? null) ? $history['pageInfo'] : [];
                    $endCursor = (string) ($pageInfo['endCursor'] ?? '');

                    if (($pageInfo['hasNextPage'] ?? false) === true && $endCursor !== '') {
                        $pending[] = [$repo, $endCursor];
                    }
                }
            }
        }

        return [$commits, $languagesByRepo];
    }

    /**
     * Monta a query com um alias por repositório (r0, r1, ...).
     * Os valores entram por variáveis ($o0, $n0, $c0...), nunca concatenados
     * no texto da query.
     *
     * @param list<array{0: array{name: string, owner: string, url: string, stars: int, pushed_at: string}, 1: ?string}> $batch
     */
    private function buildBatchQuery(array $batch): string
    {
        $declarations = ['$authorId: ID!', '$since: GitTimestamp!', '$until: GitTimestamp!'];
        $fields = [];

        foreach ($batch as $index => [, $cursor]) {
            $declarations[] = '$o' . $index . ': String!';
            $declarations[] = '$n' . $index . ': String!';
            $declarations[] = '$c' . $index . ': String';

            // Linguagens só na primeira passagem do repositório (sem cursor).
            $languages = $cursor === null
                ? 'languages(first: 100, orderBy: {field: SIZE, direction: DESC}) { edges { size node { name } } }'
                : '';

            $fields[] = <<<GRAPHQL
              r{$index}: repository(owner: \$o{$index}, name: \$n{$index}) {
                {$languages}
                defaultBranchRef {
                  target {
                    ... on Commit {
                      history(
                        first: 100
                        after: \$c{$index}
                        since: \$since
                        until: \$until
                        author: {id: \$authorId}
                      ) {
                        nodes { author { email date } }
                        pageInfo { hasNextPage endCursor }
                      }
                    }
                  }
                }
              }
            GRAPHQL;
        }

        return 'query (' . implode(', ', $declarations) . ") {\n" . implode("\n", $fields) . "\n}";
    }

    /**
     * @param list<array{0: array{name: string, owner: string, url: string, stars: int, pushed_at: string}, 1: ?string}> $batch
     * @return array<string, string|null>
     */
    private function buildBatchVariables(array $batch, string $userId, string $since, string $until): array
    {
        $variables = ['authorId' => $userId, 'since' => $since, 'until' => $until];

        foreach ($batch as $index => [$repo, $cursor]) {
            $variables['o' . $index] = $repo['owner'];
            $variables['n' . $index] = $repo['name'];
            $variables['c' . $index] = $cursor;
        }

        return $variables;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, int> linguagem => bytes
     */
    private function readLanguages(array $node): array
    {
        $bytes = [];

        foreach ($node['languages']['edges'] ?? [] as $edge) {
            $name = (string) ($edge['node']['name'] ?? '');
            if ($name !== '') {
                $bytes[$name] = (int) ($edge['size'] ?? 0);
            }
        }

        return $bytes;
    }

    /**
     * Executa UMA query GraphQL e devolve o campo `data`.
     *
     * @param array<string, mixed> $variables
     * @param list<string> $tolerated tipos de erro GraphQL que não derrubam a consulta
     * @return array<string, mixed>
     * @throws GitHubApiException
     */
    private function request(string $query, array $variables, array $tolerated, string $label): array
    {
        return $this->requestMany(
            [['label' => $label, 'query' => $query, 'variables' => $variables]],
            $tolerated,
        )[0];
    }

    /**
     * Executa várias queries GraphQL AO MESMO TEMPO e devolve o `data` de cada
     * uma, na mesma ordem em que foram pedidas.
     *
     * @param list<array{label: string, query: string, variables: array<string, mixed>}> $calls
     * @param list<string> $tolerated tipos de erro GraphQL que não derrubam a consulta
     *        (o campo afetado vem null e o chamador decide o que fazer)
     * @return list<array<string, mixed>>
     * @throws GitHubApiException
     */
    private function requestMany(array $calls, array $tolerated): array
    {
        if ($this->requestCount + count($calls) > self::MAX_REQUESTS) {
            throw new GitHubApiException(
                'Esse perfil exigiu muitas requisições. Tente novamente mais tarde.',
            );
        }

        $payloads = [];
        foreach ($calls as $index => $call) {
            $payloads[$index] = json_encode(
                ['query' => $call['query'], 'variables' => $call['variables']],
                JSON_THROW_ON_ERROR,
            );
        }

        $this->requestCount += count($calls);
        $responses = ($this->transport)($payloads);

        // Uma nova tentativa para falha momentânea do GitHub (502/503/504), só nas que falharam.
        $retry = [];
        foreach ($payloads as $index => $payload) {
            if (in_array($responses[$index][0], [502, 503, 504], true)) {
                $retry[$index] = $payload;
            }
        }

        if ($retry !== []) {
            $this->requestCount += count($retry);
            foreach (($this->transport)($retry) as $index => $response) {
                $responses[$index] = $response;
            }
        }

        $results = [];
        foreach ($calls as $index => $call) {
            [$status, $headers, $body] = $responses[$index];

            if ($this->logTimings) {
                $seconds = (float) ($responses[$index][3] ?? 0.0);
                $this->durations[] = $seconds;
                error_log(sprintf('[devvrapped] %s status=%d %.2fs', $call['label'], $status, $seconds));
            }

            if ($status < 200 || $status >= 300) {
                $this->raiseHttpError($status, $headers, $body);
            }

            $results[$index] = $this->parseData($body, $status, $tolerated);
        }

        return $results;
    }

    /**
     * Decodifica a resposta GraphQL e devolve `data`, tratando os erros do corpo.
     *
     * @param list<string> $tolerated
     * @return array<string, mixed>
     * @throws GitHubApiException
     */
    private function parseData(string $body, int $status, array $tolerated): array
    {
        $decoded = $this->decodeJson($body);
        $errors = is_array($decoded['errors'] ?? null) ? $decoded['errors'] : [];

        foreach ($errors as $error) {
            if (($error['type'] ?? '') === 'RATE_LIMITED') {
                throw new GitHubApiException(
                    'O GitHub limitou as requisições da API (limite atingido). Aguarde alguns minutos e tente de novo.',
                    429,
                    true,
                );
            }
        }

        $data = $decoded['data'] ?? null;

        // Erro de tipo não tolerado (ou `data` nulo) é falha de verdade.
        $fatal = array_filter(
            $errors,
            static fn (mixed $error): bool => !in_array($error['type'] ?? '', $tolerated, true),
        );

        if (!is_array($data) || $fatal !== []) {
            $first = $fatal !== [] ? reset($fatal) : ($errors[0] ?? []);
            $message = is_string($first['message'] ?? null) ? $first['message'] : 'sem detalhes';

            throw new GitHubApiException('A API do GitHub recusou a consulta: ' . $message, $status);
        }

        return $data;
    }

    /**
     * Transporte padrão: vários POSTs ao mesmo tempo com curl_multi.
     *
     * Janela deslizante: no máximo MAX_CONCURRENT requisições abertas; assim que
     * uma termina, a próxima da fila começa (sem esperar o grupo inteiro).
     *
     * @param array<int|string, string> $payloads chave => corpo JSON
     * @return array<int|string, array{0: int, 1: array<string, string>, 2: string, 3: float}>
     *         mesmas chaves: [status, headers, body, segundos]
     * @throws GitHubApiException
     */
    private function curlMultiTransport(array $payloads): array
    {
        $multi = curl_multi_init();
        $queue = array_keys($payloads);
        $handles = [];
        $headers = [];
        $results = [];

        $start = function (int|string $key) use (&$handles, &$headers, $multi, $payloads): void {
            $headers[$key] = [];

            $handle = curl_init();
            curl_setopt_array($handle, [
                CURLOPT_URL => $this->endpoint,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payloads[$key],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTPHEADER => $this->defaultHeaders(),
                CURLOPT_HEADERFUNCTION => static function (CurlHandle $curl, string $line) use (&$headers, $key): int {
                    $length = strlen($line);
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $headers[$key][strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return $length;
                },
            ]);

            curl_multi_add_handle($multi, $handle);
            $handles[$key] = $handle;
        };

        try {
            while ($queue !== [] && count($handles) < self::MAX_CONCURRENT) {
                $start(array_shift($queue));
            }

            while ($handles !== []) {
                curl_multi_exec($multi, $running);
                $added = false;

                while (($info = curl_multi_info_read($multi)) !== false) {
                    $finished = $info['handle'];
                    $key = array_search($finished, $handles, true);

                    if ($key === false) {
                        continue;
                    }

                    if ($info['result'] !== CURLE_OK) {
                        throw new GitHubApiException('Falha ao conectar no GitHub: ' . curl_error($finished));
                    }

                    $results[$key] = [
                        (int) curl_getinfo($finished, CURLINFO_RESPONSE_CODE),
                        $headers[$key],
                        (string) curl_multi_getcontent($finished),
                        (float) curl_getinfo($finished, CURLINFO_TOTAL_TIME),
                    ];

                    curl_multi_remove_handle($multi, $finished);
                    unset($handles[$key]);

                    if ($queue !== []) {
                        $start(array_shift($queue));
                        $added = true;
                    }
                }

                // Handle novo precisa de um curl_multi_exec antes de esperar no select().
                if ($added) {
                    continue;
                }

                if ($handles !== [] && curl_multi_select($multi, 1.0) === -1) {
                    usleep(1000);
                }
            }
        } finally {
            foreach ($handles as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    private function defaultHeaders(): array
    {
        return [
            // A API do GitHub recusa requisições sem User-Agent.
            'User-Agent: Devvrapped',
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->token,
        ];
    }

    /**
     * Converte erro HTTP em exceção com mensagem amigável.
     *
     * @param array<string, string> $headers
     * @return never
     * @throws GitHubApiException
     */
    private function raiseHttpError(int $status, array $headers, string $body): never
    {
        $remaining = (int) ($headers['x-ratelimit-remaining'] ?? '1');
        $rateLimited = $status === 429
            || ($status === 403 && $remaining === 0)
            || stripos($body, 'rate limit') !== false;

        if ($rateLimited) {
            $resetAt = (int) ($headers['x-ratelimit-reset'] ?? 0);
            $message = 'O GitHub limitou as requisições da API (limite atingido). '
                . 'Aguarde alguns minutos e tente de novo.';

            if ($resetAt > 0) {
                $message .= ' O limite volta às ' . date('H:i', $resetAt) . '.';
            }

            throw new GitHubApiException($message, $status, true);
        }

        if ($status === 401) {
            throw new GitHubApiException(
                'O token do GitHub em config.php é inválido ou foi revogado.',
                401,
            );
        }

        if ($status >= 500) {
            throw new GitHubApiException(
                'O GitHub está instável no momento (erro ' . $status . '). Tente novamente em instantes.',
                $status,
            );
        }

        $apiMessage = $this->readApiMessage($body);

        throw new GitHubApiException(
            'A API do GitHub recusou a requisição (' . $status . ')'
            . ($apiMessage !== '' ? ': ' . $apiMessage : '.'),
            $status,
        );
    }

    /**
     * @return array<int|string, mixed>
     * @throws GitHubApiException
     */
    private function decodeJson(string $body): array
    {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new GitHubApiException('Resposta inválida vinda do GitHub.');
        }

        if (!is_array($data)) {
            throw new GitHubApiException('Resposta inesperada vinda do GitHub.');
        }

        return $data;
    }

    private function readApiMessage(string $body): string
    {
        $data = json_decode($body, true);

        if (is_array($data) && isset($data['message']) && is_string($data['message'])) {
            return $data['message'];
        }

        return '';
    }
}
