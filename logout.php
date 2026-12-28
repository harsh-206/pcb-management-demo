<?php
require_once __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the logout form to end your session.');
}

require_valid_csrf();
$user = current_user();
if ($user === null) {
    redirect('login.php');
}

log_activity($pdo, (int) $user['id'], 'logout', 'Authentication', 'User logged out.');
$_SESSION = [];
$params = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires' => time() - 42000,
    'path' => $params['path'],
    'secure' => $params['secure'],
    'httponly' => $params['httponly'],
    'samesite' => $params['samesite'] ?? 'Lax',
]);
session_destroy();
redirect('login.php?logged_out=1');
