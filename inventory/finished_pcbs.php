<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_once dirname(__DIR__) . '/includes/traceability.php';
require_login();
if (basename((string) ($_SERVER['PHP_SELF'] ?? '')) === 'finished_pcbs.php') {
    redirect('inventory/index.php?tab=pcb');
}

function finished_bom_xlsx_text(SimpleXMLElement $cell, array $shared): string
{
    $value = (string) ($cell->v ?? '');
    if (isset($cell['t']) && (string) $cell['t'] === 'inlineStr') {
        return trim((string) $cell->is->t);
    }
    if (isset($cell['t']) && (string) $cell['t'] === 's') {
        $index = (int) $value;
        return trim((string) ($shared[$index] ?? ''));
    }
    return trim($value);
}

function finished_bom_xlsx_column(string $reference): int
{
    preg_match('/([A-Z]+)/', strtoupper($reference), $matches);
    $column = 0;
    foreach (str_split($matches[1] ?? '') as $letter) {
        $column = $column * 26 + ord($letter) - 64;
    }
    return $column - 1;
}

function finished_bom_workbook_rows(): array
{
    $path = dirname(__DIR__) . '/30.06.26_bom_CM4_HAT-V1.4.xlsx';
    if (!is_file($path) || !class_exists(ZipArchive::class)) return [];
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return [];
    $shared = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        $sharedDocument = simplexml_load_string($sharedXml);
        if ($sharedDocument) foreach ($sharedDocument->si as $item) {
            $text = '';
            foreach ($item->xpath('.//text()') as $part) $text .= (string) $part;
            $shared[] = $text;
        }
    }
    $workbook = simplexml_load_string($zip->getFromName('xl/workbook.xml'));
    $relationships = simplexml_load_string($zip->getFromName('xl/_rels/workbook.xml.rels'));
    $targets = [];
    if ($relationships) foreach ($relationships->Relationship as $relationship) $targets[(string) $relationship['Id']] = (string) $relationship['Target'];
    $result = [];
    if ($workbook) foreach ($workbook->sheets->sheet as $sheet) {
        $name = (string) $sheet['name'];
        if (!in_array($name, ['CM4_HAT-V1.4', 'DNP'], true)) continue;
        $rid = (string) $sheet->attributes('r', true)->id;
        $target = ltrim($targets[$rid] ?? '', '/');
        $entry = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        $xml = $zip->getFromName($entry);
        if ($xml === false) continue;
        $document = simplexml_load_string($xml);
        $headerRow = null;
        $rows = [];
        if ($document) foreach ($document->sheetData->row as $row) {
            $values = [];
            foreach ($row->c as $cell) {
                $values[finished_bom_xlsx_column((string) $cell['r'])] = finished_bom_xlsx_text($cell, $shared);
            }
            ksort($values);
            $rows[] = $values;
        }
        foreach ($rows as $index => $row) {
            $normalized = array_map(fn($value) => strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $value)), $row);
            if (in_array('', $normalized, true) && in_array('reference', $normalized, true) && in_array('qty', $normalized, true)) {
                $headerRow = $index;
                break;
            }
        }
        if ($headerRow === null) continue;
        $headers = $rows[$headerRow];
        $columns = [];
        foreach ($headers as $index => $header) $columns[strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $header))] = $index;
        for ($index = $headerRow + 1; $index < count($rows); $index++) {
            $row = $rows[$index];
            $number = trim((string) ($row[$columns['']] ?? ''));
            if ($number === '' && array_key_exists('no', $columns)) $number = trim((string) ($row[$columns['no']] ?? ''));
            if ($number === '' && array_filter($row) === []) continue;
            $get = fn(string $key) => trim((string) ($row[$columns[$key] ?? -1] ?? ''));
            $result[$name][] = [
                'line_number' => $number,
                'reference_value' => $get('reference'),
                'qty' => $get('qty'),
                'description' => $get('description'),
                'manufacturer' => $get('manufacturer'),
                'manufacturerpartnumber' => $get('manufacturerpartnumber'),
                'value1' => $get('value1'),
                'footprint' => $get('footprint'),
                'assembly' => $get('assembly'),
            ];
        }
    }
    $zip->close();
    return $result;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_version_qc') {
    require_valid_csrf();
    $versionIdPost = filter_var($_POST['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
    if ($versionIdPost === false || $versionIdPost === null || $versionIdPost < 1) {
        set_flash('danger', 'Select a valid PCB model/version for QC upload.');
        redirect('inventory/index.php?tab=pcb');
    }
    try {
        $stored = qc_save_version_document($pdo, (int) $versionIdPost, $_FILES['qc_file'] ?? [], (int) current_user()['id']);
        set_flash('success', 'QC document uploaded and linked automatically: ' . $stored['original_name']);
    } catch (InvalidArgumentException $exception) {
        set_flash('danger', $exception->getMessage());
    } catch (Throwable $exception) {
        error_log(sprintf('[PCB Inventory QC Upload] %s version=%d: %s', $exception::class, (int) $versionIdPost, $exception->getMessage()));
        set_flash('danger', 'The QC document could not be uploaded. Existing document was preserved.');
    }
    redirect('inventory/index.php?tab=pcb');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_batch_qc') {
    require_valid_csrf();
    $batchIdPost = filter_var($_POST['finished_pcb_batch_id'] ?? null, FILTER_VALIDATE_INT);
    if ($batchIdPost === false || $batchIdPost === null || $batchIdPost < 1) {
        set_flash('danger', 'Select a valid PCB batch for QC upload.');
        redirect('inventory/index.php?tab=pcb');
    }
    try {
        $stored = qc_save_batch_document($pdo, (int) $batchIdPost, $_FILES['qc_file'] ?? [], (int) current_user()['id']);
        set_flash('success', 'QC document uploaded and linked automatically: ' . $stored['original_name']);
    } catch (InvalidArgumentException $exception) {
        set_flash('danger', $exception->getMessage());
    } catch (Throwable $exception) {
        error_log(sprintf('[PCB Inventory QC Upload] %s batch=%d: %s', $exception::class, (int) $batchIdPost, $exception->getMessage()));
        set_flash('danger', 'The QC document could not be uploaded. Existing document was preserved.');
    }
    redirect('inventory/index.php?tab=pcb');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_bom_qc') {
    require_valid_csrf();
    $lineId = (int) ($_POST['bom_import_line_id'] ?? 0);
    $check = $pdo->prepare('SELECT l.*,r.pcb_version_id,r.id AS bom_revision_id,v.model_id FROM bom_import_lines l JOIN bom_revisions r ON r.id=l.bom_revision_id JOIN pcb_versions v ON v.id=r.pcb_version_id WHERE l.id=:id');
    $check->execute(['id' => $lineId]);
    $lineRecord = $check->fetch();
    if (!$lineRecord) {
        set_flash('error', 'The selected BOM component could not be found.');
        redirect('inventory/index.php?tab=pcb');
    }
    $files = $_FILES['qc_documents'] ?? [];
    $names = is_array($files['name'] ?? null) ? $files['name'] : (($files['name'] ?? '') !== '' ? [$files['name']] : []);
    if (!$names) {
        set_flash('error', 'Choose one or more QC documents.');
        redirect('inventory/finished_pcbs.php');
    }
    $uploaded = 0;
    foreach ($names as $index => $name) {
        $file = [
            'name' => $name,
            'type' => is_array($files['type'] ?? null) ? ($files['type'][$index] ?? '') : ($files['type'] ?? ''),
            'tmp_name' => is_array($files['tmp_name'] ?? null) ? ($files['tmp_name'][$index] ?? '') : ($files['tmp_name'] ?? ''),
            'error' => is_array($files['error'] ?? null) ? ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) : ($files['error'] ?? UPLOAD_ERR_NO_FILE),
            'size' => is_array($files['size'] ?? null) ? ($files['size'][$index] ?? 0) : ($files['size'] ?? 0),
        ];
        try {
            $pdo->beginTransaction();
            $componentId = null;
            if (trim((string) ($lineRecord['manufacturer_part_number'] ?? '')) !== '') {
                $componentLookup = $pdo->prepare('SELECT id FROM components WHERE manufacturer_part_number=:mpn LIMIT 1');
                $componentLookup->execute(['mpn' => trim((string) $lineRecord['manufacturer_part_number'])]);
                $componentId = $componentLookup->fetchColumn() ?: null;
            }
            $title = trim((string) ($file['name'])) ?: ('BOM component QC');
            $reportInsert = $pdo->prepare('INSERT INTO qc_reports (pcb_model_id,pcb_version_id,bom_import_line_id,component_id,serial_number,title,remarks,created_by) VALUES (:model,:version,:bomline,:component,NULL,:title,:remarks,:user) RETURNING id');
            $reportInsert->execute([
                'model' => (int) $lineRecord['model_id'],
                'version' => (int) $lineRecord['pcb_version_id'],
                'bomline' => $lineId,
                'component' => $componentId,
                'title' => $title,
                'remarks' => 'Uploaded from PCB Inventory for BOM revision ' . (int) $lineRecord['bom_revision_id'] . '.',
                'user' => (int) current_user()['id'],
            ]);
            $reportId = (int) $reportInsert->fetchColumn();
            store_private_document($pdo, $file, 'qc_inspection', $reportId, (int) current_user()['id']);
            $pdo->commit();
            $uploaded++;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            set_flash('error', $exception->getMessage());
            redirect('inventory/index.php?tab=pcb');
        }
    }
    set_flash('success', $uploaded . ' QC document(s) uploaded.');
    redirect('inventory/index.php?tab=pcb');
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['stock'] ?? '');
$locationFilter = null;
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 30;
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(b.batch_number ILIKE :batch OR m.model_code ILIKE :model OR m.name ILIKE :name OR v.version_number ILIKE :version OR s.name ILIKE :supplier)';
    foreach (['batch','model','name','version','supplier'] as $key) $params[$key] = '%' . $search . '%';
}
if ($statusFilter === 'available') $conditions[] = 'b.available_quantity > 0';
if ($statusFilter === 'empty') $conditions[] = 'b.available_quantity = 0';
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$joins = ' FROM finished_pcb_batches b JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id LEFT JOIN units_of_measure u ON u.id=b.unit_id LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN inward_item_details d ON d.id=b.pcb_inward_item_id LEFT JOIN pcb_inward_register pi ON pi.id=d.pcb_inward_id LEFT JOIN production_order_items oi ON oi.id=b.production_order_item_id LEFT JOIN production_orders po ON po.id=oi.production_order_id';
$count = $pdo->prepare('SELECT count(*)' . $joins . $where);
$count->execute($params);
$total = (int) $count->fetchColumn();
$list = $pdo->prepare(
    "SELECT b.id,b.batch_number,b.source_type,b.received_date,b.quantity_accepted,b.available_quantity,b.reserved_quantity,b.issued_quantity,b.rejected_quantity,b.has_individual_serials,b.is_qc_released,
            m.model_code,m.name AS model_name,v.version_number,u.symbol AS unit_symbol,s.name AS supplier_name,pi.reference_number AS inward_reference,po.order_number,
            'Unassigned'::text AS location_summary
     " . $joins . $where . ' ORDER BY b.received_date,b.id LIMIT :limit OFFSET :offset'
);
foreach ($params as $key => $value) $list->bindValue(':' . $key, $value);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT);
$list->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$list->execute();
$batches = $list->fetchAll();
$locations = [];
$summary = $pdo->query('SELECT count(*) AS batch_count,COALESCE(sum(available_quantity),0) AS available_quantity,COALESCE(sum(reserved_quantity),0) AS reserved_quantity,COALESCE(sum(issued_quantity),0) AS issued_quantity,COALESCE(sum(rejected_quantity),0) AS rejected_quantity,count(*) FILTER (WHERE is_qc_released=FALSE) AS qc_hold_batches FROM finished_pcb_batches')->fetch();
$finishedTotals = $pdo->query('SELECT m.id AS model_id,m.model_code,m.name AS model_name,v.id AS version_id,v.version_number FROM pcb_models m JOIN pcb_versions v ON v.model_id=m.id ORDER BY m.name,v.version_number')->fetchAll();
foreach ($finishedTotals as &$finishedTotal) {
    $finishedTotal['available_quantity'] = finished_pcb_available_quantity($pdo, (int)$finishedTotal['model_id'], (int)$finishedTotal['version_id']);
    $rq=$pdo->prepare("SELECT r.id,r.revision_number,r.status FROM bom_revisions r WHERE r.pcb_version_id=:version AND EXISTS (SELECT 1 FROM bom_import_lines l WHERE l.bom_revision_id=r.id) ORDER BY r.revision_number DESC,r.id DESC LIMIT 1");
    $rq->execute(['version'=>$finishedTotal['version_id']]);$finishedTotal['revision']=$rq->fetch();
}

unset($finishedTotal);

$pcbModelFilter = filter_var($_GET['pcb_model_id'] ?? null, FILTER_VALIDATE_INT);
$pcbVersionFilter = filter_var($_GET['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
$pcbModels = $pdo->query('SELECT id,model_code,name FROM pcb_models ORDER BY name,model_code')->fetchAll();
$selectedPcbModel = $pcbModelFilter && $pcbModelFilter > 0 ? (int)$pcbModelFilter : 0;
if ($selectedPcbModel === 0) {
    $defaultImported = $pdo->query("SELECT v.model_id,v.id AS version_id FROM pcb_versions v JOIN bom_revisions r ON r.pcb_version_id=v.id JOIN bom_import_lines l ON l.bom_revision_id=r.id GROUP BY v.model_id,v.id ORDER BY max(r.revision_number) DESC,v.id DESC LIMIT 1")->fetch();
    if ($defaultImported) {
        $selectedPcbModel = (int)$defaultImported['model_id'];
        $pcbModelFilter = $selectedPcbModel;
    } else {
        $selectedPcbModel = (int)($pcbModels[0]['id'] ?? 0);
    }
}
$pcbVersions = $pdo->prepare('SELECT id,version_number,status FROM pcb_versions WHERE model_id=:model ORDER BY version_number DESC,id DESC');
$pcbVersions->execute(['model'=>$selectedPcbModel]);
$pcbVersions = $pcbVersions->fetchAll();
$selectedPcbVersion = $pcbVersionFilter && $pcbVersionFilter > 0 ? (int)$pcbVersionFilter : 0;
if ($selectedPcbVersion === 0) {
    if (isset($defaultImported) && (int)($defaultImported['model_id'] ?? 0) === $selectedPcbModel) {
        $selectedPcbVersion = (int)$defaultImported['version_id'];
    } else {
        $selectedPcbVersion = (int)($pcbVersions[0]['id'] ?? 0);
    }
}
$selectedRevision = null;
if ($selectedPcbVersion > 0) {
    $revisionQuery = $pdo->prepare("SELECT r.id,r.revision_number,r.status FROM bom_revisions r WHERE r.pcb_version_id=:version AND EXISTS (SELECT 1 FROM bom_import_lines l WHERE l.bom_revision_id=r.id) ORDER BY CASE WHEN r.status='published' THEN 0 WHEN r.status='draft' THEN 1 ELSE 2 END,r.revision_number DESC,r.id DESC LIMIT 1");
    $revisionQuery->execute(['version'=>$selectedPcbVersion]);
    $selectedRevision = $revisionQuery->fetch();
}

$batchId = filter_var($_GET['batch'] ?? null, FILTER_VALIDATE_INT);
$batch = null;
$serials = [];
$movements = [];
$locationBalances = [];
if ($batchId !== false && $batchId !== null && $batchId > 0) {
    $query = $pdo->prepare('SELECT b.*,m.model_code,m.name AS model_name,v.version_number,u.symbol AS unit_symbol,s.name AS supplier_name,pi.reference_number AS inward_reference,po.order_number FROM finished_pcb_batches b JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id LEFT JOIN units_of_measure u ON u.id=b.unit_id LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN inward_item_details d ON d.id=b.pcb_inward_item_id LEFT JOIN pcb_inward_register pi ON pi.id=d.pcb_inward_id LEFT JOIN production_order_items oi ON oi.id=b.production_order_item_id LEFT JOIN production_orders po ON po.id=oi.production_order_id WHERE b.id=:id');
    $query->execute(['id' => $batchId]);
    $batch = $query->fetch();
    if ($batch) {
        $locationBalances = [];
        $query = $pdo->prepare('SELECT serial_number,status,created_at FROM pcb_serial_numbers WHERE finished_pcb_batch_id=:id ORDER BY serial_number');
        $query->execute(['id' => $batchId]); $serials = $query->fetchAll();
        $query = $pdo->prepare('SELECT x.*,u.name AS performed_by_name,a.name AS approved_by_name,NULL::text AS from_location,NULL::text AS to_location FROM finished_pcb_stock_movements x JOIN users u ON u.id=x.performed_by LEFT JOIN users a ON a.id=x.approved_by WHERE x.finished_pcb_batch_id=:id ORDER BY x.created_at DESC,x.id DESC');
        $query->execute(['id' => $batchId]); $movements = $query->fetchAll();
    }
}
render_layout_start('Finished PCB Inventory', 'inventory');
?>
<div class="page-heading"><div><h1>INVENTORY</h1><p>PCB stock and component stock are maintained separately.</p></div><div class="d-flex gap-2"><a class="btn btn-primary" href="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb">PCB Inventory</a><a class="btn btn-outline-secondary" href="<?= e(APP_BASE) ?>/inventory/index.php?tab=components">Component Inventory</a></div></div>
<?php if ($batch): $batchQcDoc = qc_current_doc_for_batch($pdo, (int) $batch['id']); ?><a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb"><i class="bi bi-arrow-left me-1"></i>All finished PCB batches</a><section class="panel p-4 mb-4"><h2 class="section-title mt-0"><?= e($batch['model_code']) ?> · <?= e($batch['version_number']) ?></h2><div class="row g-3"><div class="col-md-3"><span class="small text-secondary">Batch / source</span><div><?= e($batch['batch_number']) ?> · <?= e($batch['source_type']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Received / manufactured</span><div><?= e($batch['received_date']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Supplier / production order</span><div><?= e($batch['supplier_name'] ?: $batch['order_number']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Source inward</span><div><?= e($batch['inward_reference']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Accepted</span><div><?= e($batch['quantity_accepted']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Available / reserved / dispatched / rejected</span><div><?= e($batch['available_quantity']) ?> / <?= e($batch['reserved_quantity']) ?> / <?= e($batch['issued_quantity']) ?> / <?= e($batch['rejected_quantity']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Individual PCB serials</span><div><?= $batch['has_individual_serials'] ? 'Tracked' : 'Not provided' ?></div></div><div class="col-md-3"><span class="small text-secondary">Current QC Document</span><div class="d-flex gap-2 align-items-center mt-1"><form method="post" action="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb" enctype="multipart/form-data" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="upload_batch_qc"><input type="hidden" name="finished_pcb_batch_id" value="<?= e($batch['id']) ?>"><label class="btn btn-sm btn-primary mb-0">Upload<input type="file" name="qc_file" class="d-none" onchange="this.form.submit()" required></label></form><?php if ($batchQcDoc): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e(APP_BASE) ?>/documents/download.php?id=<?= e($batchQcDoc['id']) ?>&amp;action=view" target="_blank">View</a><?php endif; ?></div></div></div></section>
<section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">PCB serial numbers</h2><div class="table-wrap"><table class="table"><thead><tr><th>Serial</th><th>Status</th><th>Added</th></tr></thead><tbody><?php foreach($serials as $serial): ?><tr><td><?= e($serial['serial_number']) ?></td><td><?= e($serial['status']) ?></td><td><?= e($serial['created_at']) ?></td></tr><?php endforeach; ?><?php if($serials===[]): ?><tr><td colspan="3" class="text-secondary p-3">This batch is tracked by quantity; no supplier PCB serials were provided.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="panel"><h2 class="section-title p-3 border-bottom m-0">Finished PCB movement history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Date</th><th>Movement</th><th>Quantity</th><th>Reference</th><th>Reason</th><th>Performed / approved by</th></tr></thead><tbody><?php foreach($movements as $movement): ?><tr><td><?= e($movement['created_at']) ?></td><td><?= e($movement['movement_type']) ?></td><td><?= e($movement['quantity']) ?></td><td><?= e($movement['reference_type']) ?> #<?= e($movement['reference_id']) ?></td><td><?= e($movement['reason']) ?></td><td><?= e($movement['performed_by_name']) ?> / <?= e($movement['approved_by_name']) ?></td></tr><?php endforeach; ?><?php if($movements===[]): ?><tr><td colspan="7" class="text-secondary p-3">No movements recorded.</td><?php endif; ?></tbody></table></div></section>
<?php else: ?>
<section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Finished PCB batches</h2><form method="get" class="row g-2 p-3 border-bottom"><input type="hidden" name="tab" value="pcb"><div class="col-md-7"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search PCB version, batch, supplier"></div><div class="col-md-2"><select class="form-select" name="stock"><option value="">All stock</option><option value="available" <?= $statusFilter==='available'?'selected':'' ?>>Available</option><option value="empty" <?= $statusFilter==='empty'?'selected':'' ?>>No available balance</option></select></div><div class="col-md-1"><button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i></button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>PCB model/version</th><th>Batch</th><th>Source</th><th>Date</th><th>Accepted</th><th>Available</th><th>Reserved</th><th>Dispatched</th><th>Rejected</th></tr></thead><tbody><?php foreach($batches as $row): ?><tr><td><?= e($row['model_code']) ?> · <?= e($row['version_number']) ?></td><td><a class="text-success fw-semibold" href="?tab=pcb&amp;batch=<?= e($row['id']) ?>"><?= e($row['batch_number']) ?></a></td><td><?= e($row['source_type']==='supplier'?$row['supplier_name']:$row['order_number']) ?></td><td><?= e($row['received_date']) ?></td><td><?= e($row['quantity_accepted']) ?> <?= e($row['unit_symbol']) ?></td><td><?= e($row['available_quantity']) ?></td><td><?= e($row['reserved_quantity']) ?></td><td><?= e($row['issued_quantity']) ?></td><td><?= e($row['rejected_quantity']) ?></td></tr><?php endforeach; ?><?php if($batches===[]): ?><tr><td colspan="9" class="text-secondary p-3">No finished PCBs received. <a href="<?= e(APP_BASE) ?>/pcb_inward/index.php">Record PCB inward</a> or clear the filters.</td></tr><?php endif; ?></tbody></table></div></section>
<?php if(false): ?>
<!-- Legacy inserted BOM components are intentionally not displayed in PCB Inventory. --><form method="get" class="row g-2 p-3 border-bottom"><input type="hidden" name="tab" value="pcb"><div class="col-md-5"><label class="form-label">PCB model</label><select class="form-select" name="pcb_model_id" onchange="this.form.submit()"><option value="">Select model</option><?php foreach($pcbModels as $model): ?><option value="<?=e($model['id'])?>" <?= (int)$model['id']===$selectedPcbModel?'selected':'' ?>><?=e($model['model_code'])?> · <?=e($model['name'])?></option><?php endforeach; ?></select></div><div class="col-md-5"><label class="form-label">PCB version</label><select class="form-select" name="pcb_version_id"><?php foreach($pcbVersions as $version): ?><option value="<?=e($version['id'])?>" <?= (int)$version['id']===$selectedPcbVersion?'selected':'' ?>><?=e($version['version_number'])?> · <?=e($version['status'])?></option><?php endforeach; ?></select></div><div class="col-md-2 d-flex align-items-end"><button class="btn btn-outline-secondary w-100">View BOM</button></div></form><div class="table-wrap"><table class="table bom-pcb-table"><thead><tr><th>Reference</th><th>Qty</th><th>Description</th><th>Manufacturer</th><th>Manufacturer Part Number</th><th>Value1</th><th>Footprint</th><th>Assembly</th><th>QC</th></tr></thead><tbody><?php $workbookRows=finished_bom_workbook_rows();$bomRowCount=0;if($selectedRevision){$storedLines=[];$lineQuery=$pdo->prepare('SELECT id,source_sheet,source_row,reference_value,qty,description,manufacturer,manufacturer_part_number,value1,footprint,assembly FROM bom_import_lines WHERE bom_revision_id=:revision ORDER BY source_sheet,source_row,id');$lineQuery->execute(['revision'=>(int)$selectedRevision['id']]);foreach($lineQuery->fetchAll() as $storedLine){$storedLines[$storedLine['source_sheet']][]=$storedLine;}foreach(['CM4_HAT-V1.4','DNP'] as $sheet){foreach(($workbookRows[$sheet]??[]) as $index=>$row){$bomRowCount++;$storedRow=$storedLines[$sheet][$index]??null;$lineId=$storedRow['id']??null;$docs=[];if($lineId){$docQuery=$pdo->prepare("SELECT d.id,d.original_name,d.mime_type FROM documents d WHERE d.entity_type='qc_inspection' AND d.entity_id IN (SELECT r.id FROM qc_reports r WHERE r.bom_import_line_id=:line) ORDER BY d.created_at DESC,d.id DESC");$docQuery->execute(['line'=>$lineId]);$docs=$docQuery->fetchAll();}?><tr><td><?=e($row['reference_value'])?></td><td><?=e($row['qty'])?></td><td><?=e($row['description'])?></td><td><?=e($row['manufacturer'])?></td><td><?=e($row['manufacturerpartnumber'])?></td><td><?=e($row['value1'])?></td><td><?=e($row['footprint'])?></td><td><?=e($row['assembly'])?></td><td><?php if($lineId):?><div class="d-flex flex-wrap gap-1"><?php foreach($docs as $doc):?><a class="btn btn-sm btn-outline-secondary" href="<?=e(APP_BASE)?>/documents/download.php?id=<?=e($doc['id'])?>&amp;action=view">View</a><a class="btn btn-sm btn-outline-secondary" href="<?=e(APP_BASE)?>/documents/download.php?id=<?=e($doc['id'])?>">Download</a><?php endforeach;?></div><form method="post" enctype="multipart/form-data" class="mt-1"><?=csrf_field()?><input type="hidden" name="action" value="upload_bom_qc"><input type="hidden" name="bom_import_line_id" value="<?=e($lineId)?>"><input class="form-control form-control-sm" type="file" name="qc_documents[]" multiple accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png" required><button class="btn btn-sm btn-primary mt-1" type="submit">Upload QC document</button></form><?php else:?><span class="text-secondary small">No matching stored line</span><?php endif;?></td></tr><?php }} } ?><?php if(!$bomRowCount):?><tr><td colspan="9" class="text-secondary p-3">No published/imported BOM components available for this PCB version.</td></tr><?php endif;?></tbody></table></div></section>

<?php endif; ?><?php if(false): ?><!-- QC documents remain under Quality Control. --><form method="get" class="row g-2 p-3 border-bottom"><input type="hidden" name="tab" value="pcb"><?php if($selectedPcbModel>0):?><input type="hidden" name="pcb_model_id" value="<?=e($selectedPcbModel)?>"><?php endif;if($selectedPcbVersion>0):?><input type="hidden" name="pcb_version_id" value="<?=e($selectedPcbVersion)?>"><?php endif;?><div class="col-md-10"><input class="form-control" name="qc_q" value="<?=e((string)($_GET['qc_q']??''))?>" placeholder="Search QC document title, filename or component"></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Document title</th><th>Component</th><th>PCB model / version</th><th>BOM revision</th><th>Document names</th><th>Uploaded</th><th>Actions</th></tr></thead><tbody><?php $qcSearch=trim((string)($_GET['qc_q']??''));$qcParams=['model'=>$selectedPcbModel,'version'=>$selectedPcbVersion];$qcWhere='r.pcb_model_id=:model AND r.pcb_version_id=:version';if($qcSearch!==''){$qcWhere.=' AND (r.title ILIKE :q OR l.reference_value ILIKE :q OR l.description ILIKE :q OR c.description ILIKE :q OR d.original_name ILIKE :q)';$qcParams['q']='%'.$qcSearch.'%';}$qcQuery=$pdo->prepare("SELECT r.id,r.title,r.created_at,r.bom_import_line_id,l.reference_value,l.description,c.description AS component_description,m.model_code,v.version_number,br.revision_number FROM qc_reports r LEFT JOIN bom_import_lines l ON l.id=r.bom_import_line_id LEFT JOIN components c ON c.id=r.component_id LEFT JOIN pcb_versions v ON v.id=r.pcb_version_id LEFT JOIN pcb_models m ON m.id=r.pcb_model_id LEFT JOIN bom_revisions br ON br.id=l.bom_revision_id LEFT JOIN documents d ON d.entity_type='qc_inspection' AND d.entity_id=r.id WHERE $qcWhere GROUP BY r.id,l.reference_value,l.description,c.description,m.model_code,v.version_number,br.revision_number ORDER BY r.created_at DESC,r.id DESC");$qcQuery->execute($qcParams);$qcReports=$qcQuery->fetchAll();foreach($qcReports as $qcReport){$docsQuery=$pdo->prepare("SELECT id,original_name,mime_type,created_at FROM documents WHERE entity_type='qc_inspection' AND entity_id=:report ORDER BY created_at DESC,id DESC");$docsQuery->execute(['report'=>$qcReport['id']]);$qcDocs=$docsQuery->fetchAll();foreach($qcDocs as $qcDoc):?><tr><td><?=e($qcReport['title'])?></td><td><?=e($qcReport['reference_value'])?> <?=e($qcReport['component_description'])?></td><td><?=e($qcReport['model_code'])?> · <?=e($qcReport['version_number'])?></td><td><?=e($qcReport['revision_number'])?></td><td><?=e($qcDoc['original_name'])?></td><td><?=e($qcDoc['created_at'])?></td><td><a class="btn btn-sm btn-outline-secondary me-1" href="<?=e(APP_BASE)?>/documents/download.php?id=<?=e($qcDoc['id'])?>&amp;action=view">View</a><a class="btn btn-sm btn-outline-secondary" href="<?=e(APP_BASE)?>/documents/download.php?id=<?=e($qcDoc['id'])?>">Download</a></td></tr><?php endforeach;}?><?php if($qcReports===[]):?><tr><td colspan="7" class="text-secondary p-3">No QC documents uploaded for this PCB model/version.</td></tr><?php endif;?></tbody></table></div></section>

<?php endif; ?><section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Available stock by PCB model and version</h2><div class="table-wrap"><table class="table"><thead><tr><th>Reference</th><th>Qty</th><th>Description</th><th>Manufacturer</th><th>Manufacturer Part Number</th><th>Value1</th><th>Footprint</th><th>Assembly</th><th>QC</th></tr></thead><tbody><?php foreach ($finishedTotals as $finishedTotal): $versionQcDoc = qc_current_doc_for_version($pdo, (int) $finishedTotal['version_id']); ?><tr><td><?= e($finishedTotal['model_code']) ?> · <?= e($finishedTotal['version_number']) ?></td><td><strong><?= e(number_format((float)$finishedTotal['available_quantity'],4,'.','')) ?></strong></td><td>Finished PCB stock</td><td></td><td></td><td></td><td></td><td></td><td><div class="d-flex gap-1 align-items-center"><form method="post" action="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb" enctype="multipart/form-data" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="upload_version_qc"><input type="hidden" name="pcb_version_id" value="<?= e($finishedTotal['version_id']) ?>"><label class="btn btn-sm btn-primary mb-0">Upload<input type="file" name="qc_file" class="d-none" onchange="this.form.submit()" required></label></form><?php if ($versionQcDoc): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e(APP_BASE) ?>/documents/download.php?id=<?= e($versionQcDoc['id']) ?>&amp;action=view" target="_blank">View</a><?php endif; ?></div></td></tr><?php endforeach; ?><?php if ($finishedTotals===[]): ?><tr><td colspan="9" class="text-secondary p-3">No PCB models configured.</td></tr><?php endif; ?></tbody></table></div></section>
<div class="metric-grid mb-4"><article class="panel metric-card"><span class="metric-icon"><i class="bi bi-stack"></i></span><div class="metric-label">Finished PCB batches</div><div class="metric-number"><?= e($summary['batch_count']) ?></div><div class="metric-foot">Supplier and manufacturing lots</div></article><article class="panel metric-card"><span class="metric-icon"><i class="bi bi-boxes"></i></span><div class="metric-label">Available quantity</div><div class="metric-number"><?= e($summary['available_quantity']) ?></div><div class="metric-foot">Finished stock only</div></article><article class="panel metric-card"><span class="metric-icon"><i class="bi bi-lock"></i></span><div class="metric-label">Reserved quantity</div><div class="metric-number"><?= e($summary['reserved_quantity']) ?></div><div class="metric-foot">Not included in available stock</div></article><article class="panel metric-card"><span class="metric-icon"><i class="bi bi-truck"></i></span><div class="metric-label">Dispatched quantity</div><div class="metric-number"><?= e($summary['issued_quantity']) ?></div><div class="metric-foot">Movement history is recorded per batch</div></article></div>
<?php if(false): ?><section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-7"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search PCB version, batch, supplier"></div><div class="col-md-2"><select class="form-select" name="stock"><option value="">All stock</option><option value="available" <?= $statusFilter==='available'?'selected':'' ?>>Available</option><option value="empty" <?= $statusFilter==='empty'?'selected':'' ?>>No available balance</option></select></div><div class="col-md-1"><button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i></button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>PCB model/version</th><th>Batch</th><th>Source</th><th>Date</th><th>Accepted</th><th>Available</th><th>Reserved</th><th>Dispatched</th><th>Rejected</th><th>QC Report</th></tr></thead><tbody><?php foreach($batches as $row): ?><tr><td><?= e($row['model_code']) ?> · <?= e($row['version_number']) ?></td><td><a class="text-success fw-semibold" href="?batch=<?= e($row['id']) ?>"><?= e($row['batch_number']) ?></a></td><td><?= e($row['source_type']==='supplier'?$row['supplier_name']:$row['order_number']) ?></td><td><?= e($row['received_date']) ?></td><td><?= e($row['quantity_accepted']) ?> <?= e($row['unit_symbol']) ?></td><td><?= e($row['available_quantity']) ?></td><td><?= e($row['reserved_quantity']) ?></td><td><?= e($row['issued_quantity']) ?></td><td><?= e($row['rejected_quantity']) ?></td><td><a class="btn btn-sm btn-outline-secondary" href="<?= e(APP_BASE) ?>/quality_control/documents.php?q=<?= rawurlencode($row['batch_number']) ?>">Upload / View</a></td></tr><?php endforeach; ?><?php if($batches===[]): ?><tr><td colspan="10" class="text-secondary p-3">No finished PCBs received. <a href="<?= e(APP_BASE) ?>/pcb_inward/index.php">Record PCB inward</a> or clear the filters.</td></tr><?php endif; ?></tbody></table></div><?php if($total>$perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page-1)*$perPage+1) ?>–<?= e(min($page*$perPage,$total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if($page>1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&stock=<?= rawurlencode($statusFilter) ?>&location_id=<?= e($locationFilter?:'') ?>&page=<?= $page-1 ?>">Previous</a><?php endif; ?><?php if($page*$perPage<$total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&stock=<?= rawurlencode($statusFilter) ?>&location_id=<?= e($locationFilter?:'') ?>&page=<?= $page+1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php endif; ?><?php endif; ?>
<?php render_layout_end(); ?>
