# MED-102 — Fixing Output

**Ticket**: Add Follow-Up Appointment Summary & Cross-Tenant Validation
**File changed**: `public/appointments.php` (only the `action=schedule` POST handler)
**Code executed?** No. The fix is applied but has not been run. Section 7 lists the steps to verify it.

---

## 1. Scope decision

MED-102 is a **change request** with two parts:

| Part | Type | Done? |
|------|------|-------|
| (a) Summary bar (total scheduled, projected fees) + `follow_up` quick filter | New feature (new logic) | ❌ **Not done.** The instruction was to fix bugs only and add no new logic, and the open business questions (§5) block it. |
| (b) `POST action=schedule` does not check that `patient_id` / `doctor_id` belong to the logged-in tenant | Security bug (tenant isolation) | ✅ **Fixed** |

> Files reviewed: `public/appointments.php` (the ticket's "Related File", where the bug is), `public/patients.php`, `classes/PatientManager.php`, `config/db.php`, `logs/app.log`, `docs/architecture.md`. Only `public/appointments.php` was changed.

---

## 2. Investigation trace

| Step | Location | Finding |
|------|----------|---------|
| Entry point | `public/appointments.php:15-21` | `patient_id` and `doctor_id` come from `$_POST`. They are cast to `int` but never checked for ownership. |
| Flagged in code | `public/appointments.php:23` (before) | `// Note: Missing check that $patient_id and $doctor_id belong to $tenant_id!` |
| Insert | `public/appointments.php:24-26` (before) | Inserts `tenant_id = <session tenant>` with **any** `patient_id` / `doctor_id`. |
| Schema | `database/schema.sql` | `patients.tenant_id` and `users.tenant_id` exist. The FKs on `appointments` only check that the IDs **exist**, not that they belong to the tenant. |
| Rule | `docs/architecture.md` §Critical Boundaries #1 | Every query on `appointments` / `patients` MUST be scoped to the logged-in user's `tenant_id`. |
| DB helpers reused | `config/db.php` | `db_query()`, `db_fetch_all()`. No new helpers added. |

---

## 3. Root cause

A Sunrise Family Clinic user (`tenant_id = 1`) can POST:

```
action=schedule&patient_id=<Harborview patient id>&doctor_id=<Harborview doctor id>&...
```

The INSERT stores an appointment under tenant 1 that points to another clinic's patient and doctor. The listing query then joins `patients` / `users` by ID only (`JOIN patients p ON p.id = a.patient_id`), so **tenant 1 can now see the other clinic's patient MRN and name, and that clinic's doctor's name**. This is a cross-tenant data leak and an integrity problem.

---

## 4. Fix

Before the INSERT, a single query counts how many rows match the submitted patient ID and doctor ID **within the logged-in tenant**. If either count is not exactly 1, the insert is skipped and the user gets an error notice.

```diff
--- a/public/appointments.php
+++ b/public/appointments.php
@@ if ($_SERVER['REQUEST_METHOD'] == 'POST' && $_POST['action'] == 'schedule') {
     $fee         = (float)$_POST['consultation_fee'];
 
-    // Note: Missing check that $patient_id and $doctor_id belong to $tenant_id!
-    $sql = "INSERT INTO appointments "
-         . "(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) "
-         . "VALUES ($tenant_id, $patient_id, $doctor_id, '$appt_date', '$visit_type', 'scheduled', '$complaint', $fee)";
-
-    if (db_query($sql)) {
-        $notice = 'Appointment scheduled.';
-    } else {
-        $notice = 'Could not schedule appointment.';
-    }
+    // MED-102: Verify $patient_id and $doctor_id belong to the logged-in $tenant_id before inserting.
+    $owned = db_fetch_all(db_query(
+        "SELECT (SELECT COUNT(*) FROM patients WHERE id = $patient_id AND tenant_id = $tenant_id) AS patient_ok, "
+      . "(SELECT COUNT(*) FROM users WHERE id = $doctor_id AND tenant_id = $tenant_id) AS doctor_ok"
+    ));
+
+    if (empty($owned) || (int)$owned[0]['patient_ok'] !== 1 || (int)$owned[0]['doctor_ok'] !== 1) {
+        $notice = 'Could not schedule appointment: invalid patient or doctor.';
+    } else {
+        $sql = "INSERT INTO appointments "
+             . "(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) "
+             . "VALUES ($tenant_id, $patient_id, $doctor_id, '$appt_date', '$visit_type', 'scheduled', '$complaint', $fee)";
+
+        if (db_query($sql)) {
+            $notice = 'Appointment scheduled.';
+        } else {
+            $notice = 'Could not schedule appointment.';
+        }
+    }
 }
```

### Why this is safe
- `$patient_id`, `$doctor_id` and `$tenant_id` are all integers (`(int)` casts on lines 16-17; `current_tenant_id()`), so the check adds no SQL-injection risk.
- `(int)... !== 1` is a strict integer comparison. It behaves the same on PHP 5.6 and PHP 8.x (the same loose-comparison lesson as MED-101).
- If the check query fails, `db_fetch_all()` returns `[]`, so `empty($owned)` blocks the insert. **The check fails closed.**
- It uses the existing `db.php` wrapper rather than PDO. This keeps it consistent with the rest of the legacy page until migration (see open question 3).
- The INSERT statement itself is unchanged.

---

## 5. Open questions (block part (a); need Product/Ops answers)

1. **Projected fee summary:** should `cancelled` / `no_show` appointments be excluded? (Ticket says "scheduled appointments", which suggests `status = 'scheduled'` only. Needs confirmation.)
2. **Visibility:** should doctors see only their own appointments, or every appointment in the clinic? (Today the listing shows all appointments for the tenant.)
3. **Data access:** should this use PDO directly, or stay on `db.php` until the migration? (This fix stays on `db.php`.)
4. *(Raised during the fix)* Should `doctor_id` also be limited to `users.role = 'doctor'` and `is_active = 1`? The ticket only asks for a tenant check, so this was **not** added.

---

## 6. Out of scope / noticed but not changed
- `public/appointments.php:15`: `$_POST['action']` gives an undefined-index warning on PHP 8 when the field is missing.
- `appointment_date` / `visit_type` are only escaped, not validated (`visit_type` is an ENUM, and the DB runs with non-strict `sql_mode`, so invalid values are stored silently as `''`).
- Regression tests for the schedule tenant check are not added. Suggested cases:
  - tenant 1 + tenant-1 patient + tenant-1 doctor → inserted
  - tenant 1 + tenant-2 patient → rejected, no row inserted
  - tenant 1 + tenant-2 doctor → rejected, no row inserted
  - tenant 1 + non-existent patient/doctor ID → rejected

---

## 7. Verification (for you to run)
```bash
php -l public/appointments.php
```
Log in as `admin_sunrise` (tenant 1) and POST to `public/appointments.php`:
1. `action=schedule` with a tenant-1 patient and tenant-1 doctor → "Appointment scheduled.", and the row appears in the list.
2. Same request but with a **tenant-2** `patient_id` → "Could not schedule appointment: invalid patient or doctor." and no new row in `appointments`.
3. Same request but with a **tenant-2** `doctor_id` → same rejection, no new row.
4. `patient_id=99999` (does not exist) → same rejection.
5. Repeat on PHP 5.6 and PHP 8.3. The results should be the same.

SQL check after the tests:
```sql
SELECT a.id, a.tenant_id, p.tenant_id AS patient_tenant, u.tenant_id AS doctor_tenant
FROM appointments a
JOIN patients p ON p.id = a.patient_id
JOIN users u ON u.id = a.doctor_id
WHERE a.tenant_id <> p.tenant_id OR a.tenant_id <> u.tenant_id;
-- Expect: 0 rows created by the test run
```
