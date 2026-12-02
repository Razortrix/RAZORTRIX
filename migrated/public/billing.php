<?php

declare(strict_types=1);

/**
 * MedCare CRM - Billing & Invoices Page
 * Used in Module 4 (Baseline), Module 8 (Database Access & Transactions - MED-103)
 *
 * PHP 5.6 -> 8.3 changes (compatibility only):
 *  - declare(strict_types=1); dirname(__FILE__) -> __DIR__.
 *  - Undefined index reads on $_SERVER / $_POST / $_GET ("Undefined array key"
 *    warning in PHP 8.0) -> null coalescing; array-valued input is treated as missing.
 *  - Loose == comparisons -> strict ===.
 *  - number_format() on DECIMAL strings is a TypeError under strict_types -> (float).
 *  - Every value echoed into HTML goes through $e() (APP_NAME was unescaped).
 *
 * Security: the record_payment POST requires a valid CSRF token (csrf_token() /
 * csrf_verify() in includes/auth.php); a missing or wrong token gets HTTP 403
 * and nothing is written. preview_total only calculates, so it is not checked.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/BillingManager.php';

require_login();

/** HTML-escape any fetched / request value; null and non-scalars become ''. */
$e = static fn (mixed $value): string =>
    htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

/** A request field as a string; missing or array-valued fields become ''. */
$field = static fn (array $source, string $key): string =>
    isset($source[$key]) && is_string($source[$key]) ? $source[$key] : '';

/** Format a DECIMAL column (returned as a string) as money. */
$money = static fn (mixed $value): string => number_format((float) $value, 2);

$tenant_id = current_tenant_id();
$billing   = new BillingManager($tenant_id);
$notice    = '';

$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$action = $field($_POST, 'action');

if ($isPost && $action === 'record_payment') {
    // CSRF: the form posting here must send csrf_token() as the "csrf_token" field.
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $notice = 'Payment error: Invalid or expired form token. Reload the page and try again.';
    } else {
        $res = $billing->recordPayment(
            (int) $field($_POST, 'invoice_id'),
            (float) $field($_POST, 'amount'),
            $field($_POST, 'payment_method'),
            current_user_id(),
            $field($_POST, 'card_number')
        );
        if (isset($res['error'])) {
            $notice = 'Payment error: ' . $res['error'];
        } else {
            $notice = 'Payment recorded (' . $res['reference_no'] . '). New status: ' . $res['status'];
        }
    }
}

if ($isPost && $action === 'preview_total') {
    $calc = calculate_invoice_total(
        (float) $field($_POST, 'discount_percent'),
        (float) $field($_POST, 'subtotal'),
        (float) $field($_POST, 'insurance_coverage')
    );
    $notice = 'Preview Total Due: $' . $money($calc['total_due'])
            . ' (Tax: $' . $money($calc['tax_amount']) . ')';
}

$status   = $field($_GET, 'status');
$invoices = $billing->listInvoices($status === '' ? null : $status);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Billing - <?php echo $e(APP_NAME); ?></title>
</head>
<body>
    <h1>Billing &amp; Invoices (Clinic Tenant #<?php echo $e($tenant_id); ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="appointments.php">Appointments</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice !== ''): ?>
        <p><strong><?php echo $e($notice); ?></strong></p>
    <?php endif; ?>

    <table border="1" cellpadding="6">
        <tr>
            <th>Invoice #</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Subtotal</th>
            <th>Discount %</th>
            <th>Insurance</th>
            <th>Tax</th>
            <th>Total Due</th>
            <th>Paid</th>
            <th>Status</th>
        </tr>
        <?php foreach ($invoices as $inv): ?>
        <tr>
            <td><?php echo $e($inv['invoice_no']); ?></td>
            <td><?php echo $e($inv['mrn']); ?></td>
            <td><?php echo $e($inv['first_name'] . ' ' . $inv['last_name']); ?></td>
            <td>$<?php echo $money($inv['subtotal']); ?></td>
            <td><?php echo $money($inv['discount_percent']); ?>%</td>
            <td>$<?php echo $money($inv['insurance_coverage']); ?></td>
            <td>$<?php echo $money($inv['tax_amount']); ?></td>
            <td>$<?php echo $money($inv['total_due']); ?></td>
            <td>$<?php echo $money($inv['amount_paid']); ?></td>
            <td><?php echo $e($inv['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
