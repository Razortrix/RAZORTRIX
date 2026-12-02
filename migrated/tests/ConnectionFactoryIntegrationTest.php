<?php

declare(strict_types=1);

namespace MedCare\Tests;

use ConnectionFactory;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * database/ConnectionFactory.php against the PHP 8 target database
 * (DB_NAME_MIGRATED from .env, or the real environment). Read-only: no writes.
 */
#[Group('database')]
#[Group('integration')]
final class ConnectionFactoryIntegrationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/database/ConnectionFactory.php';
    }

    protected function setUp(): void
    {
        if ((getenv('DB_NAME_MIGRATED') ?: '') === '') {
            self::markTestSkipped('DB_NAME_MIGRATED is not configured.');
        }

        ConnectionFactory::reset();
    }

    protected function tearDown(): void
    {
        ConnectionFactory::reset();
    }

    #[Test]
    public function migratedDatabaseIsReachable(): void
    {
        $result = ConnectionFactory::testConnection(ConnectionFactory::TARGET_MIGRATED);

        self::assertTrue($result['ok'], (string) $result['error']);
        self::assertNull($result['error']);
        self::assertSame(getenv('DB_NAME_MIGRATED'), $result['database']);
        self::assertNotEmpty($result['server_version']);
    }

    #[Test]
    public function connectionIsSharedAndMatchesDbPhpSettings(): void
    {
        $pdo = ConnectionFactory::create(ConnectionFactory::TARGET_MIGRATED);

        self::assertSame($pdo, ConnectionFactory::create(ConnectionFactory::TARGET_MIGRATED));
        self::assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        self::assertSame(PDO::FETCH_ASSOC, $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));
        self::assertFalse((bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));

        // Values come back as strings, like the legacy mysql_* functions.
        $row = $pdo->query('SELECT 1 AS one, @@SESSION.sql_mode AS mode')->fetch();
        self::assertSame('1', $row['one']);
        self::assertSame('NO_ENGINE_SUBSTITUTION', $row['mode']);
    }
}
