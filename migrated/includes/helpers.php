<?php

declare(strict_types=1);

/**
 * Utility Functions (migrated to PHP 8.3).
 *
 * PHP 5.x -> 8.x compatibility fixes. Business logic (including the known
 * MED-103 billing behaviour) is intentionally unchanged. Security exception:
 * log_crm_event() now redacts PCI DSS / PII data (see redact_log_context()).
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
 * Context keys whose values are never written to the log (PCI DSS / PII), matched
 * as whole words of the key: card_input, cardNumber, national_id, clinical_notes,
 * insurance_policy_no, payload, ... all match; patient_id, amount, method do not.
 */
const LOG_SENSITIVE_KEY_WORDS = [
    'card', 'pan', 'cvv', 'cvc', 'expiry', 'national', 'nric', 'ssn',
    'password', 'passwd', 'secret', 'token',
    'address', 'phone', 'mobile', 'email', 'dob', 'birth',
    'note', 'notes', 'policy', 'payload',
];

const LOG_REDACTED = '[REDACTED]';

/**
 * Mask anything that looks like a payment card number (13-19 digits, optionally
 * separated by spaces or dashes), keeping only the last 4 digits (PCI DSS 3.4).
 */
function mask_card_numbers(string $text): string
{
    $masked = preg_replace_callback(
        '/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/',
        static function (array $match): string {
            $digits = (string) preg_replace('/\D/', '', $match[0]);
            return str_repeat('*', strlen($digits) - 4) . substr($digits, -4);
        },
        $text
    );

    // preg_replace_callback() returns null only on a PCRE error: drop the text rather than log it.
    return $masked ?? LOG_REDACTED;
}

/**
 * Return a copy of a log context with sensitive keys redacted, card numbers masked
 * in every string value, and objects replaced by their class name. Recursive.
 *
 * @param array<int|string, mixed> $context
 * @return array<int|string, mixed>
 */
function redact_log_context(array $context): array
{
    $redacted = [];

    foreach ($context as $key => $value) {
        if (is_string($key) && log_key_is_sensitive($key)) {
            $redacted[$key] = LOG_REDACTED;
            continue;
        }

        $redacted[$key] = match (true) {
            is_array($value)  => redact_log_context($value),
            is_string($value) => mask_card_numbers($value),
            is_object($value) => '[object ' . $value::class . ']',
            default           => $value,
        };
    }

    return $redacted;
}

/**
 * True when any word of the key (split on _, -, space, dot and camelCase) is in
 * LOG_SENSITIVE_KEY_WORDS.
 */
function log_key_is_sensitive(string $key): bool
{
    $snake = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key));
    $words = preg_split('/[^a-z0-9]+/', $snake, -1, PREG_SPLIT_NO_EMPTY) ?: [];

    return array_intersect($words, LOG_SENSITIVE_KEY_WORDS) !== [];
}

/**
 * Application logger.
 *
 * PCI DSS / PII: the context is passed through redact_log_context() and the
 * message through mask_card_numbers() before anything is written, so callers that
 * still pass raw data (e.g. BillingManager's card_input) no longer leak it.
 * Callers should still log identifiers only.
 *
 * @param array<int|string, mixed> $context
 */
function log_crm_event(string $level, string $message, array $context = []): void
{
    $timestamp = date('Y-m-d H:i:s');
    $json = json_encode(
        redact_log_context($context),
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
    );
    $line = sprintf(
        "[%s] [%s] %s %s\n",
        $timestamp,
        strtoupper($level),
        mask_card_numbers($message),
        $json === false ? '{}' : $json
    );
    @file_put_contents(LOG_FILE, $line, FILE_APPEND);
}
