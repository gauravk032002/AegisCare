<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';

// --- SECURITY BOUNCER: Only approved Admin or Doctor allowed ---
$current_staff = aegis_require_staff($pdo, ['admin', 'doctor']);
$current_role  = aegis_normalize_role($current_staff['role']);

if (!isset($_GET['id']) || !ctype_digit((string)$_GET['id']) || (int)$_GET['id'] <= 0) {
    http_response_code(400);
    die("Error: Invalid patient ID provided.");
}

$patient_id = (int)$_GET['id'];

// IDOR PROTECTION: Verify doctor is assigned to this patient (admins may view all)
try {
    if (!aegis_can_view_patient_record($pdo, $current_staff, $patient_id)) {
        aegis_deny_access(
            'You are not authorized to view this patient\'s medical record.',
            aegis_role_home($current_role),
            'Return to Your Dashboard'
        );
    }
} catch (PDOException $e) {
    error_log('Patient authorization error: ' . $e->getMessage());
    http_response_code(500);
    die("Unable to verify access permissions.");
}

$message = '';
if (isset($_GET['note_saved']) && $_GET['note_saved'] === '1') {
    $message = "<div class='alert alert-success'>Clinical note successfully saved to patient history!</div>";
} elseif (isset($_GET['note_duplicate']) && $_GET['note_duplicate'] === '1') {
    $message = "<div class='alert alert-info'>This identical clinical note was already saved just now. Duplicate entry prevented.</div>";
}

// HANDLE NEW CLINICAL NOTE SUBMISSION (Only authorized Doctors can do this)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_note'])) {
    aegis_verify_csrf();
    if ($current_role !== 'doctor') {
        aegis_deny_access(
            'Only attending doctors can add clinical notes.',
            'view_patient.php?id=' . $patient_id,
            'Return to Chart'
        );
    }

    $symptoms  = trim((string)($_POST['symptoms'] ?? ''));
    $diagnosis = trim((string)($_POST['diagnosis'] ?? ''));
    $doctor_id = (int)$current_staff['id'];

    if ($symptoms !== '' && $diagnosis !== '') {
        try {
            // Confirm patient still exists before inserting
            $pchk = $pdo->prepare('SELECT 1 FROM patients WHERE patient_id = ? LIMIT 1');
            $pchk->execute([$patient_id]);
            if (!$pchk->fetchColumn()) {
                http_response_code(404);
                die('Error: Patient record not found.');
            }

            // Prevent accidental duplicate entry from rapid double-submit
            $dup = $pdo->prepare(
                'SELECT id FROM medical_records
                 WHERE patient_id = ? AND doctor_id = ? AND symptoms = ? AND diagnosis = ?
                   AND visit_date >= (NOW() - INTERVAL 60 SECOND)
                 LIMIT 1'
            );
            $dup->execute([$patient_id, $doctor_id, $symptoms, $diagnosis]);
            if ($dup->fetchColumn()) {
                header("Location: view_patient.php?id={$patient_id}&note_duplicate=1");
                exit();
            }

            $stmt = $pdo->prepare(
                'INSERT INTO medical_records (patient_id, doctor_id, symptoms, diagnosis)
                 VALUES (:pid, :did, :sym, :diag)'
            );
            $stmt->execute([
                'pid'  => $patient_id,
                'did'  => $doctor_id,
                'sym'  => $symptoms,
                'diag' => $diagnosis,
            ]);

            // Post/Redirect/Get prevents duplicate inserts on browser refresh
            header("Location: view_patient.php?id={$patient_id}&note_saved=1");
            exit();
        } catch (PDOException $e) {
            error_log('Clinical note insert error: ' . $e->getMessage());
            $message = "<div class='alert alert-danger'>Unable to save clinical note. Please try again.</div>";
        }
    } else {
        $message = "<div class='alert alert-warning'>Please fill out both Symptoms and Diagnosis.</div>";
    }
}

// FETCH PATIENT DETAILS
try {
    $stmt = $pdo->prepare('SELECT * FROM patients WHERE patient_id = :id LIMIT 1');
    $stmt->execute(['id' => $patient_id]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$patient) {
        http_response_code(404);
        die('Error: Patient record not found.');
    }

    // FETCH PATIENT MEDICAL HISTORY (LEFT JOIN guards against missing doctor profile; tie-break by id DESC)
    $hist_stmt = $pdo->prepare(
        'SELECT m.id, m.patient_id, m.doctor_id, m.symptoms, m.diagnosis, m.visit_date, u.name AS doctor_name
         FROM medical_records m
         LEFT JOIN users u ON m.doctor_id = u.id
         WHERE m.patient_id = :pid
         ORDER BY m.visit_date DESC, m.id DESC'
    );
    $hist_stmt->execute(['pid' => $patient_id]);
    $medical_history = $hist_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Patient chart fetch error: ' . $e->getMessage());
    http_response_code(500);
    die('Unable to load patient record.');
}

$back_url = aegis_role_home($current_role);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Medical Chart | <?php echo htmlspecialchars($patient['name']); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background-color: #f4f7f6; }
        .chart-card { border-top: 5px solid #dc3545; box-shadow: 0 5px 20px rgba(0,0,0,0.08); border-radius: 10px; }
        .blood-group-badge { font-size: 1.5rem; padding: 10px 20px; background-color: #dc3545; color: white; border-radius: 10px; }
        .section-header { background-color: #f8f9fa; padding: 10px 15px; border-left: 4px solid #6c757d; font-weight: bold; margin-bottom: 15px; border-radius: 0 5px 5px 0; }
        .data-label { color: #6c757d; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 2px; }
        .data-value { font-size: 1.1rem; font-weight: 500; margin-bottom: 15px; }
        .history-card { border-left: 4px solid #0d6efd; background-color: #f8f9fa; margin-bottom: 15px; padding: 15px; border-radius: 5px; }
    </style>
</head>
<body class="py-5">

<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-10">
              <div class="container mt-4 mb-2">
                <a href="<?php echo htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary fw-bold shadow-sm rounded-pill px-4">
                    <i class="bi bi-arrow-left me-2"></i> Back to Dashboard
                </a>
            </div>
            <?php echo $message; ?>

            <div class="card chart-card p-0 overflow-hidden mb-4">
                <div class="card-body p-4 p-md-5">

                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start border-bottom pb-4 mb-4">
                        <div class="mb-3 mb-md-0">
                            <h2 class="fw-bold mb-1"><?php echo htmlspecialchars((string)($patient['name'] ?? 'Unknown Patient'), ENT_QUOTES, 'UTF-8'); ?></h2>
                            <p class="text-muted mb-0 fs-5">Patient ID: <span class="text-dark fw-bold">#HMS-<?php echo str_pad((string)$patient['patient_id'], 4, '0', STR_PAD_LEFT); ?></span></p>
                        </div>
                        <div class="text-md-end text-center">
                            <div class="blood-group-badge fw-bold mb-1 d-inline-block"><?php echo htmlspecialchars(!empty($patient['blood_group']) ? (string)$patient['blood_group'] : 'N/A', ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="text-muted fw-bold small" style="letter-spacing: 1px;">BLOOD TYPE</div>
                        </div>
                    </div>

                    <div class="section-header text-primary border-primary">
                        <i class="bi bi-activity me-2"></i> Patient Demographics
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <div class="data-label">Age</div>
                            <div class="data-value"><?php echo ($patient['age'] !== null && $patient['age'] !== '') ? htmlspecialchars((string)$patient['age'], ENT_QUOTES, 'UTF-8') . ' Years' : '<span class="text-muted fst-italic">Not Recorded</span>'; ?></div>
                        </div>
                        <div class="col-md-4">
                            <div class="data-label">Gender</div>
                            <div class="data-value"><?php echo !empty($patient['gender']) ? htmlspecialchars((string)$patient['gender'], ENT_QUOTES, 'UTF-8') : '<span class="text-muted fst-italic">Not Recorded</span>'; ?></div>
                        </div>
                        <div class="col-md-4">
                            <div class="data-label">Weight</div>
                            <div class="data-value"><?php echo !empty($patient['weight']) ? htmlspecialchars((string)$patient['weight'], ENT_QUOTES, 'UTF-8') . ' kg' : '<span class="text-muted fst-italic">Not Recorded</span>'; ?></div>
                        </div>
                    </div>

                    <div class="section-header text-warning border-warning mt-4">
                        <i class="bi bi-journal-medical me-2"></i> Clinical History
                    </div>

                    <?php if (count($medical_history) > 0): ?>
                        <?php foreach ($medical_history as $record): ?>
                            <?php
                                $visit_fmt = aegis_format_appt_datetime($record['visit_date'] ?? null);
                                $doc_label = !empty($record['doctor_name']) ? 'Dr. ' . htmlspecialchars((string)$record['doctor_name'], ENT_QUOTES, 'UTF-8') : 'Attending Physician';
                            ?>
                            <div class="history-card">
                                <div class="d-flex flex-wrap justify-content-between gap-2 border-bottom pb-2 mb-2">
                                    <span class="fw-bold text-primary">Attending: <?php echo $doc_label; ?></span>
                                    <span class="text-muted small"><i class="bi bi-clock me-1"></i><?php echo $visit_fmt['valid'] ? htmlspecialchars($visit_fmt['date'] . ' ' . $visit_fmt['time'], ENT_QUOTES, 'UTF-8') : 'Date Unavailable'; ?></span>
                                </div>
                                <div class="row">
                                    <div class="col-md-6">
                                        <p class="mb-1 text-muted small text-uppercase fw-bold">Reported Symptoms</p>
                                        <p><?php echo nl2br(htmlspecialchars((string)($record['symptoms'] ?? ''), ENT_QUOTES, 'UTF-8')); ?></p>
                                    </div>
                                    <div class="col-md-6">
                                        <p class="mb-1 text-muted small text-uppercase fw-bold">Diagnosis</p>
                                        <p><?php echo nl2br(htmlspecialchars((string)($record['diagnosis'] ?? ''), ENT_QUOTES, 'UTF-8')); ?></p>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="alert alert-light border text-muted text-center">
                            <em>No past clinical history found for this patient.</em>
                        </div>
                    <?php endif; ?>

                </div>
            </div>

            <?php if ($current_role === 'doctor'): ?>
            <div class="card shadow-sm border-0 border-top border-primary border-4 mb-5">
                <div class="card-body p-4">
                    <h4 class="fw-bold text-primary mb-3"><i class="bi bi-pencil-square me-2"></i>New Clinical Entry</h4>
                    <p class="text-muted small mb-4">Record today's consultation details below. Prescriptions and medications are handled offline.</p>

                    <form action="view_patient.php?id=<?php echo (int)$patient_id; ?>" method="POST">
                        <?php echo aegis_csrf_field(); ?>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Reported Symptoms / Chief Complaint *</label>
                            <textarea class="form-control bg-light" name="symptoms" rows="3" required placeholder="E.g., Patient presents with a mild fever, dry cough, and fatigue..."></textarea>
                        </div>
                        <div class="mb-4">
                            <label class="form-label fw-bold">Clinical Diagnosis *</label>
                            <textarea class="form-control bg-light" name="diagnosis" rows="3" required placeholder="E.g., Viral upper respiratory infection..."></textarea>
                        </div>
                        <div class="d-grid">
                            <button type="submit" name="submit_note" class="btn btn-primary btn-lg fw-bold"><i class="bi bi-save me-2"></i>Save to Patient Record</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

        </div>
    </div>
</div>

</body>
</html>