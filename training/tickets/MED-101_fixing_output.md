# MED-101 — Fixing Output

**Ticket**: Patient Search Leaks Other Clinics' Patients & Ignores "Pending" Status Filter
**File changed**: `classes/PatientManager.php` (`searchPatients()` only)
**Code executed?** No — the fix was applied but not run. See "Verification" below for the steps to run yourself.

---

## 1. Investigation trace

| Step | Location | Finding |
|------|----------|---------|
| Entry point | `public/patients.php:30-33` | `$_GET['q']` and `$_GET['status']` go straight into `$manager->searchPatients($keyword, $status)` |
| Business logic | `classes/PatientManager.php:31-66` | Builds raw SQL by concatenating strings. Both bugs are here. |
| DB layer | `config/db.php` | `db_query()` runs the SQL as-is. `db_escape()` escapes the values. No bug here. |
| Evidence | `logs/app.log` line 4 | `Search query returned 2 rows for tenant_id=1 keyword="Chua" (expected 1; tenant_id=2 row leaked)` |
| Rule | `docs/architecture.md` §Critical Boundaries #1 | Every `patients` query MUST be scoped to the logged-in user's `tenant_id`. |

---

## 2. Bug 1 — Cross-tenant leak (operator precedence)

### Root cause
SQL generated for tenant 1 searching `"Chua"`:

```sql
-- BEFORE
WHERE tenant_id = 1
  AND first_name LIKE '%Chua%'
   OR last_name  LIKE '%Chua%'
   OR mrn = 'Chua'
```

In SQL, `AND` is evaluated before `OR`, so MySQL reads it as:

```sql
(tenant_id = 1 AND first_name LIKE '%Chua%') OR (last_name LIKE '%Chua%') OR (mrn = 'Chua')
```

The `last_name` and `mrn` conditions do not check `tenant_id` at all, so `MRN-2001` Liam Chua (`tenant_id = 2`) is returned.

### Fix
Put parentheses around the OR conditions. `db_escape()` is still used.

```sql
-- AFTER
WHERE tenant_id = 1
  AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua')
```

---

## 3. Bug 2 — `status=pending` filter ignored (loose comparison)

### Root cause
```php
if ($status != '' && $status != 0) {
```
`$status != 0` compares a string with an integer:

| `$status` | PHP 5.6 `$status != 0` | PHP 8.x `$status != 0` |
|-----------|------------------------|------------------------|
| `'pending'` | **FALSE** (`'pending'` is converted to `0`) → filter skipped | TRUE → filter applied |
| `'active'` | **FALSE** → filter skipped | TRUE → filter applied |
| `'0'` | FALSE → filter skipped | FALSE → filter skipped |

On PHP 5.6 the status filter could never apply, so every status was returned. On PHP 8 it behaves differently. This breaks the acceptance criterion "identical on PHP 5.6 and PHP 8.3".

### Fix
```php
if ((string)$status !== '' && (string)$status !== '0') {
```
This uses a strict string comparison, so PHP never converts the value to a number. The `(string)` cast makes `null` (no `status` parameter in the URL) and integer `0` behave the same as `''` and `'0'`.

| `$status` | Filter applied? (PHP 5.6 **and** 8.3) |
|-----------|---------------------------------------|
| `null` (param absent) | No — all statuses |
| `''` | No — all statuses |
| `'0'` (legacy bookmark) | No — all statuses |
| `0` (int) | No — all statuses |
| `'pending'` | Yes — `AND status = 'pending'` |
| `'active'` / `'inactive'` | Yes |

---

## 4. Diff

```diff
--- a/classes/PatientManager.php
+++ b/classes/PatientManager.php
@@ searchPatients()
     /**
      * Search patients by keyword and optional status filter.
-     * BUG (MED-101): Operator precedence error in WHERE clause leaks patients from other tenants!
-     *   "WHERE tenant_id = 1 AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%'"
-     *   returns rows where last_name matches REGARDLESS of tenant_id!
+     * FIXED (MED-101): keyword OR-conditions are grouped in parentheses so the
+     *   tenant_id scope applies to every branch, and the status filter uses strict
+     *   string comparison so it behaves identically on PHP 5.6 and PHP 8.x.
      */
@@
         if ($keyword != '') {
             $safe = db_escape($keyword);
-            // INTENTIONAL BUG: Missing parentheses around OR conditions -> cross-tenant leak!
-            $sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
+            // MED-101: OR conditions grouped in parentheses so tenant_id scopes all of them.
+            $sql .= " AND (first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "')";
         }
 
-        // INTENTIONAL PHP 8.0 COMPARISON TRAP:
-        // Legacy callers sometimes pass '0' or '' meaning "all statuses", or pass 'pending'/'active'.
-        // In PHP 5.6: ('pending' == 0) is TRUE, so filtering by status='pending' was accidentally skipped!
-        // In PHP 8.0: ('pending' == 0) is FALSE, changing runtime behaviour!
-        if ($status != '' && $status != 0) {
+        // MED-101: Legacy callers pass '' or '0' (or omit the param -> null) meaning "all statuses".
+        // Strict string comparison avoids the loose ('pending' == 0) trap, which is TRUE on
+        // PHP 5.6 and FALSE on PHP 8.0, so behaviour is now identical across versions.
+        if ((string)$status !== '' && (string)$status !== '0') {
             $sql .= " AND status = '" . db_escape($status) . "'";
         }
```

No new logic was added. Only the WHERE-clause grouping and the comparison operator changed, plus the comments.

---

## 5. Acceptance criteria check (expected results — not executed)

| Criterion | Expected after fix |
|-----------|--------------------|
| Search `"Chua"` as tenant 1 → only `MRN-1001` (1 row) | ✅ The tenant scope now covers every OR condition, so `MRN-2001` (tenant 2) is excluded |
| `status=pending` as tenant 1 → only `MRN-1003` | ✅ The filter is now applied on both PHP versions |
| `status=''` / `status='0'` → all statuses for current tenant | ✅ Still treated as "all statuses" |
| Identical on PHP 5.6 and 8.3 | ✅ Strict string comparison never converts to a number |
| Automated regression tests | ⚠️ **Not added.** The instruction was to fix the bug only. See follow-ups. |

---

## 6. Deliberately avoided (compared with `patches/flawed_ai_patch_MED-101.diff`)
- Did **not** remove the `tenant_id` scope. The flawed patch used `WHERE 1=1`, which leaks every tenant.
- Did **not** remove `db_escape()`. The flawed patch interpolates `$keyword`/`$status` directly, which allows SQL injection.
- Did **not** rename columns (`clinic_id` does not exist) or change `ORDER BY`.
- Did **not** refactor `each()`, the PHP 4 constructor, or the dynamic property. Those belong to PHP 8 migration work, not this bug.

## 7. Out of scope / follow-ups
1. **Regression tests (ticket acceptance criterion).** Add PHPUnit tests for `searchPatients()`:
   - tenant 1 + `"Chua"` → 1 row, all rows `tenant_id = 1`
   - tenant 1 + `MRN-2001` → 0 rows
   - tenant 1 + `status=pending` → only `MRN-1003`
   - tenant 1 + `status` in `''`, `'0'`, `null` → all tenant 1 rows, no other tenant
2. `public/patients.php:30-31`: undefined index on `$_GET['q']`/`$_GET['status']` (Warning on PHP 8).
3. `createPatient()` logs the full payload, including `national_id` and `address`. This is a PII hazard under `docs/architecture.md` rule #2, and `logs/app.log` line 3 already contains such data.

## 8. Verification (for you to run)
```bash
php -l classes/PatientManager.php
```
Log in as `admin_sunrise` (tenant 1), then:
- `public/patients.php?q=Chua` → 1 row: `MRN-1001`
- `public/patients.php?status=pending` → 1 row: `MRN-1003`
- `public/patients.php?status=` and `?status=0` → all tenant 1 patients, Tenant column always `1`
- Repeat on both the PHP 5.6 and PHP 8.3 containers. The results should be the same.
