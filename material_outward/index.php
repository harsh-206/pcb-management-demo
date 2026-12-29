<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();
$isAdmin = (current_user()['role'] ?? '') === 'admin';
$userId = (int) current_user()['id'];
$error = '';

function outward_valid_quantity(string $value): bool
{
    return is_numeric($value) && (float) $value > 0 && (float) $value < 100000000000000;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? 'submit');
    try {
        $pdo->beginTransaction();
        if ($action === 'submit') {
            $componentId = filter_var($_POST['component_id'] ?? null, FILTER_VALIDATE_INT);
            $versionId = filter_var($_POST['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = trim((string) ($_POST['quantity_requested'] ?? ''));
            $purpose = trim((string) ($_POST['purpose'] ?? ''));
            $date = trim((string) ($_POST['requested_date'] ?? ''));
            if ($componentId === false || $componentId === null || !outward_valid_quantity($quantity) || $purpose === '' || strlen($purpose) > 2000 || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)) {
                throw new InvalidArgumentException('Choose a component, enter a valid date, positive quantity, and purpose.');
            }
            $componentCheck = $pdo->prepare('SELECT id FROM components WHERE id = :id AND is_active = TRUE');
            $componentCheck->execute(['id' => $componentId]);
            if (!$componentCheck->fetch()) throw new InvalidArgumentException('Select an active component.');
            if ($versionId !== false && $versionId !== null && $versionId > 0) {
                $versionCheck = $pdo->prepare("SELECT id FROM pcb_versions WHERE id = :id AND status <> 'obsolete'");
                $versionCheck->execute(['id' => $versionId]);
                if (!$versionCheck->fetch()) throw new InvalidArgumentException('Select a valid PCB version.');
            } else {
                $versionId = null;
            }
            if (component_available_quantity($pdo, $componentId, $versionId) + 0.00005 < (float) $quantity) {
                throw new InvalidArgumentException('Insufficient available stock (including location balances). No stock change was committed.');
            }
            $reference = 'OUT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insert = $pdo->prepare("INSERT INTO material_outward (reference_number, requested_date, component_id, pcb_version_id, production_reference, quantity_requested, quantity_issued, purpose, remarks, requested_by, status) VALUES (:reference, :date, :component, :version, :production, :quantity, :quantity, :purpose, :remarks, :user, 'approved') RETURNING id");
            $insert->execute([
                'reference' => $reference,
                'date' => $date,
                'component' => $componentId,
                'version' => $versionId,
                'production' => trim((string) ($_POST['production_reference'] ?? '')) ?: null,
                'quantity' => $quantity,
                'purpose' => $purpose,
                'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null,
                'user' => $userId,
            ]);
            $outwardId = (int) $insert->fetchColumn();
            store_private_document($pdo, $_FILES['document'] ?? [], 'material_outward', $outwardId, $userId);
            $history = $pdo->prepare("INSERT INTO outward_history (outward_id, event_type, old_status, new_status, note, changed_by) VALUES (:id, 'direct_fifo', NULL, 'approved', 'Direct FIFO issue; approval workflow removed.', :user)");
            $history->execute(['id' => $outwardId, 'user' => $userId]);
            if ($versionId === null) {
                $batchStatement=$pdo->prepare('SELECT id,storage_location_id,available_quantity FROM inventory_batches WHERE component_id=:component AND available_quantity>0 ORDER BY received_date,id FOR UPDATE');
                $batchStatement->execute(['component'=>$componentId]);
            } else {
                $batchStatement=$pdo->prepare('SELECT id,storage_location_id,available_quantity FROM inventory_batches WHERE component_id=:component AND available_quantity>0 AND (pcb_version_id IS NULL OR pcb_version_id=:version) ORDER BY received_date,id FOR UPDATE');
                $batchStatement->execute(['component'=>$componentId,'version'=>$versionId]);
            }
            $remaining=(float)$quantity;
            foreach($batchStatement->fetchAll() as $batch) {
                if($remaining<=0.00005) break;
                $take=min((float)$batch['available_quantity'],$remaining);
                if($take<=0) continue;
                $takeNumber=number_format($take,4,'.','');
                $debit=$pdo->prepare('UPDATE inventory_batches SET available_quantity=available_quantity-:q,issued_quantity=issued_quantity+:q,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND available_quantity>=:minimum');
                $debit->execute(['q'=>$takeNumber,'id'=>$batch['id'],'minimum'=>$takeNumber]);
                if($debit->rowCount()!=1) throw new RuntimeException('Inventory changed during issue.');
                $allocation=$pdo->prepare('INSERT INTO outward_allocations (outward_id,batch_id,quantity_issued) VALUES (:outward,:batch,:quantity) RETURNING id');
                $allocation->execute(['outward'=>$outwardId,'batch'=>$batch['id'],'quantity'=>$takeNumber]);
                $allocationId=(int)$allocation->fetchColumn();
                $pdo->prepare("INSERT INTO material_issue_batch_history (outward_allocation_id,event_type,quantity,note,changed_by) VALUES (:allocation,'issued',:quantity,'Direct FIFO issue.',:user)")->execute(['allocation'=>$allocationId,'quantity'=>$takeNumber,'user'=>$userId]);
                $pdo->prepare("INSERT INTO stock_movements (batch_id,component_id,movement_type,quantity,reference_type,reference_id,reason,performed_by,approved_by) VALUES (:batch,:component,'issue',:quantity,'material_outward',:reference,'Direct FIFO issue.',:user,:user)")->execute(['batch'=>$batch['id'],'component'=>$componentId,'quantity'=>$takeNumber,'reference'=>$outwardId,'user'=>$userId]);
                $remaining-= (float)$take;
            }
            if($remaining>0.00005) throw new InvalidArgumentException('Insufficient eligible stock. No stock change was committed.');
            log_activity($pdo, $userId, 'material_outward_recorded_fifo', 'Material Outward', 'Recorded outward ' . $reference . ' directly using FIFO.');
            $pdo->commit();
            set_flash('success', 'Material Issued Successfully');
            redirect('material_outward/index.php?view=' . $outwardId);
        }

        throw new InvalidArgumentException('The approval workflow has been removed. Submit new records directly.');

        if (!$isAdmin) throw new InvalidArgumentException('Only administrators can decide outward requests.');
        $outwardId = filter_var($_POST['outward_id'] ?? null, FILTER_VALIDATE_INT);
        if ($outwardId === false || $outwardId === null || $outwardId < 1) throw new InvalidArgumentException('Select a valid outward request.');
        $lock = $pdo->prepare('SELECT * FROM material_outward WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $outwardId]);
        $outward = $lock->fetch();
        if (!$outward || $outward['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted outward requests can be decided.');
        if ((int) $outward['requested_by'] === $userId) throw new InvalidArgumentException('A user cannot approve their own material issue request.');
        $decisionNote = trim((string) ($_POST['decision_note'] ?? ''));
        if ($action === 'reject') {
            if ($decisionNote === '') throw new InvalidArgumentException('Provide a reason for rejecting the issue request.');
            $update = $pdo->prepare("UPDATE material_outward SET status = 'rejected', decided_by = :user, decided_at = CURRENT_TIMESTAMP, decision_note = :note, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
            $update->execute(['user' => $userId, 'note' => $decisionNote, 'id' => $outwardId]);
            $history = $pdo->prepare('INSERT INTO outward_history (outward_id, event_type, old_status, new_status, note, changed_by) VALUES (:id, :event, :old, :new, :note, :user)');
            $history->execute(['id' => $outwardId, 'event' => 'rejected', 'old' => 'submitted', 'new' => 'rejected', 'note' => $decisionNote, 'user' => $userId]);
            log_activity($pdo, $userId, 'material_outward_rejected', 'Material Outward', 'Rejected outward request ' . $outward['reference_number'] . '.');
            $pdo->commit();
            set_flash('success', 'Outward request rejected; stock was not changed.');
            redirect('material_outward/index.php?view=' . $outwardId);
        }
        if ($action !== 'approve') throw new InvalidArgumentException('Unknown outward action.');

        $manualBatchId = filter_var($_POST['manual_batch_id'] ?? null, FILTER_VALIDATE_INT);
        $manual = $isAdmin && $manualBatchId !== false && $manualBatchId !== null && $manualBatchId > 0;
        $manualReason = trim((string) ($_POST['manual_selection_reason'] ?? ''));
        if ($manual && $manualReason === '') throw new InvalidArgumentException('A reason is required for manual batch selection.');
        $versionId = $outward['pcb_version_id'] === null ? null : (int) $outward['pcb_version_id'];
        $compatibilitySql = $versionId === null ? '' : ' AND (pcb_version_id IS NULL OR pcb_version_id = :version)';
        $batchStatement = $pdo->prepare('SELECT id, lot_number, storage_location_id, available_quantity FROM inventory_batches WHERE component_id = :component AND available_quantity > 0' . $compatibilitySql . ' ORDER BY received_date, id FOR UPDATE');
        $batchParams = ['component' => $outward['component_id']];
        if ($versionId !== null) $batchParams['version'] = $versionId;
        $batchStatement->execute($batchParams);
        $eligibleBatches = $batchStatement->fetchAll();
        $allocations = [];
        $remaining = round((float) $outward['quantity_requested'], 4);
        if ($manual) {
            $chosenBatch = null;
            foreach ($eligibleBatches as $candidate) if ((int) $candidate['id'] === $manualBatchId) $chosenBatch = $candidate;
            if ($chosenBatch === null) throw new InvalidArgumentException('Selected batch is not eligible for this component/PCB version.');
            if ((float) $chosenBatch['available_quantity'] + 0.00005 < $remaining) throw new InvalidArgumentException('The selected batch does not have enough available stock.');
            $allocations[] = ['batch' => $chosenBatch, 'quantity' => number_format($remaining, 4, '.', '')];
            $remaining = 0;
        } else {
            foreach ($eligibleBatches as $candidate) {
                if ($remaining <= 0.00005) break;
                $available = (float) $candidate['available_quantity'];
                $take = min($available, $remaining);
                if ($take > 0) {
                    $allocations[] = ['batch' => $candidate, 'quantity' => number_format($take, 4, '.', '')];
                    $remaining = round($remaining - $take, 4);
                }
            }
            if ($remaining > 0.00005) throw new InvalidArgumentException('Insufficient eligible stock. No stock was issued.');
        }

        foreach ($allocations as $allocation) {
            $batch = $allocation['batch'];
            $quantity = $allocation['quantity'];
            $updateBatch = $pdo->prepare('UPDATE inventory_batches SET available_quantity = available_quantity - :available_delta, issued_quantity = issued_quantity + :issued_delta, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND available_quantity >= :minimum_available');
            $updateBatch->execute(['available_delta' => $quantity, 'issued_delta' => $quantity, 'minimum_available' => $quantity, 'id' => $batch['id']]);
            if ($updateBatch->rowCount() !== 1) throw new RuntimeException('Inventory changed while approving; retry the request.');
            $allocationInsert = $pdo->prepare('INSERT INTO outward_allocations (outward_id, batch_id, quantity_issued) VALUES (:outward, :batch, :quantity) RETURNING id');
            $allocationInsert->execute(['outward' => $outwardId, 'batch' => $batch['id'], 'quantity' => $quantity]);
            $allocationId = (int) $allocationInsert->fetchColumn();
            $batchIssueHistory = $pdo->prepare("INSERT INTO material_issue_batch_history (outward_allocation_id,event_type,quantity,note,changed_by) VALUES (:allocation,'issued',:quantity,:note,:user)");
            $batchIssueHistory->execute(['allocation' => $allocationId, 'quantity' => $quantity, 'note' => $manual ? $manualReason : 'Approved FIFO material issue.', 'user' => $userId]);
            $locationQuery = $pdo->prepare('SELECT id, storage_location_id, available_quantity FROM stock_location_balances WHERE component_batch_id = :batch AND available_quantity > 0 ORDER BY storage_location_id, id FOR UPDATE');
            $locationQuery->execute(['batch' => $batch['id']]);
            $locationRows = $locationQuery->fetchAll();
            $locationRemaining = (float) $quantity;
            $movement = $pdo->prepare("INSERT INTO stock_movements (batch_id, component_id, movement_type, quantity, reference_type, reference_id, from_location_id, reason, performed_by, approved_by) VALUES (:batch, :component, 'issue', :quantity, 'material_outward', :reference, :location, :reason, :requester, :approver)");
            if ($locationRows !== []) {
                foreach ($locationRows as $locationRow) {
                    if ($locationRemaining <= 0.00005) break;
                    $take = min((float) $locationRow['available_quantity'], $locationRemaining);
                    if ($take <= 0) continue;
                    $locationQuantity = number_format($take, 4, '.', '');
                    $locationUpdate = $pdo->prepare('UPDATE stock_location_balances SET available_quantity = available_quantity - :quantity, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND available_quantity >= :minimum');
                    $locationUpdate->execute(['quantity' => $locationQuantity, 'id' => $locationRow['id'], 'minimum' => $locationQuantity]);
                    if ($locationUpdate->rowCount() !== 1) throw new RuntimeException('Location stock changed while approving; retry the request.');
                    $split = $pdo->prepare('INSERT INTO outward_allocation_locations (outward_allocation_id, storage_location_id, quantity_issued) VALUES (:allocation, :location, :quantity)');
                    $split->execute(['allocation' => $allocationId, 'location' => $locationRow['storage_location_id'], 'quantity' => $locationQuantity]);
                    $movement->execute([
                        'batch' => $batch['id'], 'component' => $outward['component_id'], 'quantity' => $locationQuantity,
                        'reference' => $outwardId, 'location' => $locationRow['storage_location_id'],
                        'reason' => $manual ? 'Manual batch override: ' . $manualReason : 'FIFO issue approval.',
                        'requester' => $outward['requested_by'], 'approver' => $userId,
                    ]);
                    $locationRemaining = round($locationRemaining - $take, 4);
                }
                if ($locationRemaining > 0.00005) throw new InvalidArgumentException('Located quantity is lower than the batch available balance; reconcile the location ledger before issuing.');
            } else {
                $movement->execute([
                    'batch' => $batch['id'], 'component' => $outward['component_id'], 'quantity' => $quantity,
                    'reference' => $outwardId, 'location' => $batch['storage_location_id'],
                    'reason' => $manual ? 'Manual batch override: ' . $manualReason : 'FIFO issue approval.',
                    'requester' => $outward['requested_by'], 'approver' => $userId,
                ]);
            }
        }
        $updateOutward = $pdo->prepare("UPDATE material_outward SET status = 'approved', quantity_issued = quantity_requested, manual_batch_selection = :manual, manual_selection_reason = :reason, decided_by = :user, decided_at = CURRENT_TIMESTAMP, decision_note = :note, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
        $updateOutward->execute(['manual' => pg_bool($manual), 'reason' => $manual ? $manualReason : null, 'user' => $userId, 'note' => $decisionNote ?: null, 'id' => $outwardId]);
        $history = $pdo->prepare('INSERT INTO outward_history (outward_id, event_type, old_status, new_status, note, changed_by) VALUES (:id, :event, :old, :new, :note, :user)');
        $history->execute(['id' => $outwardId, 'event' => $manual ? 'approved_manual_override' : 'approved_fifo', 'old' => 'submitted', 'new' => 'approved', 'note' => $manual ? $manualReason : ($decisionNote ?: null), 'user' => $userId]);
        log_activity($pdo, $userId, $manual ? 'material_outward_approved_manual' : 'material_outward_approved_fifo', 'Material Outward', 'Approved outward ' . $outward['reference_number'] . ($manual ? ' using a reasoned batch override.' : ' using FIFO.'));
        $pdo->commit();
        set_flash('success', $manual ? 'Outward approved with documented manual batch selection.' : 'Outward approved using FIFO; allocated batches were recorded.');
        redirect('material_outward/index.php?view=' . $outwardId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The outward transaction could not be completed. No stock change was committed.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The outward transaction could not be completed. No stock change was committed.';
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(o.reference_number ILIKE :reference OR c.component_code ILIKE :code OR c.name ILIKE :name OR o.production_reference ILIKE :production)';
    foreach (['reference', 'code', 'name', 'production'] as $key) $params[$key] = '%' . $search . '%';
}
if (in_array($statusFilter, ['issued', 'approved', 'rejected'], true)) { $conditions[] = 'o.status = :status'; $params['status'] = $statusFilter === 'issued' ? 'approved' : $statusFilter; }
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$joins = ' FROM material_outward o JOIN components c ON c.id = o.component_id LEFT JOIN pcb_versions v ON v.id = o.pcb_version_id LEFT JOIN pcb_models m ON m.id = v.model_id';
$count = $pdo->prepare('SELECT count(*)' . $joins . $where); $count->execute($params); $total = (int) $count->fetchColumn();
$list = $pdo->prepare('SELECT o.id, o.reference_number, o.requested_date, o.quantity_requested, o.quantity_issued, o.status, o.production_reference, c.component_code, c.name AS component_name, v.version_number, m.name AS model_name' . $joins . $where . ' ORDER BY o.requested_date DESC, o.id DESC LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $list->bindValue(':' . $key, $value);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT); $list->bindValue(':offset', ($page-1)*$perPage, PDO::PARAM_INT); $list->execute(); $rows = $list->fetchAll();
$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT); $detail = null; $allocations = []; $historyRows = [];
if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $query = $pdo->prepare('SELECT o.*, c.component_code, c.name AS component_name, c.unit, v.version_number, m.name AS model_name, u.name AS requester_name, a.name AS approver_name FROM material_outward o JOIN components c ON c.id = o.component_id LEFT JOIN pcb_versions v ON v.id = o.pcb_version_id LEFT JOIN pcb_models m ON m.id = v.model_id JOIN users u ON u.id = o.requested_by LEFT JOIN users a ON a.id = o.decided_by WHERE o.id = :id');
    $query->execute(['id' => $viewId]); $detail = $query->fetch();
    if ($detail) {
        $query = $pdo->prepare('SELECT a.quantity_issued, b.lot_number, b.received_date, i.reference_number, s.name AS supplier_name FROM outward_allocations a JOIN inventory_batches b ON b.id = a.batch_id JOIN material_inward i ON i.id = b.inward_id JOIN suppliers s ON s.id = b.supplier_id WHERE a.outward_id = :id ORDER BY b.received_date, b.id');
        $query->execute(['id' => $viewId]); $allocations = $query->fetchAll();
        $query = $pdo->prepare('SELECT h.*, u.name AS changed_by FROM outward_history h JOIN users u ON u.id = h.changed_by WHERE h.outward_id = :id ORDER BY h.id DESC');
        $query->execute(['id' => $viewId]); $historyRows = $query->fetchAll();
    }
}
$components = $pdo->query('SELECT id, component_code, name FROM components WHERE is_active = TRUE ORDER BY name')->fetchAll();
foreach ($components as &$component) $component['available_quantity'] = component_available_quantity($pdo, (int) $component['id']);
unset($component);
$versions = $pdo->query("SELECT v.id, v.version_number, m.name AS model_name FROM pcb_versions v JOIN pcb_models m ON m.id = v.model_id WHERE v.status <> 'obsolete' ORDER BY m.name, v.version_number")->fetchAll();
$eligibleForOverride = [];
if ($detail && $isAdmin && $detail['status'] === 'submitted') {
    $compatibilitySql = $detail['pcb_version_id'] === null ? '' : ' AND (pcb_version_id IS NULL OR pcb_version_id = :version)';
    $query = $pdo->prepare('SELECT id, lot_number, received_date, available_quantity, unit FROM inventory_batches WHERE component_id = :component AND available_quantity >= :quantity' . $compatibilitySql . ' ORDER BY received_date, id');
    $overrideParams = ['component' => $detail['component_id'], 'quantity' => $detail['quantity_requested']];
    if ($detail['pcb_version_id'] !== null) $overrideParams['version'] = $detail['pcb_version_id'];
    $query->execute($overrideParams);
    $eligibleForOverride = $query->fetchAll();
}
render_layout_start('Material Outward', 'material_outward');
?>
<div class="page-heading"><div><h1>Material Outward</h1><p>Issue component stock directly using FIFO.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($detail): ?>
    <a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/material_outward/index.php"><i class="bi bi-arrow-left me-1"></i>All issues</a><section class="panel p-4 mb-4"><div class="d-flex justify-content-between"><div><h2 class="section-title mt-0"><?= e($detail['reference_number']) ?></h2><p><?= e($detail['requested_date']) ?> · <?= e($detail['requester_name']) ?> · <?= $detail['status'] === 'approved' ? 'Issued' : ($detail['status'] === 'submitted' ? 'Recorded' : e($detail['status'])) ?></p></div><span class="badge-status badge-active"><?= $detail['status'] === 'approved' ? 'Issued' : ($detail['status'] === 'submitted' ? 'Recorded' : e($detail['status'])) ?></span></div><div class="row g-3"><div class="col-md-3"><span class="small text-secondary">Component</span><div><?= e($detail['component_code']) ?> · <?= e($detail['component_name']) ?></div></div><div class="col-md-3"><span class="small text-secondary">PCB model/version</span><div><?= e($detail['model_name']) ?> <?= e($detail['version_number']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Production reference</span><div><?= e($detail['production_reference']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Requested / issued</span><div><?= e($detail['quantity_requested']) ?> / <?= e($detail['quantity_issued']) ?> <?= e($detail['unit']) ?></div></div><div class="col-md-8"><span class="small text-secondary">Purpose</span><div><?= nl2br(e($detail['purpose'])) ?></div></div><div class="col-md-4"><span class="small text-secondary">Decision note</span><div><?= e($detail['decision_note']) ?></div></div><div class="col-12"><span class="small text-secondary">Supporting documents</span><?php render_document_list($pdo, 'material_outward', (int) $detail['id']); ?></div></div>
    <?php if (false): ?><hr><form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="outward_id" value="<?= e($detail['id']) ?>"><div class="col-md-5"><label class="form-label">Decision note</label><input class="form-control" name="decision_note"></div><div class="col-md-3"><label class="form-label">Manual batch override (optional)</label><select class="form-select" name="manual_batch_id"><option value="">Use FIFO</option><?php foreach ($eligibleForOverride as $batch): ?><option value="<?= e($batch['id']) ?>"><?= e($batch['lot_number']) ?> · <?= e($batch['received_date']) ?> · <?= e($batch['available_quantity']) ?> <?= e($batch['unit']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Override reason</label><input class="form-control" name="manual_selection_reason"></div><div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary w-100" name="action" value="approve">Approve</button></div><div class="col-md-1 d-flex align-items-end"><button class="btn btn-outline-danger w-100" name="action" value="reject">Reject</button></div></form><?php endif; ?></section>
    <section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Batch usage</h2><div class="table-wrap"><table class="table"><thead><tr><th>Batch / lot</th><th>Received</th><th>Supplier</th><th>Inward reference</th><th>Quantity issued</th></tr></thead><tbody><?php foreach ($allocations as $allocation): ?><tr><td><?= e($allocation['lot_number']) ?></td><td><?= e($allocation['received_date']) ?></td><td><?= e($allocation['supplier_name']) ?></td><td><?= e($allocation['reference_number']) ?></td><td><?= e($allocation['quantity_issued']) ?></td></tr><?php endforeach; ?><?php if ($allocations === []): ?><tr><td colspan="5" class="text-secondary p-3">No batches allocated yet.</td></tr><?php endif; ?></tbody></table></div></section>
    <section class="panel"><h2 class="section-title p-3 border-bottom m-0">Issue history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Event</th><th>Status</th><th>Note / override reason</th><th>By</th><th>Date</th></tr></thead><tbody><?php foreach ($historyRows as $item): ?><tr><td><?= e($item['event_type']) ?></td><td><?= e($item['old_status']) ?> → <?= e($item['new_status']) ?></td><td><?= e($item['note']) ?></td><td><?= e($item['changed_by']) ?></td><td><?= e($item['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
    <section class="panel p-4 mb-4"><h2 class="section-title mt-0">Issue material</h2><?php if ($components === []): ?><p class="text-secondary">Configure actual components before issuing material.</p><?php else: ?><form method="post" enctype="multipart/form-data" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="submit"><div class="col-md-3"><label class="form-label">Issue date</label><input class="form-control" type="date" name="requested_date" value="<?= e(date('Y-m-d')) ?>" required></div><div class="col-md-4"><label class="form-label">Component</label><select class="form-select" name="component_id" required><option value="">Select component</option><?php foreach ($components as $component): ?><option value="<?= e($component['id']) ?>" data-available="<?= e(number_format((float)$component['available_quantity'],4,'.','')) ?>"><?= e($component['component_code']) ?> · <?= e($component['name']) ?> — Available <?= e(number_format((float)$component['available_quantity'],4,'.','')) ?></option><?php endforeach; ?></select><div class="small text-secondary mt-2">Available stock: <strong id="outwardAvailableStock">Select a component</strong></div></div><div class="col-md-3"><label class="form-label">PCB model/version (optional)</label><select class="form-select" name="pcb_version_id"><option value="">General issue</option><?php foreach ($versions as $version): ?><option value="<?= e($version['id']) ?>"><?= e($version['model_name']) ?> · <?= e($version['version_number']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Issue quantity</label><input class="form-control" type="number" name="quantity_requested" min="0.0001" step="0.0001" required></div><div class="col-md-4"><label class="form-label">Production reference (optional)</label><input class="form-control" name="production_reference" maxlength="100" placeholder="Assignment 2 reference when available"></div><div class="col-md-8"><label class="form-label">Purpose</label><input class="form-control" name="purpose" maxlength="2000" required></div><div class="col-md-6"><label class="form-label">Remarks</label><textarea class="form-control" name="remarks" rows="2"></textarea></div><div class="col-md-4"><label class="form-label">Supporting document</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100" type="submit">Issue Material</button></div></form><?php endif; ?></section>
    <section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search issue reference, component, production reference"></div><div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><?php foreach (['issued','rejected'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Reference</th><th>Date</th><th>Component</th><th>PCB</th><th>Quantity</th><th>Issued</th><th>Status</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?= e($row['id']) ?>"><?= e($row['reference_number']) ?></a></td><td><?= e($row['requested_date']) ?></td><td><?= e($row['component_code']) ?> · <?= e($row['component_name']) ?></td><td><?= e($row['model_name']) ?> <?= e($row['version_number']) ?></td><td><?= e($row['quantity_requested']) ?></td><td><?= e($row['quantity_issued']) ?></td><td><?= $row['status'] === 'approved' ? 'Issued' : ($row['status'] === 'submitted' ? 'Recorded' : e($row['status'])) ?></td></tr><?php endforeach; ?><?php if ($rows === []): ?><tr><td colspan="7" class="text-secondary p-3">No outward requests found.</td></tr><?php endif; ?></tbody></table></div><?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page-1)*$perPage+1) ?>–<?= e(min($page*$perPage,$total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page>1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page-1 ?>">Previous</a><?php endif; ?><?php if ($page*$perPage<$total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page+1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php endif; ?>
<script>
document.querySelector('select[name="component_id"]')?.addEventListener('change', function () {
    const option = this.options[this.selectedIndex];
    const available = option?.dataset.available;
    document.getElementById('outwardAvailableStock').textContent = available === undefined || available === '' ? 'Select a component' : available;
});
</script>
<?php render_layout_end(); ?>
