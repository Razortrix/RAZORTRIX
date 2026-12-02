<?php

declare(strict_types=1);

namespace MedCare\Tests;

use ConnectionFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * database/ConnectionFactory.php without a database server.
 *
 * Every failure here happens before PDO reaches the trainee database: config
 * checks run first, and the one connection attempt targets a closed local port.
 * The credentials used are fake values, never the ones in .env.
 */
#[Group('database')]
#[Group('security')]
final class ConnectionFactoryTest extends TestCase
{
    private const ENV_KEYS = ['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_NAME_MIGRATED'];

    /** @var array<string,string|false> */
    private array $savedEnv = [];

    private string|false $savedErrorLog = false;

    private string $errorLogFile = '';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/database/ConnectionFactory.php';
    }

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = getenv($key);
        }

        $this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'cf_test_');

        ConnectionFactory::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }

        if ($this->savedErrorLog !== false) {
            ini_set('error_log', $this->savedErrorLog);
        }
        @unlink($this->errorLogFile);

        ConnectionFactory::reset();
    }

    #[Test]
    public function unknownTargetIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ConnectionFactory::create('production');
    }

    #[Test]
    public function rootAccountIsRefusedBeforeConnecting(): void
    {
        $this->setFakeEnv(['DB_USER' => 'root']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('root account must not be used');

        ConnectionFactory::create(ConnectionFactory::TARGET_MIGRATED);
    }

    #[Test]
    public function rootCheckIsCaseInsensitive(): void
    {
        $this->setFakeEnv(['DB_USER' => 'ROOT']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('root account must not be used');

        ConnectionFactory::create(ConnectionFactory::TARGET_MIGRATED);
    }

    #[Test]
    public function missingHostIsReportedAsConfigurationError(): void
    {
        $this->setFakeEnv(['DB_HOST' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('configuration missing');

        ConnectionFactory::create(ConnectionFactory::TARGET_MIGRATED);
    }

    #[Test]
    public function failedConnectionDoesNotLeakCredentialsOrHost(): void
    {
        // Port 1 on loopback is closed: PDO fails at once with SQLSTATE 2002.
        $this->setFakeEnv(['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']);

        $result = ConnectionFactory::testConnection(ConnectionFactory::TARGET_MIGRATED);

        self::assertFalse($result['ok']);
        self::assertNotNull($result['error']);
        self::assertStringContainsString('SQLSTATE', $result['error']);

        $logged = (string) file_get_contents($this->errorLogFile);
        self::assertStringContainsString('[DB ERROR]', $logged);

        foreach ([$result['error'], $logged] as $text) {
            self::assertStringNotContainsString('fake_user', $text);
            self::assertStringNotContainsString('Fake#Pass', $text);
            self::assertStringNotContainsString('127.0.0.1', $text);
            self::assertStringNotContainsString('mysql:host', $text);
        }
    }

    #[Test]
    public function testConnectionReportsErrorsInsteadOfThrowing(): void
    {
        $result = ConnectionFactory::testConnection('no-such-target');

        self::assertFalse($result['ok']);
        self::assertSame('no-such-target', $result['target']);
        self::assertStringContainsString('Unknown database target', (string) $result['error']);
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function envValues(): iterable
    {
        yield 'double-quoted keeps #'     => ['"Trainee99#Med"', 'Trainee99#Med'];
        yield 'single-quoted keeps #'     => ["'abc#def'", 'abc#def'];
        yield 'unquoted inline comment'   => ['value # comment', 'value'];
        yield 'unquoted # without space'  => ['abc#def', 'abc#def'];
        yield 'escaped quote in double'   => ['"say \\"hi\\""', 'say "hi"'];
        yield 'empty quoted'              => ['""', ''];
        yield 'plain'                     => ['3306', '3306'];
    }

    #[Test]
    #[DataProvider('envValues')]
    public function envValuesAreParsedLikeDotenv(string $raw, string $expected): void
    {
        $parse = new ReflectionMethod(ConnectionFactory::class, 'parseEnvValue');

        self::assertSame($expected, $parse->invoke(null, $raw));
    }

    /**
     * Fake, non-routable settings so no test can reach the trainee database.
     *
     * @param array<string,string> $overrides
     */
    private function setFakeEnv(array $overrides): void
    {
        $env = $overrides + [
            'DB_HOST'          => '127.0.0.1',
            'DB_PORT'          => '1',
            'DB_USER'          => 'fake_user',
            'DB_PASS'          => 'Fake#Pass',
            'DB_NAME'          => 'fake_legacy',
            'DB_NAME_MIGRATED' => 'fake_php8',
        ];

        foreach ($env as $key => $value) {
            putenv($key . '=' . $value);
        }

        // PHPUnit redirects error_log before each test method, after setUp(),
        // so the factory's [DB ERROR] lines are captured here instead.
        $this->savedErrorLog = ini_get('error_log');
        ini_set('error_log', $this->errorLogFile);
    }
}
