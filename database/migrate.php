<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_admin();

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(100) PRIMARY KEY,
        description TEXT NOT NULL,
        checksum CHAR(64) NOT NULL,
        applied_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);

$files = glob(__DIR__ . '/migrations/*.sql') ?: [];
$migrations = [];
foreach ($files as $file) {
    if (preg_match('/\A(\d{3}_[a-z0-9_]+)\.sql\z/', basename($file), $matches)) {
        $migrations[$matches[1]] = $file;
    }
}
ksort($migrations, SORT_STRING);
$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $version = (string) ($_POST['version'] ?? '');
    if (!isset($migrations[$version])) {
        $error = 'Unknown migration version.';
    } else {
        try {
            $sql = file_get_contents($migrations[$version]);
            if (!is_string($sql) || trim($sql) === '') throw new RuntimeException('Migration file is empty or unreadable.');
            $checksum = hash('sha256', $sql);
            $pdo->beginTransaction();
            $pdo->query('SELECT pg_advisory_xact_lock(810323, 1)');
            $existing = $pdo->prepare('SELECT checksum FROM schema_migrations WHERE version = :version');
            $existing->execute(['version' => $version]);
            $existingChecksum = $existing->fetchColumn();
            if ($existingChecksum !== false) {
                if (!hash_equals((string) $existingChecksum, $checksum)) throw new RuntimeException('Applied migration checksum differs from its file; refusing to run it.');
                throw new RuntimeException('This migration is already applied.');
            }
            $pdo->exec($sql);
            $record = $pdo->prepare('INSERT INTO schema_migrations (version, description, checksum) VALUES (:version, :description, :checksum)');
            $record->execute([
                'version' => $version,
                'description' => str_replace('_', ' ', preg_replace('/^\d{3}_/', '', $version)),
                'checksum' => $checksum,
            ]);
            log_activity($pdo, (int) current_user()['id'], 'migration_applied', 'Database', 'Applied migration ' . $version . '.');
            $pdo->commit();
            set_flash('success', 'Migration ' . $version . ' applied and recorded.');
            redirect('database/migrate.php');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $exception->getMessage();
        }
    }
}

$appliedRows = $pdo->query('SELECT version, description, checksum, applied_at FROM schema_migrations ORDER BY version')->fetchAll();
$applied = [];
foreach ($appliedRows as $row) $applied[$row['version']] = $row;
$states = [];
foreach ($migrations as $version => $file) {
    $checksum = hash_file('sha256', $file);
    $states[$version] = [
        'applied' => isset($applied[$version]),
        'checksum_matches' => !isset($applied[$version]) || hash_equals((string) $applied[$version]['checksum'], (string) $checksum),
        'checksum' => $checksum,
    ];
}
render_layout_start('Database Migrations', 'database_migrations');
?>
<div class="page-heading"><div><h1>Database Migrations</h1><p>Versioned, transactional PostgreSQL schema updates.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<section class="panel mb-4"><div class="table-wrap"><table class="table"><thead><tr><th>Version</th><th>Status</th><th>Applied at</th><th>Checksum</th></tr></thead><tbody>
<?php foreach ($migrations as $version => $file): ?>
    <?php $state = $states[$version]; $row = $applied[$version] ?? null; ?>
    <tr><td><?= e($version) ?></td><td><?php if (!$state['applied']): ?>Pending<?php elseif (!$state['checksum_matches']): ?><span class="text-danger">Checksum mismatch</span><?php else: ?>Applied<?php endif; ?></td><td><?= e($row['applied_at'] ?? '') ?></td><td><code><?= e(substr($state['checksum'], 0, 16)) ?>...</code></td></tr>
<?php endforeach; ?>
<?php if ($migrations === []): ?><tr><td colspan="4" class="text-secondary p-3">No valid migration files found.</td></tr><?php endif; ?>
</tbody></table></div></section>
<?php $pending = array_filter($states, static fn(array $state): bool => !$state['applied']); ?>
<?php if ($pending !== []): ?><section class="panel p-4"><h2 class="section-title mt-0">Apply pending migration</h2><form method="post" class="row g-3"><?= csrf_field() ?><div class="col-md-8"><label class="form-label" for="version">Migration version</label><select class="form-select" name="version" id="version" required><?php foreach ($pending as $version => $state): ?><option value="<?= e($version) ?>"><?= e($version) ?></option><?php endforeach; ?></select></div><div class="col-md-4 d-flex align-items-end"><button class="btn btn-primary" type="submit">Apply migration</button></div></form><p class="small text-secondary mt-3 mb-0">Migrations execute once, under a PostgreSQL advisory lock and transaction. Applied file checksums are verified on this page.</p></section><?php endif; ?>
<?php render_layout_end(); ?>
