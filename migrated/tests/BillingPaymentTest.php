<?php

declare(strict_types=1);

namespace MedCare\Tests;

use AuditEventHandler;
use BillingManager;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RabbitMqQueue;
use RedisCache;
use Throwable;

/**
 * Ticket MED-103: BillingManager::recordPayment() against the PHP 8 target DB.
 *
 * recordPayment() runs its own transaction, so these tests cannot wrap each test
 * in a rollback like PatientSearchRegressionTest: that would hide whether the
 * payment and invoice update really commit or roll back together. Instead every
 * test creates two fixture clinics with ids that must be free, and deletes all of
 * their rows again in tearDown(). All data is synthetic.
 */
#[Group('billing')]
#[Group('integration')]
final class BillingPaymentTest extends TestCase
{
    private const TENANT_A = 9301;
    private const TENANT_B = 9302;
    private const CLINIC_CODE_PREFIX = 'TEST-BM-';

    /** Synthetic test card number (Visa test PAN), never a real card. */
    private const TEST_CARD = '4111 1111 1111 1111';

    private PDO $pdo;

    /** True once the fixture ids are confirmed free or test-owned: only then may rows be deleted. */
    private bool $ownsFixtures = false;

    /** @var array<int,int> tenant id => fixture user id */
    private array $userIds = [];

    /** @var array<string,int> invoice_no => id */
    private array $invoiceIds = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__);
        require_once $root . '/config/db.php';
        require_once $root . '/classes/BillingManager.php';
        require_once $root . '/classes/AuditEventHandler.php';

        $dbName = (string) DB_NAME;
        if ($dbName === '' || (string) DB_HOST === '') {
            self::markTestSkipped('DB not configured: set DB_HOST/DB_USER/DB_PASS and DB_NAME_MIGRATED in migrated/.env.');
        }
        if (str_starts_with($dbName, 'medcare_legacy_')) {
            self::fail(sprintf('Refusing to run against legacy database "%s".', $dbName));
        }
        if (strtolower((string) DB_USER) === 'root') {
            self::fail('Refusing to run as root (CLAUDE.md): use your traineeXX account.');
        }

        try {
            db_connect();
        } catch (Throwable $e) {
            self::markTestSkipped('Target database unreachable: ' . $e->getMessage());
        }
    }

    protected function setUp(): void
    {
        $this->pdo = db_connect();

        // Check BEFORE deleting anything: the ids must be free or ours.
        $check = $this->pdo->prepare('SELECT COUNT(*) FROM tenants WHERE id IN (?, ?) AND clinic_code NOT LIKE ?');
        $check->execute([self::TENANT_A, self::TENANT_B, self::CLINIC_CODE_PREFIX . '%']);
        if ((int) $check->fetchColumn() > 0) {
            self::fail('Fixture tenant ids 9301/9302 are used by real data: choose free ids.');
        }

        $this->ownsFixtures = true;
        $this->removeFixtures(); // leftovers from an interrupted run

        $tenant  = $this->pdo->prepare('INSERT INTO tenants (id, clinic_code, clinic_name) VALUES (?, ?, ?)');
        $user    = $this->pdo->prepare(
            'INSERT INTO users (tenant_id, username, password_hash, full_name, role, email) '
            . "VALUES (?, ?, 'x', 'Test Receptionist', 'receptionist', 'test@example.invalid')"
        );
        $patient = $this->pdo->prepare(
            "INSERT INTO patients (tenant_id, mrn, first_name, last_name) VALUES (?, ?, 'Test', 'Patient')"
        );

        foreach ([self::TENANT_A, self::TENANT_B] as $tenantId) {
            $tenant->execute([$tenantId, self::CLINIC_CODE_PREFIX . $tenantId, 'Test Clinic ' . $tenantId]);
            $user->execute([$tenantId, 'test_bm_' . $tenantId]);
            $this->userIds[$tenantId] = (int) $this->pdo->lastInsertId();
            $patient->execute([$tenantId, 'TEST-BM-MRN-' . $tenantId]);
        }

        $this->addInvoice(self::TENANT_A, 'TEST-BM-UNPAID', '100.00', '0.00', 'unpaid');
        $this->addInvoice(self::TENANT_A, 'TEST-BM-PARTIAL', '50.00', '20.00', 'partial');
        $this->addInvoice(self::TENANT_A, 'TEST-BM-VOID', '30.00', '0.00', 'void');
        $this->addInvoice(self::TENANT_B, 'TEST-BM-OTHER', '40.00', '0.00', 'unpaid');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($this->ownsFixtures) {
                $this->removeFixtures();
            }
        }
    }

    // ---------------------------------------------------------------------
    // Successful payments
    // ---------------------------------------------------------------------

    #[Test]
    public function fullPaymentMarksInvoicePaidAndStoresOnePayment(): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-UNPAID'], 100.00, 'cash', $this->userIds[self::TENANT_A]
        );

        self::assertArrayNotHasKey('error', $res);
        self::assertSame('paid', $res['status']);
        self::assertSame(100.0, $res['new_paid']);
        self::assertMatchesRegularExpression('/^PAY-\d{14}-\d{3}$/', $res['reference_no']);

        $invoice = $this->invoice('TEST-BM-UNPAID');
        self::assertSame(['100.00', 'paid'], [$invoice['amount_paid'], $invoice['status']]);
        self::assertNotNull($invoice['paid_at']);

        self::assertSame(
            [['amount' => '100.00', 'payment_method' => 'cash', 'reference_no' => $res['reference_no']]],
            $this->payments('TEST-BM-UNPAID')
        );
    }

    #[Test]
    public function partialPaymentKeepsInvoicePartial(): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-UNPAID'], 40.10, 'card', $this->userIds[self::TENANT_A]
        );

        self::assertSame('partial', $res['status'] ?? $res['error']);

        $invoice = $this->invoice('TEST-BM-UNPAID');
        self::assertSame(['40.10', 'partial'], [$invoice['amount_paid'], $invoice['status']]);
        self::assertNull($invoice['paid_at']);
    }

    #[Test]
    public function payingTheExactRemainingBalanceMarksInvoicePaid(): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-PARTIAL'], 30.00, 'cash', $this->userIds[self::TENANT_A]
        );

        self::assertSame('paid', $res['status'] ?? $res['error']);
        self::assertSame('50.00', $this->invoice('TEST-BM-PARTIAL')['amount_paid']);
    }

    // ---------------------------------------------------------------------
    // Rejected payments: nothing may be written
    // ---------------------------------------------------------------------

    #[Test]
    public function overpaymentIsRejected(): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-PARTIAL'], 30.01, 'cash', $this->userIds[self::TENANT_A]
        );

        self::assertSame('Payment exceeds the outstanding balance of 30.00.', $res['error'] ?? null);
        $this->assertUnchanged('TEST-BM-PARTIAL', '20.00', 'partial');
    }

    /**
     * @return iterable<string,array{float}>
     */
    public static function invalidAmounts(): iterable
    {
        yield 'zero'            => [0.0];
        yield 'negative'        => [-50.0];
        yield 'three decimals'  => [10.005];
        yield 'not a number'    => [NAN];
        yield 'infinite'        => [INF];
        yield 'beyond DECIMAL'  => [1.0e9];
    }

    #[Test]
    #[DataProvider('invalidAmounts')]
    public function invalidAmountsAreRejected(float $amount): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-UNPAID'], $amount, 'cash', $this->userIds[self::TENANT_A]
        );

        self::assertStringContainsString('greater than zero', $res['error'] ?? '');
        $this->assertUnchanged('TEST-BM-UNPAID', '0.00', 'unpaid');
    }

    #[Test]
    public function missingPaymentMethodIsRejected(): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-UNPAID'], 10.0, '   ', $this->userIds[self::TENANT_A]
        );

        self::assertStringContainsString('Payment method is required', $res['error'] ?? '');
        $this->assertUnchanged('TEST-BM-UNPAID', '0.00', 'unpaid');
    }

    #[Test]
    public function paymentMethodLongerThanTheColumnIsRejected(): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-UNPAID'], 10.0, str_repeat('x', 33), $this->userIds[self::TENANT_A]
        );

        self::assertStringContainsString('at most 32 characters', $res['error'] ?? '');
        $this->assertUnchanged('TEST-BM-UNPAID', '0.00', 'unpaid');
    }

    #[Test]
    public function voidInvoiceCannotBePaid(): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-VOID'], 10.0, 'cash', $this->userIds[self::TENANT_A]
        );

        self::assertSame('Cannot record a payment on a void invoice.', $res['error'] ?? null);
        $this->assertUnchanged('TEST-BM-VOID', '0.00', 'void');
    }

    #[Test]
    public function anotherTenantsInvoiceIsNotFound(): void
    {
        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-OTHER'], 10.0, 'cash', $this->userIds[self::TENANT_A]
        );

        self::assertSame('Invoice not found', $res['error'] ?? null);
        $this->assertUnchanged('TEST-BM-OTHER', '0.00', 'unpaid');
    }

    // ---------------------------------------------------------------------
    // MED-103 incident: failure after the invoice update must roll back
    // ---------------------------------------------------------------------

    #[Test]
    public function failureMidTransactionLeavesNoPartialWrite(): void
    {
        // recorded_by violates fk_pay_user, so the payment INSERT fails AFTER the
        // invoice UPDATE has run: the update must be rolled back with it.
        $this->expectErrorLog();

        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-UNPAID'], 25.0, 'cash', 2147483647
        );

        self::assertSame('The payment could not be recorded. No changes were saved.', $res['error'] ?? null);
        $this->assertUnchanged('TEST-BM-UNPAID', '0.00', 'unpaid');
        self::assertFalse($this->pdo->inTransaction());
    }

    // ---------------------------------------------------------------------
    // PCI DSS: the card number never reaches logs/app.log
    // ---------------------------------------------------------------------

    #[Test]
    public function cardNumberIsNeverLogged(): void
    {
        $before = is_file(LOG_FILE) ? (int) filesize(LOG_FILE) : 0;

        $res = $this->manager(self::TENANT_A)->recordPayment(
            $this->invoiceIds['TEST-BM-UNPAID'], 5.0, 'card', $this->userIds[self::TENANT_A], self::TEST_CARD
        );
        self::assertArrayNotHasKey('error', $res);

        clearstatcache(true, LOG_FILE);
        $written = (string) file_get_contents(LOG_FILE, false, null, $before);

        self::assertStringContainsString('Payment recorded', $written);
        self::assertStringContainsString('"invoice_id":' . $this->invoiceIds['TEST-BM-UNPAID'], $written);
        self::assertMatchesRegularExpression('/"payment_id":[1-9]\d*/', $written);
        self::assertStringNotContainsString('card_input', $written);
        self::assertStringNotContainsString('4111', $written);
        self::assertStringNotContainsString('1111 1111', $written);
    }

    // ---------------------------------------------------------------------
    // RabbitMQ outbox and audit deduplication
    // (database/migrations/2026_12_02_event_outbox.sql)
    // ---------------------------------------------------------------------

    #[Test]
    public function paymentEventStaysInTheOutboxWhenTheBrokerIsDown(): void
    {
        $this->requireOutboxMigration();
        $this->expectErrorLog(); // the failed publish is logged

        // Events enabled, broker unreachable (port 1: connection refused at once).
        $queue = RabbitMqQueue::create([
            'enabled'    => true,
            'connection' => ['host' => '127.0.0.1', 'port' => 1, 'user' => 'test', 'password' => 'test', 'connection_timeout' => 0.5],
        ]);
        $manager = new BillingManager(self::TENANT_A, RedisCache::disabled(), $queue);

        $res = $manager->recordPayment(
            $this->invoiceIds['TEST-BM-UNPAID'], 25.0, 'card', $this->userIds[self::TENANT_A], self::TEST_CARD
        );

        // The payment is saved although RabbitMQ is down...
        self::assertArrayNotHasKey('error', $res);
        $payments = $this->payments('TEST-BM-UNPAID');
        self::assertCount(1, $payments);

        // ...and its event waits in the outbox for bin/outbox-relay.php.
        $stmt = $this->pdo->prepare('SELECT * FROM event_outbox WHERE tenant_id = ?');
        $stmt->execute([self::TENANT_A]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        self::assertCount(1, $rows);
        self::assertSame('payment.recorded', $rows[0]['event']);
        self::assertNull($rows[0]['published_at']);
        self::assertSame('1', (string) $rows[0]['attempts']);
        self::assertStringNotContainsString('4111', (string) $rows[0]['payload']);

        $event = RabbitMqQueue::decodeEvent((string) $rows[0]['payload']);
        self::assertNotNull($event);
        self::assertSame($rows[0]['message_id'], $event['message_id']);
        self::assertSame(self::TENANT_A, $event['tenant_id']);
        $paymentId = $this->pdo->prepare('SELECT id FROM payments WHERE tenant_id = ? AND invoice_id = ?');
        $paymentId->execute([self::TENANT_A, $this->invoiceIds['TEST-BM-UNPAID']]);
        self::assertSame((int) $paymentId->fetchColumn(), $event['data']['payment_id']);
        self::assertSame('25.00', $event['data']['amount']);
        self::assertSame('partial', $event['data']['status']);
    }

    #[Test]
    public function aRedeliveredEventWritesOneAuditRow(): void
    {
        $this->requireOutboxMigration();

        $event = RabbitMqQueue::decodeEvent(RabbitMqQueue::encodeEvent('payment.recorded', self::TENANT_A, [
            'invoice_id'  => $this->invoiceIds['TEST-BM-UNPAID'],
            'payment_id'  => 123,
            'recorded_by' => $this->userIds[self::TENANT_A],
        ])['body']);
        self::assertNotNull($event);

        $handler = new AuditEventHandler();
        self::assertTrue($handler->handle($event));
        self::assertFalse($handler->handle($event)); // same message_id: ignored

        $stmt = $this->pdo->prepare('SELECT tenant_id, user_id, action, entity_type, entity_id FROM audit_logs WHERE message_id = ?');
        $stmt->execute([$event['message_id']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        self::assertCount(1, $rows);
        self::assertSame(
            [
                'tenant_id'   => (string) self::TENANT_A,
                'user_id'     => (string) $this->userIds[self::TENANT_A],
                'action'      => 'payment_recorded',
                'entity_type' => 'payment',
                'entity_id'   => '123',
            ],
            array_map('strval', $rows[0])
        );
    }

    // ---------------------------------------------------------------------
    // listInvoices() and small helpers
    // ---------------------------------------------------------------------

    #[Test]
    public function listInvoicesReturnsOnlyTheTenantsInvoicesHighestFirst(): void
    {
        $rows = $this->manager(self::TENANT_A)->listInvoices();

        self::assertSame(
            ['TEST-BM-UNPAID', 'TEST-BM-PARTIAL', 'TEST-BM-VOID'],
            array_column($rows, 'invoice_no')
        );
        self::assertSame(['TEST-BM-OTHER'], array_column($this->manager(self::TENANT_B)->listInvoices(), 'invoice_no'));
        self::assertSame(['TEST-BM-VOID'], array_column($this->manager(self::TENANT_A)->listInvoices('void'), 'invoice_no'));
    }

    #[Test]
    public function constructorRejectsMissingTenant(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BillingManager(0);
    }

    #[Test]
    public function countBillableItemsTreatsNullAsEmpty(): void
    {
        $manager = $this->manager(self::TENANT_A);

        self::assertSame(0, $manager->countBillableItems(null));
        self::assertSame(2, $manager->countBillableItems(['a', 'b']));
    }

    // ---------------------------------------------------------------------
    // Fixture helpers
    // ---------------------------------------------------------------------

    private function manager(int $tenantId): BillingManager
    {
        return new BillingManager($tenantId);
    }

    private function hasOutboxMigration(): bool
    {
        $stmt = $this->pdo->query(
            "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'event_outbox')"
            . " + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'audit_logs' AND column_name = 'message_id')"
        );

        return (int) $stmt->fetchColumn() === 2;
    }

    private function requireOutboxMigration(): void
    {
        if (!$this->hasOutboxMigration()) {
            self::markTestSkipped('Apply database/migrations/2026_12_02_event_outbox.sql to the PHP 8 database first.');
        }
    }

    private function addInvoice(int $tenantId, string $invoiceNo, string $totalDue, string $paid, string $status): void
    {
        $patientId = $this->pdo->prepare('SELECT id FROM patients WHERE tenant_id = ? AND mrn = ?');
        $patientId->execute([$tenantId, 'TEST-BM-MRN-' . $tenantId]);

        $this->pdo->prepare(
            'INSERT INTO invoices (tenant_id, invoice_no, patient_id, subtotal, total_due, amount_paid, status, issued_date) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE())'
        )->execute([$tenantId, $invoiceNo, (int) $patientId->fetchColumn(), $totalDue, $totalDue, $paid, $status]);

        $this->invoiceIds[$invoiceNo] = (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function invoice(string $invoiceNo): array
    {
        $stmt = $this->pdo->prepare('SELECT amount_paid, status, paid_at FROM invoices WHERE invoice_no = ?');
        $stmt->execute([$invoiceNo]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    private function payments(string $invoiceNo): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT amount, payment_method, reference_no FROM payments WHERE invoice_id = ? ORDER BY id'
        );
        $stmt->execute([$this->invoiceIds[$invoiceNo]]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assertUnchanged(string $invoiceNo, string $amountPaid, string $status): void
    {
        $invoice = $this->invoice($invoiceNo);

        self::assertSame([$amountPaid, $status], [$invoice['amount_paid'], $invoice['status']], 'invoice changed');
        self::assertSame([], $this->payments($invoiceNo), 'a payment row was written');
    }

    private function removeFixtures(): void
    {
        $ids = [self::TENANT_A, self::TENANT_B];

        // event_outbox references tenants: delete it first, when the migration is applied.
        if ($this->hasOutboxMigration()) {
            $this->pdo->prepare('DELETE FROM event_outbox WHERE tenant_id IN (?, ?)')->execute($ids);
        }

        foreach (['payments', 'audit_logs', 'invoices', 'appointments', 'patients', 'users'] as $table) {
            $this->pdo->prepare("DELETE FROM {$table} WHERE tenant_id IN (?, ?)")->execute($ids);
        }
        $this->pdo->prepare('DELETE FROM tenants WHERE id IN (?, ?) AND clinic_code LIKE ?')
            ->execute([...$ids, self::CLINIC_CODE_PREFIX . '%']);
    }
}
