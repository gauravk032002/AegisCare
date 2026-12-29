<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';

// SECURITY CHECK
$current_staff = aegis_require_staff($pdo, ['admin', 'doctor', 'reception']);
$current_role  = aegis_normalize_role($current_staff['role']);

$toast_icon = '';
$toast_msg = '';

// --- HANDLE PATIENT DELETION (ADMIN ONLY; CHECKS DEPENDENCIES FIRST) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_patient') {
    aegis_verify_csrf();
    if ($current_role !== 'admin') {
        $toast_icon = 'error'; $toast_msg = 'Only Administrators can delete patient records.';
    } else {
        $patient_id = ctype_digit((string)($_POST['patient_id'] ?? '')) ? (int)$_POST['patient_id'] : 0;
        if ($patient_id <= 0) {
            $toast_icon = 'error'; $toast_msg = 'Invalid patient ID.';
        } else {
            try {
                $appt_stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE patient_id = ?");
                $appt_stmt->execute([$patient_id]);
                $appt_cnt = (int)$appt_stmt->fetchColumn();

                $mr_stmt = $pdo->prepare("SELECT COUNT(*) FROM medical_records WHERE patient_id = ?");
                $mr_stmt->execute([$patient_id]);
                $mr_cnt = (int)$mr_stmt->fetchColumn();

                if ($appt_cnt > 0 || $mr_cnt > 0) {
                    $toast_icon = 'warning';
                    $toast_msg = "Cannot delete patient: {$appt_cnt} appointment(s) and {$mr_cnt} medical record(s) exist.";
                } else {
                    $stmt = $pdo->prepare("DELETE FROM patients WHERE patient_id = ?");
                    $stmt->execute([$patient_id]);
                    if ($stmt->rowCount() > 0) {
                        $toast_icon = 'success'; $toast_msg = 'Patient record permanently removed.';
                    } else {
                        $toast_icon = 'warning'; $toast_msg = 'Patient record not found.';
                    }
                }
            } catch (PDOException $e) {
                error_log('Manage patients delete error: ' . $e->getMessage());
                $toast_icon = 'error'; $toast_msg = 'Cannot delete patient. They may have records tied to their profile.';
            }
        }
    }
}

// FETCH PATIENTS (Doctors only see patients assigned to them; supports ?q= search)
$search = trim((string)($_GET['q'] ?? ''));
$error = '';
$patients = [];
try {
    if ($current_role === 'doctor') {
        $sql = "SELECT DISTINCT p.patient_id, p.name, p.age, p.gender, p.contact, p.email
                FROM patients p
                WHERE (EXISTS (SELECT 1 FROM appointments a WHERE a.patient_id = p.patient_id AND a.doctor_id = ?)
                    OR EXISTS (SELECT 1 FROM medical_records m WHERE m.patient_id = p.patient_id AND m.doctor_id = ?))";
        $params = [(int)$current_staff['id'], (int)$current_staff['id']];
        if ($search !== '') {
            $like = '%' . $search . '%';
            $sql .= " AND (p.name LIKE ? OR p.contact LIKE ? OR p.email LIKE ?)";
            array_push($params, $like, $like, $like);
        }
        $sql .= " ORDER BY p.patient_id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    } else {
        $sql = "SELECT patient_id, name, age, gender, contact, email FROM patients";
        $params = [];
        if ($search !== '') {
            $like = '%' . $search . '%';
            $sql .= " WHERE (name LIKE ? OR contact LIKE ? OR email LIKE ?)";
            $params = [$like, $like, $like];
        }
        $sql .= " ORDER BY patient_id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    }
    $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Manage patients fetch error: ' . $e->getMessage());
    $patients = [];
    $error = 'Unable to load patient records right now.';
}

// PRO FIX: Role-based dashboard routing prevents 404 errors
$back_link = aegis_role_home($current_role);
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Patient Directory | AegisCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root { --bg-main: #f8f9fa; --bg-card: rgba(255, 255, 255, 0.85); --theme-primary: #00796b; --theme-hover: #004d40; --text-main: #2c3e50; }
        body { font-family: 'Segoe UI', system-ui, sans-serif; background-color: var(--bg-main); color: var(--text-main); }
        .navbar { background-color: var(--bg-card); border-bottom: 1px solid rgba(0,0,0,0.1); }
        .modern-card { background-color: var(--bg-card); border-radius: 20px; box-shadow: 0 8px 32px rgba(0,0,0,0.05); padding: 30px; }
        .patient-id-badge { background-color: rgba(20, 184, 166, 0.15); color: var(--theme-primary); padding: 5px 10px; border-radius: 8px; font-weight: bold; font-family: monospace; }
        .btn-theme { background: linear-gradient(45deg, var(--theme-primary), var(--theme-hover)); color: white !important; border: none; font-weight: 600; border-radius: 10px; transition: 0.3s; }
    </style>
</head>
<body>

<?php if (!empty($toast_msg)): ?>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: <?php echo json_encode($toast_icon ?: 'info', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                title: <?php echo json_encode($toast_msg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                showConfirmButton: false,
                showCloseButton: true,
                timer: 3500,
                timerProgressBar: true
            });
        });
    </script>
<?php endif; ?>

<nav class="navbar py-3 sticky-top shadow-sm mb-4">
    <div class="container-fluid px-4">
        <a class="navbar-brand fw-bold" style="color: var(--theme-primary);" href="#"><i class="bi bi-people-fill me-2"></i>Patient Directory</a>
        <a href="<?php echo $back_link; ?>" class="btn btn-sm btn-outline-secondary fw-bold rounded-pill"><i class="bi bi-arrow-left me-1"></i> Go to Dashboard</a>
    </div>
</nav>

<div class="container-fluid px-4 pb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <h2 class="fw-bold mb-1">Master Patient List</h2>
            <p class="text-muted mb-0"><?php echo $current_role === 'doctor' ? 'Showing patients assigned to you.' : 'View and manage all registered patient records.'; ?></p>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <form method="GET" action="manage_patients.php" class="d-flex gap-2">
                <input type="text" name="q" class="form-control" placeholder="Search name, phone, email..." value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="btn btn-outline-secondary">Search</button>
                <?php if ($search !== ''): ?>
                    <a href="manage_patients.php" class="btn btn-outline-danger">Clear</a>
                <?php endif; ?>
            </form>
            <?php if ($current_role === 'admin' || $current_role === 'reception'): ?>
                <a href="reception_dashboard.php" class="btn btn-theme px-4 py-2"><i class="bi bi-plus-circle me-2"></i>Register Walk-In</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger shadow-sm border-0 rounded-3"><i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <div class="modern-card p-0 overflow-hidden">
        <?php if (count($patients) > 0): ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 border-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4 py-3 text-muted small text-uppercase">Patient ID</th>
                            <th class="py-3 text-muted small text-uppercase">Full Name</th>
                            <th class="py-3 text-muted small text-uppercase">Age / Sex</th>
                            <th class="py-3 text-muted small text-uppercase">Contact</th>
                            <th class="pe-4 py-3 text-end text-muted small text-uppercase">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($patients as $pt): ?>
                            <tr>
                                <td class="ps-4"><span class="patient-id-badge">#<?php echo str_pad((string)$pt['patient_id'], 4, '0', STR_PAD_LEFT); ?></span></td>
                                <td><strong><?php echo htmlspecialchars((string)($pt['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td class="text-muted"><?php echo ($pt['age'] !== null && $pt['age'] !== '') ? htmlspecialchars((string)$pt['age'], ENT_QUOTES, 'UTF-8') . ' yrs' : 'N/A'; ?> • <?php echo htmlspecialchars((string)($pt['gender'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="text-muted"><i class="bi bi-telephone me-2"></i><?php echo htmlspecialchars((string)($pt['contact'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="pe-4 text-end">
                                    <div class="d-flex justify-content-end gap-2">
                                        <?php if ($current_role === 'admin' || $current_role === 'doctor'): ?>
                                        <a href="view_patient.php?id=<?php echo (int)$pt['patient_id']; ?>" class="btn btn-sm btn-light border text-primary fw-bold">Open Chart</a>
                                        <?php endif; ?>

                                        <?php if($current_role === 'admin'): ?>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Remove this patient record? Patients with existing appointments or medical records cannot be deleted.');">
                                                <?php echo aegis_csrf_field(); ?>
                                                <input type="hidden" name="patient_id" value="<?php echo (int)$pt['patient_id']; ?>">
                                                <button type="submit" name="action" value="delete_patient" class="btn btn-sm btn-outline-danger" title="Remove Patient">
                                                    <i class="bi bi-trash-fill"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="text-center p-5"><i class="bi bi-folder-x display-1 text-muted opacity-50 mb-3 d-block"></i><h5 class="text-muted">No Patients Found</h5></div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>