<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/uploads.php';

// SECURITY CHECK: Verified, approved Admin only
$current_staff = aegis_require_staff($pdo, ['admin']);

$toast_icon = '';
$toast_msg = '';

// --- HANDLE STAFF ACTIONS (POST ONLY) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['staff_id'])) {
    aegis_verify_csrf();
    $staff_id = ctype_digit((string)$_POST['staff_id']) ? (int)$_POST['staff_id'] : 0;

    if ($staff_id <= 0) {
        $toast_icon = 'error';
        $toast_msg  = 'Invalid staff ID.';
    } else {
        try {
            if ($_POST['action'] === 'approve') {
                $stmt = $pdo->prepare("UPDATE users SET status = 'approved' WHERE id = ? AND status = 'pending' AND LOWER(TRIM(role)) IN ('doctor', 'reception')");
                $stmt->execute([$staff_id]);
                $toast_icon = $stmt->rowCount() > 0 ? 'success' : 'warning';
                $toast_msg  = $stmt->rowCount() > 0 ? 'Staff account approved.' : 'Application not found or already processed.';
            } elseif ($_POST['action'] === 'reject') {
                $stmt = $pdo->prepare("UPDATE users SET status = 'rejected' WHERE id = ? AND status = 'pending' AND LOWER(TRIM(role)) IN ('doctor', 'reception')");
                $stmt->execute([$staff_id]);
                $toast_icon = $stmt->rowCount() > 0 ? 'info' : 'warning';
                $toast_msg  = $stmt->rowCount() > 0 ? 'Staff application rejected.' : 'Application not found or already processed.';
            } elseif ($_POST['action'] === 'delete_staff') {
                if ($staff_id === (int)$current_staff['id']) {
                    $toast_icon = 'error';
                    $toast_msg  = 'You cannot delete your own admin account.';
                } else {
                    $lookup = $pdo->prepare("SELECT role, profile_image FROM users WHERE id = ? LIMIT 1");
                    $lookup->execute([$staff_id]);
                    $target = $lookup->fetch(PDO::FETCH_ASSOC);

                    if (!$target || strtolower(trim((string)$target['role'])) === 'admin') {
                        $toast_icon = 'error';
                        $toast_msg  = 'Staff member not found or protected.';
                    } else {
                        $mr_chk = $pdo->prepare("SELECT COUNT(*) FROM medical_records WHERE doctor_id = ?");
                        $mr_chk->execute([$staff_id]);
                        $mr_cnt = (int)$mr_chk->fetchColumn();

                        if ($mr_cnt > 0) {
                            $toast_icon = 'warning';
                            $toast_msg  = "Cannot remove doctor: {$mr_cnt} medical record(s) are linked to this account.";
                        } else {
                            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND LOWER(TRIM(role)) != 'admin'");
                            $stmt->execute([$staff_id]);
                            if ($stmt->rowCount() > 0) {
                                aegis_safe_delete_upload($target['profile_image'] ?? '', 'uploads/profiles/');
                                $toast_icon = 'success';
                                $toast_msg  = 'Staff member permanently removed.';
                            } else {
                                $toast_icon = 'warning';
                                $toast_msg  = 'Staff member could not be removed.';
                            }
                        }
                    }
                }
            }
        } catch (PDOException $e) {
            error_log('Manage users action error: ' . $e->getMessage());
            $toast_icon = 'error';
            $toast_msg  = 'Unable to complete staff action. Please try again.';
        }
    }
}

// --- HANDLE FILTERING ---
$raw_filter = strtolower(trim((string)($_GET['filter'] ?? 'all')));
$filter = in_array($raw_filter, ['all', 'doctor', 'reception'], true) ? $raw_filter : 'all';
$page_title = "All Staff List";

try {
    if ($filter === 'doctor') {
        $stmt = $pdo->query("SELECT id, name, role, email, phone, speciality, experience, status, profile_image FROM users WHERE LOWER(TRIM(role)) = 'doctor' ORDER BY id DESC");
        $page_title = "Doctor List";
    } elseif ($filter === 'reception') {
        $stmt = $pdo->query("SELECT id, name, role, email, phone, speciality, experience, status, profile_image FROM users WHERE LOWER(TRIM(role)) IN ('reception', 'receptionist') ORDER BY id DESC");
        $page_title = "Receptionist List";
    } else {
        $stmt = $pdo->query("SELECT id, name, role, email, phone, speciality, experience, status, profile_image FROM users WHERE LOWER(TRIM(role)) IN ('doctor', 'reception', 'receptionist') ORDER BY id DESC");
        $page_title = "All Staff List";
    }

    $staff = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Manage users fetch error: ' . $e->getMessage());
    $staff = [];
}
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $page_title; ?> | AegisCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root { --bg-main: #f8f9fa; --bg-card: rgba(255, 255, 255, 0.85); --theme-primary: #00796b; --text-main: #2c3e50; }
        body { font-family: 'Segoe UI', system-ui, sans-serif; background-color: var(--bg-main); color: var(--text-main); }
        .modern-card { background-color: var(--bg-card); border-radius: 20px; box-shadow: 0 8px 32px rgba(0,0,0,0.05); padding: 30px; border: 1px solid rgba(0,0,0,0.1); }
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

<nav class="navbar py-3 sticky-top shadow-sm bg-white mb-4">
    <div class="container-fluid px-4">
        <a class="navbar-brand fw-bold" style="color: var(--theme-primary);" href="#"><i class="bi bi-shield-lock-fill me-2"></i>Staff Directory</a>
        <a href="admin_dashboard.php" class="btn btn-sm btn-outline-secondary fw-bold rounded-pill"><i class="bi bi-arrow-left me-1"></i> Back to Dashboard</a>
    </div>
</nav>

<div class="container-fluid px-4 pb-5">
    <div class="d-flex justify-content-between align-items-end mb-4">
        <div>
            <h2 class="fw-bold mb-1"><?php echo $page_title; ?></h2>
            <p class="text-muted mb-0">Manage system access and details for your team.</p>
        </div>
        <div>
            <a href="manage_users.php?filter=all" class="btn btn-sm <?php echo $filter == 'all' ? 'btn-secondary' : 'btn-outline-secondary'; ?> me-2">All Staff</a>
            <a href="manage_users.php?filter=doctor" class="btn btn-sm <?php echo $filter == 'doctor' ? 'btn-primary' : 'btn-outline-primary'; ?> me-2">Doctors Only</a>
            <a href="manage_users.php?filter=reception" class="btn btn-sm <?php echo $filter == 'reception' ? 'btn-info text-white' : 'btn-outline-info'; ?> me-3">Receptionists Only</a>

            <a href="register.php" class="btn btn-success px-4 py-2 rounded-pill"><i class="bi bi-person-plus me-2"></i>Add Staff</a>
        </div>
    </div>

    <div class="modern-card p-0 overflow-hidden">
        <?php if (count($staff) > 0): ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 border-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4 py-3">Photo</th>
                            <th class="py-3">Name</th>
                            <th class="py-3">Role & Speciality</th>
                            <th class="py-3">Contact Info</th>
                            <th class="py-3">Status</th>
                            <th class="py-3 text-end pe-4">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($staff as $user): ?>
                            <tr>
                                <td class="ps-4">
                                    <?php if (!empty($user['profile_image']) && $user['profile_image'] !== 'default.png' && file_exists($user['profile_image'])): ?>
                                        <img src="<?php echo htmlspecialchars($user['profile_image'], ENT_QUOTES, 'UTF-8'); ?>" class="rounded-circle" style="width: 40px; height: 40px; object-fit: cover;" alt="">
                                    <?php else: ?>
                                        <div class="rounded-circle bg-secondary bg-opacity-25 d-flex align-items-center justify-content-center text-secondary" style="width: 40px; height: 40px;"><i class="bi bi-person-fill"></i></div>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo htmlspecialchars((string)($user['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td>
                                    <span class="badge bg-primary text-uppercase"><?php echo htmlspecialchars((string)($user['role'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if(strtolower((string)$user['role']) === 'doctor'): ?>
                                        <br><small class="text-muted"><?php echo htmlspecialchars((string)($user['speciality'] ?? 'Not specified'), ENT_QUOTES, 'UTF-8'); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <small class="d-block"><i class="bi bi-envelope me-1"></i><?php echo htmlspecialchars((string)($user['email'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></small>
                                    <small class="d-block"><i class="bi bi-telephone me-1"></i><?php echo htmlspecialchars((string)($user['phone'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <?php $u_stat = strtolower(trim((string)($user['status'] ?? ''))); ?>
                                    <?php if($u_stat === 'approved'): ?>
                                        <span class="badge bg-success bg-opacity-25 text-success border border-success">Approved</span>
                                    <?php elseif($u_stat === 'rejected'): ?>
                                        <span class="badge bg-danger bg-opacity-25 text-danger border border-danger">Rejected</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning bg-opacity-25 text-warning border border-warning">Pending</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-4">
                                    <?php if ($u_stat === 'pending'): ?>
                                        <form method="POST" class="d-inline">
                                            <?php echo aegis_csrf_field(); ?>
                                            <input type="hidden" name="staff_id" value="<?php echo (int)$user['id']; ?>">
                                            <button type="submit" name="action" value="approve" class="btn btn-sm btn-success me-1">Approve</button>
                                            <button type="submit" name="action" value="reject" class="btn btn-sm btn-outline-warning me-1" onclick="return confirm('Reject this application?');">Reject</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('WARNING: Are you sure you want to completely remove this staff member?');">
                                        <?php echo aegis_csrf_field(); ?>
                                        <input type="hidden" name="staff_id" value="<?php echo (int)$user['id']; ?>">
                                        <button type="submit" name="action" value="delete_staff" class="btn btn-sm btn-outline-danger" title="Remove Staff">
                                            <i class="bi bi-trash-fill"></i> Remove
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="text-center p-5 text-muted">
                <i class="bi bi-people display-1 opacity-50 mb-3 d-block"></i>
                <h5>No <?php echo str_replace(' List', 's', $page_title); ?> Found</h5>
                <p>Click "Add Staff" to register a new user in this category.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>