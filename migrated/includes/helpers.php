<?php

declare(strict_types=1);

/**
 * Utility Functions (migrated to PHP 8.3).
 *
 * PHP 5.x -> 8.x compatibility fixes only. Business logic (including the known
 * MED-103 billing behaviour) is intentionally unchanged.
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Input sanitizer.
 * PHP 8.0: get_magic_quotes_gpc() was removed. Magic quotes have been permanently
 * off since PHP 5.4 (the function always returned false), so the stripslashes()
 * branch was dead code and is dropped.
 *
 * Accepts raw request values: a missing key (null) or an array such as
 * ?field[]=x yields '' instead of a TypeError (callers pass $_POST[...] directly,
 * e.g. public/appointments.php).
 */
function sanitize_input(mixed $value): string
{
    return is_scalar($value) ? trim((string) $value) : '';
}

/**
 * Validate email.
 * PHP 7.0: eregi() removed -> preg_match() with the case-insensitive "i" flag.
 * "D" flag keeps POSIX semantics: "$" must not match before a trailing newline.
 */
function validate_email_legacy(string $email): bool
{
    return preg_match('/^[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,6}$/iD', $email) === 1;
}

/**
 * Validate phone number.
 * PHP 7.0: ereg() removed -> preg_match().
 */
function validate_phone_legacy(string $phone): bool
{
    return preg_match('/^\+?[0-9\-]{7,18}$/D', $phone) === 1;
}

/**
 * Parse comma-separated tags.
 * PHP 7.0: split() removed -> explode() (the pattern was a literal comma, so the
 * result is identical).
 *
 * @return list<string>
 */
function parse_tags_legacy(?string $tag_string): array
{
    if (empty($tag_string)) {
        return [];
    }
    return explode(',', $tag_string);
}

/**
 * Format tags list.
 * PHP 8.0: implode($pieces, $glue) argument order removed -> implode($glue, $pieces).
 *
 * @param array<int|string, scalar|null> $tags
 */
function format_tags_legacy(array $tags): string
{
    return implode(', ', $tags);
}

/**
 * Calculate invoice totals.
 *
 * PHP 8.0: an optional parameter declared before a required one is deprecated and
 * its default is ignored (it is already implicitly required). The "= 0" default on
 * $discount_percent is removed; parameter ORDER is kept so all existing call sites
 * (public/billing.php, tests/BaselineInvoiceHelperTest.php) keep working unchanged.
 *
 * Maths is unchanged and pinned by tests/BaselineInvoiceHelperTest.php.
 * KNOWN BUSINESS BUG (Ticket MED-103, NOT fixed here — awaiting Finance sign-off):
 * tax is applied before deducting insurance coverage, and total_due is not guarded
 * against going negative.
 *
 * @return array{subtotal: float, discount_amount: float, insurance_coverage: float, tax_amount: float, total_due: float}
 */
function calculate_invoice_total(
    float $discount_percent,
    float $subtotal,
    float $insurance_coverage = 0.0,
    float $tax_rate = TAX_RATE
): array {
    $discount_amount = $subtotal * ($discount_percent / 100);
    $after_discount  = $subtotal - $discount_amount;
    $tax_amount      = round($after_discount * $tax_rate, 2);
    $total_due       = round($after_discount - $insurance_coverage + $tax_amount, 2);

    return [
        'subtotal'           => round($subtotal, 2),
        'discount_amount'    => round($discount_amount, 2),
        'insurance_coverage' => round($insurance_coverage, 2),
        'tax_amount'         => $tax_amount,
        'total_due'          => $total_due,
    ];
}

/**
 * Encrypt a sensitive patient note.
 *
 * PHP 7.2: the mcrypt extension was removed, so on PHP 8 the old code always fell
 * through to its base64-only "fallback" (i.e. stored the note unencrypted).
 * Replaced with OpenSSL AES-256-CBC and a random per-message IV, prepended to the
 * ciphertext. Throws instead of silently returning plaintext.
 *
 * NOTE: output is NOT byte-compatible with ciphertext produced by the legacy
 * mcrypt code (different key size, padding and IV scheme).
 *
 * @throws RuntimeException if OpenSSL is unavailable or encryption fails.
 */
function encrypt_note_legacy(string $plaintext): string
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('OpenSSL extension is required to encrypt patient notes.');
    }

    $cipher = 'aes-256-cbc';
    $key    = hash('sha256', LEGACY_CRYPTO_KEY, true);
    $iv     = random_bytes(openssl_cipher_iv_length($cipher));

    $ciphertext = openssl_encrypt($plaintext, $cipher, $key, OPENSSL_RAW_DATA, $iv);
    if ($ciphertext === false) {
        throw new RuntimeException('Failed to encrypt patient note.');
    }

    return base64_encode($iv . $ciphertext);
}

/**
 * Application logger.
 * PCI DSS / PII HAZARD (Module 2, NOT fixed here): logs raw context arrays to disk
 * without redacting national_id, card_number, or clinical notes.
 *
 * @param array<string, mixed> $context
 */
function log_crm_event(string $level, string $message, array $context = []): void
{
    $timestamp = date('Y-m-d H:i:s');
    $line = sprintf("[%s] [%s] %s %s\n", $timestamp, strtoupper($level), $message, json_encode($context));
    @file_put_contents(LOG_FILE, $line, FILE_APPEND);
}
