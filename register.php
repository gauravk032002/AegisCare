<?php
require_once 'includes/auth.php';
aegis_start_session();
require_once 'includes/db_connect.php';

$toast_icon = '';
$toast_msg = '';

// Verify admin status live against DB (never trust session flag alone for auto-approval)
$is_admin = false;
$back_link = 'login.php';
$back_text = 'Back to Login';

if (isset($_SESSION['user_id']) && is_numeric($_SESSION['user_id'])) {
    try {
        $session_stmt = $pdo->prepare('SELECT role, status FROM users WHERE id = ? LIMIT 1');
        $session_stmt->execute([(int)$_SESSION['user_id']]);
        $current_user = $session_stmt->fetch(PDO::FETCH_ASSOC);
        if ($current_user && strtolower(trim((string)$current_user['status'])) === 'approved') {
            $current_role = aegis_normalize_role($current_user['role']);
            $is_admin = ($current_role === 'admin');
            $back_link = aegis_role_home($current_role);
            $back_text = 'Back to Dashboard';
        }
    } catch (PDOException $e) {
        error_log('Register session check error: ' . $e->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_btn'])) {
    aegis_verify_csrf();
    $name         = trim((string)($_POST['name'] ?? ''));
    $email        = trim((string)($_POST['email'] ?? ''));
    $raw_password = (string)($_POST['password'] ?? '');
    $role         = strtolower(trim((string)($_POST['role'] ?? '')));
    $phone        = trim((string)($_POST['phone'] ?? ''));
    $speciality   = trim((string)($_POST['speciality'] ?? ''));
    $experience   = isset($_POST['experience']) && $_POST['experience'] !== '' ? (int)$_POST['experience'] : null;

    // Strict server-side allowlist: admin accounts can NEVER be created via this form.
    $allowed_roles = ['doctor', 'reception'];

    if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        $toast_icon = 'error';
        $toast_msg  = 'Please enter a valid full name (2-100 characters).';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        $toast_icon = 'error';
        $toast_msg  = 'Please enter a valid email address.';
    } elseif (!in_array($role, $allowed_roles, true)) {
        $toast_icon = 'error';
        $toast_msg  = 'Invalid department role selected.';
    } elseif ($phone === '' || !preg_match('/^[0-9+\-\s()]{7,15}$/', $phone)) {
        $toast_icon = 'error';
        $toast_msg  = 'Please enter a valid phone number.';
    } elseif (strlen($raw_password) < 8) {
        $toast_icon = 'error';
        $toast_msg  = 'Password must be at least 8 characters long.';
    } elseif ($role === 'doctor' && ($speciality === '' || $experience === null || $experience < 0 || $experience > 80)) {
        $toast_icon = 'error';
        $toast_msg  = 'Doctors must provide a valid speciality and years of experience.';
    } else {
        $password = password_hash($raw_password, PASSWORD_DEFAULT);

        // Only a live-verified Admin can auto-approve; public requests ALWAYS enter as 'pending'.
        $status = $is_admin ? 'approved' : 'pending';
        $db_speciality = ($role === 'doctor') ? $speciality : null;
        $db_experience = ($role === 'doctor') ? $experience : null;

        try {
            $stmt_check = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
            $stmt_check->execute(['email' => $email]);

            if ($stmt_check->fetch()) {
                $toast_icon = 'warning';
                $toast_msg  = 'Unable to submit request with this email address. If you already applied, please wait for admin approval.';
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO users (name, email, password, role, phone, speciality, experience, status, profile_image)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'default.png')"
                );
                $stmt->execute([$name, $email, $password, $role, $phone, $db_speciality, $db_experience, $status]);

                $toast_icon = 'success';
                $toast_msg  = $is_admin
                    ? 'Staff member registered and approved successfully!'
                    : 'Access request submitted! Pending administrator approval before login is enabled.';
            }
        } catch (PDOException $e) {
            error_log('Staff registration error: ' . $e->getMessage());
            $toast_icon = 'error';
            $toast_msg  = 'Unable to process your request. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Application | AegisCare Medical</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">

    <!-- SweetAlert2 for sleek notifications -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        /* AegisCare Theme: Deep Slate & Emerald Teal */
        :root {
            --theme-primary: #00796b;
            --theme-hover: #004d40;
            --theme-light: #e0f2f1;
            --slate-dark: #263238;
        }

        body {
            background: linear-gradient(135deg, var(--slate-dark) 0%, #37474f 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            padding: 2rem 0;
        }

        .register-card {
            border: none;
            border-radius: 20px;
            box-shadow: 0 25px 50px rgba(0,0,0,0.5);
            overflow: hidden;
            background: #ffffff;
            position: relative;
        }

        /* Hospital Staff Medical Imagery */
        .register-image {
            background: url('https://images.unsplash.com/photo-1538108149393-fbbd81895907?ixlib=rb-4.0.3&auto=format&fit=crop&w=800&q=80') center/cover no-repeat;
            min-height: 100%;
            position: relative;
        }

        /* Emerald overlay gradient */
        .register-image::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0; bottom: 0;
            background: linear-gradient(to bottom, rgba(38, 50, 56, 0.6), rgba(0, 121, 107, 0.85));
        }

        .image-text {
            position: absolute;
            bottom: 40px;
            left: 40px;
            color: white;
            text-shadow: 0 2px 4px rgba(0,0,0,0.3);
        }

        .form-control, .form-select {
            border-radius: 8px;
            padding: 10px 15px;
            background-color: #f8f9fa;
            border: 1px solid #e9ecef;
            transition: all 0.3s;
        }

        .form-control:focus, .form-select:focus {
            background-color: #fff;
            border-color: var(--theme-primary);
            box-shadow: 0 0 0 0.25rem rgba(0, 121, 107, 0.25);
        }

        .btn-theme {
            background-color: var(--theme-primary);
            color: white;
            border: none;
            border-radius: 8px;
            padding: 12px;
            font-weight: 600;
            letter-spacing: 0.5px;
            transition: all 0.3s;
        }

        .btn-theme:hover {
            background-color: var(--theme-hover);
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0, 121, 107, 0.4);
        }

        .text-theme { color: var(--theme-primary) !important; }
        .bg-theme-light { background-color: var(--theme-light) !important; }

        .back-btn {
            position: absolute;
            top: 20px;
            left: 20px;
            z-index: 10;
        }
    </style>
</head>
<body>

<?php if (!empty($toast_msg)): ?>
    <script> document.addEventListener("DOMContentLoaded", function() { Swal.fire({ toast: true, position: 'top-end', icon: '<?php echo $toast_icon; ?>', title: '<?php echo addslashes($toast_msg); ?>', showConfirmButton: false, timer: 4000 }); if(window.history.replaceState) { window.history.replaceState(null, null, window.location.href); } }); </script>
<?php endif; ?>

<div class="container">
    <div class="row justify-content-center">
        <div class="col-xl-10 col-lg-12 col-md-10">

            <div class="card register-card">
                <div class="row g-0">

                    <!-- Left Side: Staff Registration Form -->
                    <div class="col-lg-7 p-4 p-md-5 position-relative">

                        <!-- SMART BACK BUTTON -->
                        <div class="back-btn">
                            <a href="<?php echo $back_link; ?>" class="btn btn-sm btn-light border text-muted fw-bold rounded-pill shadow-sm">
                                <i class="bi bi-arrow-left me-1"></i> <?php echo $back_text; ?>
                            </a>
                        </div>

                        <div class="text-center mb-4 mt-3">
                            <h3 class="fw-bold" style="color: var(--slate-dark);">System Access Request</h3>
                            <p class="text-muted small">Submit your credentials for administrative approval.</p>
                        </div>

                        <form action="register.php" method="POST">
                            <?php echo aegis_csrf_field(); ?>

                            <!-- Name & Role Row -->
                            <div class="row mb-3">
                                <div class="col-md-7 mb-3 mb-md-0">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Full Name</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-person text-muted"></i></span>
                                        <input type="text" name="name" class="form-control border-start-0" required placeholder="Dr. Sarah Smith">
                                    </div>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Department Role</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-briefcase text-muted"></i></span>
                                        <select name="role" id="roleSelect" class="form-select border-start-0" required onchange="toggleDoctorFields()">
                                            <option value="" disabled selected>Select Role...</option>
                                            <option value="doctor">Medical Doctor</option>
                                            <option value="reception">Front Desk / Reception</option>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <!-- NEW: Hidden Doctor Fields (Speciality & Experience) -->
                            <div class="row mb-3" id="doctorFields" style="display: none;">
                                <div class="col-md-7 mb-3 mb-md-0">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Speciality</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-star text-muted"></i></span>
                                        <input type="text" name="speciality" id="specInput" class="form-control border-start-0" placeholder="e.g. Cardiologist">
                                    </div>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Experience (Yrs)</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-clock-history text-muted"></i></span>
                                        <input type="number" name="experience" id="expInput" class="form-control border-start-0" min="0" placeholder="e.g. 5">
                                    </div>
                                </div>
                            </div>

                            <!-- Email & Phone Row -->
                            <div class="row mb-3">
                                <div class="col-md-6 mb-3 mb-md-0">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Work Email</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-envelope text-muted"></i></span>
                                        <input type="email" name="email" class="form-control border-start-0" required placeholder="name@aegiscare.com">
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-muted fw-bold small text-uppercase">Phone Number</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-telephone text-muted"></i></span>
                                        <input type="text" name="phone" class="form-control border-start-0" required placeholder="(555) 123-4567">
                                    </div>
                                </div>
                            </div>

                            <!-- Password -->
                            <div class="mb-4">
                                <label class="form-label text-muted fw-bold small text-uppercase">Secure Password</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-end-0"><i class="bi bi-shield-lock text-muted"></i></span>
                                    <input type="password" name="password" class="form-control border-start-0" required placeholder="Create a strong password (min 8 chars)" minlength="8">
                                </div>
                            </div>

                            <div class="d-grid mb-4">
                                <button class="btn btn-theme btn-lg" type="submit" name="register_btn">
                                    <i class="bi bi-send me-2"></i> Submit Application
                                </button>
                            </div>

                            <div class="text-center mt-3 border-top pt-3">
                                <p class="mb-0 text-muted small">Already authorized? <a href="login.php" class="text-theme text-decoration-none fw-bold">Return to Secure Login</a></p>
                            </div>
                        </form>
                    </div>

                    <!-- Right Side: Hero Image (Hidden on mobile) -->
                    <div class="col-lg-5 d-none d-lg-block register-image">
                        <div class="image-text">
                            <h3 class="fw-bold mb-2"><i class="bi bi-activity me-2" style="color: #69f0ae;"></i>Join Our Team</h3>
                            <p class="fs-6 mb-0" style="color: #e0f2f1;">Providing world-class care through unified technology.</p>
                        </div>
                    </div>

                </div>
            </div>

        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Dynamically show/hide Speciality and Experience based on Role selection
    function toggleDoctorFields() {
        const role = document.getElementById('roleSelect').value;
        const docFields = document.getElementById('doctorFields');
        const specInput = document.getElementById('specInput');
        const expInput = document.getElementById('expInput');

        if (role === 'doctor') {
            docFields.style.display = 'flex';
            specInput.required = true;
            expInput.required = true;
        } else {
            docFields.style.display = 'none';
            specInput.required = false;
            expInput.required = false;
        }
    }
</script>
</body>
</html>