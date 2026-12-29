<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();
redirect('inventory/index.php?tab=components');

$isAdmin = (current_user()['role'] ?? '') === 'admin';
$userId = (int) current_user()['id'];
$error = '';

function transfer_valid_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($action === 'submit') {
            $selection = explode(':', (string) ($_POST['source_balance'] ?? ''));
            $stockType = $selection[0] ?? '';
            $batchId = filter_var($selection[1] ?? null, FILTER_VALIDATE_INT);
            $sourceLocationId = filter_var($selection[2] ?? null, FILTER_VALIDATE_INT);
            $destinationId = filter_var($_POST['to_location_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = trim((string) ($_POST['quantity'] ?? ''));
            $transferDate = trim((string) ($_POST['transfer_date'] ?? ''));
            $reason = trim((string) ($_POST['reason'] ?? ''));
            if (!in_array($stockType, ['component', 'finished_pcb'], true) || $batchId === false || $batchId === null || $batchId < 1
                || $sourceLocationId === false || $sourceLocationId === null || $sourceLocationId < 1
                || $destinationId === false || $destinationId === null || $destinationId < 1 || $destinationId === $sourceLocationId
                || !is_numeric($quantity) || (float) $quantity <= 0 || (float) $quantity >= 100000000000000
                || !transfer_valid_date($transferDate) || $reason === '' || strlen($reason) > 2000) {
                throw new InvalidArgumentException('Choose a stock batch and different locations, then enter a valid date, quantity, and reason.');
            }
            $batchTable = $stockType === 'component' ? 'inventory_batches' : 'finished_pcb_batches';
            $batchLock = $pdo->prepare('SELECT id FROM ' . $batchTable . ' WHERE id = :id FOR UPDATE');
            $batchLock->execute(['id' => $batchId]);
            if (!$batchLock->fetchColumn()) throw new InvalidArgumentException('Selected batch was not found.');
            $source = $pdo->prepare(
                'SELECT available_quantity FROM stock_location_balances
                 WHERE ' . ($stockType === 'component' ? 'component_batch_id' : 'finished_pcb_batch_id') . ' = :batch
                   AND storage_location_id = :location FOR UPDATE'
            );
            $source->execute(['batch' => $batchId, 'location' => $sourceLocationId]);
            $available = $source->fetchColumn();
            if ($available === false || (float) $available + 0.00005 < (float) $quantity) {
                throw new InvalidArgumentException('The selected location does not have enough available quantity.');
            }
            $destination = $pdo->prepare('SELECT id FROM storage_locations WHERE id = :id AND is_active = TRUE');
            $destination->execute(['id' => $destinationId]);
            if (!$destination->fetchColumn()) throw new InvalidArgumentException('Choose an active destination location.');

            $reference = 'TR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insert = $pdo->prepare(
                'INSERT INTO stock_transfer_register (transfer_reference, component_batch_id, finished_pcb_batch_id,
                    from_location_id, to_location_id, quantity, status, reason, remarks, transfer_date, created_by)
                 VALUES (:reference, :component_batch, :finished_batch, :from_location, :to_location, :quantity,
                    \'approved\', :reason, :remarks, :transfer_date, :user) RETURNING id'
            );
            $insert->execute([
                'reference' => $reference,
                'component_batch' => $stockType === 'component' ? $batchId : null,
                'finished_batch' => $stockType === 'finished_pcb' ? $batchId : null,
                'from_location' => $sourceLocationId,
                'to_location' => $destinationId,
                'quantity' => $quantity,
                'reason' => $reason,
                'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null,
                'transfer_date' => $transferDate,
                'user' => $userId,
            ]);
            $transferId = (int) $insert->fetchColumn();
            $batchColumn=$stockType==='component'?'component_batch_id':'finished_pcb_batch_id';
            $debit=$pdo->prepare('UPDATE stock_location_balances SET available_quantity=available_quantity-:quantity,updated_at=CURRENT_TIMESTAMP WHERE '.$batchColumn.'=:batch AND storage_location_id=:location AND available_quantity>=:minimum');
            $debit->execute(['quantity'=>$quantity,'batch'=>$batchId,'location'=>$sourceLocationId,'minimum'=>$quantity]);if($debit->rowCount()!=1) throw new RuntimeException('Source stock changed.');
            $credit=$pdo->prepare('INSERT INTO stock_location_balances ('.$batchColumn.',storage_location_id,available_quantity) VALUES (:batch,:location,:quantity) ON CONFLICT ('.$batchColumn.',storage_location_id) WHERE '.$batchColumn.' IS NOT NULL DO UPDATE SET available_quantity=stock_location_balances.available_quantity+EXCLUDED.available_quantity,updated_at=CURRENT_TIMESTAMP');
            $credit->execute(['batch'=>$batchId,'location'=>$destinationId,'quantity'=>$quantity]);
            if($stockType==='component'){ $component=$pdo->prepare('SELECT component_id FROM inventory_batches WHERE id=:id');$component->execute(['id'=>$batchId]);$pdo->prepare("INSERT INTO stock_movements (batch_id,component_id,movement_type,quantity,reference_type,reference_id,from_location_id,to_location_id,reason,performed_by,approved_by) VALUES (:batch,:component,'transfer',:quantity,'stock_transfer',:reference,:from,:to,:reason,:user,:user)")->execute(['batch'=>$batchId,'component'=>$component->fetchColumn(),'quantity'=>$quantity,'reference'=>$transferId,'from'=>$sourceLocationId,'to'=>$destinationId,'reason'=>$reason,'user'=>$userId]); }
            else {$pdo->prepare("INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id,movement_type,quantity,reference_type,reference_id,from_location_id,to_location_id,reason,performed_by,approved_by) VALUES (:batch,'transfer',:quantity,'stock_transfer',:reference,:from,:to,:reason,:user,:user)")->execute(['batch'=>$batchId,'quantity'=>$quantity,'reference'=>$transferId,'from'=>$sourceLocationId,'to'=>$destinationId,'reason'=>$reason,'user'=>$userId]);}
            $pdo->prepare("UPDATE stock_transfer_register SET approved_by=:user,approved_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['user'=>$userId,'id'=>$transferId]);
            $history=$pdo->prepare('INSERT INTO stock_transfer_history (stock_transfer_id, old_status, new_status, note, changed_by) VALUES (:id, NULL, \'approved\', :note, :user)');$history->execute(['id'=>$transferId,'note'=>'Direct transfer.','user'=>$userId]);
            log_activity($pdo, $userId, 'stock_transfer_recorded', 'Stock Transfers', 'Recorded transfer ' . $reference . ' directly.');
            $pdo->commit();
            set_flash('success', 'Stock transfer recorded directly.');
            redirect('inventory/transfers.php');
        }

        throw new InvalidArgumentException('The approval workflow has been removed. Submit transfers directly.');

        if (!$isAdmin) throw new InvalidArgumentException('Only administrators can decide stock transfers.');
        $transferId = filter_var($_POST['transfer_id'] ?? null, FILTER_VALIDATE_INT);
        if ($transferId === false || $transferId === null || $transferId < 1) throw new InvalidArgumentException('Choose a valid stock transfer.');
        $lock = $pdo->prepare('SELECT * FROM stock_transfer_register WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $transferId]);
        $transfer = $lock->fetch();
        if (!$transfer || $transfer['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted transfers can be decided.');
        if ((int) $transfer['created_by'] === $userId) throw new InvalidArgumentException('A user cannot approve their own stock transfer.');
        $note = trim((string) ($_POST['decision_note'] ?? ''));

        if ($action === 'approve') {
            $stockType = $transfer['component_batch_id'] !== null ? 'component' : 'finished_pcb';
            $batchId = (int) ($stockType === 'component' ? $transfer['component_batch_id'] : $transfer['finished_pcb_batch_id']);
            $batchColumn = $stockType === 'component' ? 'component_batch_id' : 'finished_pcb_batch_id';
            $source = $pdo->prepare('SELECT available_quantity FROM stock_location_balances WHERE ' . $batchColumn . ' = :batch AND storage_location_id = :location FOR UPDATE');
            $source->execute(['batch' => $batchId, 'location' => $transfer['from_location_id']]);
            $available = $source->fetchColumn();
            if ($available === false || (float) $available + 0.00005 < (float) $transfer['quantity']) {
                throw new InvalidArgumentException('The source location no longer has enough available stock.');
            }
            $debit = $pdo->prepare('UPDATE stock_location_balances SET available_quantity = available_quantity - :quantity, updated_at = CURRENT_TIMESTAMP WHERE ' . $batchColumn . ' = :batch AND storage_location_id = :location AND available_quantity >= :minimum');
            $debit->execute(['quantity' => $transfer['quantity'], 'batch' => $batchId, 'location' => $transfer['from_location_id'], 'minimum' => $transfer['quantity']]);
            if ($debit->rowCount() !== 1) throw new RuntimeException('Source stock changed; retry the approval.');
            $credit = $pdo->prepare(
                'INSERT INTO stock_location_balances (' . $batchColumn . ', storage_location_id, available_quantity)
                 VALUES (:batch, :location, :quantity)
                 ON CONFLICT (' . $batchColumn . ', storage_location_id) WHERE ' . $batchColumn . ' IS NOT NULL
                 DO UPDATE SET available_quantity = stock_location_balances.available_quantity + EXCLUDED.available_quantity,
                               updated_at = CURRENT_TIMESTAMP'
            );
            $credit->execute(['batch' => $batchId, 'location' => $transfer['to_location_id'], 'quantity' => $transfer['quantity']]);

            if ($stockType === 'component') {
                $componentQuery = $pdo->prepare('SELECT component_id FROM inventory_batches WHERE id = :id');
                $componentQuery->execute(['id' => $batchId]);
                $movement = $pdo->prepare("INSERT INTO stock_movements (batch_id, component_id, movement_type, quantity, reference_type, reference_id, from_location_id, to_location_id, reason, performed_by, approved_by) VALUES (:batch, :component, 'transfer', :quantity, 'stock_transfer', :reference, :from_location, :to_location, :reason, :user, :user)");
                $movement->execute(['batch' => $batchId, 'component' => $componentQuery->fetchColumn(), 'quantity' => $transfer['quantity'], 'reference' => $transferId, 'from_location' => $transfer['from_location_id'], 'to_location' => $transfer['to_location_id'], 'reason' => $transfer['reason'], 'user' => $userId]);
            } else {
                $movement = $pdo->prepare("INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id, movement_type, quantity, reference_type, reference_id, from_location_id, to_location_id, reason, performed_by, approved_by) VALUES (:batch, 'transfer', :quantity, 'stock_transfer', :reference, :from_location, :to_location, :reason, :user, :user)");
                $movement->execute(['batch' => $batchId, 'quantity' => $transfer['quantity'], 'reference' => $transferId, 'from_location' => $transfer['from_location_id'], 'to_location' => $transfer['to_location_id'], 'reason' => $transfer['reason'], 'user' => $userId]);
            }
            $update = $pdo->prepare("UPDATE stock_transfer_register SET status='approved', approved_by=:user, approved_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE id=:id");
            $update->execute(['user' => $userId, 'id' => $transferId]);
            $history = $pdo->prepare('INSERT INTO stock_transfer_history (stock_transfer_id, old_status, new_status, note, changed_by) VALUES (:id, \'submitted\', \'approved\', :note, :user)');
            $history->execute(['id' => $transferId, 'note' => $note ?: null, 'user' => $userId]);
            log_activity($pdo, $userId, 'stock_transfer_approved', 'Stock Transfers', 'Approved transfer ' . $transfer['transfer_reference'] . '.');
        } elseif ($action === 'reject') {
            if ($note === '') throw new InvalidArgumentException('Provide a reason for rejecting the transfer.');
            $update = $pdo->prepare("UPDATE stock_transfer_register SET status='rejected', approved_by=:user, approved_at=CURRENT_TIMESTAMP, rejection_reason=:reason, updated_at=CURRENT_TIMESTAMP WHERE id=:id");
            $update->execute(['user' => $userId, 'reason' => $note, 'id' => $transferId]);
            $history = $pdo->prepare('INSERT INTO stock_transfer_history (stock_transfer_id, old_status, new_status, note, changed_by) VALUES (:id, \'submitted\', \'rejected\', :note, :user)');
            $history->execute(['id' => $transferId, 'note' => $note, 'user' => $userId]);
            log_activity($pdo, $userId, 'stock_transfer_rejected', 'Stock Transfers', 'Rejected transfer ' . $transfer['transfer_reference'] . '.');
        } else {
            throw new InvalidArgumentException('Choose approve or reject.');
        }
        $pdo->commit();
        set_flash('success', $action === 'approve' ? 'Transfer approved; stock moved between locations without changing total batch quantity.' : 'Transfer rejected; stock was unchanged.');
        redirect('inventory/transfers.php');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The transfer could not be completed. No stock change was committed.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The transfer could not be completed. No stock change was committed.';
    }
}

$statusFilter = (string) ($_GET['status'] ?? '');
$where = in_array($statusFilter, ['submitted', 'approved', 'rejected'], true) ? ' WHERE t.status = :status' : '';
$count = $pdo->prepare('SELECT count(*) FROM stock_transfer_register t' . $where);
if ($where !== '') $count->execute(['status' => $statusFilter]); else $count->execute();
$total = (int) $count->fetchColumn();
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$list = $pdo->prepare(
    'SELECT t.*, creator.name AS creator_name, approver.name AS approver_name,
            COALESCE(c.component_code || \' · \' || c.name, m.model_code || \' · \' || v.version_number) AS item_name,
            COALESCE(b.lot_number, fb.batch_number) AS batch_number,
            src.location_code AS source_code, src.name AS source_name,
            dst.location_code AS destination_code, dst.name AS destination_name
     FROM stock_transfer_register t
     LEFT JOIN inventory_batches b ON b.id = t.component_batch_id
     LEFT JOIN components c ON c.id = b.component_id
     LEFT JOIN finished_pcb_batches fb ON fb.id = t.finished_pcb_batch_id
     LEFT JOIN pcb_versions v ON v.id = fb.pcb_version_id
     LEFT JOIN pcb_models m ON m.id = v.model_id
     JOIN storage_locations src ON src.id = t.from_location_id
     JOIN storage_locations dst ON dst.id = t.to_location_id
     JOIN users creator ON creator.id = t.created_by
     LEFT JOIN users approver ON approver.id = t.approved_by' . $where . '
     ORDER BY t.created_at DESC, t.id DESC LIMIT :limit OFFSET :offset'
);
if ($where !== '') $list->bindValue(':status', $statusFilter);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT);
$list->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$list->execute();
$transfers = $list->fetchAll();
$historyByTransfer = [];
if ($transfers !== []) {
    $ids = array_column($transfers, 'id');
    $holders = [];
    $params = [];
    foreach ($ids as $index => $id) {
        $holders[] = ':id' . $index;
        $params['id' . $index] = $id;
    }
    $history = $pdo->prepare('SELECT h.stock_transfer_id, h.old_status, h.new_status, h.note, h.created_at, u.name AS changed_by FROM stock_transfer_history h JOIN users u ON u.id=h.changed_by WHERE h.stock_transfer_id IN (' . implode(',', $holders) . ') ORDER BY h.id DESC');
    $history->execute($params);
    foreach ($history->fetchAll() as $row) $historyByTransfer[$row['stock_transfer_id']][] = $row;
}
$sourceBalances = $pdo->query(
    "SELECT 'component' AS stock_type, b.id AS batch_id, l.storage_location_id,
            c.component_code || ' · ' || c.name AS item_name, b.lot_number AS batch_number,
             l.available_quantity, c.unit, loc.location_code, loc.name AS location_name
     FROM stock_location_balances l
     JOIN inventory_batches b ON b.id=l.component_batch_id
     JOIN components c ON c.id=b.component_id
         JOIN storage_locations loc ON loc.id=l.storage_location_id
     WHERE l.available_quantity > 0
     UNION ALL
     SELECT 'finished_pcb', b.id, l.storage_location_id,
             m.model_code || ' · ' || v.version_number,
             b.batch_number, l.available_quantity, u.symbol, loc.location_code, loc.name
     FROM stock_location_balances l
     JOIN finished_pcb_batches b ON b.id=l.finished_pcb_batch_id
     JOIN pcb_versions v ON v.id=b.pcb_version_id
     JOIN pcb_models m ON m.id=v.model_id
     JOIN units_of_measure u ON u.id=b.unit_id
    JOIN storage_locations loc ON loc.id=l.storage_location_id
     WHERE l.available_quantity > 0
     ORDER BY item_name, batch_number"
)->fetchAll();
$locations = $pdo->query('SELECT id, location_code, name FROM storage_locations WHERE is_active=TRUE ORDER BY name')->fetchAll();
render_layout_start('Stock Transfers', 'stock_transfers');
?>
<div class="page-heading"><div><h1>Stock Transfers</h1><p>Move available component or finished-PCB stock between storage locations.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit transfer</h2>
<?php if ($sourceBalances === [] || count($locations) < 2): ?><div class="empty-state p-0"><div><strong>Stock locations required</strong><span>Transferable stock needs a location balance and at least two active locations.</span></div></div><?php else: ?>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="submit">
<div class="col-md-3"><label class="form-label">Transfer date</label><input class="form-control" type="date" name="transfer_date" value="<?= e(date('Y-m-d')) ?>" required></div>
<div class="col-md-6"><label class="form-label">Batch at source location</label><select class="form-select" name="source_balance" required><option value="">Select stock</option><?php foreach ($sourceBalances as $balance): ?><option value="<?= e($balance['stock_type']) ?>:<?= e($balance['batch_id']) ?>:<?= e($balance['storage_location_id']) ?>"><?= e($balance['stock_type'] === 'component' ? 'Component' : 'Finished PCB') ?> · <?= e($balance['item_name']) ?> · <?= e($balance['batch_number']) ?> · <?= e($balance['available_quantity']) ?> <?= e($balance['unit']) ?> at <?= e($balance['location_code']) ?> · <?= e($balance['location_name']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-3"><label class="form-label">Destination</label><select class="form-select" name="to_location_id" required><option value="">Select location</option><?php foreach ($locations as $location): ?><option value="<?= e($location['id']) ?>"><?= e($location['location_code']) ?> · <?= e($location['name']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-3"><label class="form-label">Quantity</label><input class="form-control" type="number" name="quantity" min="0.0001" step="0.0001" required></div><div class="col-md-6"><label class="form-label">Reason</label><input class="form-control" name="reason" maxlength="2000" required></div><div class="col-md-3"><label class="form-label">Remarks</label><input class="form-control" name="remarks"></div><div class="col-12"><button class="btn btn-primary" type="submit">Submit transfer</button></div></form>
<?php endif; ?></section>
<section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-10"><label class="visually-hidden" for="transferStatus">Status</label><select class="form-select" id="transferStatus" name="status"><option value="">All transfer statuses</option><?php foreach (['submitted','approved','rejected'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit">Filter</button></div></form>
<div class="table-wrap"><table class="table"><thead><tr><th>Transfer</th><th>Date</th><th>Item / batch</th><th>From</th><th>To</th><th>Quantity</th><th>Requested by</th><th>Status / decision</th><th>History / action</th></tr></thead><tbody>
<?php foreach ($transfers as $transfer): ?><tr><td><?= e($transfer['transfer_reference']) ?></td><td><?= e($transfer['transfer_date']) ?></td><td><?= e($transfer['item_name']) ?><span class="d-block small text-secondary"><?= e($transfer['batch_number']) ?></span></td><td><?= e($transfer['source_code']) ?> · <?= e($transfer['source_name']) ?></td><td><?= e($transfer['destination_code']) ?> · <?= e($transfer['destination_name']) ?></td><td><?= e($transfer['quantity']) ?></td><td><?= e($transfer['creator_name']) ?></td><td><?= e($transfer['status']) ?><?php if ($transfer['approver_name']): ?><span class="d-block small text-secondary">by <?= e($transfer['approver_name']) ?></span><?php endif; ?></td><td>
<details><summary>History</summary><ul class="small ps-3 mb-0"><?php foreach ($historyByTransfer[$transfer['id']] ?? [] as $event): ?><li><?= e($event['new_status']) ?> · <?= e($event['changed_by']) ?> · <?= e($event['created_at']) ?><?= $event['note'] ? ': ' . e($event['note']) : '' ?></li><?php endforeach; ?></ul></details>
<?php if ($isAdmin && $transfer['status'] === 'submitted' && (int) $transfer['created_by'] !== $userId): ?><form method="post" class="d-grid gap-2 mt-2"><?= csrf_field() ?><input type="hidden" name="transfer_id" value="<?= e($transfer['id']) ?>"><input class="form-control form-control-sm" name="decision_note" maxlength="1000" placeholder="Decision note"><button class="btn btn-sm btn-primary" name="action" value="approve">Approve</button><button class="btn btn-sm btn-outline-danger" name="action" value="reject" formaction="">Reject</button></form><?php endif; ?></td></tr><?php endforeach; ?>
<?php if ($transfers === []): ?><tr><td colspan="9" class="text-secondary p-3">No stock transfers match the selected filter.</td></tr><?php endif; ?>
</tbody></table></div>
<?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page - 1) * $perPage + 1) ?>–<?= e(min($page * $perPage, $total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?status=<?= rawurlencode($statusFilter) ?>&page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page * $perPage < $total): ?><a class="btn btn-sm btn-outline-secondary" href="?status=<?= rawurlencode($statusFilter) ?>&page=<?= $page + 1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php render_layout_end(); ?>
