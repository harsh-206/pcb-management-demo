<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();
$isAdmin = true; // Employees share full operational permissions with Admin.
$userId = (int) current_user()['id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($action === 'save_model') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            $code = strtoupper(trim((string) ($_POST['model_code'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? '')) ?: null;
            if (!preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,63}\z/', $code) || $name === '' || strlen($name) > 150) {
                throw new InvalidArgumentException('Enter a valid model code and a name up to 150 characters.');
            }
            if ($id === false || $id === null || $id < 1) {
                $active = true;
                $insert = $pdo->prepare('INSERT INTO pcb_models (model_code, name, description, is_active, created_by) VALUES (:code, :name, :description, TRUE, :user) RETURNING id');
                $insert->execute(['code' => $code, 'name' => $name, 'description' => $description, 'user' => $userId]);
                $id = (int) $insert->fetchColumn();
                $event = 'created';
            } else {
                $active = true;
                $lock = $pdo->prepare('SELECT id FROM pcb_models WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $id]);
                if (!$lock->fetch()) throw new InvalidArgumentException('PCB model not found.');
                $update = $pdo->prepare("UPDATE pcb_models SET model_code = :code, name = :name, description = :description, is_active = TRUE, updated_by = :user, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
                $update->execute(['code' => $code, 'name' => $name, 'description' => $description, 'user' => $userId, 'id' => $id]);
                $event = 'updated';
            }
            $history = $pdo->prepare('INSERT INTO pcb_model_history (model_id, event_type, detail, changed_by) VALUES (:id, :event, CAST(:detail AS JSONB), :user)');
            $history->execute(['id' => $id, 'event' => $event, 'detail' => json_encode(['model_code' => $code, 'name' => $name, 'description' => $description, 'is_active' => $active], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'user' => $userId]);
            log_activity($pdo, $userId, 'pcb_model_' . $event, 'PCB Models & Versions', ucfirst($event) . ' PCB model ' . $code . '.');
            $pdo->commit();
            set_flash('success', $event === 'created' ? 'PCB model created.' : 'PCB model updated; history retained.');
            redirect('pcb_versions/index.php?model=' . $id);
        }

        if ($action === 'save_version') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            $modelId = filter_var($_POST['model_id'] ?? null, FILTER_VALIDATE_INT);
            $version = trim((string) ($_POST['version_number'] ?? ''));
            $revisionDate = trim((string) ($_POST['revision_date'] ?? '')) ?: null;
            $description = trim((string) ($_POST['description'] ?? '')) ?: null;
            if ($modelId === false || $modelId === null || $modelId < 1 || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,39}\z/', $version)) {
                throw new InvalidArgumentException('Select a PCB model and enter a valid version number.');
            }
            if ($revisionDate !== null) {
                $parsedDate = DateTime::createFromFormat('!Y-m-d', $revisionDate);
                if (!$parsedDate || $parsedDate->format('Y-m-d') !== $revisionDate) throw new InvalidArgumentException('Enter a valid revision date.');
            }
            $modelCheck = $pdo->prepare('SELECT id FROM pcb_models WHERE id = :id');
            $modelCheck->execute(['id' => $modelId]);
            if (!$modelCheck->fetch()) throw new InvalidArgumentException('PCB model not found.');
            if ($id === false || $id === null || $id < 1) {
                $insert = $pdo->prepare('INSERT INTO pcb_versions (model_id, version_number, revision_date, description, status, created_by) VALUES (:model, :version, :revision_date, :description, \'active\', :user) RETURNING id');
                $insert->execute(['model' => $modelId, 'version' => $version, 'revision_date' => $revisionDate, 'description' => $description, 'user' => $userId]);
                $id = (int) $insert->fetchColumn();
                $event = 'created';
            } else {
                $lock = $pdo->prepare('SELECT id FROM pcb_versions WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $id]);
                if (!$lock->fetch()) throw new InvalidArgumentException('PCB version not found.');
                $update = $pdo->prepare("UPDATE pcb_versions SET model_id = :model, version_number = :version, revision_date = :revision_date, description = :description, status = 'active', updated_by = :user, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
                $update->execute(['model' => $modelId, 'version' => $version, 'revision_date' => $revisionDate, 'description' => $description, 'user' => $userId, 'id' => $id]);
                $event = 'updated';
            }
            $history = $pdo->prepare('INSERT INTO pcb_version_history (version_id, event_type, detail, changed_by) VALUES (:id, :event, CAST(:detail AS JSONB), :user)');
            $history->execute(['id' => $id, 'event' => $event, 'detail' => json_encode(['model_id' => $modelId, 'version_number' => $version, 'revision_date' => $revisionDate, 'description' => $description, 'status' => 'active'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'user' => $userId]);
            store_private_document($pdo, $_FILES['document'] ?? [], 'pcb_version', $id, $userId);
            log_activity($pdo, $userId, 'pcb_version_' . $event, 'PCB Models & Versions', ucfirst($event) . ' PCB version ' . $version . '.');
            $pdo->commit();
            set_flash('success', $event === 'created' ? 'PCB version created.' : 'PCB version updated; history retained.');
            redirect('pcb_versions/index.php?version=' . $id);
        }
        throw new InvalidArgumentException('Unknown model/version action.');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getCode() === '23505' ? 'That model code or version already exists for the selected model.' : 'The model/version change could not be saved.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The model/version change could not be saved. Check the attachment and entered details.';
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$conditions = [];
$filterParams = [];
if ($search !== '') {
    $conditions[] = '(m.name ILIKE :search_name OR m.model_code ILIKE :search_code OR v.version_number ILIKE :search_version)';
    foreach (['search_name', 'search_code', 'search_version'] as $placeholder) $filterParams[$placeholder] = '%' . $search . '%';
}
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$count = $pdo->prepare('SELECT count(*) FROM pcb_versions v JOIN pcb_models m ON m.id = v.model_id' . $where);
$count->execute($filterParams);
$total = (int) $count->fetchColumn();
$list = $pdo->prepare('SELECT v.id, v.version_number, v.revision_date, m.id AS model_id, m.model_code, m.name AS model_name FROM pcb_versions v JOIN pcb_models m ON m.id = v.model_id' . $where . ' ORDER BY m.name, v.version_number LIMIT :limit OFFSET :offset');
$list->execute($filterParams + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage]);
$versions = $list->fetchAll();
$models = $pdo->query('SELECT id, model_code, name, description, is_active FROM pcb_models ORDER BY name')->fetchAll();
$modelVersions = [];
$selectedVersionId = filter_var($_GET['version'] ?? null, FILTER_VALIDATE_INT);
$selectedVersion = null;
$versionHistory = [];
if ($selectedVersionId !== false && $selectedVersionId !== null && $selectedVersionId > 0) {
    $query = $pdo->prepare('SELECT v.*, m.name AS model_name, m.model_code FROM pcb_versions v JOIN pcb_models m ON m.id = v.model_id WHERE v.id = :id');
    $query->execute(['id' => $selectedVersionId]);
    $selectedVersion = $query->fetch();
    if ($selectedVersion) {
        $query = $pdo->prepare('SELECT h.event_type, h.detail, h.created_at, u.name AS changed_by FROM pcb_version_history h JOIN users u ON u.id = h.changed_by WHERE h.version_id = :id ORDER BY h.id DESC');
        $query->execute(['id' => $selectedVersionId]);
        $versionHistory = $query->fetchAll();
    }
}
$selectedModelId = filter_var($_GET['model'] ?? null, FILTER_VALIDATE_INT);
$selectedModel = null;
$modelHistory = [];
if ($selectedModelId !== false && $selectedModelId !== null && $selectedModelId > 0) {
    $query = $pdo->prepare('SELECT * FROM pcb_models WHERE id = :id');
    $query->execute(['id' => $selectedModelId]);
    $selectedModel = $query->fetch();
    if ($selectedModel) {
        $query = $pdo->prepare('SELECT id, version_number, revision_date FROM pcb_versions WHERE model_id = :id ORDER BY version_number');
        $query->execute(['id' => $selectedModelId]);
        $modelVersions = $query->fetchAll();
        $query = $pdo->prepare('SELECT h.event_type, h.detail, h.created_at, u.name AS changed_by FROM pcb_model_history h JOIN users u ON u.id = h.changed_by WHERE h.model_id = :id ORDER BY h.id DESC');
        $query->execute(['id' => $selectedModelId]);
        $modelHistory = $query->fetchAll();
    }
}
render_layout_start('PCB Models & Versions', 'pcb_models');
?>
<div class="page-heading"><div><h1>PCB Models &amp; Versions</h1><p>Configurable models, independent versions, documents, and change history.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($selectedVersion): ?>
    <a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/pcb_versions/index.php"><i class="bi bi-arrow-left me-1"></i>All versions</a>
    <section class="panel p-4 mb-4"><h2 class="section-title mt-0"><?= e($selectedVersion['model_name']) ?> · <?= e($selectedVersion['version_number']) ?></h2><p><?= e($selectedVersion['description']) ?></p><div class="row g-3 mb-4"><div class="col-md-4"><span class="small text-secondary">Revision date</span><div><?= e($selectedVersion['revision_date']) ?></div></div><div class="col-12"><span class="small text-secondary">Related documents</span><?php render_document_list($pdo, 'pcb_version', (int) $selectedVersion['id']); ?></div></div>
    <?php if ($isAdmin): ?><details><summary class="text-success fw-semibold">Edit version</summary><form method="post" enctype="multipart/form-data" class="row g-3 pt-3"><?= csrf_field() ?><input type="hidden" name="action" value="save_version"><input type="hidden" name="id" value="<?= e($selectedVersion['id']) ?>"><div class="col-md-3"><label class="form-label">Model</label><select class="form-select" name="model_id" required><?php foreach ($models as $model): ?><option value="<?= e($model['id']) ?>" <?= (int) $model['id'] === (int) $selectedVersion['model_id'] ? 'selected' : '' ?>><?= e($model['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Version number</label><input class="form-control" name="version_number" maxlength="40" value="<?= e($selectedVersion['version_number']) ?>" required></div><div class="col-md-2"><label class="form-label">Revision date</label><input class="form-control" name="revision_date" type="date" value="<?= e($selectedVersion['revision_date']) ?>"></div><div class="col-md-3"><label class="form-label">Description</label><input class="form-control" name="description" value="<?= e($selectedVersion['description']) ?>"></div><div class="col-md-6"><label class="form-label">Add document revision</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-md-6 d-flex align-items-end"><button class="btn btn-primary" type="submit">Save version change</button></div></form></details><?php endif; ?></section>
    <section class="panel"><h2 class="section-title p-3 border-bottom m-0">Version change history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Event</th><th>Details</th><th>Changed by</th><th>Date</th></tr></thead><tbody><?php foreach ($versionHistory as $history): ?><tr><td><?= e($history['event_type']) ?></td><td><?= e($history['detail']) ?></td><td><?= e($history['changed_by']) ?></td><td><?= e($history['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php elseif ($selectedModel): ?>
    <a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/pcb_versions/index.php"><i class="bi bi-arrow-left me-1"></i>All models</a><section class="panel p-4 mb-4"><h2 class="section-title mt-0"><?= e($selectedModel['model_code']) ?> · <?= e($selectedModel['name']) ?></h2><p><?= e($selectedModel['description']) ?></p><h3 class="section-title">Versions</h3><div class="table-wrap"><table class="table"><thead><tr><th>Version</th><th>Revision date</th><th>BOM</th></tr></thead><tbody><?php foreach ($modelVersions as $version): ?><tr><td><a class="text-success fw-semibold" href="?version=<?= e($version['id']) ?>"><?= e($version['version_number']) ?></a></td><td><?= e($version['revision_date']) ?></td><td><a href="<?= e(APP_BASE) ?>/bom/index.php?version=<?= e($version['id']) ?>">View BOM</a></td></tr><?php endforeach; ?></tbody></table></div>
    <?php if ($isAdmin): ?><details class="mt-3"><summary class="text-success fw-semibold">Edit model name and details</summary><form method="post" class="row g-3 pt-3"><?= csrf_field() ?><input type="hidden" name="action" value="save_model"><input type="hidden" name="id" value="<?= e($selectedModel['id']) ?>"><div class="col-md-3"><label class="form-label">Model code</label><input class="form-control" name="model_code" value="<?= e($selectedModel['model_code']) ?>" maxlength="64" required></div><div class="col-md-5"><label class="form-label">Model name</label><input class="form-control" name="name" value="<?= e($selectedModel['name']) ?>" maxlength="150" required></div><div class="col-md-4"><label class="form-label">Description</label><input class="form-control" name="description" value="<?= e($selectedModel['description']) ?>"></div><div class="col-md-3"><button class="btn btn-primary" type="submit">Save model</button></div></form></details><?php endif; ?></section><section class="panel"><h2 class="section-title p-3 border-bottom m-0">Model change history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Event</th><th>Details</th><th>Changed by</th><th>Date</th></tr></thead><tbody><?php foreach ($modelHistory as $history): ?><tr><td><?= e($history['event_type']) ?></td><td><?= e($history['detail']) ?></td><td><?= e($history['changed_by']) ?></td><td><?= e($history['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
    <?php if ($isAdmin): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Add PCB model</h2><form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="save_model"><div class="col-md-3"><label class="form-label">Model code</label><input class="form-control" name="model_code" maxlength="64" required></div><div class="col-md-5"><label class="form-label">Model name</label><input class="form-control" name="name" maxlength="150" required></div><div class="col-md-4"><label class="form-label">Description</label><input class="form-control" name="description"></div><div class="col-12"><button class="btn btn-primary" type="submit">Create model</button></div></form></section>
    <section class="panel p-4 mb-4"><h2 class="section-title mt-0">Add version</h2><form method="post" enctype="multipart/form-data" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="save_version"><div class="col-md-3"><label class="form-label">PCB model</label><select class="form-select" name="model_id" required><option value="">Select model</option><?php foreach ($models as $model): ?><option value="<?= e($model['id']) ?>"><?= e($model['model_code']) ?> · <?= e($model['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Version</label><input class="form-control" name="version_number" maxlength="40" required></div><div class="col-md-2"><label class="form-label">Revision date</label><input class="form-control" name="revision_date" type="date"></div><div class="col-md-3"><label class="form-label">Description</label><input class="form-control" name="description"></div><div class="col-md-5"><label class="form-label">Related document</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary" type="submit">Add version</button></div></form></section><?php endif; ?>
    <section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search model or version"></div><div class="col-md-4"><button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i> Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Model code</th><th>Model</th><th>Version</th><th>Revision date</th><th>Actions</th></tr></thead><tbody><?php foreach ($versions as $version): ?><tr><td><?= e($version['model_code']) ?></td><td><a class="text-success fw-semibold" href="?model=<?= e($version['model_id']) ?>"><?= e($version['model_name']) ?></a></td><td><a href="?version=<?= e($version['id']) ?>"><?= e($version['version_number']) ?></a></td><td><?= e($version['revision_date']) ?></td><td><a href="<?= e(APP_BASE) ?>/bom/index.php?version=<?= e($version['id']) ?>">BOM</a></td></tr><?php endforeach; ?><?php if ($versions === []): ?><tr><td colspan="5" class="text-secondary p-3">No versions match this search.</td></tr><?php endif; ?></tbody></table></div><?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page - 1) * $perPage + 1) ?>–<?= e(min($page * $perPage, $total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page * $perPage < $total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&page=<?= $page + 1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php endif; ?>
<?php render_layout_end(); ?>
