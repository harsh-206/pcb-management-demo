<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_admin();

$logs = $pdo->query(
    'SELECT l.action, l.module, l.description, l.created_at, u.name AS user_name, u.username
     FROM activity_logs l
     LEFT JOIN users u ON u.id = l.user_id
     ORDER BY l.created_at DESC, l.id DESC
     LIMIT 250'
)->fetchAll();

render_layout_start('Activity Logs', 'activity_logs');
?>
<div class="page-heading">
    <div><h1>Activity Logs</h1><p>Recent authentication and account-management events.</p></div>
    <span class="small text-secondary">Latest <?= e(count($logs)) ?> entries</span>
</div>
<section class="panel">
    <?php if ($logs === []): ?>
        <div class="empty-state"><span class="empty-state-icon"><i class="bi bi-journal-text"></i></span><div><strong>No activity recorded</strong><span>Events will appear here as accounts use the system.</span></div></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Timestamp</th><th>User</th><th>Action</th><th>Module</th><th>Description</th></tr></thead>
                <tbody>
                <?php foreach ($logs as $log): ?>
                    <tr>
                        <td class="text-nowrap"><?= e($log['created_at'] ?? '') ?></td>
                        <td><?= e($log['user_name'] ?? 'Unauthenticated') ?><?php if (!empty($log['username'])): ?><span class="d-block small text-secondary"><?= e($log['username']) ?></span><?php endif; ?></td>
                        <td><span class="fw-semibold"><?= e($log['action']) ?></span></td>
                        <td><?= e($log['module'] ?? '') ?></td>
                        <td><?= e($log['description'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php render_layout_end(); ?>
