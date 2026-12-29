<?php
require_once 'includes/auth.php';
aegis_start_session();
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';

// Prevent browser/proxy caching or bfcache from displaying a previous patient's dashboard
if (PHP_SAPI !== 'cli') {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

// --- AJAX ENDPOINT: FETCH AVAILABLE TIME SLOTS ---
if (isset($_GET['action']) && $_GET['action'] === 'fetch_slots') {
    header('Content-Type: application/json');
    $raw_doc_id = (string)($_GET['doctor_id'] ?? '');
    $date = trim((string)($_GET['date'] ?? ''));

    if (!ctype_digit($raw_doc_id) || (int)$raw_doc_id <= 0) {
        echo json_encode(['error' => 'Please select a valid doctor.']);
        exit();
    }

    $result = aegis_get_available_slots($pdo, (int)$raw_doc_id, $date);
    echo json_encode($result);
    exit();
}

$toast_icon = '';
$toast_msg = '';

// Consume one-time flash toast (used after PRG redirects)
if (!empty($_SESSION['portal_toast']) && is_array($_SESSION['portal_toast'])) {
    $toast_icon = (string)($_SESSION['portal_toast']['icon'] ?? '');
    $toast_msg  = (string)($_SESSION['portal_toast']['msg'] ?? '');
    unset($_SESSION['portal_toast']);
}

// --- VERIFY CSRF FOR ALL POST REQUESTS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    aegis_verify_csrf();
}

// --- LOGOUT LOGIC (POST preferred with CSRF; redirect GET safely) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['patient_logout'])) {
    aegis_destroy_session();
    header("Location: patient_portal.php");
    exit();
}

// --- SECURE LOGIN LOGIC ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['patient_login'])) {
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($email === '' || $password === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $toast_icon = 'error'; $toast_msg = 'Invalid email or password.';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT patient_id, name, password FROM patients WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $patient = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($patient && !empty($patient['password']) && password_verify($password, (string)$patient['password'])) {
                aegis_regenerate_session();
                unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['name']);

                $_SESSION['patient_id'] = (int)$patient['patient_id'];
                $_SESSION['patient_name'] = (string)$patient['name'];
                header("Location: patient_portal.php");
                exit();
            } else {
                $toast_icon = 'error'; $toast_msg = 'Invalid email or password.';
            }
        } catch (PDOException $e) {
            error_log('Patient login error: ' . $e->getMessage());
            $toast_icon = 'error'; $toast_msg = 'Unable to sign in right now. Please try again.';
        }
    }
}

// --- SECURE SIGN UP LOGIC ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['patient_register'])) {
    $name = trim((string)($_POST['name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $raw_password = (string)($_POST['password'] ?? '');

    if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        $toast_icon = 'error'; $toast_msg = 'Please enter a valid full name.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        $toast_icon = 'error'; $toast_msg = 'Please enter a valid email address.';
    } elseif (!preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
        $toast_icon = 'error'; $toast_msg = 'Please enter a valid phone number.';
    } elseif (strlen($raw_password) < 6) {
        $toast_icon = 'error'; $toast_msg = 'Password must be at least 6 characters.';
    } else {
        $password = password_hash($raw_password, PASSWORD_DEFAULT);

        try {
            $check = $pdo->prepare("SELECT email, contact FROM patients WHERE email = ? OR contact = ? LIMIT 1");
            $check->execute([$email, $phone]);

            if ($check->fetch()) {
                $toast_icon = 'warning'; $toast_msg = 'An account with this email or phone already exists. Please log in.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO patients (name, email, contact, password) VALUES (?, ?, ?, ?)");
                $stmt->execute([$name, $email, $phone, $password]);

                aegis_regenerate_session();
                unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['name']);

                $_SESSION['patient_id'] = (int)$pdo->lastInsertId();
                $_SESSION['patient_name'] = $name;

                $toast_icon = 'success'; $toast_msg = 'Account created successfully!';
                header("Location: patient_portal.php");
                exit();
            }
        } catch (PDOException $e) {
            error_log('Patient register error: ' . $e->getMessage());
            $toast_icon = 'error'; $toast_msg = 'Registration failed. Try again.';
        }
    }
}

// Validate authenticated patient session against DB before any patient action or query
$authenticated_patient_id = null;
$patient_details = [];
if (isset($_SESSION['patient_id'])) {
    if (!is_numeric($_SESSION['patient_id']) || (int)$_SESSION['patient_id'] <= 0) {
        aegis_destroy_session();
        header("Location: patient_portal.php");
        exit();
    }
    try {
        $pf_auth_stmt = $pdo->prepare("SELECT * FROM patients WHERE patient_id = ? LIMIT 1");
        $pf_auth_stmt->execute([(int)$_SESSION['patient_id']]);
        $patient_details = $pf_auth_stmt->fetch(PDO::FETCH_ASSOC);
        if (!$patient_details) {
            aegis_destroy_session();
            header("Location: patient_portal.php");
            exit();
        }
        $authenticated_patient_id = (int)$patient_details['patient_id'];
        $_SESSION['patient_id']   = $authenticated_patient_id;
        $_SESSION['patient_name'] = (string)$patient_details['name'];
    } catch (PDOException $e) {
        error_log('Patient portal session check error: ' . $e->getMessage());
        $patient_details = [];
    }
}

// --- SMART APPOINTMENT SUBMISSION ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_smart_appointment']) && $authenticated_patient_id !== null) {
    $patient_id = $authenticated_patient_id;
    $raw_doc_id = (string)($_POST['doctor_id'] ?? '');
    $date_str   = trim((string)($_POST['appointment_date'] ?? ''));
    $time_raw   = trim((string)($_POST['appointment_time'] ?? ''));
    $time_str   = aegis_parse_time($time_raw);
    $date_obj   = aegis_parse_date($date_str);

    if (!ctype_digit($raw_doc_id) || (int)$raw_doc_id <= 0) {
        $toast_icon = 'error'; $toast_msg = 'Please select a valid doctor.';
    } elseif (!$date_obj || $date_obj < new DateTimeImmutable('today')) {
        $toast_icon = 'error'; $toast_msg = 'Please select today or a future appointment date.';
    } elseif ($time_str === null) {
        $toast_icon = 'error'; $toast_msg = 'Please select a valid appointment time slot.';
    } else {
        $doc_id   = (int)$raw_doc_id;
        $datetime = $date_str . ' ' . $time_str;

        if (strtotime($datetime) <= time()) {
            $toast_icon = 'error'; $toast_msg = 'Please select a future time slot.';
        } else {
            try {
                // Verify patient profile is complete
                if (empty($patient_details['age']) || empty($patient_details['weight'])) {
                    $toast_icon = 'warning'; $toast_msg = 'Please complete your medical profile before booking.';
                } elseif (!aegis_is_approved_doctor($pdo, $doc_id)) {
                    $toast_icon = 'error'; $toast_msg = 'Selected doctor is not currently available for booking.';
                } elseif (aegis_is_doctor_on_leave($pdo, $doc_id, $date_str)) {
                    $toast_icon = 'error'; $toast_msg = 'The selected doctor is on leave on that date.';
                } else {
                    $schedule = aegis_get_doctor_schedule($pdo, $doc_id, $date_str);
                    $duration_min = ($schedule && (int)$schedule['slot_duration'] >= 5) ? (int)$schedule['slot_duration'] : 30;
                    $slot_ts  = strtotime($datetime);
                    $sched_st = $schedule ? strtotime($date_str . ' ' . $schedule['start_time']) : false;
                    $sched_en = $schedule ? strtotime($date_str . ' ' . $schedule['end_time']) : false;

                    if (!$schedule || $slot_ts < $sched_st || ($slot_ts + ($duration_min * 60)) > $sched_en) {
                        $toast_icon = 'error'; $toast_msg = 'Selected time is outside the doctor\'s working hours.';
                    } else {
                        $pdo->beginTransaction();

                        // Prevent duplicate or overlapping active bookings (Cancelled/Completed do NOT block)
                        if (aegis_has_slot_conflict($pdo, $doc_id, $datetime, $duration_min)) {
                            $pdo->rollBack();
                            $toast_icon = 'error'; $toast_msg = 'Sorry, that time slot is already booked. Please choose another.';
                        } else {
                            $stmt = $pdo->prepare(
                                "INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, status)
                                 VALUES (?, ?, ?, ?, 'Scheduled')"
                            );
                            $stmt->execute([$patient_id, $doc_id, $datetime, $time_str]);

                            try {
                                $notif_title = 'New Appointment Booked';
                                $notif_message = 'A new consultation has been scheduled for ' . date('M d, Y h:i A', strtotime($datetime)) . '.';
                                aegis_notify_once($pdo, $doc_id, $notif_title, $notif_message);
                            } catch (PDOException $e) {
                                error_log('Notification Error: ' . $e->getMessage());
                            }

                            $pdo->commit();
                            $_SESSION['portal_toast'] = ['icon' => 'success', 'msg' => 'Appointment confirmed & scheduled!'];
                            header("Location: patient_portal.php");
                            exit();
                        }
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Smart booking error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Unable to book appointment right now. Please try again.';
            }
        }
    }
}

// --- DELETE INDIVIDUAL APPOINTMENT ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_appt']) && $authenticated_patient_id !== null) {
    try {
        $del_id = ctype_digit((string)$_POST['delete_appt']) ? (int)$_POST['delete_appt'] : 0;
        if ($del_id > 0) {
            $stmt = $pdo->prepare("DELETE FROM appointments WHERE id = ? AND patient_id = ?");
            $stmt->execute([$del_id, $authenticated_patient_id]);
            if ($stmt->rowCount() > 0) {
                $toast_icon = 'info'; $toast_msg = 'Appointment record deleted.';
            } else {
                $toast_icon = 'error'; $toast_msg = 'Appointment not found or not permitted.';
            }
        }
    } catch (PDOException $e) {
        error_log('Delete appointment error: ' . $e->getMessage());
        $toast_icon = 'error'; $toast_msg = 'Failed to delete record.';
    }
}

// --- CLEAR ALL HISTORY ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_all_history']) && $authenticated_patient_id !== null) {
    try {
        $stmt = $pdo->prepare("DELETE FROM appointments WHERE patient_id = ?");
        $stmt->execute([$authenticated_patient_id]);
        $toast_icon = 'info'; $toast_msg = 'All appointment history cleared.';
    } catch (PDOException $e) {
        error_log('Clear history error: ' . $e->getMessage());
        $toast_icon = 'error'; $toast_msg = 'Failed to clear history.';
    }
}

// --- UPDATE PATIENT PROFILE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile']) && $authenticated_patient_id !== null) {
    $age = (int)($_POST['age'] ?? 0);
    $gender = (string)($_POST['gender'] ?? '');
    $weight = trim((string)($_POST['weight'] ?? ''));
    $blood_group = (string)($_POST['blood_group'] ?? '');
    $contact = trim((string)($_POST['phone'] ?? ''));
    $address = trim((string)($_POST['address'] ?? ''));

    try {
        $stmt = $pdo->prepare("UPDATE patients SET age = ?, gender = ?, weight = ?, blood_group = ?, contact = ?, address = ? WHERE patient_id = ?");
        $stmt->execute([$age, $gender, $weight, $blood_group, $contact, $address, $authenticated_patient_id]);

        $refresh = $pdo->prepare("SELECT * FROM patients WHERE patient_id = ? LIMIT 1");
        $refresh->execute([$authenticated_patient_id]);
        $patient_details = $refresh->fetch(PDO::FETCH_ASSOC) ?: $patient_details;

        $toast_icon = 'success'; $toast_msg = 'Your profile details have been updated successfully!';
    } catch (PDOException $e) {
        error_log('Profile update error: ' . $e->getMessage());
        $toast_icon = 'error'; $toast_msg = 'Failed to update profile details.';
    }
}

// --- FETCH ALL DASHBOARD DATA ---
$appointments = [];
$doctors = [];
$gallery = [];
$profile_complete = false;

if ($authenticated_patient_id !== null) {
    try {
        if (!empty($patient_details['age']) && !empty($patient_details['weight'])) {
            $profile_complete = true;
        }

        $stmt = $pdo->prepare("
            SELECT a.id, a.patient_id, a.doctor_id, a.appointment_date, a.appointment_time,
                   a.reason, a.status, a.created_at,
                   u.name AS doctor_name, u.speciality
            FROM appointments a
            LEFT JOIN users u ON a.doctor_id = u.id
            WHERE a.patient_id = ?
            ORDER BY a.id DESC
        ");
        $stmt->execute([$authenticated_patient_id]);
        $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $doctors = $pdo->query("SELECT id, name, speciality, profile_image, experience, joining_date FROM users WHERE LOWER(TRIM(role)) = 'doctor' AND LOWER(TRIM(status)) = 'approved' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $gallery = $pdo->query("SELECT * FROM facility_gallery ORDER BY uploaded_at DESC")->fetchAll(PDO::FETCH_ASSOC);

    } catch (PDOException $e) {
        error_log('Patient portal load error: ' . $e->getMessage());
    }
}
$preselected_doctor_id = (isset($_GET['doctor_id']) && ctype_digit((string)$_GET['doctor_id'])) ? (int)$_GET['doctor_id'] : 0;
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <title>Patient Portal | AegisCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-main: #f8f9fa;
            --bg-card: #ffffff;
            --text-main: #2c3e50;
            --text-muted: #6c757d;
            --theme-primary: #00796b;
            --border-color: rgba(0,0,0,0.1);
        }
        [data-theme="dark"] {
            --bg-main: #0f172a;
            --bg-card: #1e293b;
            --text-main: #f8fafc;
            --text-muted: #cbd5e1;
            --theme-primary: #14b8a6;
            --border-color: rgba(255,255,255,0.1);
        }

        body {
            background-color: var(--bg-main);
            color: var(--text-main);
            font-family: 'Segoe UI', sans-serif;
            background-image: radial-gradient(var(--border-color) 1px, transparent 1px);
            background-size: 30px 30px;
            transition: 0.3s;
        }

       h1, h2, h3, h4, h5, h6, p, label, small, span, strong, th, td, li { color: var(--text-main) !important; transition: 0.3s; }

        .text-muted { color: var(--text-muted) !important; }
        .text-theme { color: var(--theme-primary) !important; }

        .modern-card { background: var(--bg-card); border-radius: 20px; box-shadow: 0 8px 32px rgba(0,0,0,0.05); padding: 40px; border: 1px solid var(--border-color); }
        .btn-theme { background: linear-gradient(45deg, var(--theme-primary), #004d40); color: white !important; border-radius: 10px; font-weight: 600; border: none; transition: 0.3s; }
        .btn-theme:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(0, 121, 107, 0.3); }

        .btn-outline-theme { border: 1px solid var(--theme-primary); color: var(--theme-primary); border-radius: 8px; font-weight: 600; background: transparent; transition: 0.2s; }
        .btn-outline-theme:hover { background: var(--theme-primary); color: white !important; }

        .form-control, .form-select, textarea { background-color: var(--bg-main) !important; color: var(--text-main) !important; border: 1px solid var(--border-color) !important; }
        .form-control:focus, .form-select:focus, textarea:focus { background-color: var(--bg-card) !important; border-color: var(--theme-primary) !important; box-shadow: 0 0 0 0.25rem rgba(20, 184, 166, 0.25) !important; }
        .form-control::placeholder, textarea::placeholder { color: var(--text-muted); opacity: 0.7; }
        .input-group-text { background-color: var(--bg-main) !important; color: var(--text-muted) !important; border-color: var(--border-color) !important; }

        .table { color: var(--text-main) !important; --bs-table-bg: transparent; --bs-table-hover-bg: rgba(20, 184, 166, 0.05); }
        .table-light { background-color: var(--border-color); color: var(--text-main) !important; }
        .table td, .table th { border-bottom-color: var(--border-color); color: var(--text-main) !important; }

        .status-badge { padding: 6px 12px; border-radius: 8px; font-size: 0.85rem; font-weight: bold; }
        .status-pending { background: rgba(255, 193, 7, 0.2); color: #b08d00; }
        .status-scheduled { background: rgba(13, 202, 240, 0.2); color: #087990; }
        .status-arrived { background: rgba(255, 193, 7, 0.2); color: #997404; border: 1px solid rgba(255, 193, 7, 0.35); }
        .status-completed { background: rgba(25, 135, 84, 0.2); color: #146c43; }
        .status-cancelled { background: rgba(220, 53, 69, 0.1); color: #dc3545; border: 1px solid rgba(220, 53, 69, 0.2); }

        .nav-pills .nav-link.active { background-color: var(--theme-primary) !important; color: white !important; box-shadow: 0 4px 10px rgba(0, 121, 107, 0.2); }
        .nav-pills .nav-link { color: var(--text-muted); font-weight: 600; border-radius: 10px; padding: 12px 20px; transition: all 0.3s ease; }

        .doc-card { border: 1px solid var(--border-color); border-radius: 15px; padding: 20px; text-align: center; background: var(--bg-card); transition: 0.3s; cursor: pointer; }
        .doc-card:hover { transform: translateY(-5px); box-shadow: 0 10px 20px rgba(0,0,0,0.1); border-color: var(--theme-primary); }
        .gallery-wrap { cursor: pointer; transition: 0.3s; border-radius: 15px; border: 1px solid var(--border-color); background: var(--bg-card); }
        .gallery-wrap:hover { transform: translateY(-5px); box-shadow: 0 10px 20px rgba(0,0,0,0.1); border-color: var(--theme-primary); }
        .gallery-img { width: 100%; height: 200px; object-fit: cover; border-top-left-radius: 15px; border-top-right-radius: 15px; transition: 0.3s; }

        .theme-toggle { background: transparent; border: 1px solid var(--border-color); color: var(--text-main); font-size: 1.2rem; border-radius: 50%; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.3s; }
        .theme-toggle:hover { background-color: var(--theme-primary); color: white !important; border-color: var(--theme-primary); }

        .modal-content { background-color: var(--bg-card) !important; border: 1px solid var(--border-color); }
        .modal-header { border-bottom: 1px solid var(--border-color); background-color: var(--bg-main); }

        /* STRICT FIX FOR DARK MODE NATIVE ICONS AND BUTTONS */
        [data-theme="dark"] .btn-close { filter: invert(1) grayscale(100%) brightness(200%); }
        [data-theme="dark"] ::-webkit-calendar-picker-indicator { filter: invert(1); cursor: pointer; }
        [data-theme="dark"] ::-webkit-time-picker-indicator { filter: invert(1); cursor: pointer; }
        /* BULLETPROOF DARK MODE CLOSE BUTTON */
        [data-theme="dark"] .btn-close {
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%23ffffff'%3e%3cpath d='M.293.293a1 1 0 011.414 0L8 6.586 14.293.293a1 1 0 111.414 1.414L9.414 8l6.293 6.293a1 1 0 01-1.414 1.414L8 9.414l-6.293 6.293a1 1 0 01-1.414-1.414L6.586 8 .293 1.707a1 1 0 010-1.414z'/%3e%3c/svg%3e") !important;
            opacity: 1 !important;
        }

        /* NUCLEAR BOOTSTRAP 5 TABLE OVERRIDE FOR DARK MODE */
        [data-theme="dark"] table,
        [data-theme="dark"] .table {
            --bs-table-color: var(--text-main) !important;
            --bs-table-bg: transparent !important;
            color: var(--text-main) !important;
        }
        [data-theme="dark"] .table th,
        [data-theme="dark"] .table td,
        [data-theme="dark"] .table thead th,
        [data-theme="dark"] .table-light th {
            color: var(--text-main) !important;
            background-color: var(--bg-card) !important;
            border-color: var(--border-color) !important;
        }

        /* FORCE NOTIFICATIONS TO BE DARK IN DARK MODE */
        [data-theme="dark"] .alert {
            background-color: var(--bg-card) !important;
            border: 1px solid var(--theme-primary) !important;
            color: var(--text-main) !important;
            box-shadow: 0 4px 15px rgba(0,0,0,0.5) !important;
        }
        [data-theme="dark"] .alert strong,
        [data-theme="dark"] .alert i {
            color: var(--theme-primary) !important;
        }

        /* SWEETALERT2 THEME-AWARE TOAST & MODAL STYLING (Fixes invisible white-on-white in Dark Mode) */
        .swal2-container {
            z-index: 2000 !important;
        }
        .swal2-popup.aegis-swal {
            background-color: var(--bg-card) !important;
            color: var(--text-main) !important;
            border: 1px solid var(--border-color) !important;
            border-radius: 14px !important;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.18) !important;
        }
        .swal2-popup.aegis-swal .swal2-title,
        .swal2-popup.aegis-swal .swal2-html-container {
            color: var(--text-main) !important;
        }
        .swal2-popup.aegis-swal .swal2-close {
            color: var(--text-muted) !important;
        }
        .swal2-popup.aegis-swal .swal2-close:hover {
            color: var(--text-main) !important;
        }
        .swal2-popup.aegis-swal .swal2-timer-progress-bar {
            background: var(--theme-primary) !important;
        }
        .swal2-popup.aegis-swal.aegis-swal-success { border-left: 4px solid #198754 !important; }
        .swal2-popup.aegis-swal.aegis-swal-error   { border-left: 4px solid #dc3545 !important; }
        .swal2-popup.aegis-swal.aegis-swal-warning { border-left: 4px solid #f59e0b !important; }
        .swal2-popup.aegis-swal.aegis-swal-info    { border-left: 4px solid #0dcaf0 !important; }

        [data-theme="dark"] .swal2-popup.aegis-swal {
            background-color: #1e293b !important;
            color: #f8fafc !important;
            border: 1px solid rgba(255, 255, 255, 0.18) !important;
            box-shadow: 0 16px 40px rgba(0, 0, 0, 0.6) !important;
        }
        [data-theme="dark"] .swal2-popup.aegis-swal .swal2-title,
        [data-theme="dark"] .swal2-popup.aegis-swal .swal2-html-container {
            color: #f8fafc !important;
        }
        [data-theme="dark"] .swal2-popup.aegis-swal .swal2-close {
            color: #cbd5e1 !important;
        }
        [data-theme="dark"] .swal2-popup.aegis-swal.aegis-swal-success { border-left: 4px solid #4ade80 !important; }
        [data-theme="dark"] .swal2-popup.aegis-swal.aegis-swal-error   { border-left: 4px solid #f87171 !important; }
        [data-theme="dark"] .swal2-popup.aegis-swal.aegis-swal-warning { border-left: 4px solid #fbbf24 !important; }
        [data-theme="dark"] .swal2-popup.aegis-swal.aegis-swal-info    { border-left: 4px solid #38bdf8 !important; }

        /* BOOKING MODAL DARK MODE HEADER & SLOT ERROR CONTRAST */
        [data-theme="dark"] .modal-header.bg-light {
            background-color: var(--bg-main) !important;
            border-bottom-color: var(--border-color) !important;
        }
        .slot-error-msg {
            color: #b02a37 !important;
        }
        [data-theme="dark"] .slot-error-msg {
            color: #fca5a5 !important;
        }
    </style>
</head>
<body>

<?php if (!empty($toast_msg)): ?>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const toastIcon = <?php echo json_encode($toast_icon ?: 'info', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
            const toastMsg  = <?php echo json_encode($toast_msg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
            const isDark    = (localStorage.getItem('aegis_theme') || document.documentElement.getAttribute('data-theme')) === 'dark';
            const iconColorMap = isDark
                ? { success: '#4ade80', error: '#f87171', warning: '#fbbf24', info: '#38bdf8' }
                : { success: '#198754', error: '#dc3545', warning: '#d97706', info: '#0284c7' };

            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: toastIcon,
                iconColor: iconColorMap[toastIcon] || iconColorMap.info,
                title: toastMsg,
                showConfirmButton: false,
                showCloseButton: true,
                timer: toastIcon === 'error' ? 5000 : 4000,
                timerProgressBar: true,
                background: isDark ? '#1e293b' : '#ffffff',
                color: isDark ? '#f8fafc' : '#2c3e50',
                customClass: {
                    popup: 'aegis-swal aegis-swal-' + toastIcon
                },
                didOpen: (toast) => {
                    toast.addEventListener('mouseenter', Swal.stopTimer);
                    toast.addEventListener('mouseleave', Swal.resumeTimer);
                }
            });
        });
    </script>
<?php endif; ?>

<nav class="navbar py-3 sticky-top shadow-sm mb-4" style="background: var(--bg-card); border-bottom: 1px solid var(--border-color);">
    <div class="container d-flex justify-content-between align-items-center">
        <a class="navbar-brand fw-bold" style="color: var(--theme-primary); text-decoration: none;" href="index.php"><i class="bi bi-heart-pulse-fill me-2"></i>Patient Portal</a>
        <div class="d-flex align-items-center gap-3">
            <button class="theme-toggle" id="themeToggle"><i class="bi bi-moon-stars-fill" id="themeIcon"></i></button>
            <?php if(isset($_SESSION['patient_id'])): ?>
                <form method="POST" class="d-inline m-0">
                    <?php echo aegis_csrf_field(); ?>
                    <button type="submit" name="patient_logout" class="btn btn-sm btn-outline-danger fw-bold rounded-pill px-3"><i class="bi bi-box-arrow-right me-1"></i> Logout</button>
                </form>
            <?php else: ?>
                <a href="index.php" class="btn btn-sm btn-outline-secondary fw-bold rounded-pill px-3" style="color: var(--text-main); border-color: var(--border-color);"><i class="bi bi-arrow-left me-1"></i> Home</a>
            <?php endif; ?>
        </div>
    </div>
</nav>

<div class="container py-4">
    <?php if(!isset($_SESSION['patient_id'])): ?>
        <div class="row justify-content-center">
            <div class="col-md-6">
                <div class="modern-card">
                    <ul class="nav nav-pills nav-justified mb-4" id="auth-tabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#login">Log In</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#register">Sign Up</button>
                        </li>
                    </ul>

                    <div class="tab-content">
                        <div class="tab-pane fade show active" id="login">
                            <h4 class="fw-bold mb-4 text-center">Welcome Back</h4>
                            <form method="POST">
                                <?php echo aegis_csrf_field(); ?>
                                <div class="mb-3">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Email Address</label>
                                    <div class="input-group">
                                        <span class="input-group-text border-end-0"><i class="bi bi-envelope"></i></span>
                                        <input type="email" name="email" class="form-control border-start-0" placeholder="you@example.com" required>
                                    </div>
                                </div>
                                <div class="mb-4">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Password</label>
                                    <div class="input-group">
                                        <span class="input-group-text border-end-0"><i class="bi bi-key"></i></span>
                                        <input type="password" name="password" class="form-control border-start-0" placeholder="Enter your password" required>
                                    </div>
                                </div>
                                <button type="submit" name="patient_login" class="btn btn-theme w-100 py-3">
                                    <i class="bi bi-box-arrow-in-right me-2"></i> Log In
                                </button>
                            </form>
                        </div>

                        <div class="tab-pane fade" id="register">
                            <h4 class="fw-bold mb-4 text-center">Create Account</h4>
                            <form method="POST">
                                <?php echo aegis_csrf_field(); ?>
                                <div class="mb-3">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Full Name</label>
                                    <input type="text" name="name" class="form-control" placeholder="John Doe" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Email Address</label>
                                    <input type="email" name="email" class="form-control" placeholder="you@example.com" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Phone Number</label>
                                    <input type="text" name="phone" class="form-control" placeholder="+1 234 567 8900" required>
                                </div>
                                <div class="mb-4">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Create Password</label>
                                    <input type="password" name="password" class="form-control" placeholder="Min 6 characters" minlength="6" required>
                                </div>
                                <button type="submit" name="patient_register" class="btn btn-theme w-100 py-3">
                                    <i class="bi bi-person-plus me-2"></i> Register
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    <?php else: ?>
        <div class="row mb-4 align-items-center">
            <div class="col-md-8">
                <h2 class="fw-bold mb-1">Welcome, <?php echo htmlspecialchars($_SESSION['patient_name']); ?></h2>
                <p class="text-muted">Manage your health journey securely from your portal.</p>
            </div>
            <div class="col-md-4 text-md-end">
                <?php if ($profile_complete): ?>
                    <button type="button" class="btn btn-theme px-4 py-2 shadow-sm" data-bs-toggle="modal" data-bs-target="#bookingModal">
                        <i class="bi bi-calendar-plus me-2"></i>Book Appointment
                    </button>
                <?php else: ?>
                    <a href="complete_profile.php" class="btn btn-danger px-4 py-2 fw-bold shadow-sm">
                        <i class="bi bi-exclamation-circle me-2"></i>Complete Profile to Book
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <div class="modern-card p-0 overflow-hidden bg-transparent">
            <div class="border-bottom p-3" style="background: var(--bg-card);">
                <ul class="nav nav-pills" id="dashboard-tabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#appointments"><i class="bi bi-journal-medical me-2"></i>My Appointments</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="pill" data-bs-target="#profile"><i class="bi bi-person-lines-fill me-2"></i>My Profile</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="pill" data-bs-target="#doctors"><i class="bi bi-people me-2"></i>Our Doctors</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="pill" data-bs-target="#gallery"><i class="bi bi-images me-2"></i>Facilities Gallery</button>
                    </li>
                </ul>
            </div>

            <div class="tab-content p-4" style="background: var(--bg-card);">

                <div class="tab-pane fade show active" id="appointments">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5 class="fw-bold mb-0">Your Consultation History</h5>
                        <?php if(count($appointments) > 0): ?>
                            <form method="POST" onsubmit="return confirm('Are you sure you want to permanently delete ALL your appointment history? This action cannot be undone.');">
                                <?php echo aegis_csrf_field(); ?>
                                <button type="submit" name="clear_all_history" class="btn btn-sm btn-outline-danger fw-bold rounded-pill px-3">
                                    <i class="bi bi-trash3 me-1"></i> Clear All History
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3 py-3">Status</th>
                                    <th class="py-3">Assigned Doctor</th>
                                    <th class="py-3">Date & Time</th>
                                    <th class="py-3 text-end pe-4">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if(count($appointments) > 0): ?>
                                    <?php foreach ($appointments as $appt): ?>
                                        <?php
                                            $stat = strtolower(trim($appt['status'] ?? ''));
                                        ?>
                                        <tr>
                                            <td class="ps-3">
                                                <?php if ($stat === 'pending'): ?>
                                                    <span class="status-badge status-pending"><i class="bi bi-hourglass-split me-1"></i> Waiting for Admin</span>
                                                <?php elseif ($stat === 'arrived'): ?>
                                                    <span class="status-badge status-arrived"><i class="bi bi-person-check me-1"></i> Arrived</span>
                                                <?php elseif ($stat === 'completed'): ?>
                                                    <span class="status-badge status-completed"><i class="bi bi-check-circle me-1"></i> Completed</span>
                                                <?php elseif ($stat === 'cancelled'): ?>
                                                    <span class="status-badge status-cancelled"><i class="bi bi-x-circle me-1"></i> Cancelled</span>
                                                <?php else: ?>
                                                    <span class="status-badge status-scheduled"><i class="bi bi-calendar-check me-1"></i> Scheduled</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($appt['doctor_name'])): ?>
                                                    <strong>Dr. <?php echo htmlspecialchars($appt['doctor_name']); ?></strong><br>
                                                    <small class='text-muted'><?php echo htmlspecialchars($appt['speciality'] ?? ''); ?></small>
                                                <?php else: ?>
                                                    <span class='text-muted fst-italic'>Pending Assignment</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php $fmt_dt = aegis_format_appt_datetime($appt['appointment_date'] ?? null, $appt['appointment_time'] ?? null); ?>
                                                <?php if ($fmt_dt['valid']): ?>
                                                    <strong class='d-block'><?php echo htmlspecialchars($fmt_dt['date']); ?></strong>
                                                    <small class='text-muted'><?php echo htmlspecialchars($fmt_dt['time']); ?></small>
                                                <?php else: ?>
                                                    <span class='text-muted fst-italic'>TBD</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end pe-4">
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this specific appointment record?');">
                                                    <?php echo aegis_csrf_field(); ?>
                                                    <input type="hidden" name="delete_appt" value="<?php echo $appt['id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete Record">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="4" class="text-center p-5 text-muted">
                                            <i class="bi bi-calendar-x fs-1 opacity-50 mb-3 d-block"></i>
                                            No appointments found.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="tab-pane fade" id="profile">
                    <h5 class="fw-bold mb-4">Manage Your Medical Profile</h5>
                    <div class="row">
                        <div class="col-lg-8">
                            <form method="POST">
                                <?php echo aegis_csrf_field(); ?>
                                <div class="row g-3 mb-3">
                                    <div class="col-md-6">
                                        <label class="form-label text-muted fw-bold small text-uppercase">Full Legal Name</label>
                                        <input type="text" class="form-control bg-light" value="<?php echo htmlspecialchars($patient_details['name'] ?? ''); ?>" disabled>
                                        <small class="text-muted fst-italic">Name cannot be changed directly.</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-muted fw-bold small text-uppercase">Registered Email</label>
                                        <input type="email" class="form-control bg-light" value="<?php echo htmlspecialchars($patient_details['email'] ?? ''); ?>" disabled>
                                    </div>
                                </div>

                                <div class="row g-3 mb-3">
                                    <div class="col-md-4">
                                        <label class="form-label text-muted fw-bold small text-uppercase">Age</label>
                                        <input type="number" name="age" class="form-control" value="<?php echo htmlspecialchars($patient_details['age'] ?? ''); ?>" min="0" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label text-muted fw-bold small text-uppercase">Gender</label>
                                        <select name="gender" class="form-select" required>
                                            <option value="" disabled>-- Select --</option>
                                            <option value="Male" <?php echo (isset($patient_details['gender']) && $patient_details['gender'] == 'Male') ? 'selected' : ''; ?>>Male</option>
                                            <option value="Female" <?php echo (isset($patient_details['gender']) && $patient_details['gender'] == 'Female') ? 'selected' : ''; ?>>Female</option>
                                            <option value="Other" <?php echo (isset($patient_details['gender']) && $patient_details['gender'] == 'Other') ? 'selected' : ''; ?>>Other</option>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label text-muted fw-bold small text-uppercase">Weight (kg)</label>
                                        <input type="number" step="0.1" name="weight" class="form-control" value="<?php echo htmlspecialchars($patient_details['weight'] ?? ''); ?>" min="0" required>
                                    </div>
                                </div>

                                <div class="row g-3 mb-3">
                                    <div class="col-md-6">
                                        <label class="form-label text-muted fw-bold small text-uppercase">Blood Group</label>
                                        <select name="blood_group" class="form-select" required>
                                            <option value="" disabled>-- Select --</option>
                                            <?php
                                                $b_groups = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', 'Unknown'];
                                                foreach ($b_groups as $bg) {
                                                    $selected = (isset($patient_details['blood_group']) && $patient_details['blood_group'] == $bg) ? 'selected' : '';
                                                    echo "<option value='{$bg}' {$selected}>{$bg}</option>";
                                                }
                                            ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-muted fw-bold small text-uppercase">Contact Phone</label>
                                        <input type="text" name="phone" class="form-control" value="<?php echo htmlspecialchars($patient_details['contact'] ?? ''); ?>" required>
                                    </div>
                                </div>

                                <div class="mb-4">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Home Address</label>
                                    <textarea name="address" class="form-control" rows="2" required><?php echo htmlspecialchars($patient_details['address'] ?? ''); ?></textarea>
                                </div>

                                <button type="submit" name="update_profile" class="btn btn-theme px-4 py-2 fw-bold">
                                    <i class="bi bi-save me-2"></i> Save Profile Details
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="tab-pane fade" id="doctors">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5 class="fw-bold mb-0">AegisCare Medical Specialists</h5>
                        <small class="text-muted"><i class="bi bi-info-circle me-1"></i>Click a card to view full profile</small>
                    </div>
                    <div class="row g-4">
                        <?php if(count($doctors) > 0): ?>
                            <?php foreach ($doctors as $doc): ?>
                                <div class="col-md-4">
                                    <div class="doc-card" data-bs-toggle="modal" data-bs-target="#docModal<?php echo $doc['id']; ?>">
                                        <?php if (!empty($doc['profile_image']) && $doc['profile_image'] !== 'default.png' && file_exists($doc['profile_image'])): ?>
                                            <img src="<?php echo htmlspecialchars($doc['profile_image'], ENT_QUOTES, 'UTF-8'); ?>" class="rounded-circle mb-3 shadow-sm" style="width: 80px; height: 80px; object-fit: cover;" alt="Dr. <?php echo htmlspecialchars($doc['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php else: ?>
                                            <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-3 shadow-sm" style="width: 80px; height: 80px; font-size: 2rem; background-color: var(--bg-main); color: var(--theme-primary); border: 1px solid var(--border-color);"><i class="bi bi-person-hearts"></i></div>
                                        <?php endif; ?>
                                        <h5 class="fw-bold mb-1">Dr. <?php echo htmlspecialchars($doc['name']); ?></h5>
                                        <span class="badge bg-primary bg-opacity-10 text-primary mb-2"><?php echo htmlspecialchars($doc['speciality'] ?? 'Specialist'); ?></span>
                                        <p class="small text-muted mb-0"><i class="bi bi-briefcase me-1"></i> <?php echo htmlspecialchars($doc['experience'] ?? '10+'); ?> Yrs Exp.</p>
                                    </div>
                                </div>

                                <div class="modal fade" id="docModal<?php echo $doc['id']; ?>" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content shadow-lg border-0" style="border-radius: 16px;">
                                            <div class="modal-header pb-0 border-0">
                                                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
                                            </div>
                                            <div class="modal-body text-center p-4 pt-0">
                                                <?php if (!empty($doc['profile_image']) && $doc['profile_image'] !== 'default.png' && file_exists($doc['profile_image'])): ?>
                                                    <img src="<?php echo htmlspecialchars($doc['profile_image'], ENT_QUOTES, 'UTF-8'); ?>" class="rounded-circle mb-3 shadow" style="width: 120px; height: 120px; object-fit: cover;" alt="Dr. <?php echo htmlspecialchars($doc['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <?php else: ?>
                                                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-3 shadow" style="width: 120px; height: 120px; font-size: 3rem; background-color: var(--bg-main); color: var(--theme-primary); border: 1px solid var(--border-color);"><i class="bi bi-person-hearts"></i></div>
                                                <?php endif; ?>
                                                <h3 class="fw-bold text-theme mb-1">Dr. <?php echo htmlspecialchars($doc['name']); ?></h3>
                                                <p class="fw-bold text-muted mb-4"><?php echo htmlspecialchars($doc['speciality'] ?? 'Senior Physician'); ?></p>

                                                <div class="text-start border-top pt-3">
                                                    <div class="d-flex mb-3">
                                                        <i class="bi bi-briefcase fs-4 text-theme me-3"></i>
                                                        <div>
                                                            <h6 class="fw-bold mb-0">Experience</h6>
                                                            <small class="text-muted"><?php echo ($doc['experience'] !== null && (int)$doc['experience'] > 0) ? ((int)$doc['experience'] . ((int)$doc['experience'] === 1 ? ' Year' : ' Years') . ' of practice') : 'Not specified'; ?></small>
                                                        </div>
                                                    </div>
                                                    <?php if (!empty($doc['joining_date'])): ?>
                                                    <div class="d-flex mb-3">
                                                        <i class="bi bi-calendar-check fs-4 text-theme me-3"></i>
                                                        <div>
                                                            <h6 class="fw-bold mb-0">Joined</h6>
                                                            <small class="text-muted"><?php echo htmlspecialchars(date('M Y', strtotime($doc['joining_date'])), ENT_QUOTES, 'UTF-8'); ?></small>
                                                        </div>
                                                    </div>
                                                    <?php endif; ?>
                                                    <p class="small text-muted mb-0"><i class="bi bi-info-circle me-1"></i>Use the Book Appointment button to schedule a consultation with this specialist.</p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="col-12 text-center p-5 text-muted">
                                <i class="bi bi-people fs-1 opacity-50 mb-3 d-block"></i>
                                No doctors available at the moment.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="tab-pane fade" id="gallery">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5 class="fw-bold mb-0">Hospital Facilities & Instruments</h5>
                        <small class="text-muted"><i class="bi bi-info-circle me-1"></i>Click an image to read details</small>
                    </div>
                    <div class="row g-4">
                        <?php if(count($gallery) > 0): ?>
                            <?php foreach ($gallery as $img): ?>
                                <div class="col-md-4">
                                    <div class="gallery-wrap shadow-sm h-100" data-bs-toggle="modal" data-bs-target="#facModal<?php echo $img['id']; ?>">
                                        <img src="<?php echo htmlspecialchars($img['image_path']); ?>" class="gallery-img">
                                        <div class="p-3 text-center">
                                            <h6 class="fw-bold mb-0 text-truncate"><?php echo htmlspecialchars($img['title']); ?></h6>
                                            <small class="text-theme mt-1 d-block fw-bold">Read details <i class="bi bi-arrow-right"></i></small>
                                        </div>
                                    </div>
                                </div>

                                <div class="modal fade" id="facModal<?php echo $img['id']; ?>" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered modal-lg">
                                        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
                                            <div class="modal-header">
                                                <h5 class="modal-title fw-bold text-theme"><i class="bi bi-heart-pulse-fill me-2"></i><?php echo htmlspecialchars($img['title']); ?></h5>
                                                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body p-0">
                                                <img src="<?php echo htmlspecialchars($img['image_path']); ?>" class="w-100" style="max-height: 450px; object-fit: cover;">
                                                <div class="p-4" style="background: var(--bg-card);">
                                                    <h6 class="fw-bold mb-2">Facility Details & Purpose</h6>
                                                    <p class="mb-0 text-muted" style="line-height: 1.7; font-size: 0.95rem;">
                                                        <?php echo nl2br(htmlspecialchars($img['description'] ?? 'No additional technical details have been provided for this instrument yet.')); ?>
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="col-12 text-center p-5 text-muted">
                                <i class="bi bi-images fs-1 opacity-50 mb-3 d-block"></i>
                                No facility images uploaded yet.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>

        <div class="modal fade" id="bookingModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                    <div class="modal-header bg-light border-bottom">
                        <h5 class="modal-title fw-bold text-theme"><i class="bi bi-calendar-plus me-2"></i>Schedule Appointment</h5>
                        <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <form method="POST" id="smartBookingForm">
                            <?php echo aegis_csrf_field(); ?>
                            <div class="mb-3">
                                <label class="form-label text-muted fw-bold small text-uppercase">1. Choose a Specialist</label>
                                <select name="doctor_id" id="book_doctor" class="form-select bg-light" required>
                                    <option value="" disabled selected>-- Select Doctor --</option>
                                    <?php foreach ($doctors as $doc): ?>
                                        <option value="<?php echo (int)$doc['id']; ?>" <?php echo ($preselected_doctor_id === (int)$doc['id']) ? 'selected' : ''; ?>>Dr. <?php echo htmlspecialchars($doc['name']); ?> (<?php echo htmlspecialchars($doc['speciality'] ?? 'General'); ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label text-muted fw-bold small text-uppercase">2. Pick a Date</label>
                                <input type="date" name="appointment_date" id="book_date" class="form-control bg-light" min="<?php echo date('Y-m-d'); ?>" <?php echo $preselected_doctor_id > 0 ? '' : 'disabled'; ?> required>
                            </div>

                            <div class="mb-4">
                                <label class="form-label text-muted fw-bold small text-uppercase">3. Select a Time</label>
                                <div id="slot_container" class="d-flex flex-wrap gap-2 p-3 rounded border" style="background: var(--bg-main); border-color: var(--border-color) !important;">
                                    <span class="text-muted small w-100 text-center"><i class="bi bi-arrow-up-circle me-1"></i>Select a doctor and date first.</span>
                                </div>
                            </div>

                            <input type="hidden" name="appointment_time" id="book_time" required>
                            <button type="submit" name="request_smart_appointment" id="book_submit" class="btn btn-theme w-100 fw-bold py-3" disabled>
                                Confirm & Book Slot
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

    <?php endif; ?>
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

    if(themeToggleBtn){
        setTheme(savedTheme);
        themeToggleBtn.addEventListener('click', () => {
            setTheme(htmlElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light');
        });
    }

    // --- SMART BOOKING AJAX LOGIC ---
    const doctorSelect = document.getElementById('book_doctor');
    const dateSelect = document.getElementById('book_date');
    const slotContainer = document.getElementById('slot_container');
    const timeInput = document.getElementById('book_time');
    const submitBtn = document.getElementById('book_submit');

    if(doctorSelect && dateSelect) {
        if (doctorSelect.value) {
            dateSelect.disabled = false;
        }
        doctorSelect.addEventListener('change', function() {
            dateSelect.disabled = false;
            fetchSlots();
        });

        dateSelect.addEventListener('change', fetchSlots);

        function fetchSlots() {
            const docId = doctorSelect.value;
            const dateVal = dateSelect.value;

            if(!docId || !dateVal) return;

            slotContainer.innerHTML = '<span class="text-muted small w-100 text-center"><i class="bi bi-hourglass-split me-1"></i>Checking availability...</span>';
            timeInput.value = '';
            submitBtn.disabled = true;

            // Updated strictly to use dynamic window path to prevent 404 URL errors
            const url = window.location.pathname + '?action=fetch_slots&doctor_id=' + docId + '&date=' + dateVal;

            fetch(url)
                .then(response => response.json())
                .then(data => {
                    slotContainer.innerHTML = '';
                    if(data.error) {
                        const errSpan = document.createElement('span');
                        errSpan.className = 'slot-error-msg small w-100 text-center fw-bold';
                        errSpan.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>';
                        errSpan.appendChild(document.createTextNode(String(data.error)));
                        slotContainer.appendChild(errSpan);
                        return;
                    }

                    data.slots.forEach(slot => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'btn btn-outline-theme btn-sm slot-btn';
                        btn.innerText = slot.display;
                        btn.onclick = function() {
                            document.querySelectorAll('.slot-btn').forEach(b => b.classList.replace('btn-theme', 'btn-outline-theme'));
                            this.classList.replace('btn-outline-theme', 'btn-theme');
                            timeInput.value = slot.db_val;
                            submitBtn.disabled = false;
                        };
                        slotContainer.appendChild(btn);
                    });
                })
                .catch(err => {
                    slotContainer.innerHTML = '<span class="text-danger small w-100 text-center">System error checking slots.</span>';
                });
        }
    }
</script>
</body>
</html>