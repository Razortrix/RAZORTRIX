<?php

declare(strict_types=1);

/**
 * MedCare CRM - Patients Directory (Monolithic Legacy Page)
 * Used in:
 *  - Module 2: Request tracing from entry point -> business logic -> DB
 *  - Module 3 & 4: Ticket MED-101 (cross-tenant leak + status=='0' comparison bug)
 *  - Module 7: Extract business logic from a large PHP page into a testable service
 *
 * PHP 5.6 -> 8.3 changes (compatibility only; page structure is unchanged and the
 * inline stats are left for the Module 7 refactor):
 *  - declare(strict_types=1); dirname(__FILE__) -> __DIR__.
 *  - Undefined index reads on $_SERVER / $_POST / $_GET ("Undefined array key"
 *    warning in PHP 8.0) -> null coalescing with is_string() guards.
 *  - Loose == comparisons -> strict ===.
 *  - htmlspecialchars(null) is deprecated in PHP 8.1 and a TypeError under
 *    strict_types; nullable columns (dob, phone, insurance_provider are
 *    DEFAULT NULL, and createPatient() stores NULL for an unknown DOB) are
 *    escaped through $e(), which maps null to ''.
 *
 * Security: the create_patient POST requires a valid CSRF token (csrf_token() /
 * csrf_verify() in includes/auth.php); a missing or wrong token gets HTTP 403.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/PatientManager.php';

require_login();

/** HTML-escape any fetched / request value; null and non-scalars become ''. */
$e = static fn (mixed $value): string =>
    htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$tenant_id = current_tenant_id();
$manager   = new PatientManager($tenant_id);
$message   = '';

// Handle inline patient creation (mixed controller + validation + view)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'create_patient') {
    // CSRF: the form posting here must send csrf_token() as the "csrf_token" field.
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $message = 'Error: Invalid or expired form token. Reload the page and try again.';
    } else {
        $res = $manager->createPatient($_POST);
        if (isset($res['error'])) {
            $message = 'Error: ' . $res['error'];
        } else {
            $message = 'Patient created with ID #' . $res['id'];
        }
    }
}

// Missing (or array-valued) query parameters default to '' instead of raising
// PHP 8 "Undefined array key" warnings / TypeErrors.
$keyword = isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : '';
$status  = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : '';

$patients = $manager->searchPatients($keyword, $status);

// Inline stats calculation (should be extracted to a service in Module 7)
$active_count  = 0;
$pending_count = 0;
foreach ($patients as $p) {
    if ($p['status'] === 'active') {
        $active_count++;
    } elseif ($p['status'] === 'pending') {
        $pending_count++;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Patients - <?= $e(APP_NAME) ?></title>
</head>
<body>
    <h1>Patients Directory (Clinic Tenant #<?= $tenant_id ?>)</h1>
    <p>
        <a href="index.php">Home</a> |
        <a href="appointments.php">Appointments</a> |
        <a href="billing.php">Billing</a> |
        <a href="reports.php">Reports</a>
    </p>

    <?php if ($message !== ''): ?>
        <p><strong><?= $e($message) ?></strong></p>
    <?php endif; ?>

    <form method="get" action="patients.php">
        <input type="text" name="q" value="<?= $e($keyword) ?>" placeholder="Search name or MRN">
        <select name="status">
            <option value="">All Statuses</option>
            <option value="active" <?php if ($status === 'active') echo 'selected'; ?>>Active</option>
            <option value="pending" <?php if ($status === 'pending') echo 'selected'; ?>>Pending</option>
            <option value="inactive" <?php if ($status === 'inactive') echo 'selected'; ?>>Inactive</option>
        </select>
        <button type="submit">Search</button>
    </form>

    <p>Showing <?= count($patients) ?> patients (Active: <?= $active_count ?>, Pending: <?= $pending_count ?>)</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>MRN</th>
            <th>Tenant</th>
            <th>Full Name</th>
            <th>DOB</th>
            <th>Phone</th>
            <th>Insurance</th>
            <th>Status</th>
        </tr>
        <?php foreach ($patients as $p): ?>
        <tr>
            <td><?= $e($p['mrn']) ?></td>
            <td><?= (int) $p['tenant_id'] ?></td>
            <td><?= $e($p['full_name']) ?></td>
            <td><?= $e($p['dob']) ?></td>
            <td><?= $e($p['phone']) ?></td>
            <td><?= $e($p['insurance_provider']) ?></td>
            <td><?= $e($p['status']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
