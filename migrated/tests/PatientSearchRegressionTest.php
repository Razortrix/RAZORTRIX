<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PatientManager;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Regression tests for ticket MED-101 (tickets/MED-101_bug_patient_search_tenant_leak.md):
 * cross-tenant leak in keyword search and the ignored "pending" status filter.
 *
 * Database isolation
 * ------------------
 * - Runs against the PHP 8 target DB only: TEST_DB_NAME if set, otherwise
 *   DB_NAME_MIGRATED from migrated/.env (e.g. medcare_php8_06). See tests/bootstrap.php.
 *   The legacy medcare_legacy_XX database and the root account are refused.
 * - Each test opens a transaction, inserts its own fixture tenants (9101/9102) and
 *   patients, and ROLLS BACK in tearDown(), so nothing is committed and the
 *   seeded tenant 1/2 data is neither read nor changed.
 * - The fixture copies the ticket's data set (same MRNs, names and statuses) under
 *   the test tenant IDs, so the assertions read like the acceptance criteria.
 *
 * PII: fixtures hold synthetic names only. national_id, phone, email, address and
 * DOB are left NULL, and assertions compare MRN lists only, so failure output
 * never prints patient PII.
 *
 * Expected status today: RED on PHP 8.3. PatientManager still uses a PHP 4-style
 * constructor and each() (classes/PatientManager.php:21, :59). These tests are
 * the red-to-green target for the MED-101 / PHP 8 fix.
 */
#[Group('integration')]
#[Group('MED-101')]
final class PatientSearchRegressionTest extends TestCase
{
    /** Stand-in for Sunrise Family Clinic (tenant_id = 1 in the ticket). */
    private const TENANT_SUNRISE = 9101;

    /** Stand-in for Harborview Medical Centre (tenant_id = 2 in the ticket). */
    private const TENANT_HARBOR = 9102;

    private const TENANTS = [
        [self::TENANT_SUNRISE, 'TEST-MED101-SUNRISE', 'TEST Sunrise Family Clinic'],
        [self::TENANT_HARBOR, 'TEST-MED101-HARBOR', 'TEST Harborview Medical Centre'],
    ];

    /** [tenant_id, mrn, first_name, last_name, status]: mirrors database/seed_php8_tables.sql. */
    private const PATIENTS = [
        [self::TENANT_SUNRISE, 'MRN-1001', 'Daniel', 'Chua', 'active'],
        [self::TENANT_SUNRISE, 'MRN-1002', 'Siti', 'Nadia', 'active'],
        [self::TENANT_SUNRISE, 'MRN-1003', 'Raymond', 'Koh', 'pending'],
        [self::TENANT_SUNRISE, 'MRN-1004', 'Grace', 'Wong', 'inactive'],
        [self::TENANT_HARBOR, 'MRN-2001', 'Liam', 'Chua', 'active'],
        [self::TENANT_HARBOR, 'MRN-2002', 'Farah', 'Aziz', 'pending'],
    ];

    private const ALL_SUNRISE_MRNS = ['MRN-1001', 'MRN-1002', 'MRN-1003', 'MRN-1004'];

    private PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__);
        require_once $root . '/config/db.php';
        require_once $root . '/classes/PatientManager.php';

        $dbName = (string) DB_NAME;
        $dbUser = (string) DB_USER;

        if ($dbName === '' || (string) DB_HOST === '') {
            self::markTestSkipped('DB not configured: set DB_HOST/DB_USER/DB_PASS and DB_NAME_MIGRATED (or TEST_DB_NAME) in migrated/.env.');
        }
        if (str_starts_with($dbName, 'medcare_legacy_')) {
            self::fail(sprintf('Refusing to run against legacy database "%s": set DB_NAME_MIGRATED or TEST_DB_NAME.', $dbName));
        }
        if (strtolower($dbUser) === 'root') {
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
        $this->pdo->beginTransaction();

        $ids = array_column(self::TENANTS, 0);
        $check = $this->pdo->prepare('SELECT COUNT(*) FROM tenants WHERE id IN (?, ?)');
        $check->execute($ids);
        if ((int) $check->fetchColumn() > 0) {
            self::fail(sprintf('Fixture tenant ids %s already exist in %s: choose free ids.', implode('/', $ids), (string) DB_NAME));
        }

        $insertTenant = $this->pdo->prepare(
            'INSERT INTO tenants (id, clinic_code, clinic_name, is_active) VALUES (?, ?, ?, 1)'
        );
        foreach (self::TENANTS as $tenant) {
            $insertTenant->execute($tenant);
        }

        $insertPatient = $this->pdo->prepare(
            'INSERT INTO patients (tenant_id, mrn, first_name, last_name, status) VALUES (?, ?, ?, ?, ?)'
        );
        foreach (self::PATIENTS as $patient) {
            $insertPatient->execute($patient);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    // ---------------------------------------------------------------------
    // MED-101 bug 1: cross-tenant leak in keyword search
    // ---------------------------------------------------------------------

    /** Acceptance criterion 1: searching "Chua" as tenant 1 returns only MRN-1001. */
    #[Test]
    public function keywordSearchReturnsOnlyTheCurrentTenantsPatients(): void
    {
        $rows = $this->manager(self::TENANT_SUNRISE)->searchPatients('Chua');

        self::assertSame(['MRN-1001'], $this->mrns($rows));
        $this->assertAllRowsBelongTo(self::TENANT_SUNRISE, $rows);
    }

    #[Test]
    public function keywordSearchIsScopedForTheOtherTenantToo(): void
    {
        $rows = $this->manager(self::TENANT_HARBOR)->searchPatients('Chua');

        self::assertSame(['MRN-2001'], $this->mrns($rows));
        $this->assertAllRowsBelongTo(self::TENANT_HARBOR, $rows);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function otherTenantOnlyKeywords(): array
    {
        return [
            'last name of other tenant patient' => ['Aziz'],
            'first name of other tenant patient' => ['Liam'],
            'exact MRN of other tenant patient' => ['MRN-2001'],
        ];
    }

    #[Test]
    #[DataProvider('otherTenantOnlyKeywords')]
    public function keywordMatchingOnlyAnotherTenantReturnsNothing(string $keyword): void
    {
        $rows = $this->manager(self::TENANT_SUNRISE)->searchPatients($keyword);

        self::assertSame([], $this->mrns($rows));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function maliciousKeywords(): array
    {
        return [
            'quote break-out with OR' => ["' OR '1'='1"],
            'LIKE break-out with OR tenant' => ["%' OR tenant_id <> 0 OR '"],
            'parenthesis break-out' => ["x%') OR (1=1 OR '"],
        ];
    }

    #[Test]
    #[DataProvider('maliciousKeywords')]
    public function craftedKeywordsCannotEscapeTheTenantScope(string $keyword): void
    {
        $rows = $this->manager(self::TENANT_SUNRISE)->searchPatients($keyword);

        // Bound as a literal LIKE value, the crafted string matches no patient name or
        // MRN, so the result must be empty. (assertAllRowsBelongTo() alone makes no
        // assertion on an empty result, which PHPUnit flagged as a risky test.)
        self::assertSame([], $this->mrns($rows));
        $this->assertAllRowsBelongTo(self::TENANT_SUNRISE, $rows);
    }

    // ---------------------------------------------------------------------
    // MED-101 bug 2: status filter ignored (loose 'pending' == 0 comparison)
    // ---------------------------------------------------------------------

    /** Acceptance criterion 2: status=pending as tenant 1 returns only MRN-1003. */
    #[Test]
    public function pendingFilterReturnsOnlyPendingPatients(): void
    {
        $rows = $this->manager(self::TENANT_SUNRISE)->searchPatients('', 'pending');

        self::assertSame(['MRN-1003'], $this->mrns($rows));
        $this->assertAllRowsBelongTo(self::TENANT_SUNRISE, $rows);
    }

    #[Test]
    public function pendingFilterIsScopedToTenant(): void
    {
        $rows = $this->manager(self::TENANT_HARBOR)->searchPatients('', 'pending');

        self::assertSame(['MRN-2002'], $this->mrns($rows));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function specificStatuses(): array
    {
        return [
            'active' => ['active', ['MRN-1001', 'MRN-1002']],
            'inactive' => ['inactive', ['MRN-1004']],
            'archived (none)' => ['archived', []],
        ];
    }

    /**
     * @param list<string> $expectedMrns
     */
    #[Test]
    #[DataProvider('specificStatuses')]
    public function eachStatusFilterReturnsOnlyThatStatus(string $status, array $expectedMrns): void
    {
        $rows = $this->manager(self::TENANT_SUNRISE)->searchPatients('', $status);

        self::assertSame($expectedMrns, $this->mrns($rows));
    }

    /**
     * Expected behaviour 3: '' and '0' (legacy bookmarks) mean "all statuses".
     *
     * @return array<string, array{0: string}>
     */
    public static function allStatusSentinels(): array
    {
        return [
            'empty string' => [''],
            'string zero (legacy bookmark)' => ['0'],
        ];
    }

    #[Test]
    #[DataProvider('allStatusSentinels')]
    public function legacyAllStatusValuesReturnEveryPatientOfTheTenant(string $status): void
    {
        $rows = $this->manager(self::TENANT_SUNRISE)->searchPatients('', $status);

        self::assertSame(self::ALL_SUNRISE_MRNS, $this->mrns($rows));
        $this->assertAllRowsBelongTo(self::TENANT_SUNRISE, $rows);
    }

    #[Test]
    public function omittedStatusReturnsEveryPatientOfTheTenant(): void
    {
        $rows = $this->manager(self::TENANT_SUNRISE)->searchPatients();

        self::assertSame(self::ALL_SUNRISE_MRNS, $this->mrns($rows));
        $this->assertAllRowsBelongTo(self::TENANT_SUNRISE, $rows);
    }

    // ---------------------------------------------------------------------
    // Keyword + status combined
    // ---------------------------------------------------------------------

    #[Test]
    public function keywordAndStatusAreBothApplied(): void
    {
        $manager = $this->manager(self::TENANT_SUNRISE);

        self::assertSame([], $this->mrns($manager->searchPatients('Chua', 'pending')));
        self::assertSame(['MRN-1003'], $this->mrns($manager->searchPatients('Koh', 'pending')));
        self::assertSame(['MRN-1001'], $this->mrns($manager->searchPatients('Chua', 'active')));
    }

    #[Test]
    public function resultsKeepTheFullNameField(): void
    {
        $rows = $this->manager(self::TENANT_SUNRISE)->searchPatients('MRN-1003');

        self::assertCount(1, $rows);
        self::assertSame('Raymond Koh', $rows[0]['full_name'] ?? null);
    }

    // ---------------------------------------------------------------------
    // createPatient(): successful inserts (rejections: PatientCreateValidationTest)
    // ---------------------------------------------------------------------

    #[Test]
    public function createPatientStoresAValidPatientForTheCurrentTenantOnly(): void
    {
        $result = $this->manager(self::TENANT_SUNRISE)->createPatient([
            'mrn' => 'MRN-1005', 'first_name' => 'Test', 'last_name' => 'Created',
            'dob' => '1985-06-15', 'gender' => ' F ',
        ]);

        self::assertArrayHasKey('id', $result);
        $row = $this->manager(self::TENANT_SUNRISE)->getPatientById($result['id']);
        self::assertNotNull($row);
        self::assertSame(['1985-06-15', 'F', 'active'], [$row['dob'], $row['gender'], $row['status']]);
        self::assertNull($this->manager(self::TENANT_HARBOR)->getPatientById($result['id']));
    }

    #[Test]
    public function createPatientStoresNullForAnEmptyDobAndDefaultsGender(): void
    {
        $result = $this->manager(self::TENANT_SUNRISE)->createPatient([
            'mrn' => 'MRN-1006', 'first_name' => 'Test', 'last_name' => 'NoDob', 'dob' => '',
        ]);

        self::assertArrayHasKey('id', $result);
        $row = $this->manager(self::TENANT_SUNRISE)->getPatientById($result['id']);
        self::assertNotNull($row);
        self::assertNull($row['dob']);
        self::assertSame('O', $row['gender']);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function manager(int $tenantId): PatientManager
    {
        return new PatientManager($tenantId);
    }

    /**
     * Sorted MRNs only, so a failure never prints other patient fields (PII).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<string>
     */
    private function mrns(array $rows): array
    {
        $mrns = array_map(static fn (array $row): string => (string) ($row['mrn'] ?? ''), $rows);
        sort($mrns);

        return $mrns;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function assertAllRowsBelongTo(int $tenantId, array $rows): void
    {
        foreach ($rows as $row) {
            self::assertSame(
                $tenantId,
                (int) ($row['tenant_id'] ?? 0),
                sprintf('Cross-tenant leak: %s does not belong to tenant %d.', (string) ($row['mrn'] ?? '?'), $tenantId)
            );
        }
    }
}
