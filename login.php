<?php
require_once 'includes/auth.php';
aegis_start_session();
require_once 'includes/db_connect.php';

$error = '';

// Redirect already-authenticated approved staff away from the login form
if (isset($_SESSION['user_id'], $_SESSION['role']) && is_numeric($_SESSION['user_id'])) {
    $home = aegis_role_home($_SESSION['role']);
    if ($home !== 'login.php') {
        header("Location: {$home}");
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    aegis_verify_csrf();
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($email === '' || $password === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email or password.';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT id, name, role, status, password FROM users WHERE email = :email LIMIT 1");
            $stmt->execute(['email' => $email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, (string)$user['password'])) {
                $status = strtolower(trim((string)($user['status'] ?? '')));
                $role   = aegis_normalize_role($user['role'] ?? '');

                if ($status !== 'approved') {
                    $error = 'Your account is not approved for login. Please contact the administrator.';
                } elseif (!in_array($role, ['admin', 'doctor', 'reception'], true)) {
                    $error = 'Invalid email or password.';
                } else {
                    // Prevent session fixation and clear any patient session keys
                    aegis_regenerate_session();
                    unset($_SESSION['patient_id'], $_SESSION['patient_name']);

                    $_SESSION['user_id'] = (int)$user['id'];
                    $_SESSION['role']    = $role;
                    $_SESSION['name']    = (string)$user['name'];

                    header('Location: ' . aegis_role_home($role));
                    exit();
                }
            } else {
                $error = 'Invalid email or password.';
            }
        } catch (PDOException $e) {
            error_log('Staff login error: ' . $e->getMessage());
            $error = 'Unable to sign in right now. Please try again later.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Portal | AegisCare Medical</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">

    <style>
        :root {
            --bg-main: #f8f9fa;
            --bg-card: rgba(255, 255, 255, 0.85);
            --bg-glass: rgba(255, 255, 255, 0.65);
            --text-main: #2c3e50;
            --text-muted: #546e7a;
            --theme-primary: #00796b;
            --theme-hover: #004d40;
            --border-color: rgba(0,0,0,0.1);
        }
        [data-theme="dark"] {
            --bg-main: #0f172a;
            --bg-card: rgba(30, 41, 59, 0.85);
            --bg-glass: rgba(15, 23, 42, 0.65);
            --text-main: #f1f5f9;
            --text-muted: #cbd5e1;
            --theme-primary: #14b8a6;
            --theme-hover: #0d9488;
            --border-color: rgba(255,255,255,0.1);
        }

        body {
            font-family: 'Segoe UI', system-ui, sans-serif;
            background-color: var(--bg-main);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            align-items: center;
            background-image: radial-gradient(var(--border-color) 1px, transparent 1px);
            background-size: 30px 30px;
        }

        .text-main { color: var(--text-main) !important; }
        .text-muted { color: var(--text-muted) !important; }

        .split-card {
            background-color: var(--bg-card);
            backdrop-filter: blur(20px);
            border: 1px solid var(--border-color);
            border-radius: 24px;
            overflow: hidden;
            box-shadow: 0 20px 40px rgba(0,0,0,0.1);
        }

        .form-control {
            background-color: var(--bg-glass);
            border: 1px solid var(--border-color);
            color: var(--text-main);
            border-radius: 12px;
            padding: 15px;
            font-size: 1rem;
            transition: 0.3s;
        }

        .form-control:focus {
            background-color: var(--bg-card);
            border-color: var(--theme-primary);
            box-shadow: 0 0 0 4px rgba(20, 184, 166, 0.15);
            color: var(--text-main);
        }

        .form-floating label { color: var(--text-muted); }

        .btn-theme {
            background: linear-gradient(45deg, var(--theme-primary), var(--theme-hover));
            color: white !important; border: none; padding: 15px; font-weight: 700;
            border-radius: 12px; transition: all 0.3s ease; letter-spacing: 0.5px;
        }
        .btn-theme:hover { transform: translateY(-2px); box-shadow: 0 10px 20px rgba(0, 121, 107, 0.3); }

        .back-btn { position: absolute; top: 30px; left: 30px; color: var(--text-main); font-weight: 600; text-decoration: none; background: var(--bg-glass); padding: 10px 20px; border-radius: 50px; border: 1px solid var(--border-color); transition: 0.3s; z-index: 10;}
        .back-btn:hover { color: white; background: var(--theme-primary); border-color: var(--theme-primary); }

        .login-image-panel {
            background: linear-gradient(rgba(15, 23, 42, 0.8), rgba(0, 121, 107, 0.9)), url('https://images.unsplash.com/photo-1551076805-e1869033e561?q=80&w=1200&auto=format&fit=crop') center/cover;
            min-height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: 50px;
        }

        .login-alert {
            position: relative;
            z-index: 2;
            border: 1px solid rgba(220, 53, 69, 0.35);
            background-color: #fdecea;
            color: #842029;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            box-shadow: 0 6px 18px rgba(0, 0, 0, 0.08);
            transition: opacity 0.3s ease, transform 0.3s ease;
        }
        .login-alert i {
            color: #dc3545;
            flex-shrink: 0;
            font-size: 1rem;
        }
        [data-theme="dark"] .login-alert {
            background-color: rgba(127, 29, 29, 0.55) !important;
            color: #fee2e2 !important;
            border: 1px solid #f87171 !important;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35);
        }
        [data-theme="dark"] .login-alert i {
            color: #fca5a5 !important;
        }
        [data-theme="dark"] .form-floating > .form-control:focus ~ label,
        [data-theme="dark"] .form-floating > .form-control:not(:placeholder-shown) ~ label {
            color: var(--text-muted);
        }
        [data-theme="dark"] .form-floating > label::after {
            background-color: transparent !important;
        }
    </style>
</head>
<body>

<a href="index.php" class="back-btn shadow-sm"><i class="bi bi-arrow-left me-2"></i>Return to Site</a>

<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-xl-10 col-lg-11">
            <div class="split-card row g-0">

                <div class="col-md-6 d-none d-md-block">
                    <div class="login-image-panel text-white">
                        <div class="mb-4">
                            <i class="bi bi-heart-pulse-fill fs-1 text-info"></i>
                        </div>
                        <h2 class="fw-bold mb-3" style="font-size: 2.5rem;">AegisCare Secure Network</h2>
                        <p class="mb-0" style="opacity: 0.8; font-size: 1.1rem;">Access centralized patient records, manage daily appointments, and coordinate clinical workflows seamlessly.</p>
                    </div>
                </div>

                <div class="col-md-6 p-5 p-lg-5 d-flex flex-column justify-content-center">
                    <div class="text-center text-md-start mb-4">
                        <h3 class="fw-bold text-main mb-1">Staff Login</h3>
                        <p class="text-muted small">Enter your credentials to access the portal.</p>
                    </div>

                    <?php if ($error): ?>
                        <div class="alert alert-danger login-alert rounded-3 small fw-bold" role="alert" aria-live="assertive">
                            <i class="bi bi-exclamation-triangle-fill"></i>
                            <span><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                    <?php endif; ?>

                    <form action="login.php" method="POST">
                        <?php echo aegis_csrf_field(); ?>
                        <div class="form-floating mb-3">
                            <input type="email" name="email" class="form-control" id="floatingEmail" required placeholder="name@example.com">
                            <label for="floatingEmail"><i class="bi bi-envelope me-2"></i>Email Address</label>
                        </div>

                        <div class="form-floating mb-4">
                            <input type="password" name="password" class="form-control" id="floatingPassword" required placeholder="Password">
                            <label for="floatingPassword"><i class="bi bi-shield-lock me-2"></i>Password</label>
                        </div>

                        <button type="submit" class="btn btn-theme w-100">Authenticate <i class="bi bi-arrow-right ms-2"></i></button>
                    </form>

                    <div class="text-center mt-4">
                        <p class="text-muted small mb-0"><i class="bi bi-lock-fill me-1"></i> End-to-End Encrypted Connection</p>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

<script>
    const savedTheme = localStorage.getItem('aegis_theme') || 'light';
    document.documentElement.setAttribute('data-theme', savedTheme);
</script>

</body>
</html>