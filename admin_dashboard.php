<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';
require_once 'includes/uploads.php';

// SECURITY CHECK: Verified, approved Admin only
$current_staff = aegis_require_staff($pdo, ['admin']);

// DIRECTORY SETUP
$profiles_dir = 'uploads/profiles/';
$facilities_dir = 'uploads/facilities/';
if (!is_dir($profiles_dir)) { mkdir($profiles_dir, 0755, true); }
if (!is_dir($facilities_dir)) { mkdir($facilities_dir, 0755, true); }

$toast_icon = '';
$toast_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    aegis_verify_csrf();

    // 1. APPROVE, REJECT, OR DELETE PENDING STAFF
    if (isset($_POST['action'], $_POST['target_id'])) {
        $target_id = ctype_digit((string)$_POST['target_id']) ? (int)$_POST['target_id'] : 0;
        if ($target_id <= 0) {
            $toast_icon = 'error'; $toast_msg = 'Invalid staff application ID.';
        } else {
            try {
                if ($_POST['action'] === 'approve') {
                    $stmt = $pdo->prepare("UPDATE users SET status = 'approved' WHERE id = ? AND status = 'pending' AND LOWER(TRIM(role)) IN ('doctor', 'reception')");
                    $stmt->execute([$target_id]);
                    if ($stmt->rowCount() > 0) {
                        $toast_icon = 'success'; $toast_msg = 'Staff account approved!';
                    } else {
                        $toast_icon = 'warning'; $toast_msg = 'Application not found or already processed.';
                    }
                } elseif ($_POST['action'] === 'reject') {
                    $stmt = $pdo->prepare("UPDATE users SET status = 'rejected' WHERE id = ? AND status = 'pending' AND LOWER(TRIM(role)) IN ('doctor', 'reception')");
                    $stmt->execute([$target_id]);
                    if ($stmt->rowCount() > 0) {
                        $toast_icon = 'info'; $toast_msg = 'Staff application rejected.';
                    } else {
                        $toast_icon = 'warning'; $toast_msg = 'Application not found or already processed.';
                    }
                } elseif ($_POST['action'] === 'delete') {
                    $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND status = 'pending' AND LOWER(TRIM(role)) != 'admin'");
                    $stmt->execute([$target_id]);
                    if ($stmt->rowCount() > 0) {
                        $toast_icon = 'info'; $toast_msg = 'Application deleted.';
                    } else {
                        $toast_icon = 'warning'; $toast_msg = 'Application not found or cannot be deleted.';
                    }
                }
            } catch (Exception $e) {
                error_log('Admin pending staff action error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Error updating staff application.';
            }
        }
    }

    // 2. REMOVE ACTIVE STAFF
    if (isset($_POST['delete_staff'])) {
        $staff_id = ctype_digit((string)($_POST['staff_id'] ?? '')) ? (int)$_POST['staff_id'] : 0;
        if ($staff_id <= 0) {
            $toast_icon = 'error'; $toast_msg = 'Invalid staff ID.';
        } elseif ($staff_id === (int)$current_staff['id']) {
            $toast_icon = 'error'; $toast_msg = 'You cannot delete your own admin account.';
        } else {
            try {
                $lookup = $pdo->prepare("SELECT id, role, profile_image FROM users WHERE id = ? LIMIT 1");
                $lookup->execute([$staff_id]);
                $target_staff = $lookup->fetch(PDO::FETCH_ASSOC);

                if (!$target_staff || strtolower(trim((string)$target_staff['role'])) === 'admin') {
                    $toast_icon = 'error'; $toast_msg = 'Staff member not found or protected.';
                } else {
                    $mr_cnt = $pdo->prepare("SELECT COUNT(*) FROM medical_records WHERE doctor_id = ?");
                    $mr_cnt->execute([$staff_id]);
                    $records_owned = (int)$mr_cnt->fetchColumn();

                    if ($records_owned > 0) {
                        $toast_icon = 'warning';
                        $toast_msg = "Cannot remove doctor: {$records_owned} medical record(s) are linked to this account.";
                    } else {
                        $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND LOWER(TRIM(role)) != 'admin'");
                        $stmt->execute([$staff_id]);
                        if ($stmt->rowCount() > 0) {
                            aegis_safe_delete_upload($target_staff['profile_image'] ?? '', $profiles_dir);
                            $toast_icon = 'info'; $toast_msg = 'Staff member permanently removed.';
                        } else {
                            $toast_icon = 'warning'; $toast_msg = 'Staff member could not be removed.';
                        }
                    }
                }
            } catch (Exception $e) {
                error_log('Admin delete staff error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Error removing staff. They may have linked records.';
            }
        }
    }

    // 3. REMOVE PATIENT (CHECK FOREIGN-KEY DEPENDENCIES FIRST)
    if (isset($_POST['delete_patient'])) {
        $patient_id = ctype_digit((string)($_POST['patient_id'] ?? '')) ? (int)$_POST['patient_id'] : 0;
        if ($patient_id <= 0) {
            $toast_icon = 'error'; $toast_msg = 'Invalid patient ID.';
        } else {
            try {
                $appt_stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE patient_id = ?");
                $appt_stmt->execute([$patient_id]);
                $appt_count = (int)$appt_stmt->fetchColumn();

                $mr_stmt = $pdo->prepare("SELECT COUNT(*) FROM medical_records WHERE patient_id = ?");
                $mr_stmt->execute([$patient_id]);
                $mr_count = (int)$mr_stmt->fetchColumn();

                if ($appt_count > 0 || $mr_count > 0) {
                    $toast_icon = 'warning';
                    $toast_msg = "Cannot delete patient: {$appt_count} appointment(s) and {$mr_count} medical record(s) exist.";
                } else {
                    $stmt = $pdo->prepare("DELETE FROM patients WHERE patient_id = ?");
                    $stmt->execute([$patient_id]);
                    if ($stmt->rowCount() > 0) {
                        $toast_icon = 'info'; $toast_msg = 'Patient record permanently removed.';
                    } else {
                        $toast_icon = 'warning'; $toast_msg = 'Patient record not found.';
                    }
                }
            } catch (Exception $e) {
                error_log('Admin delete patient error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Error removing patient. They may have active records.';
            }
        }
    }

    // 4. MANUAL / WALK-IN BOOKING
    if (isset($_POST['manual_book'])) {
        $raw_dt     = str_replace('T', ' ', trim((string)($_POST['appointment_date'] ?? '')));
        $patient_id = ctype_digit((string)($_POST['patient_id'] ?? '')) ? (int)$_POST['patient_id'] : 0;
        $doctor_id  = ctype_digit((string)($_POST['doctor_id'] ?? '')) ? (int)$_POST['doctor_id'] : 0;
        $dt_obj     = DateTimeImmutable::createFromFormat('Y-m-d H:i', substr($raw_dt, 0, 16));

        if ($patient_id <= 0 || $doctor_id <= 0 || !$dt_obj) {
            $toast_icon = 'error'; $toast_msg = 'Please select a valid patient, doctor, and date/time.';
        } else {
            $appt_date = $dt_obj->format('Y-m-d H:i:s');
            $date_only = $dt_obj->format('Y-m-d');
            $time_only = $dt_obj->format('H:i:s');

            try {
                $pat_chk = $pdo->prepare("SELECT name FROM patients WHERE patient_id = ? LIMIT 1");
                $pat_chk->execute([$patient_id]);
                $pat_row = $pat_chk->fetch(PDO::FETCH_ASSOC);

                if (!$pat_row) {
                    $toast_icon = 'error'; $toast_msg = 'Selected patient was not found.';
                } elseif (!aegis_is_approved_doctor($pdo, $doctor_id)) {
                    $toast_icon = 'error'; $toast_msg = 'Selected doctor is not an approved physician.';
                } elseif (aegis_is_doctor_on_leave($pdo, $doctor_id, $date_only)) {
                    $toast_icon = 'error'; $toast_msg = 'Selected doctor is on leave on that date.';
                } elseif (aegis_has_slot_conflict($pdo, $doctor_id, $appt_date, 30)) {
                    $toast_icon = 'error'; $toast_msg = 'Doctor already has a scheduled or arrived appointment at that time.';
                } else {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare(
                        "INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, status)
                         VALUES (?, ?, ?, ?, 'Scheduled')"
                    );
                    $stmt->execute([$patient_id, $doctor_id, $appt_date, $time_only]);

                    aegis_notify_once(
                        $pdo,
                        $doctor_id,
                        'New Appointment Booked',
                        'Admin scheduled ' . $pat_row['name'] . ' for ' . date('M d, Y h:i A', strtotime($appt_date)) . '.'
                    );
                    $pdo->commit();
                    $toast_icon = 'success'; $toast_msg = 'Walk-in appointment booked successfully!';
                }
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Admin manual booking error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Error booking appointment.';
            }
        }
    }

    // 5. ADMIN EMERGENCY CANCEL APPOINTMENT
    if (isset($_POST['admin_cancel_appt'])) {
        $appt_id = ctype_digit((string)($_POST['appt_id'] ?? '')) ? (int)$_POST['appt_id'] : 0;
        $res = aegis_transition_appointment_status($pdo, $appt_id, 'Cancelled', $current_staff);
        if ($res['ok']) {
            $toast_icon = 'info'; $toast_msg = 'Appointment cancelled.';
        } else {
            $toast_icon = 'error'; $toast_msg = $res['error'];
        }
    }

    // 6. UPDATE EXISTING STAFF PROFILE
    if (isset($_POST['update_staff_profile'])) {
        $user_id    = ctype_digit((string)($_POST['staff_id'] ?? '')) ? (int)$_POST['staff_id'] : 0;
        $phone      = trim((string)($_POST['phone'] ?? ''));
        $speciality = trim((string)($_POST['speciality'] ?? ''));
        $exp_raw    = trim((string)($_POST['experience'] ?? ''));

        if ($user_id <= 0) {
            $toast_icon = 'error'; $toast_msg = 'Invalid staff ID.';
        } else {
            try {
                $lookup = $pdo->prepare("SELECT id, role, profile_image FROM users WHERE id = ? AND LOWER(TRIM(role)) != 'admin' LIMIT 1");
                $lookup->execute([$user_id]);
                $existing_staff = $lookup->fetch(PDO::FETCH_ASSOC);

                if (!$existing_staff) {
                    $toast_icon = 'error'; $toast_msg = 'Staff member not found or protected.';
                } else {
                    $is_doc = (strtolower(trim((string)$existing_staff['role'])) === 'doctor');
                    $experience = ($exp_raw !== '') ? (int)$exp_raw : null;

                    if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{7,15}$/', $phone)) {
                        $toast_icon = 'error'; $toast_msg = 'Please enter a valid contact phone number.';
                    } elseif ($is_doc && ($speciality === '' || $experience === null || $experience < 0 || $experience > 80)) {
                        $toast_icon = 'error'; $toast_msg = 'Doctors require a speciality and experience (0-80 years).';
                    } else {
                        $new_img_path = null;
                        $upload_ok = true;

                        if (!empty($_FILES['profile_image']['name'])) {
                            $val = aegis_validate_image_upload($_FILES['profile_image']);
                            if (!$val['ok']) {
                                $upload_ok = false;
                                $toast_icon = 'error'; $toast_msg = $val['error'];
                            } else {
                                $dest = $profiles_dir . 'staff_' . $user_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $val['ext'];
                                if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $dest)) {
                                    $new_img_path = $dest;
                                } else {
                                    $upload_ok = false;
                                    $toast_icon = 'error'; $toast_msg = 'Failed to save uploaded profile photo.';
                                }
                            }
                        }

                        if ($upload_ok) {
                            $db_spec = ($speciality !== '') ? $speciality : null;
                            $db_exp  = ($experience !== null && $experience >= 0) ? $experience : null;

                            if ($new_img_path !== null) {
                                $stmt = $pdo->prepare("UPDATE users SET phone = ?, speciality = ?, experience = ?, profile_image = ? WHERE id = ? AND LOWER(TRIM(role)) != 'admin'");
                                $stmt->execute([$phone !== '' ? $phone : null, $db_spec, $db_exp, $new_img_path, $user_id]);
                                aegis_safe_delete_upload($existing_staff['profile_image'] ?? '', $profiles_dir);
                            } else {
                                $stmt = $pdo->prepare("UPDATE users SET phone = ?, speciality = ?, experience = ? WHERE id = ? AND LOWER(TRIM(role)) != 'admin'");
                                $stmt->execute([$phone !== '' ? $phone : null, $db_spec, $db_exp, $user_id]);
                            }
                            $toast_icon = 'success'; $toast_msg = 'Staff profile updated!';
                        }
                    }
                }
            } catch (Exception $e) {
                error_log('Admin staff update error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Failed to update profile.';
            }
        }
    }

    // 7. UPLOAD NEW FACILITY
    if (isset($_POST['upload_facility'])) {
        $title = trim((string)($_POST['title'] ?? ''));
        $desc  = trim((string)($_POST['description'] ?? ''));

        if ($title === '' || mb_strlen($title) > 100) {
            $toast_icon = 'error'; $toast_msg = 'Please enter a valid facility name (max 100 characters).';
        } elseif ($desc === '') {
            $toast_icon = 'error'; $toast_msg = 'Please provide a facility description.';
        } else {
            $val = aegis_validate_image_upload($_FILES['facility_image'] ?? []);
            if (!$val['ok']) {
                $toast_icon = 'error'; $toast_msg = $val['error'];
            } else {
                $dest = $facilities_dir . 'facility_' . time() . '_' . bin2hex(random_bytes(5)) . '.' . $val['ext'];
                if (move_uploaded_file($_FILES['facility_image']['tmp_name'], $dest)) {
                    try {
                        $stmt = $pdo->prepare("INSERT INTO facility_gallery (title, description, image_path) VALUES (?, ?, ?)");
                        $stmt->execute([$title, $desc, $dest]);
                        $toast_icon = 'success'; $toast_msg = 'Facility added to gallery!';
                    } catch (Exception $e) {
                        aegis_safe_delete_upload($dest, $facilities_dir);
                        error_log('Admin facility insert error: ' . $e->getMessage());
                        $toast_icon = 'error'; $toast_msg = 'Failed to save facility record.';
                    }
                } else {
                    $toast_icon = 'error'; $toast_msg = 'Failed to save uploaded image.';
                }
            }
        }
    }

    // 8. UPDATE EXISTING FACILITY
    if (isset($_POST['update_facility'])) {
        $id    = ctype_digit((string)($_POST['gallery_id'] ?? '')) ? (int)$_POST['gallery_id'] : 0;
        $title = trim((string)($_POST['title'] ?? ''));
        $desc  = trim((string)($_POST['description'] ?? ''));

        if ($id <= 0 || $title === '' || mb_strlen($title) > 100 || $desc === '') {
            $toast_icon = 'error'; $toast_msg = 'Please provide a valid facility ID, name, and description.';
        } else {
            try {
                $lookup = $pdo->prepare("SELECT image_path FROM facility_gallery WHERE id = ? LIMIT 1");
                $lookup->execute([$id]);
                $old_row = $lookup->fetch(PDO::FETCH_ASSOC);

                if (!$old_row) {
                    $toast_icon = 'error'; $toast_msg = 'Gallery item not found.';
                } else {
                    $new_path = null;
                    $upload_ok = true;

                    if (!empty($_FILES['facility_image']['name'])) {
                        $val = aegis_validate_image_upload($_FILES['facility_image']);
                        if (!$val['ok']) {
                            $upload_ok = false;
                            $toast_icon = 'error'; $toast_msg = $val['error'];
                        } else {
                            $dest = $facilities_dir . 'facility_' . time() . '_' . bin2hex(random_bytes(5)) . '.' . $val['ext'];
                            if (move_uploaded_file($_FILES['facility_image']['tmp_name'], $dest)) {
                                $new_path = $dest;
                            } else {
                                $upload_ok = false;
                                $toast_icon = 'error'; $toast_msg = 'Failed to save replacement image.';
                            }
                        }
                    }

                    if ($upload_ok) {
                        if ($new_path !== null) {
                            $stmt = $pdo->prepare("UPDATE facility_gallery SET title = ?, description = ?, image_path = ? WHERE id = ?");
                            $stmt->execute([$title, $desc, $new_path, $id]);
                            aegis_safe_delete_upload($old_row['image_path'] ?? '', $facilities_dir);
                        } else {
                            $stmt = $pdo->prepare("UPDATE facility_gallery SET title = ?, description = ? WHERE id = ?");
                            $stmt->execute([$title, $desc, $id]);
                        }
                        $toast_icon = 'success'; $toast_msg = 'Gallery item updated!';
                    }
                }
            } catch (Exception $e) {
                error_log('Admin facility update error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Failed to update gallery item.';
            }
        }
    }

    // 9. DELETE FACILITY (POST ONLY)
    if (isset($_POST['delete_facility'])) {
        $id = ctype_digit((string)($_POST['facility_id'] ?? '')) ? (int)$_POST['facility_id'] : 0;
        if ($id <= 0) {
            $toast_icon = 'error'; $toast_msg = 'Invalid facility ID.';
        } else {
            try {
                $lookup = $pdo->prepare("SELECT image_path FROM facility_gallery WHERE id = ? LIMIT 1");
                $lookup->execute([$id]);
                $old_row = $lookup->fetch(PDO::FETCH_ASSOC);

                if (!$old_row) {
                    $toast_icon = 'warning'; $toast_msg = 'Gallery item not found.';
                } else {
                    $stmt = $pdo->prepare("DELETE FROM facility_gallery WHERE id = ?");
                    $stmt->execute([$id]);
                    aegis_safe_delete_upload($old_row['image_path'] ?? '', $facilities_dir);
                    $toast_icon = 'info'; $toast_msg = 'Gallery item removed.';
                }
            } catch (Exception $e) {
                error_log('Admin facility delete error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Failed to remove gallery item.';
            }
        }
    }
}

// --- DATA FETCHING (Accurate SQL Counts) ---
$total_patients = $total_doctors = $total_receptionists = $total_appointments = 0;
$appt_status_counts = ['Scheduled' => 0, 'Arrived' => 0, 'Completed' => 0, 'Cancelled' => 0];
$pending_users = $all_patients = $all_doctors = $staff_members = $gallery_images = $master_appointments = [];

try { $total_patients = (int)$pdo->query("SELECT COUNT(*) FROM patients")->fetchColumn(); } catch (Exception $e) { error_log($e->getMessage()); }
try { $total_doctors = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(TRIM(role)) = 'doctor' AND LOWER(TRIM(status)) = 'approved'")->fetchColumn(); } catch (Exception $e) { error_log($e->getMessage()); }
try { $total_receptionists = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(TRIM(role)) IN ('reception', 'receptionist') AND LOWER(TRIM(status)) = 'approved'")->fetchColumn(); } catch (Exception $e) { error_log($e->getMessage()); }
try {
    $rows = $pdo->query("SELECT status, COUNT(*) AS cnt FROM appointments GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $canon = aegis_canonical_status($r['status'] ?? '');
        $cnt = (int)$r['cnt'];
        $total_appointments += $cnt;
        if (isset($appt_status_counts[$canon])) {
            $appt_status_counts[$canon] += $cnt;
        }
    }
} catch (Exception $e) { error_log($e->getMessage()); }

try { $pending_users = $pdo->query("SELECT id, name, role, email, phone, speciality, experience, created_at FROM users WHERE LOWER(TRIM(status)) = 'pending' AND LOWER(TRIM(role)) IN ('doctor', 'reception') ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) { error_log($e->getMessage()); }
try { $all_patients = $pdo->query("SELECT patient_id, name, contact, email, age, gender FROM patients ORDER BY patient_id DESC")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) { error_log($e->getMessage()); }
try { $all_doctors = $pdo->query("SELECT id, name, speciality FROM users WHERE LOWER(TRIM(role)) = 'doctor' AND LOWER(TRIM(status)) = 'approved' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) { error_log($e->getMessage()); }
try { $gallery_images = $pdo->query("SELECT id, title, description, image_path, uploaded_at FROM facility_gallery ORDER BY uploaded_at DESC")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) { error_log($e->getMessage()); }
try { $staff_members = $pdo->query("SELECT id, name, role, email, phone, speciality, experience, profile_image FROM users WHERE LOWER(TRIM(status)) = 'approved' AND LOWER(TRIM(role)) != 'admin' ORDER BY role ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) { error_log($e->getMessage()); }

try {
    $master_appointments = $pdo->query("
        SELECT a.id, a.appointment_date, a.appointment_time, a.status, p.name AS patient_name, p.patient_id, u.name AS doctor_name, u.speciality
        FROM appointments a
        JOIN patients p ON a.patient_id = p.patient_id
        LEFT JOIN users u ON a.doctor_id = u.id
        ORDER BY a.appointment_date DESC, a.id DESC LIMIT 200
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) { error_log($e->getMessage()); }
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <title>Super Admin Dashboard | HMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-main: #f8f9fa; --bg-card: #ffffff; --text-main: #2c3e50; --text-muted: #6c757d;
            --theme-primary: #0d6efd; --border-color: rgba(0,0,0,0.1);
        }
        [data-theme="dark"] {
            --bg-main: #0f172a; --bg-card: #1e293b; --text-main: #f8fafc; --text-muted: #cbd5e1;
            --theme-primary: #3b82f6; --border-color: rgba(255,255,255,0.1);
        }

        body { background-color: var(--bg-main); color: var(--text-main); font-family: 'Segoe UI', system-ui, sans-serif; transition: 0.3s; }
        .sidebar { min-height: 100vh; background-color: #1e293b; }
        .sidebar a { color: #cbd5e1; text-decoration: none; padding: 15px 20px; display: block; transition: 0.3s; }
        .sidebar a:hover { background-color: #334155; border-left: 4px solid var(--theme-primary); color: white; }

        /* STRICT DARK MODE FONT FIXES */
        h1, h2, h3, h4, h5, h6, p, label, small, span, strong, th, td, li { color: var(--text-main) !important; transition: 0.3s; }
        .text-dark { color: var(--text-main) !important; }
        .text-muted { color: var(--text-muted) !important; }
        [data-theme="dark"] .bg-white, [data-theme="dark"] .bg-light { background-color: var(--bg-card) !important; }
        [data-theme="dark"] .modal-content { background-color: var(--bg-card) !important; border-color: var(--border-color) !important; }
        [data-theme="dark"] .btn-close { filter: invert(1) !important; opacity: 1 !important; }
        [data-theme="dark"] .table-light th { background-color: rgba(255,255,255,0.05) !important; }

        /* FIX SWEETALERT NOTIFICATIONS IN DARK MODE */
        [data-theme="dark"] .swal2-popup { background-color: var(--bg-card) !important; color: var(--text-main) !important; border: 1px solid var(--border-color); }
        [data-theme="dark"] .swal2-title { color: var(--text-main) !important; }

        .stat-card { background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 12px; box-shadow: 0 4px 10px rgba(0,0,0,0.02); transition: 0.3s; cursor: pointer; }
        .stat-card:hover { transform: translateY(-5px); box-shadow: 0 10px 20px rgba(0,0,0,0.08); }

        .gallery-card { display: flex; flex-direction: column; height: 100%; border-radius: 12px; overflow: hidden; border: 1px solid var(--border-color); background: var(--bg-card); transition: 0.3s; }
        .gallery-card:hover { transform: translateY(-5px); box-shadow: 0 12px 25px rgba(0,0,0,0.08); border-color: var(--theme-primary); }
        .gallery-img { width: 100%; height: 180px; object-fit: cover; }

        .staff-card { text-align: center; border-radius: 12px; padding: 25px 15px; border: 1px solid var(--border-color); background: var(--bg-card); transition: 0.3s; }
        .staff-card:hover { transform: translateY(-5px); box-shadow: 0 12px 25px rgba(0,0,0,0.08); border-color: var(--theme-primary); }
        .staff-img { width: 90px; height: 90px; object-fit: cover; border-radius: 50%; border: 3px solid var(--bg-main); box-shadow: 0 4px 10px rgba(0,0,0,0.1); }

        .status-badge { padding: 6px 12px; border-radius: 8px; font-size: 0.85rem; font-weight: bold; }
        .status-scheduled { background: rgba(13, 110, 253, 0.1); color: #0d6efd !important; border: 1px solid rgba(13, 110, 253, 0.2); }
        .status-arrived { background: rgba(255, 193, 7, 0.15); color: #997404 !important; border: 1px solid rgba(255, 193, 7, 0.35); }
        .status-completed { background: rgba(25, 135, 84, 0.1); color: #198754 !important; border: 1px solid rgba(25, 135, 84, 0.2); }
        .status-cancelled { background: rgba(220, 53, 69, 0.1); color: #dc3545 !important; border: 1px solid rgba(220, 53, 69, 0.2); }

        .table { --bs-table-bg: transparent; --bs-table-hover-bg: rgba(13, 110, 253, 0.05); border-color: var(--border-color); }
        .table-light { background-color: var(--border-color); }
        .form-control, .form-select { background-color: var(--bg-main) !important; color: var(--text-main) !important; border-color: var(--border-color); }

        .theme-toggle { background: transparent; border: 1px solid var(--border-color); color: var(--text-main); font-size: 1.2rem; border-radius: 50%; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: 0.3s; }
        .theme-toggle:hover { background-color: var(--theme-primary); color: white !important; border-color: var(--theme-primary); }
    </style>
</head>
<body>

<?php if (!empty($toast_msg)): ?>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const toastIcon = <?php echo json_encode($toast_icon ?: 'info', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
            const toastMsg  = <?php echo json_encode($toast_msg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
            const isDark    = (localStorage.getItem('aegis_theme') || document.documentElement.getAttribute('data-theme')) === 'dark';
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: toastIcon,
                title: toastMsg,
                showConfirmButton: false,
                showCloseButton: true,
                timer: toastIcon === 'error' ? 5000 : 3500,
                timerProgressBar: true,
                background: isDark ? '#1e293b' : '#ffffff',
                color: isDark ? '#f8fafc' : '#2c3e50'
            });
        });
    </script>
<?php endif; ?>

<div class="container-fluid">
    <div class="row">

        <!-- SIDEBAR -->
        <div class="col-md-2 p-0 sidebar d-none d-md-block">
            <h4 class="text-white text-center py-4 border-bottom border-secondary border-opacity-25">HMS Admin</h4>
            <a href="admin_dashboard.php" style="background-color: rgba(255,255,255,0.05); border-left: 4px solid var(--theme-primary);"><i class="bi bi-speedometer2 me-2"></i> Dashboard</a>
            <a href="manage_users.php"><i class="bi bi-people-fill me-2"></i> Manage Staff</a>
            <a href="manage_patients.php"><i class="bi bi-person-lines-fill me-2"></i> Manage Patients</a>
            <a href="manage_appointments.php"><i class="bi bi-calendar2-week me-2"></i> Appointments</a>
            <a href="register.php"><i class="bi bi-person-plus me-2"></i> Register New Staff</a>
            <hr class="border-secondary border-opacity-25 my-4">
            <a href="index.php"><i class="bi bi-house-door me-2"></i> Live Website</a>
            <a href="logout.php" class="text-danger mt-2"><i class="bi bi-box-arrow-right me-2"></i> Logout</a>
        </div>

        <div class="col-md-10 p-4">

            <div class="d-flex justify-content-between align-items-center mb-4">
                <h3 class="fw-bold">Super Admin Dashboard</h3>
                <div class="d-flex align-items-center gap-3">
                    <span class="fs-6 d-none d-md-block">Welcome, <strong><?php echo htmlspecialchars($_SESSION['name'] ?? 'Admin'); ?></strong></span>
                    <button class="theme-toggle" id="themeToggle"><i class="bi bi-moon-stars-fill" id="themeIcon"></i></button>
                </div>
            </div>

            <!-- CLICKABLE STATS CARDS -->
            <div class="row mb-4 g-4">
                <!-- Click opens Patients Modal -->
                <div class="col-md-3" data-bs-toggle="modal" data-bs-target="#patientsModal">
                    <div class="stat-card p-4 border-top border-primary border-4 h-100">
                        <h6 class="text-muted fw-bold mb-1 text-uppercase small">Registered Patients</h6>
                        <h2 class="fw-bold mb-0 text-primary" style="color: var(--theme-primary) !important;"><?php echo $total_patients; ?></h2>
                        <small class="text-muted"><i class="bi bi-box-arrow-up-right me-1"></i>Click to view directory</small>
                    </div>
                </div>
                <!-- Click scrolls to Active Staff -->
                <div class="col-md-3" onclick="document.getElementById('staff-manager').scrollIntoView({behavior: 'smooth'});">
                    <div class="stat-card p-4 border-top border-success border-4 h-100">
                        <h6 class="text-muted fw-bold mb-1 text-uppercase small">Active Doctors</h6>
                        <h2 class="fw-bold mb-0 text-success" style="color: #198754 !important;"><?php echo $total_doctors; ?></h2>
                        <small class="text-muted"><i class="bi bi-arrow-down-circle me-1"></i>Click to view staff</small>
                    </div>
                </div>
                <!-- Click scrolls to Active Staff -->
                <div class="col-md-3" onclick="document.getElementById('staff-manager').scrollIntoView({behavior: 'smooth'});">
                    <div class="stat-card p-4 border-top border-info border-4 h-100">
                        <h6 class="text-muted fw-bold mb-1 text-uppercase small">Receptionists</h6>
                        <h2 class="fw-bold mb-0 text-info" style="color: #0dcaf0 !important;"><?php echo $total_receptionists; ?></h2>
                        <small class="text-muted"><i class="bi bi-arrow-down-circle me-1"></i>Click to view staff</small>
                    </div>
                </div>
                <!-- Click opens Schedule Modal -->
                <div class="col-md-3" data-bs-toggle="modal" data-bs-target="#scheduleModal">
                    <div class="stat-card p-4 border-top border-warning border-4 h-100">
                        <h6 class="text-muted fw-bold mb-1 text-uppercase small">Total Appts Handled</h6>
                        <h2 class="fw-bold mb-0 text-warning" style="color: #ffc107 !important;"><?php echo $total_appointments; ?></h2>
                        <small class="text-muted d-block mt-1">
                            S:<?php echo $appt_status_counts['Scheduled']; ?> &middot;
                            A:<?php echo $appt_status_counts['Arrived']; ?> &middot;
                            C:<?php echo $appt_status_counts['Completed']; ?> &middot;
                            X:<?php echo $appt_status_counts['Cancelled']; ?>
                        </small>
                    </div>
                </div>
            </div>

            <!-- MANUAL BOOKING & PENDING STAFF ROW -->
            <div class="row g-4 mb-5">

                <!-- MANUAL WALK-IN BOOKING -->
                <div class="col-lg-4">
                    <div class="card shadow-sm border-0 p-4 h-100 border-top border-primary border-4" style="background: var(--bg-card);">
                        <h5 class="fw-bold mb-3"><i class="bi bi-person-walking text-primary me-2"></i>Walk-In Booking</h5>
                        <p class="text-muted small mb-4">Schedule a walk-in patient or offline booking.</p>

                        <form method="POST" class="row g-3">
                            <?php echo aegis_csrf_field(); ?>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-muted">Select Patient</label>
                                <select name="patient_id" class="form-select" required>
                                    <option value="" disabled selected>-- Select Patient --</option>
                                    <?php foreach ($all_patients as $pt): ?>
                                        <option value="<?php echo $pt['patient_id']; ?>"><?php echo htmlspecialchars($pt['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-muted">Assign Doctor</label>
                                <select name="doctor_id" class="form-select" required>
                                    <option value="" disabled selected>-- Select Doctor --</option>
                                    <?php foreach ($all_doctors as $doc): ?>
                                        <option value="<?php echo $doc['id']; ?>">Dr. <?php echo htmlspecialchars($doc['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-muted">Date & Time</label>
                                <input type="datetime-local" name="appointment_date" class="form-control" required>
                            </div>
                            <div class="col-12 mt-4">
                                <button type="submit" name="manual_book" class="btn btn-primary w-100 fw-bold py-2">Book Appointment</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- PENDING STAFF APPLICATIONS -->
                <div class="col-lg-8">
                    <div class="card shadow-sm border-0 h-100 border-top border-danger border-4" style="background: var(--bg-card);">
                        <div class="card-header py-3 border-bottom d-flex justify-content-between align-items-center" style="background: transparent;">
                            <h5 class="fw-bold mb-0"><i class="bi bi-person-fill-exclamation text-danger me-2"></i>Pending Staff Access</h5>
                            <span class="badge bg-danger rounded-pill"><?php echo count($pending_users); ?> New</span>
                        </div>
                        <div class="card-body p-0" style="max-height: 400px; overflow-y: auto;">
                            <?php if (count($pending_users) > 0): ?>
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="table-light sticky-top">
                                        <tr>
                                            <th class="ps-4">Applicant Name</th>
                                            <th>Requested Role</th>
                                            <th>Email Address</th>
                                            <th class="text-end pe-4">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pending_users as $user): ?>
                                            <tr>
                                                <td class="ps-4"><strong><?php echo htmlspecialchars($user['name']); ?></strong></td>
                                                <td><span class="badge bg-secondary"><?php echo htmlspecialchars($user['role']); ?></span></td>
                                                <td><?php echo htmlspecialchars($user['email']); ?></td>
                                                <td class="text-end pe-4">
                                                    <form method="POST" class="d-inline">
                                                        <?php echo aegis_csrf_field(); ?>
                                                        <input type="hidden" name="target_id" value="<?php echo (int)$user['id']; ?>">
                                                        <button type="submit" name="action" value="approve" class="btn btn-sm btn-success fw-bold px-3">Approve</button>
                                                        <button type="submit" name="action" value="reject" class="btn btn-sm btn-outline-warning fw-bold ms-1" onclick="return confirm('Reject this application?');">Reject</button>
                                                        <button type="submit" name="action" value="delete" class="btn btn-sm btn-outline-danger fw-bold ms-1" onclick="return confirm('Delete this application?');"><i class="bi bi-trash"></i></button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php else: ?>
                                <div class="p-5 text-center text-muted">
                                    <i class="bi bi-shield-check fs-1 d-block mb-3 opacity-50"></i>
                                    <p class="mb-0">All staff applications have been processed.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

            </div>

            <!-- LIVE STAFF MANAGER (Scroll Target) -->
            <div id="staff-manager" class="card shadow-sm border-0 mb-5" style="background: var(--bg-card);">
                <div class="card-header py-3 border-bottom d-flex justify-content-between align-items-center" style="background: transparent;">
                    <h5 class="fw-bold mb-0"><i class="bi bi-person-badge text-success me-2"></i>Active Staff Manager</h5>
                    <a href="register.php" class="btn btn-sm btn-success fw-bold"><i class="bi bi-plus-lg me-1"></i> Add Staff</a>
                </div>
                <div class="card-body p-4">
                    <div class="row g-4">
                        <?php if (count($staff_members) > 0): ?>
                            <?php foreach ($staff_members as $staff): ?>
                                <div class="col-md-4 col-lg-3">
                                    <div class="staff-card shadow-sm">
                                        <?php if (!empty($staff['profile_image']) && $staff['profile_image'] !== 'default.png' && file_exists($staff['profile_image'])): ?>
                                            <img src="<?php echo htmlspecialchars($staff['profile_image']); ?>" class="staff-img mb-3">
                                        <?php else: ?>
                                            <div class="staff-img mx-auto mb-3 d-flex align-items-center justify-content-center fs-1" style="background: var(--bg-main); color: var(--theme-primary);"><i class="bi bi-person-fill"></i></div>
                                        <?php endif; ?>

                                        <h6 class="fw-bold mb-1 text-truncate">
                                            <?php echo strtolower($staff['role']) == 'doctor' ? 'Dr. ' : ''; ?>
                                            <?php echo htmlspecialchars($staff['name']); ?>
                                        </h6>
                                        <span class="badge bg-primary bg-opacity-10 text-primary mb-3 text-uppercase"><?php echo htmlspecialchars($staff['role']); ?></span>

                                        <div class="border-top pt-3 d-flex gap-2" style="border-color: var(--border-color) !important;">
                                            <button type="button" class="btn btn-sm btn-outline-primary w-100 fw-bold" data-bs-toggle="modal" data-bs-target="#editStaffModal<?php echo $staff['id']; ?>"><i class="bi bi-pencil-square"></i> Edit</button>
                                            <form method="POST" class="w-100" onsubmit="return confirm('Warning: Permanently remove this staff member from the system?');">
                                                <?php echo aegis_csrf_field(); ?>
                                                <input type="hidden" name="staff_id" value="<?php echo $staff['id']; ?>">
                                                <button type="submit" name="delete_staff" class="btn btn-sm btn-outline-danger w-100 fw-bold" title="Remove User"><i class="bi bi-trash"></i> Remove</button>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <!-- MODAL: EDIT STAFF -->
                                <div class="modal fade" id="editStaffModal<?php echo $staff['id']; ?>" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content shadow-lg border-0" style="border-radius: 16px;">
                                            <div class="modal-header border-bottom">
                                                <h5 class="modal-title fw-bold text-primary"><i class="bi bi-pencil-square me-2"></i>Update Profile</h5>
                                                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body p-4 text-start">
                                                <form method="POST" enctype="multipart/form-data">
                                                    <?php echo aegis_csrf_field(); ?>
                                                    <input type="hidden" name="staff_id" value="<?php echo $staff['id']; ?>">
                                                    <div class="mb-3">
                                                        <label class="form-label text-muted fw-bold small text-uppercase">Full Name</label>
                                                        <input type="text" class="form-control text-muted" value="<?php echo htmlspecialchars($staff['name']); ?>" disabled>
                                                    </div>
                                                    <div class="row g-3 mb-3">
                                                        <div class="col-md-6">
                                                            <label class="form-label text-muted fw-bold small text-uppercase">Speciality / Title</label>
                                                            <input type="text" name="speciality" class="form-control" value="<?php echo htmlspecialchars($staff['speciality'] ?? ''); ?>" <?php echo strtolower($staff['role']) === 'doctor' ? 'required' : ''; ?>>
                                                        </div>
                                                        <div class="col-md-6">
                                                            <label class="form-label text-muted fw-bold small text-uppercase">Experience (Yrs)</label>
                                                            <input type="number" name="experience" class="form-control" value="<?php echo htmlspecialchars($staff['experience'] ?? ''); ?>" min="0" <?php echo strtolower($staff['role']) === 'doctor' ? 'required' : ''; ?>>
                                                        </div>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label text-muted fw-bold small text-uppercase">Contact Phone</label>
                                                        <input type="text" name="phone" class="form-control" value="<?php echo htmlspecialchars($staff['phone'] ?? ''); ?>">
                                                    </div>
                                                    <div class="mb-4 pt-3 border-top" style="border-color: var(--border-color) !important;">
                                                        <label class="form-label text-muted fw-bold small text-uppercase">Replace Photo</label>
                                                        <input type="file" name="profile_image" class="form-control">
                                                    </div>
                                                    <button type="submit" name="update_staff_profile" class="btn btn-primary w-100 fw-bold py-2">Save Updates</button>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p class="text-center text-muted mb-0 w-100 py-4"><i class="bi bi-people fs-1 opacity-25 d-block mb-3"></i>No active staff.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <hr class="my-5 border-secondary border-opacity-25">
            <h4 class="fw-bold mb-4 text-secondary">Content Manager</h4>

            <!-- ADD INSTRUMENT & LIVE GALLERY -->
            <div class="row g-4 mb-5">
                <div class="col-md-4">
                    <div class="card shadow-sm border-0 p-4 h-100" style="background: var(--bg-card);">
                        <h5 class="fw-bold mb-3"><i class="bi bi-building-add text-primary me-2"></i>Add Facility Image</h5>
                        <form method="POST" enctype="multipart/form-data">
                            <?php echo aegis_csrf_field(); ?>
                            <div class="mb-3"><input type="text" name="title" class="form-control" placeholder="Facility/Instrument Name" required></div>
                            <div class="mb-3"><textarea name="description" class="form-control" rows="4" placeholder="Overview paragraph(s). Use blank lines between paragraphs and start lines with '- ' for instruments, equipment, or services." required></textarea></div>
                            <div class="mb-4"><input type="file" name="facility_image" class="form-control" required></div>
                            <button name="upload_facility" class="btn btn-primary w-100 fw-bold">Publish to Website</button>
                        </form>
                    </div>
                </div>

                <div class="col-md-8">
                    <div class="card shadow-sm border-0 h-100" style="background: var(--bg-card);">
                        <div class="card-header py-3 border-bottom d-flex justify-content-between align-items-center" style="background: transparent;">
                            <h5 class="fw-bold mb-0"><i class="bi bi-images text-info me-2"></i>Website Gallery Manager</h5>
                        </div>
                        <div class="card-body p-3" style="max-height: 400px; overflow-y: auto;">
                            <div class="row g-3">
                                <?php if (count($gallery_images) > 0): ?>
                                    <?php foreach ($gallery_images as $img): ?>
                                        <div class="col-md-6">
                                            <div class="gallery-card shadow-sm">
                                                <?php if (!empty($img['image_path']) && file_exists($img['image_path'])): ?>
                                                    <img src="<?php echo htmlspecialchars($img['image_path'], ENT_QUOTES, 'UTF-8'); ?>" class="gallery-img" alt="<?php echo htmlspecialchars($img['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <?php else: ?>
                                                    <div class="gallery-img d-flex align-items-center justify-content-center text-muted" style="background: var(--bg-main);"><i class="bi bi-image fs-1 opacity-50"></i></div>
                                                <?php endif; ?>
                                                <div class="p-3 flex-grow-1">
                                                    <h6 class="fw-bold mb-1 text-truncate"><?php echo htmlspecialchars($img['title'], ENT_QUOTES, 'UTF-8'); ?></h6>
                                                </div>
                                                <div class="p-2 border-top d-flex justify-content-between align-items-center" style="border-color: var(--border-color) !important;">
                                                    <button type="button" class="btn btn-sm btn-outline-primary px-3 fw-bold" data-bs-toggle="modal" data-bs-target="#editGalleryModal<?php echo (int)$img['id']; ?>"><i class="bi bi-pencil-square"></i> Edit</button>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Permanently delete this item?');">
                                                        <?php echo aegis_csrf_field(); ?>
                                                        <input type="hidden" name="facility_id" value="<?php echo (int)$img['id']; ?>">
                                                        <button type="submit" name="delete_facility" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- MODAL: EDIT FACILITY -->
                                        <div class="modal fade" id="editGalleryModal<?php echo $img['id']; ?>" tabindex="-1" aria-hidden="true">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <div class="modal-content shadow-lg border-0" style="border-radius: 16px;">
                                                    <div class="modal-header border-bottom">
                                                        <h5 class="modal-title fw-bold text-primary"><i class="bi bi-pencil-square me-2"></i>Edit Gallery Item</h5>
                                                        <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body p-4">
                                                        <form method="POST" enctype="multipart/form-data">
                                                            <?php echo aegis_csrf_field(); ?>
                                                            <input type="hidden" name="gallery_id" value="<?php echo $img['id']; ?>">
                                                            <div class="mb-3">
                                                                <label class="form-label text-muted fw-bold small text-uppercase">Facility Name</label>
                                                                <input type="text" name="title" class="form-control" value="<?php echo htmlspecialchars($img['title']); ?>" required>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label text-muted fw-bold small text-uppercase">Description</label>
                                                                <textarea name="description" class="form-control" rows="4" placeholder="Use blank lines for paragraphs and '- ' for equipment/service bullet items." required><?php echo htmlspecialchars($img['description'] ?? ''); ?></textarea>
                                                            </div>
                                                            <div class="mb-4 pt-2 border-top" style="border-color: var(--border-color) !important;">
                                                                <label class="form-label text-muted fw-bold small text-uppercase">Replace Photo</label>
                                                                <input type="file" name="facility_image" class="form-control">
                                                            </div>
                                                            <button type="submit" name="update_facility" class="btn btn-primary w-100 fw-bold py-2">Save Changes</button>
                                                        </form>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="col-12 text-center text-muted py-5"><p class="mb-0">No images uploaded.</p></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- ================= MODALS SECTION ================= -->

<!-- 1. PATIENT DIRECTORY MODAL -->
<div class="modal fade" id="patientsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
            <div class="modal-header border-bottom d-flex justify-content-between align-items-center">
                <h5 class="modal-title fw-bold text-primary"><i class="bi bi-people-fill me-2"></i>Complete Patient Directory</h5>
                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th class="ps-4 py-3 text-uppercase small fw-bold">ID</th>
                            <th class="py-3 text-uppercase small fw-bold">Patient Name</th>
                            <th class="py-3 text-uppercase small fw-bold">Contact Info</th>
                            <th class="py-3 text-uppercase small fw-bold">Email Address</th>
                            <th class="text-end pe-4 py-3 text-uppercase small fw-bold">Admin Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($all_patients) > 0): ?>
                            <?php foreach ($all_patients as $pt): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-muted">#<?php echo str_pad((string)$pt['patient_id'], 4, '0', STR_PAD_LEFT); ?></td>
                                    <td><strong style="color: var(--text-main);"><?php echo htmlspecialchars((string)($pt['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><span class="badge bg-secondary bg-opacity-10 text-secondary border"><i class="bi bi-telephone me-1"></i><?php echo htmlspecialchars((string)($pt['contact'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></span></td>
                                    <td><?php echo htmlspecialchars((string)($pt['email'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="text-end pe-4">
                                        <form method="POST" onsubmit="return confirm('Remove this patient record? Patients with existing appointments or medical records cannot be deleted.');">
                                            <?php echo aegis_csrf_field(); ?>
                                            <input type="hidden" name="patient_id" value="<?php echo (int)$pt['patient_id']; ?>">
                                            <button type="submit" name="delete_patient" class="btn btn-sm btn-outline-danger fw-bold"><i class="bi bi-trash"></i> Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="text-center p-5 text-muted">No patients registered yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- 2. MASTER HOSPITAL SCHEDULE MODAL -->
<div class="modal fade" id="scheduleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
            <div class="modal-header border-bottom d-flex justify-content-between align-items-center">
                <div>
                    <h5 class="modal-title fw-bold text-warning mb-1" style="color: #ffc107 !important;"><i class="bi bi-hospital-fill me-2"></i>Live Master Hospital Schedule</h5>
                    <small class="text-muted">
                        Scheduled: <strong><?php echo $appt_status_counts['Scheduled']; ?></strong> &middot;
                        Arrived: <strong><?php echo $appt_status_counts['Arrived']; ?></strong> &middot;
                        Completed: <strong><?php echo $appt_status_counts['Completed']; ?></strong> &middot;
                        Cancelled: <strong><?php echo $appt_status_counts['Cancelled']; ?></strong>
                    </small>
                </div>
                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th class="ps-4 py-3 text-uppercase small fw-bold">Date & Time</th>
                            <th class="py-3 text-uppercase small fw-bold">Patient</th>
                            <th class="py-3 text-uppercase small fw-bold">Attending Doctor</th>
                            <th class="py-3 text-uppercase small fw-bold">Status</th>
                            <th class="text-end pe-4 py-3 text-uppercase small fw-bold">Admin Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($master_appointments) > 0): ?>
                            <?php foreach ($master_appointments as $appt): ?>
                                <?php
                                    $stat_canon = aegis_canonical_status($appt['status'] ?? '');
                                    $fmt = aegis_format_appt_datetime($appt['appointment_date'] ?? null, $appt['appointment_time'] ?? null);
                                ?>
                                <tr>
                                    <td class="ps-4">
                                        <?php if ($fmt['valid']): ?>
                                            <strong class="d-block" style="color: var(--text-main);"><?php echo htmlspecialchars($fmt['date']); ?></strong>
                                            <small class="text-primary fw-bold"><i class="bi bi-clock me-1"></i><?php echo htmlspecialchars($fmt['time']); ?></small>
                                        <?php else: ?>
                                            <strong class="d-block text-muted">TBD</strong>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong style="color: var(--text-main);"><?php echo htmlspecialchars($appt['patient_name']); ?></strong><br>
                                        <small class="text-muted">ID: #<?php echo str_pad($appt['patient_id'], 4, '0', STR_PAD_LEFT); ?></small>
                                    </td>
                                    <td>
                                        <?php if(!empty($appt['doctor_name'])): ?>
                                            <span style="color: var(--text-main);">Dr. <?php echo htmlspecialchars($appt['doctor_name']); ?></span><br>
                                            <small class="text-muted"><?php echo htmlspecialchars($appt['speciality'] ?? ''); ?></small>
                                        <?php else: ?>
                                            <span class="text-danger small fw-bold">Unassigned Walk-in</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($stat_canon === 'Completed'): ?>
                                            <span class="status-badge status-completed"><i class="bi bi-check-circle me-1"></i> Completed</span>
                                        <?php elseif ($stat_canon === 'Cancelled'): ?>
                                            <span class="status-badge status-cancelled"><i class="bi bi-x-circle me-1"></i> Cancelled</span>
                                        <?php elseif ($stat_canon === 'Arrived'): ?>
                                            <span class="status-badge status-arrived"><i class="bi bi-person-check me-1"></i> Arrived</span>
                                        <?php else: ?>
                                            <span class="status-badge status-scheduled"><i class="bi bi-calendar-event me-1"></i> Scheduled</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-4">
                                        <?php if ($stat_canon === 'Scheduled' || $stat_canon === 'Arrived'): ?>
                                            <form method="POST" onsubmit="return confirm('Are you sure you want to cancel this booking?');">
                                                <?php echo aegis_csrf_field(); ?>
                                                <input type="hidden" name="appt_id" value="<?php echo (int)$appt['id']; ?>">
                                                <button type="submit" name="admin_cancel_appt" class="btn btn-sm btn-outline-danger fw-bold"><i class="bi bi-x-circle me-1"></i> Cancel Booking</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="text-muted small"><i class="bi bi-lock me-1"></i> Locked</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="text-center p-5 text-muted">No appointments recorded in the system yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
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

    if(themeToggleBtn){
        setTheme(savedTheme);
        themeToggleBtn.addEventListener('click', () => {
            setTheme(htmlElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light');
        });
    }
</script>
</body>
</html>