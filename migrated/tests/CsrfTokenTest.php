<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CSRF token helpers in includes/auth.php (no database required).
 */
#[Group('security')]
final class CsrfTokenTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // Same session setup as AuthPasswordHashTest: auth.php calls session_start().
        // Skipped when an earlier test class already started the session.
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.use_only_cookies', '0');
            ini_set('session.cache_limiter', '');
        }

        require_once dirname(__DIR__) . '/includes/auth.php';
    }

    protected function setUp(): void
    {
        unset($_SESSION['csrf_token']);
    }

    #[Test]
    public function tokenIs64HexCharsAndStableWithinTheSession(): void
    {
        $token = csrf_token();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $token);
        self::assertSame($token, csrf_token());
    }

    #[Test]
    public function matchingTokenVerifies(): void
    {
        self::assertTrue(csrf_verify(csrf_token()));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidSubmissions(): array
    {
        return [
            'missing'     => [null],
            'empty'       => [''],
            'wrong'       => [str_repeat('0', 64)],
            'array value' => [['x']],
        ];
    }

    #[Test]
    #[DataProvider('invalidSubmissions')]
    public function invalidTokenIsRejected(mixed $submitted): void
    {
        csrf_token();

        self::assertFalse(csrf_verify($submitted));
    }

    #[Test]
    public function nothingVerifiesBeforeATokenWasIssued(): void
    {
        self::assertFalse(csrf_verify(''));
        self::assertFalse(csrf_verify(null));
    }
}
