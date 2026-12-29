<?php
/**
 * Shared Session, Authentication, and Role-Based Access Control (RBAC) Helpers.
 * Works on both local XAMPP HTTP and production HTTPS environments.
 */

if (!function_exists('aegis_is_https')) {
    function aegis_is_https(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        return false;
    }
}

if (!function_exists('aegis_start_session')) {
    function aegis_start_session(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');

            $params = [
                'lifetime' => 0,
                'path'     => '/',
                'domain'   => '',
                'secure'   => aegis_is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ];

            session_set_cookie_params($params);
            session_start();
        }
    }
}

if (!function_exists('aegis_regenerate_session')) {
    function aegis_regenerate_session(): void
    {
        aegis_start_session();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }
}

if (!function_exists('aegis_destroy_session')) {
    function aegis_destroy_session(): void
    {
        aegis_start_session();
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $cookie['path'] ?: '/',
                'domain'   => $cookie['domain'] ?: '',
                'secure'   => (bool)$cookie['secure'],
                'httponly' => (bool)$cookie['httponly'],
                'samesite' => $cookie['samesite'] ?: 'Lax',
            ]);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }
}

if (!function_exists('aegis_normalize_role')) {
    function aegis_normalize_role(?string $role): string
    {
        $normalized = strtolower(trim((string)$role));
        if ($normalized === 'receptionist' || $normalized === 'staff') {
            return 'reception';
        }
        return $normalized;
    }
}

if (!function_exists('aegis_role_home')) {
    function aegis_role_home(?string $role): string
    {
        switch (aegis_normalize_role($role)) {
            case 'admin':
                return 'admin_dashboard.php';
            case 'doctor':
                return 'doctor_dashboard.php';
            case 'reception':
                return 'reception_dashboard.php';
            default:
                return 'login.php';
        }
    }
}

if (!function_exists('aegis_deny_access')) {
    function aegis_deny_access(string $message, string $back_url = 'index.php', string $back_label = 'Go Back'): void
    {
        http_response_code(403);
        $safe_msg   = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $safe_url   = htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8');
        $safe_label = htmlspecialchars($back_label, ENT_QUOTES, 'UTF-8');
        echo "<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'><meta name='viewport' content='width=device-width, initial-scale=1.0'>";
        echo "<title>Access Denied | AegisCare</title>";
        echo "<link href='https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css' rel='stylesheet'></head>";
        echo "<body class='bg-light d-flex align-items-center justify-content-center min-vh-100'>";
        echo "<div class='card shadow-sm border-0 p-4 text-center' style='max-width:460px;border-radius:16px;'>";
        echo "<h4 class='text-danger fw-bold mb-2'>403 — Access Denied</h4>";
        echo "<p class='text-muted mb-4'>{$safe_msg}</p>";
        echo "<a href='{$safe_url}' class='btn btn-primary rounded-pill px-4'>{$safe_label}</a>";
        echo "</div></body></html>";
        exit();
    }
}

/**
 * Enforces an authenticated, approved staff session with an allowed role.
 * Re-validates user existence, role, and approval status against the database.
 */
if (!function_exists('aegis_require_staff')) {
    function aegis_require_staff(PDO $pdo, array $allowed_roles, string $login_redirect = 'login.php'): array
    {
        aegis_start_session();

        if (!isset($_SESSION['user_id']) || !is_numeric($_SESSION['user_id'])) {
            header("Location: {$login_redirect}");
            exit();
        }

        $user_id = (int)$_SESSION['user_id'];
        try {
            $stmt = $pdo->prepare('SELECT id, name, role, status FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$user_id]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Auth verification error: ' . $e->getMessage());
            http_response_code(500);
            exit('Unable to verify your session. Please try again.');
        }

        if (!$user || strtolower(trim((string)$user['status'])) !== 'approved') {
            aegis_destroy_session();
            header("Location: {$login_redirect}");
            exit();
        }

        $role = aegis_normalize_role($user['role']);
        $allowed = array_map('aegis_normalize_role', $allowed_roles);

        if (!in_array($role, ['admin', 'doctor', 'reception'], true)) {
            aegis_destroy_session();
            header("Location: {$login_redirect}");
            exit();
        }

        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['name']    = (string)$user['name'];
        $_SESSION['role']    = $role;

        if (!in_array($role, $allowed, true)) {
            aegis_deny_access(
                'You do not have permission to access this page.',
                aegis_role_home($role),
                'Return to Your Dashboard'
            );
        }

        return $user;
    }
}

/**
 * Verifies an authenticated patient session against the patients table.
 * Returns the patient row or redirects to patient_portal.php.
 */
if (!function_exists('aegis_require_patient')) {
    function aegis_require_patient(PDO $pdo, string $redirect = 'patient_portal.php'): array
    {
        aegis_start_session();

        if (!isset($_SESSION['patient_id']) || !is_numeric($_SESSION['patient_id'])) {
            header("Location: {$redirect}");
            exit();
        }

        $patient_id = (int)$_SESSION['patient_id'];
        try {
            $stmt = $pdo->prepare('SELECT * FROM patients WHERE patient_id = ? LIMIT 1');
            $stmt->execute([$patient_id]);
            $patient = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Patient session verification error: ' . $e->getMessage());
            http_response_code(500);
            exit('Unable to verify your session. Please try again.');
        }

        if (!$patient) {
            aegis_destroy_session();
            header("Location: {$redirect}");
            exit();
        }

        $_SESSION['patient_id']   = (int)$patient['patient_id'];
        $_SESSION['patient_name'] = (string)$patient['name'];
        return $patient;
    }
}

/**
 * Checks whether a staff user is authorized to view a specific patient's medical record.
 * - admin: authorized for all patients.
 * - doctor: authorized only if linked via appointments or medical_records.
 * - others (e.g., reception): not authorized for clinical medical records.
 */
if (!function_exists('aegis_can_view_patient_record')) {
    function aegis_can_view_patient_record(PDO $pdo, array $staff_user, int $patient_id): bool
    {
        $role = aegis_normalize_role($staff_user['role'] ?? '');
        if ($role === 'admin') {
            return true;
        }
        if ($role !== 'doctor') {
            return false;
        }

        $doctor_id = (int)$staff_user['id'];
        $stmt = $pdo->prepare(
            'SELECT 1 FROM appointments WHERE doctor_id = ? AND patient_id = ?
             UNION ALL
             SELECT 1 FROM medical_records WHERE doctor_id = ? AND patient_id = ?
             LIMIT 1'
        );
        $stmt->execute([$doctor_id, $patient_id, $doctor_id, $patient_id]);
        return (bool)$stmt->fetchColumn();
    }
}

/**
 * Generates (or returns) the per-session cryptographically secure CSRF token.
 */
if (!function_exists('aegis_csrf_token')) {
    function aegis_csrf_token(): string
    {
        aegis_start_session();
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

/**
 * Returns an HTML hidden input containing the current CSRF token.
 */
if (!function_exists('aegis_csrf_field')) {
    function aegis_csrf_field(): string
    {
        $token = htmlspecialchars(aegis_csrf_token(), ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="csrf_token" value="' . $token . '">';
    }
}

/**
 * Validates the submitted CSRF token from POST data or X-CSRF-Token header.
 * Returns false or terminates with a safe HTTP 403 response on failure.
 */
if (!function_exists('aegis_verify_csrf')) {
    function aegis_verify_csrf(bool $exit_on_fail = true): bool
    {
        aegis_start_session();
        $session_token = isset($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token'])
            ? $_SESSION['csrf_token']
            : '';

        $submitted = '';
        if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
            $submitted = $_POST['csrf_token'];
        } elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            $submitted = $_SERVER['HTTP_X_CSRF_TOKEN'];
        }

        $valid = ($session_token !== '' && $submitted !== '' && hash_equals($session_token, $submitted));
        if (!$valid && $exit_on_fail) {
            aegis_deny_access(
                'Invalid or missing security token. Please refresh the page and try again.',
                'index.php',
                'Return to Home'
            );
        }

        return $valid;
    }
}
