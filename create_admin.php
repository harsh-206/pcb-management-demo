
<?php
require_once __DIR__ . '/includes/bootstrap.php';

$message = '';
$error = '';
$adminCount = (int) $pdo->query("SELECT count(*) FROM users WHERE role = 'admin'")->fetchColumn();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $adminCount === 0) {
    require_valid_csrf();
    $name = trim((string) ($_POST['name'] ?? ''));
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    preg_match_all('/./us', $name, $nameCharacters);

    if ($name === '' || count($nameCharacters[0]) > 150) {
        $error = 'Enter a name up to 150 characters.';
    } elseif (!preg_match('/\A[a-zA-Z0-9._-]{3,100}\z/', $username)) {
        $error = 'Username must be 3-100 characters using letters, numbers, dot, underscore, or hyphen.';
    } elseif (strlen($password) < 12 || strlen($password) > 72) {
        $error = 'Password must be 12-72 bytes.';
    } else {
        try {
            $pdo->beginTransaction();
            $pdo->query('SELECT pg_advisory_xact_lock(481902, 1)');
            $currentAdminCount = (int) $pdo->query("SELECT count(*) FROM users WHERE role = 'admin'")->fetchColumn();
            if ($currentAdminCount > 0) {
                $pdo->rollBack();
                $adminCount = $currentAdminCount;
                $error = 'An administrator already exists. Use the existing administrator account.';
            } else {
                $statement = $pdo->prepare(
                    "INSERT INTO users (name, username, password_hash, role, is_active, updated_at)
                     VALUES (:name, :username, :password_hash, 'admin', TRUE, CURRENT_TIMESTAMP)
                     RETURNING id"
                );
                $statement->execute([
                    'name' => $name,
                    'username' => $username,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                ]);
                $userId = (int) $statement->fetchColumn();
                log_activity($pdo, $userId, 'user_created', 'User Management', 'Initial administrator account created.');
                $pdo->commit();
                set_flash('success', 'Initial administrator account created. Sign in to continue.');
                redirect('login.php');
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $exception->getCode() === '23505'
                ? 'That username is already in use.'
                : 'The administrator account could not be created.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Initial Administrator | PCB Operations</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="<?= e(APP_BASE) ?>/assets/css/app.css" rel="stylesheet">
</head>
<body>
<main class="login-form-side min-vh-100">
    <section class="login-card">
        <div class="coming-soon-mark"><i class="bi bi-shield-lock"></i></div>
        <h2>Initial administrator</h2>
        <?php if ($adminCount > 0): ?>
            <p class="intro">An administrator account already exists. Existing credentials have not been changed.</p>
            <a class="btn btn-primary btn-icon" href="<?= e(APP_BASE) ?>/login.php">Go to sign in <i class="bi bi-arrow-right"></i></a>
        <?php else: ?>
            <p class="intro">Create the first administrator account. This setup page locks after creation.</p>
            <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
            <form method="post">
                <?= csrf_field() ?>
                <div class="mb-3"><label class="form-label" for="name">Full name</label><input class="form-control" id="name" name="name" maxlength="150" required></div>
                <div class="mb-3"><label class="form-label" for="username">Username</label><input class="form-control" id="username" name="username" maxlength="100" pattern="[A-Za-z0-9._-]{3,100}" required></div>
                <div class="mb-4"><label class="form-label" for="password">Password</label><input class="form-control" id="password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></div>
                <button class="btn btn-primary w-100" type="submit">Create administrator</button>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
