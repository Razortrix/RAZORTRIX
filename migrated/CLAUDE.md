# MedCare CRM — Claude Project Instructions

## Project Context
- Legacy source: `legacy-project/training/` (MedCare CRM `v5.7.2-legacy`, PHP 5.6, MySQL 5.7 / MariaDB 12).
- Migration target: `migrated/` running **PHP 8.3** with `declare(strict_types=1);` and **PDO**.
- Database: Each trainee uses `traineeXX` with `medcare_legacy_XX` (legacy) and `medcare_php8_XX` (target). Never use `root`.

## Non-Negotiable Security & Compliance Rules
1. **Multi-Tenant Isolation**: Every SQL query on `patients`, `appointments`, `invoices`, `payments`, and `audit_logs` MUST scope strictly to `tenant_id` with proper parentheses around `OR` conditions.
2. **PCI DSS & PII Protection**: Never include raw card numbers, `national_id`, or unredacted PII in prompts, logs, or test outputs. Fix any logger calls that dump raw payloads.
3. **Database Access**: Use PDO prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`) and transactions (`beginTransaction` / `commit` / `rollBack`) for multi-table writes.
4. **Password Hashing**: Use `password_verify()` and `auth_hash_password()` (`includes/auth.php`: `PASSWORD_BCRYPT`, cost 12, matching `database/seed_php8_tables.sql`). Never use `md5()`/`sha1()` for passwords. Login must not rewrite `users.password_hash`, so stored credentials stay intact.

## Engineering & Review Discipline
- Cite exact `file:line` references for all findings.
- Separate **Confirmed Findings** from **Hypotheses** and **Missing Requirements**.
- Keep PHP 8.3 compatibility fixes separate from structural refactoring commits.
- Never claim tests or static analysis passed unless you ran them and observed the output.