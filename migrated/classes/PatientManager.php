<?php

declare(strict_types=1);

/**
 * PatientManager (migrated to PHP 8.3 / PDO).
 *
 * PHP 5.6 -> 8.3 changes:
 *  - PHP 4-style constructor PatientManager() -> __construct() (old style removed in PHP 8.0).
 *  - `var $tenant_id` -> typed, private readonly int $tenantId.
 *  - Undeclared dynamic property $this->last_query (deprecated in PHP 8.2)
 *    -> declared `private ?string $lastQuery = null`.
 *  - each() loop (removed in PHP 8.0) -> foreach.
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed in PHP 7.0) -> db_fetch_one().
 *  - Concatenated, db_escape()d SQL -> PDO prepared statements with bound parameters.
 *  - Undefined array index reads on $data -> null-safe field() helper.
 *  - Class constants are typed (PHP 8.3 typed class constants; composer.json: php ^8.3).
 *  - dob / gender are trimmed like every other field, so ' M' or a padded date
 *    are not rejected or stored with stray whitespace.
 *
 * Ticket MED-101:
 *  - BUG 1 (cross-tenant leak): keyword OR-conditions are grouped in parentheses and
 *    every value is bound, so tenant_id = :tenant_id scopes every branch and a crafted
 *    keyword cannot break out of the tenant scope.
 *  - BUG 2 (loose comparison): the status filter uses strict string comparison, so
 *    behaviour is identical on PHP 5.6 and 8.x ('' / '0' / omitted = all statuses).
 *
 * Input validation in createPatient() (new; the legacy code inserted anything):
 *  - mrn, first_name and last_name are required.
 *  - dob, when given, must be a real YYYY-MM-DD date between 1900-01-01 and today.
 *
 * PII / PCI DSS: createPatient() no longer logs the raw request payload
 * (national_id, address, phone, email); only tenant and patient ids are logged.
 *
 * Caching (Redis, classes/RedisCache.php, config/redis.php):
 *  - searchPatients() results are cached per tenant (scope 'patients'), keyed by a
 *    hash of the SQL and bound values. A failed query is never cached.
 *  - createPatient() invalidates the tenant's 'patients' scope after the insert.
 *  - getPatientById() is NOT cached: it returns SELECT * including national_id,
 *    which must not be copied into Redis.
 *
 * Events (RabbitMQ, classes/EventOutbox.php, config/rabbitmq.php):
 *  - createPatient() writes a 'patient.created' event (tenant_id and patient_id
 *    only) to event_outbox in the SAME transaction as the insert, then publishes
 *    it after COMMIT. If RabbitMQ is down, bin/outbox-relay.php sends it later.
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

class PatientManager
{
    /** Values of patients.gender (ENUM('M','F','O') in schema_php8_tables.sql). */
    private const array GENDERS = ['M', 'F', 'O'];

    /** Default for a missing gender: matches the column default in the schema. */
    private const string DEFAULT_GENDER = 'O';

    /** Status values that legacy callers / bookmarks use to mean "all statuses". */
    private const array ALL_STATUSES = ['', '0'];

    /** Earliest accepted date of birth (YYYY-MM-DD, compared as a string). */
    private const string MIN_DOB = '1900-01-01';

    /** RedisCache scope of patient search results. */
    private const string CACHE_SCOPE = 'patients';

    /** RabbitMQ event published after a patient is created. */
    private const string EVENT_CREATED = 'patient.created';

    private readonly int $tenantId;

    /** Last SQL built by searchPatients() (placeholders only, never bound values). */
    private ?string $lastQuery = null;

    private readonly RedisCache $cache;

    private readonly RabbitMqQueue $events;

    /**
     * Existing callers keep using `new PatientManager($tenantId)`: the cache and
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

    public function getLastQuery(): ?string
    {
        return $this->lastQuery;
    }

    /**
     * Search the current tenant's patients by keyword (first name, last name or exact
     * MRN) and an optional status filter.
     *
     * Business rules preserved from the legacy version:
     *  - Keyword matches first_name / last_name with LIKE '%keyword%' or mrn exactly.
     *  - Status '', '0' or omitted (null) means "all statuses" (legacy bookmarks).
     *  - Ordered by last_name, first_name; each row gains a 'full_name' key.
     *
     * @param string|null     $keyword null is accepted for legacy callers that pass a
     *                                 raw request value (public/patients.php now
     *                                 normalises $_GET['q'] to a string itself).
     * @param string|int|null $status  same for $_GET['status']; int 0 = all statuses.
     * @return list<array<string, mixed>>
     */
    public function searchPatients(?string $keyword = '', string|int|null $status = ''): array
    {
        $keyword = (string) $keyword;
        $status  = (string) $status;

        $sql = 'SELECT id, tenant_id, mrn, first_name, last_name, dob, gender, phone, email, '
             . 'insurance_provider, status '
             . 'FROM patients '
             . 'WHERE tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($keyword !== '') {
            // MED-101 BUG 1: the OR conditions are grouped so tenant_id scopes all of them.
            // Native prepares (ATTR_EMULATE_PREPARES = false) do not allow reusing a
            // named placeholder, so each occurrence gets its own name.
            $sql .= ' AND (first_name LIKE :kw_first OR last_name LIKE :kw_last OR mrn = :kw_mrn)';
            $params['kw_first'] = '%' . $keyword . '%';
            $params['kw_last']  = '%' . $keyword . '%';
            $params['kw_mrn']   = $keyword;
        }

        // MED-101 BUG 2: strict comparison. In PHP 5.6 'pending' == 0 was TRUE, which
        // dropped the filter; the intended "all statuses" values are '' and '0' only.
        if (!in_array($status, self::ALL_STATUSES, true)) {
            $sql .= ' AND status = :status';
            $params['status'] = $status;
        }

        $sql .= ' ORDER BY last_name ASC, first_name ASC';

        $this->lastQuery = $sql;

        // Cached per tenant; the key is a hash of the exact SQL and bound values.
        // serialize() (not json_encode) so invalid UTF-8 keywords cannot collide.
        $rows = $this->cache->rememberForTenant(
            $this->tenantId,
            self::CACHE_SCOPE,
            $sql . "\n" . serialize($params),
            static function () use ($sql, $params): ?array {
                $stmt = db_query($sql, $params);

                return $stmt === false ? null : db_fetch_all($stmt);
            }
        ) ?? [];

        $formatted = [];
        foreach ($rows as $patient) {
            $patient['full_name'] = $patient['first_name'] . ' ' . $patient['last_name'];
            $formatted[] = $patient;
        }

        return $formatted;
    }

    /**
     * Fetch one patient of the current tenant, or null if it does not exist or
     * belongs to another tenant.
     *
     * @return array<string, mixed>|null
     */
    public function getPatientById(int $patientId): ?array
    {
        $sql = 'SELECT * FROM patients WHERE id = :id AND tenant_id = :tenant_id LIMIT 1';

        return db_fetch_one(db_query($sql, [
            'id'        => $patientId,
            'tenant_id' => $this->tenantId,
        ]));
    }

    /**
     * Create a patient for the current tenant.
     *
     * Return contract unchanged: ['id' => int] on success, ['error' => string] on failure.
     *
     * @param array<string, mixed> $data Typically $_POST.
     * @return array{id: int}|array{error: string}
     */
    public function createPatient(array $data): array
    {
        $mrn        = sanitize_input(self::field($data, 'mrn'));
        $firstName  = sanitize_input(self::field($data, 'first_name'));
        $lastName   = sanitize_input(self::field($data, 'last_name'));
        $dob        = sanitize_input(self::field($data, 'dob'));
        $gender     = sanitize_input(self::field($data, 'gender'));
        $nationalId = sanitize_input(self::field($data, 'national_id'));
        $phone      = sanitize_input(self::field($data, 'phone'));
        $email      = sanitize_input(self::field($data, 'email'));
        $address    = sanitize_input(self::field($data, 'address'));
        $insurance  = sanitize_input(self::field($data, 'insurance_provider'));
        $policyNo   = sanitize_input(self::field($data, 'insurance_policy_no'));

        // Required: the columns are NOT NULL and (tenant_id, mrn) is unique; the legacy
        // code silently inserted '' for a missing MRN or name.
        if ($mrn === '' || $firstName === '' || $lastName === '') {
            return ['error' => 'MRN, first name and last name are required'];
        }

        // Validation now runs on the raw input. The legacy code validated the
        // db_escape()d value, so an escaped character could change the outcome.
        if ($email !== '' && !validate_email_legacy($email)) {
            return ['error' => 'Invalid email format'];
        }
        if ($phone !== '' && !validate_phone_legacy($phone)) {
            return ['error' => 'Invalid phone format'];
        }

        // The session sql_mode is non-strict (config/db.php), so MySQL would store an
        // invalid date as '0000-00-00' without an error. Reject it here instead.
        if ($dob !== '' && !self::isValidDob($dob)) {
            return ['error' => 'Invalid date of birth (expected YYYY-MM-DD)'];
        }

        // Legacy stored '' (invalid ENUM value, silently accepted in non-strict
        // sql_mode) for a missing or unknown gender. Missing -> the schema default 'O';
        // an unknown value is rejected instead of being stored as ''.
        if ($gender === '') {
            $gender = self::DEFAULT_GENDER;
        } elseif (!in_array($gender, self::GENDERS, true)) {
            return ['error' => 'Invalid gender'];
        }

        $sql = 'INSERT INTO patients '
             . '(tenant_id, mrn, first_name, last_name, dob, gender, national_id, phone, email, '
             . 'address, insurance_provider, insurance_policy_no, status) '
             . 'VALUES (:tenant_id, :mrn, :first_name, :last_name, :dob, :gender, :national_id, '
             . ':phone, :email, :address, :insurance_provider, :insurance_policy_no, :status)';

        $params = [
            'tenant_id'           => $this->tenantId,
            'mrn'                 => $mrn,
            'first_name'          => $firstName,
            'last_name'           => $lastName,
            // Unknown DOB: NULL (dob is DATE DEFAULT NULL) instead of the zero date
            // '0000-00-00', which MariaDB / MySQL strict modes (NO_ZERO_DATE) reject.
            'dob'                 => $dob !== '' ? $dob : null,
            'gender'              => $gender,
            'national_id'         => $nationalId,
            'phone'               => $phone,
            'email'               => $email,
            'address'             => $address,
            'insurance_provider'  => $insurance,
            'insurance_policy_no' => $policyNo,
            'status'              => 'active',
        ];

        $outboxId = null;

        try {
            // One transaction: the patient.created event (outbox row) exists
            // exactly when the patient does.
            $newId = db_transaction(function () use ($sql, $params, &$outboxId): ?int {
                if (db_query($sql, $params) === false) {
                    return null; // e.g. duplicate MRN: nothing was written
                }

                $id = db_last_insert_id();

                if ($this->events->isEnabled()) {
                    $outboxId = EventOutbox::record($this->tenantId, self::EVENT_CREATED, [
                        'patient_id' => $id,
                    ]);
                }

                return $id;
            });
        } catch (Throwable $e) {
            // Rolled back by db_transaction(). Exception class only: no PII.
            log_crm_event('error', 'Patient creation failed and was rolled back', [
                'tenant_id' => $this->tenantId,
                'error'     => $e::class,
            ]);
            $newId = null;
        }

        if ($newId === null) {
            return ['error' => 'Failed to create patient'];
        }

        // PII / PCI DSS: the legacy call logged the full payload (national_id, address,
        // phone, email). Log identifiers only.
        log_crm_event('info', 'Patient created', [
            'tenant_id'  => $this->tenantId,
            'patient_id' => $newId,
        ]);

        // After COMMIT: new searches must see the patient; publish the event now
        // (if RabbitMQ is down it stays in the outbox for bin/outbox-relay.php).
        $this->cache->invalidateTenant($this->tenantId, self::CACHE_SCOPE);
        if ($outboxId !== null) {
            EventOutbox::dispatch($this->events, $this->tenantId, [$outboxId]);
        }

        return ['id' => $newId];
    }

    /**
     * A real calendar date in YYYY-MM-DD form (what <input type="date"> sends),
     * not before MIN_DOB and not in the future.
     */
    private static function isValidDob(string $dob): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);

        // The round trip rejects overflow dates such as 2020-02-30 (-> 2020-03-01).
        if ($date === false || $date->format('Y-m-d') !== $dob) {
            return false;
        }

        return $dob >= self::MIN_DOB && $date <= new DateTimeImmutable('today');
    }

    /**
     * Read a scalar form field as a string. A missing key, null or a non-scalar value
     * (e.g. field[]=x in $_POST) becomes '' instead of a PHP 8 warning or TypeError.
     *
     * @param array<string, mixed> $data
     */
    private static function field(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
