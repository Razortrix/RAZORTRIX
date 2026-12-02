<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Password hashing policy for includes/auth.php (no database required).
 *
 * Guards against a regression to MD5 and pins the bcrypt cost-12 policy that
 * matches the hashes already stored in medcare_php8_XX
 * (database/seed_php8_tables.sql), so existing passwords keep working and are
 * never flagged for rewriting.
 *
 * Only the public training seed hash for 'password123' is used: no real
 * credentials.
 */
#[Group('auth')]
#[Group('security')]
final class AuthPasswordHashTest extends TestCase
{
    /** Seed bcrypt hash for 'password123' (database/seed_php8_tables.sql:10). */
    private const SEED_BCRYPT_HASH = '$2y$12$dkXxes5G8Ywe8RrMOlXzMuRVcErVmx5mrOBq4EWmze2dEiGzvsFy.';

    /** Legacy unsalted MD5 of 'password123' (database/seed.sql:11). */
    private const LEGACY_MD5_HASH = '482c811da5d5b4bc6d497ffa98491e38';

    private const SEED_PASSWORD = 'password123';

    public static function setUpBeforeClass(): void
    {
        // auth.php calls session_start() on include. Without cookies or a cache
        // limiter it sends no headers, so it works after PHPUnit has printed output.
        ini_set('session.use_cookies', '0');
        ini_set('session.use_only_cookies', '0');
        ini_set('session.cache_limiter', '');

        // Loading auth.php does not open a DB connection (db_connect() is lazy).
        require_once dirname(__DIR__) . '/includes/auth.php';
    }

    #[Test]
    public function policyIsBcryptCost12(): void
    {
        self::assertSame(PASSWORD_BCRYPT, AUTH_PASSWORD_ALGO);
        self::assertSame(['cost' => 12], AUTH_PASSWORD_OPTIONS);
    }

    #[Test]
    public function newHashesAreBcryptCost12AndSalted(): void
    {
        $first  = auth_hash_password(self::SEED_PASSWORD);
        $second = auth_hash_password(self::SEED_PASSWORD);

        self::assertStringStartsWith('$2y$12$', $first);
        self::assertSame(60, strlen($first));
        self::assertNotSame($first, $second, 'Each hash must use a fresh salt.');
        self::assertNotSame(md5(self::SEED_PASSWORD), $first);
    }

    #[Test]
    public function newHashVerifiesOnlyTheRightPassword(): void
    {
        $hash = auth_hash_password(self::SEED_PASSWORD);

        self::assertTrue(password_verify(self::SEED_PASSWORD, $hash));
        self::assertFalse(password_verify('Password123', $hash));
        self::assertFalse(password_verify('wrong', $hash));
    }

    #[Test]
    public function existingSeedHashStillVerifies(): void
    {
        self::assertTrue(password_verify(self::SEED_PASSWORD, self::SEED_BCRYPT_HASH));
    }

    #[Test]
    public function existingSeedHashMatchesPolicySoItIsNeverRewritten(): void
    {
        self::assertFalse(
            password_needs_rehash(self::SEED_BCRYPT_HASH, AUTH_PASSWORD_ALGO, AUTH_PASSWORD_OPTIONS),
            'Stored cost-12 hashes must already satisfy the policy.'
        );
    }

    #[Test]
    public function legacyMd5HashIsNeverAccepted(): void
    {
        self::assertFalse(password_verify(self::SEED_PASSWORD, self::LEGACY_MD5_HASH));
        self::assertFalse(password_verify(self::SEED_PASSWORD, strtoupper(self::LEGACY_MD5_HASH)));
    }

    #[Test]
    public function authFunctionsNoLongerExposeMd5Helpers(): void
    {
        self::assertFalse(function_exists('is_legacy_md5_hash'));
        self::assertTrue(function_exists('auth_hash_password'));
    }

    /**
     * These inputs are rejected before any database access.
     *
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function invalidCredentialProvider(): iterable
    {
        yield 'empty username'      => ['', self::SEED_PASSWORD];
        yield 'empty password'      => ['dr_lim', ''];
        yield 'missing password'    => ['dr_lim', null];
        yield 'array password'      => ['dr_lim', ['password123']];
        yield 'array username'      => [['dr_lim'], self::SEED_PASSWORD];
        yield 'integer credentials' => [123, 456];
    }

    #[Test]
    #[DataProvider('invalidCredentialProvider')]
    public function invalidInputIsAFailedLoginNotATypeError(mixed $username, mixed $password): void
    {
        self::assertFalse(authenticate_user($username, $password));
        self::assertSame(0, current_user_id());
        self::assertSame(0, current_tenant_id());
    }
}
