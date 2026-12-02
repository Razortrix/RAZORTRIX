<?php

declare(strict_types=1);

/**
 * MedCare CRM - Pre-launch test gate (PHP 8.3)
 *
 * Runs before the application goes live and exits non-zero if anything fails,
 * so the launch command chained after it (`composer start`, or the php83-target
 * container in docker-compose.yml) never starts on a broken build.
 *
 *   php tests/tests.php          # or: composer prelaunch
 *
 * Steps, in order (the gate stops at the first failing step):
 *   1. Runtime       - PHP version and ext-* requirements read from composer.json.
 *   2. Dependencies  - vendor/ installed with dev dependencies (PHPUnit).
 *   3. Database      - database/ConnectionFactory.php reaches the PHP 8 target
 *                      database (DB_NAME_MIGRATED, medcare_php8_XX). Never the
 *                      legacy database, never the root account (CLAUDE.md).
 *   4. Unit          - tests/BaselineInvoiceHelperTest.php: invoice totals
 *                      unchanged by the migration (MED-103 baseline).
 *   5. Integration   - tests/PatientSearchRegressionTest.php: tenant isolation
 *                      and status filter in patient search (MED-101). Every test
 *                      runs in a transaction that is rolled back.
 *
 * PHPUnit runs with --fail-on-skipped / --fail-on-risky / --fail-on-warning: a
 * test that is skipped (for example because the database is unreachable) does
 * NOT count as passing. Going live without the multi-tenant isolation checks
 * (docs/architecture.md, "Critical Compliance & Security Boundaries") is not
 * allowed.
 *
 * Output never contains the DB host, user, password or DSN: ConnectionFactory
 * reports only SQLSTATE / driver codes, and the patient search tests compare
 * MRN lists only, so no patient PII is printed.
 *
 * Exit codes: 0 = all checks passed, safe to launch; 1 = a check failed.
 */

if (PHP_SAPI !== 'cli') {
    // tests/ is outside the public/ document root; refuse anyway if exposed.
    http_response_code(404);
    exit(1);
}

final class PrelaunchGate
{
    /** Tests that must pass before go-live, run in this order. */
    private const TEST_FILES = [
        'Unit: invoice totals baseline (MED-103)'                => 'tests/BaselineInvoiceHelperTest.php',
        'Integration: patient search tenant isolation (MED-101)' => 'tests/PatientSearchRegressionTest.php',
    ];

    private const PHPUNIT_FLAGS = [
        '--fail-on-skipped',
        '--fail-on-risky',
        '--fail-on-warning',
        '--fail-on-incomplete',
        '--do-not-cache-result',
    ];

    private readonly string $root;

    private int $step = 0;

    public function __construct()
    {
        $this->root = dirname(__DIR__);
    }

    public function run(): int
    {
        $this->line(sprintf('%s pre-launch test gate', $this->appName()));
        $this->line(str_repeat('=', 60));

        $ok = $this->checkRuntime()
            && $this->checkDependencies()
            && $this->checkDatabase();

        if ($ok) {
            foreach (self::TEST_FILES as $label => $file) {
                if (!$this->runPhpUnit($label, $file)) {
                    $ok = false;
                    break;
                }
            }
        }

        $this->line(str_repeat('=', 60));
        if ($ok) {
            $this->line('[PASS] All pre-launch checks passed: the application may go live.');
            return 0;
        }

        $this->error('[FAIL] Pre-launch checks failed: the application must NOT go live.');
        return 1;
    }

    // ------------------------------------------------------------------
    // Step 1: runtime matches composer.json "require"
    // ------------------------------------------------------------------

    private function checkRuntime(): bool
    {
        $this->step('Runtime (composer.json "require")');

        $composer = $this->readComposerJson();
        if ($composer === null) {
            return $this->fail('composer.json is missing or is not valid JSON.');
        }

        $require = (array) ($composer['require'] ?? []);
        $ok = true;

        $constraint = (string) ($require['php'] ?? '^8.3');
        if (!$this->satisfiesCaret(PHP_VERSION, $constraint)) {
            $ok = $this->fail(sprintf('PHP %s does not satisfy "%s".', PHP_VERSION, $constraint));
        } else {
            $this->info(sprintf('PHP %s satisfies "%s".', PHP_VERSION, $constraint));
        }

        $missing = [];
        foreach (array_keys($require) as $package) {
            if (str_starts_with((string) $package, 'ext-')) {
                $extension = substr((string) $package, 4);
                if (!extension_loaded($extension)) {
                    $missing[] = $extension;
                }
            }
        }

        if ($missing !== []) {
            $ok = $this->fail('Missing PHP extensions: ' . implode(', ', $missing) . '.');
        } else {
            $this->info('All required PHP extensions are loaded.');
        }

        return $ok;
    }

    // ------------------------------------------------------------------
    // Step 2: PHPUnit installed (composer "require-dev")
    // ------------------------------------------------------------------

    private function checkDependencies(): bool
    {
        $this->step('Dependencies (composer "require-dev")');

        foreach (['vendor/autoload.php', 'vendor/bin/phpunit', 'phpunit.xml.dist', 'tests/bootstrap.php'] as $path) {
            if (!is_file($this->root . '/' . $path)) {
                return $this->fail(sprintf('%s not found: run "composer install" (with dev dependencies).', $path));
            }
        }

        foreach (self::TEST_FILES as $file) {
            if (!is_file($this->root . '/' . $file)) {
                return $this->fail(sprintf('%s not found.', $file));
            }
        }

        $this->info('PHPUnit, configuration and test files are present.');

        return true;
    }

    // ------------------------------------------------------------------
    // Step 3: target database reachable through ConnectionFactory
    // ------------------------------------------------------------------

    private function checkDatabase(): bool
    {
        $this->step('Database (ConnectionFactory, PHP 8 target)');

        require_once $this->root . '/database/ConnectionFactory.php';

        $result = ConnectionFactory::testConnection(ConnectionFactory::TARGET_MIGRATED);
        ConnectionFactory::reset();

        // ConnectionFactory has loaded .env by now, so DB_NAME_MIGRATED is visible here.
        $configured = trim((string) getenv('DB_NAME_MIGRATED'));
        if (str_starts_with($configured, 'medcare_legacy_')) {
            return $this->fail('DB_NAME_MIGRATED points at a legacy database: the PHP 8.3 app must never use it.');
        }

        if (!$result['ok']) {
            return $this->fail(sprintf('%s (%.1f ms)', (string) $result['error'], $result['elapsed_ms']));
        }

        if ($result['database'] !== $configured) {
            return $this->fail(sprintf('Connected to "%s" instead of DB_NAME_MIGRATED.', (string) $result['database']));
        }

        $this->info(sprintf(
            'Connected to %s (server %s, %.1f ms).',
            (string) $result['database'],
            (string) $result['server_version'],
            $result['elapsed_ms']
        ));

        return true;
    }

    // ------------------------------------------------------------------
    // Steps 4-5: PHPUnit test files
    // ------------------------------------------------------------------

    private function runPhpUnit(string $label, string $file): bool
    {
        $this->step($label);

        // Same PHP binary as this gate (the PHP 8.3 runtime checked above),
        // command passed as an array so no shell is involved.
        $command = [
            PHP_BINARY,
            $this->root . '/vendor/bin/phpunit',
            '--configuration',
            $this->root . '/phpunit.xml.dist',
            ...self::PHPUNIT_FLAGS,
            $this->root . '/' . $file,
        ];

        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $this->root);
        if (!is_resource($process)) {
            return $this->fail('Could not start PHPUnit.');
        }

        fclose($pipes[0]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            return $this->fail(sprintf('%s failed (PHPUnit exit code %d).', $file, $exitCode));
        }

        $this->info(sprintf('%s passed.', $file));

        return true;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function readComposerJson(): ?array
    {
        $json = @file_get_contents($this->root . '/composer.json');
        if ($json === false) {
            return null;
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Composer caret constraint, e.g. "^8.3" means >= 8.3.0 and < 9.0.0.
     * Alternatives ("^8.3 || ^9.0") pass if any one of them is satisfied.
     */
    private function satisfiesCaret(string $version, string $constraint): bool
    {
        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [] as $part) {
            if (preg_match('/^\^(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $part, $m) !== 1) {
                continue;
            }

            $min = sprintf('%d.%d.%d', $m[1], $m[2] ?? 0, $m[3] ?? 0);
            $max = sprintf('%d.0.0', (int) $m[1] + 1);

            if (version_compare($version, $min, '>=') && version_compare($version, $max, '<')) {
                return true;
            }
        }

        return false;
    }

    private function appName(): string
    {
        $composer = $this->readComposerJson();

        return (string) ($composer['name'] ?? 'MedCare CRM');
    }

    private function step(string $title): void
    {
        $this->line('');
        $this->line(sprintf('[%d] %s', ++$this->step, $title));
    }

    private function info(string $message): void
    {
        $this->line('    [OK]   ' . $message);
    }

    private function fail(string $message): bool
    {
        $this->error('    [FAIL] ' . $message);

        return false;
    }

    private function line(string $message): void
    {
        fwrite(STDOUT, $message . PHP_EOL);
    }

    private function error(string $message): void
    {
        fwrite(STDERR, $message . PHP_EOL);
    }
}

exit((new PrelaunchGate())->run());
