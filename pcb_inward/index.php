<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/qc.php';
require_login();

$isAdmin = (current_user()['role'] ?? '') === 'admin';
$userId = (int) current_user()['id'];
$error = '';

function pcb_inward_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? 'submit');
    try {
        $pdo->beginTransaction();
        if ($action === 'submit') {
            $supplierId = filter_var($_POST['supplier_id'] ?? null, FILTER_VALIDATE_INT);
            $versionId = filter_var($_POST['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
            $locationId = null;
            $quantity = trim((string) ($_POST['quantity_received'] ?? ''));
            $date = trim((string) ($_POST['received_date'] ?? ''));
            $batchNumber = strtoupper(trim((string) ($_POST['batch_number'] ?? '')));
            if ($supplierId === false || $supplierId === null || $versionId === false || $versionId === null
                || !preg_match('/\A\d+\z/', $quantity) || (float) $quantity <= 0
                || (float) $quantity >= 100000000000000 || !pcb_inward_date($date)
                || !preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,119}\z/', $batchNumber)) {
                throw new InvalidArgumentException('Choose an active supplier, PCB version, received date, positive whole quantity, and valid batch number.');
            }
            $quantityInt = (int) $quantity;
            $supplier = $pdo->prepare("SELECT id FROM suppliers WHERE id=:id AND status='active'");
            $supplier->execute(['id' => $supplierId]);
            if (!$supplier->fetchColumn()) throw new InvalidArgumentException('PCB inward requires an active supplier.');
            $version = $pdo->prepare("SELECT id FROM pcb_versions WHERE id=:id AND status='active'");
            $version->execute(['id' => $versionId]);
            if (!$version->fetchColumn()) throw new InvalidArgumentException('Choose an active PCB version.');

            $reference = strtoupper(trim((string) ($_POST['reference_number'] ?? '')));
            if ($reference === '') $reference = 'PCB-IN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            if (mb_strlen($reference, 'UTF-8') > 64) {
                throw new InvalidArgumentException('Reference number must be at most 64 characters.');
            }
            $invoiceNumber = trim((string) ($_POST['invoice_number'] ?? '')) ?: null;
            if ($invoiceNumber !== null && mb_strlen($invoiceNumber, 'UTF-8') > 100) {
                throw new InvalidArgumentException('Invoice number must be at most 100 characters.');
            }
            $challanNumber = trim((string) ($_POST['challan_number'] ?? '')) ?: null;
            if ($challanNumber !== null && mb_strlen($challanNumber, 'UTF-8') > 100) {
                throw new InvalidArgumentException('Challan number must be at most 100 characters.');
            }
            $manufacturerName = trim((string) ($_POST['manufacturer_name'] ?? '')) ?: null;
            if ($manufacturerName !== null && mb_strlen($manufacturerName, 'UTF-8') > 200) {
                throw new InvalidArgumentException('Manufacturer name must be at most 200 characters.');
            }
            $existingRef = $pdo->prepare('SELECT id FROM pcb_inward_register WHERE reference_number=:reference LIMIT 1');
            $existingRef->execute(['reference' => $reference]);
            if ($existingRef->fetchColumn()) {
                throw new InvalidArgumentException('Reference number ' . $reference . ' already exists.');
            }
            $existingBatch = $pdo->prepare('SELECT id FROM finished_pcb_batches WHERE batch_number=:batch LIMIT 1');
            $existingBatch->execute(['batch' => $batchNumber]);
            if ($existingBatch->fetchColumn()) {
                throw new InvalidArgumentException('Batch number ' . $batchNumber . ' already exists.');
            }
            $header = $pdo->prepare("INSERT INTO pcb_inward_register (reference_number,received_date,supplier_id,invoice_number,challan_number,status,remarks,created_by,approved_by,approved_at) VALUES (:reference,:date,:supplier,:invoice,:challan,'approved',:remarks,:user,:user,CURRENT_TIMESTAMP) RETURNING id");
            $header->execute(['reference' => $reference, 'date' => $date, 'supplier' => $supplierId, 'invoice' => $invoiceNumber, 'challan' => $challanNumber, 'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null, 'user' => $userId]);
            $inwardId = (int) $header->fetchColumn();
            $productionItemId = filter_var($_POST['production_order_item_id'] ?? null, FILTER_VALIDATE_INT);
            $productionItemId = $productionItemId && $productionItemId > 0 ? $productionItemId : null;
            $bomRevisionId = null;
            if ($productionItemId !== null) {
                $productionLink = $pdo->prepare("SELECT i.id,i.pcb_version_id,i.bom_revision_id,o.manufacturer_name FROM production_order_items i JOIN production_orders o ON o.id=i.production_order_id WHERE i.id=:id AND i.pcb_version_id=:version AND o.status IN ('approved','in_progress','completed')");
                $productionLink->execute(['id'=>$productionItemId,'version'=>$versionId]);
                $production = $productionLink->fetch();
                if (!$production) throw new InvalidArgumentException('The selected production order item does not match this PCB version.');
                $bomRevisionId = $production['bom_revision_id'] !== null ? (int) $production['bom_revision_id'] : null;
                if ($manufacturerName === null) $manufacturerName = $production['manufacturer_name'] ?: null;
            } else {
                $activeBom = $pdo->prepare("SELECT id FROM bom_revisions WHERE pcb_version_id=:version AND status='active' AND is_active=TRUE ORDER BY revision_number DESC,id DESC LIMIT 1");
                $activeBom->execute(['version'=>$versionId]);
                $activeId = $activeBom->fetchColumn();
                $bomRevisionId = $activeId ? (int) $activeId : null;
            }
            $item = $pdo->prepare("INSERT INTO inward_item_details (pcb_inward_id,item_type,pcb_version_id,batch_number,quantity_received,accepted_quantity,rejected_quantity,storage_location_id,inspection_status,production_order_item_id,bom_revision_id,manufacturer_name,created_by) VALUES (:inward,'finished_pcb',:version,:batch,:quantity,:quantity,0,NULL,'accepted',:production,:bom,:manufacturer,:user) RETURNING id");
            $item->execute(['inward' => $inwardId, 'version' => $versionId, 'batch' => $batchNumber, 'quantity' => $quantityInt, 'production' => $productionItemId, 'bom' => $bomRevisionId, 'manufacturer' => $manufacturerName, 'user' => $userId]);
            $itemId=(int)$item->fetchColumn();
            $postedRows = $_POST['serial_rows'] ?? null;
            $serialText = is_array($postedRows) ? implode("\n", array_map('strval', $postedRows)) : trim((string) ($_POST['serial_numbers'] ?? ''));
            $serials = preg_split('/\R/u', $serialText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $serials = array_map(static fn(string $serial): string => trim($serial), $serials);
            $serials = array_values(array_filter($serials, static fn(string $serial): bool => $serial !== ''));
            if (count($serials) !== $quantityInt) throw new InvalidArgumentException('Enter exactly one serial number for each received PCB.');
            if (count(array_unique($serials)) !== count($serials)) throw new InvalidArgumentException('Duplicate serial numbers are not allowed within this inward transaction.');
            foreach ($serials as $serial) {
                if (mb_strlen($serial, 'UTF-8') > 160) throw new InvalidArgumentException('Each PCB serial number must be at most 160 characters.');
                $existing = $pdo->prepare('SELECT id FROM pcb_serial_numbers WHERE serial_number=:serial LIMIT 1');
                $existing->execute(['serial'=>$serial]);
                if ($existing->fetchColumn()) throw new InvalidArgumentException('Serial number ' . $serial . ' already exists in the system.');
            }
            $batch=$pdo->prepare("INSERT INTO finished_pcb_batches (batch_number,source_type,pcb_version_id,supplier_id,pcb_inward_item_id,received_date,quantity_accepted,available_quantity,reserved_quantity,issued_quantity,rejected_quantity,has_individual_serials,is_qc_released,manufacturer_name,bom_revision_id,storage_location_id,created_by) VALUES (:batch,'supplier',:version,:supplier,:item,:date,:quantity,:quantity,0,0,0,:serials,TRUE,:manufacturer,:bom,NULL,:user) RETURNING id");
            $batch->execute(['batch'=>$batchNumber,'version'=>$versionId,'supplier'=>$supplierId,'item'=>$itemId,'date'=>$date,'quantity'=>$quantityInt,'serials'=>pg_bool($serials!==[]),'manufacturer'=>$manufacturerName,'bom'=>$bomRevisionId,'user'=>$userId]);
            $batchId=(int)$batch->fetchColumn();

            $pdo->prepare("INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id,movement_type,quantity,reference_type,reference_id,reason,performed_by,approved_by) VALUES (:batch,'pcb_inward',:quantity,'pcb_inward',:reference,'Direct PCB inward.',:user,:user)")->execute(['batch'=>$batchId,'quantity'=>$quantityInt,'reference'=>$inwardId,'user'=>$userId]);
            foreach ($serials as $serial) $pdo->prepare('INSERT INTO pcb_serial_numbers (serial_number,finished_pcb_batch_id,status,created_by) VALUES (:serial,:batch,\'available\',:user)')->execute(['serial'=>$serial,'batch'=>$batchId,'user'=>$userId]);
            $pdo->prepare('INSERT INTO inward_history (inward_id,pcb_inward_id,event_type,new_status,note,changed_by) VALUES (NULL,:id,\'recorded\',\'approved\',\'Direct PCB inward; approval workflow removed.\',:user)')->execute(['id' => $inwardId, 'user' => $userId]);
            log_activity($pdo, $userId, 'pcb_inward_recorded', 'PCB Inward', 'Recorded PCB inward ' . $reference . ' directly.');
            $pdo->commit();
            set_flash('success', 'PCB inward recorded directly; finished-PCB stock updated.');
            redirect('pcb_inward/index.php?view=' . $inwardId);
        }

        throw new InvalidArgumentException('The approval workflow has been removed. Submit PCB inward directly.');

        if (!$isAdmin) throw new InvalidArgumentException('Only administrators can decide PCB inward entries.');
        $inwardId = filter_var($_POST['inward_id'] ?? null, FILTER_VALIDATE_INT);
        if ($inwardId === false || $inwardId === null || $inwardId < 1) throw new InvalidArgumentException('Choose a valid PCB inward.');
        $lock = $pdo->prepare('SELECT * FROM pcb_inward_register WHERE id=:id FOR UPDATE');
        $lock->execute(['id' => $inwardId]);
        $inward = $lock->fetch();
        if (!$inward || $inward['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted PCB inward entries can be decided.');
        if ((int) $inward['created_by'] === $userId) throw new InvalidArgumentException('A user cannot approve their own PCB inward.');
        $itemQuery = $pdo->prepare('SELECT * FROM inward_item_details WHERE pcb_inward_id=:id ORDER BY id FOR UPDATE');
        $itemQuery->execute(['id' => $inwardId]);
        $items = $itemQuery->fetchAll();
        if (count($items) !== 1) throw new InvalidArgumentException('This screen supports one PCB batch per inward register.');
        $item = $items[0];
        $decisionNote = trim((string) ($_POST['decision_note'] ?? ''));
        if ($action === 'reject') {
            if ($decisionNote === '') throw new InvalidArgumentException('Provide a reason for rejecting the PCB inward.');
            $pdo->prepare("UPDATE pcb_inward_register SET status='rejected',approved_by=:user,approved_at=CURRENT_TIMESTAMP,rejection_reason=:reason,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['user' => $userId, 'reason' => $decisionNote, 'id' => $inwardId]);
            $rejectedId = $pdo->prepare("INSERT INTO rejected_pcb_register (rejection_reference,pcb_version_id,supplier_id,pcb_inward_item_id,rejected_quantity,reason,rejected_date,created_by,inspection_reference) VALUES (:reference,:version,:supplier,:item,:quantity,:reason,:date,:user,:inspection) RETURNING id");
            $rejectedId->execute(['reference' => 'PCB-REJ-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))), 'version' => $item['pcb_version_id'], 'supplier' => $inward['supplier_id'], 'item' => $item['id'], 'quantity' => $item['quantity_received'], 'reason' => $decisionNote, 'date' => $inward['received_date'], 'user' => $userId, 'inspection' => trim((string) ($_POST['inspection_reference'] ?? '')) ?: null]);
            $rejectedId = (int) $rejectedId->fetchColumn();
            $pdo->prepare("INSERT INTO rejected_material_history (rejected_material_id,rejected_pcb_id,new_status,note,changed_by) VALUES (NULL,:id,'pending','Created from rejected PCB inward.',:user)")->execute(['id' => $rejectedId, 'user' => $userId]);
            $newStatus = 'rejected';
        } elseif ($action === 'approve') {
            require_qc_release($pdo, 'pcb_inward', 'pcb_inward_id', $inwardId);
            $accepted = trim((string) ($_POST['accepted_quantity'] ?? ''));
            $rejected = trim((string) ($_POST['rejected_quantity'] ?? ''));
            if (!is_numeric($accepted) || !is_numeric($rejected) || (float) $accepted < 0 || (float) $rejected < 0
                || abs((float) $accepted + (float) $rejected - (float) $item['quantity_received']) > 0.00005) {
                throw new InvalidArgumentException('Accepted and rejected quantities must classify the entire PCB receipt.');
            }
            $serialText = trim((string) ($_POST['supplier_serials'] ?? ''));
            $serials = preg_split('/\R/u', $serialText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $serials = array_map(static fn(string $serial): string => trim($serial), $serials);
            if ($serials !== [] && (floor((float) $accepted) !== (float) $accepted || count($serials) !== (int) $accepted || count(array_unique($serials)) !== count($serials))) {
                throw new InvalidArgumentException('If supplier serials are provided, enter one unique serial per accepted PCB.');
            }
            foreach ($serials as $serial) if ($serial === '' || strlen($serial) > 160) throw new InvalidArgumentException('PCB serial numbers must be 1-160 characters.');
            if ((float) $rejected > 0 && $decisionNote === '') throw new InvalidArgumentException('Provide an inspection reason for the rejected PCB quantity.');
            $pdo->prepare("UPDATE pcb_inward_register SET status='approved',approved_by=:user,approved_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['user' => $userId, 'id' => $inwardId]);
            $inspectionStatus = (float) $accepted === (float) $item['quantity_received'] ? 'accepted' : ((float) $rejected === (float) $item['quantity_received'] ? 'rejected' : 'partially_accepted');
            $pdo->prepare('UPDATE inward_item_details SET accepted_quantity=:accepted,rejected_quantity=:rejected,inspection_status=:inspection,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['accepted' => $accepted, 'rejected' => $rejected, 'inspection' => $inspectionStatus, 'id' => $item['id']]);
            if ((float) $accepted > 0) {
                $requiresFinishedQc = qc_scope_has_required_stages($pdo, 'finished_pcb');
                $initialAvailable = $requiresFinishedQc ? '0' : $accepted;
                $initialReserved = $requiresFinishedQc ? $accepted : '0';
                $batch = $pdo->prepare("INSERT INTO finished_pcb_batches (batch_number,source_type,pcb_version_id,supplier_id,pcb_inward_item_id,received_date,quantity_accepted,available_quantity,reserved_quantity,unit_id,is_qc_released,has_individual_serials,storage_location_id,created_by) VALUES (:number,'supplier',:version,:supplier,:item,:date,:quantity,:available,:reserved,:unit,:qc_released,:serials,:location,:user) RETURNING id");
                $batch->execute(['number' => $item['batch_number'], 'version' => $item['pcb_version_id'], 'supplier' => $inward['supplier_id'], 'item' => $item['id'], 'date' => $inward['received_date'], 'quantity' => $accepted, 'available' => $initialAvailable, 'reserved' => $initialReserved, 'unit' => $item['unit_id'], 'qc_released' => pg_bool(!$requiresFinishedQc), 'serials' => pg_bool($serials !== []), 'location' => $item['storage_location_id'], 'user' => $userId]);
                $batchId = (int) $batch->fetchColumn();
                $pdo->prepare('INSERT INTO stock_location_balances (finished_pcb_batch_id,storage_location_id,available_quantity,reserved_quantity) VALUES (:batch,:location,:available,:reserved)')->execute(['batch' => $batchId, 'location' => $item['storage_location_id'], 'available' => $initialAvailable, 'reserved' => $initialReserved]);
                $pdo->prepare("INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id,movement_type,quantity,reference_type,reference_id,to_location_id,reason,performed_by,approved_by) VALUES (:batch,'pcb_inward',:quantity,'pcb_inward',:reference,:location,'Accepted PCB inward quantity.',:user,:user)")->execute(['batch' => $batchId, 'quantity' => $accepted, 'reference' => $inwardId, 'location' => $item['storage_location_id'], 'user' => $userId]);
                foreach ($serials as $serial) $pdo->prepare('INSERT INTO pcb_serial_numbers (serial_number,finished_pcb_batch_id,status,created_by) VALUES (:serial,:batch,:status,:user)')->execute(['serial' => $serial, 'batch' => $batchId, 'status' => $requiresFinishedQc ? 'reserved' : 'available', 'user' => $userId]);
            }
            if ((float) $rejected > 0) {
                $rejectedId = $pdo->prepare("INSERT INTO rejected_pcb_register (rejection_reference,pcb_version_id,supplier_id,pcb_inward_item_id,rejected_quantity,reason,rejected_date,created_by,inspection_reference) VALUES (:reference,:version,:supplier,:item,:quantity,:reason,:date,:user,:inspection) RETURNING id");
                $rejectedId->execute(['reference' => 'PCB-REJ-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))), 'version' => $item['pcb_version_id'], 'supplier' => $inward['supplier_id'], 'item' => $item['id'], 'quantity' => $rejected, 'reason' => $decisionNote, 'date' => $inward['received_date'], 'user' => $userId, 'inspection' => trim((string) ($_POST['inspection_reference'] ?? '')) ?: null]);
                $rejectedId = (int) $rejectedId->fetchColumn();
                $pdo->prepare("INSERT INTO rejected_material_history (rejected_material_id,rejected_pcb_id,new_status,note,changed_by) VALUES (NULL,:id,'pending','Created from PCB inward inspection.',:user)")->execute(['id' => $rejectedId, 'user' => $userId]);
            }
            $newStatus = 'approved';
        } else {
            throw new InvalidArgumentException('Choose approve or reject.');
        }
        $pdo->prepare('INSERT INTO inward_history (inward_id,pcb_inward_id,event_type,old_status,new_status,note,changed_by) VALUES (NULL,:id,:event,\'submitted\',:new,:note,:user)')->execute(['id' => $inwardId, 'event' => $newStatus, 'new' => $newStatus, 'note' => $decisionNote ?: null, 'user' => $userId]);
        log_activity($pdo, $userId, 'pcb_inward_' . $newStatus, 'PCB Inward', ucfirst($newStatus) . ' PCB inward ' . $inward['reference_number'] . '.');
        $pdo->commit();
        set_flash('success', $action === 'approve' ? 'PCB inward approved; accepted quantity entered finished-PCB stock only.' : 'PCB inward rejected; no usable stock was created.');
        redirect('pcb_inward/index.php?view=' . $inwardId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $sqlState = (string) $exception->getCode();
        error_log(sprintf(
            '[PCB Inward] PDOException (SQLSTATE %s) user=%d action=%s: %s',
            $sqlState,
            $userId,
            $action,
            $exception->getMessage()
        ));
        if ($sqlState === '23505') {
            $detail = $exception->getMessage();
            if (str_contains($detail, 'pcb_inward_register_reference_number_key')) {
                $error = 'That inward reference number already exists. Enter a unique reference number.';
            } elseif (str_contains($detail, 'finished_pcb_batches_batch_number_key')) {
                $error = 'That PCB batch / lot number already exists. Enter a unique batch number.';
            } elseif (str_contains($detail, 'pcb_serial_numbers_serial_number_key')) {
                $error = 'One of the entered PCB serial numbers already exists in the system.';
            } else {
                $error = 'That inward reference, batch, or supplier PCB serial already exists.';
            }
        } elseif ($sqlState === '23503') {
            $error = 'A selected supplier, PCB version, production order item, or BOM revision is invalid. No stock change was committed.';
        } elseif ($sqlState === '23514') {
            $error = 'One of the PCB inward values failed a database validation rule. No stock change was committed.';
        } elseif ($sqlState === '22001') {
            $error = 'One of the entered values exceeds the maximum allowed length. No stock change was committed.';
        } elseif ($sqlState === '22P02') {
            $error = 'One of the entered values has an invalid format. No stock change was committed.';
        } else {
            $error = 'The PCB inward transaction failed. No stock change was committed.';
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log(sprintf(
            '[PCB Inward] %s user=%d action=%s at %s:%d: %s',
            $exception::class,
            $userId,
            $action,
            $exception->getFile(),
            $exception->getLine(),
            $exception->getMessage()
        ));
        $error = 'The PCB inward transaction failed. No stock change was committed.';
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$conditions = [];
$params = [];
if ($search !== '') { $conditions[] = '(r.reference_number ILIKE :reference OR s.name ILIKE :supplier OR d.batch_number ILIKE :batch)'; foreach (['reference','supplier','batch'] as $key) $params[$key]='%'.$search.'%'; }
if (in_array($statusFilter,['submitted','approved','rejected'],true)) { $conditions[]='r.status=:status'; $params['status']=$statusFilter; }
$where = $conditions===[]?' WHERE TRUE':' WHERE '.implode(' AND ',$conditions);
$list = $pdo->prepare('SELECT r.id,r.reference_number,r.received_date,r.status,s.name AS supplier_name,u.name AS creator_name,COALESCE(m.model_code || \' · \' || v.version_number,\'\') AS pcb,COALESCE(sum(d.quantity_received),0) AS quantity FROM pcb_inward_register r JOIN suppliers s ON s.id=r.supplier_id JOIN users u ON u.id=r.created_by LEFT JOIN inward_item_details d ON d.pcb_inward_id=r.id LEFT JOIN pcb_versions v ON v.id=d.pcb_version_id LEFT JOIN pcb_models m ON m.id=v.model_id' . $where . ' GROUP BY r.id,s.name,u.name,m.model_code,v.version_number ORDER BY r.received_date DESC,r.id DESC LIMIT 50');
$list->execute($params);
$rows = $list->fetchAll();
$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT);
$detail = null;
$items = [];
$history = [];
if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $query = $pdo->prepare('SELECT r.*,s.name AS supplier_name,s.supplier_code,u.name AS creator_name,a.name AS approver_name FROM pcb_inward_register r JOIN suppliers s ON s.id=r.supplier_id JOIN users u ON u.id=r.created_by LEFT JOIN users a ON a.id=r.approved_by WHERE r.id=:id');
    $query->execute(['id' => $viewId]); $detail = $query->fetch();
    if ($detail) {
        $query = $pdo->prepare('SELECT d.*,v.version_number,m.model_code,m.name AS model_name FROM inward_item_details d JOIN pcb_versions v ON v.id=d.pcb_version_id JOIN pcb_models m ON m.id=v.model_id WHERE d.pcb_inward_id=:id ORDER BY d.id');
        $query->execute(['id' => $viewId]); $items = $query->fetchAll();
        $query = $pdo->prepare('SELECT h.*,u.name AS changed_by FROM inward_history h JOIN users u ON u.id=h.changed_by WHERE h.pcb_inward_id=:id ORDER BY h.id DESC');
        $query->execute(['id' => $viewId]); $history = $query->fetchAll();
    }
}
$suppliers = $pdo->query("SELECT id,supplier_code,name FROM suppliers WHERE status='active' ORDER BY name")->fetchAll();
$versions = $pdo->query("SELECT v.id,m.model_code,v.version_number FROM pcb_versions v JOIN pcb_models m ON m.id=v.model_id WHERE v.status='active' ORDER BY m.name,v.version_number")->fetchAll();

$productionOrders = $pdo->query("SELECT i.id,o.order_number,i.pcb_version_id,m.model_code,v.version_number,o.manufacturer_name,r.revision_number FROM production_order_items i JOIN production_orders o ON o.id=i.production_order_id JOIN pcb_versions v ON v.id=i.pcb_version_id JOIN pcb_models m ON m.id=v.model_id LEFT JOIN bom_revisions r ON r.id=i.bom_revision_id WHERE o.status IN ('approved','in_progress','completed') ORDER BY o.created_at DESC,i.line_number")->fetchAll();
render_layout_start('PCB Inward', 'pcb_inward');
?>
<div class="page-heading"><div><h1>PCB Inward Register</h1><p>Receive supplier-provided finished PCBs into a register separate from component inward.</p></div></div>
<?php if($error!==''): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if($detail): ?><a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/pcb_inward/index.php"><i class="bi bi-arrow-left me-1"></i>All PCB inward</a><section class="panel p-4 mb-4"><div class="d-flex justify-content-between"><div><h2 class="section-title mt-0"><?=e($detail['reference_number'])?></h2><p><?=e($detail['received_date'])?> · <?=e($detail['supplier_code'])?> · <?=e($detail['supplier_name'])?></p></div><span class="badge-status <?=$detail['status']==='approved'?'badge-active':'badge-inactive'?>"><?=e($detail['status'])?></span></div>
<div class="table-wrap"><table class="table"><thead><tr><th>PCB</th><th>Batch</th><th>Received</th><th>Accepted / rejected</th><th>Model traceability</th><th>Production / manufacturer / BOM</th><th>Inspection</th></tr></thead><tbody><?php foreach($items as $item): ?><tr><td><?=e($item['model_code'])?> · <?=e($item['version_number'])?></td><td><?=e($item['batch_number'])?></td><td><?=e($item['quantity_received'])?></td><td><?=e($item['accepted_quantity'])?> / <?=e($item['rejected_quantity'])?></td><td><?=e($item['manufacturer_name'])?></td><td><?=e($item['manufacturer_name'])?> · BOM <?=e($item['bom_revision_id'])?></td><td><?=e($item['inspection_status'])?></td></tr><?php endforeach; ?></tbody></table></div>
<?php if(false): ?><form method="post" class="row g-3 mt-2"><?=csrf_field()?><input type="hidden" name="inward_id" value="<?=e($detail['id'])?>"><div class="col-md-3"><label class="form-label">Accepted quantity</label><input class="form-control" name="accepted_quantity" type="number" min="0" step="0.0001" max="<?=e($items[0]['quantity_received']??0)?>" required></div><div class="col-md-3"><label class="form-label">Rejected quantity</label><input class="form-control" name="rejected_quantity" type="number" min="0" step="0.0001" max="<?=e($items[0]['quantity_received']??0)?>" required></div><div class="col-md-6"><label class="form-label">Inspection reference / decision note</label><input class="form-control" name="decision_note" required></div><div class="col-12"><label class="form-label">Supplier individual PCB serials (optional, one per accepted PCB)</label><textarea class="form-control" name="supplier_serials" rows="2"></textarea></div><div class="col-md-4"><label class="form-label">Inspection reference</label><input class="form-control" name="inspection_reference"></div><div class="col-md-4"><button class="btn btn-primary w-100" name="action" value="approve">Approve inspection</button></div><div class="col-md-4"><button class="btn btn-outline-danger w-100" name="action" value="reject">Reject entire receipt</button></div></form><?php endif; ?></section>
<section class="panel"><h2 class="section-title p-3 border-bottom m-0">Transaction history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Event</th><th>Status</th><th>Note</th><th>By</th><th>Date</th></tr></thead><tbody><?php foreach($history as $event): ?><tr><td><?=e($event['event_type'])?></td><td><?=e($event['old_status'])?> → <?=e($event['new_status'])?></td><td><?=e($event['note'])?></td><td><?=e($event['changed_by'])?></td><td><?=e($event['created_at'])?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit PCB inward</h2><?php if($suppliers===[]||$versions===[]): ?><div class="empty-state p-0"><div><strong>Supplier and PCB version required</strong><span>Configure actual master records before receiving finished-PCB stock.</span></div></div><?php else: ?><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="submit"><div class="col-md-3"><label class="form-label">Received date</label><input class="form-control" type="date" name="received_date" value="<?=e(date('Y-m-d'))?>" required></div><div class="col-md-3"><label class="form-label">Supplier</label><select class="form-select" name="supplier_id" required><option value="">Select supplier</option><?php foreach($suppliers as $supplier): ?><option value="<?=e($supplier['id'])?>"><?=e($supplier['supplier_code'])?> · <?=e($supplier['name'])?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">PCB version</label><select class="form-select" name="pcb_version_id" required><option value="">Select version</option><?php foreach($versions as $version): ?><option value="<?=e($version['id'])?>"><?=e($version['model_code'])?> · <?=e($version['version_number'])?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Received quantity</label><input class="form-control" type="number" name="quantity_received" min="1" step="1" required></div><div class="col-md-3"><label class="form-label">Batch / lot number</label><input class="form-control" name="batch_number" maxlength="120" required></div><div class="col-md-4"><label class="form-label">Production order item (optional)</label><select class="form-select" name="production_order_item_id"><option value="">No production order</option><?php foreach($productionOrders as $order): ?><option value="<?=e($order['id'])?>" data-version="<?=e($order['pcb_version_id'])?>"><?=e($order['order_number'])?> · <?=e($order['model_code'])?> <?=e($order['version_number'])?> · Rev <?=e($order['revision_number'])?></option><?php endforeach; ?></select></div><div class="col-md-4"><label class="form-label">Manufacturer</label><input class="form-control" name="manufacturer_name" maxlength="200"></div><div class="col-md-4"><label class="form-label">Individual PCB serial numbers (one per line)</label><div id="serialTableWrap"><table class="table mb-0" id="serialTable"><thead><tr><th style="width:80px">No.</th><th>Serial Number</th></tr></thead><tbody></tbody></table></div><span class="small text-secondary" id="serialCount">Entered 0 / Remaining 0</span><input type="hidden" name="serial_numbers" id="serialNumbers"></div><div class="col-md-6"><label class="form-label">Invoice Number</label><input class="form-control" name="invoice_number" maxlength="100"></div><div class="col-md-3"><label class="form-label">Reference</label><input class="form-control" name="reference_number" maxlength="64"></div><div class="col-md-3"><label class="form-label">Challan Number</label><input class="form-control" name="challan_number" maxlength="100"></div><div class="col-md-12"><label class="form-label">Remarks</label><input class="form-control" name="remarks"></div><div class="col-12"><button class="btn btn-primary" type="submit">Submit PCB inward</button></div></form><?php endif; ?></section>
<section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?=e($search)?>" placeholder="Search PCB inward, supplier, batch"></div><div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><?php foreach(['submitted','approved','rejected'] as $status): ?><option value="<?=e($status)?>" <?=$statusFilter===$status?'selected':''?>><?=e(ucfirst($status))?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Reference</th><th>Date</th><th>Supplier</th><th>PCB</th><th>Quantity</th><th>Status</th></tr></thead><tbody><?php foreach($rows as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?=e($row['id'])?>"><?=e($row['reference_number'])?></a></td><td><?=e($row['received_date'])?></td><td><?=e($row['supplier_name'])?></td><td><?=e($row['pcb'])?></td><td><?=e($row['quantity'])?></td><td><?=e($row['status'])?></td></tr><?php endforeach; ?><?php if($rows===[]): ?><tr><td colspan="6" class="text-secondary p-3">No finished PCBs received. <a href="<?= e(APP_BASE) ?>/pcb_inward/index.php">Record PCB inward</a>.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>
<script>
const inwardQuantity=document.querySelector('[name="quantity_received"]');
const serialNumbers=document.querySelector('#serialNumbers');
const serialTable=document.querySelector('#serialTable tbody');
const serialCount=document.querySelector('#serialCount');
function cleanInwardFields(){
  const submitAction=document.querySelector('form input[name="action"][value="submit"]');
  const form=submitAction?.closest('form');
  if(!form)return;
  if(!form.querySelector('[name="reference_number"]')){
    const remarks=form.querySelector('[name="remarks"]')?.closest('.col-md-12,.col-md-6,.col-md-4,.col-md-3');
    if(remarks){const div=document.createElement('div');div.className='col-md-3';div.innerHTML='<label class="form-label">Reference</label><input class="form-control" name="reference_number">';remarks.before(div);}
  }
  ['Invoice Number','Invoice number','Remarks'].forEach(function(labelText){
    const matches=Array.from(form.querySelectorAll('.form-label')).filter(label=>label.textContent.trim()===labelText);
    matches.slice(1).forEach(label=>label.closest('.col-md-6,.col-md-4,.col-md-12,.col-md-3')?.remove());
  });
}
cleanInwardFields();
function refreshSerialRows(){
  if(!inwardQuantity||!serialNumbers)return;
  let quantity=parseInt(inwardQuantity.value,10);
  if (!Number.isFinite(quantity) || quantity < 1) quantity=0;
  serialTable.innerHTML='';
  for(let i=0;i<quantity;i++){
    const row=document.createElement('tr');
    row.innerHTML='<td>'+ (i+1) +'</td><td><input class="form-control serial-input" name="serial_rows[]" maxlength="160" autocomplete="off" required></td>';
    serialTable.appendChild(row);
  }
  updateSerialCount();
}
function updateSerialCount(){
  const inputs=serialTable?serialTable.querySelectorAll('.serial-input'):[];
  let entered=0;
  inputs.forEach(input=>{if(input.value.trim())entered++;});
  const remaining=Math.max(0,(inputs.length-entered));
  if(serialCount)serialCount.textContent='Entered '+entered+' / Remaining '+remaining;
  if(serialNumbers)serialNumbers.value=Array.from(inputs).map(input=>input.value.trim()).filter(Boolean).join('\n');
}
if(inwardQuantity&&serialNumbers&&serialTable){
  inwardQuantity.addEventListener('input',refreshSerialRows);
  serialTable.addEventListener('input',updateSerialCount);
  serialTable.addEventListener('paste',function(event){
    event.preventDefault();
    const values=(event.clipboardData?.getData('text')||'').split(/\r?\n/).map(v=>v.trim()).filter(Boolean);
    const start=(event.target.closest('tr')?.sectionRowIndex||0);
    const inputs=serialTable.querySelectorAll('.serial-input');
    values.forEach((value,index)=>{if(inputs[start+index])inputs[start+index].value=value;});
    updateSerialCount();
  });
  refreshSerialRows();
}
</script>
<?php render_layout_end(); ?>
