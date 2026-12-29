<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';

// --- 1. UPGRADED RECEPTIONIST BOUNCER ---
$current_staff = aegis_require_staff($pdo, ['reception', 'admin']);
$current_role = aegis_normalize_role($current_staff['role']);

// Fetch user details for the greeting
$user_id = (int)$current_staff['id'];
$receptionist = ['name' => $current_staff['name']];

// --- 1B. HANDLE STATUS ACTIONS (ARRIVED / CANCEL) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['appt_action'], $_POST['appt_id'])) {
    aegis_verify_csrf();
    $appt_id = ctype_digit((string)$_POST['appt_id']) ? (int)$_POST['appt_id'] : 0;
    $target_status = '';
    if ($_POST['appt_action'] === 'mark_arrived') {
        $target_status = 'Arrived';
    } elseif ($_POST['appt_action'] === 'cancel_appt') {
        $target_status = 'Cancelled';
    }

    if ($target_status !== '') {
        $res = aegis_transition_appointment_status($pdo, $appt_id, $target_status, $current_staff);
        if ($res['ok']) {
            $flag = strtolower($target_status);
            header("Location: reception_dashboard.php?msg={$flag}");
        } else {
            header('Location: reception_dashboard.php?error=status_fail');
        }
        exit();
    }
}

// --- 2. FETCH TODAY'S APPOINTMENTS ---
$today = date('Y-m-d');
$appointments = [];
$db_error = null;
try {
    $appt_query = "SELECT a.id, a.appointment_date, a.appointment_time, a.status, a.reason,
                          p.name AS patient_name, d.name AS doctor_name
                   FROM appointments a
                   JOIN patients p ON a.patient_id = p.patient_id
                   LEFT JOIN users d ON a.doctor_id = d.id
                   WHERE DATE(a.appointment_date) = ?
                   ORDER BY a.appointment_date ASC, a.appointment_time ASC";
    $stmt = $pdo->prepare($appt_query);
    $stmt->execute([$today]);
    $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Reception appointments fetch error: ' . $e->getMessage());
    $db_error = "Unable to load today's schedule right now. Please check server logs.";
}

// --- 3. FETCH APPROVED DOCTORS & CHECK AVAILABILITY RIGHT NOW ---
$doctors = [];
try {
    $now_datetime = date('Y-m-d H:i:s');
    $doc_query = "SELECT u.id, u.name, u.speciality,
                  (SELECT COUNT(*) FROM appointments a
                   WHERE a.doctor_id = u.id
                     AND a.status IN ('Scheduled', 'Arrived')
                     AND a.appointment_date IS NOT NULL
                     AND ABS(TIMESTAMPDIFF(SECOND, a.appointment_date, ?)) < 1800
                  ) AS is_busy,
                  (SELECT COUNT(*) FROM doctor_leaves l
                   WHERE l.doctor_id = u.id
                     AND l.leave_date = ?
                  ) AS is_on_leave
                  FROM users u
                  WHERE LOWER(TRIM(u.role)) = 'doctor'
                    AND LOWER(TRIM(u.status)) = 'approved'
                  ORDER BY u.name ASC";
    $doc_stmt = $pdo->prepare($doc_query);
    $doc_stmt->execute([$now_datetime, $today]);
    $doctors = $doc_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Reception doctors fetch error: ' . $e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Front Desk | AegisCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">

    <style>
        /* BASE THEME VARIABLES */
        :root {
            --bg-main: #f4f7f6;
            --bg-card: #ffffff;
            --text-main: #2d3436;
            --text-muted: #636e72;
            --border-color: #e9ecef;
            --theme-primary: #00796b;
        }
        [data-theme="dark"] {
            --bg-main: #121212;
            --bg-card: #1e1e1e;
            --text-main: #e0e0e0;
            --text-muted: #a0a0a0;
            --border-color: #333333;
            --theme-primary: #14b8a6;
        }

        /* MASTER CSS BLOCK */
        body { background-color: var(--bg-main); transition: 0.3s; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }

        h1, h2, h3, h4, h5, h6, p, label, small, span, strong, th, td, li, div { color: var(--text-main) !important; transition: 0.3s; }

        .text-muted { color: var(--text-muted) !important; }
        .text-theme { color: var(--theme-primary) !important; }

        .modern-card { background: var(--bg-card); border-radius: 20px; box-shadow: 0 8px 32px rgba(0,0,0,0.05); padding: 30px; border: 1px solid var(--border-color); }

        .btn-theme { background: linear-gradient(45deg, var(--theme-primary), #004d40); color: white !important; border-radius: 10px; font-weight: 600; border: none; transition: 0.3s; }
        .btn-theme:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(0, 121, 107, 0.3); }

        .status-badge { padding: 6px 12px; border-radius: 8px; font-size: 0.85rem; font-weight: bold; }
        .status-pending { background: rgba(255, 193, 7, 0.2); color: #b08d00; }
        .status-scheduled { background: rgba(13, 202, 240, 0.2); color: #087990; }
        .status-arrived { background: rgba(255, 193, 7, 0.2); color: #997404; }
        .status-completed { background: rgba(25, 135, 84, 0.2); color: #146c43; }
        .status-cancelled { background: rgba(220, 53, 69, 0.15); color: #b02a37; }

        .theme-toggle { background: transparent; border: 1px solid var(--border-color); color: var(--text-main); font-size: 1.2rem; border-radius: 50%; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.3s; }
        .theme-toggle:hover { background-color: var(--theme-primary); color: white !important; border-color: var(--theme-primary); }

        /* NUCLEAR BOOTSTRAP 5 TABLE OVERRIDE FOR DARK MODE */
        [data-theme="dark"] table, [data-theme="dark"] .table {
            --bs-table-color: var(--text-main) !important;
            --bs-table-bg: transparent !important;
            color: var(--text-main) !important;
        }
        [data-theme="dark"] .table th, [data-theme="dark"] .table td, [data-theme="dark"] .table thead th {
            color: var(--text-main) !important;
            background-color: var(--bg-card) !important;
            border-color: var(--border-color) !important;
        }

        /* MODAL DARK MODE FIXES */
        .modal-content { background-color: var(--bg-card) !important; border: 1px solid var(--border-color); }
        .modal-header, .modal-footer { border-color: var(--border-color) !important; }
        [data-theme="dark"] .modal-footer.bg-light { background-color: var(--bg-card) !important; }
        .form-control, .form-select, .input-group-text { background-color: var(--bg-main) !important; color: var(--text-main) !important; border: 1px solid var(--border-color) !important; }
        .form-control:focus, .form-select:focus { background-color: var(--bg-card) !important; border-color: var(--theme-primary) !important; box-shadow: 0 0 0 0.25rem rgba(20, 184, 166, 0.25) !important; }
        [data-theme="dark"] .btn-close { filter: invert(1) grayscale(100%) brightness(200%); }

        /* FIX INVISIBLE PLACEHOLDERS IN DARK MODE */
        .form-control::placeholder, textarea::placeholder { color: var(--text-muted) !important; opacity: 0.7 !important; }
        [data-theme="dark"] .form-control::placeholder, [data-theme="dark"] textarea::placeholder { color: #b0b0b0 !important; opacity: 0.9 !important; }

        /* DARK MODE ALERT FIXES */
        [data-theme="dark"] .alert-success { background-color: rgba(25, 135, 84, 0.2) !important; color: #75b798 !important; border: 1px solid #75b798 !important; }
        [data-theme="dark"] .alert-danger { background-color: rgba(220, 53, 69, 0.2) !important; color: #ea868f !important; border: 1px solid #ea868f !important; }
        [data-theme="dark"] .alert-warning { background-color: rgba(255, 193, 7, 0.2) !important; color: #ffda6a !important; border: 1px solid #ffda6a !important; }

        /* AUTO-DISMISS ALERT FADE & CONTRAST */
        .auto-dismiss-alert {
            position: relative;
            z-index: 5;
            transition: opacity 0.45s ease, transform 0.45s ease, max-height 0.45s ease, margin-bottom 0.45s ease, padding 0.45s ease;
            overflow: hidden;
            max-height: 200px;
        }
        .auto-dismiss-alert.is-fading-out {
            opacity: 0 !important;
            transform: translateY(-6px);
            max-height: 0 !important;
            margin-bottom: 0 !important;
            padding-top: 0 !important;
            padding-bottom: 0 !important;
            border-width: 0 !important;
        }
        .auto-dismiss-alert.alert-success, .auto-dismiss-alert.alert-success strong, .auto-dismiss-alert.alert-success i { color: #0f5132 !important; }
        .auto-dismiss-alert.alert-warning, .auto-dismiss-alert.alert-warning strong, .auto-dismiss-alert.alert-warning i { color: #664d03 !important; }
        .auto-dismiss-alert.alert-danger,  .auto-dismiss-alert.alert-danger strong,  .auto-dismiss-alert.alert-danger i  { color: #842029 !important; }
        [data-theme="dark"] .auto-dismiss-alert.alert-success, [data-theme="dark"] .auto-dismiss-alert.alert-success strong, [data-theme="dark"] .auto-dismiss-alert.alert-success i { color: #a3cfbb !important; }
        [data-theme="dark"] .auto-dismiss-alert.alert-warning, [data-theme="dark"] .auto-dismiss-alert.alert-warning strong, [data-theme="dark"] .auto-dismiss-alert.alert-warning i { color: #ffe69c !important; }
        [data-theme="dark"] .auto-dismiss-alert.alert-danger,  [data-theme="dark"] .auto-dismiss-alert.alert-danger strong,  [data-theme="dark"] .auto-dismiss-alert.alert-danger i  { color: #f8a5ad !important; }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg border-bottom mb-4" style="background-color: var(--bg-card); border-color: var(--border-color) !important;">
    <div class="container">
        <a class="navbar-brand fw-bold text-theme" href="#"><i class="bi bi-hospital me-2"></i>AegisCare Front Desk</a>
        <div class="d-flex align-items-center gap-3">
            <span class="d-none d-md-inline fw-bold">Hello, <?php echo htmlspecialchars($receptionist['name'] ?? 'Staff'); ?></span>
            <button class="theme-toggle" id="themeToggle"><i class="bi bi-moon-fill" id="themeIcon"></i></button>
            <a href="logout.php" class="btn btn-outline-danger btn-sm rounded-pill px-3 fw-bold">Logout</a>
        </div>
    </div>
</nav>

<div class="container pb-5">

    <?php if(isset($_GET['msg']) && $_GET['msg'] === 'success'): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="3500" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i> <strong>Success!</strong> Walk-in patient registered and appointment booked. The doctor has been notified.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['msg']) && $_GET['msg'] === 'arrived'): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="3500" role="alert">
            <i class="bi bi-person-check-fill me-2"></i> <strong>Checked In!</strong> Appointment marked as Arrived and the doctor has been notified.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['msg']) && $_GET['msg'] === 'cancelled'): ?>
        <div class="alert alert-warning alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="3500" role="alert">
            <i class="bi bi-x-circle-fill me-2"></i> <strong>Cancelled.</strong> Appointment cancelled and time slot released.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if(isset($_GET['error']) && $_GET['error'] === 'doctor_busy'): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="5500" role="alert">
            <i class="bi bi-exclamation-octagon-fill me-2"></i> <strong>Booking Blocked!</strong> That doctor already has a scheduled or arrived appointment right now. Please select a different available doctor.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['error']) && $_GET['error'] === 'doctor_on_leave'): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="5500" role="alert">
            <i class="bi bi-calendar-x-fill me-2"></i> <strong>Doctor On Leave.</strong> That doctor is marked unavailable today.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['error']) && $_GET['error'] === 'invalid_input'): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="5500" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i> <strong>Invalid Details.</strong> Please check all required patient fields and try again.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['error']) && $_GET['error'] === 'invalid_doctor'): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="5500" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i> <strong>Unavailable Doctor.</strong> Please select an approved doctor.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['error']) && $_GET['error'] === 'status_fail'): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="5500" role="alert">
            <i class="bi bi-exclamation-octagon-fill me-2"></i> <strong>Action Blocked.</strong> That status change is not allowed for the current appointment state.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif(isset($_GET['error']) && $_GET['error'] === 'db_fail'): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0 auto-dismiss-alert" data-dismiss-ms="6000" role="alert">
            <i class="bi bi-exclamation-octagon-fill me-2"></i> <strong>System Error!</strong> Failed to save data. Please check your database connection.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row mb-4 align-items-center">
        <div class="col-md-6">
            <h3 class="fw-bold mb-0">Today's Schedule</h3>
            <p class="text-muted small"><?php echo date('l, F j, Y'); ?></p>
        </div>
        <div class="col-md-6 text-md-end">
            <button type="button" class="btn btn-theme px-4" data-bs-toggle="modal" data-bs-target="#walkInModal">
                <i class="bi bi-plus-circle me-2"></i>New Walk-In
            </button>
        </div>
    </div>

    <div class="modern-card">

        <?php if($db_error): ?>
            <div class="alert alert-warning border-0 shadow-sm"><i class="bi bi-exclamation-triangle-fill me-2"></i> <?php echo $db_error; ?></div>
        <?php endif; ?>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Patient Name</th>
                        <th>Assigned Doctor</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($appointments)): ?>
                    <tr>
                        <td colspan="5" class="text-center py-4 text-muted">
                            <i class="bi bi-calendar-x fs-2 d-block mb-2"></i>
                            No appointments scheduled for today.
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach($appointments as $appt): ?>
                        <?php
                            $fmt = aegis_format_appt_datetime($appt['appointment_date'] ?? null, $appt['appointment_time'] ?? null);
                            $stat_canon = aegis_canonical_status($appt['status'] ?? '');
                            $badge_class = 'status-pending';
                            if ($stat_canon === 'Scheduled') $badge_class = 'status-scheduled';
                            elseif ($stat_canon === 'Arrived') $badge_class = 'status-arrived';
                            elseif ($stat_canon === 'Completed') $badge_class = 'status-completed';
                            elseif ($stat_canon === 'Cancelled') $badge_class = 'status-cancelled';
                        ?>
                        <tr>
                            <td class="fw-bold"><?php echo $fmt['valid'] ? htmlspecialchars($fmt['time']) : 'TBD'; ?></td>
                            <td><?php echo htmlspecialchars($appt['patient_name'] ?? 'Unknown Patient'); ?></td>
                            <td><?php echo !empty($appt['doctor_name']) ? 'Dr. ' . htmlspecialchars($appt['doctor_name']) : '<span class="text-muted fst-italic">Unassigned</span>'; ?></td>
                            <td>
                                <span class="status-badge <?php echo $badge_class; ?>">
                                    <?php echo htmlspecialchars($stat_canon !== '' ? $stat_canon : ($appt['status'] ?? 'Scheduled')); ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($stat_canon === 'Scheduled'): ?>
                                    <form method="POST" class="d-inline">
                                        <?php echo aegis_csrf_field(); ?>
                                        <input type="hidden" name="appt_id" value="<?php echo (int)$appt['id']; ?>">
                                        <button type="submit" name="appt_action" value="mark_arrived" class="btn btn-sm btn-outline-success rounded-pill px-3 me-1">Arrived</button>
                                    </form>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Cancel this appointment?');">
                                        <?php echo aegis_csrf_field(); ?>
                                        <input type="hidden" name="appt_id" value="<?php echo (int)$appt['id']; ?>">
                                        <button type="submit" name="appt_action" value="cancel_appt" class="btn btn-sm btn-outline-danger rounded-pill px-3">Cancel</button>
                                    </form>
                                <?php elseif ($stat_canon === 'Arrived'): ?>
                                    <span class="text-muted small fw-bold me-2"><i class="bi bi-check2-circle me-1"></i>Checked In</span>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Cancel this arrived appointment?');">
                                        <?php echo aegis_csrf_field(); ?>
                                        <input type="hidden" name="appt_id" value="<?php echo (int)$appt['id']; ?>">
                                        <button type="submit" name="appt_action" value="cancel_appt" class="btn btn-sm btn-outline-danger rounded-pill px-3">Cancel</button>
                                    </form>
                                <?php else: ?>
                                    <span class="text-muted small"><i class="bi bi-lock me-1"></i>Closed</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal fade" id="walkInModal" tabindex="-1" aria-labelledby="walkInModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">

            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="walkInModalLabel"><i class="bi bi-person-plus-fill me-2 text-theme"></i>Register New Walk-In Patient</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form action="process_walk_in.php" method="POST">
                <?php echo aegis_csrf_field(); ?>
                <div class="modal-body p-4">
                    <p class="text-muted small mb-4 border-bottom pb-3">Please collect all necessary triage information before assigning a doctor.</p>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted">Patient Full Name <span class="text-danger">*</span></label>
                            <input type="text" name="walk_in_name" class="form-control shadow-none" required placeholder="e.g., Jane Doe">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted">Contact Number <span class="text-danger">*</span></label>
                            <input type="tel" name="walk_in_phone" class="form-control shadow-none" required placeholder="+1 (555) 000-0000">
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold small text-muted">Date of Birth <span class="text-danger">*</span></label>
                            <input type="date" name="walk_in_dob" class="form-control shadow-none" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small text-muted">Gender <span class="text-danger">*</span></label>
                            <select name="walk_in_gender" class="form-select shadow-none" required>
                                <option value="" selected disabled>Select...</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small text-muted">Blood Group</label>
                            <select name="walk_in_blood" class="form-select shadow-none">
                                <option value="" selected disabled>Optional...</option>
                                <option value="A+">A+</option>
                                <option value="A-">A-</option>
                                <option value="B+">B+</option>
                                <option value="B-">B-</option>
                                <option value="O+">O+</option>
                                <option value="O-">O-</option>
                                <option value="AB+">AB+</option>
                                <option value="AB-">AB-</option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-muted">Reason for Visit / Symptoms <span class="text-danger">*</span></label>
                        <textarea name="walk_in_symptoms" class="form-control shadow-none" rows="2" required placeholder="Briefly describe the patient's symptoms or reason for visit..."></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-muted">Direct Message to Doctor (Optional)</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-chat-left-text text-theme"></i></span>
                            <input type="text" name="doctor_message" class="form-control shadow-none border-start-0" placeholder="e.g., Patient is in severe pain, please see immediately.">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-muted">Assign Doctor / Department <span class="text-danger">*</span></label>
                        <select name="walk_in_doctor" class="form-select shadow-none" required>
                            <option value="" selected disabled>Choose an available doctor...</option>
                            <?php if(!empty($doctors)): ?>
                                <?php foreach($doctors as $doc): ?>
                                    <?php if(!empty($doc['is_on_leave']) && $doc['is_on_leave'] > 0): ?>
                                        <option value="" disabled class="text-warning">
                                            Dr. <?php echo htmlspecialchars($doc['name']); ?> (On Leave Today)
                                        </option>
                                    <?php elseif($doc['is_busy'] > 0): ?>
                                        <option value="" disabled class="text-danger">
                                            Dr. <?php echo htmlspecialchars($doc['name']); ?> (Currently Busy)
                                        </option>
                                    <?php else: ?>
                                        <option value="<?php echo (int)$doc['id']; ?>">
                                            Dr. <?php echo htmlspecialchars($doc['name']); ?><?php echo !empty($doc['speciality']) ? ' — ' . htmlspecialchars($doc['speciality']) : ''; ?> (Available)
                                        </option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <option value="" disabled>No approved doctors found in database.</option>
                            <?php endif; ?>
                        </select>
                    </div>
                </div>

                <div class="modal-footer bg-light rounded-bottom py-3">
                    <button type="button" class="btn btn-outline-secondary px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="submit_walk_in" class="btn btn-theme px-4">Register & Book Appointment</button>
                </div>
            </form>

        </div>
    </div>
</div>
<script>
    const themeToggle = document.getElementById('themeToggle');
    const themeIcon = document.getElementById('themeIcon');
    const htmlEl = document.documentElement;

    const savedTheme = localStorage.getItem('aegiscare_theme') || 'light';
    htmlEl.setAttribute('data-theme', savedTheme);
    updateIcon(savedTheme);

    themeToggle.addEventListener('click', () => {
        const currentTheme = htmlEl.getAttribute('data-theme');
        const newTheme = currentTheme === 'light' ? 'dark' : 'light';

        htmlEl.setAttribute('data-theme', newTheme);
        localStorage.setItem('aegiscare_theme', newTheme);
        updateIcon(newTheme);
    });

    function updateIcon(theme) {
        if (theme === 'dark') {
            themeIcon.classList.replace('bi-moon-fill', 'bi-sun-fill');
            themeIcon.style.color = '#ffd700';
        } else {
            themeIcon.classList.replace('bi-sun-fill', 'bi-moon-fill');
            themeIcon.style.color = 'var(--text-main)';
        }
    }
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    (function () {
        const alerts = document.querySelectorAll('.auto-dismiss-alert');
        if (!alerts.length) return;

        alerts.forEach((alertEl) => {
            const parsed = parseInt(alertEl.getAttribute('data-dismiss-ms') || '3500', 10);
            const delay = Number.isFinite(parsed) && parsed > 0 ? parsed : 3500;
            let dismissed = false;

            const removeAlert = () => {
                if (dismissed || !alertEl.isConnected) return;
                dismissed = true;
                alertEl.classList.add('is-fading-out');
                window.setTimeout(() => {
                    if (!alertEl.isConnected) return;
                    if (window.bootstrap && window.bootstrap.Alert) {
                        window.bootstrap.Alert.getOrCreateInstance(alertEl).close();
                    } else {
                        alertEl.remove();
                    }
                }, 450);
            };

            const timerId = window.setTimeout(removeAlert, delay);
            alertEl.addEventListener('closed.bs.alert', () => {
                dismissed = true;
                window.clearTimeout(timerId);
            });
        });

        // Remove one-time feedback query params so alerts do not replay on page refresh
        if (window.history && window.history.replaceState) {
            const url = new URL(window.location.href);
            if (url.searchParams.has('msg') || url.searchParams.has('error')) {
                url.searchParams.delete('msg');
                url.searchParams.delete('error');
                const cleanUrl = url.pathname + (url.searchParams.toString() ? '?' + url.searchParams.toString() : '') + url.hash;
                window.history.replaceState(null, '', cleanUrl);
            }
        }
    })();
</script>
</body>
</html>