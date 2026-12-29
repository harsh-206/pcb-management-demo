<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();
redirect('inventory/index.php?tab=components');

$isAdmin = (current_user()['role'] ?? '') === 'admin';
$userId = (int) current_user()['id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($action === 'submit') {
            $selection = explode(':', (string) ($_POST['stock_balance'] ?? ''));
            $stockType = $selection[0] ?? '';
            $batchId = filter_var($selection[1] ?? null, FILTER_VALIDATE_INT);
            $locationId = filter_var($selection[2] ?? null, FILTER_VALIDATE_INT);
            $direction = (string) ($_POST['direction'] ?? '');
            $amount = trim((string) ($_POST['quantity'] ?? ''));
            $adjustmentDate = trim((string) ($_POST['adjustment_date'] ?? ''));
            $reason = trim((string) ($_POST['reason'] ?? ''));
            $parsedDate = DateTime::createFromFormat('!Y-m-d', $adjustmentDate);
            if (!in_array($stockType, ['component', 'finished_pcb'], true) || $batchId === false || $batchId === null || $batchId < 1
                || $locationId === false || $locationId === null || $locationId < 1
                || !in_array($direction, ['increase', 'decrease'], true)
                || !is_numeric($amount) || (float) $amount <= 0 || (float) $amount >= 100000000000000
                || !$parsedDate || $parsedDate->format('Y-m-d') !== $adjustmentDate || $reason === '' || strlen($reason) > 2000) {
                throw new InvalidArgumentException('Choose a stock batch and location, then enter a valid date, quantity, direction, and reason.');
            }
            $batchTable = $stockType === 'component' ? 'inventory_batches' : 'finished_pcb_batches';
            $batchLock = $pdo->prepare('SELECT id FROM ' . $batchTable . ' WHERE id=:id FOR UPDATE');
            $batchLock->execute(['id' => $batchId]);
            if (!$batchLock->fetchColumn()) throw new InvalidArgumentException('Selected batch was not found.');
            $batchColumn = $stockType === 'component' ? 'component_batch_id' : 'finished_pcb_batch_id';
            $balance = $pdo->prepare('SELECT available_quantity FROM stock_location_balances WHERE ' . $batchColumn . '=:batch AND storage_location_id=:location FOR UPDATE');
            $balance->execute(['batch' => $batchId, 'location' => $locationId]);
            $available = $balance->fetchColumn();
            if ($available === false) throw new InvalidArgumentException('This batch has no stock recorded at the selected location.');
            if ($direction === 'decrease' && (float) $available + 0.00005 < (float) $amount) {
                throw new InvalidArgumentException('The decrease cannot exceed available stock at this location.');
            }
            $delta = $direction === 'increase' ? (float) $amount : -(float) $amount;
            $reference = 'AD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insert = $pdo->prepare(
                'INSERT INTO stock_adjustment_register (adjustment_reference, component_batch_id, finished_pcb_batch_id,
                    quantity_delta, reason, status, created_by, adjustment_date, storage_location_id, remarks)
                 VALUES (:reference, :component_batch, :finished_batch, :delta, :reason, \'approved\', :user, :date, :location, :remarks)
                 RETURNING id'
            );
            $insert->execute([
                'reference' => $reference,
                'component_batch' => $stockType === 'component' ? $batchId : null,
                'finished_batch' => $stockType === 'finished_pcb' ? $batchId : null,
                'delta' => number_format($delta, 4, '.', ''),
                'reason' => $reason,
                'user' => $userId,
                'date' => $adjustmentDate,
                'location' => $locationId,
                'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null,
            ]);
            $adjustmentId = (int) $insert->fetchColumn();
            $batchTable=$stockType==='component'?'inventory_batches':'finished_pcb_batches';
            $batchColumn=$stockType==='component'?'component_batch_id':'finished_pcb_batch_id';
            $batchLock=$pdo->prepare('SELECT available_quantity FROM '.$batchTable.' WHERE id=:id FOR UPDATE');$batchLock->execute(['id'=>$batchId]);$globalAvailable=$batchLock->fetchColumn();
            $newLocation=(float)$available+$delta;$newGlobal=(float)$globalAvailable+$delta;if($newLocation < -0.00005 || $newGlobal < -0.00005) throw new InvalidArgumentException('Adjustment would make stock negative.');
            $pdo->prepare('UPDATE stock_location_balances SET available_quantity=:quantity,updated_at=CURRENT_TIMESTAMP WHERE '.$batchColumn.'=:batch AND storage_location_id=:location')->execute(['quantity'=>number_format(max(0,$newLocation),4,'.',''),'batch'=>$batchId,'location'=>$locationId]);
            $pdo->prepare('UPDATE '.$batchTable.' SET quantity_accepted=quantity_accepted+:delta,available_quantity=:available,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['delta'=>number_format($delta,4,'.',''),'available'=>number_format(max(0,$newGlobal),4,'.',''),'id'=>$batchId]);
            if($stockType==='component'){ $component=$pdo->prepare('SELECT component_id FROM inventory_batches WHERE id=:id');$component->execute(['id'=>$batchId]);$pdo->prepare("INSERT INTO stock_movements (batch_id,component_id,movement_type,quantity,reference_type,reference_id,from_location_id,to_location_id,reason,performed_by,approved_by) VALUES (:batch,:component,'adjustment',:quantity,'stock_adjustment',:reference,:location,:location,:reason,:user,:user)")->execute(['batch'=>$batchId,'component'=>$component->fetchColumn(),'quantity'=>number_format(abs($delta),4,'.',''),'reference'=>$adjustmentId,'location'=>$locationId,'reason'=>$reason,'user'=>$userId]); }
            else {$pdo->prepare("INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id,movement_type,quantity,reference_type,reference_id,from_location_id,to_location_id,reason,performed_by,approved_by) VALUES (:batch,'adjustment',:quantity,'stock_adjustment',:reference,:location,:location,:reason,:user,:user)")->execute(['batch'=>$batchId,'quantity'=>number_format(abs($delta),4,'.',''),'reference'=>$adjustmentId,'location'=>$locationId,'reason'=>$reason,'user'=>$userId]);}
            $pdo->prepare("UPDATE stock_adjustment_register SET approved_by=:user,approved_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['user'=>$userId,'id'=>$adjustmentId]);
            $history = $pdo->prepare('INSERT INTO stock_adjustment_history (stock_adjustment_id, old_status, new_status, previous_quantity, new_quantity, note, changed_by) VALUES (:id, NULL, \'approved\', :previous, :new, :note, :user)');
            $history->execute(['id'=>$adjustmentId,'previous'=>$available,'new'=>number_format(max(0,$newLocation),4,'.',''),'note'=>'Direct adjustment.','user'=>$userId]);
            log_activity($pdo, $userId, 'stock_adjustment_recorded', 'Stock Adjustments', 'Recorded adjustment ' . $reference . ' directly.');
            $pdo->commit();
            set_flash('success', 'Stock adjustment recorded directly.');
            redirect('inventory/adjustments.php');
        }

        throw new InvalidArgumentException('The approval workflow has been removed. Submit adjustments directly.');

        if (!$isAdmin) throw new InvalidArgumentException('Only administrators can decide stock adjustments.');
        $adjustmentId = filter_var($_POST['adjustment_id'] ?? null, FILTER_VALIDATE_INT);
        if ($adjustmentId === false || $adjustmentId === null || $adjustmentId < 1) throw new InvalidArgumentException('Choose a valid stock adjustment.');
        $lock = $pdo->prepare('SELECT * FROM stock_adjustment_register WHERE id=:id FOR UPDATE');
        $lock->execute(['id' => $adjustmentId]);
        $adjustment = $lock->fetch();
        if (!$adjustment || $adjustment['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted adjustments can be decided.');
        if ((int) $adjustment['created_by'] === $userId) throw new InvalidArgumentException('A user cannot approve their own stock adjustment.');
        $note = trim((string) ($_POST['decision_note'] ?? ''));

        if ($action === 'approve') {
            $stockType = $adjustment['component_batch_id'] !== null ? 'component' : 'finished_pcb';
            $batchId = (int) ($stockType === 'component' ? $adjustment['component_batch_id'] : $adjustment['finished_pcb_batch_id']);
            $batchTable = $stockType === 'component' ? 'inventory_batches' : 'finished_pcb_batches';
            $batchColumn = $stockType === 'component' ? 'component_batch_id' : 'finished_pcb_batch_id';
            $batch = $pdo->prepare('SELECT available_quantity FROM ' . $batchTable . ' WHERE id=:id FOR UPDATE');
            $batch->execute(['id' => $batchId]);
            $globalAvailable = $batch->fetchColumn();
            if ($globalAvailable === false) throw new InvalidArgumentException('The selected batch no longer exists.');
            $balance = $pdo->prepare('SELECT available_quantity FROM stock_location_balances WHERE ' . $batchColumn . '=:batch AND storage_location_id=:location FOR UPDATE');
            $balance->execute(['batch' => $batchId, 'location' => $adjustment['storage_location_id']]);
            $locationAvailable = $balance->fetchColumn();
            if ($locationAvailable === false) throw new InvalidArgumentException('The selected batch has no stock balance at its adjustment location.');
            $delta = (float) $adjustment['quantity_delta'];
            $newLocationQuantity = (float) $locationAvailable + $delta;
            $newGlobalQuantity = (float) $globalAvailable + $delta;
            if ($newLocationQuantity < -0.00005 || $newGlobalQuantity < -0.00005) {
                throw new InvalidArgumentException('This adjustment would make available stock negative.');
            }
            $newLocationQuantity = max(0, $newLocationQuantity);
            $newGlobalQuantity = max(0, $newGlobalQuantity);
            $batchUpdate = $pdo->prepare('UPDATE ' . $batchTable . ' SET quantity_accepted=quantity_accepted+:delta, available_quantity=:available, updated_at=CURRENT_TIMESTAMP WHERE id=:id AND quantity_accepted+:delta >= reserved_quantity + issued_quantity');
            $batchUpdate->execute(['delta' => number_format($delta, 4, '.', ''), 'available' => number_format($newGlobalQuantity, 4, '.', ''), 'id' => $batchId]);
            if ($batchUpdate->rowCount() !== 1) throw new InvalidArgumentException('The adjustment would make the accepted batch total invalid.');
            $balanceUpdate = $pdo->prepare('UPDATE stock_location_balances SET available_quantity=:available, updated_at=CURRENT_TIMESTAMP WHERE ' . $batchColumn . '=:batch AND storage_location_id=:location');
            $balanceUpdate->execute(['available' => number_format($newLocationQuantity, 4, '.', ''), 'batch' => $batchId, 'location' => $adjustment['storage_location_id']]);

            if ($stockType === 'component') {
                $component = $pdo->prepare('SELECT component_id FROM inventory_batches WHERE id=:id');
                $component->execute(['id' => $batchId]);
                $movement = $pdo->prepare("INSERT INTO stock_movements (batch_id, component_id, movement_type, quantity, reference_type, reference_id, from_location_id, to_location_id, reason, performed_by, approved_by) VALUES (:batch, :component, 'adjustment', :quantity, 'stock_adjustment', :reference, :location, :location, :reason, :user, :user)");
                $movement->execute(['batch' => $batchId, 'component' => $component->fetchColumn(), 'quantity' => number_format(abs($delta), 4, '.', ''), 'reference' => $adjustmentId, 'location' => $adjustment['storage_location_id'], 'reason' => $adjustment['reason'], 'user' => $userId]);
            } else {
                $movement = $pdo->prepare("INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id, movement_type, quantity, reference_type, reference_id, from_location_id, to_location_id, reason, performed_by, approved_by) VALUES (:batch, 'adjustment', :quantity, 'stock_adjustment', :reference, :location, :location, :reason, :user, :user)");
                $movement->execute(['batch' => $batchId, 'quantity' => number_format(abs($delta), 4, '.', ''), 'reference' => $adjustmentId, 'location' => $adjustment['storage_location_id'], 'reason' => $adjustment['reason'], 'user' => $userId]);
            }
            $update = $pdo->prepare("UPDATE stock_adjustment_register SET status='approved', approved_by=:user, approved_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE id=:id");
            $update->execute(['user' => $userId, 'id' => $adjustmentId]);
            $history = $pdo->prepare('INSERT INTO stock_adjustment_history (stock_adjustment_id, old_status, new_status, previous_quantity, new_quantity, note, changed_by) VALUES (:id, \'submitted\', \'approved\', :previous, :new, :note, :user)');
            $history->execute(['id' => $adjustmentId, 'previous' => $locationAvailable, 'new' => number_format($newLocationQuantity, 4, '.', ''), 'note' => $note ?: null, 'user' => $userId]);
            log_activity($pdo, $userId, 'stock_adjustment_approved', 'Stock Adjustments', 'Approved adjustment ' . $adjustment['adjustment_reference'] . '.');
        } elseif ($action === 'reject') {
            if ($note === '') throw new InvalidArgumentException('Provide a reason for rejecting the adjustment.');
            $update = $pdo->prepare("UPDATE stock_adjustment_register SET status='rejected', approved_by=:user, approved_at=CURRENT_TIMESTAMP, rejection_reason=:reason, updated_at=CURRENT_TIMESTAMP WHERE id=:id");
            $update->execute(['user' => $userId, 'reason' => $note, 'id' => $adjustmentId]);
            $history = $pdo->prepare('INSERT INTO stock_adjustment_history (stock_adjustment_id, old_status, new_status, note, changed_by) VALUES (:id, \'submitted\', \'rejected\', :note, :user)');
            $history->execute(['id' => $adjustmentId, 'note' => $note, 'user' => $userId]);
            log_activity($pdo, $userId, 'stock_adjustment_rejected', 'Stock Adjustments', 'Rejected adjustment ' . $adjustment['adjustment_reference'] . '.');
        } else {
            throw new InvalidArgumentException('Choose approve or reject.');
        }
        $pdo->commit();
        set_flash('success', $action === 'approve' ? 'Adjustment approved; balances and stock movement were updated atomically.' : 'Adjustment rejected; stock was unchanged.');
        redirect('inventory/adjustments.php');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The adjustment could not be completed. No stock change was committed.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The adjustment could not be completed. No stock change was committed.';
    }
}

$statusFilter = (string) ($_GET['status'] ?? '');
$where = in_array($statusFilter, ['submitted', 'approved', 'rejected'], true) ? ' WHERE a.status=:status' : '';
$count = $pdo->prepare('SELECT count(*) FROM stock_adjustment_register a' . $where);
if ($where !== '') $count->execute(['status' => $statusFilter]); else $count->execute();
$total = (int) $count->fetchColumn();
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$list = $pdo->prepare(
    'SELECT a.*, creator.name AS creator_name, approver.name AS approver_name,
            COALESCE(c.component_code || \' · \' || c.name, m.model_code || \' · \' || v.version_number) AS item_name,
            COALESCE(b.lot_number, fb.batch_number) AS batch_number,
            l.location_code, l.name AS location_name
     FROM stock_adjustment_register a
     LEFT JOIN inventory_batches b ON b.id=a.component_batch_id
     LEFT JOIN components c ON c.id=b.component_id
     LEFT JOIN finished_pcb_batches fb ON fb.id=a.finished_pcb_batch_id
     LEFT JOIN pcb_versions v ON v.id=fb.pcb_version_id
     LEFT JOIN pcb_models m ON m.id=v.model_id
     LEFT JOIN storage_locations l ON l.id=a.storage_location_id
     JOIN users creator ON creator.id=a.created_by
     LEFT JOIN users approver ON approver.id=a.approved_by' . $where . '
     ORDER BY a.created_at DESC, a.id DESC LIMIT :limit OFFSET :offset'
);
if ($where !== '') $list->bindValue(':status', $statusFilter);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT);
$list->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$list->execute();
$adjustments = $list->fetchAll();
$historyByAdjustment = [];
if ($adjustments !== []) {
    $ids = array_column($adjustments, 'id');
    $holders = [];
    $params = [];
    foreach ($ids as $index => $id) { $holders[] = ':id' . $index; $params['id' . $index] = $id; }
    $history = $pdo->prepare('SELECT h.stock_adjustment_id, h.old_status, h.new_status, h.previous_quantity, h.new_quantity, h.note, h.created_at, u.name AS changed_by FROM stock_adjustment_history h JOIN users u ON u.id=h.changed_by WHERE h.stock_adjustment_id IN (' . implode(',', $holders) . ') ORDER BY h.id DESC');
    $history->execute($params);
    foreach ($history->fetchAll() as $row) $historyByAdjustment[$row['stock_adjustment_id']][] = $row;
}
$balances = $pdo->query(
    "SELECT 'component' AS stock_type, b.id AS batch_id, l.storage_location_id,
            c.component_code || ' · ' || c.name AS item_name, b.lot_number AS batch_number,
            l.available_quantity, c.unit, loc.location_code, loc.name AS location_name
     FROM stock_location_balances l JOIN inventory_batches b ON b.id=l.component_batch_id
     JOIN components c ON c.id=b.component_id JOIN storage_locations loc ON loc.id=l.storage_location_id
     UNION ALL
     SELECT 'finished_pcb', b.id, l.storage_location_id,
            m.model_code || ' · ' || v.version_number, b.batch_number,
            l.available_quantity, u.symbol, loc.location_code, loc.name
     FROM stock_location_balances l JOIN finished_pcb_batches b ON b.id=l.finished_pcb_batch_id
     JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
     JOIN units_of_measure u ON u.id=b.unit_id JOIN storage_locations loc ON loc.id=l.storage_location_id
     ORDER BY item_name, batch_number, location_code"
)->fetchAll();
render_layout_start('Stock Adjustments', 'stock_adjustments');
?>
<div class="page-heading"><div><h1>Stock Adjustments</h1><p>Document a reasoned stock correction. Only approved adjustments change balances.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit adjustment</h2>
<?php if ($balances === []): ?><div class="empty-state p-0"><div><strong>Located stock required</strong><span>Adjustments use an existing batch/location balance so the affected stock remains traceable.</span></div></div><?php else: ?>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="submit">
<div class="col-md-3"><label class="form-label">Adjustment date</label><input class="form-control" type="date" name="adjustment_date" value="<?= e(date('Y-m-d')) ?>" required></div>
<div class="col-md-6"><label class="form-label">Stock batch and location</label><select class="form-select" name="stock_balance" required><option value="">Select stock</option><?php foreach ($balances as $balance): ?><option value="<?= e($balance['stock_type']) ?>:<?= e($balance['batch_id']) ?>:<?= e($balance['storage_location_id']) ?>"><?= e($balance['stock_type'] === 'component' ? 'Component' : 'Finished PCB') ?> · <?= e($balance['item_name']) ?> · <?= e($balance['batch_number']) ?> · <?= e($balance['available_quantity']) ?> <?= e($balance['unit']) ?> at <?= e($balance['location_code']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-3"><label class="form-label">Direction</label><select class="form-select" name="direction" required><option value="">Select direction</option><option value="increase">Increase</option><option value="decrease">Decrease</option></select></div>
<div class="col-md-3"><label class="form-label">Quantity</label><input class="form-control" type="number" name="quantity" min="0.0001" step="0.0001" required></div><div class="col-md-6"><label class="form-label">Reason</label><input class="form-control" name="reason" maxlength="2000" required></div><div class="col-md-3"><label class="form-label">Remarks</label><input class="form-control" name="remarks"></div><div class="col-12"><button class="btn btn-primary" type="submit">Submit adjustment</button></div></form>
<?php endif; ?></section>
<section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-10"><label class="visually-hidden" for="adjustmentStatus">Status</label><select class="form-select" id="adjustmentStatus" name="status"><option value="">All adjustment statuses</option><?php foreach (['submitted','approved','rejected'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit">Filter</button></div></form>
<div class="table-wrap"><table class="table"><thead><tr><th>Adjustment</th><th>Date</th><th>Item / batch</th><th>Location</th><th>Delta</th><th>Reason</th><th>Created by</th><th>Status</th><th>History / action</th></tr></thead><tbody>
<?php foreach ($adjustments as $adjustment): ?><tr><td><?= e($adjustment['adjustment_reference']) ?></td><td><?= e($adjustment['adjustment_date']) ?></td><td><?= e($adjustment['item_name']) ?><span class="d-block small text-secondary"><?= e($adjustment['batch_number']) ?></span></td><td><?= e($adjustment['location_code']) ?> · <?= e($adjustment['location_name']) ?></td><td><?= e($adjustment['quantity_delta']) ?></td><td><?= e($adjustment['reason']) ?></td><td><?= e($adjustment['creator_name']) ?></td><td><?= e($adjustment['status']) ?><?php if ($adjustment['approver_name']): ?><span class="d-block small text-secondary">by <?= e($adjustment['approver_name']) ?></span><?php endif; ?></td><td>
<details><summary>History</summary><ul class="small ps-3 mb-0"><?php foreach ($historyByAdjustment[$adjustment['id']] ?? [] as $event): ?><li><?= e($event['new_status']) ?><?= $event['new_quantity'] !== null ? ' · ' . e($event['previous_quantity']) . ' → ' . e($event['new_quantity']) : '' ?> · <?= e($event['changed_by']) ?> · <?= e($event['created_at']) ?><?= $event['note'] ? ': ' . e($event['note']) : '' ?></li><?php endforeach; ?></ul></details>
<?php if ($isAdmin && $adjustment['status'] === 'submitted' && (int) $adjustment['created_by'] !== $userId): ?><form method="post" class="d-grid gap-2 mt-2"><?= csrf_field() ?><input type="hidden" name="adjustment_id" value="<?= e($adjustment['id']) ?>"><input class="form-control form-control-sm" name="decision_note" maxlength="1000" placeholder="Decision note"><button class="btn btn-sm btn-primary" name="action" value="approve">Approve</button><button class="btn btn-sm btn-outline-danger" name="action" value="reject">Reject</button></form><?php endif; ?></td></tr><?php endforeach; ?>
<?php if ($adjustments === []): ?><tr><td colspan="9" class="text-secondary p-3">No adjustments match the selected filter.</td></tr><?php endif; ?>
</tbody></table></div>
<?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page - 1) * $perPage + 1) ?>–<?= e(min($page * $perPage, $total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?status=<?= rawurlencode($statusFilter) ?>&page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page * $perPage < $total): ?><a class="btn btn-sm btn-outline-secondary" href="?status=<?= rawurlencode($statusFilter) ?>&page=<?= $page + 1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php render_layout_end(); ?>
