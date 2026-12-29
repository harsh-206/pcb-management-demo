<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();
$isAdmin = true; // Employees share full operational permissions with Admin.
$userId = (int) current_user()['id'];
$error = '';

function component_snapshot(array $values): string
{
    return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function component_form_values(): array
{
    $reference = trim((string) ($_POST['reference'] ?? ''));
    $qty = trim((string) ($_POST['qty'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $manufacturer = trim((string) ($_POST['manufacturer'] ?? ''));
    $manufacturerPartNumber = trim((string) ($_POST['manufacturer_part_number'] ?? ''));
    $value1 = trim((string) ($_POST['value1'] ?? ''));
    $footprint = trim((string) ($_POST['footprint'] ?? ''));
    $assembly = trim((string) ($_POST['assembly'] ?? ''));

    if (!is_numeric($qty) || (float) $qty <= 0) {
        throw new InvalidArgumentException('Qty must be a positive quantity per one PCB.');
    }
    if (!in_array($assembly, ['Yes', 'No'], true)) {
        throw new InvalidArgumentException('Assembly must be selected as Yes or No.');
    }

    return [
        'reference' => $reference ?: null,
        'qty' => number_format((float) $qty, 4, '.', ''),
        'description' => $description ?: null,
        'manufacturer' => $manufacturer ?: null,
        'manufacturer_part_number' => $manufacturerPartNumber ?: null,
        'value1' => $value1 ?: null,
        'footprint' => $footprint ?: null,
        'assembly' => $assembly,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($action === 'save_component') {
            $values = component_form_values();
            $databaseValues = $values;
            $componentId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if ($componentId === false || $componentId === null || $componentId < 1) {
                if ($values['manufacturer_part_number'] !== null) {
                    $duplicate = $pdo->prepare('SELECT id FROM components WHERE manufacturer_part_number = :mpn LIMIT 1');
                    $duplicate->execute(['mpn' => $values['manufacturer_part_number']]);
                    if ($duplicate->fetchColumn()) throw new InvalidArgumentException('A component with this Manufacturer Part Number already exists. Edit the existing component.');
                }
                $baseCode = $values['manufacturer_part_number'] ?: $values['reference'] ?: 'CMP-' . substr(hash('sha256', json_encode($values)), 0, 12);
                $componentCode = strtoupper(preg_replace('/[^A-Z0-9._-]+/i', '-', $baseCode));
                $componentCode = trim($componentCode, '-');
                if ($componentCode === '') $componentCode = 'CMP-' . substr(hash('sha256', json_encode($values)), 0, 12);
                $codeCheck = $pdo->prepare('SELECT id FROM components WHERE component_code=:code LIMIT 1');
                $codeCheck->execute(['code'=>$componentCode]);
                if ($codeCheck->fetchColumn()) $componentCode .= '-' . substr(hash('sha256', json_encode($values) . microtime()), 0, 6);
                $internalName = $values['description'] ?: ($values['manufacturer_part_number'] ?: ($values['reference'] ?: $componentCode));
                $insert = $pdo->prepare(
                    'INSERT INTO components (component_code,name,manufacturer,manufacturer_part_number,description,reference,qty,value1,footprint,assembly,unit,is_active,created_by)
                     VALUES (:code,:name,:manufacturer,:mpn,:description,:reference,:qty,:value1,:footprint,:assembly,NULL,TRUE,:created_by) RETURNING id'
                );
                $insert->execute(['code'=>$componentCode,'name'=>$internalName,'manufacturer'=>$values['manufacturer'],'mpn'=>$values['manufacturer_part_number'],'description'=>$values['description'],'reference'=>$values['reference'],'qty'=>$values['qty'],'value1'=>$values['value1'],'footprint'=>$values['footprint'],'assembly'=>$values['assembly'],'created_by'=>$userId]);
                $componentId = (int) $insert->fetchColumn();
                $revisionNumber = 1;
                $event = 'component_created';
            } else {
                $lock = $pdo->prepare('SELECT id FROM components WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $componentId]);
                if (!$lock->fetch()) {
                    throw new InvalidArgumentException('Component not found.');
                }
                $revisionNumberQuery = $pdo->prepare('SELECT COALESCE(MAX(revision_number), 0) + 1 FROM component_revisions WHERE component_id = :id');
                $revisionNumberQuery->execute(['id' => $componentId]);
                $revisionNumber = (int) $revisionNumberQuery->fetchColumn();
                $update = $pdo->prepare(
                    'UPDATE components SET name=:name,manufacturer=:manufacturer,manufacturer_part_number=:mpn,description=:description,reference=:reference,qty=:qty,value1=:value1,footprint=:footprint,assembly=:assembly,updated_by=:updated_by,updated_at=CURRENT_TIMESTAMP WHERE id=:id'
                );
                $internalName = $values['description'] ?: ($values['manufacturer_part_number'] ?: ($values['reference'] ?: 'Component'));
                $update->execute(['name'=>$internalName,'manufacturer'=>$values['manufacturer'],'mpn'=>$values['manufacturer_part_number'],'description'=>$values['description'],'reference'=>$values['reference'],'qty'=>$values['qty'],'value1'=>$values['value1'],'footprint'=>$values['footprint'],'assembly'=>$values['assembly'],'updated_by'=>$userId,'id'=>$componentId]);
                $event = 'component_modified';
            }
            $revision = $pdo->prepare(
                'INSERT INTO component_revisions (component_id, revision_number, snapshot, change_reason, changed_by)
                 VALUES (:component_id, :revision_number, CAST(:snapshot AS JSONB), :change_reason, :changed_by)'
            );
            $revision->execute([
                'component_id' => $componentId,
                'revision_number' => $revisionNumber,
                'snapshot' => component_snapshot($values),
                'change_reason' => trim((string) ($_POST['change_reason'] ?? '')) ?: null,
                'changed_by' => $userId,
            ]);
            store_private_document($pdo, $_FILES['document'] ?? [], 'component', $componentId, $userId);
            log_activity($pdo, $userId, $event, 'Components', 'Saved component ' . ($values['manufacturer_part_number'] ?: ($values['reference'] ?: $values['description'] ?: 'component')) . ' revision ' . $revisionNumber . '.');
            $pdo->commit();
            set_flash('success', 'Component saved. Revision history was recorded.');
            redirect('components/index.php?view=' . $componentId);
        }

        $componentId = filter_var($_POST['component_id'] ?? null, FILTER_VALIDATE_INT);
        if ($componentId === false || $componentId === null || $componentId < 1) {
            throw new InvalidArgumentException('Select a valid component.');
        }
        if ($action === 'add_source') {
            $supplierId = filter_var($_POST['supplier_id'] ?? null, FILTER_VALIDATE_INT);
            if ($supplierId === false || $supplierId === null || $supplierId < 1) {
                throw new InvalidArgumentException('Select a supplier.');
            }
            $source = $pdo->prepare(
                'INSERT INTO component_supplier_sources (component_id, supplier_id, manufacturer, approved_make, manufacturer_part_number, is_approved, notes, created_by)
                 VALUES (:component_id, :supplier_id, :manufacturer, :approved_make, :manufacturer_part_number, TRUE, :notes, :created_by)
                 RETURNING id'
            );
            $source->execute([
                'component_id' => $componentId,
                'supplier_id' => $supplierId,
                'manufacturer' => trim((string) ($_POST['source_manufacturer'] ?? '')) ?: null,
                'approved_make' => trim((string) ($_POST['approved_make'] ?? '')) ?: null,
                'manufacturer_part_number' => trim((string) ($_POST['source_mpn'] ?? '')) ?: null,
                'notes' => trim((string) ($_POST['source_notes'] ?? '')) ?: null,
                'created_by' => $userId,
            ]);
            $sourceId = (int) $source->fetchColumn();
            $history = $pdo->prepare('INSERT INTO component_supplier_history (source_id, event_type, detail, changed_by) VALUES (:id, :event, CAST(:detail AS JSONB), :user)');
            $history->execute(['id' => $sourceId, 'event' => 'created', 'detail' => '{"approved":true}', 'user' => $userId]);
            log_activity($pdo, $userId, 'component_supplier_added', 'Components', 'Added alternate supplier source for component ID ' . $componentId . '.');
            $message = 'Alternate supplier source added directly.';
        } elseif ($action === 'toggle_source') {
            throw new InvalidArgumentException('Component source approval workflow has been removed.');
        } else {
            throw new InvalidArgumentException('Unknown component action.');
        }
        $pdo->commit();
        set_flash('success', $message);
        redirect('components/index.php?view=' . $componentId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getCode() === '23505' ? 'That component ID or alternate supplier already exists.' : 'The component change could not be saved.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The component change could not be saved. Check the attachment and entered details.';
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = '';
$criticalFilter = '';
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$conditions = [];
$filterParams = [];
if ($search !== '') {
    $conditions[] = '(reference ILIKE :search_reference OR description ILIKE :search_description OR manufacturer ILIKE :search_manufacturer OR manufacturer_part_number ILIKE :search_mpn)';
    foreach (['search_reference', 'search_description', 'search_manufacturer', 'search_mpn'] as $placeholder) $filterParams[$placeholder] = '%' . $search . '%';
}
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$countQuery = $pdo->prepare('SELECT count(*) FROM components' . $where);
$countQuery->execute($filterParams);
$total = (int) $countQuery->fetchColumn();
$listQuery = $pdo->prepare('SELECT id,reference,qty,description,manufacturer,manufacturer_part_number,value1,footprint,assembly FROM components' . $where . ' ORDER BY manufacturer,manufacturer_part_number,reference LIMIT :limit OFFSET :offset');
$listQuery->execute($filterParams + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage]);
$components = $listQuery->fetchAll();
$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT);
$component = null;
$sources = [];
$sourceHistory = [];
$revisions = [];
if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $detailQuery = $pdo->prepare('SELECT * FROM components WHERE id = :id');
    $detailQuery->execute(['id' => $viewId]);
    $component = $detailQuery->fetch();
    if ($component) {
        $sourceQuery = $pdo->prepare('SELECT s.id, s.is_approved, s.manufacturer, s.approved_make, s.manufacturer_part_number, s.notes, v.name AS supplier_name FROM component_supplier_sources s JOIN suppliers v ON v.id = s.supplier_id WHERE s.component_id = :id ORDER BY v.name');
        $sourceQuery->execute(['id' => $viewId]);
        $sources = $sourceQuery->fetchAll();
        $sourceHistoryQuery = $pdo->prepare('SELECT h.event_type, h.detail, h.created_at, u.name AS changed_by, v.name AS supplier_name FROM component_supplier_history h JOIN component_supplier_sources s ON s.id = h.source_id JOIN suppliers v ON v.id = s.supplier_id JOIN users u ON u.id = h.changed_by WHERE s.component_id = :id ORDER BY h.id DESC');
        $sourceHistoryQuery->execute(['id' => $viewId]);
        $sourceHistory = $sourceHistoryQuery->fetchAll();
        $revisionQuery = $pdo->prepare('SELECT r.revision_number, r.snapshot, r.change_reason, r.created_at, u.name AS changed_by FROM component_revisions r JOIN users u ON u.id = r.changed_by WHERE r.component_id = :id ORDER BY r.revision_number DESC');
        $revisionQuery->execute(['id' => $viewId]);
        $revisions = $revisionQuery->fetchAll();
    }
}
$suppliers = $pdo->query("SELECT id, supplier_code, name FROM suppliers WHERE status = 'active' ORDER BY name")->fetchAll();
render_layout_start('Components & CCL', 'components');
?>
<div class="page-heading"><div><h1>Components &amp; CCL</h1><p>Component master, criticality, certifications, and alternate sources.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($component): ?>
    <div class="d-flex justify-content-between align-items-center mb-3"><a class="btn btn-outline-secondary" href="<?= e(APP_BASE) ?>/components/index.php"><i class="bi bi-arrow-left me-1"></i>All components</a><span class="badge-status <?= $component['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $component['is_active'] ? 'Active' : 'Inactive' ?></span></div>
    <section class="panel p-4 mb-4">
        <h2 class="section-title mt-0">Component details</h2>
        <div class="row g-3 mb-4">
            <div class="col-md-3"><span class="small text-secondary">Reference</span><div><?= e($component['reference']) ?></div></div>
            <div class="col-md-2"><span class="small text-secondary">Qty</span><div><?= e($component['qty']) ?></div></div>
            <div class="col-md-7"><span class="small text-secondary">Description</span><div><?= nl2br(e($component['description'])) ?></div></div>
            <div class="col-md-3"><span class="small text-secondary">Manufacturer</span><div><?= e($component['manufacturer']) ?></div></div>
            <div class="col-md-3"><span class="small text-secondary">Manufacturer Part Number</span><div><?= e($component['manufacturer_part_number']) ?></div></div>
            <div class="col-md-2"><span class="small text-secondary">Value1</span><div><?= e($component['value1']) ?></div></div>
            <div class="col-md-2"><span class="small text-secondary">Footprint</span><div><?= e($component['footprint']) ?></div></div>
            <div class="col-md-2"><span class="small text-secondary">Assembly</span><div><?= e($component['assembly']) ?></div></div>
            <div class="col-12"><span class="small text-secondary">Datasheets and CCL documents</span><?php render_document_list($pdo, 'component', (int) $component['id']); ?></div>
        </div>
        <?php if ($isAdmin): ?>
        <details><summary class="text-success fw-semibold">Edit component</summary>
            <form method="post" enctype="multipart/form-data" class="row g-3 pt-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_component"><input type="hidden" name="id" value="<?= e($component['id']) ?>">
                <?php $formValues = $component; ?>
                <div class="col-md-3"><label class="form-label">Reference</label><input class="form-control" name="reference" value="<?= e($formValues['reference']) ?>"></div>
                <div class="col-md-2"><label class="form-label">Qty</label><input class="form-control" name="qty" type="number" min="0.0001" step="0.0001" value="<?= e($formValues['qty']) ?>" required></div>
                <div class="col-md-7"><label class="form-label">Description</label><input class="form-control" name="description" value="<?= e($formValues['description']) ?>"></div>
                <div class="col-md-3"><label class="form-label">Manufacturer</label><input class="form-control" name="manufacturer" value="<?= e($formValues['manufacturer']) ?>"></div>
                <div class="col-md-3"><label class="form-label">Manufacturer Part Number</label><input class="form-control" name="manufacturer_part_number" value="<?= e($formValues['manufacturer_part_number']) ?>"></div>
                <div class="col-md-2"><label class="form-label">Value1</label><input class="form-control" name="value1" value="<?= e($formValues['value1']) ?>"></div>
                <div class="col-md-2"><label class="form-label">Footprint</label><input class="form-control" name="footprint" value="<?= e($formValues['footprint']) ?>"></div>
                <div class="col-md-2"><label class="form-label">Assembly</label><select class="form-select" name="assembly" required><option value="">Select Assembly</option><option value="Yes" <?= $formValues['assembly']==='Yes'?'selected':'' ?>>Yes</option><option value="No" <?= $formValues['assembly']==='No'?'selected':'' ?>>No</option></select></div>
                <div class="col-12"><button class="btn btn-primary" type="submit">Save component</button></div>
            </form>
        </details>
        <?php endif; ?>
    </section>
    <section class="panel p-4 mb-4">
        <h2 class="section-title mt-0">Alternate suppliers</h2>
        <?php if ($sources === []): ?><p class="text-secondary mb-0">No supplier sources linked.</p><?php else: ?>
            <div class="table-wrap"><table class="table"><thead><tr><th>Supplier</th><th>Manufacturer / make</th><th>MPN</th><th>Approval</th><?php if ($isAdmin): ?><th>Action</th><?php endif; ?></tr></thead><tbody>
            <?php foreach ($sources as $source): ?><tr><td><?= e($source['supplier_name']) ?></td><td><?= e($source['manufacturer']) ?> / <?= e($source['approved_make']) ?></td><td><?= e($source['manufacturer_part_number']) ?></td><td><?= $source['is_approved'] ? 'Approved' : 'Pending approval' ?></td><?php if ($isAdmin): ?><td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_source"><input type="hidden" name="component_id" value="<?= e($component['id']) ?>"><input type="hidden" name="source_id" value="<?= e($source['id']) ?>"><button class="btn btn-sm btn-outline-secondary" type="submit"><?= $source['is_approved'] ? 'Remove approval' : 'Approve source' ?></button></form></td><?php endif; ?></tr><?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
        <?php if ($isAdmin && $suppliers !== []): ?><details class="mt-3"><summary class="text-success fw-semibold">Add alternate supplier</summary><form method="post" class="row g-2 pt-3">
            <?= csrf_field() ?><input type="hidden" name="action" value="add_source"><input type="hidden" name="component_id" value="<?= e($component['id']) ?>">
            <div class="col-md-3"><select class="form-select" name="supplier_id" required><option value="">Supplier</option><?php foreach ($suppliers as $supplier): ?><option value="<?= e($supplier['id']) ?>"><?= e($supplier['supplier_code']) ?> · <?= e($supplier['name']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-2"><input class="form-control" name="source_manufacturer" placeholder="Manufacturer"></div><div class="col-md-2"><input class="form-control" name="approved_make" placeholder="Approved make"></div><div class="col-md-2"><input class="form-control" name="source_mpn" placeholder="MPN"></div><div class="col-md-2"><input class="form-control" name="source_notes" placeholder="Notes"></div><div class="col-md-1"><button class="btn btn-primary" type="submit">Add</button></div>
        </form></details><?php endif; ?>
    </section>
    <section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Supplier source history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Supplier</th><th>Event</th><th>Details</th><th>Changed by</th><th>Date</th></tr></thead><tbody><?php foreach ($sourceHistory as $history): ?><tr><td><?= e($history['supplier_name']) ?></td><td><?= e($history['event_type']) ?></td><td><?= e($history['detail']) ?></td><td><?= e($history['changed_by']) ?></td><td><?= e($history['created_at']) ?></td></tr><?php endforeach; ?><?php if ($sourceHistory === []): ?><tr><td colspan="5" class="text-secondary p-3">No supplier source changes recorded.</td></tr><?php endif; ?></tbody></table></div></section>
    <section class="panel"><h2 class="section-title p-3 border-bottom m-0">Revision history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Revision</th><th>Changed by</th><th>Reason</th><th>Date</th></tr></thead><tbody><?php foreach ($revisions as $revision): ?><tr><td><?= e($revision['revision_number']) ?></td><td><?= e($revision['changed_by']) ?></td><td><?= e($revision['change_reason']) ?></td><td><?= e($revision['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
    <?php if ($isAdmin): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Add component</h2><form method="post" enctype="multipart/form-data" class="row g-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_component">
        <div class="col-md-3"><label class="form-label">Reference</label><input class="form-control" name="reference"></div>
        <div class="col-md-2"><label class="form-label">Qty</label><input class="form-control" name="qty" type="number" min="0.0001" step="0.0001" required></div>
        <div class="col-md-7"><label class="form-label">Description</label><input class="form-control" name="description"></div>
        <div class="col-md-3"><label class="form-label">Manufacturer</label><input class="form-control" name="manufacturer"></div>
        <div class="col-md-3"><label class="form-label">Manufacturer Part Number</label><input class="form-control" name="manufacturer_part_number"></div>
        <div class="col-md-2"><label class="form-label">Value1</label><input class="form-control" name="value1"></div>
        <div class="col-md-2"><label class="form-label">Footprint</label><input class="form-control" name="footprint"></div>
        <div class="col-md-2"><label class="form-label">Assembly</label><select class="form-select" name="assembly" required><option value="">Select Assembly</option><option value="Yes">Yes</option><option value="No">No</option></select></div>
        <div class="col-12"><button class="btn btn-primary" type="submit">Create component</button></div>
    </form></section><?php endif; ?>
    <section class="panel">
        <form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-10"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search Reference, Description, Manufacturer or Manufacturer Part Number"></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i> Search</button></div></form>
        <?php if ($components === []): ?><div class="empty-state"><span class="empty-state-icon"><i class="bi bi-cpu"></i></span><div><strong>No components found</strong><span>Add actual component records when available.</span></div></div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Reference</th><th>Qty</th><th>Description</th><th>Manufacturer</th><th>Manufacturer Part Number</th><th>Value1</th><th>Footprint</th><th>Assembly</th></tr></thead><tbody><?php foreach ($components as $row): ?><tr><td><a class="text-success fw-semibold" href="<?= e(APP_BASE) ?>/components/index.php?view=<?= e($row['id']) ?>"><?= e($row['reference']) ?></a></td><td><?= e($row['qty']) ?></td><td><?= e($row['description']) ?></td><td><?= e($row['manufacturer']) ?></td><td><?= e($row['manufacturer_part_number']) ?></td><td><?= e($row['value1']) ?></td><td><?= e($row['footprint']) ?></td><td><?= e($row['assembly']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        <?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3" aria-label="Component pages"><span><?= e(($page - 1) * $perPage + 1) ?>–<?= e(min($page * $perPage, $total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&critical=<?= rawurlencode($criticalFilter) ?>&page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page * $perPage < $total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&critical=<?= rawurlencode($criticalFilter) ?>&page=<?= $page + 1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?>
    </section>
<?php endif; ?>
<?php render_layout_end(); ?>
