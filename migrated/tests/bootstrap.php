<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap.
 *
 * 1. Loads migrated/.env into the process environment (variables already set in
 *    the real environment, e.g. by CI, take precedence).
 * 2. Points DB_NAME at the PHP 8 target database BEFORE config/config.php defines
 *    the DB_* constants:  TEST_DB_NAME (isolated DB)  >  DB_NAME_MIGRATED (medcare_php8_XX).
 *    The legacy database (medcare_legacy_XX) is never used by the test suite.
 */

$projectRoot = dirname(__DIR__);

(static function (string $envFile): void {
    if (!is_readable($envFile)) {
        return;
    }

    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = array_map('trim', explode('=', $line, 2));

        $quote = $value[0] ?? '';
        if (strlen($value) >= 2 && ($quote === '"' || $quote === "'") && $value[-1] === $quote) {
            $value = substr($value, 1, -1);
        }

        if (getenv($key) !== false) {
            continue; // real environment wins
        }

        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
    }
})($projectRoot . '/.env');

$testDbName = getenv('TEST_DB_NAME') ?: (getenv('DB_NAME_MIGRATED') ?: '');
if ($testDbName !== '') {
    putenv('DB_NAME=' . $testDbName);
    $_ENV['DB_NAME'] = $testDbName;
}

if (is_file($projectRoot . '/vendor/autoload.php')) {
    require_once $projectRoot . '/vendor/autoload.php';
}
