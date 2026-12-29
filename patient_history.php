<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/appointments.php';

// SECURITY CHECK: Only approved logged-in Doctors allowed
$current_staff = aegis_require_staff($pdo, ['doctor']);
$doctor_id = (int)$current_staff['id'];
$history_error = '';
$history_records = [];

// FETCH PATIENT HISTORY (ONLY_FULL_GROUP_BY safe)
try {
    $stmt = $pdo->prepare("
        SELECT p.patient_id, p.name, p.age, p.gender,
               MAX(m.visit_date) AS last_visit,
               COUNT(m.id) AS total_visits
        FROM patients p
        JOIN medical_records m ON p.patient_id = m.patient_id
        WHERE m.doctor_id = :doc_id
        GROUP BY p.patient_id, p.name, p.age, p.gender
        ORDER BY last_visit DESC
    ");
    $stmt->execute(['doc_id' => $doctor_id]);
    $history_records = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Patient history query error: ' . $e->getMessage());
    $history_error = 'Unable to load patient history right now. Please try again later.';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Patient History | HMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background-color: #f8f9fa; }
        .sidebar { min-height: 100vh; background-color: #0d6efd; }
        .sidebar a { color: #ffffff; text-decoration: none; padding: 12px 20px; display: block; font-weight: 500; transition: 0.2s; }
        .sidebar a:hover { background-color: #0b5ed7; border-left: 4px solid #ffffff; padding-left: 16px; }
        .history-card { border-radius: 12px; border-top: 4px solid #198754; }
    </style>
</head>
<body>

<div class="container-fluid">
    <div class="row">

        <div class="col-md-2 p-0 sidebar d-none d-md-block">
            <h5 class="text-white text-center py-4 border-bottom border-primary mb-0 fw-bold">
                <i class="bi bi-heart-pulse-fill me-2"></i>Physician Portal
            </h5>
            <a href="doctor_dashboard.php" class="mt-3"><i class="bi bi-house-door me-2"></i> My Dashboard</a>
            <a href="doctor_dashboard.php#roster"><i class="bi bi-calendar2-week me-2"></i> My Appointments</a>
            <a href="patient_history.php"><i class="bi bi-file-earmark-medical me-2"></i> Patient History</a>
            <a href="logout.php" class="text-light mt-5 border-top border-primary"><i class="bi bi-box-arrow-right me-2"></i> Secure Logout</a>
        </div>

        <div class="col-md-10 p-4">

            <div class="d-flex justify-content-between align-items-center mb-4 pb-2 border-bottom">
                <h3 class="fw-bold text-dark mb-0"><i class="bi bi-journal-medical me-2 text-success"></i>My Patient History</h3>
                <a href="doctor_dashboard.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Back to Dashboard</a>
            </div>

            <?php if ($history_error !== ''): ?>
                <div class="alert alert-danger shadow-sm border-0 mb-4"><?php echo htmlspecialchars($history_error, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <div class="card shadow-sm border-0 mb-4 bg-white history-card">
                <div class="card-body p-0">
                    <?php if (count($history_records) > 0): ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>Patient ID</th>
                                        <th>Patient Name</th>
                                        <th>Demographics</th>
                                        <th>Total Visits</th>
                                        <th>Last Seen</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($history_records as $record): ?>
                                        <?php
                                            $age_display    = ($record['age'] !== null && $record['age'] !== '') ? htmlspecialchars((string)$record['age'], ENT_QUOTES, 'UTF-8') . ' Yrs' : 'N/A';
                                            $gender_display = !empty($record['gender']) ? htmlspecialchars((string)$record['gender'], ENT_QUOTES, 'UTF-8') : 'N/A';
                                            $visit_fmt      = aegis_format_appt_datetime($record['last_visit'] ?? null);
                                        ?>
                                        <tr>
                                            <td><span class="badge bg-secondary">#<?php echo (int)$record['patient_id']; ?></span></td>
                                            <td><strong><?php echo htmlspecialchars((string)($record['name'] ?? 'Unknown Patient'), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                            <td><?php echo $age_display; ?> / <?php echo $gender_display; ?></td>
                                            <td><span class="badge bg-success rounded-pill"><?php echo (int)$record['total_visits']; ?> Consults</span></td>
                                            <td><?php echo $visit_fmt['valid'] ? htmlspecialchars($visit_fmt['date'], ENT_QUOTES, 'UTF-8') : 'TBD'; ?></td>
                                            <td class="text-end">
                                                <a href="view_patient.php?id=<?php echo (int)$record['patient_id']; ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-folder2-open me-1"></i> Open File
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="p-5 text-center text-muted">
                            <i class="bi bi-folder-x fs-1 d-block mb-3"></i>
                            <p class="mb-0 fs-5">You have no clinical history recorded yet.</p>
                            <p class="small">Patients will appear here after you save your first clinical note.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>