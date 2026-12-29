<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';

// Check if user is logged in AND is an approved doctor
$current_staff = aegis_require_staff($pdo, ['doctor']);

$doctor_id = (int)$current_staff['id'];
$toast_icon = '';
$toast_msg = '';

// --- HANDLE DOCTOR POST ACTIONS (CSRF-PROTECTED) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    aegis_verify_csrf();
}

// --- HANDLE DOCTOR ACTIONS (ENFORCES OWNERSHIP & VALID TRANSITIONS) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['appt_id'])) {
    $appt_id = ctype_digit((string)$_POST['appt_id']) ? (int)$_POST['appt_id'] : 0;
    if ($_POST['action'] === 'mark_completed') {
        $res = aegis_transition_appointment_status($pdo, $appt_id, 'Completed', $current_staff);
        if ($res['ok']) {
            $toast_icon = 'success'; $toast_msg = 'Consultation marked as completed.';
        } else {
            $toast_icon = 'error'; $toast_msg = $res['error'];
        }
    } elseif ($_POST['action'] === 'cancel_appt') {
        $res = aegis_transition_appointment_status($pdo, $appt_id, 'Cancelled', $current_staff);
        if ($res['ok']) {
            $toast_icon = 'info'; $toast_msg = 'Appointment has been cancelled.';
        } else {
            $toast_icon = 'error'; $toast_msg = $res['error'];
        }
    }
}

// --- HANDLE AVAILABILITY MANAGEMENT (NEW LOGIC) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. Update Weekly Schedule
    if (isset($_POST['update_schedule'])) {
        $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        try {
            foreach ($days as $day) {
                if (isset($_POST['day_' . $day])) {
                    $start = $_POST['start_' . $day];
                    $end = $_POST['end_' . $day];

                    $stmt = $pdo->prepare("SELECT id FROM doctor_schedules WHERE doctor_id = ? AND day_of_week = ?");
                    $stmt->execute([$doctor_id, $day]);
                    if ($stmt->fetch()) {
                        $pdo->prepare("UPDATE doctor_schedules SET start_time = ?, end_time = ?, is_active = 1 WHERE doctor_id = ? AND day_of_week = ?")->execute([$start, $end, $doctor_id, $day]);
                    } else {
                        $pdo->prepare("INSERT INTO doctor_schedules (doctor_id, day_of_week, start_time, end_time, is_active) VALUES (?, ?, ?, ?, 1)")->execute([$doctor_id, $day, $start, $end]);
                    }
                } else {
                    $pdo->prepare("UPDATE doctor_schedules SET is_active = 0 WHERE doctor_id = ? AND day_of_week = ?")->execute([$doctor_id, $day]);
                }
            }
            $toast_icon = 'success'; $toast_msg = 'Weekly schedule updated successfully!';
        } catch (Exception $e) {
            $toast_icon = 'error'; $toast_msg = 'Error updating schedule.';
        }
    }

    // 2. Add Time Off
    if (isset($_POST['add_leave'])) {
        try {
            $pdo->prepare("INSERT INTO doctor_leaves (doctor_id, leave_date, reason) VALUES (?, ?, ?)")->execute([$doctor_id, trim($_POST['leave_date']), trim($_POST['reason'])]);
            $toast_icon = 'success'; $toast_msg = 'Time off added successfully.';
        } catch (Exception $e) {
            $toast_icon = 'error'; $toast_msg = 'Error adding time off.';
        }
    }

    // 3. Delete Time Off (POST ONLY + CSRF)
    if (isset($_POST['delete_leave'])) {
        $leave_id = ctype_digit((string)$_POST['delete_leave']) ? (int)$_POST['delete_leave'] : 0;
        if ($leave_id > 0) {
            try {
                $stmt = $pdo->prepare("DELETE FROM doctor_leaves WHERE id = ? AND doctor_id = ?");
                $stmt->execute([$leave_id, $doctor_id]);
                $toast_icon = $stmt->rowCount() > 0 ? 'info' : 'warning';
                $toast_msg  = $stmt->rowCount() > 0 ? 'Time off canceled.' : 'Leave entry not found.';
            } catch (Exception $e) {
                error_log('Delete leave error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Error canceling time off.';
            }
        }
    }
}

// --- FETCH DATA FOR DASHBOARD ---
$total_patients = 0;
$todays_appts = 0;
$appointments = [];
$schedules = [];
$leaves = [];
$unread_count = 0;
$notifications = [];

try {
    $stmt1 = $pdo->prepare("SELECT COUNT(DISTINCT patient_id) FROM appointments WHERE doctor_id = ?");
    $stmt1->execute([$doctor_id]);
    $total_patients = $stmt1->fetchColumn();

    $today_str = date('Y-m-d');
    $stmt2 = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND DATE(appointment_date) = ? AND status IN ('Scheduled', 'Arrived')");
    $stmt2->execute([$doctor_id, $today_str]);
    $todays_appts = $stmt2->fetchColumn();

    $query = "
        SELECT a.id as appt_id, a.appointment_date, a.appointment_time, a.status, a.reason,
               p.patient_id, p.name AS patient_name, p.age, p.gender, p.blood_group, p.weight
        FROM appointments a
        JOIN patients p ON a.patient_id = p.patient_id
        WHERE a.doctor_id = ?
        ORDER BY a.appointment_date ASC
    ";
    $stmt3 = $pdo->prepare($query);
    $stmt3->execute([$doctor_id]);
    $appointments = $stmt3->fetchAll(PDO::FETCH_ASSOC);

    // Fetch Doctor's Schedule
    $stmt4 = $pdo->prepare("SELECT * FROM doctor_schedules WHERE doctor_id = ?");
    $stmt4->execute([$doctor_id]);
    foreach ($stmt4->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $schedules[$row['day_of_week']] = $row;
    }

    // Fetch Doctor's Time Off
    $stmt5 = $pdo->prepare("SELECT * FROM doctor_leaves WHERE doctor_id = ? AND leave_date >= CURDATE() ORDER BY leave_date ASC");
    $stmt5->execute([$doctor_id]);
    $leaves = $stmt5->fetchAll(PDO::FETCH_ASSOC);

    // === NEW: FETCH NOTIFICATIONS ===
    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $count_stmt->execute([$doctor_id]);
    $unread_count = $count_stmt->fetchColumn();

    $notif_stmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5");
    $notif_stmt->execute([$doctor_id]);
    $notifications = $notif_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $toast_icon = 'error'; $toast_msg = 'Error loading dashboard data.';
}
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Physician Portal | AegisCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root { --bg-main: #f4f7f6; --bg-card: #ffffff; --text-main: #2c3e50; --text-muted: #6c757d; --theme-primary: #00796b; --border-color: rgba(0,0,0,0.08); }
        [data-theme="dark"] { --bg-main: #0f172a; --bg-card: #1e293b; --text-main: #f8fafc; --text-muted: #cbd5e1; --theme-primary: #14b8a6; --border-color: rgba(255,255,255,0.1); }

        body { background-color: var(--bg-main); color: var(--text-main); font-family: 'Segoe UI', system-ui, sans-serif; transition: 0.3s; }
        .navbar { background-color: var(--bg-card); border-bottom: 1px solid var(--border-color); }
        .modern-card { background: var(--bg-card); border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.03); padding: 25px; border: 1px solid var(--border-color); transition: all 0.3s ease; }

        .stat-link { text-decoration: none; display: block; color: inherit; }
        .stat-link:hover .modern-card { transform: translateY(-6px); box-shadow: 0 12px 25px rgba(0,0,0,0.08); border-color: var(--theme-primary) !important; cursor: pointer; }

        .stat-card { display: flex; align-items: center; justify-content: space-between; }
        .stat-icon { width: 60px; height: 60px; border-radius: 15px; display: flex; align-items: center; justify-content: center; font-size: 1.8rem; }

        .table { color: var(--text-main); --bs-table-bg: transparent; --bs-table-hover-bg: rgba(20, 184, 166, 0.05); }
        .table-light { background-color: var(--border-color); color: var(--text-main); }
        .table td, .table th { border-bottom-color: var(--border-color); }

        .btn-theme { background: linear-gradient(45deg, var(--theme-primary), #004d40); color: white; border: none; font-weight: 600; border-radius: 8px; }
        .btn-outline-theme { border: 1px solid var(--theme-primary); color: var(--theme-primary); border-radius: 8px; font-weight: 600; background: transparent; }
        .btn-outline-theme:hover { background: var(--theme-primary); color: white; }

        .status-badge { padding: 5px 12px; border-radius: 6px; font-size: 0.8rem; font-weight: bold; }
        .status-scheduled { background: rgba(13, 110, 253, 0.1); color: #0d6efd; border: 1px solid rgba(13, 110, 253, 0.2); }
        .status-completed { background: rgba(25, 135, 84, 0.1); color: #198754; border: 1px solid rgba(25, 135, 84, 0.2); }

        .theme-toggle { background: var(--bg-main); border: 1px solid var(--border-color); color: var(--text-main); width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; cursor: pointer; }

        /* STRICT DARK MODE FONT FIXES */
        h1, h2, h3, h4, h5, h6, p, label, small, span, strong, th, td, li { color: var(--text-main) !important; transition: 0.3s; }
        .text-dark { color: var(--text-main) !important; }
        .text-muted { color: var(--text-muted) !important; }
        [data-theme="dark"] .modal-content, [data-theme="dark"] .bg-white, [data-theme="dark"] .bg-light { background-color: var(--bg-card) !important; border-color: var(--border-color) !important; }
        [data-theme="dark"] .table-light th { color: #ffffff !important; background-color: rgba(255,255,255,0.05) !important; font-weight: 700; }
        [data-theme="dark"] .btn-close { filter: invert(1) !important; opacity: 1 !important; }
        [data-theme="dark"] .swal2-popup { background-color: var(--bg-card) !important; }

        /* NEW: DARK MODE FIX FOR NOTIFICATION DROPDOWN */
        [data-theme="dark"] .dropdown-menu { background-color: var(--bg-card); border-color: var(--border-color); }
        [data-theme="dark"] .dropdown-item { color: var(--text-main); }
        [data-theme="dark"] .dropdown-item:hover { background-color: rgba(255,255,255,0.05); }
        [data-theme="dark"] .dropdown-item.bg-light { background-color: rgba(255,255,255,0.02) !important; }
        .dropdown-toggle::after { display: none; } /* Hides the default tiny arrow on the bell */
    </style>
</head>
<body>

<?php if (!empty($toast_msg)): ?>
    <script> document.addEventListener("DOMContentLoaded", function() { Swal.fire({ toast: true, position: 'top-end', icon: '<?php echo $toast_icon; ?>', title: '<?php echo addslashes($toast_msg); ?>', showConfirmButton: false, timer: 3000 }); }); </script>
<?php endif; ?>

<nav class="navbar py-3 sticky-top shadow-sm mb-4">
    <div class="container-fluid px-4 d-flex justify-content-between align-items-center">
        <div class="d-flex align-items-center">
            <div class="bg-primary bg-opacity-10 text-primary rounded-circle d-flex align-items-center justify-content-center me-3" style="width: 45px; height: 45px;"><i class="bi bi-heart-pulse-fill fs-4"></i></div>
            <h4 class="fw-bold mb-0" style="color: var(--text-main);">Physician Portal</h4>
        </div>
        <div class="d-flex align-items-center gap-3">
            <span class="text-muted d-none d-md-inline">Dr. <?php echo htmlspecialchars($_SESSION['name']); ?></span>

            <div class="nav-item dropdown ms-2" style="list-style: none;">
                <a class="nav-link dropdown-toggle position-relative text-secondary" href="#" id="notificationDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-bell-fill fs-5"></i>
                    <?php if ($unread_count > 0): ?>
                        <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.65rem;">
                            <?php echo $unread_count; ?>
                        </span>
                    <?php endif; ?>
                </a>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0" aria-labelledby="notificationDropdown" style="width: 320px; z-index: 1050; border-radius: 12px; overflow: hidden;">
                    <li class="dropdown-header fw-bold text-primary border-bottom pb-2 pt-3 fs-6">Notifications</li>
                    <?php if (count($notifications) > 0): ?>
                        <?php foreach ($notifications as $notif): ?>
                            <li>
                                <form method="POST" action="read_notification.php" class="m-0">
                                    <?php echo aegis_csrf_field(); ?>
                                    <input type="hidden" name="id" value="<?php echo (int)$notif['id']; ?>">
                                    <button type="submit" class="dropdown-item py-3 border-bottom text-start w-100 <?php echo $notif['is_read'] == 0 ? 'bg-light' : ''; ?>" style="white-space: normal; background: transparent; border-left: 0; border-right: 0; border-top: 0;">
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <span class="fw-bold <?php echo $notif['is_read'] == 0 ? 'text-dark' : 'text-muted'; ?>" style="font-size: 0.9rem;">
                                                <?php echo htmlspecialchars($notif['title']); ?>
                                            </span>
                                            <?php if ($notif['is_read'] == 0): ?>
                                                <span class="badge bg-primary rounded-circle p-1 mt-1"> </span>
                                            <?php endif; ?>
                                        </div>
                                        <p class="mb-1 text-muted text-wrap" style="font-size: 0.8rem; line-height: 1.4;"><?php echo htmlspecialchars($notif['message']); ?></p>
                                        <small class="text-muted" style="font-size: 0.7rem;"><i class="bi bi-clock me-1"></i><?php echo date('M d, h:i A', strtotime($notif['created_at'])); ?></small>
                                    </button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <li class="p-4 text-center text-muted">
                            <i class="bi bi-bell-slash fs-3 d-block mb-2 opacity-50"></i>
                            <small>No new notifications</small>
                        </li>
                    <?php endif; ?>
                </ul>
            </div>
            <button class="theme-toggle" id="themeToggle"><i class="bi bi-moon-stars-fill" id="themeIcon"></i></button>
            <a href="logout.php" class="btn btn-sm btn-danger fw-bold rounded-pill px-3"><i class="bi bi-box-arrow-right me-1"></i> Logout</a>
        </div>
    </div>
</nav>

<div class="container-fluid px-4 pb-5">

    <div id="roster" class="modern-card p-0 overflow-hidden mb-4">
        <div class="p-4 border-bottom d-flex flex-wrap gap-2 justify-content-between align-items-center" style="border-color: var(--border-color) !important;">
            <h5 class="fw-bold mb-0" style="color: var(--text-main);"><i class="bi bi-clipboard2-pulse me-2 text-primary"></i>Your Patient Roster</h5>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <span class="badge bg-primary bg-opacity-10 text-primary border"><i class="bi bi-calendar-day me-1"></i>Today Active: <?php echo (int)$todays_appts; ?></span>
                <span class="badge bg-success bg-opacity-10 text-success border"><i class="bi bi-people me-1"></i>Total Patients: <?php echo (int)$total_patients; ?></span>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table align-middle mb-0">
               <thead class="table-light">
                    <tr>
                        <th class="ps-4 py-3 text-uppercase small fw-bold">Time & Date</th>
                        <th class="py-3 text-uppercase small fw-bold">Patient Details</th>
                        <th class="py-3 text-uppercase small fw-bold">Vitals / Info</th>
                        <th class="py-3 text-uppercase small fw-bold">Status</th>
                        <th class="pe-4 py-3 text-end text-uppercase small fw-bold">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(count($appointments) > 0): ?>
                        <?php foreach ($appointments as $appt): ?>
                            <?php
                                $fmt = aegis_format_appt_datetime($appt['appointment_date'] ?? null, $appt['appointment_time'] ?? null);
                                $stat_canon = aegis_canonical_status($appt['status'] ?? '');
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <?php if ($fmt['valid']): ?>
                                        <strong class="d-block" style="color: var(--text-main);"><?php echo htmlspecialchars($fmt['date']); ?></strong>
                                        <span class="text-primary fw-bold small"><i class="bi bi-clock me-1"></i><?php echo htmlspecialchars($fmt['time']); ?></span>
                                    <?php else: ?>
                                        <strong class="d-block text-muted">TBD</strong>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <strong style="color: var(--text-main);"><?php echo htmlspecialchars($appt['patient_name']); ?></strong>
                                    <div class="text-muted small mt-1">ID: #<?php echo str_pad($appt['patient_id'], 4, '0', STR_PAD_LEFT); ?></div>
                                </td>

                                <td>
                                    <div class="d-flex gap-2">
                                        <span class="badge bg-secondary bg-opacity-10 text-secondary border" title="Age / Gender"><i class="bi bi-person me-1"></i><?php echo htmlspecialchars($appt['age'] ?? 'N/A'); ?> / <?php echo !empty($appt['gender']) ? substr(htmlspecialchars($appt['gender']), 0, 1) : '-'; ?></span>
                                        <span class="badge bg-danger bg-opacity-10 text-danger border" title="Blood Group"><i class="bi bi-droplet-fill me-1"></i><?php echo htmlspecialchars($appt['blood_group'] ?? 'N/A'); ?></span>
                                        <span class="badge bg-info bg-opacity-10 text-info border" title="Weight"><i class="bi bi-speedometer2 me-1"></i><?php echo htmlspecialchars($appt['weight'] ?? 'N/A'); ?></span>
                                    </div>
                                </td>

                                <td>
                                    <?php if ($stat_canon === 'Completed'): ?>
                                        <span class="status-badge status-completed"><i class="bi bi-check-all me-1"></i> Completed</span>
                                    <?php elseif ($stat_canon === 'Cancelled'): ?>
                                        <span class="status-badge" style="background: rgba(220, 53, 69, 0.1); color: #dc3545; border: 1px solid rgba(220, 53, 69, 0.2);"><i class="bi bi-x-circle me-1"></i> Cancelled</span>
                                    <?php elseif ($stat_canon === 'Arrived'): ?>
                                        <span class="status-badge" style="background: rgba(255, 193, 7, 0.15); color: #997404; border: 1px solid rgba(255, 193, 7, 0.35);"><i class="bi bi-person-check me-1"></i> Arrived</span>
                                    <?php else: ?>
                                        <span class="status-badge status-scheduled"><i class="bi bi-calendar-event me-1"></i> Scheduled</span>
                                    <?php endif; ?>
                                </td>

                                <td class="pe-4 text-end">
                                    <div class="d-flex justify-content-end gap-2">
                                        <a href="view_patient.php?id=<?php echo (int)$appt['patient_id']; ?>" class="btn btn-sm btn-outline-theme px-3" title="View Full Chart">Open Chart</a>

                                        <?php if ($stat_canon === 'Scheduled' || $stat_canon === 'Arrived'): ?>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Mark this consultation as completed?');">
                                                <?php echo aegis_csrf_field(); ?>
                                                <input type="hidden" name="appt_id" value="<?php echo (int)$appt['appt_id']; ?>">
                                                <button type="submit" name="action" value="mark_completed" class="btn btn-sm btn-theme px-3" title="Mark Done"><i class="bi bi-check-lg"></i></button>
                                            </form>

                                            <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to decline/cancel this appointment?');">
                                                <?php echo aegis_csrf_field(); ?>
                                                <input type="hidden" name="appt_id" value="<?php echo (int)$appt['appt_id']; ?>">
                                                <button type="submit" name="action" value="cancel_appt" class="btn btn-sm btn-outline-danger px-3" title="Cancel Appointment"><i class="bi bi-x-lg"></i></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="5" class="text-center p-5 text-muted"><i class="bi bi-cup-hot fs-1 opacity-50 mb-3 d-block"></i>No assigned appointments right now.</td></tr>
                    <?php endif; ?>
                </tbody>

            </table>
        </div>
    </div>

    <div class="row g-4 mt-1">
        <div class="col-lg-6">
            <div class="modern-card h-100 border-top border-4 border-success">
                <h5 class="fw-bold mb-4" style="color: var(--text-main);"><i class="bi bi-clock-history me-2 text-success"></i>Standard Weekly Hours</h5>
                <form method="POST">
                    <?php echo aegis_csrf_field(); ?>
                    <?php
                    $days_list = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
                    foreach ($days_list as $day):
                        $is_active = isset($schedules[$day]) && $schedules[$day]['is_active'] == 1;
                        $start = $is_active ? $schedules[$day]['start_time'] : '09:00';
                        $end = $is_active ? $schedules[$day]['end_time'] : '17:00';
                    ?>
                        <div class="row g-2 align-items-center mb-3">
                            <div class="col-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="day_<?php echo $day; ?>" id="chk_<?php echo $day; ?>" value="1" <?php echo $is_active ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-bold" for="chk_<?php echo $day; ?>" style="color: var(--text-main);"><?php echo substr($day, 0, 3); ?></label>
                                </div>
                            </div>
                            <div class="col-4">
                                <input type="time" name="start_<?php echo $day; ?>" class="form-control form-control-sm" value="<?php echo $start; ?>">
                            </div>
                            <div class="col-4">
                                <input type="time" name="end_<?php echo $day; ?>" class="form-control form-control-sm" value="<?php echo $end; ?>">
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <button type="submit" name="update_schedule" class="btn btn-theme w-100 fw-bold mt-3 py-2">
                        <i class="bi bi-save me-2"></i> Save Weekly Hours
                    </button>
                </form>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="modern-card h-100 border-top border-4 border-warning">
                <h5 class="fw-bold mb-4" style="color: var(--text-main);"><i class="bi bi-calendar-x me-2 text-warning"></i>Manage Time Off</h5>
                <form method="POST" class="mb-4">
                    <?php echo aegis_csrf_field(); ?>
                    <div class="row g-2">
                        <div class="col-md-5">
                            <input type="date" name="leave_date" class="form-control" min="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-7 d-flex">
                            <input type="text" name="reason" class="form-control me-2" placeholder="Reason (Optional)">
                            <button type="submit" name="add_leave" class="btn btn-warning fw-bold px-3" title="Add Time Off"><i class="bi bi-plus-lg"></i></button>
                        </div>
                    </div>
                </form>

                <h6 class="fw-bold text-muted mb-3 fs-6 text-uppercase">Upcoming Leaves</h6>
                <?php if (count($leaves) > 0): ?>
                    <ul class="list-group list-group-flush border rounded" style="border-color: var(--border-color) !important;">
                        <?php foreach ($leaves as $leave): ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center" style="background: transparent; border-color: var(--border-color);">
                                <div>
                                    <strong class="d-block" style="color: var(--text-main);"><?php echo date('D, M d, Y', strtotime($leave['leave_date'])); ?></strong>
                                    <small class="text-muted"><?php echo htmlspecialchars($leave['reason'] ?: 'Unavailable'); ?></small>
                                </div>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Cancel this scheduled time off?');">
                                    <?php echo aegis_csrf_field(); ?>
                                    <input type="hidden" name="delete_leave" value="<?php echo (int)$leave['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger border-0" title="Remove Time Off">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted small mb-0"><i class="bi bi-info-circle me-1"></i>You have no upcoming time off scheduled.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<script>
    const themeToggleBtn = document.getElementById('themeToggle');
    const themeIcon = document.getElementById('themeIcon');
    const htmlElement = document.documentElement;
    const savedTheme = localStorage.getItem('aegis_theme') || 'light';

    function setTheme(theme) {
        htmlElement.setAttribute('data-theme', theme);
        localStorage.setItem('aegis_theme', theme);
        if (theme === 'dark') {
            themeIcon.classList.replace('bi-moon-stars-fill', 'bi-brightness-high-fill');
        } else {
            themeIcon.classList.replace('bi-brightness-high-fill', 'bi-moon-stars-fill');
        }
    }

    // Clear URL query parameters for clean refresh after deleting leave
    if (window.location.search.includes('delete_leave')) {
        window.history.replaceState(null, null, window.location.pathname);
    }

    setTheme(savedTheme);
    themeToggleBtn.addEventListener('click', () => { setTheme(htmlElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light'); });
</script>
</body>
</html>