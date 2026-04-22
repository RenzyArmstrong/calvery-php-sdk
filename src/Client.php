<?php

declare(strict_types=1);

namespace Calvery;

/**
 * Calvery Vault PHP SDK client.
 *
 *     $client = new \Calvery\Client(getenv('CVSM_TOKEN'), 'acme-corp');
 *     $dbUrl = $client->get('DATABASE_URL');
 *     $all = $client->getAll();
 *     $client->inject(false);  // populate $_ENV + putenv()
 */
final class Client
{
    public const VERSION = '0.1.0';
    private const DEFAULT_BASE_URL    = 'https://api.calvery.xyz';
    private const DEFAULT_ENVIRONMENT = 'production';
    private const DEFAULT_CACHE_TTL   = 30;
    private const DEFAULT_MAX_RETRIES = 3;
    private const DEFAULT_TIMEOUT     = 10;

    private string $token;
    private string $teamInput;
    private string $baseUrl;
    private string $defaultEnv;
    private int    $cacheTtl;
    private int    $maxRetries;
    private int    $timeout;

    private ?string $resolvedTeamId = null;
    /** @var array<string,array{data:array<string,string>,expires:int}> */
    private array $cache = [];

    /**
     * @param array{
     *   base_url?: string,
     *   environment?: string,
     *   cache_ttl?: int,
     *   max_retries?: int,
     *   timeout?: int,
     * } $options
     */
    public function __construct(string $token, string $team, array $options = [])
    {
        if ($token === '') {
            throw new Exception\ConfigError('token wajib diisi');
        }
        if ($team === '') {
            throw new Exception\ConfigError('team wajib (slug atau UUID)');
        }
        $this->token      = $token;
        $this->teamInput  = $team;
        $this->baseUrl    = rtrim($options['base_url']    ?? self::DEFAULT_BASE_URL, '/');
        $this->defaultEnv = $options['environment']       ?? self::DEFAULT_ENVIRONMENT;
        $this->cacheTtl   = (int)($options['cache_ttl']   ?? self::DEFAULT_CACHE_TTL);
        $this->maxRetries = (int)($options['max_retries'] ?? self::DEFAULT_MAX_RETRIES);
        $this->timeout    = (int)($options['timeout']     ?? self::DEFAULT_TIMEOUT);
    }

    /** Get satu secret by name. */
    public function get(string $name, ?string $environment = null): string
    {
        $env = $environment ?? $this->defaultEnv;
        $all = $this->getAll($env);
        if (!array_key_exists($name, $all)) {
            throw new Exception\NotFound(
                sprintf('secret "%s" tidak ditemukan di environment "%s"', $name, $env)
            );
        }
        return $all[$name];
    }

    /**
     * Get semua secret sebagai array [name => value].
     *
     * @return array<string,string>
     */
    public function getAll(?string $environment = null): array
    {
        $env = $environment ?? $this->defaultEnv;
        if ($this->cacheTtl > 0 && isset($this->cache[$env]) && $this->cache[$env]['expires'] > time()) {
            return $this->cache[$env]['data'];
        }
        $teamId = $this->resolveTeamId();
        $query  = http_build_query(['format' => 'json', 'environment' => $env]);
        $url    = sprintf('%s/api/v1/teams/%s/secrets/export?%s', $this->baseUrl, $teamId, $query);

        $raw = $this->doWithRetry('GET', $url);
        /** @var array<string,string>|null $data */
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new Exception\DecodeError('response tidak valid JSON');
        }
        if ($this->cacheTtl > 0) {
            $this->cache[$env] = ['data' => $data, 'expires' => time() + $this->cacheTtl];
        }
        return $data;
    }

    /**
     * Populate $_ENV + putenv() untuk semua secret.
     * Return array nama yang ter-inject.
     *
     * @return list<string>
     */
    public function inject(bool $overwrite = false, ?string $environment = null): array
    {
        $secrets  = $this->getAll($environment);
        $injected = [];
        foreach ($secrets as $k => $v) {
            if (!$overwrite && (isset($_ENV[$k]) || getenv($k) !== false)) {
                continue;
            }
            $_ENV[$k] = $v;
            putenv(sprintf('%s=%s', $k, $v));
            $injected[] = $k;
        }
        return $injected;
    }

    public function clearCache(): void
    {
        $this->cache = [];
    }

    // ── Internal ────────────────────────────────────

    private function resolveTeamId(): string
    {
        if ($this->resolvedTeamId !== null) {
            return $this->resolvedTeamId;
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $this->teamInput) === 1) {
            return $this->resolvedTeamId = $this->teamInput;
        }
        $raw = $this->doWithRetry('GET', $this->baseUrl . '/api/v1/teams');
        /** @var array{teams?:list<array{id:string,slug:string}>}|null $body */
        $body = json_decode($raw, true);
        if (!is_array($body) || !isset($body['teams']) || !is_array($body['teams'])) {
            throw new Exception\DecodeError('gagal decode list teams');
        }
        foreach ($body['teams'] as $t) {
            if (($t['slug'] ?? '') === $this->teamInput) {
                return $this->resolvedTeamId = (string)$t['id'];
            }
        }
        throw new Exception\NotFound(
            sprintf('team dengan slug "%s" tidak ditemukan di akun ini', $this->teamInput)
        );
    }

    private function doWithRetry(string $method, string $url): string
    {
        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $this->timeout,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $this->token,
                    'User-Agent: calvery-php/' . self::VERSION,
                    'Accept: application/json',
                ],
            ]);
            $body   = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err    = curl_error($ch);
            curl_close($ch);

            if ($body === false) {
                if ($attempt < $this->maxRetries) {
                    usleep($this->backoffMicros($attempt));
                    continue;
                }
                throw new Exception\NetworkError(
                    sprintf('gagal konek ke %s: %s', $this->baseUrl, $err)
                );
            }
            if ($status === 401 || $status === 403) {
                throw new Exception\AuthError($this->readErrorMsg((string)$body, $status));
            }
            if ($status >= 500 && $attempt < $this->maxRetries) {
                usleep($this->backoffMicros($attempt));
                continue;
            }
            if ($status >= 400) {
                throw new Exception\ServerError(
                    sprintf('HTTP %d: %s', $status, $this->readErrorMsg((string)$body, $status)),
                    $status
                );
            }
            return (string)$body;
        }
        throw new Exception\NetworkError('unreachable');
    }

    private function backoffMicros(int $attempt): int
    {
        $baseMs = min(100 * (1 << $attempt), 2000);
        return ($baseMs + random_int(0, 99)) * 1000;
    }

    private function readErrorMsg(string $body, int $status): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])) {
            return $decoded['error'];
        }
        return 'HTTP ' . $status;
    }
}
