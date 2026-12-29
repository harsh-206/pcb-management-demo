<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();

$requestedTab = (string) ($_GET['tab'] ?? 'pcb');
if ($requestedTab === 'pcb') {
    require __DIR__ . '/finished_pcbs.php';
    exit;
}

$isAdmin = true; // Employees share full operational permissions with Admin.
$error = '';
$tab = 'batches';
$isAdmin = true;
$locations = [];
$batchId = filter_var($_GET['batch'] ?? null, FILTER_VALIDATE_INT);
$batch = null;
$movements = [];
if ($batchId !== false && $batchId !== null && $batchId > 0) {
    $query = $pdo->prepare("SELECT b.*, c.component_code, c.name AS component_name, s.name AS supplier_name, i.reference_number,
        'Unassigned'::text AS location_code,
        ''::text AS location_name, v.version_number, m.name AS model_name
        FROM inventory_batches b JOIN components c ON c.id=b.component_id JOIN suppliers s ON s.id=b.supplier_id JOIN material_inward i ON i.id=b.inward_id
        LEFT JOIN pcb_versions v ON v.id=b.pcb_version_id LEFT JOIN pcb_models m ON m.id=v.model_id WHERE b.id=:id");
    $query->execute(['id' => $batchId]);
    $batch = $query->fetch();
    if ($batch) {
        $query = $pdo->prepare("SELECT sm.*, u.name AS performed_by_name, a.name AS approved_by_name, NULL::text AS from_location, NULL::text AS to_location FROM stock_movements sm JOIN users u ON u.id = sm.performed_by LEFT JOIN users a ON a.id = sm.approved_by WHERE sm.batch_id = :id ORDER BY sm.created_at DESC, sm.id DESC");
        $query->execute(['id' => $batchId]);
        $movements = $query->fetchAll();
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$locationFilter = null;
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 30;
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(c.component_code ILIKE :code OR c.name ILIKE :name OR c.reference ILIKE :component_reference OR c.description ILIKE :description OR c.manufacturer ILIKE :manufacturer OR c.manufacturer_part_number ILIKE :mpn OR c.value1 ILIKE :value1 OR c.footprint ILIKE :footprint OR c.assembly ILIKE :assembly OR b.lot_number ILIKE :lot OR s.name ILIKE :supplier OR i.reference_number ILIKE :reference)';
    foreach (['code', 'name', 'component_reference', 'description', 'manufacturer', 'mpn', 'value1', 'footprint', 'assembly', 'lot', 'supplier', 'reference'] as $key) $params[$key] = '%' . $search . '%';
}
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$joins = ' FROM components c LEFT JOIN inventory_batches b ON b.component_id=c.id LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN material_inward i ON i.id=b.inward_id';
$count = $pdo->prepare('SELECT count(DISTINCT c.id)' . $joins . $where);
$count->execute($params);
$total = (int) $count->fetchColumn();
$list = $pdo->prepare("SELECT DISTINCT ON (c.id) b.id, b.lot_number, b.received_date, b.quantity_accepted, b.available_quantity, b.reserved_quantity, b.issued_quantity, b.rejected_quantity, b.unit, c.component_code, c.name AS component_name, c.reference AS component_reference, c.qty, c.description AS component_description, c.manufacturer, c.manufacturer_part_number, c.value1, c.footprint, c.assembly, s.name AS supplier_name, i.reference_number,
    'Unassigned'::text AS location_code,
    ''::text AS location_name" . $joins . $where . ' ORDER BY c.id,b.received_date,b.id LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $list->bindValue(':' . $key, $value);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT);
$list->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$list->execute();
$batches = $list->fetchAll();
$summary = $pdo->query('SELECT count(*) AS batch_count, count(DISTINCT component_id) FILTER (WHERE available_quantity > 0) AS stocked_components, count(*) FILTER (WHERE reserved_quantity > 0) AS reserved_batches FROM inventory_batches')->fetch();
$componentTotals = $pdo->query('SELECT id,component_code,name FROM components WHERE is_active=TRUE ORDER BY name,component_code')->fetchAll();
foreach ($componentTotals as &$componentTotal) $componentTotal['available_quantity'] = component_available_quantity($pdo, (int) $componentTotal['id']);
unset($componentTotal);
render_layout_start('Inventory', 'inventory');
?>
<div class="page-heading"><div><h1>INVENTORY</h1><p>PCB stock and component stock are maintained separately.</p></div><div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="?tab=pcb">PCB Inventory</a><a class="btn btn-primary" href="?tab=components">Component Inventory</a></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($batch): ?><a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/inventory/index.php?tab=components"><i class="bi bi-arrow-left me-1"></i>All batches</a><section class="panel p-4 mb-4"><h2 class="section-title mt-0"><?= e($batch['component_code']) ?> · <?= e($batch['component_name']) ?></h2><div class="row g-3"><div class="col-md-3"><span class="small text-secondary">Batch / lot</span><div><?= e($batch['lot_number']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Supplier</span><div><?= e($batch['supplier_name']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Inward reference</span><div><?= e($batch['reference_number']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Received date</span><div><?= e($batch['received_date']) ?></div></div><div class="col-md-3"><span class="small text-secondary">PCB compatibility</span><div><?= e($batch['model_name']) ?> <?= e($batch['version_number']) ?><?= $batch['pcb_version_id'] === null ? 'General' : '' ?></div></div><div class="col-md-3"><span class="small text-secondary">Accepted</span><div><?= e($batch['quantity_accepted']) ?> <?= e($batch['unit']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Available / reserved / issued / rejected</span><div><?= e($batch['available_quantity']) ?> / <?= e($batch['reserved_quantity']) ?> / <?= e($batch['issued_quantity']) ?> / <?= e($batch['rejected_quantity']) ?></div></div></div></section><section class="panel"><h2 class="section-title p-3 border-bottom m-0">Stock movement history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Date</th><th>Movement</th><th>Quantity</th><th>Reference</th><th>Reason</th><th>Performed / approved by</th></tr></thead><tbody><?php foreach ($movements as $movement): ?><tr><td><?= e($movement['created_at']) ?></td><td><?= e($movement['movement_type']) ?></td><td><?= e($movement['quantity']) ?></td><td><?= e($movement['reference_type']) ?> #<?= e($movement['reference_id']) ?></td><td><?= e($movement['reason']) ?></td><td><?= e($movement['performed_by_name']) ?> / <?= e($movement['approved_by_name']) ?></td></tr><?php endforeach; ?><?php if ($movements === []): ?><tr><td colspan="7" class="text-secondary p-3">No movements recorded.</td></tr><?php endif; ?></tbody></table></div></section>
<?php elseif ($tab === 'locations'): ?>
    <?php if ($isAdmin): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Configure storage location</h2><form method="post" class="row g-3"><?= csrf_field() ?><div class="col-md-3"><label class="form-label">Location code</label><input class="form-control" name="location_code" maxlength="64" required></div><div class="col-md-4"><label class="form-label">Name</label><input class="form-control" name="name" maxlength="150" required></div><div class="col-md-4"><label class="form-label">Description</label><input class="form-control" name="description"></div><div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary" type="submit">Add</button></div></form></section><?php endif; ?>
    <section class="panel"><div class="table-wrap"><table class="table"><thead><tr><th>Code</th><th>Name</th><th>Description</th><th>Status</th><?php if ($isAdmin): ?><th>Edit</th><?php endif; ?></tr></thead><tbody><?php foreach ($locations as $location): ?><tr><td><?= e($location['location_code']) ?></td><td><?= e($location['name']) ?></td><td><?= e($location['description']) ?></td><td><?= $location['is_active'] ? 'Active' : 'Inactive' ?></td><?php if ($isAdmin): ?><td><details><summary>Edit</summary><form method="post" class="d-grid gap-2 pt-2" style="min-width:220px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e($location['id']) ?>"><input class="form-control" name="location_code" value="<?= e($location['location_code']) ?>" maxlength="64" required><input class="form-control" name="name" value="<?= e($location['name']) ?>" maxlength="150" required><input class="form-control" name="description" value="<?= e($location['description']) ?>"><label><input type="checkbox" name="is_active" <?= $location['is_active'] ? 'checked' : '' ?>> Active</label><button class="btn btn-sm btn-primary" type="submit">Save location</button></form></details></td><?php endif; ?></tr><?php endforeach; ?><?php if ($locations === []): ?><tr><td colspan="5" class="text-secondary p-3">No storage locations configured. No rack or shelf names are prefilled.</td></tr><?php endif; ?></tbody></table></div></section>
<?php else: ?>
    <section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Available stock by component</h2><div class="table-wrap"><table class="table"><thead><tr><th>Component</th><th>Available stock</th></tr></thead><tbody><?php foreach ($componentTotals as $componentTotal): ?><tr><td><?= e($componentTotal['component_code']) ?> · <?= e($componentTotal['name']) ?></td><td><strong><?= e(number_format((float)$componentTotal['available_quantity'],4,'.','')) ?></strong></td></tr><?php endforeach; ?><?php if ($componentTotals === []): ?><tr><td colspan="2" class="text-secondary p-3">No components configured.</td></tr><?php endif; ?></tbody></table></div></section>
    <div class="metric-grid mb-4"><article class="panel metric-card"><span class="metric-icon"><i class="bi bi-box-seam"></i></span><div class="metric-label">Batch records</div><div class="metric-number"><?= e($summary['batch_count']) ?></div><div class="metric-foot">Approved inward batches only</div></article><article class="panel metric-card"><span class="metric-icon"><i class="bi bi-boxes"></i></span><div class="metric-label">Components with usable stock</div><div class="metric-number"><?= e($summary['stocked_components']) ?></div><div class="metric-foot">Available balances are listed by unit below</div></article><article class="panel metric-card"><span class="metric-icon"><i class="bi bi-lock"></i></span><div class="metric-label">Batches with reservations</div><div class="metric-number"><?= e($summary['reserved_batches']) ?></div><div class="metric-foot">Reserved quantity is excluded from available stock</div></article></div>
    <section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><input type="hidden" name="tab" value="components"><div class="col-md-8"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search reference, description, manufacturer, MPN, batch, supplier or inward ref"></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Reference</th><th>Qty</th><th>Description</th><th>Manufacturer</th><th>Manufacturer Part Number</th><th>Value1</th><th>Footprint</th><th>Assembly</th></tr></thead><tbody><?php foreach ($batches as $row): ?><tr><td><a class="text-success fw-semibold" href="?batch=<?= e($row['id']) ?>"><?= e($row['component_reference']) ?></a></td><td><?= e($row['qty']) ?></td><td><?= e($row['component_description']) ?></td><td><?= e($row['manufacturer']) ?></td><td><?= e($row['manufacturer_part_number']) ?></td><td><?= e($row['value1']) ?></td><td><?= e($row['footprint']) ?></td><td><?= e($row['assembly']) ?></td></tr><?php endforeach; ?><?php if ($batches === []): ?><tr><td colspan="8" class="text-secondary p-3">No component stock available. <a href="<?= e(APP_BASE) ?>/material_inward/index.php">Record component inward</a>.</td></tr><?php endif; ?></tbody></table></div><?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page-1)*$perPage+1) ?>–<?= e(min($page*$perPage,$total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page>1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&location_id=<?= (int) $locationFilter ?>&page=<?= $page-1 ?>">Previous</a><?php endif; ?><?php if ($page*$perPage<$total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&location_id=<?= (int) $locationFilter ?>&page=<?= $page+1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php endif; ?>
<?php render_layout_end(); ?>
