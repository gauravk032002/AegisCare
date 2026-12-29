<?php
require_once 'includes/auth.php';
aegis_start_session();
require_once 'includes/db_connect.php';

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_btn'])) {
    aegis_verify_csrf();
    $name             = trim((string)($_POST['name'] ?? ''));
    $email            = trim((string)($_POST['email'] ?? ''));
    $phone            = trim((string)($_POST['phone'] ?? ''));
    $gender           = (string)($_POST['gender'] ?? '');
    $dob              = (string)($_POST['dob'] ?? '');
    $address          = trim((string)($_POST['address'] ?? ''));
    $role             = strtolower(trim((string)($_POST['role'] ?? '')));
    $password         = (string)($_POST['password'] ?? '');
    $confirm_password = (string)($_POST['confirm_password'] ?? '');

    // Strict server-side allowlists: admin accounts can NEVER be requested here.
    $allowed_roles   = ['doctor', 'reception'];
    $allowed_genders = ['Male', 'Female', 'Other'];
    $dob_obj         = DateTime::createFromFormat('Y-m-d', $dob);
    $valid_dob       = $dob_obj && $dob_obj->format('Y-m-d') === $dob && $dob_obj <= new DateTime('today');

    if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        $message = 'Please enter a valid full name (2-100 characters).';
        $message_type = 'danger';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        $message = 'Please enter a valid email address.';
        $message_type = 'danger';
    } elseif (!preg_match('/^[0-9+\-\s()]{7,15}$/', $phone)) {
        $message = 'Please enter a valid phone number.';
        $message_type = 'danger';
    } elseif (!in_array($gender, $allowed_genders, true)) {
        $message = 'Please select a valid gender.';
        $message_type = 'danger';
    } elseif (!$valid_dob) {
        $message = 'Please enter a valid date of birth.';
        $message_type = 'danger';
    } elseif (!in_array($role, $allowed_roles, true)) {
        $message = 'Invalid requested role selected.';
        $message_type = 'danger';
    } elseif (strlen($password) < 8) {
        $message = 'Password must be at least 8 characters long.';
        $message_type = 'danger';
    } elseif ($password !== $confirm_password) {
        $message = 'Passwords do not match.';
        $message_type = 'danger';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
            $stmt->execute(['email' => $email]);

            if ($stmt->fetch()) {
                $message = 'Unable to submit application with this email address. If you already applied, please wait for admin approval.';
                $message_type = 'danger';
            } else {
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);

                // Always force status='pending' — public applications cannot activate accounts.
                $insert_stmt = $pdo->prepare("INSERT INTO users
                    (name, email, phone, gender, dob, address, joining_date, password, role, status)
                    VALUES (:name, :email, :phone, :gender, :dob, :address, CURDATE(), :password, :role, 'pending')");

                if ($insert_stmt->execute([
                    'name' => $name, 'email' => $email, 'phone' => $phone,
                    'gender' => $gender, 'dob' => $dob, 'address' => $address,
                    'password' => $hashed_password, 'role' => $role
                ])) {
                    $message = 'Application submitted successfully! Please wait for Admin approval before logging in.';
                    $message_type = 'success';
                } else {
                    $message = 'Failed to submit application. Please try again.';
                    $message_type = 'danger';
                }
            }
        } catch (PDOException $e) {
            error_log('Public staff registration error: ' . $e->getMessage());
            $message = 'Unable to submit application right now. Please try again later.';
            $message_type = 'danger';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HMS | Staff Application</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f7f6; }
        .register-card { border: none; border-top: 5px solid #0dcaf0; box-shadow: 0 5px 20px rgba(0,0,0,0.08); border-radius: 10px; }
    </style>
</head>
<body class="d-flex align-items-center justify-content-center min-vh-100 py-5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8">
                <div class="card register-card p-4">
                    <div class="card-body">
                        <h3 class="text-center mb-4 fw-bold text-info">Public Staff Application</h3>
                        <p class="text-muted text-center mb-4">Apply for system access. All accounts require admin approval.</p>

                        <?php if ($message): ?>
                            <div class="alert alert-<?php echo htmlspecialchars($message_type, ENT_QUOTES, 'UTF-8'); ?> text-center" role="alert">
                                <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        <?php endif; ?>

                        <form action="public_register.php" method="POST">
                            <?php echo aegis_csrf_field(); ?>
                            <h5 class="mb-3 border-bottom pb-2">Personal Information</h5>
                            <div class="row">
                                <div class="col-md-6 mb-3"><label class="form-label">Full Name *</label><input type="text" class="form-control" name="name" required></div>
                                <div class="col-md-6 mb-3"><label class="form-label">Date of Birth *</label><input type="date" class="form-control" name="dob" required></div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3"><label class="form-label">Gender *</label>
                                    <select class="form-select" name="gender" required>
                                        <option value="" disabled selected>Select gender...</option>
                                        <option value="Male">Male</option><option value="Female">Female</option><option value="Other">Other</option>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3"><label class="form-label">Phone Number *</label><input type="tel" class="form-control" name="phone" required></div>
                            </div>
                            <div class="mb-4"><label class="form-label">Residential Address</label><textarea class="form-control" name="address" rows="2"></textarea></div>

                            <h5 class="mb-3 border-bottom pb-2">Account Details</h5>
                            <div class="row">
                                <div class="col-md-6 mb-3"><label class="form-label">Requested Role *</label>
                                    <select class="form-select" name="role" required>
                                        <option value="" disabled selected>Select role...</option>
                                        <option value="doctor">Medical Doctor</option>
                                        <option value="reception">Receptionist</option>
                                        </select>
                                </div>
                                <div class="col-md-6 mb-3"><label class="form-label">Email Address *</label><input type="email" class="form-control" name="email" required></div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-4"><label class="form-label">Password *</label><input type="password" class="form-control" name="password" required></div>
                                <div class="col-md-6 mb-4"><label class="form-label">Confirm Password *</label><input type="password" class="form-control" name="confirm_password" required></div>
                            </div>

                            <div class="d-flex justify-content-between mt-3">
                                <a href="index.php" class="btn btn-outline-secondary px-4">Back to Login</a>
                                <button type="submit" name="apply_btn" class="btn btn-info text-white px-5">Submit Application</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>