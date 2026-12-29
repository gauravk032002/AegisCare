<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';

// --- SECURITY BOUNCER ---
$current_staff = aegis_require_staff($pdo, ['admin', 'doctor', 'reception']);
$user_id = (int)$current_staff['id'];
$fallback = aegis_role_home($current_staff['role']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . $fallback);
    exit();
}

aegis_verify_csrf();

if (isset($_POST['id']) && ctype_digit((string)$_POST['id'])) {
    $notif_id = (int)$_POST['id'];

    try {
        $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
        $stmt->execute([$notif_id, $user_id]);
    } catch (PDOException $e) {
        error_log("Error reading notification: " . $e->getMessage());
    }
}

// Restrict redirect target to same-origin HTTP_REFERER to prevent open redirects
$redirect_url = $fallback;
if (!empty($_SERVER['HTTP_REFERER'])) {
    $ref_host = parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST);
    $cur_host = $_SERVER['HTTP_HOST'] ?? '';
    $cur_host_only = explode(':', $cur_host)[0];
    if ($ref_host === null || strcasecmp($ref_host, $cur_host_only) === 0) {
        $ref_path = parse_url($_SERVER['HTTP_REFERER'], PHP_URL_PATH) ?: $fallback;
        $ref_query = parse_url($_SERVER['HTTP_REFERER'], PHP_URL_QUERY);
        $redirect_url = $ref_path . ($ref_query ? '?' . $ref_query : '');
    }
}

header("Location: " . $redirect_url);
exit();
