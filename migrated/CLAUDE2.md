# MedCare CRM — CLAUDE.md Explained (Documentation)

> **Documentation only.** This file explains the rules in [`CLAUDE.md`](./CLAUDE.md) for trainees and reviewers.
> Claude Code auto-loads only files named `CLAUDE.md`, so this file has **no effect** on Claude's behaviour.
> All data shown here is synthetic.

---

## 1. Project Context

| | Legacy | Migration target |
|---|---|---|
| Location | `training/` (`public/`, `classes/`, `includes/`, `config/`) | `training/migrated/` |
| Runtime | PHP 5.6 (`v5.7.2-legacy`) | PHP 8.3 + `declare(strict_types=1);` |
| DB layer | `mysql_*` wrapper in `config/db.php` (removed in PHP 7.0) | PDO with real prepared statements |
| Database | `medcare_legacy_XX` | `medcare_php8_XX` |

- **Per-trainee accounts (`traineeXX`)**: each trainee has their own MySQL user with access only to their own two databases. We never use `root` because:
  - it follows least privilege: a buggy migration script cannot drop someone else's schema.
  - it keeps trainees isolated, so one person's experiments don't corrupt shared data.
  - it reflects production practice, where application code never runs as a superuser.
- Further reading: `database/dbs.md`, `docs/architecture.md`, `docs/coding-standards.md`, `tickets/MED-10x_*.md`.

---

## 2. Rule 1 — Multi-Tenant Isolation

**What it means:** every query on `patients`, `appointments`, `invoices`, `payments` and `audit_logs` must filter by the authenticated clinic's `tenant_id`. Any `OR` conditions must be grouped in parentheses so they cannot escape that filter.

**Why:** each clinic (tenant) shares the same tables. If one query is missing its filter, one clinic can see another clinic's patients and invoices. That is a privacy breach, not just a bug.

**Real example (ticket MED-101):** `classes/PatientManager.php:38`

```php
// ❌ Legacy — AND binds tighter than OR, so this is parsed as:
// (tenant_id = 1 AND first_name LIKE ...) OR last_name LIKE ... OR mrn = ...
$sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
```

A search for `Chua` returns every patient named Chua in **every** clinic.

```php
<?php
declare(strict_types=1);

// ✅ Target — explicit tenant parameter, grouped OR, bound values
public function searchPatients(int $tenantId, string $keyword = ''): array
{
    $sql = 'SELECT id, tenant_id, mrn, first_name, last_name, status
              FROM patients
             WHERE tenant_id = :tenant_id';
    $params = [':tenant_id' => $tenantId];

    if ($keyword !== '') {
        $sql .= ' AND (first_name LIKE :kw1 OR last_name LIKE :kw2 OR mrn = :mrn)';
        $params[':kw1'] = '%' . $keyword . '%';
        $params[':kw2'] = '%' . $keyword . '%';
        $params[':mrn'] = $keyword;
    }

    $stmt = $this->pdo->prepare($sql . ' ORDER BY last_name, first_name');
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
```

> Named placeholders cannot be reused when `ATTR_EMULATE_PREPARES` is `false`, which is why the example uses `:kw1` and `:kw2`.

---

## 3. Rule 2 — PCI DSS & PII Protection

**What it means:** raw card numbers, `national_id`, and other unredacted PII (DOB, email, phone, clinical notes) must never appear in:
- application logs (`logs/app.log`),
- test output or fixtures,
- prompts pasted into Claude or any other AI tool.

**Why:** PCI DSS forbids storing full card numbers (PAN) in logs. Health data is regulated PII. Logs and chat transcripts are copied, backed up and shared, so data that lands there can't be pulled back.

**Real example:** `classes/BillingManager.php:89-94` passes the raw card number to `log_crm_event()` (`includes/helpers.php:88`), which `json_encode`s the whole context straight to disk.

```php
// ❌ Legacy
log_crm_event('info', 'Payment recorded', array(
    'invoice_id' => $invoice_id,
    'card_input' => $card_number,      // full PAN written to app.log
));
```

```php
// ✅ Target — redact before logging (and ideally redact centrally in the logger too)
$logger->info('Payment recorded', [
    'invoice_id' => $invoiceId,
    'card_last4' => $cardNumber !== '' ? substr($cardNumber, -4) : null,  // e.g. "1111"
]);
```

Redaction conventions:

| Field | Logged as |
|---|---|
| Card number | last 4 only, e.g. `**** **** **** 1111` |
| `national_id` | fully masked, e.g. `[REDACTED]` |
| Email | `j***@example.com` |
| Phone | `***-***-1234` |
| Clinical notes | never logged |

**Working with Claude:** when you share a bug report or log excerpt, replace real values with synthetic ones first (`patient_id=123`, `card=4111 **** **** 1111`).

---

## 4. Rule 3 — Database Access

**What it means:**
1. Use PDO with real (server-side) prepared statements: `PDO::ATTR_EMULATE_PREPARES => false`.
2. Wrap any write that touches more than one table in a transaction.

**Why:** server-side prepares stop SQL injection at the driver level, so the code no longer depends on `mysql_real_escape_string` being remembered everywhere. Transactions stop half-finished writes, such as a payment recorded against an invoice that was never updated.

```php
<?php
declare(strict_types=1);

// ✅ PDO bootstrap
$pdo = new PDO(
    'mysql:host=127.0.0.1;dbname=medcare_php8_XX;charset=utf8mb4',
    'traineeXX',
    $password,
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]
);
```

**Real example:** `BillingManager::recordPayment()` (`classes/BillingManager.php:56`) inserts into `payments`, then updates `invoices` as a separate statement. If the update fails, the payment is orphaned (see the comment at line 78).

```php
// ✅ Target — atomic payment recording
$this->pdo->beginTransaction();
try {
    $this->pdo->prepare('INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by)
                         VALUES (:t, :inv, :amt, :m, :ref, :u)')
              ->execute([':t' => $tenantId, ':inv' => $invoiceId, ':amt' => $amount,
                         ':m' => $method, ':ref' => $ref, ':u' => $userId]);

    $this->pdo->prepare('UPDATE invoices SET amount_paid = :paid, status = :status
                          WHERE id = :inv AND tenant_id = :t')
              ->execute([':paid' => $newPaid, ':status' => $newStatus, ':inv' => $invoiceId, ':t' => $tenantId]);

    $this->pdo->prepare('INSERT INTO audit_logs (tenant_id, user_id, action, entity_type, entity_id)
                         VALUES (:t, :u, :a, :et, :e)')
              ->execute([':t' => $tenantId, ':u' => $userId, ':a' => 'payment.recorded',
                         ':et' => 'invoice', ':e' => $invoiceId]);

    $this->pdo->commit();
} catch (Throwable $e) {
    $this->pdo->rollBack();
    throw $e;
}
```

> `audit_logs` columns match `database/schema_php8_tables.sql:132` (InnoDB, so it takes part in the transaction).

---

## 5. Engineering & Review Discipline

### 5.1 Cite exact `file:line`
Findings without a location are hard to verify. A good finding looks like this:

> `classes/PatientManager.php:38` — `OR` clauses are not parenthesised, so the keyword search ignores the `tenant_id` filter (MED-101).

### 5.2 Separate Confirmed Findings / Hypotheses / Missing Requirements

```markdown
## Confirmed Findings
- classes/BillingManager.php:93 — raw card number passed to log_crm_event(). Verified by reading the code.

## Hypotheses
- Overpayment may set status='paid' with amount_paid > total_due (classes/BillingManager.php:82). Not yet reproduced.

## Missing Requirements
- Ticket does not state whether partial refunds must create a negative payment row.
```

This keeps reviewers from treating guesses as facts and makes clear which open questions belong to the product owner.

### 5.3 Keep PHP 8.3 compatibility fixes separate from refactoring
Small, single-purpose commits are easier to review and to revert.

| Commit type | Examples from this codebase |
|---|---|
| **PHP 8 compat** | `function PatientManager()` → `__construct()` (`PatientManager.php:21`); remove `each()` (`:60`); declare `$last_query` instead of a dynamic property (`:52`); fix `$status != 0` comparison semantics (`:45`) |
| **Refactor** | Extract `PatientRepository` with PDO; introduce a `Logger` with central redaction |

Example messages:
```
fix(php8): replace PHP 4 constructors with __construct
refactor(patients): extract PatientRepository using PDO
```

### 5.4 Never claim tests passed without running them
"Tests pass" is only acceptable when the actual command output is attached, for example:

```
$ vendor/bin/phpunit --testdox
OK (12 tests, 34 assertions)
```

If tests could not be run (no DB or missing dependencies), say so explicitly.

---

## 6. Reviewer Checklist

- [ ] Every query on `patients` / `appointments` / `invoices` / `payments` / `audit_logs` filters on `tenant_id`.
- [ ] All `OR` conditions are wrapped in parentheses.
- [ ] No variables are interpolated into SQL; only bound parameters are used.
- [ ] PDO is configured with `ERRMODE_EXCEPTION` and `EMULATE_PREPARES => false`.
- [ ] Multi-table writes use `beginTransaction` / `commit` / `rollBack`.
- [ ] No raw card numbers, `national_id`, or unredacted PII appear in logs, tests, or fixtures.
- [ ] New files start with `declare(strict_types=1);`.
- [ ] PHP 8 compatibility changes and refactors are in separate commits.
- [ ] Findings cite `file:line` and are labelled Confirmed / Hypothesis / Missing Requirement.
- [ ] Test or static-analysis results include the actual command output.
