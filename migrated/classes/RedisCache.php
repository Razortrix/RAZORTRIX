<?php

declare(strict_types=1);

/**
 * Tenant-scoped, fail-open Redis cache for query results (predis/predis).
 *
 * - Keys: {prefix}t{tenant}:{scope}:v{version}:{sha256 of the query}. The tenant
 *   id is part of every key, so one tenant can never read another's entry, and
 *   no search keyword (possible PII) appears in a key name.
 * - Invalidation: invalidateTenant() increments the tenant's version counter for
 *   the scope; entries of older versions are never read again and expire by TTL.
 *   No KEYS / SCAN needed.
 * - Values are JSON (never unserialize(), so a tampered entry cannot inject
 *   objects). A failed query is never cached.
 * - Fail open: with caching disabled, predis missing, or Redis unreachable, the
 *   loader runs and the database result is returned unchanged. After the first
 *   Redis error the cache is off for the rest of the request, so a Redis outage
 *   costs one timeout per request, not one per query. The log line names the
 *   exception class only (its message can contain the host).
 *
 * Configuration: config/redis.php.
 */

final class RedisCache
{
    private static ?self $shared = null;

    /**
     * @param array<string, int> $ttl seconds per scope; a missing or 0 TTL disables that scope
     */
    private function __construct(
        private ?\Predis\ClientInterface $client,
        private readonly array $ttl
    ) {
    }

    /**
     * The process-wide cache built from config/redis.php. Does not connect:
     * predis connects on the first command.
     */
    public static function fromConfig(): self
    {
        if (self::$shared === null) {
            /** @var array{enabled: bool, connection: array<string, mixed>, prefix: string, ttl: array<string, int>} $config */
            $config       = require __DIR__ . '/../config/redis.php';
            self::$shared = new self(self::createClient($config), $config['ttl']);
        }

        return self::$shared;
    }

    /** A cache that always runs the loader (for callers and tests that want no Redis). */
    public static function disabled(): self
    {
        return new self(null, []);
    }

    /**
     * A cache over an existing client (tests use an in-memory fake).
     *
     * @param array<string, int> $ttl seconds per scope
     */
    public static function withClient(\Predis\ClientInterface $client, array $ttl): self
    {
        return new self($client, $ttl);
    }

    /**
     * Return the cached result for ($tenantId, $scope, $query), or run $loader and
     * cache what it returns. A null from $loader means "query failed": it is passed
     * through and not cached.
     *
     * @param string                  $query  Identifies the result within the scope (e.g. SQL +
     *                                        serialized params). Only its hash is stored.
     * @param callable(): (array|null) $loader
     * @return array<mixed>|null
     */
    public function rememberForTenant(int $tenantId, string $scope, string $query, callable $loader): ?array
    {
        $ttl = $this->ttl[$scope] ?? 0;
        if ($this->client === null || $ttl <= 0) {
            return $loader();
        }

        try {
            $key    = $this->entryKey($tenantId, $scope, $query);
            $cached = $this->client->get($key);
        } catch (Throwable $e) {
            $this->disable('read', $e);
            return $loader();
        }

        if (is_string($cached)) {
            $decoded = json_decode($cached, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            // Corrupt entry: fall through and overwrite it.
        }

        $value = $loader();
        if ($value === null || $this->client === null) {
            return $value;
        }

        // Invalid UTF-8 cannot be JSON-encoded: skip caching rather than store an altered value.
        $json = json_encode($value);
        if ($json === false) {
            return $value;
        }

        try {
            $this->client->setex($key, $ttl, $json);
        } catch (Throwable $e) {
            $this->disable('write', $e);
        }

        return $value;
    }

    /**
     * Drop every cached result of the tenant in this scope. Call it after the
     * write has COMMITTED: a reader between an earlier bump and the commit could
     * cache the old data under the new version.
     *
     * If Redis is down the bump is lost and old entries live until their TTL
     * (config/redis.php, 60 s by default).
     */
    public function invalidateTenant(int $tenantId, string $scope): void
    {
        if ($this->client === null) {
            return;
        }

        try {
            $this->client->incr(self::versionKey($tenantId, $scope));
        } catch (Throwable $e) {
            $this->disable('invalidate', $e);
        }
    }

    private function entryKey(int $tenantId, string $scope, string $query): string
    {
        $version = (int) ($this->client?->get(self::versionKey($tenantId, $scope)) ?? 0);

        return sprintf('t%d:%s:v%d:%s', $tenantId, $scope, $version, hash('sha256', $query));
    }

    private static function versionKey(int $tenantId, string $scope): string
    {
        return sprintf('t%d:%s:version', $tenantId, $scope);
    }

    private function disable(string $operation, Throwable $e): void
    {
        $this->client = null;
        error_log(sprintf(
            '[CACHE] Redis %s failed (%s); caching is off for the rest of this request.',
            $operation,
            $e::class
        ));
    }

    /**
     * @param array{enabled: bool, connection: array<string, mixed>, prefix: string} $config
     */
    private static function createClient(array $config): ?\Predis\ClientInterface
    {
        if (!$config['enabled']) {
            return null;
        }

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }

        if (!class_exists(\Predis\Client::class)) {
            error_log('[CACHE] REDIS_ENABLED is set but predis/predis is not installed (run composer install); caching is off.');
            return null;
        }

        // Drop empty optional values (username, password) instead of sending them.
        $parameters = array_filter(
            $config['connection'],
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );

        try {
            return new \Predis\Client($parameters, ['prefix' => $config['prefix']]);
        } catch (Throwable $e) {
            error_log(sprintf('[CACHE] Invalid Redis configuration (%s); caching is off.', $e::class));
            return null;
        }
    }
}
