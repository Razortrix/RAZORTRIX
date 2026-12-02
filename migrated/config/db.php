<?php

declare(strict_types=1);

/**
 * MedCare CRM - Database Access Layer (PHP 8.3 / PDO)
 *
 * Replaces the removed mysql_* extension with PDO (pdo_mysql), compatible
 * with MySQL 5.7+ and MariaDB.
 *
 * - Real server-side prepared statements (PDO::ATTR_EMULATE_PREPARES = false).
 * - Exceptions internally (PDO::ERRMODE_EXCEPTION); db_query() keeps the legacy
 *   "return false on failure" contract so existing callers continue to work.
 * - Fetched values are returned as strings, exactly like mysql_fetch_assoc(),
 *   so legacy callers (and strict_types string parameters) keep working.
 * - Errors are logged WITHOUT the SQL text or bound values, so patient PII,
 *   national_id and card data never reach the logs.
 *
 * Legacy -> PDO mapping:
 *   mysql_query($sql)        -> db_query($sql, $params)
 *   mysql_fetch_assoc($res)  -> db_fetch_assoc($res)
 *   mysql_num_rows($res)     -> db_num_rows($res)
 *   mysql_insert_id()        -> db_last_insert_id()
 *   mysql_affected_rows()    -> db_affected_rows()
 *   mysql_real_escape_string -> db_escape()  (deprecated: bind parameters instead)
 *
 * New code should pass parameters to db_query() / db_fetch_*() instead of
 * concatenating db_escape()d values into SQL.
 */

require_once __DIR__ . '/config.php';

/**
 * Return the shared PDO connection, creating it on first use.
 *
 * @throws RuntimeException when the connection cannot be established.
 */
function db_connect(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    // getenv() returns false when a variable is unset; normalise to ''.
    $host = trim((string) DB_HOST);
    $port = trim((string) DB_PORT);
    $name = trim((string) DB_NAME);

    // Legacy mysql_connect() accepted "host:port" in DB_HOST; PDO does not.
    if ($port === '' && substr_count($host, ':') === 1) {
        [$host, $port] = explode(':', $host, 2);
    }

    if ($host === '' || $name === '') {
        error_log('[DB ERROR] Connection failed: DB_HOST / DB_NAME not configured');
        throw new RuntimeException('Database connection failed.');
    }

    $dsn = 'mysql:host=' . $host;
    if ($port !== '') {
        $dsn .= ';port=' . (int) $port;
    }
    $dsn .= ';dbname=' . $name . ';charset=utf8mb4';

    $options = [
        PDO::ATTR_ERRMODE                => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE     => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES       => false,
        // Legacy mysql_* returned every column as a string; keep that contract.
        PDO::ATTR_STRINGIFY_FETCHES      => true,
        // mysql_query() was buffered: needed for rowCount() on SELECT and for
        // issuing a new query before the previous result is fully read.
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        // Block stacked queries ("...; DROP TABLE") via legacy concatenated SQL.
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        // Fail fast (default is 60s). Without it a slow server outlasts
        // max_execution_time, PHP aborts inside the catch below, and the
        // uncaught PDOException trace (DSN host + DB user) lands in the log.
        PDO::ATTR_TIMEOUT                => 5,
    ];

    try {
        $pdo = new PDO($dsn, (string) DB_USER, (string) DB_PASS, $options);
        // Preserve legacy session behaviour. NO_ENGINE_SUBSTITUTION (without
        // strict mode / NO_ZERO_DATE) is kept so legacy writes such as
        // '0000-00-00' dates keep working until the data layer is cleaned up.
        $pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
    } catch (PDOException $e) {
        $pdo = null;
        // Log only the SQLSTATE / driver code. The driver message can contain
        // user@host, and the exception is not chained so display_errors cannot
        // leak it to the client (legacy code used die(mysql_error())).
        error_log(sprintf(
            '[DB ERROR] Connection failed: SQLSTATE %s (driver code %s)',
            (string) $e->getCode(),
            (string) ($e->errorInfo[1] ?? 'n/a')
        ));
        throw new RuntimeException('Database connection failed.');
    }

    return $pdo;
}

/**
 * Remember / retrieve the last executed statement (used by db_affected_rows()).
 */
function db_last_statement(?PDOStatement $stmt = null, bool $set = false): ?PDOStatement
{
    static $last = null;

    if ($set) {
        $last = $stmt;
    }

    return $last;
}

/**
 * Prepare and execute a statement.
 *
 * Legacy-compatible: returns false on query failure (and logs it) instead of
 * throwing. A connection failure still throws RuntimeException.
 *
 * @param string                  $sql    SQL with ? or :named placeholders.
 * @param array<int|string,mixed> $params Values bound to the placeholders.
 */
function db_query(string $sql, array $params = []): PDOStatement|false
{
    $conn = db_connect();

    try {
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
    } catch (PDOException $e) {
        db_last_statement(null, true);
        db_log_error($e);
        return false;
    }

    db_last_statement($stmt, true);
    return $stmt;
}

/**
 * Fetch all rows from a statement as associative arrays.
 *
 * @return list<array<string,mixed>>
 */
function db_fetch_all(PDOStatement|false $result): array
{
    if ($result === false) {
        return [];
    }

    return $result->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Fetch a single row (replacement for mysql_fetch_assoc on a 1-row result).
 *
 * @return array<string,mixed>|null
 */
function db_fetch_one(PDOStatement|false $result): ?array
{
    if ($result === false) {
        return null;
    }

    $row = $result->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Drop-in replacement for mysql_fetch_assoc(): next row, or false when done.
 * Works in legacy `while ($row = db_fetch_assoc($res))` loops.
 *
 * @return array<string,mixed>|false
 */
function db_fetch_assoc(PDOStatement|false $result): array|false
{
    if ($result === false) {
        return false;
    }

    return $result->fetch(PDO::FETCH_ASSOC);
}

/**
 * Drop-in replacement for mysql_num_rows().
 *
 * Reliable for SELECT on pdo_mysql because queries are buffered
 * (PDO::MYSQL_ATTR_USE_BUFFERED_QUERY). Prefer checking fetched rows in new code.
 */
function db_num_rows(PDOStatement|false $result): int
{
    if ($result === false) {
        return 0;
    }

    return $result->rowCount();
}

/**
 * Escape a value for inclusion inside a single-quoted SQL literal.
 *
 * @deprecated Kept only for legacy callers that concatenate SQL. Use bound
 *             parameters with db_query($sql, $params) instead.
 */
function db_escape(string|int|float|bool|null $value): string
{
    $quoted = db_connect()->quote((string) $value);

    if ($quoted === false) {
        throw new RuntimeException('Database driver does not support quoting.');
    }

    // PDO::quote() wraps the value in quotes; legacy callers add their own.
    return substr($quoted, 1, -1);
}

function db_last_insert_id(): int
{
    return (int) db_connect()->lastInsertId();
}

/**
 * Rows affected by the last statement executed through db_query().
 * Returns -1 if the last query failed (same as mysql_affected_rows()).
 */
function db_affected_rows(): int
{
    $stmt = db_last_statement();
    return $stmt instanceof PDOStatement ? $stmt->rowCount() : -1;
}

/**
 * Run $callback inside a transaction; commit on success, roll back on any error.
 * Use for multi-table writes (e.g. payment + invoice update).
 *
 * Nested calls join the outer transaction instead of failing on a second
 * beginTransaction(); the outermost call owns commit / rollBack.
 *
 * @template T
 * @param callable(PDO):T $callback
 * @return T
 * @throws Throwable re-thrown after rollback.
 */
function db_transaction(callable $callback): mixed
{
    $conn = db_connect();

    if ($conn->inTransaction()) {
        return $callback($conn);
    }

    $conn->beginTransaction();

    try {
        $result = $callback($conn);
        $conn->commit();
        return $result;
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
}

/**
 * Log a database error without SQL text or bound values (PII / PCI DSS).
 */
function db_log_error(PDOException $e): void
{
    $driverCode = $e->errorInfo[1] ?? 'n/a';
    $origin = 'unknown';

    foreach ($e->getTrace() as $frame) {
        if (isset($frame['file']) && $frame['file'] !== __FILE__) {
            $origin = basename($frame['file']) . ':' . ($frame['line'] ?? 0);
            break;
        }
    }

    error_log(sprintf(
        '[DB ERROR] SQLSTATE %s (driver code %s) at %s',
        (string) $e->getCode(),
        (string) $driverCode,
        $origin
    ));
}
