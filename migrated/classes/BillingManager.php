<?php

declare(strict_types=1);

/**
 * BillingManager (migrated to PHP 8.3 / PDO).
 *
 * PHP 5.6 -> 8.3 changes (compatibility only):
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
 *
 * Ticket MED-103 (recordPayment()): one transaction with the invoice row locked,
 * amount validation (> 0, <= outstanding balance), and no card data in logs.
 * NOT changed: calculate_invoice_total() still applies GST before insurance;
 * that is waiting for Finance to confirm the rule.
 *
 * Caching (Redis, classes/RedisCache.php, config/redis.php):
 *  - listInvoices() results are cached per tenant (scope 'invoices'), keyed by a
 *    hash of the SQL and bound values. A failed query is never cached.
 *  - recordPayment() invalidates the tenant's 'invoices' scope after COMMIT.
 *
 * Events (RabbitMQ, classes/EventOutbox.php, config/rabbitmq.php):
 *  - recordPayment() writes a 'payment.recorded' event to event_outbox in the SAME
 *    transaction as the payment (ids, amount, method, new status: never card
 *    data), then publishes it after COMMIT. If RabbitMQ is down the event stays
 *    in the outbox and bin/outbox-relay.php sends it later: none is lost. If the
 *    outbox row cannot be written, the payment is rolled back.
 *
 * Both are off unless REDIS_ENABLED / RABBITMQ_ENABLED are set. Redis fails open;
 * with RabbitMQ enabled, the event_outbox table must exist
 * (database/migrations/2026_12_02_event_outbox.sql).
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/RedisCache.php';
require_once __DIR__ . '/RabbitMqQueue.php';
require_once __DIR__ . '/EventOutbox.php';

class BillingManager
{
    /** payments.payment_method is VARCHAR(32). */
    private const int PAYMENT_METHOD_MAX_LENGTH = 32;

    /** Largest value a DECIMAL(10,2) money column can hold. */
    private const float MAX_AMOUNT = 99999999.99;

    /** RedisCache scope of invoice lists. */
    private const string CACHE_SCOPE = 'invoices';

    /** RabbitMQ event published after a payment is committed. */
    private const string EVENT_PAYMENT_RECORDED = 'payment.recorded';

    private readonly int $tenantId;

    private readonly RedisCache $cache;

    private readonly RabbitMqQueue $events;

    /**
     * Existing callers keep using `new BillingManager($tenantId)`: the cache and
     * event publisher then come from config/redis.php and config/rabbitmq.php.
     *
     * @throws InvalidArgumentException when no valid tenant is given: every query in
     *         this class is tenant-scoped, so fail closed instead of querying tenant 0.
     */
    public function __construct(int $tenantId, ?RedisCache $cache = null, ?RabbitMqQueue $events = null)
    {
        if ($tenantId < 1) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }

        $this->tenantId = $tenantId;
        $this->cache    = $cache ?? RedisCache::fromConfig();
        $this->events   = $events ?? RabbitMqQueue::fromConfig();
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

        // Cached per tenant; the key is a hash of the exact SQL and bound values.
        return $this->cache->rememberForTenant(
            $this->tenantId,
            self::CACHE_SCOPE,
            $sql . "\n" . serialize($params),
            static function () use ($sql, $params): ?array {
                $stmt = db_query($sql, $params);
                if ($stmt === false) {
                    return null;
                }

                $invoices = db_fetch_all($stmt);

                // Was create_function(): highest total_due first. Values are DECIMAL
                // strings, so compare them as numbers.
                usort(
                    $invoices,
                    static fn (array $a, array $b): int => (float) $b['total_due'] <=> (float) $a['total_due']
                );

                return $invoices;
            }
        ) ?? [];
    }

    /**
     * Record a patient payment against an invoice (ticket MED-103).
     *
     * - The invoice row is locked (SELECT ... FOR UPDATE) and the invoice update
     *   plus the payment insert run in ONE transaction: either both are saved or
     *   neither is, so a deadlock can no longer leave an orphaned payment.
     * - The amount must be > 0, have at most 2 decimals, and not exceed the
     *   outstanding balance (total_due - amount_paid). Void invoices are rejected.
     *   The balance is checked after the lock, so two concurrent payments cannot
     *   both pass the check and overpay the invoice.
     * - Money is compared in integer cents, never as floats.
     * - The card number is never stored or logged (PCI DSS). $cardNumber is kept
     *   in the signature only so existing callers do not break.
     *
     * Validation and database errors return ['error' => ...] like the legacy code.
     *
     * @return array{error:string}|array{reference_no:string, new_paid:float, status:string}
     */
    public function recordPayment(
        int $invoiceId,
        float $amount,
        string $paymentMethod,
        int $recordedBy,
        #[\SensitiveParameter] string $cardNumber = ''
    ): array {
        unset($cardNumber); // Never stored, never logged.

        $paymentMethod = trim($paymentMethod);
        $amountCents   = self::toCents($amount);

        if ($amountCents === null || $amountCents <= 0) {
            return ['error' => 'Payment amount must be greater than zero, with at most 2 decimal places.'];
        }
        // 1..32 characters of valid UTF-8 (PCRE, so ext-mbstring is not needed).
        if (preg_match('/^.{1,' . self::PAYMENT_METHOD_MAX_LENGTH . '}$/su', $paymentMethod) !== 1) {
            return ['error' => 'Payment method is required (at most ' . self::PAYMENT_METHOD_MAX_LENGTH . ' characters).'];
        }

        $paymentId = 0;
        $outboxId  = null;

        try {
            $result = db_transaction(function () use ($invoiceId, $amountCents, $paymentMethod, $recordedBy, &$paymentId, &$outboxId): array {
                $invoice = db_fetch_one(db_query(
                    'SELECT id, total_due, amount_paid, status FROM invoices '
                    . 'WHERE id = ? AND tenant_id = ? LIMIT 1 FOR UPDATE',
                    [$invoiceId, $this->tenantId]
                ));
                if ($invoice === null) {
                    return ['error' => 'Invoice not found'];
                }
                if ($invoice['status'] === 'void') {
                    return ['error' => 'Cannot record a payment on a void invoice.'];
                }

                $totalCents   = (int) self::toCents((float) $invoice['total_due']);
                $paidCents    = (int) self::toCents((float) $invoice['amount_paid']);
                $balanceCents = $totalCents - $paidCents;

                if ($amountCents > $balanceCents) {
                    return ['error' => sprintf(
                        'Payment exceeds the outstanding balance of %s.',
                        self::formatCents(max(0, $balanceCents))
                    )];
                }

                $newPaidCents = $paidCents + $amountCents;
                $newStatus    = $newPaidCents >= $totalCents ? 'paid' : 'partial';
                $ref          = 'PAY-' . date('YmdHis') . '-' . random_int(100, 999);

                $updated = db_query(
                    'UPDATE invoices SET amount_paid = ?, status = ?, '
                    . 'paid_at = ' . ($newStatus === 'paid' ? 'NOW()' : 'NULL') . ' '
                    . 'WHERE id = ? AND tenant_id = ?',
                    [self::formatCents($newPaidCents), $newStatus, $invoiceId, $this->tenantId]
                );
                if ($updated === false || $updated->rowCount() !== 1) {
                    throw new RuntimeException('Invoice update failed.');
                }

                $inserted = db_query(
                    'INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by) '
                    . 'VALUES (?, ?, ?, ?, ?, ?)',
                    [$this->tenantId, $invoiceId, self::formatCents($amountCents), $paymentMethod, $ref, $recordedBy]
                );
                if ($inserted === false) {
                    throw new RuntimeException('Payment insert failed.');
                }
                $paymentId = db_last_insert_id();

                // Same transaction: the event exists exactly when the payment does.
                // Ids, not reference_no: redact_log_context() would mask its 17
                // digits as a card number.
                if ($this->events->isEnabled()) {
                    $outboxId = EventOutbox::record($this->tenantId, self::EVENT_PAYMENT_RECORDED, [
                        'invoice_id'  => $invoiceId,
                        'payment_id'  => $paymentId,
                        'amount'      => self::formatCents($amountCents),
                        'method'      => $paymentMethod,
                        'status'      => $newStatus,
                        'recorded_by' => $recordedBy,
                    ]);
                }

                return [
                    'reference_no' => $ref,
                    'new_paid'     => $newPaidCents / 100.0,
                    'status'       => $newStatus,
                ];
            });
        } catch (Throwable $e) {
            // Rolled back by db_transaction(): nothing was saved. Ids only in the log.
            log_crm_event('error', 'Payment failed and was rolled back', [
                'tenant_id'  => $this->tenantId,
                'invoice_id' => $invoiceId,
                'error'      => $e::class,
            ]);
            return ['error' => 'The payment could not be recorded. No changes were saved.'];
        }

        if (!isset($result['error'])) {
            // payment_id, not reference_no: mask_card_numbers() treats the 17 digits
            // of a PAY-YYYYmmddHHMMSS-NNN reference as a card number and masks it.
            log_crm_event('info', 'Payment recorded', [
                'tenant_id'  => $this->tenantId,
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'amount'     => self::formatCents($amountCents),
                'method'     => $paymentMethod,
            ]);

            // After COMMIT (db_transaction() has returned).
            $this->cache->invalidateTenant($this->tenantId, self::CACHE_SCOPE);
            if ($outboxId !== null) {
                EventOutbox::dispatch($this->events, $this->tenantId, [$outboxId]);
            }
        }

        return $result;
    }

    /**
     * Whole cents for a money amount, or null when it is not finite or has more
     * than 2 decimal places (e.g. 10.005).
     */
    private static function toCents(float $amount): ?int
    {
        if (!is_finite($amount) || abs($amount) > self::MAX_AMOUNT) {
            return null;
        }

        $cents = round($amount * 100);

        return abs($amount * 100 - $cents) < 1e-6 ? (int) $cents : null;
    }

    private static function formatCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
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
