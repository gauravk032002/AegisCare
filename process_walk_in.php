<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';

// --- 1. SECURITY BOUNCER ---
$current_staff = aegis_require_staff($pdo, ['reception', 'admin']);

// --- 2. HANDLE WALK-IN FORM SUBMISSION ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_walk_in'])) {
    aegis_verify_csrf();
    $name           = trim((string)($_POST['walk_in_name'] ?? ''));
    $phone          = trim((string)($_POST['walk_in_phone'] ?? ''));
    $dob            = trim((string)($_POST['walk_in_dob'] ?? ''));
    $gender         = trim((string)($_POST['walk_in_gender'] ?? ''));
    $blood_group    = trim((string)($_POST['walk_in_blood'] ?? ''));
    $raw_doctor_id  = (string)($_POST['walk_in_doctor'] ?? '');
    $symptoms       = trim((string)($_POST['walk_in_symptoms'] ?? ''));
    $doctor_message = trim((string)($_POST['doctor_message'] ?? ''));

    $allowed_genders = ['Male', 'Female', 'Other'];
    $allowed_blood   = ['', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
    $dob_obj         = aegis_parse_date($dob);

    if (
        $name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100 ||
        !preg_match('/^[0-9+\-\s()]{7,20}$/', $phone) ||
        !$dob_obj || $dob_obj > new DateTimeImmutable('today') ||
        !in_array($gender, $allowed_genders, true) ||
        !in_array($blood_group, $allowed_blood, true) ||
        $symptoms === '' ||
        !ctype_digit($raw_doctor_id) || (int)$raw_doctor_id <= 0
    ) {
        header('Location: reception_dashboard.php?error=invalid_input');
        exit();
    }

    $doctor_id = (int)$raw_doctor_id;
    $age = (int)$dob_obj->diff(new DateTimeImmutable('today'))->y;
    $final_clinical_notes = 'SYMPTOMS: ' . $symptoms;
    if ($doctor_message !== '') {
        $final_clinical_notes .= ' | RECEPTIONIST NOTE: ' . $doctor_message;
    }
    $final_clinical_notes = mb_substr($final_clinical_notes, 0, 255);

    $today        = date('Y-m-d');
    $current_time = date('H:i:s');
    $now_datetime = $today . ' ' . $current_time;
    $phone_short  = mb_substr($phone, 0, 15);
    $contact_val  = mb_substr($phone, 0, 20);

    try {
        if (!aegis_is_approved_doctor($pdo, $doctor_id)) {
            header('Location: reception_dashboard.php?error=invalid_doctor');
            exit();
        }

        if (aegis_is_doctor_on_leave($pdo, $doctor_id, $today)) {
            header('Location: reception_dashboard.php?error=doctor_on_leave');
            exit();
        }

        $pdo->beginTransaction();

        // Double-booking blocker: only Scheduled and Arrived appointments block slots
        if (aegis_has_slot_conflict($pdo, $doctor_id, $now_datetime, 30)) {
            $pdo->rollBack();
            header('Location: reception_dashboard.php?error=doctor_busy');
            exit();
        }

        // Reuse existing patient record if contact already exists; otherwise create in `patients`
        $existing_stmt = $pdo->prepare('SELECT patient_id FROM patients WHERE contact = ? LIMIT 1');
        $existing_stmt->execute([$contact_val]);
        $existing_pid = $existing_stmt->fetchColumn();

        if ($existing_pid) {
            $patient_id = (int)$existing_pid;
        } else {
            $stmt_patient = $pdo->prepare(
                'INSERT INTO patients (name, age, gender, phone, contact, blood_group)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt_patient->execute([
                $name,
                $age,
                $gender,
                $phone_short,
                $contact_val,
                $blood_group !== '' ? $blood_group : null,
            ]);
            $patient_id = (int)$pdo->lastInsertId();
        }

        // Insert appointment linked properly to patients.patient_id and users.id
        $stmt_appt = $pdo->prepare(
            "INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, status, reason)
             VALUES (?, ?, ?, ?, 'Scheduled', ?)"
        );
        $stmt_appt->execute([$patient_id, $doctor_id, $now_datetime, $current_time, $final_clinical_notes]);

        // Notify assigned doctor (deduplicated)
        aegis_notify_once(
            $pdo,
            $doctor_id,
            'New Walk-In Appointment',
            "Walk-in patient {$name} has been scheduled for " . date('M d, Y h:i A', strtotime($now_datetime)) . '.'
        );

        $pdo->commit();
        header('Location: reception_dashboard.php?msg=success');
        exit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Walk-in registration error: ' . $e->getMessage());
        header('Location: reception_dashboard.php?error=db_fail');
        exit();
    }
}

header('Location: reception_dashboard.php');
exit();
