<?php

declare(strict_types=1);

/**
 * MedCare CRM - PDO Connection Factory (PHP 8.3)
 *
 * Builds PDO connections with the same settings as config/db.php, reading
 * credentials from migrated/.env (or the real process environment, which
 * always wins over the file).
 *
 * Supports both trainee databases:
 *   ConnectionFactory::TARGET_LEGACY   -> DB_NAME           (medcare_legacy_XX)
 *   ConnectionFactory::TARGET_MIGRATED -> DB_NAME_MIGRATED  (medcare_php8_XX)
 *
 * Connection test from the CLI:
 *   php database/ConnectionFactory.php            # tests both databases
 *   php database/ConnectionFactory.php migrated   # tests one database
 *
 * Errors are reported WITHOUT the driver message, DSN, user or password, so
 * credentials and host details never reach logs or the console.
 */
final class ConnectionFactory
{
    public const TARGET_LEGACY   = 'legacy';
    public const TARGET_MIGRATED = 'migrated';

    private const DB_NAME_KEYS = [
        self::TARGET_LEGACY   => 'DB_NAME',
        self::TARGET_MIGRATED => 'DB_NAME_MIGRATED',
    ];

    private const CONNECT_TIMEOUT_SECONDS = 5;

    /** @var array<string,PDO> */
    private static array $connections = [];

    private static bool $envLoaded = false;

    private function __construct()
    {
    }

    /**
     * Return a shared PDO connection for the given target, creating it on first use.
     *
     * @throws InvalidArgumentException for an unknown target.
     * @throws RuntimeException         when configuration is missing or the connection fails.
     */
    public static function create(string $target = self::TARGET_MIGRATED): PDO
    {
        if (isset(self::$connections[$target])) {
            return self::$connections[$target];
        }

        if (!isset(self::DB_NAME_KEYS[$target])) {
            throw new InvalidArgumentException(sprintf('Unknown database target "%s".', $target));
        }

        self::loadEnv();

        $host = self::env('DB_HOST');
        $port = self::env('DB_PORT');
        $name = self::env(self::DB_NAME_KEYS[$target]);
        $user = self::env('DB_USER');
        $pass = self::env('DB_PASS', trim: false);

        // Legacy mysql_connect() accepted "host:port" in DB_HOST; PDO does not.
        if ($port === '' && substr_count($host, ':') === 1) {
            [$host, $port] = explode(':', $host, 2);
        }

        if ($host === '' || $name === '' || $user === '') {
            error_log(sprintf(
                '[DB ERROR] Connection failed (%s): DB_HOST / %s / DB_USER not configured',
                $target,
                self::DB_NAME_KEYS[$target]
            ));
            throw new RuntimeException('Database connection failed: configuration missing.');
        }

        // Project rule: trainees never connect as root.
        if (strtolower($user) === 'root') {
            throw new RuntimeException('Database connection refused: the root account must not be used.');
        }

        $dsn = 'mysql:host=' . $host;
        if ($port !== '') {
            $dsn .= ';port=' . (int) $port;
        }
        $dsn .= ';dbname=' . $name . ';charset=utf8mb4';

        $options = [
            PDO::ATTR_ERRMODE                  => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE       => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES         => false,
            PDO::ATTR_STRINGIFY_FETCHES        => true,
            PDO::ATTR_TIMEOUT                  => self::CONNECT_TIMEOUT_SECONDS,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS   => false,
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
            // Same session mode as config/db.php (legacy '0000-00-00' dates).
            $pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
        } catch (PDOException $e) {
            // Log only SQLSTATE / driver code: the driver message can contain
            // user@host. The exception is not chained to avoid leaking it.
            $driverCode = (string) ($e->errorInfo[1] ?? 'n/a');
            error_log(sprintf(
                '[DB ERROR] Connection failed (%s): SQLSTATE %s (driver code %s)',
                $target,
                (string) $e->getCode(),
                $driverCode
            ));
            throw new RuntimeException(sprintf(
                'Database connection failed (%s): SQLSTATE %s, driver code %s.',
                $target,
                (string) $e->getCode(),
                $driverCode
            ));
        }

        return self::$connections[$target] = $pdo;
    }

    /**
     * Connect to the target and run a trivial query.
     *
     * @return array{target:string, ok:bool, database:?string, server_version:?string, elapsed_ms:float, error:?string}
     */
    public static function testConnection(string $target = self::TARGET_MIGRATED): array
    {
        $start = hrtime(true);
        $result = [
            'target'         => $target,
            'ok'             => false,
            'database'       => null,
            'server_version' => null,
            'elapsed_ms'     => 0.0,
            'error'          => null,
        ];

        try {
            $pdo = self::create($target);
            $stmt = $pdo->prepare('SELECT 1 AS ok, DATABASE() AS db, VERSION() AS version');
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

            $result['ok']             = ($row['ok'] ?? null) === '1';
            $result['database']       = $row['db'] ?? null;
            $result['server_version'] = $row['version'] ?? null;
        } catch (PDOException $e) {
            $result['error'] = sprintf(
                'Query failed: SQLSTATE %s (driver code %s).',
                (string) $e->getCode(),
                (string) ($e->errorInfo[1] ?? 'n/a')
            );
        } catch (RuntimeException | InvalidArgumentException $e) {
            $result['error'] = $e->getMessage();
        }

        $result['elapsed_ms'] = round((hrtime(true) - $start) / 1e6, 1);

        return $result;
    }

    /**
     * Drop cached connections (useful in tests).
     */
    public static function reset(): void
    {
        self::$connections = [];
    }

    /**
     * Load KEY=VALUE pairs from migrated/.env into the environment.
     * Variables already set in the real environment are never overwritten.
     */
    private static function loadEnv(?string $path = null): void
    {
        if (self::$envLoaded) {
            return;
        }
        self::$envLoaded = true;

        $path ??= dirname(__DIR__) . '/.env';
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }

            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }

            $key = trim(substr($line, 0, $eq));
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
                continue;
            }

            $value = self::parseEnvValue(trim(substr($line, $eq + 1)));

            if (getenv($key) !== false) {
                continue; // Real environment wins.
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    /**
     * Strip matching quotes; for unquoted values drop an inline " #comment".
     * '#' inside quotes is kept (e.g. passwords such as "Abc#123").
     */
    private static function parseEnvValue(string $raw): string
    {
        $quote = $raw[0] ?? '';

        if ($quote === "'") {
            $end = strpos($raw, "'", 1);
            if ($end !== false) {
                return substr($raw, 1, $end - 1);
            }
        } elseif ($quote === '"') {
            // Find the closing quote, skipping backslash escapes (\" \\ \n).
            $value = '';
            for ($i = 1, $len = strlen($raw); $i < $len; $i++) {
                $char = $raw[$i];
                if ($char === '"') {
                    return $value;
                }
                if ($char === '\\' && $i + 1 < $len) {
                    $next   = $raw[++$i];
                    $value .= match ($next) {
                        'n'     => "\n",
                        '"', '\\' => $next,
                        default => '\\' . $next,
                    };
                    continue;
                }
                $value .= $char;
            }
            // No closing quote: fall through and treat the value as unquoted.
        }

        $hash = strpos($raw, ' #');
        return $hash === false ? $raw : rtrim(substr($raw, 0, $hash));
    }

    private static function env(string $key, bool $trim = true): string
    {
        $value = getenv($key);
        if ($value === false) {
            $value = (string) ($_ENV[$key] ?? '');
        }

        return $trim ? trim($value) : $value;
    }
}

/*
 * CLI entry point: only runs when this file is executed directly,
 * never when it is require'd by the application.
 */
if (PHP_SAPI === 'cli'
    && isset($argv[0])
    && realpath($argv[0]) === __FILE__
) {
    $targets = isset($argv[1])
        ? [$argv[1]]
        : [ConnectionFactory::TARGET_LEGACY, ConnectionFactory::TARGET_MIGRATED];

    $exitCode = 0;
    foreach ($targets as $target) {
        $r = ConnectionFactory::testConnection($target);

        if ($r['ok']) {
            printf(
                "[OK]   %-8s database=%s server=%s (%.1f ms)\n",
                $r['target'],
                (string) $r['database'],
                (string) $r['server_version'],
                $r['elapsed_ms']
            );
        } else {
            $exitCode = 1;
            fprintf(
                STDERR,
                "[FAIL] %-8s %s (%.1f ms)\n",
                $r['target'],
                (string) $r['error'],
                $r['elapsed_ms']
            );
        }
    }

    exit($exitCode);
}
