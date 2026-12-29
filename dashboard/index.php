<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();

$user = current_user() ?? [];
$metrics = [
    'components' => (int) $pdo->query('SELECT count(*) FROM components')->fetchColumn(),
    'suppliers' => (int) $pdo->query('SELECT count(*) FROM suppliers')->fetchColumn(),
    'customers' => (int) $pdo->query('SELECT count(*) FROM customers WHERE status = \'active\'')->fetchColumn(),
    'component_stock' => 0.0,
    'finished_batches' => 0.0,
    'production' => (int) $pdo->query("SELECT count(*) FROM production_orders WHERE status IN ('approved','in_progress')")->fetchColumn(),
    'qc_pending' => (int) $pdo->query("SELECT count(*) FROM qc_inspections WHERE status IN ('pending','in_progress','hold','rework')")->fetchColumn(),
];
foreach ($pdo->query('SELECT id FROM components WHERE is_active=TRUE')->fetchAll() as $component) $metrics['component_stock'] += component_available_quantity($pdo, (int) $component['id']);
$metrics['finished_batches'] = finished_pcb_available_quantity($pdo);
$cards = [
    ['Components', (string) $metrics['components'], 'bi-cpu'],
    ['Suppliers', (string) $metrics['suppliers'], 'bi-truck'],
    ['Active customers', (string) $metrics['customers'], 'bi-person-lines-fill'],
['Component available quantity', number_format((float)$metrics['component_stock'],4,'.',''), 'bi-box-seam'],
['Finished PCB available quantity', number_format((float)$metrics['finished_batches'],4,'.',''), 'bi-stack'],
    ['Active production orders', (string) $metrics['production'], 'bi-gear'],
    ['Open quality inspections', (string) $metrics['qc_pending'], 'bi-clipboard2-check'],
];

$workQueue = [];
$activitySql = 'SELECT l.action,l.module,l.description,l.created_at,u.name AS user_name FROM activity_logs l LEFT JOIN users u ON u.id=l.user_id';
if (($user['role'] ?? '') !== 'admin') {
    $activityQuery = $pdo->prepare($activitySql . ' WHERE l.user_id=:user ORDER BY l.created_at DESC,l.id DESC LIMIT 8');
    $activityQuery->execute(['user' => $user['id']]);
} else {
    $activityQuery = $pdo->prepare($activitySql . ' ORDER BY l.created_at DESC,l.id DESC LIMIT 8');
    $activityQuery->execute();
}
$recentActivity = $activityQuery->fetchAll();

render_layout_start('Dashboard', 'dashboard');
?>
<div class="page-heading">
    <div>
        <h1>Good to see you, <?= e($user['name'] ?? '') ?></h1>
        <p>Manufacturing overview</p>
    </div>
    <div class="small text-secondary"><i class="bi bi-calendar3 me-1"></i><?= e(date('F j, Y')) ?></div>
</div>
<div class="metric-grid">
    <?php foreach ($cards as [$label, $value, $icon]): ?>
        <article class="panel metric-card">
            <span class="metric-icon"><i class="bi <?= e($icon) ?>"></i></span>
            <div class="metric-label"><?= e($label) ?></div>
            <div class="metric-number"><?= e($value) ?></div>
            <div class="metric-foot"><i class="bi bi-dash-circle"></i><span><?= $label === 'Component available quantity' ? 'Usable component quantity across locations' : ($label === 'Finished PCB available quantity' ? 'Usable finished-PCB quantity across locations' : ($label === 'Active production orders' ? 'Approved or in-progress orders' : ($label === 'Open quality inspections' ? 'Pending or unresolved inspections' : 'Current database count'))) ?></span></div>
        </article>
    <?php endforeach; ?>
</div>
<div class="row g-4 mt-2">
    <section class="col-lg-7"><div class="panel h-100"><h2 class="section-title p-3 border-bottom m-0">Operational overview</h2><div class="table-wrap"><table class="table"><thead><tr><th>Register</th><th>Waiting</th><th></th></tr></thead><tbody><?php foreach ($workQueue as [$label, $count, $path]): ?><tr><td><?= e($label) ?></td><td><?= e($count) ?></td><td><a class="btn btn-sm btn-outline-secondary" href="<?= e(APP_BASE . '/' . $path) ?>">Open</a></td></tr><?php endforeach; ?></tbody></table></div></div></section>
    <section class="col-lg-5"><div class="panel h-100"><h2 class="section-title p-3 border-bottom m-0">Recent activity</h2><div class="table-wrap"><table class="table"><thead><tr><th>Time</th><th>Event</th><th>User</th></tr></thead><tbody><?php foreach ($recentActivity as $event): ?><tr><td class="text-nowrap"><?= e($event['created_at']) ?></td><td><?= e($event['module'] ?: $event['action']) ?><span class="d-block small text-secondary"><?= e($event['description']) ?></span></td><td><?= e($event['user_name'] ?: 'System') ?></td></tr><?php endforeach; ?><?php if ($recentActivity === []): ?><tr><td colspan="3" class="text-secondary p-3">No activity recorded yet.</td></tr><?php endif; ?></tbody></table></div></div></section>
</div>
<?php render_layout_end(); ?>
