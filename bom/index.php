<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();
$isAdmin = true; // Employees share full operational permissions with Admin.
$userId = (int) current_user()['id'];
$error = '';

function bom_positive_number(string $value): bool
{
    return is_numeric($value) && (float) $value > 0 && (float) $value < 100000000000000;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($action === 'new_revision') {
            $versionId = filter_var($_POST['version_id'] ?? null, FILTER_VALIDATE_INT);
            if ($versionId === false || $versionId === null || $versionId < 1) throw new InvalidArgumentException('Select a valid PCB version.');
            $versionLock = $pdo->prepare('SELECT id FROM pcb_versions WHERE id = :id FOR UPDATE');
            $versionLock->execute(['id' => $versionId]);
            if (!$versionLock->fetch()) throw new InvalidArgumentException('PCB version not found.');
            $revisionQuery = $pdo->prepare('SELECT COALESCE(MAX(revision_number), 0) + 1 FROM bom_revisions WHERE pcb_version_id = :id');
            $revisionQuery->execute(['id' => $versionId]);
            $revisionNumber = (int) $revisionQuery->fetchColumn();
            $effectiveDate = trim((string) ($_POST['effective_date'] ?? '')) ?: null;
            if ($effectiveDate !== null) {
                $parsedDate = DateTime::createFromFormat('!Y-m-d', $effectiveDate);
                if (!$parsedDate || $parsedDate->format('Y-m-d') !== $effectiveDate) throw new InvalidArgumentException('Enter a valid effective date.');
            }
            $create = $pdo->prepare("INSERT INTO bom_revisions (pcb_version_id, revision_number, status, effective_date, remarks, is_active, created_by) VALUES (:version, :revision, 'active', :effective, :remarks, TRUE, :user) RETURNING id");
            $create->execute([
                'version' => $versionId,
                'revision' => $revisionNumber,
                'effective' => $effectiveDate,
                'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null,
                'user' => $userId,
            ]);
            $revisionId = (int) $create->fetchColumn();
            $copySource = $pdo->prepare("SELECT id FROM bom_revisions WHERE pcb_version_id = :version AND status='active' AND is_active=TRUE ORDER BY revision_number DESC LIMIT 1");
            $copySource->execute(['version' => $versionId]);
            $sourceId = $copySource->fetchColumn();
            if ($sourceId !== false) {
                $copy = $pdo->prepare('INSERT INTO bom_items (bom_revision_id, component_id, component_part_number, required_quantity, remarks) SELECT :new_id, component_id, component_part_number, required_quantity, remarks FROM bom_items WHERE bom_revision_id = :source_id');
                $copy->execute(['new_id' => $revisionId, 'source_id' => $sourceId]);
            }
            store_private_document($pdo, $_FILES['document'] ?? [], 'bom_revision', $revisionId, $userId);
            log_activity($pdo, $userId, 'bom_revision_created', 'BOM', 'Created active BOM revision ' . $revisionNumber . ' for PCB version ' . $versionId . '.');
            $pdo->commit();
            set_flash('success', $sourceId === false ? 'Active BOM revision created.' : 'Active revision created from the latest BOM.');
            redirect('bom/index.php?version=' . $versionId . '&revision=' . $revisionId);
        }

        $revisionId = filter_var($_POST['revision_id'] ?? null, FILTER_VALIDATE_INT);
        if ($revisionId === false || $revisionId === null || $revisionId < 1) throw new InvalidArgumentException('Select a valid BOM revision.');
        $revisionLock = $pdo->prepare('SELECT id, pcb_version_id, revision_number FROM bom_revisions WHERE id = :id FOR UPDATE');
        $revisionLock->execute(['id' => $revisionId]);
        $revision = $revisionLock->fetch();
        if (!$revision) throw new InvalidArgumentException('BOM revision not found.');

        if ($action === 'add_item' || $action === 'update_item') {

            $componentId = filter_var($_POST['component_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = trim((string) ($_POST['required_quantity'] ?? ''));
            if ($componentId === false || $componentId === null || $componentId < 1 || !bom_positive_number($quantity)) {
                throw new InvalidArgumentException('Choose a component and enter a positive quantity per PCB.');
            }
            $componentQuery = $pdo->prepare('SELECT manufacturer_part_number AS part_number FROM components WHERE id = :id AND is_active = TRUE');
            $componentQuery->execute(['id' => $componentId]);
            $component = $componentQuery->fetch();
            if (!$component) throw new InvalidArgumentException('Select an active component.');

            $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
            if ($action === 'add_item' || $itemId === false || $itemId === null || $itemId < 1) {
                $item = $pdo->prepare('INSERT INTO bom_items (bom_revision_id, component_id, component_part_number, required_quantity, remarks) VALUES (:revision, :component, :part, :quantity, :remarks)');
                $item->execute(['revision' => $revisionId, 'component' => $componentId, 'part' => $component['part_number'], 'quantity' => $quantity, 'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null]);
                $event = 'bom_item_added';
            } else {
                $item = $pdo->prepare('UPDATE bom_items SET component_id = :component, component_part_number = :part, required_quantity = :quantity, remarks = :remarks WHERE id = :item AND bom_revision_id = :revision');
                $item->execute(['component' => $componentId, 'part' => $component['part_number'], 'quantity' => $quantity, 'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null, 'item' => $itemId, 'revision' => $revisionId]);
                if ($item->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT 1 FROM bom_items WHERE id = :item AND bom_revision_id = :revision');
                    $exists->execute(['item' => $itemId, 'revision' => $revisionId]);
                    if (!$exists->fetchColumn()) throw new InvalidArgumentException('BOM item not found.');
                }
                $event = 'bom_item_modified';
            }
            log_activity($pdo, $userId, $event, 'BOM', ucfirst(str_replace('_', ' ', $event)) . ' in revision ' . $revision['revision_number'] . '.');
            $pdo->commit();
            set_flash('success', $event === 'bom_item_added' ? 'BOM item added.' : 'BOM item updated.');
            redirect('bom/index.php?version=' . (int) $revision['pcb_version_id'] . '&revision=' . $revisionId);
        }

        if ($action === 'remove_item') {

            $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
            $delete = $pdo->prepare('DELETE FROM bom_items WHERE id = :item AND bom_revision_id = :revision');
            $delete->execute(['item' => $itemId, 'revision' => $revisionId]);
            if ($delete->rowCount() !== 1) throw new InvalidArgumentException('BOM item not found.');
            log_activity($pdo, $userId, 'bom_item_removed', 'BOM', 'Removed item from active revision ' . $revision['revision_number'] . '.');
            $pdo->commit();
            set_flash('success', 'Item removed from the active revision.');
            redirect('bom/index.php?version=' . (int) $revision['pcb_version_id'] . '&revision=' . $revisionId);
        }

        if ($action === 'publish') {
            throw new InvalidArgumentException('BOM publishing is not used; the revision is already available.');
        }
        throw new InvalidArgumentException('Unknown BOM action.');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getCode() === '23505' ? 'This component already appears in the revision.' : 'The BOM change could not be saved.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The BOM change could not be saved.';
    }
}

$versionId = filter_var($_GET['version'] ?? null, FILTER_VALIDATE_INT);
$version = null;
$revisions = [];
$revisionId = filter_var($_GET['revision'] ?? null, FILTER_VALIDATE_INT);
$revision = null;
$items = [];
$importLines = [];
if ($versionId !== false && $versionId !== null && $versionId > 0) {
    $query = $pdo->prepare('SELECT v.id, v.version_number, m.name AS model_name, m.model_code FROM pcb_versions v JOIN pcb_models m ON m.id = v.model_id WHERE v.id = :id');
    $query->execute(['id' => $versionId]);
    $version = $query->fetch();
    if ($version) {
        $query = $pdo->prepare('SELECT id, revision_number, effective_date, remarks, created_at, published_at FROM bom_revisions WHERE pcb_version_id = :id ORDER BY revision_number DESC');
        $query->execute(['id' => $versionId]);
        $revisions = $query->fetchAll();
    }
}
if ($revisionId !== false && $revisionId !== null && $revisionId > 0) {
    $query = $pdo->prepare('SELECT r.*, v.version_number, m.name AS model_name, m.model_code FROM bom_revisions r JOIN pcb_versions v ON v.id = r.pcb_version_id JOIN pcb_models m ON m.id = v.model_id WHERE r.id = :id');
    $query->execute(['id' => $revisionId]);
    $revision = $query->fetch();
    if ($revision) {
        $versionId = (int) $revision['pcb_version_id'];
        $query = $pdo->prepare('SELECT i.*, c.component_code, c.name AS component_name FROM bom_items i JOIN components c ON c.id = i.component_id WHERE i.bom_revision_id = :id ORDER BY c.name');
        $query->execute(['id' => $revisionId]);
        $items = $query->fetchAll();
        $query = $pdo->prepare('SELECT * FROM bom_import_lines WHERE bom_revision_id = :id ORDER BY source_sheet, source_row');
        $query->execute(['id' => $revisionId]);
        $importLines = $query->fetchAll();
    }
}
$components = $pdo->query('SELECT id, component_code, name, manufacturer_part_number AS part_number FROM components WHERE is_active = TRUE ORDER BY name')->fetchAll();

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
$totalVersions = (int) $count->fetchColumn();
$list = $pdo->prepare('SELECT v.id, v.version_number, m.name AS model_name, m.model_code FROM pcb_versions v JOIN pcb_models m ON m.id = v.model_id' . $where . ' ORDER BY m.name, v.version_number LIMIT :limit OFFSET :offset');
$list->execute($filterParams + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage]);
$versions = $list->fetchAll();
render_layout_start('Bill of Materials', 'bom');
?>
<div class="page-heading"><div><h1>Bill of Materials</h1><p>Version-specific BOM revisions. Active BOM history is retained.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($revision): ?>
    <div class="d-flex justify-content-between align-items-center mb-3"><a class="btn btn-outline-secondary" href="?version=<?= e($versionId) ?>"><i class="bi bi-arrow-left me-1"></i>Version BOMs</a><div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="import.php"><i class="bi bi-upload me-1"></i>Import BOM</a><a class="btn btn-outline-secondary" href="export.php?id=<?= e($revisionId) ?>"><i class="bi bi-download me-1"></i>Export CSV</a><button class="btn btn-outline-secondary" type="button" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button></div></div>
    <section class="panel p-4 mb-4"><div class="d-flex flex-wrap justify-content-between gap-3"><div><h2 class="section-title mt-0"><?= e($revision['model_name']) ?> · <?= e($revision['version_number']) ?> · Rev <?= e($revision['revision_number']) ?></h2><p><?= e($revision['remarks']) ?></p></div></div><div class="small text-secondary">Effective date: <?= e($revision['effective_date']) ?> · Created <?= e($revision['created_at']) ?></div><div class="mt-3"><span class="small text-secondary">Revision documents</span><?php render_document_list($pdo, 'bom_revision', (int) $revisionId); ?></div></section>
    <?php if ($isAdmin): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Add BOM item</h2><form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="add_item"><input type="hidden" name="revision_id" value="<?= e($revisionId) ?>"><div class="col-md-4"><label class="form-label">Component</label><select class="form-select" name="component_id" required><option value="">Select component</option><?php foreach ($components as $component): ?><option value="<?= e($component['id']) ?>"><?= e($component['component_code']) ?> · <?= e($component['name']) ?><?= $component['part_number'] ? ' · ' . e($component['part_number']) : '' ?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Required quantity</label><input class="form-control" name="required_quantity" type="number" step="0.0001" min="0.0001" required></div><div class="col-md-3"><label class="form-label">Remarks</label><input class="form-control" name="remarks"></div><div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary" type="submit">Add</button></div></form></section><?php endif; ?>
    <section class="panel mb-4"><div class="table-wrap"><table class="table"><thead><tr><th>Component ID</th><th>Component</th><th>Part number</th><th>Required quantity</th><th>Remarks</th><?php if ($isAdmin): ?><th>Actions</th><?php endif; ?></tr></thead><tbody><?php foreach ($items as $item): ?><tr><td><?= e($item['component_code']) ?></td><td><?= e($item['component_name']) ?></td><td><?= e($item['component_part_number']) ?></td><td><?= e($item['required_quantity']) ?></td><td><?= e($item['remarks']) ?></td><?php if ($isAdmin): ?><td><details><summary>Edit</summary><form method="post" class="d-grid gap-2 pt-2" style="min-width:220px"><?= csrf_field() ?><input type="hidden" name="action" value="update_item"><input type="hidden" name="revision_id" value="<?= e($revisionId) ?>"><input type="hidden" name="item_id" value="<?= e($item['id']) ?>"><select class="form-select" name="component_id" required><?php foreach ($components as $component): ?><option value="<?= e($component['id']) ?>" <?= (int) $component['id'] === (int) $item['component_id'] ? 'selected' : '' ?>><?= e($component['component_code']) ?> · <?= e($component['name']) ?></option><?php endforeach; ?></select><input class="form-control" name="required_quantity" type="number" min="0.0001" step="0.0001" value="<?= e($item['required_quantity']) ?>" required><input class="form-control" name="remarks" value="<?= e($item['remarks']) ?>"><button class="btn btn-sm btn-primary" type="submit">Save item</button></form><form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="action" value="remove_item"><input type="hidden" name="revision_id" value="<?= e($revisionId) ?>"><input type="hidden" name="item_id" value="<?= e($item['id']) ?>"><button class="btn btn-sm btn-outline-danger" type="submit">Remove item</button></form></details></td><?php endif; ?></tr><?php endforeach; ?><?php if ($items === []): ?><tr><td colspan="7" class="text-secondary p-3">No BOM items in this revision.</td></tr><?php endif; ?></tbody></table></div></section>
    <?php if ($importLines !== []): ?><section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Imported BOM structure</h2><div class="table-wrap"><table class="table"><thead><tr><th>Sheet</th><th>#</th><th>Reference</th><th>Qty</th><th>Description</th><th>Manufacturer</th><th>Manufacturer Part Number</th><th>Value1</th><th>Footprint</th><th>Assembly</th></tr></thead><tbody><?php foreach($importLines as $line): ?><tr><td><?=e($line['source_sheet'])?></td><td><?=e($line['line_number'])?></td><td><?=e($line['reference_value'])?></td><td><?=e($line['qty'])?></td><td><?=e($line['description'])?></td><td><?=e($line['manufacturer'])?></td><td><?=e($line['manufacturer_part_number'])?></td><td><?=e($line['value1'])?></td><td><?=e($line['footprint'])?></td><td><?=e($line['assembly'])?><?php if(!empty($line['assembly_correction_required'])): ?> <span class="badge text-bg-warning">Correction required</span><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>

<?php elseif ($version): ?>
    <a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/pcb_versions/index.php"><i class="bi bi-arrow-left me-1"></i>PCB models</a><section class="panel p-4 mb-4"><div class="d-flex justify-content-between gap-3"><div><h2 class="section-title mt-0"><?= e($version['model_name']) ?> · <?= e($version['version_number']) ?></h2><p>Independent BOM history for this PCB version.</p></div><?php if ($isAdmin): ?><form method="post" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="action" value="new_revision"><input type="hidden" name="version_id" value="<?= e($versionId) ?>"><div><label class="form-label">Effective date</label><input class="form-control" type="date" name="effective_date"></div><div><label class="form-label">Revision remarks</label><input class="form-control" name="remarks"></div><div><label class="form-label">Revision document</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><button class="btn btn-primary" type="submit">Start new revision</button></form><?php endif; ?></div></section>
    <section class="panel"><div class="table-wrap"><table class="table"><thead><tr><th>Revision</th><th>Effective date</th><th>Created</th><th>Saved</th><th></th></tr></thead><tbody><?php foreach ($revisions as $item): ?><tr><td>Rev <?= e($item['revision_number']) ?></td><td><?= e($item['effective_date']) ?></td><td><?= e($item['created_at']) ?></td><td><?= e($item['published_at']) ?></td><td><a class="btn btn-sm btn-outline-secondary" href="?version=<?= e($versionId) ?>&revision=<?= e($item['id']) ?>">View BOM</a></td></tr><?php endforeach; ?><?php if ($revisions === []): ?><tr><td colspan="6" class="text-secondary p-3">No BOM revisions created for this version.</td></tr><?php endif; ?></tbody></table></div></section>
<?php else: ?>
    <section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search PCB model or version"></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i> Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>PCB model</th><th>Version</th><th>BOM revisions</th></tr></thead><tbody><?php foreach ($versions as $item): ?><tr><td><?= e($item['model_name']) ?></td><td><?= e($item['version_number']) ?></td><td><a class="btn btn-sm btn-outline-secondary" href="?version=<?= e($item['id']) ?>">View BOM</a></td></tr><?php endforeach; ?><?php if ($versions === []): ?><tr><td colspan="4" class="text-secondary p-3">No PCB versions match.</td></tr><?php endif; ?></tbody></table></div><?php if ($totalVersions > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page - 1) * $perPage + 1) ?>–<?= e(min($page * $perPage, $totalVersions)) ?> of <?= e($totalVersions) ?></span><span class="d-flex gap-2"><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page * $perPage < $totalVersions): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&page=<?= $page + 1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php endif; ?>
<?php render_layout_end(); ?>
