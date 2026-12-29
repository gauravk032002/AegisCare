<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';

// SECURITY CHECK: Only approved Admins and Receptionists can book appointments
$current_staff = aegis_require_staff($pdo, ['admin', 'reception']);

$message = '';
$message_type = '';

// HANDLE FORM SUBMISSION
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['book_btn'])) {
    aegis_verify_csrf();
    $raw_pid          = (string)($_POST['patient_id'] ?? '');
    $raw_did          = (string)($_POST['doctor_id'] ?? '');
    $appointment_date = trim((string)($_POST['appointment_date'] ?? ''));
    $appointment_time = aegis_parse_time((string)($_POST['appointment_time'] ?? ''));
    $reason           = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255);
    $date_obj         = aegis_parse_date($appointment_date);

    if (!ctype_digit($raw_pid) || !ctype_digit($raw_did) || !$date_obj || $appointment_time === null) {
        $message = "Please fill in all required scheduling details with valid values.";
        $message_type = "danger";
    } elseif ($date_obj < new DateTimeImmutable('today')) {
        $message = "Appointment date cannot be in the past.";
        $message_type = "danger";
    } else {
        $patient_id = (int)$raw_pid;
        $doctor_id  = (int)$raw_did;
        $datetime   = $appointment_date . ' ' . $appointment_time;

        if (strtotime($datetime) <= time()) {
            $message = "Appointment time must be in the future.";
            $message_type = "danger";
        } else {
            try {
                $pat_check = $pdo->prepare("SELECT name FROM patients WHERE patient_id = ? LIMIT 1");
                $pat_check->execute([$patient_id]);
                $patient_row = $pat_check->fetch(PDO::FETCH_ASSOC);

                if (!$patient_row) {
                    $message = "Selected patient record was not found.";
                    $message_type = "danger";
                } elseif (!aegis_is_approved_doctor($pdo, $doctor_id)) {
                    $message = "Selected doctor is not an approved physician.";
                    $message_type = "danger";
                } elseif (aegis_is_doctor_on_leave($pdo, $doctor_id, $appointment_date)) {
                    $message = "The selected doctor is on leave on that date.";
                    $message_type = "danger";
                } elseif (aegis_has_slot_conflict($pdo, $doctor_id, $datetime, 30)) {
                    $message = "That doctor already has a scheduled or arrived appointment at the selected time.";
                    $message_type = "danger";
                } else {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare(
                        "INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, reason, status)
                         VALUES (:pid, :did, :date, :time, :reason, 'Scheduled')"
                    );
                    $stmt->execute([
                        'pid'    => $patient_id,
                        'did'    => $doctor_id,
                        'date'   => $datetime,
                        'time'   => $appointment_time,
                        'reason' => $reason !== '' ? $reason : null,
                    ]);

                    aegis_notify_once(
                        $pdo,
                        $doctor_id,
                        'New Appointment Booked',
                        'A consultation with ' . $patient_row['name'] . ' has been scheduled for ' . date('M d, Y h:i A', strtotime($datetime)) . '.'
                    );

                    $pdo->commit();
                    $message = "Appointment successfully scheduled!";
                    $message_type = "success";
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Book appointment error: ' . $e->getMessage());
                $message = "Unable to schedule appointment right now. Please try again.";
                $message_type = "danger";
            }
        }
    }
}

// FETCH DATA FOR DROPDOWNS
try {
    $stmt_patients = $pdo->query("SELECT patient_id, name FROM patients ORDER BY name ASC");
    $patients = $stmt_patients->fetchAll(PDO::FETCH_ASSOC);

    $stmt_doctors = $pdo->query("SELECT id, name FROM users WHERE LOWER(TRIM(role)) = 'doctor' AND LOWER(TRIM(status)) = 'approved' ORDER BY name ASC");
    $doctors = $stmt_doctors->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Book appointment dropdown error: ' . $e->getMessage());
    $patients = [];
    $doctors = [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Book Appointment | HMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background-color: #f4f7f6; }
        .form-card { border-top: 5px solid #17a2b8; box-shadow: 0 4px 15px rgba(0,0,0,0.05); border-radius: 10px; }
    </style>
</head>
<body class="py-5">

<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-8">

            <div class="d-flex justify-content-between align-items-center mb-4">
                <h3 class="fw-bold text-info"><i class="bi bi-calendar-plus me-2"></i>Schedule Appointment</h3>
                <a href="<?php echo ($_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'reception_dashboard.php'; ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left"></i> Back to Dashboard
                </a>
            </div>

            <?php if ($message): ?>
                <div class="alert alert-<?php echo htmlspecialchars($message_type, ENT_QUOTES, 'UTF-8'); ?> text-center">
                    <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="card form-card p-4">
                <div class="card-body">
                    <form action="book_appointment.php" method="POST">
                        <?php echo aegis_csrf_field(); ?>

                        <div class="row mb-4">
                            <div class="col-md-6 mb-3">
                                <label class="form-label fw-bold text-secondary">Select Patient *</label>
                                <select class="form-select" name="patient_id" required>
                                    <option value="" disabled selected>Choose a patient...</option>
                                    <?php foreach ($patients as $p): ?>
                                        <option value="<?php echo $p['patient_id']; ?>">
                                            <?php echo htmlspecialchars($p['name']); ?> (ID: <?php echo $p['patient_id']; ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6 mb-3">
                                <label class="form-label fw-bold text-secondary">Assign Doctor *</label>
                                <select class="form-select" name="doctor_id" required>
                                    <option value="" disabled selected>Choose a doctor...</option>
                                    <?php foreach ($doctors as $d): ?>
                                        <option value="<?php echo $d['id']; ?>">
                                            Dr. <?php echo htmlspecialchars($d['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="row mb-4">
                            <div class="col-md-6 mb-3">
                                <label class="form-label fw-bold text-secondary">Appointment Date *</label>
                                <input type="date" class="form-control" name="appointment_date" required min="<?php echo date('Y-m-d'); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label fw-bold text-secondary">Time Slot *</label>
                                <input type="time" class="form-control" name="appointment_time" required>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-bold text-secondary">Reason for Visit (Optional)</label>
                            <input type="text" class="form-control" name="reason" placeholder="E.g., Routine checkup, fever, consultation...">
                        </div>

                        <div class="d-grid mt-2">
                            <button type="submit" name="book_btn" class="btn btn-info text-white btn-lg fw-bold">
                                <i class="bi bi-calendar-check me-2"></i> Confirm Appointment
                            </button>
                        </div>

                    </form>
                </div>
            </div>

        </div>
    </div>
</div>

</body>
</html>