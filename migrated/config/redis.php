<?php

declare(strict_types=1);

/**
 * MedCare CRM - Redis cache configuration (read by classes/RedisCache.php).
 *
 * Returns an array; it defines no constants or functions, so it can be loaded
 * any number of times. Every value comes from the environment (migrated/.env
 * locally, docker-compose.yml in Docker), never from this file:
 *
 *   REDIS_ENABLED          1 / 0                  (default 0: caching off)
 *   REDIS_SCHEME           tcp | tls              (default tcp)
 *   REDIS_HOST             (default 127.0.0.1)
 *   REDIS_PORT             (default 6379)
 *   REDIS_USERNAME         ACL user, optional (Redis 6+)
 *   REDIS_PASSWORD         optional, but set it: cached rows hold patient names
 *   REDIS_DB               database index         (default 0)
 *   REDIS_PREFIX           key prefix             (default "medcare:")
 *   REDIS_CONNECT_TIMEOUT  seconds                (default 0.5)
 *   REDIS_RW_TIMEOUT       seconds                (default 1.0)
 *   REDIS_TTL_PATIENTS     seconds, 0 = no cache  (default 60)
 *   REDIS_TTL_INVOICES     seconds, 0 = no cache  (default 60)
 *
 * The cache fails open: if Redis is off, missing or down, every call reads the
 * database exactly as before. Timeouts are short so a Redis outage cannot
 * stall a page.
 *
 * PII: cached values are tenant-scoped query results (patient names, MRN,
 * phone, email, invoice totals). Keys hold a SHA-256 hash of the query, never
 * the search keyword. national_id is never cached (PatientManager does not
 * cache getPatientById()). Keep the TTLs short and Redis password-protected.
 */

$env = static function (string $key, string $default = ''): string {
    $value = getenv($key);

    return $value === false || trim($value) === '' ? $default : trim($value);
};

return [
    'enabled' => filter_var($env('REDIS_ENABLED', '0'), FILTER_VALIDATE_BOOL),

    // Predis connection parameters. Empty optional values are dropped by RedisCache.
    'connection' => [
        'scheme'             => $env('REDIS_SCHEME', 'tcp'),
        'host'               => $env('REDIS_HOST', '127.0.0.1'),
        'port'               => (int) $env('REDIS_PORT', '6379'),
        'username'           => $env('REDIS_USERNAME'),
        'password'           => $env('REDIS_PASSWORD'),
        'database'           => (int) $env('REDIS_DB', '0'),
        'timeout'            => (float) $env('REDIS_CONNECT_TIMEOUT', '0.5'),
        'read_write_timeout' => (float) $env('REDIS_RW_TIMEOUT', '1.0'),
    ],

    'prefix' => $env('REDIS_PREFIX', 'medcare:'),

    // Seconds a cached result lives, per cache scope. 0 disables that scope.
    'ttl' => [
        'patients' => max(0, (int) $env('REDIS_TTL_PATIENTS', '60')),
        'invoices' => max(0, (int) $env('REDIS_TTL_INVOICES', '60')),
    ],
];
