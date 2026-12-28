<?php
require_once __DIR__ . '/includes/bootstrap.php';

if (current_user() !== null) {
    redirect('dashboard/index.php');
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Enter your username and password.';
    } else {
        $statement = $pdo->prepare(
            'SELECT id, name, username, password_hash, role, is_active
             FROM users WHERE username = :username LIMIT 1'
        );
        $statement->execute(['username' => $username]);
        $account = $statement->fetch();
        $passwordMatches = is_array($account)
            ? password_verify($password, (string) $account['password_hash'])
            : password_verify($password, '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.r2l/9.3e.');
        $isActive = is_array($account)
            && in_array($account['is_active'], [true, 1, '1', 't', 'true'], true);

        if (is_array($account) && $passwordMatches && $isActive) {
            log_activity($pdo, (int) $account['id'], 'login_success', 'Authentication', 'Successful login.');
            session_regenerate_id(true);
            unset($_SESSION['csrf_token']);
            $_SESSION['user'] = [
                'id' => (int) $account['id'],
                'name' => (string) $account['name'],
                'username' => (string) $account['username'],
                'role' => (string) $account['role'],
            ];
            redirect('dashboard/index.php');
        }

        $loggedUsername = substr($username, 0, 100);
        log_activity(
            $pdo,
            is_array($account) ? (int) $account['id'] : null,
            'login_failed',
            'Authentication',
            $loggedUsername === '' ? 'Failed login with empty username.' : 'Failed login for username: ' . $loggedUsername
        );
        $error = 'Invalid username or password, or the account is inactive.';
    }
}

$loggedOut = ($_GET['logged_out'] ?? '') === '1';
$flash = consume_flash();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign In | PCB Operations</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="<?= e(APP_BASE) ?>/assets/css/app.css" rel="stylesheet">
</head>
<body>
<div class="login-page">
    <aside class="login-aside">
        <a class="brand p-0 border-0" href="<?= e(APP_BASE) ?>/login.php">
            <span class="brand-mark"><i class="bi bi-cpu-fill"></i></span>
            <span><span class="brand-name d-block">PCB OPERATIONS</span><span class="brand-caption">Manufacturing system</span></span>
        </a>
        <div class="login-aside-content">
            <div class="topbar-kicker text-white-50">Production intelligence</div>
            <h1>Manufacturing, in clear view.</h1>
            <p>One secure workspace for the people, materials, and processes behind every board.</p>
        </div>
        <div class="small text-white-50">PCB Manufacturing Management System</div>
    </aside>
    <main class="login-form-side">
        <section class="login-card" aria-labelledby="loginTitle">
            <div class="coming-soon-mark"><i class="bi bi-shield-lock"></i></div>
            <h2 id="loginTitle">Welcome back</h2>
            <p class="intro">Sign in with your assigned account.</p>
            <?php if ($loggedOut): ?>
                <div class="alert alert-success" role="status">You have been securely logged out.</div>
            <?php endif; ?>
            <?php if ($flash !== null): ?>
                <div class="alert alert-success" role="status"><?= e($flash['message'] ?? '') ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
            <?php endif; ?>
            <form method="post" action="<?= e(APP_BASE) ?>/login.php" autocomplete="on">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="username">Username</label>
                    <input class="form-control" id="username" name="username" type="text" maxlength="100" value="<?= e($username) ?>" autocomplete="username" required autofocus>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="password">Password</label>
                    <input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required>
                </div>
                <button class="btn btn-primary w-100 btn-icon justify-content-center" type="submit">Sign in <i class="bi bi-arrow-right"></i></button>
            </form>
            <p class="mt-4 mb-0 small text-secondary">Access is limited to authorized personnel.</p>
        </section>
    </main>
</div>
</body>
</html>
