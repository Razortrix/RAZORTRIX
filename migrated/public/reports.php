<?php

declare(strict_types=1);

/**
 * MedCare CRM - Clinic Revenue & Doctor Utilization Report (migrated to PHP 8.3 / PDO).
 * Ticket: MED-104.
 *
 * PHP 5.x -> 8.x changes:
 *  1. Concatenated SQL via db_escape() -> PDO prepared statement with bound
 *     parameters (tenant_id and the date range).
 *  2. each() (removed in PHP 8.0) -> foreach.
 *  3. create_function() (removed in PHP 8.0) -> static closure using <=>.
 *     The old "$b - $a" comparator returned a float, which usort() truncates to
 *     int, so doctors whose totals differed by < 1.00 were treated as equal.
 *  4. `continue` inside switch (Warning since PHP 7.3, acts like `break`) ->
 *     `continue 2`, so voided invoices are skipped as intended (MED-104).
 *  5. implode($array, $glue) (removed in PHP 8.0) -> implode($glue, $array);
 *     CSV is written with fputcsv() for RFC-4180 quoting.
 *  6. Undefined $_GET['from'] / $_GET['to'] (Warning in PHP 8.0) -> validated
 *     string input; non-string or invalid dates are treated as "no filter".
 *
 * Tenant isolation: every joined tenant table (patients, appointments, users)
 * is scoped to the invoice's tenant_id, so a cross-tenant foreign key can never
 * leak another clinic's patient or doctor name into this report.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

require_login();
$tenant_id = current_tenant_id();

/**
 * Return $value if it is a real Y-m-d calendar date, otherwise ''.
 */
function report_date_param(mixed $value): string
{
    if (!is_string($value) || $value === '') {
        return '';
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

    return ($date !== false && $date->format('Y-m-d') === $value) ? $value : '';
}

$from = report_date_param($_GET['from'] ?? null);
$to   = report_date_param($_GET['to'] ?? null);

$sql = 'SELECT i.invoice_no, i.status, i.total_due, i.amount_paid, i.issued_date, '
     . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
     . 'FROM invoices i '
     . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
     . 'LEFT JOIN appointments a ON a.id = i.appointment_id AND a.tenant_id = i.tenant_id '
     . 'LEFT JOIN users u ON u.id = a.doctor_id AND u.tenant_id = i.tenant_id '
     . 'WHERE i.tenant_id = ?';
$params = [$tenant_id];

if ($from !== '' && $to !== '') {
    $sql     .= ' AND i.issued_date BETWEEN ? AND ?';
    $params[] = $from;
    $params[] = $to;
}

$sql .= ' ORDER BY i.issued_date DESC';

$rows = db_fetch_all(db_query($sql, $params));

$summary_by_doctor = [];
$grand_total       = 0.0;
$collected_total   = 0.0;

foreach ($rows as $row) {
    switch ($row['status']) {
        case 'void':
            // Skip voided invoices entirely: `continue 2` targets the foreach.
            continue 2;
        case 'paid':
        case 'partial':
        case 'unpaid':
            $doc = !empty($row['doctor_name']) ? (string) $row['doctor_name'] : 'Unassigned';
            if (!isset($summary_by_doctor[$doc])) {
                $summary_by_doctor[$doc] = ['doctor' => $doc, 'billed' => 0.0, 'collected' => 0.0, 'invoices' => []];
            }
            $summary_by_doctor[$doc]['billed']     += (float) $row['total_due'];
            $summary_by_doctor[$doc]['collected']  += (float) $row['amount_paid'];
            $summary_by_doctor[$doc]['invoices'][]  = (string) $row['invoice_no'];
            $grand_total     += (float) $row['total_due'];
            $collected_total += (float) $row['amount_paid'];
            break;
    }
}

// Highest billed first.
$doctor_list = array_values($summary_by_doctor);
usort($doctor_list, static fn (array $a, array $b): int => $b['billed'] <=> $a['billed']);

// Optional CSV export
if (($_GET['export'] ?? null) === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="clinic_report.csv"');

    $out = fopen('php://output', 'wb');
    if ($out === false) {
        http_response_code(500);
        exit;
    }

    // RFC 4180: CRLF line endings, "" escaping only (escape char disabled; the
    // explicit argument also avoids the PHP 8.4 fputcsv() default-$escape deprecation).
    fputcsv($out, ['Doctor', 'Billed', 'Collected', 'Invoices'], ',', '"', '', "\r\n");
    foreach ($doctor_list as $item) {
        fputcsv($out, [
            $item['doctor'],
            number_format($item['billed'], 2, '.', ''),
            number_format($item['collected'], 2, '.', ''),
            implode('; ', $item['invoices']),
        ], ',', '"', '', "\r\n");
    }
    fclose($out);
    exit;
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Clinic Reports - <?php echo htmlspecialchars(APP_NAME); ?></title>
</head>
<body>
    <h1>Clinic Revenue Report (Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="appointments.php">Appointments</a> | <a href="billing.php">Billing</a></p>

    <form method="get" action="reports.php">
        From: <input type="date" name="from" value="<?php echo htmlspecialchars($from); ?>">
        To: <input type="date" name="to" value="<?php echo htmlspecialchars($to); ?>">
        <button type="submit">Filter</button>
        <a href="reports.php?<?php echo htmlspecialchars(http_build_query(['from' => $from, 'to' => $to, 'export' => 'csv'])); ?>">Export CSV</a>
    </form>

    <p>Total Billed: <strong>$<?php echo number_format($grand_total, 2); ?></strong> |
       Total Collected: <strong>$<?php echo number_format($collected_total, 2); ?></strong> |
       Outstanding: <strong>$<?php echo number_format($grand_total - $collected_total, 2); ?></strong></p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Doctor</th>
            <th>Invoices</th>
            <th>Total Billed</th>
            <th>Total Collected</th>
        </tr>
        <?php foreach ($doctor_list as $doc): ?>
        <tr>
            <td><?php echo htmlspecialchars($doc['doctor']); ?></td>
            <td><?php echo htmlspecialchars(format_tags_legacy($doc['invoices'])); ?></td>
            <td>$<?php echo number_format($doc['billed'], 2); ?></td>
            <td>$<?php echo number_format($doc['collected'], 2); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
