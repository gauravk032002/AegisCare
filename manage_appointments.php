<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';

$current_staff = aegis_require_staff($pdo, ['admin', 'reception']);
$current_role  = aegis_normalize_role($current_staff['role']);

$error = '';
$notice = '';
$notice_type = 'success';

// --- HANDLE POST STATUS UPDATES ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['appt_action'], $_POST['appt_id'])) {
    aegis_verify_csrf();
    $appt_id = ctype_digit((string)$_POST['appt_id']) ? (int)$_POST['appt_id'] : 0;
    $status_map = [
        'mark_arrived'   => 'Arrived',
        'mark_completed' => 'Completed',
        'cancel_appt'    => 'Cancelled',
    ];
    $target_status = $status_map[$_POST['appt_action']] ?? '';
    if ($target_status === '') {
        $notice = 'Invalid appointment action.';
        $notice_type = 'danger';
    } else {
        $res = aegis_transition_appointment_status($pdo, $appt_id, $target_status, $current_staff);
        if ($res['ok']) {
            $notice = "Appointment updated to {$res['status']}.";
            $notice_type = 'success';
        } else {
            $notice = $res['error'];
            $notice_type = 'danger';
        }
    }
}

// --- FILTER & SEARCH ---
$allowed_statuses = ['all', 'Scheduled', 'Arrived', 'Completed', 'Cancelled'];
$status_filter = (string)($_GET['status'] ?? 'all');
if (!in_array($status_filter, $allowed_statuses, true)) {
    $status_filter = 'all';
}
$search = trim((string)($_GET['q'] ?? ''));

$status_counts = ['Scheduled' => 0, 'Arrived' => 0, 'Completed' => 0, 'Cancelled' => 0];
$total_all = 0;

try {
    foreach ($pdo->query("SELECT status, COUNT(*) AS cnt FROM appointments GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $canon = aegis_canonical_status($r['status'] ?? '');
        $cnt = (int)$r['cnt'];
        $total_all += $cnt;
        if (isset($status_counts[$canon])) {
            $status_counts[$canon] += $cnt;
        }
    }

    $where = [];
    $params = [];
    if ($status_filter !== 'all') {
        $where[] = 'a.status = ?';
        $params[] = $status_filter;
    }
    if ($search !== '') {
        $like = '%' . $search . '%';
        $where[] = '(p.name LIKE ? OR u.name LIKE ?)';
        $params[] = $like;
        $params[] = $like;
    }

    $query = "
        SELECT a.id AS appt_id, a.appointment_date, a.appointment_time, a.status,
               p.name AS patient_name,
               u.name AS doctor_name, u.speciality
        FROM appointments a
        LEFT JOIN patients p ON a.patient_id = p.patient_id
        LEFT JOIN users u ON a.doctor_id = u.id
    ";
    if (!empty($where)) {
        $query .= ' WHERE ' . implode(' AND ', $where);
    }
    $query .= ' ORDER BY a.appointment_date DESC, a.id DESC';

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Manage appointments error: ' . $e->getMessage());
    $appointments = [];
    $error = 'Unable to load appointments right now.';
}

$back_link = aegis_role_home($current_role);
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Appointment Roster | AegisCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        :root { --bg-main: #f8f9fa; --bg-card: rgba(255, 255, 255, 0.85); --theme-primary: #00796b; --text-main: #2c3e50; }
        body { font-family: 'Segoe UI', system-ui, sans-serif; background-color: var(--bg-main); color: var(--text-main); }
        .modern-card { background-color: var(--bg-card); border-radius: 20px; box-shadow: 0 8px 32px rgba(0,0,0,0.05); padding: 30px; border: 1px solid rgba(0,0,0,0.1); }
        .appt-badge { font-family: monospace; font-size: 0.9rem; padding: 5px 10px; border-radius: 6px; background: rgba(0,0,0,0.05); }
    </style>
</head>
<body>

<nav class="navbar py-3 sticky-top shadow-sm bg-white mb-4">
    <div class="container-fluid px-4">
        <a class="navbar-brand fw-bold" style="color: var(--theme-primary);" href="#"><i class="bi bi-calendar-check-fill me-2"></i>Appointment Ledger</a>
        <a href="<?php echo $back_link; ?>" class="btn btn-sm btn-outline-secondary fw-bold rounded-pill"><i class="bi bi-arrow-left me-1"></i> Dashboard</a>
    </div>
</nav>

<div class="container-fluid px-4 pb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
        <div>
            <h2 class="fw-bold mb-1">Master Schedule</h2>
            <p class="text-muted mb-0">
                Total: <strong><?php echo $total_all; ?></strong> &middot;
                Scheduled: <strong><?php echo $status_counts['Scheduled']; ?></strong> &middot;
                Arrived: <strong><?php echo $status_counts['Arrived']; ?></strong> &middot;
                Completed: <strong><?php echo $status_counts['Completed']; ?></strong> &middot;
                Cancelled: <strong><?php echo $status_counts['Cancelled']; ?></strong>
            </p>
        </div>
        <a href="book_appointment.php" class="btn btn-primary px-4 py-2 rounded-pill"><i class="bi bi-plus-circle me-2"></i>Assign New</a>
    </div>

    <form method="GET" action="manage_appointments.php" class="row g-2 mb-4">
        <div class="col-md-5">
            <input type="text" name="q" class="form-control" placeholder="Search patient or doctor..." value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
        </div>
        <div class="col-md-3">
            <select name="status" class="form-select">
                <?php foreach ($allowed_statuses as $st): ?>
                    <option value="<?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $status_filter === $st ? 'selected' : ''; ?>>
                        <?php echo $st === 'all' ? 'All Statuses' : htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4 d-flex gap-2">
            <button type="submit" class="btn btn-outline-primary">Filter</button>
            <?php if ($status_filter !== 'all' || $search !== ''): ?>
                <a href="manage_appointments.php" class="btn btn-outline-secondary">Reset</a>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($notice): ?>
        <div class="alert alert-<?php echo htmlspecialchars($notice_type, ENT_QUOTES, 'UTF-8'); ?> shadow-sm border-0 rounded-3"><?php echo htmlspecialchars($notice, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger shadow-sm border-0 rounded-3"><i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <div class="modern-card p-0 overflow-hidden">
        <?php if (count($appointments) > 0): ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 border-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4 py-3">Appt ID</th>
                            <th class="py-3">Patient Name</th>
                            <th class="py-3">Assigned Doctor</th>
                            <th class="py-3">Date & Time</th>
                            <th class="py-3">Status</th>
                            <th class="pe-4 py-3 text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($appointments as $appt): ?>
                            <tr>
                                <td class="ps-4"><span class="appt-badge text-muted">#<?php echo str_pad((string)$appt['appt_id'], 5, '0', STR_PAD_LEFT); ?></span></td>
                                <td><strong class="text-dark"><?php echo htmlspecialchars($appt['patient_name'] ?? 'Unknown Patient'); ?></strong></td>
                                <td>
                                    <strong>Dr. <?php echo htmlspecialchars($appt['doctor_name'] ?? 'Unassigned'); ?></strong>
                                    <br><small class="text-muted"><?php echo htmlspecialchars($appt['speciality'] ?? ''); ?></small>
                                </td>
                                <td>
                                    <?php $fmt = aegis_format_appt_datetime($appt['appointment_date'] ?? null, $appt['appointment_time'] ?? null); ?>
                                    <?php if ($fmt['valid']): ?>
                                        <span class='d-block fw-bold'><?php echo htmlspecialchars($fmt['date']); ?></span>
                                        <small class='text-muted'><?php echo htmlspecialchars($fmt['time']); ?></small>
                                    <?php else: ?>
                                        <span class='text-muted fst-italic'>TBD</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                        $stat_canon = aegis_canonical_status($appt['status'] ?? '');
                                        if ($stat_canon === 'Scheduled') {
                                            echo '<span class="badge bg-primary bg-opacity-10 text-primary border border-primary">Scheduled</span>';
                                        } elseif ($stat_canon === 'Arrived') {
                                            echo '<span class="badge bg-warning bg-opacity-25 text-dark border border-warning">Arrived</span>';
                                        } elseif ($stat_canon === 'Completed') {
                                            echo '<span class="badge bg-success bg-opacity-10 text-success border border-success">Completed</span>';
                                        } elseif ($stat_canon === 'Cancelled') {
                                            echo '<span class="badge bg-danger bg-opacity-10 text-danger border border-danger">Cancelled</span>';
                                        } else {
                                            echo '<span class="badge bg-secondary">'.htmlspecialchars($appt['status'] ?? 'Unknown').'</span>';
                                        }
                                    ?>
                                </td>
                                <td class="pe-4 text-end">
                                    <?php if ($stat_canon === 'Scheduled' || $stat_canon === 'Arrived'): ?>
                                        <form method="POST" class="d-inline">
                                            <?php echo aegis_csrf_field(); ?>
                                            <input type="hidden" name="appt_id" value="<?php echo (int)$appt['appt_id']; ?>">
                                            <?php if ($stat_canon === 'Scheduled'): ?>
                                                <button type="submit" name="appt_action" value="mark_arrived" class="btn btn-sm btn-outline-warning me-1">Arrived</button>
                                            <?php endif; ?>
                                            <?php if ($current_role === 'admin'): ?>
                                                <button type="submit" name="appt_action" value="mark_completed" class="btn btn-sm btn-outline-success me-1">Complete</button>
                                            <?php endif; ?>
                                            <button type="submit" name="appt_action" value="cancel_appt" class="btn btn-sm btn-outline-danger" onclick="return confirm('Cancel this appointment?');">Cancel</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted small"><i class="bi bi-lock me-1"></i>Closed</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="text-center p-5 text-muted">
                <i class="bi bi-calendar2-x display-1 opacity-50 mb-3 d-block"></i>
                <h5>No Appointments Found</h5>
                <p>Use the Assignment Engine on the dashboard to schedule consultations.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>