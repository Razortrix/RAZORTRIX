<?php

declare(strict_types=1);

/**
 * Authentication & Multi-Tenant Session Helpers (migrated to PHP 8.3 / PDO).
 *
 * PHP 5.x -> 8.x changes:
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed in PHP 7.0) -> db_query()
 *    with bound parameters + db_fetch_one() from config/db.php.
 *  - SQL built by concatenating db_escape()d input -> PDO prepared statement.
 *  - md5() password comparison removed entirely -> password_verify() against the
 *    bcrypt hashes stored in the PHP 8 target database (medcare_php8_XX,
 *    database/schema_php8_tables.sql + seed_php8_tables.sql: VARCHAR(255),
 *    password_hash(..., PASSWORD_BCRYPT) at cost 12).
 *  - Stored password hashes are READ ONLY here: login never rewrites
 *    users.password_hash (no rehash-on-login), so existing credentials stay
 *    exactly as they are in the database.
 *  - Session id is regenerated on login (session fixation).
 *
 * Public function names and return contracts are unchanged, so callers in
 * public/*.php keep working.
 */

require_once __DIR__ . '/../config/db.php';

/**
 * Hashing policy, matching the hashes stored in medcare_php8_XX.users.
 * Use auth_hash_password() whenever a new password hash has to be produced.
 */
const AUTH_PASSWORD_ALGO    = PASSWORD_BCRYPT;
const AUTH_PASSWORD_OPTIONS = ['cost' => 12];

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Verify credentials and, on success, populate the session.
 *
 * Accepts raw request values (e.g. $_POST['password'] may be missing or an
 * array): anything that is not a non-empty string is a failed login rather
 * than a TypeError.
 */
function authenticate_user(mixed $username, mixed $password): bool
{
    if (!is_string($username) || !is_string($password) || $username === '' || $password === '') {
        return false;
    }

    $user = db_fetch_one(db_query(
        'SELECT id, tenant_id, username, full_name, role, email, password_hash '
        . 'FROM users '
        . 'WHERE username = ? AND is_active = 1 '
        . 'LIMIT 1',
        [$username]
    ));

    if ($user === null) {
        // Spend comparable time when the user does not exist (username enumeration).
        static $dummyHash = null;
        $dummyHash ??= auth_hash_password('medcare-dummy-password');
        password_verify($password, $dummyHash);
        return false;
    }

    // password_verify() only accepts crypt()-format hashes (bcrypt / argon2);
    // a legacy unsalted MD5 digest, or any other value, never matches.
    if (!password_verify($password, (string) $user['password_hash'])) {
        return false;
    }

    $userId   = (int) $user['id'];
    $tenantId = (int) $user['tenant_id'];

    // Prevent session fixation: new id once the user is authenticated.
    session_regenerate_id(true);

    $_SESSION['user_id']   = $userId;
    $_SESSION['tenant_id'] = $tenantId;
    $_SESSION['username']  = (string) $user['username'];
    $_SESSION['full_name'] = (string) $user['full_name'];
    $_SESSION['role']      = (string) $user['role'];

    // New CSRF token per login: a token issued before authentication is not reused.
    unset($_SESSION['csrf_token']);

    // Only last_login is written; password_hash is left untouched.
    db_query(
        'UPDATE users SET last_login = NOW() WHERE id = ? AND tenant_id = ?',
        [$userId, $tenantId]
    );

    return true;
}

/**
 * Produce a password hash with the project's hashing policy
 * (bcrypt, cost 12 — same format as the hashes already in the database).
 */
function auth_hash_password(string $password): string
{
    return password_hash($password, AUTH_PASSWORD_ALGO, AUTH_PASSWORD_OPTIONS);
}

function require_login(): void
{
    if (current_user_id() <= 0 || current_tenant_id() <= 0) {
        header('Location: index.php');
        exit;
    }
}

function current_tenant_id(): int
{
    return isset($_SESSION['tenant_id']) ? (int) $_SESSION['tenant_id'] : 0;
}

function current_user_id(): int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
}

function current_user_role(): string
{
    return isset($_SESSION['role']) ? (string) $_SESSION['role'] : '';
}

/**
 * Per-session CSRF token. Put it in every state-changing form as
 * <input type="hidden" name="csrf_token" value="...">, then check it with csrf_verify().
 */
function csrf_token(): string
{
    $token = $_SESSION['csrf_token'] ?? null;

    if (!is_string($token) || strlen($token) !== 64) {
        $token = bin2hex(random_bytes(32));
        $_SESSION['csrf_token'] = $token;
    }

    return $token;
}

/**
 * Constant-time check of a submitted CSRF token against the session token.
 * Accepts the raw request value: missing, array-valued or empty means invalid.
 */
function csrf_verify(mixed $submitted): bool
{
    $expected = $_SESSION['csrf_token'] ?? null;

    return is_string($expected)
        && $expected !== ''
        && is_string($submitted)
        && hash_equals($expected, $submitted);
}
