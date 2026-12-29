<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_admin();

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        $pdo->beginTransaction();
        if ($action === 'create') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            preg_match_all('/./us', $name, $nameCharacters);
            if ($name === '' || count($nameCharacters[0]) > 150) {
                throw new InvalidArgumentException('Enter an employee name up to 150 characters.');
            }
            if (!preg_match('/\A[a-zA-Z0-9._-]{3,100}\z/', $username)) {
                throw new InvalidArgumentException('Username must be 3-100 characters using letters, numbers, dot, underscore, or hyphen.');
            }
            if (strlen($password) < 6 || strlen($password) > 72) {
                throw new InvalidArgumentException('Employee passwords must be 6-72 bytes.');
            }

            $statement = $pdo->prepare(
                "INSERT INTO users (name, username, password_hash, role, is_active, updated_at)
                 VALUES (:name, :username, :password_hash, 'employee', TRUE, CURRENT_TIMESTAMP)
                 RETURNING id"
            );
            $statement->execute([
                'name' => $name,
                'username' => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
            $newId = (int) $statement->fetchColumn();
            log_activity($pdo, (int) current_user()['id'], 'user_created', 'User Management', 'Created employee account ' . $username . '.');
            $pdo->commit();
            set_flash('success', 'Employee account created.');
            redirect('users/index.php');
        }

        if ($action === 'change_own_password') {
            $adminId = (int) current_user()['id'];
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
            if ($currentPassword === '') {
                throw new InvalidArgumentException('Enter your current password.');
            }
            if (strlen($newPassword) < 6 || strlen($newPassword) > 72) {
                throw new InvalidArgumentException('New password must be 6-72 characters.');
            }
            if ($newPassword !== $confirmPassword) {
                throw new InvalidArgumentException('New password and confirmation do not match.');
            }
            $adminStatement = $pdo->prepare(
                "SELECT id, username, password_hash FROM users WHERE id = :id AND role = 'admin' FOR UPDATE"
            );
            $adminStatement->execute(['id' => $adminId]);
            $adminAccount = $adminStatement->fetch();
            if (!is_array($adminAccount) || !password_verify($currentPassword, (string) $adminAccount['password_hash'])) {
                throw new InvalidArgumentException('Your current password is incorrect.');
            }
            $statement = $pdo->prepare(
                "UPDATE users SET password_hash = :password_hash, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND role = 'admin'"
            );
            $statement->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'id' => $adminId,
            ]);
            log_activity($pdo, $adminId, 'admin_password_changed', 'User Management', 'Admin ' . $adminAccount['username'] . ' changed own password.');
            $pdo->commit();
            set_flash('success', 'Your admin password has been updated.');
            redirect('users/index.php');
        }

        $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($userId === false || $userId === null || $userId < 1) {
            throw new InvalidArgumentException('Select a valid employee account.');
        }
        $targetStatement = $pdo->prepare(
            "SELECT id, name, username, is_active FROM users WHERE id = :id AND role = 'employee' FOR UPDATE"
        );
        $targetStatement->execute(['id' => $userId]);
        $target = $targetStatement->fetch();
        if (!is_array($target)) {
            throw new InvalidArgumentException('Only employee accounts can be managed here.');
        }

        if ($action === 'update') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $username = trim((string) ($_POST['username'] ?? ''));
            preg_match_all('/./us', $name, $nameCharacters);
            if ($name === '' || count($nameCharacters[0]) > 150) {
                throw new InvalidArgumentException('Enter an employee name up to 150 characters.');
            }
            if (!preg_match('/\A[a-zA-Z0-9._-]{3,100}\z/', $username)) {
                throw new InvalidArgumentException('Username must be 3-100 characters using letters, numbers, dot, underscore, or hyphen.');
            }
            $statement = $pdo->prepare(
                "UPDATE users SET name = :name, username = :username, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND role = 'employee'"
            );
            $statement->execute(['name' => $name, 'username' => $username, 'id' => $userId]);
            log_activity($pdo, (int) current_user()['id'], 'user_modified', 'User Management', 'Modified employee account ' . $target['username'] . '.');
            $successMessage = 'Employee details updated.';
        } elseif ($action === 'toggle') {
            $isCurrentlyActive = in_array($target['is_active'], [true, 1, '1', 't', 'true'], true);
            $newStatus = !$isCurrentlyActive;
            $statement = $pdo->prepare(
                "UPDATE users SET is_active = :is_active, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND role = 'employee'"
            );
            $statement->execute(['is_active' => pg_bool($newStatus), 'id' => $userId]);
            $event = $newStatus ? 'user_activated' : 'user_deactivated';
            $description = ($newStatus ? 'Activated' : 'Deactivated') . ' employee account ' . $target['username'] . '.';
            log_activity($pdo, (int) current_user()['id'], $event, 'User Management', $description);
            $successMessage = $newStatus ? 'Employee account activated.' : 'Employee account deactivated.';
        } elseif ($action === 'reset_password') {
            $password = (string) ($_POST['password'] ?? '');
            if (strlen($password) < 6 || strlen($password) > 72) {
                throw new InvalidArgumentException('Passwords must be 6-72 characters.');
            }
            $statement = $pdo->prepare(
                "UPDATE users SET password_hash = :password_hash, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND role = 'employee'"
            );
            $statement->execute(['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $userId]);
            log_activity($pdo, (int) current_user()['id'], 'password_reset', 'User Management', 'Reset password for employee account ' . $target['username'] . '.');
            $successMessage = 'Employee password reset.';
        } else {
            throw new InvalidArgumentException('Choose a valid user-management action.');
        }

        $pdo->commit();
        set_flash('success', $successMessage);
        redirect('users/index.php');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getCode() === '23505'
            ? 'That username is already in use.'
            : 'The account could not be saved. Check the submitted details and try again.';
    }
}

$users = $pdo->query(
    'SELECT id, name, username, role, is_active, created_at FROM users ORDER BY role, name, id'
)->fetchAll();
render_layout_start('User Management', 'users');
?>
<div class="page-heading">
    <div><h1>User Management</h1><p>Create and maintain employee access.</p></div>
</div>
<?php if ($error !== ''): ?>
    <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>
<section class="panel p-4 mb-4">
    <h2 class="section-title mt-0">Change My Password (Admin)</h2>
    <form method="post" class="row g-3 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="change_own_password">
        <div class="col-md-3"><label class="form-label" for="adminCurrentPassword">Current password</label><input class="form-control" id="adminCurrentPassword" name="current_password" type="password" autocomplete="current-password" required></div>
        <div class="col-md-3"><label class="form-label" for="adminNewPassword">New password</label><input class="form-control" id="adminNewPassword" name="new_password" type="password" minlength="6" maxlength="72" autocomplete="new-password" required></div>
        <div class="col-md-3"><label class="form-label" for="adminConfirmPassword">Confirm new password</label><input class="form-control" id="adminConfirmPassword" name="confirm_password" type="password" minlength="6" maxlength="72" autocomplete="new-password" required></div>
        <div class="col-md-3"><button class="btn btn-primary w-100 justify-content-center" type="submit"><i class="bi bi-shield-lock me-1"></i>Update my password</button></div>
    </form>
</section>
<section class="panel p-4 mb-4">
    <h2 class="section-title mt-0">Create Employee</h2>
    <form method="post" class="row g-3 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div class="col-md-4"><label class="form-label" for="newName">Full name</label><input class="form-control" id="newName" name="name" maxlength="150" required></div>
        <div class="col-md-3"><label class="form-label" for="newUsername">Username</label><input class="form-control" id="newUsername" name="username" maxlength="100" pattern="[A-Za-z0-9._-]{3,100}" autocomplete="off" required></div>
        <div class="col-md-3"><label class="form-label" for="newPassword">Initial password</label><input class="form-control" id="newPassword" name="password" type="password" minlength="6" maxlength="72" autocomplete="new-password" required></div>
        <div class="col-md-2"><button class="btn btn-primary btn-icon w-100 justify-content-center" type="submit"><i class="bi bi-person-plus"></i> Create employee</button></div>
    </form>
</section>
<section class="panel">
    <div class="d-flex align-items-center justify-content-between p-3 border-bottom">
        <h2 class="section-title m-0">Accounts</h2><span class="small text-secondary"><?= e(count($users)) ?> total</span>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Created</th><th>Management</th></tr></thead>
            <tbody>
            <?php foreach ($users as $account): ?>
                <?php $active = in_array($account['is_active'], [true, 1, '1', 't', 'true'], true); ?>
                <tr>
                    <td class="fw-semibold"><?= e($account['name']) ?></td>
                    <td><?= e($account['username']) ?></td>
                    <td class="text-capitalize"><?= e($account['role']) ?></td>
                    <td><span class="badge-status <?= $active ? 'badge-active' : 'badge-inactive' ?>"><?= $active ? 'Active' : 'Inactive' ?></span></td>
                    <td class="text-nowrap"><?= e($account['created_at'] ?? '') ?></td>
                    <td>
                        <?php if ($account['role'] === 'employee'): ?>
                            <details>
                                <summary class="text-success fw-semibold">Manage</summary>
                                <div class="pt-3" style="min-width: 290px">
                                    <form method="post" class="mb-3">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="user_id" value="<?= e($account['id']) ?>">
                                        <label class="form-label">Name</label><input class="form-control mb-2" name="name" maxlength="150" value="<?= e($account['name']) ?>" required>
                                        <label class="form-label">Username</label><input class="form-control mb-2" name="username" maxlength="100" pattern="[A-Za-z0-9._-]{3,100}" value="<?= e($account['username']) ?>" required>
                                        <button class="btn btn-sm btn-outline-secondary" type="submit">Save details</button>
                                    </form>
                                    <form method="post" class="mb-3">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="reset_password"><input type="hidden" name="user_id" value="<?= e($account['id']) ?>">
                                        <label class="form-label">Set new password</label><input class="form-control mb-2" name="password" type="password" minlength="6" maxlength="72" autocomplete="new-password" required>
                                        <button class="btn btn-sm btn-outline-secondary" type="submit">Reset password</button>
                                    </form>
                                    <form method="post">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="user_id" value="<?= e($account['id']) ?>">
                                        <button class="btn btn-sm <?= $active ? 'btn-outline-danger' : 'btn-outline-success' ?>" type="submit"><?= $active ? 'Deactivate' : 'Activate' ?> employee</button>
                                    </form>
                                </div>
                            </details>
                        <?php else: ?>
                            <span class="small text-secondary">Protected administrator</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php render_layout_end(); ?>
