<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Characterisation (baseline) tests for calculate_invoice_total()
 * (includes/helpers.php:56).
 *
 * These pin the CURRENT billing maths, so the PHP 8.3 migration cannot change
 * invoice amounts by accident. They are deliberately NOT a statement of the
 * correct business rule: ticket MED-103 says tax is applied before insurance and
 * total_due can go negative. Those cases are marked "MED-103 current behaviour"
 * and must be updated on purpose when MED-103 is fixed.
 *
 * Current formula (helpers.php:57-60):
 *   discount_amount = subtotal * discount_percent / 100
 *   after_discount  = subtotal - discount_amount
 *   tax_amount      = round(after_discount * tax_rate, 2)
 *   total_due       = round(after_discount - insurance_coverage + tax_amount, 2)
 *
 * Inputs avoid exact half-cent ties so results do not depend on round()
 * implementation details that differ between PHP versions.
 */
#[Group('baseline')]
#[Group('MED-103')]
final class BaselineInvoiceHelperTest extends TestCase
{
    private const DELTA = 0.00001;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/includes/helpers.php';
    }

    /**
     * @return array<string, array{0: float|int, 1: float, 2: float, 3: array<string, float>}>
     */
    public static function defaultTaxRateCases(): array
    {
        return [
            'no discount, no insurance' => [
                0, 100.00, 0.00,
                ['subtotal' => 100.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00, 'tax_amount' => 9.00, 'total_due' => 109.00],
            ],
            '10% discount' => [
                10, 200.00, 0.00,
                ['subtotal' => 200.00, 'discount_amount' => 20.00, 'insurance_coverage' => 0.00, 'tax_amount' => 16.20, 'total_due' => 196.20],
            ],
            'discount + insurance with rounding' => [
                20, 57.30, 10.00,
                ['subtotal' => 57.30, 'discount_amount' => 11.46, 'insurance_coverage' => 10.00, 'tax_amount' => 4.13, 'total_due' => 39.97],
            ],
            // MED-103 current behaviour: tax is computed on 80.00 (before insurance), not on 30.00.
            'MED-103 current behaviour: tax before insurance' => [
                0, 80.00, 50.00,
                ['subtotal' => 80.00, 'discount_amount' => 0.00, 'insurance_coverage' => 50.00, 'tax_amount' => 7.20, 'total_due' => 37.20],
            ],
            // MED-103 current behaviour: no guard, total_due goes negative.
            'MED-103 current behaviour: negative total_due' => [
                0, 60.00, 100.00,
                ['subtotal' => 60.00, 'discount_amount' => 0.00, 'insurance_coverage' => 100.00, 'tax_amount' => 5.40, 'total_due' => -34.60],
            ],
            '100% discount' => [
                100, 150.00, 0.00,
                ['subtotal' => 150.00, 'discount_amount' => 150.00, 'insurance_coverage' => 0.00, 'tax_amount' => 0.00, 'total_due' => 0.00],
            ],
        ];
    }

    /**
     * @param array<string, float> $expected
     */
    #[Test]
    #[DataProvider('defaultTaxRateCases')]
    public function itPreservesCurrentTotalsWithDefaultTaxRate(
        float|int $discountPercent,
        float $subtotal,
        float $insuranceCoverage,
        array $expected
    ): void {
        $actual = calculate_invoice_total($discountPercent, $subtotal, $insuranceCoverage);

        $this->assertInvoiceTotals($expected, $actual);
    }

    #[Test]
    public function itUsesTheConfiguredGstRateByDefault(): void
    {
        self::assertEqualsWithDelta(0.09, TAX_RATE, self::DELTA, 'TAX_RATE (config/config.php) changed: baseline expectations assume 9% GST.');
    }

    #[Test]
    public function itHonoursAnExplicitTaxRate(): void
    {
        $actual = calculate_invoice_total(0, 100.00, 0.00, 0.07);

        $this->assertInvoiceTotals(
            ['subtotal' => 100.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00, 'tax_amount' => 7.00, 'total_due' => 107.00],
            $actual
        );
    }

    #[Test]
    public function itDefaultsInsuranceCoverageToZero(): void
    {
        $actual = calculate_invoice_total(0, 100.00);

        $this->assertInvoiceTotals(
            ['subtotal' => 100.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00, 'tax_amount' => 9.00, 'total_due' => 109.00],
            $actual
        );
    }

    #[Test]
    public function itReturnsExactlyTheLegacyResultKeysInOrder(): void
    {
        $actual = calculate_invoice_total(0, 100.00);

        self::assertSame(
            ['subtotal', 'discount_amount', 'insurance_coverage', 'tax_amount', 'total_due'],
            array_keys($actual)
        );
    }

    /**
     * @param array<string, float> $expected
     * @param array<string, mixed> $actual
     */
    private function assertInvoiceTotals(array $expected, array $actual): void
    {
        self::assertSame(array_keys($expected), array_keys($actual), 'Result keys changed.');

        foreach ($expected as $key => $value) {
            self::assertIsNumeric($actual[$key], sprintf('"%s" is not numeric.', $key));
            self::assertEqualsWithDelta($value, (float) $actual[$key], self::DELTA, sprintf('"%s" drifted from baseline.', $key));
        }
    }
}
