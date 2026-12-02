<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCI DSS / PII redaction used by log_crm_event() (includes/helpers.php).
 *
 * Synthetic values only: 4111 1111 1111 1111 is the public Visa test number,
 * and the national id / address below are made up.
 */
#[Group('security')]
final class LogRedactionTest extends TestCase
{
    private const TEST_PAN = '4111111111111111';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/includes/helpers.php';
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sensitiveKeys(): array
    {
        return [
            'card_input (BillingManager)' => ['card_input'],
            'card_number'                 => ['card_number'],
            'cardNumber (camelCase)'      => ['cardNumber'],
            'cvv'                         => ['cvv'],
            'national_id'                 => ['national_id'],
            'address'                     => ['address'],
            'phone'                       => ['phone'],
            'email'                       => ['email'],
            'dob'                         => ['dob'],
            'clinical_notes'              => ['clinical_notes'],
            'insurance_policy_no'         => ['insurance_policy_no'],
            'payload (legacy createPatient)' => ['payload'],
            'password'                    => ['password'],
        ];
    }

    #[Test]
    #[DataProvider('sensitiveKeys')]
    public function sensitiveKeysAreRedacted(string $key): void
    {
        self::assertSame([$key => LOG_REDACTED], redact_log_context([$key => 'S1234567D']));
    }

    #[Test]
    public function identifiersAndAmountsAreKept(): void
    {
        $context = ['tenant_id' => 1, 'patient_id' => 42, 'invoice_id' => 7, 'amount' => 125.5, 'method' => 'card_terminal'];

        self::assertSame($context, redact_log_context($context));
    }

    #[Test]
    public function nestedArraysAreRedactedRecursively(): void
    {
        $context = ['patient_id' => 42, 'data' => ['national_id' => 'S1234567D', 'mrn' => 'MRN-1']];

        self::assertSame(
            ['patient_id' => 42, 'data' => ['national_id' => LOG_REDACTED, 'mrn' => 'MRN-1']],
            redact_log_context($context)
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function cardNumberFormats(): array
    {
        return [
            'plain'  => [self::TEST_PAN],
            'spaces' => ['4111 1111 1111 1111'],
            'dashes' => ['4111-1111-1111-1111'],
        ];
    }

    #[Test]
    #[DataProvider('cardNumberFormats')]
    public function cardNumbersInStringValuesAreMaskedToLast4(string $pan): void
    {
        self::assertSame(['reference' => 'paid by ************1111 ok'], redact_log_context(['reference' => "paid by $pan ok"]));
    }

    #[Test]
    public function shortNumbersAreNotMasked(): void
    {
        self::assertSame('Invoice INV-2024-000123 for 125.50', mask_card_numbers('Invoice INV-2024-000123 for 125.50'));
    }

    #[Test]
    public function objectsAreReplacedByTheirClassName(): void
    {
        self::assertSame(['obj' => '[object stdClass]'], redact_log_context(['obj' => (object) ['national_id' => 'x']]));
    }
}
