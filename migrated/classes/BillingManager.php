<?php

declare(strict_types=1);

/**
 * BillingManager (migrated to PHP 8.3 / PDO).
 *
 * PHP 5.6 -> 8.3 changes (compatibility only; business rules are unchanged):
 *  - PHP 4-style constructor BillingManager() -> __construct() (old style removed in PHP 8.0).
 *  - `var $tenant_id` -> typed, private readonly int $tenantId.
 *  - create_function() (removed in PHP 8.0) -> static closure using <=>.
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed in PHP 7.0) -> db_fetch_one().
 *  - Concatenated, db_escape()d SQL -> PDO prepared statements with bound parameters.
 *  - count(null) (TypeError in PHP 8.0) -> returns 0 for a missing item list.
 *  - rand() -> random_int() for the payment reference suffix.
 *
 * Tenant isolation: listInvoices() joins patients on the invoice's tenant_id too,
 * so a cross-tenant patient_id can never show another clinic's patient name.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class BillingManager
{
    private readonly int $tenantId;

    /**
     * @throws InvalidArgumentException when no valid tenant is given: every query in
     *         this class is tenant-scoped, so fail closed instead of querying tenant 0.
     */
    public function __construct(int $tenantId)
    {
        if ($tenantId < 1) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }

        $this->tenantId = $tenantId;
    }

    /**
     * The tenant's invoices, highest total_due first, optionally filtered by status.
     *
     * @return list<array<string,mixed>>
     */
    public function listInvoices(?string $status = null): array
    {
        $sql = 'SELECT i.*, p.first_name, p.last_name, p.mrn '
             . 'FROM invoices i '
             . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
             . 'WHERE i.tenant_id = ?';
        $params = [$this->tenantId];

        if ($status !== null && $status !== '') {
            $sql     .= ' AND i.status = ?';
            $params[] = $status;
        }

        $invoices = db_fetch_all(db_query($sql, $params));

        // Was create_function(): highest total_due first. Values are DECIMAL
        // strings, so compare them as numbers.
        usort(
            $invoices,
            static fn (array $a, array $b): int => (float) $b['total_due'] <=> (float) $a['total_due']
        );

        return $invoices;
    }

    /**
     * Record a patient payment against an invoice.
     *
     * Still has the MED-103 issues (fixed separately): no transaction, no amount
     * validation, and card_input is passed to the logger.
     *
     * @return array{error:string}|array{reference_no:string, new_paid:float, status:string}
     */
    public function recordPayment(
        int $invoiceId,
        float $amount,
        string $paymentMethod,
        int $recordedBy,
        string $cardNumber = ''
    ): array {
        $invoice = db_fetch_one(db_query(
            'SELECT * FROM invoices WHERE id = ? AND tenant_id = ? LIMIT 1',
            [$invoiceId, $this->tenantId]
        ));
        if ($invoice === null) {
            return ['error' => 'Invoice not found'];
        }

        $ref = 'PAY-' . date('YmdHis') . '-' . random_int(100, 999);

        // Step 1: Insert payment (no transaction yet: MED-103).
        $ok = db_query(
            'INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by) '
            . 'VALUES (?, ?, ?, ?, ?, ?)',
            [$this->tenantId, $invoiceId, $amount, $paymentMethod, $ref, $recordedBy]
        );
        if ($ok === false) {
            return ['error' => 'Failed to insert payment'];
        }

        // Step 2: Update invoice totals.
        $newPaid   = (float) $invoice['amount_paid'] + $amount;
        $newStatus = $newPaid >= (float) $invoice['total_due'] ? 'paid' : 'partial';

        db_query(
            'UPDATE invoices SET amount_paid = ?, status = ?, '
            . 'paid_at = ' . ($newStatus === 'paid' ? 'NOW()' : 'NULL') . ' '
            . 'WHERE id = ? AND tenant_id = ?',
            [$newPaid, $newStatus, $invoiceId, $this->tenantId]
        );

        // Step 3: card_input is redacted by log_crm_event(); removed in MED-103.
        log_crm_event('info', 'Payment recorded', [
            'invoice_id' => $invoiceId,
            'amount'     => $amount,
            'method'     => $paymentMethod,
            'card_input' => $cardNumber,
        ]);

        return [
            'reference_no' => $ref,
            'new_paid'     => $newPaid,
            'status'       => $newStatus,
        ];
    }

    /**
     * Count line items. A missing list counts as 0 (count(null) is a TypeError in PHP 8).
     *
     * @param array<mixed>|null $items
     */
    public function countBillableItems(?array $items = null): int
    {
        return $items === null ? 0 : count($items);
    }
}
