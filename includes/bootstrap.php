<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';

$envAppBase = getenv('APP_BASE');
define('APP_BASE', $envAppBase !== false ? rtrim((string) $envAppBase, '/') : '/pcb_management');

date_default_timezone_set((string) (getenv('APP_TIMEZONE') ?: 'Asia/Kolkata'));
$pdo->exec("SET TIME ZONE 'Asia/Kolkata'");
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

$forwardedProto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
$isSecure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwardedProto === 'https';
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => (APP_BASE !== '' ? APP_BASE : '') . '/',
    'secure' => $isSecure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

function e(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pg_bool(bool $value): string
{
    return $value ? 'true' : 'false';
}

function component_available_quantity(PDO $pdo, int $componentId, ?int $versionId = null): float
{
    $sql = 'SELECT COALESCE(sum(b.available_quantity),0) FROM inventory_batches b WHERE b.component_id=:component';
    $params = ['component' => $componentId];
    if ($versionId !== null) {
        $sql .= ' AND (b.pcb_version_id IS NULL OR b.pcb_version_id=:version)';
        $params['version'] = $versionId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return round((float) $stmt->fetchColumn(), 4);
}

function finished_pcb_available_quantity(PDO $pdo, ?int $modelId = null, ?int $versionId = null): float
{
    $conditions = [];
    $params = [];
    if ($modelId !== null) {
        $conditions[] = 'v.model_id=:model';
        $params['model'] = $modelId;
    }
    if ($versionId !== null) {
        $conditions[] = 'b.pcb_version_id=:version';
        $params['version'] = $versionId;
    }
    $sql = 'SELECT COALESCE(sum(b.available_quantity),0) FROM finished_pcb_batches b JOIN pcb_versions v ON v.id=b.pcb_version_id'
        . ($conditions ? ' WHERE ' . implode(' AND ', $conditions) : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return round((float) $stmt->fetchColumn(), 4);
}

function redirect(string $path): never
{
    header('Location: ' . APP_BASE . '/' . ltrim($path, '/'));
    exit;
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function require_valid_csrf(): void
{
    $provided = $_POST['csrf_token'] ?? '';
    if (!is_string($provided) || !hash_equals(csrf_token(), $provided)) {
        http_response_code(400);
        exit('The form expired or could not be verified. Reload the page and try again.');
    }
}

function current_user(): ?array
{
    $user = $_SESSION['user'] ?? null;
    return is_array($user) ? $user : null;
}

function require_login(): void
{
    if (current_user() === null) {
        redirect('login.php');
    }
}

function require_admin(): void
{
    require_login();
    if ((current_user()['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }
}

function log_activity(PDO $pdo, ?int $userId, string $action, ?string $module, ?string $description): void
{
    $statement = $pdo->prepare(
        'INSERT INTO activity_logs (user_id, action, module, description)
         VALUES (:user_id, :action, :module, :description)'
    );
    $statement->execute([
        'user_id' => $userId,
        'action' => $action,
        'module' => $module,
        'description' => $description,
    ]);
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function consume_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}
