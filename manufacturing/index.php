<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/qc.php';
require_once dirname(__DIR__) . '/includes/production_stock.php';
require_login();

$isAdmin = true; // Employees share full operational permissions with Admin.
$userId = (int) current_user()['id'];
$error = '';

function production_valid_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($action === 'create') {
            $startDate = trim((string) ($_POST['planned_start_date'] ?? '')) ?: null;
            $completionDate = trim((string) ($_POST['planned_completion_date'] ?? '')) ?: null;
            if (($startDate !== null && !production_valid_date($startDate)) || ($completionDate !== null && !production_valid_date($completionDate))
                || ($startDate !== null && $completionDate !== null && $completionDate < $startDate)) {
                throw new InvalidArgumentException('Choose valid planned dates.');
            }
            $submittedItems = $_POST['items'] ?? null;
            $items = [];
            if (is_array($submittedItems)) {
                foreach ($submittedItems as $submittedItem) {
                    if (!is_array($submittedItem)) continue;
                    $versionId = filter_var($submittedItem['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
                    $bomId = filter_var($submittedItem['bom_revision_id'] ?? null, FILTER_VALIDATE_INT);
                    $quantity = trim((string) ($submittedItem['quantity_planned'] ?? ''));
                    if ($versionId === false || $bomId === false || $versionId < 1 || $bomId < 1
                        || !is_numeric($quantity) || (float) $quantity <= 0 || (float) $quantity >= 100000000000000) continue;
                    $items[] = ['version' => $versionId, 'bom' => $bomId, 'quantity' => $quantity];
                }
            }
            if ($items === []) {
                $versionId = filter_var($_POST['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
                $bomId = filter_var($_POST['bom_revision_id'] ?? null, FILTER_VALIDATE_INT);
                $quantity = trim((string) ($_POST['quantity_planned'] ?? ''));
                if ($versionId === false || $bomId === false || $versionId < 1 || $bomId < 1
                    || !is_numeric($quantity) || (float) $quantity <= 0 || (float) $quantity >= 100000000000000) {
                    throw new InvalidArgumentException('Choose at least one PCB version, active BOM, and positive quantity.');
                }
                $items[] = ['version' => $versionId, 'bom' => $bomId, 'quantity' => $quantity];
            }
            $legacyUnitId = (int) ($pdo->query('SELECT id FROM units_of_measure WHERE is_active=TRUE ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
            foreach ($items as &$itemData) {
                if ((int) $itemData['bom'] < 1) {
                    $latestBom = $pdo->prepare("SELECT id FROM bom_revisions WHERE pcb_version_id=:version AND status='active' AND is_active=TRUE ORDER BY revision_number DESC,id DESC LIMIT 1");
                    $latestBom->execute(['version' => $itemData['version']]);
                    $itemData['bom'] = (int) $latestBom->fetchColumn();
                }
                $bomCheck = $pdo->prepare("SELECT id FROM bom_revisions WHERE id=:bom AND pcb_version_id=:version AND status='active' AND is_active=TRUE");
                $bomCheck->execute(['bom' => $itemData['bom'], 'version' => $itemData['version']]);
                if (!$bomCheck->fetchColumn()) throw new InvalidArgumentException('Production requires an active BOM for every selected PCB version.');
                $versionCheck = $pdo->prepare("SELECT id FROM pcb_versions WHERE id=:id AND status='active'");
                $versionCheck->execute(['id' => $itemData['version']]);
                if (!$versionCheck->fetchColumn()) throw new InvalidArgumentException('Production requires an active PCB version for every line.');
            }
            unset($itemData);

            $orderNumber = 'PO-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $order = $pdo->prepare("INSERT INTO production_orders (order_number,status,planned_start_date,planned_completion_date,purpose,notes,manufacturer_name,created_by) VALUES (:number,'approved',:start,:completion,:purpose,:notes,:manufacturer,:user) RETURNING id");
            $order->execute(['number' => $orderNumber, 'start' => $startDate, 'completion' => $completionDate, 'purpose' => trim((string) ($_POST['purpose'] ?? '')) ?: null, 'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null, 'manufacturer' => trim((string) ($_POST['manufacturer_name'] ?? '')) ?: null, 'user' => $userId]);
            $orderId = (int) $order->fetchColumn();
            $itemInsert = $pdo->prepare("INSERT INTO production_order_items (production_order_id,line_number,pcb_version_id,bom_revision_id,quantity_planned,unit_id,status) VALUES (:order,:line,:version,:bom,:quantity,:unit,'planned')");
            foreach ($items as $index => $itemData) {
                $itemInsert->execute(['order' => $orderId, 'line' => $index + 1, 'version' => $itemData['version'], 'bom' => $itemData['bom'], 'quantity' => $itemData['quantity'], 'unit' => $legacyUnitId]);
            }
            $pdo->prepare("INSERT INTO production_order_history (production_order_id,old_status,new_status,note,changed_by) VALUES (:id,NULL,'approved','Production order entered directly; approval workflow removed.',:user)")->execute(['id' => $orderId, 'user' => $userId]);
            log_activity($pdo, $userId, 'production_order_recorded', 'Manufacturing', 'Recorded production order ' . $orderNumber . ' directly with ' . count($items) . ' line(s).');
            $pdo->commit();
            set_flash('success', 'Production order recorded directly.');
            redirect('manufacturing/index.php?view=' . $orderId);
        }

        if (in_array($action,['approve','reject'],true)) throw new InvalidArgumentException('The approval workflow has been removed. Production orders are recorded directly.');
        $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
        if ($orderId === false || $orderId === null || $orderId < 1) throw new InvalidArgumentException('Choose a valid production order.');
        $orderLock = $pdo->prepare('SELECT * FROM production_orders WHERE id=:id FOR UPDATE');
        $orderLock->execute(['id' => $orderId]);
        $order = $orderLock->fetch();
        if (!$order) throw new InvalidArgumentException('Production order not found.');
        $itemQuery = $pdo->prepare('SELECT * FROM production_order_items WHERE production_order_id=:id ORDER BY line_number FOR UPDATE');
        $itemQuery->execute(['id' => $orderId]);
        $orderItemsForAction = $itemQuery->fetchAll();
        if ($orderItemsForAction === []) throw new InvalidArgumentException('Production order has no item.');
        $orderItem = $orderItemsForAction[0];
        $postedItemId = filter_var($_POST['production_order_item_id'] ?? null, FILTER_VALIDATE_INT);
        if (in_array($action, ['record_output','record_consumption','record_disposition','sync_consumption'], true) && $postedItemId !== false && $postedItemId !== null) {
            $matchedItem = null;
            foreach ($orderItemsForAction as $candidate) if ((int) $candidate['id'] === (int) $postedItemId) $matchedItem = $candidate;
            if (!$matchedItem) throw new InvalidArgumentException('Production line does not belong to this order.');
            $orderItem = $matchedItem;
        }
        $note = trim((string) ($_POST['decision_note'] ?? ''));

        if ($action === 'edit_line') {
            if ($order['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted production orders can be edited.');
            if ((int) $order['created_by'] !== $userId && !$isAdmin) throw new InvalidArgumentException('Only the creator or an administrator can edit this production order.');
            $itemId = filter_var($_POST['production_order_item_id'] ?? null, FILTER_VALIDATE_INT);
            $versionId = filter_var($_POST['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
            $bomId = filter_var($_POST['bom_revision_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = trim((string) ($_POST['quantity_planned'] ?? ''));
            if ($itemId === false || $itemId === null || $versionId === false || $bomId === false
                || !is_numeric($quantity) || (float) $quantity <= 0) throw new InvalidArgumentException('Choose valid values for the production line.');
            $belongs = $pdo->prepare('SELECT id FROM production_order_items WHERE id=:item AND production_order_id=:order');
            $belongs->execute(['item' => $itemId, 'order' => $orderId]);
            if (!$belongs->fetchColumn()) throw new InvalidArgumentException('Production line does not belong to this order.');
            $bomCheck = $pdo->prepare("SELECT id FROM bom_revisions WHERE id=:bom AND pcb_version_id=:version AND status='active' AND is_active=TRUE");
            $bomCheck->execute(['bom' => $bomId, 'version' => $versionId]);
            if (!$bomCheck->fetchColumn()) throw new InvalidArgumentException('Select an active BOM matching the PCB version.');
            $legacyUnitId = (int) ($pdo->query('SELECT id FROM units_of_measure WHERE is_active=TRUE ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
            $pdo->prepare('UPDATE production_order_items SET pcb_version_id=:version,bom_revision_id=:bom,quantity_planned=:quantity,unit_id=:unit,updated_at=CURRENT_TIMESTAMP WHERE id=:id')
                ->execute(['version' => $versionId, 'bom' => $bomId, 'quantity' => $quantity, 'unit' => $legacyUnitId, 'id' => $itemId]);
            $pdo->prepare("INSERT INTO production_order_history (production_order_id,old_status,new_status,note,changed_by) VALUES (:id,'submitted','submitted','Production line edited.',:user)")->execute(['id' => $orderId, 'user' => $userId]);
            log_activity($pdo, $userId, 'production_order_line_edited', 'Manufacturing', 'Edited line ' . $itemId . ' for production order ' . $order['order_number'] . '.');
        } elseif ($action === 'edit') {
            if ($order['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted production orders can be edited.');
            if ((int) $order['created_by'] !== $userId && !$isAdmin) throw new InvalidArgumentException('Only the creator or an administrator can edit this production order.');
            $versionId = filter_var($_POST['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
            $bomId = filter_var($_POST['bom_revision_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = trim((string) ($_POST['quantity_planned'] ?? ''));
            $startDate = trim((string) ($_POST['planned_start_date'] ?? '')) ?: null;
            $completionDate = trim((string) ($_POST['planned_completion_date'] ?? '')) ?: null;
            if ($versionId === false || $versionId === null || $versionId < 1 || $bomId === false || $bomId === null || $bomId < 1
                 || !is_numeric($quantity) || (float) $quantity <= 0
                || (float) $quantity >= 100000000000000 || ($startDate !== null && !production_valid_date($startDate))
                || ($completionDate !== null && !production_valid_date($completionDate))
                || ($startDate !== null && $completionDate !== null && $completionDate < $startDate)) {
                throw new InvalidArgumentException('Choose a PCB version, active matching BOM and positive quantity, and valid planned dates.');
            }
            $bomCheck = $pdo->prepare("SELECT id FROM bom_revisions WHERE id=:bom AND pcb_version_id=:version AND status='active' AND is_active=TRUE");
            $bomCheck->execute(['bom' => $bomId, 'version' => $versionId]);
            if (!$bomCheck->fetchColumn()) throw new InvalidArgumentException('Production requires an active BOM for the selected PCB version.');
            $versionCheck = $pdo->prepare("SELECT id FROM pcb_versions WHERE id=:id AND status='active'");
            $versionCheck->execute(['id' => $versionId]);
            if (!$versionCheck->fetchColumn()) throw new InvalidArgumentException('Production requires an active PCB version.');
                        $pdo->prepare('UPDATE production_orders SET planned_start_date=:start,planned_completion_date=:completion,purpose=:purpose,notes=:notes,manufacturer_name=:manufacturer,updated_at=CURRENT_TIMESTAMP WHERE id=:id')
                ->execute(['start' => $startDate, 'completion' => $completionDate, 'purpose' => trim((string) ($_POST['purpose'] ?? '')) ?: null, 'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null, 'manufacturer' => trim((string) ($_POST['manufacturer_name'] ?? '')) ?: null, 'id' => $orderId]);
            $legacyUnitId = (int) ($pdo->query('SELECT id FROM units_of_measure WHERE is_active=TRUE ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
            $pdo->prepare('UPDATE production_order_items SET pcb_version_id=:version,bom_revision_id=:bom,quantity_planned=:quantity,unit_id=:unit,updated_at=CURRENT_TIMESTAMP WHERE id=:id')
                ->execute(['version' => $versionId, 'bom' => $bomId, 'quantity' => $quantity, 'unit' => $legacyUnitId, 'id' => $orderItem['id']]);
            $pdo->prepare("INSERT INTO production_order_history (production_order_id,old_status,new_status,note,changed_by) VALUES (:id,'submitted','submitted','Production order details edited.',:user)")
                ->execute(['id' => $orderId, 'user' => $userId]);
            log_activity($pdo, $userId, 'production_order_edited', 'Manufacturing', 'Edited production order ' . $order['order_number'] . '.');
        } elseif ($action === 'cancel') {
            if (!in_array($order['status'], ['submitted', 'approved'], true)) throw new InvalidArgumentException('Only submitted or approved production orders can be cancelled.');
            if (!$isAdmin && (int) $order['created_by'] !== $userId) throw new InvalidArgumentException('Only the creator or an administrator can cancel this production order.');

            $linkedIssues = $pdo->prepare('SELECT count(*) FROM material_issue_items mi JOIN production_order_items poi ON poi.id=mi.production_order_item_id WHERE poi.production_order_id=:order');
            $linkedIssues->execute(['order' => $orderId]);
            if ((int) $linkedIssues->fetchColumn() > 0) throw new InvalidArgumentException('Cancel the linked material issue requests before cancelling this production order.');
            $cancelReason = trim((string) ($_POST['decision_note'] ?? ''));
            if ($cancelReason === '') throw new InvalidArgumentException('Provide a reason for cancelling the production order.');
            $pdo->prepare("UPDATE production_orders SET status='cancelled',rejection_reason=:reason,updated_at=CURRENT_TIMESTAMP WHERE id=:id")
                ->execute(['reason' => $cancelReason, 'id' => $orderId]);
            $pdo->prepare("UPDATE production_order_items SET status='cancelled',updated_at=CURRENT_TIMESTAMP WHERE production_order_id=:id")
                ->execute(['id' => $orderId]);
            $pdo->prepare('INSERT INTO production_order_history (production_order_id,old_status,new_status,note,changed_by) VALUES (:id,:old,\'cancelled\',:note,:user)')
                ->execute(['id' => $orderId, 'old' => $order['status'], 'note' => $cancelReason, 'user' => $userId]);
            log_activity($pdo, $userId, 'production_order_cancelled', 'Manufacturing', 'Cancelled production order ' . $order['order_number'] . '.');
        } elseif (in_array($action, ['approve', 'reject'], true)) {
            if (!$isAdmin) throw new InvalidArgumentException('Only administrators can decide production orders.');
            if ($order['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted production orders can be decided.');
            if ((int) $order['created_by'] === $userId) throw new InvalidArgumentException('A user cannot approve their own production order.');
            if ($action === 'reject' && $note === '') throw new InvalidArgumentException('Provide a reason for rejecting the production order.');
            $newStatus = $action === 'approve' ? 'approved' : 'rejected';
            $update = $pdo->prepare('UPDATE production_orders SET status=:status, approved_by=:user, approved_at=CURRENT_TIMESTAMP, rejection_reason=:reason, updated_at=CURRENT_TIMESTAMP WHERE id=:id');
            $update->execute(['status' => $newStatus, 'user' => $userId, 'reason' => $action === 'reject' ? $note : null, 'id' => $orderId]);
            $pdo->prepare('INSERT INTO production_order_history (production_order_id,old_status,new_status,note,changed_by) VALUES (:id,:old,:new,:note,:user)')->execute(['id' => $orderId, 'old' => 'submitted', 'new' => $newStatus, 'note' => $note ?: null, 'user' => $userId]);
            log_activity($pdo, $userId, 'production_order_' . $newStatus, 'Manufacturing', ucfirst($newStatus) . ' production order ' . $order['order_number'] . '.');
        } elseif ($action === 'start') {
            if ($order['status'] !== 'approved') throw new InvalidArgumentException('Only approved production orders can enter production.');
            $shortages = $pdo->prepare(
                'SELECT c.component_code, c.name,
                        bi.required_quantity * oi.quantity_planned AS required_quantity,
                        COALESCE(issued.quantity_issued,0) AS issued_quantity
                 FROM bom_items bi JOIN components c ON c.id=bi.component_id
                 JOIN production_order_items oi ON oi.bom_revision_id=bi.bom_revision_id
                 LEFT JOIN LATERAL (
                     SELECT SUM(mi.quantity_issued-mi.quantity_returned-mi.quantity_rejected) AS quantity_issued FROM material_issue_items mi
                     WHERE mi.production_order_item_id=oi.id AND mi.component_id=bi.component_id AND mi.status=\'approved\'
                 ) issued ON TRUE
                 WHERE oi.id=:item'
            );
            foreach ($orderItemsForAction as $line) {
                require_qc_release($pdo, 'in_process', 'production_order_item_id', (int) $line['id']);
                $shortages->execute(['item' => $line['id']]);
                foreach ($shortages->fetchAll() as $requirement) {
                    if ((float) $requirement['issued_quantity'] + 0.00005 < (float) $requirement['required_quantity']) {
                        throw new InvalidArgumentException('Required approved material issue is incomplete for line ' . $line['line_number'] . ': ' . $requirement['component_code'] . ' ' . $requirement['name'] . '.');
                    }
                }
            }
            $pdo->prepare("UPDATE production_orders SET status='in_progress',actual_start_at=COALESCE(actual_start_at,CURRENT_TIMESTAMP),updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['id' => $orderId]);
            $pdo->prepare("UPDATE production_order_items SET status='in_progress',updated_at=CURRENT_TIMESTAMP WHERE production_order_id=:id AND status='planned'")->execute(['id' => $orderId]);
            $pdo->prepare("INSERT INTO production_order_history (production_order_id,old_status,new_status,note,changed_by) VALUES (:id,'approved','in_progress',:note,:user)")->execute(['id' => $orderId, 'note' => $note ?: null, 'user' => $userId]);
            log_activity($pdo, $userId, 'production_started', 'Manufacturing', 'Started production order ' . $order['order_number'] . ' across ' . count($orderItemsForAction) . ' line(s).');
        } elseif ($action === 'record_output') {
            if ($order['status'] !== 'in_progress') throw new InvalidArgumentException('Start an approved production order before recording output.');
            $batchNumber = strtoupper(trim((string) ($_POST['batch_number'] ?? '')));
            $quantity = trim((string) ($_POST['quantity_completed'] ?? ''));
            $locationId = null;
            $operatorId = filter_var($_POST['operator_id'] ?? null, FILTER_VALIDATE_INT);
            $manufacturingDate = trim((string) ($_POST['manufacturing_date'] ?? ''));
            $serialText = trim((string) ($_POST['device_serials'] ?? ''));
            if (!preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,119}\z/', $batchNumber) || !is_numeric($quantity) || (float) $quantity <= 0 || floor((float) $quantity) !== (float) $quantity
                || !production_valid_date($manufacturingDate)
                || $operatorId === false || $operatorId === null) {
                throw new InvalidArgumentException('Enter a unique output batch, whole-device quantity, manufacturing date, and operator.');
            }
            $remaining = (float) $orderItem['quantity_planned'] - (float) $orderItem['quantity_completed'];
            if ((float) $quantity > $remaining + 0.00005) throw new InvalidArgumentException('Output cannot exceed the remaining planned quantity.');
            $serials = preg_split('/\R/u', $serialText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $serials = array_map(static fn(string $serial): string => trim($serial), $serials);
            if (count($serials) !== (int) $quantity || count(array_unique($serials)) !== count($serials)) {
                throw new InvalidArgumentException('Enter exactly one distinct, manually assigned device serial per completed device.');
            }
            foreach ($serials as $serial) if ($serial === '' || strlen($serial) > 160) throw new InvalidArgumentException('Device serials must be 1-160 characters.');
            $operator = $pdo->prepare('SELECT id FROM users WHERE id=:id AND is_active=TRUE');
            $operator->execute(['id' => $operatorId]);
            if (!$operator->fetchColumn()) throw new InvalidArgumentException('Choose an active operator.');
            $requiresFinishedQc = qc_scope_has_required_stages($pdo, 'finished_pcb');
            $initialAvailable = $requiresFinishedQc ? '0' : $quantity;
            $initialReserved = $requiresFinishedQc ? $quantity : '0';
            $batch = $pdo->prepare("INSERT INTO finished_pcb_batches (batch_number,source_type,pcb_version_id,production_order_item_id,received_date,quantity_accepted,available_quantity,reserved_quantity,unit_id,has_individual_serials,is_qc_released,manufacturer_name,bom_revision_id,storage_location_id,created_by) VALUES (:batch,'manufactured',:version,:item,:date,:quantity,:available,:reserved,:unit,TRUE,:qc_released,:manufacturer,:bom,NULL,:user) RETURNING id");
            $batch->execute(['batch' => $batchNumber, 'version' => $orderItem['pcb_version_id'], 'item' => $orderItem['id'], 'date' => $manufacturingDate, 'quantity' => $quantity, 'available' => $initialAvailable, 'reserved' => $initialReserved, 'unit' => $orderItem['unit_id'], 'qc_released' => pg_bool(!$requiresFinishedQc), 'manufacturer' => $order['manufacturer_name'] ?? null, 'bom' => $orderItem['bom_revision_id'], 'user' => $userId]);
            $finishedBatchId = (int) $batch->fetchColumn();
            $pdo->prepare('INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id,movement_type,quantity,reference_type,reference_id,reason,performed_by,approved_by) VALUES (:batch,\'manufactured\',:quantity,\'production_order_item\',:item,\'Manufacturing output recorded.\',:user,:user)')->execute(['batch' => $finishedBatchId, 'quantity' => $quantity, 'item' => $orderItem['id'], 'user' => $userId]);
            $createdDeviceIds = [];
            foreach ($serials as $serial) {
                $device = $pdo->prepare('INSERT INTO device_serial_number_register (device_serial_number,production_order_item_id,status,registered_by,manufacturing_date,operator_id) VALUES (:serial,:item,\'assembled\',:user,:date,:operator) RETURNING id');
                $device->execute(['serial' => $serial, 'item' => $orderItem['id'], 'user' => $userId, 'date' => $manufacturingDate, 'operator' => $operatorId]);
                $deviceId = (int) $device->fetchColumn();
                $createdDeviceIds[] = $deviceId;
                $pcbSerial = $pdo->prepare('INSERT INTO pcb_serial_numbers (serial_number,finished_pcb_batch_id,status,created_by) VALUES (:serial,:batch,\'available\',:user) RETURNING id');
                $pcbSerial->execute(['serial'=>$serial,'batch'=>$finishedBatchId,'user'=>$userId]);
                $pcbSerialId=(int)$pcbSerial->fetchColumn();
                $pdo->prepare('UPDATE device_serial_number_register SET pcb_serial_number_id=:pcb,updated_at=CURRENT_TIMESTAMP WHERE id=:device')->execute(['pcb'=>$pcbSerialId,'device'=>$deviceId]);
                $pdo->prepare('INSERT INTO device_serial_history (device_serial_id,old_status,new_status,note,changed_by) VALUES (:id,NULL,\'assembled\',\'Device serial registered with manufacturing output.\',:user)')->execute(['id' => $deviceId, 'user' => $userId]);
            }
            // Automatically record actual component batch consumption against issued batches (FIFO)
            // without deducting Component Inventory stock again.
            production_record_bom_consumption(
                $pdo,
                $orderItem,
                $createdDeviceIds,
                $userId,
                'Auto-recorded on production completion for batch ' . $batchNumber . '.'
            );
            $completed = (float) $orderItem['quantity_completed'] + (float) $quantity;
            $itemStatus = $completed + 0.00005 >= (float) $orderItem['quantity_planned'] ? 'completed' : 'in_progress';
            $pdo->prepare('UPDATE production_order_items SET quantity_completed=:completed,status=:status,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['completed' => number_format($completed, 4, '.', ''), 'status' => $itemStatus, 'id' => $orderItem['id']]);
            $remainingLines = $pdo->prepare('SELECT count(*) FROM production_order_items WHERE production_order_id=:order AND quantity_completed + 0.00005 < quantity_planned');
            $remainingLines->execute(['order' => $orderId]);
            $allCompleted = (int) $remainingLines->fetchColumn() === 0;
            $newOrderStatus = $allCompleted ? 'completed' : 'in_progress';
            $pdo->prepare('UPDATE production_orders SET status=:status,actual_completion_at=CASE WHEN CAST(:finished AS BOOLEAN) THEN CURRENT_TIMESTAMP ELSE actual_completion_at END,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['status' => $newOrderStatus, 'finished' => pg_bool($allCompleted), 'id' => $orderId]);
            $pdo->prepare('INSERT INTO production_order_history (production_order_id,old_status,new_status,note,changed_by) VALUES (:id,:old,:new,:note,:user)')->execute(['id' => $orderId, 'old' => $order['status'], 'new' => $newOrderStatus, 'note' => 'Recorded batch ' . $batchNumber . ' quantity ' . $quantity . '.', 'user' => $userId]);
            log_activity($pdo, $userId, 'production_output_recorded', 'Manufacturing', 'Recorded output batch ' . $batchNumber . ' and component batch consumption for ' . $order['order_number'] . '.');
        } elseif ($action === 'sync_consumption') {
            $targetLines = $postedItemId ? [$orderItem] : $orderItemsForAction;
            $totalNewlyConsumed = 0.0;
            foreach ($targetLines as $targetLine) {
                $lineDeviceStmt = $pdo->prepare('SELECT id FROM device_serial_number_register WHERE production_order_item_id=:item ORDER BY id');
                $lineDeviceStmt->execute(['item' => (int) $targetLine['id']]);
                $lineDeviceIds = array_map(static fn(array $r): int => (int) $r['id'], $lineDeviceStmt->fetchAll());
                $syncResults = production_record_bom_consumption(
                    $pdo,
                    $targetLine,
                    $lineDeviceIds,
                    $userId,
                    'Synced from completed production order ' . $order['order_number'] . '.'
                );
                foreach ($syncResults as $res) {
                    $totalNewlyConsumed += (float) $res['newly_consumed'];
                }
            }
            if ($totalNewlyConsumed > 0.00005) {
                log_activity($pdo, $userId, 'component_batch_consumed', 'Manufacturing', 'Synced ' . number_format($totalNewlyConsumed, 4, '.', '') . ' consumed unit(s) for completed order ' . $order['order_number'] . '.');
            }
        } elseif ($action === 'record_consumption') {
            if ($order['status'] !== 'in_progress') throw new InvalidArgumentException('Actual component consumption can only be recorded during production.');
            $deviceId = filter_var($_POST['device_serial_id'] ?? null, FILTER_VALIDATE_INT);
            $allocationId = filter_var($_POST['outward_allocation_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = trim((string) ($_POST['quantity_used'] ?? ''));
            if ($deviceId === false || $deviceId === null || $allocationId === false || $allocationId === null || !is_numeric($quantity) || (float) $quantity <= 0) throw new InvalidArgumentException('Choose a device, approved component issue batch, and positive quantity.');
            $deviceLock = $pdo->prepare('SELECT id FROM device_serial_number_register WHERE id=:id AND production_order_item_id=:item FOR UPDATE');
            $deviceLock->execute(['id' => $deviceId, 'item' => $orderItem['id']]);
            if (!$deviceLock->fetchColumn()) throw new InvalidArgumentException('Device serial does not belong to this production order.');
            $allocationQuery = $pdo->prepare("SELECT a.id AS allocation_id,a.batch_id,a.quantity_issued,a.quantity_consumed,a.quantity_returned,a.quantity_rejected,mi.id AS issue_item_id,mi.component_id,mi.unit_id,mi.quantity_issued AS item_issued,mi.quantity_consumed AS item_consumed,mi.quantity_returned AS item_returned,mi.quantity_rejected AS item_rejected FROM outward_allocations a JOIN material_issue_items mi ON mi.id=a.material_issue_item_id JOIN material_outward o ON o.id=mi.material_outward_id WHERE a.id=:allocation AND mi.production_order_item_id=:item AND mi.status='approved' AND o.status='approved' FOR UPDATE OF a,mi");
            $allocationQuery->execute(['allocation' => $allocationId, 'item' => $orderItem['id']]);
            $allocation = $allocationQuery->fetch();
            if (!$allocation) throw new InvalidArgumentException('Select a batch allocation from an approved material issue for this production order.');
            $allocationRemaining = (float) $allocation['quantity_issued'] - (float) $allocation['quantity_consumed'] - (float) $allocation['quantity_returned'] - (float) $allocation['quantity_rejected'];
            $itemRemaining = (float) $allocation['item_issued'] - (float) $allocation['item_consumed'] - (float) $allocation['item_returned'] - (float) $allocation['item_rejected'];
            if ((float) $quantity > min($allocationRemaining, $itemRemaining) + 0.00005) throw new InvalidArgumentException('Actual consumption cannot exceed the issued quantity remaining for this batch.');
            $batchComponent = $pdo->prepare('SELECT component_id FROM inventory_batches WHERE id=:id');
            $batchComponent->execute(['id' => $allocation['batch_id']]);
            $componentId = (int) $batchComponent->fetchColumn();
            $usage = $pdo->prepare('INSERT INTO device_component_batch_usage (device_serial_id,material_issue_item_id,component_id,component_batch_id,quantity_used,unit_id,recorded_by) VALUES (:device,:issue,:component,:batch,:quantity,:unit,:user)');
            $usage->execute(['device' => $deviceId, 'issue' => $allocation['issue_item_id'], 'component' => $componentId, 'batch' => $allocation['batch_id'], 'quantity' => $quantity, 'unit' => $allocation['unit_id'], 'user' => $userId]);
            $pdo->prepare('UPDATE outward_allocations SET quantity_consumed=quantity_consumed+:quantity WHERE id=:id')->execute(['quantity' => $quantity, 'id' => $allocationId]);
            $pdo->prepare('UPDATE material_issue_items SET quantity_consumed=quantity_consumed+:quantity,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['quantity' => $quantity, 'id' => $allocation['issue_item_id']]);
            $pdo->prepare("INSERT INTO material_issue_batch_history (outward_allocation_id,event_type,quantity,note,changed_by) VALUES (:id,'consumed',:quantity,'Recorded against device serial.',:user)")->execute(['id' => $allocationId, 'quantity' => $quantity, 'user' => $userId]);
            log_activity($pdo, $userId, 'component_batch_consumed', 'Manufacturing', 'Recorded component batch consumption for production item ' . $orderItem['id'] . '.');
        } elseif ($action === 'record_disposition') {
            if (!$isAdmin) throw new InvalidArgumentException('Only administrators can approve material returns or rejection dispositions.');
            $allocationId = filter_var($_POST['outward_allocation_id'] ?? null, FILTER_VALIDATE_INT);
            $disposition = (string) ($_POST['disposition'] ?? '');
            $quantity = trim((string) ($_POST['quantity'] ?? ''));
            $locationId = null;
            $note = trim((string) ($_POST['disposition_note'] ?? ''));
            if ($allocationId === false || $allocationId === null || $allocationId < 1 || !in_array($disposition, ['returned','rejected'], true)
                || !is_numeric($quantity) || (float)$quantity <= 0 || $note === '') {
                throw new InvalidArgumentException('Choose a batch disposition, positive quantity, and reason.');
            }
            $allocationQuery = $pdo->prepare("SELECT a.*,mi.id AS issue_item_id,mi.production_order_item_id,mi.quantity_issued AS item_issued,mi.quantity_consumed AS item_consumed,mi.quantity_returned AS item_returned,mi.quantity_rejected AS item_rejected,mi.status AS item_status,mi.material_outward_id,o.requested_by,o.status AS outward_status FROM outward_allocations a JOIN material_issue_items mi ON mi.id=a.material_issue_item_id JOIN material_outward o ON o.id=mi.material_outward_id JOIN production_order_items poi ON poi.id=mi.production_order_item_id WHERE a.id=:allocation AND poi.production_order_id=:order FOR UPDATE OF a,mi,o");
            $allocationQuery->execute(['allocation' => $allocationId, 'order' => $orderId]);
            $allocation = $allocationQuery->fetch();
            if (!$allocation || $allocation['item_status'] !== 'approved' || $allocation['outward_status'] !== 'approved') throw new InvalidArgumentException('Select a batch allocation from an approved production issue.');
            $allocationRemaining = round((float)$allocation['quantity_issued'] - (float)$allocation['quantity_consumed'] - (float)$allocation['quantity_returned'] - (float)$allocation['quantity_rejected'], 4);
            $itemRemaining = round((float)$allocation['item_issued'] - (float)$allocation['item_consumed'] - (float)$allocation['item_returned'] - (float)$allocation['item_rejected'], 4);
            if ((float)$quantity > min($allocationRemaining,$itemRemaining) + 0.00005) throw new InvalidArgumentException('Disposition quantity exceeds the unused remaining quantity (' . number_format(max(0, min($allocationRemaining, $itemRemaining)), 4, '.', '') . ') for this batch.');
            if ($disposition === 'returned') {
                $batch = $pdo->prepare('SELECT id,component_id,storage_location_id,issued_quantity FROM inventory_batches WHERE id=:id FOR UPDATE');
                $batch->execute(['id'=>$allocation['batch_id']]);
                $batchRow = $batch->fetch();
                if (!$batchRow || (float)$batchRow['issued_quantity'] + 0.00005 < (float)$quantity) throw new InvalidArgumentException('Batch issued balance is insufficient for this return.');
                $pdo->prepare('UPDATE inventory_batches SET available_quantity=available_quantity+:quantity,issued_quantity=issued_quantity-:quantity,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['quantity'=>$quantity,'id'=>$allocation['batch_id']]);
                $returnLocId = null;
                $pdo->prepare("INSERT INTO stock_movements (batch_id,component_id,movement_type,quantity,reference_type,reference_id,to_location_id,reason,performed_by,approved_by) VALUES (:batch,:component,'reversal',:quantity,'material_return',:reference,:location,:reason,:user,:user)")->execute(['batch'=>$allocation['batch_id'],'component'=>$batchRow['component_id'],'quantity'=>$quantity,'reference'=>$allocation['material_outward_id'],'location'=>$returnLocId,'reason'=>$note,'user'=>$userId]);
            }
            $allocationColumn = $disposition === 'returned' ? 'quantity_returned' : 'quantity_rejected';
            $itemColumn = $disposition === 'returned' ? 'quantity_returned' : 'quantity_rejected';
            $pdo->prepare('UPDATE outward_allocations SET ' . $allocationColumn . '=' . $allocationColumn . '+:quantity WHERE id=:id')->execute(['quantity'=>$quantity,'id'=>$allocationId]);
            $pdo->prepare('UPDATE material_issue_items SET ' . $itemColumn . '=' . $itemColumn . '+:quantity,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['quantity'=>$quantity,'id'=>$allocation['issue_item_id']]);
            $pdo->prepare('INSERT INTO material_issue_batch_history (outward_allocation_id,event_type,quantity,note,changed_by) VALUES (:id,:event,:quantity,:note,:user)')->execute(['id'=>$allocationId,'event'=>$disposition,'quantity'=>$quantity,'note'=>$note,'user'=>$userId]);
            log_activity($pdo,$userId,'material_issue_'.$disposition,'Manufacturing','Recorded '.$disposition.' quantity against batch allocation '.$allocationId.'.');
        } else {
            throw new InvalidArgumentException('Unknown production action.');
        }
        $pdo->commit();
        $returnTo = (string) ($_POST['return_to'] ?? '');
        set_flash('success', $action === 'record_output' ? 'Manufacturing output, manually entered serials, and component batch consumption were recorded.' : ($action === 'record_consumption' ? 'Component batch consumption recorded.' : ($action === 'sync_consumption' ? 'Completed production consumption synchronized with issued batches.' : ($action === 'record_disposition' ? 'Material disposition recorded.' : 'Production order updated.'))));
        if ($action === 'record_disposition' && $returnTo === 'material_disposition') {
            redirect('manufacturing/material_disposition.php');
        }
        redirect('manufacturing/index.php?view=' . $orderId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log(sprintf('[Manufacturing] PDOException (SQLSTATE %s) user=%d action=%s: %s', $exception->getCode(), $userId, $action, $exception->getMessage()));
        $error = $exception->getCode() === '23505' ? 'A production number, batch number, or device serial is already in use.' : 'The production transaction could not be completed. No changes were committed.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log(sprintf('[Manufacturing] %s user=%d action=%s: %s', $exception::class, $userId, $action, $exception->getMessage()));
        $error = 'The production transaction could not be completed. No changes were committed.';
    }
}

$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT);
$order = null;
$orderItem = null;
$orderItems = [];
$requirements = [];
$requirementsByLine = [];
$issues = [];
$devices = [];
$traceHistory = [];
if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $query = $pdo->prepare('SELECT o.*, creator.name AS creator_name, approver.name AS approver_name FROM production_orders o JOIN users creator ON creator.id=o.created_by LEFT JOIN users approver ON approver.id=o.approved_by WHERE o.id=:id');
    $query->execute(['id' => $viewId]);
    $order = $query->fetch();
    if ($order) {
        $query = $pdo->prepare('SELECT i.*,m.model_code,m.name AS model_name,v.version_number,b.revision_number,NULL::text AS bom_trace FROM production_order_items i JOIN pcb_versions v ON v.id=i.pcb_version_id JOIN pcb_models m ON m.id=v.model_id LEFT JOIN bom_revisions b ON b.id=i.bom_revision_id WHERE i.production_order_id=:id ORDER BY i.line_number');
        $query->execute(['id' => $viewId]);
        $orderItems = $query->fetchAll();
        $orderItem = $orderItems[0] ?? null;
        $lineIds = array_map(static fn(array $line): int => (int) $line['id'], $orderItems);
        foreach ($orderItems as $line) {
            $lineId = (int) $line['id'];
            $bomRevId = $line['bom_revision_id'] !== null ? (int) $line['bom_revision_id'] : 0;
            $lineRows = $bomRevId > 0
                ? production_bom_requirements($pdo, $bomRevId, (float) $line['quantity_planned'], $lineId)
                : [];
            $requirementsByLine[$lineId] = $lineRows;
        }
        $requirements = $orderItem ? ($requirementsByLine[(int) $orderItem['id']] ?? []) : [];
        if ($lineIds !== []) {
            $placeholders = implode(',', array_fill(0, count($lineIds), '?'));
            $query = $pdo->prepare("SELECT mi.id,mi.production_order_item_id,poi.line_number,mi.component_id,c.component_code,c.name AS component_name,mi.quantity_requested,mi.quantity_issued,mi.quantity_consumed,mi.quantity_returned,mi.quantity_rejected,mi.status,o.reference_number FROM material_issue_items mi JOIN production_order_items poi ON poi.id=mi.production_order_item_id JOIN components c ON c.id=mi.component_id JOIN material_outward o ON o.id=mi.material_outward_id WHERE mi.production_order_item_id IN ($placeholders) ORDER BY poi.line_number,mi.created_at DESC,mi.id DESC");
            $query->execute($lineIds);
            $issues = $query->fetchAll();
            $query = $pdo->prepare("SELECT d.*,poi.line_number,u.name AS operator_name FROM device_serial_number_register d JOIN production_order_items poi ON poi.id=d.production_order_item_id LEFT JOIN users u ON u.id=d.operator_id WHERE d.production_order_item_id IN ($placeholders) ORDER BY poi.line_number,d.registered_at DESC");
            $query->execute($lineIds);
            $devices = $query->fetchAll();
        }
        $query = $pdo->prepare('SELECT h.old_status,h.new_status,h.note,h.created_at,u.name AS changed_by FROM production_order_history h JOIN users u ON u.id=h.changed_by WHERE h.production_order_id=:id ORDER BY h.id DESC');
        $query->execute(['id' => $viewId]);
        $traceHistory = $query->fetchAll();
    }
}
$versions = $pdo->query("SELECT v.id,m.model_code,m.name AS model_name,v.version_number FROM pcb_versions v JOIN pcb_models m ON m.id=v.model_id WHERE v.status='active' ORDER BY m.name,v.version_number")->fetchAll();
$boms = $pdo->query("SELECT r.id,r.pcb_version_id,m.model_code,m.name AS model_name,v.version_number,r.revision_number FROM bom_revisions r JOIN pcb_versions v ON v.id=r.pcb_version_id JOIN pcb_models m ON m.id=v.model_id WHERE r.status='active' AND r.is_active=TRUE ORDER BY m.name,v.version_number,r.revision_number DESC")->fetchAll();
$units = [];

$operators = $pdo->query('SELECT id,name FROM users WHERE is_active=TRUE ORDER BY name')->fetchAll();

$orders = $pdo->query('SELECT o.id,o.order_number,o.status,o.planned_start_date,o.planned_completion_date,o.created_at,u.name AS creator_name,COALESCE(m.model_code || \' · \' || v.version_number,\'\') AS pcb FROM production_orders o JOIN users u ON u.id=o.created_by LEFT JOIN production_order_items i ON i.production_order_id=o.id LEFT JOIN pcb_versions v ON v.id=i.pcb_version_id LEFT JOIN pcb_models m ON m.id=v.model_id ORDER BY o.created_at DESC,o.id DESC LIMIT 100')->fetchAll();
render_layout_start('Production Management', 'manufacturing');
?>
<div class="page-heading"><div><h1>Production Management</h1><p>Plan production against active BOMs, record output, and trace every device.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($order && $orderItem): ?>
<a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/manufacturing/index.php"><i class="bi bi-arrow-left me-1"></i>All production orders</a>
<section class="panel p-4 mb-4"><div class="d-flex justify-content-between gap-3"><div><h2 class="section-title mt-0"><?= e($order['order_number']) ?></h2><p><?= e($orderItem['model_code']) ?> · <?= e($orderItem['version_number']) ?> · BOM rev <?= e($orderItem['revision_number']) ?></p></div><span class="badge-status <?= in_array($order['status'], ['approved','in_progress','completed'], true) ? 'badge-active' : 'badge-inactive' ?>"><?= e(str_replace('_',' ',$order['status'])) ?></span></div><div class="row g-3"><div class="col-md-3"><span class="small text-secondary">Planned / completed</span><div><?= e($orderItem['quantity_planned']) ?> / <?= e($orderItem['quantity_completed']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Planned dates</span><div><?= e($order['planned_start_date']) ?> – <?= e($order['planned_completion_date']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Created by</span><div><?= e($order['creator_name']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Approved by</span><div><?= e($order['approver_name']) ?></div></div></div>
<?php if ($isAdmin && $order['status']==='submitted' && (int)$order['created_by']!==$userId): ?><form method="post" class="row g-2 mt-3"><?= csrf_field() ?><input type="hidden" name="order_id" value="<?= e($order['id']) ?>"><div class="col-md-8"><input class="form-control" name="decision_note" placeholder="Decision note or rejection reason"></div><div class="col-md-2"><button class="btn btn-primary w-100" name="action" value="approve">Approve</button></div><div class="col-md-2"><button class="btn btn-outline-danger w-100" name="action" value="reject">Reject</button></div></form><?php endif; ?>
<?php if ((($order['status']==='submitted' && ($isAdmin || (int)$order['created_by']===$userId)) || ($order['status']==='approved' && $isAdmin))): ?><form method="post" class="row g-2 mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="order_id" value="<?= e($order['id']) ?>"><div class="col-md-10"><input class="form-control" name="decision_note" placeholder="Cancellation reason" required></div><div class="col-md-2"><button class="btn btn-outline-danger w-100" type="submit">Cancel order</button></div></form><?php endif; ?>
<?php if ($order['status']==='approved'): ?><form method="post" class="mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="order_id" value="<?= e($order['id']) ?>"><button class="btn btn-primary" type="submit">Start production</button></form><?php endif; ?></section>
<?php if ($order['status']==='submitted' && ($isAdmin || (int)$order['created_by']===$userId)): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Edit submitted order lines</h2><?php foreach($orderItems as $line): ?><form method="post" class="row g-2 border-top pt-3 mt-3 js-bom-preview-form" data-order-item-id="<?=e($line['id'])?>"><?=csrf_field()?><input type="hidden" name="action" value="edit_line"><input type="hidden" name="order_id" value="<?=e($order['id'])?>"><input type="hidden" name="production_order_item_id" value="<?=e($line['id'])?>"><div class="col-md-1"><label class="form-label">Line</label><input class="form-control" value="<?=e($line['line_number'])?>" disabled></div><div class="col-md-3"><label class="form-label">PCB version</label><select class="form-select" name="pcb_version_id" required><?php foreach($versions as $version): ?><option value="<?=e($version['id'])?>" <?=(int)$version['id']===(int)$line['pcb_version_id']?'selected':''?>><?=e($version['model_code'])?> · <?=e($version['version_number'])?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Active BOM</label><select class="form-select" name="bom_revision_id" required><?php foreach($boms as $bom): ?><option value="<?=e($bom['id'])?>" data-version="<?=e($bom['pcb_version_id'])?>" <?=(int)$bom['id']===(int)$line['bom_revision_id']?'selected':''?>><?=e($bom['model_code'])?> · <?=e($bom['version_number'])?> · Rev <?=e($bom['revision_number'])?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Quantity</label><input class="form-control" name="quantity_planned" type="number" min="0.0001" step="0.0001" value="<?=e($line['quantity_planned'])?>" required></div><div class="col-md-1 d-flex align-items-end"><button class="btn btn-outline-primary w-100" type="submit">Save</button></div><div class="col-12 js-bom-preview-container"></div></form><?php endforeach; ?></section>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Edit submitted order</h2><form method="post" class="row g-3 js-bom-preview-form" data-order-item-id="<?= e($orderItem['id']) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="order_id" value="<?= e($order['id']) ?>"><div class="col-md-4"><label class="form-label">PCB version</label><select class="form-select" name="pcb_version_id" required><?php foreach($versions as $version): ?><option value="<?= e($version['id']) ?>" <?= (int)$version['id']===(int)$orderItem['pcb_version_id']?'selected':'' ?>><?= e($version['model_code']) ?> · <?= e($version['version_number']) ?></option><?php endforeach; ?></select></div><div class="col-md-4"><label class="form-label">Published BOM revision</label><select class="form-select" name="bom_revision_id" required><?php foreach($boms as $bom): ?><option value="<?= e($bom['id']) ?>" data-version="<?= e($bom['pcb_version_id']) ?>" <?= (int)$bom['id']===(int)$orderItem['bom_revision_id']?'selected':'' ?>><?= e($bom['model_code']) ?> · <?= e($bom['version_number']) ?> · Rev <?= e($bom['revision_number']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Planned quantity</label><input class="form-control" name="quantity_planned" type="number" min="0.0001" step="0.0001" value="<?= e($orderItem['quantity_planned']) ?>" required></div><div class="col-md-3"><label class="form-label">Planned start</label><input class="form-control" name="planned_start_date" type="date" value="<?= e($order['planned_start_date']) ?>"></div><div class="col-md-3"><label class="form-label">Planned completion</label><input class="form-control" name="planned_completion_date" type="date" value="<?= e($order['planned_completion_date']) ?>"></div><div class="col-md-3"><label class="form-label">Purpose</label><input class="form-control" name="purpose" value="<?= e($order['purpose']) ?>"></div><div class="col-md-3"><label class="form-label">Notes</label><input class="form-control" name="notes" value="<?= e($order['notes']) ?>"></div><div class="col-12 js-bom-preview-container"></div><div class="col-12"><button class="btn btn-primary" type="submit">Save submitted order</button></div></form></section><?php endif; ?>
<section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Production lines</h2><div class="table-wrap"><table class="table"><thead><tr><th>Line</th><th>PCB</th><th>BOM revision</th><th>Planned / completed</th><th>Status</th></tr></thead><tbody><?php foreach($orderItems as $line): ?><tr><td><?=e($line['line_number'])?></td><td><?=e($line['model_code'])?> · <?=e($line['version_number'])?></td><td><?=e($line['revision_number'])?></td><td><?=e($line['quantity_planned'])?> / <?=e($line['quantity_completed'])?></td><td><?=e(str_replace('_',' ',(string)$line['status']))?></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">BOM requirements and available component stock</h2><?php foreach ($orderItems as $line): $lineRequirements = $requirementsByLine[(int) $line['id']] ?? []; ?><div class="border-bottom px-3 py-2 bg-light-subtle"><strong class="small">Line <?= e($line['line_number']) ?>: <?= e($line['model_code']) ?> · <?= e($line['version_number']) ?> · BOM rev <?= e($line['revision_number']) ?> · Planned <?= e(number_format((float) $line['quantity_planned'], 4, '.', '')) ?></strong></div><div class="table-wrap"><table class="table mb-0"><thead><tr><th>Component</th><th>Description</th><th>Manufacturer / MPN</th><th>Required per PCB</th><th>Required total</th><th>Available</th><th>Shortage</th><th>Issued to order</th></tr></thead><tbody><?php foreach ($lineRequirements as $requirement): $shortageVal = (float) $requirement['shortage']; $availableVal = (float) $requirement['available_quantity']; $identityLabel = trim(($requirement['component_code'] !== '' ? $requirement['component_code'] : '') . ($requirement['reference'] !== '' ? ' · Ref: ' . $requirement['reference'] : ''), ' ·'); ?><tr><td><?= e($identityLabel !== '' ? $identityLabel : 'Unmapped') ?><?php if (!$requirement['is_mapped']): ?> <span class="badge bg-warning text-dark">Unmapped</span><?php endif; ?></td><td><?= e($requirement['description']) ?></td><td><?= e(trim($requirement['manufacturer'] . ($requirement['manufacturer_part_number'] !== '' ? ' / ' . $requirement['manufacturer_part_number'] : ''), ' /')) ?></td><td><?= e(number_format((float) $requirement['required_per_pcb'], 4, '.', '')) ?></td><td><?= e(number_format((float) $requirement['required_total'], 4, '.', '')) ?></td><td class="<?= $availableVal <= 0.00005 ? 'text-danger fw-semibold' : '' ?>"><?= e(number_format($availableVal, 4, '.', '')) ?></td><td class="<?= $shortageVal > 0.00005 ? 'text-danger fw-semibold' : 'text-success' ?>"><?= e(number_format($shortageVal, 4, '.', '')) ?></td><td><?= e(number_format((float) $requirement['issued_quantity'], 4, '.', '')) ?></td></tr><?php endforeach; ?><?php if ($lineRequirements === []): ?><tr><td colspan="8" class="text-secondary p-3">No BOM line items are available for this line.</td></tr><?php endif; ?></tbody></table></div><?php endforeach; ?><div class="px-3 py-2 small text-secondary">Available stock reflects actual physical Component Inventory across all eligible batches (not duplicated across BOMs or deducted when creating/editing an order).</div></section>
<?php if (in_array($order['status'],['approved','in_progress'],true)): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Record manufactured output</h2><form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="record_output"><input type="hidden" name="order_id" value="<?= e($order['id']) ?>"><div class="col-md-4"><label class="form-label">Production line</label><select class="form-select" name="production_order_item_id" required><?php foreach($orderItems as $line): ?><option value="<?=e($line['id'])?>">Line <?=e($line['line_number'])?> · <?=e($line['model_code'])?> <?=e($line['version_number'])?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Manufacturing date</label><input class="form-control" type="date" name="manufacturing_date" value="<?= e(date('Y-m-d')) ?>" required></div><div class="col-md-3"><label class="form-label">Output batch / lot</label><input class="form-control" name="batch_number" maxlength="120" required></div><div class="col-md-2"><label class="form-label">Quantity completed</label><input class="form-control" type="number" name="quantity_completed" min="1" step="1" max="<?= e((float)$orderItem['quantity_planned']-(float)$orderItem['quantity_completed']) ?>" required></div><div class="col-md-4"><label class="form-label">Operator</label><select class="form-select" name="operator_id" required><?php foreach ($operators as $operator): ?><option value="<?= e($operator['id']) ?>" <?= (int)$operator['id']===$userId?'selected':'' ?>><?= e($operator['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-8"><label class="form-label">Device serial numbers (one per completed device)</label><textarea class="form-control" name="device_serials" rows="3" required placeholder="Enter actual serial numbers, one per line"></textarea></div><div class="col-12"><button class="btn btn-primary" type="submit">Record output and serials</button></div></form></section><?php endif; ?>
<section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Approved material issues</h2><div class="table-wrap"><table class="table"><thead><tr><th>Issue reference</th><th>Component</th><th>Requested / issued</th><th>Consumed</th><th>Returned</th><th>Rejected</th><th>Remaining</th><th>Status</th></tr></thead><tbody><?php foreach ($issues as $issue): $issueRemaining = max(0, (float)$issue['quantity_issued'] - (float)$issue['quantity_consumed'] - (float)$issue['quantity_returned'] - (float)$issue['quantity_rejected']); ?><tr><td><?= e($issue['reference_number']) ?></td><td><?= e($issue['component_code']) ?> · <?= e($issue['component_name']) ?></td><td><?= e($issue['quantity_requested']) ?> / <?= e($issue['quantity_issued']) ?></td><td><?= e($issue['quantity_consumed']) ?></td><td><?= e($issue['quantity_returned']) ?></td><td><?= e($issue['quantity_rejected']) ?></td><td><?= e(number_format($issueRemaining, 4, '.', '')) ?></td><td><?= e($issue['status']) ?></td></tr><?php endforeach; ?><?php if ($issues===[]): ?><tr><td colspan="8" class="text-secondary p-3">No material issues linked yet. Submit a component issue request from Material Outward and select this order.</td></tr><?php endif; ?></tbody></table></div></section>
<?php if ($order['status']==='in_progress' && $devices!==[] && $issues!==[]): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Record actual component batch consumption</h2><form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="record_consumption"><input type="hidden" name="order_id" value="<?= e($order['id']) ?>"><div class="col-md-4"><label class="form-label">Device serial</label><select class="form-select" name="device_serial_id" required><?php foreach ($devices as $device): ?><option value="<?= e($device['id']) ?>"><?= e($device['device_serial_number']) ?></option><?php endforeach; ?></select></div><div class="col-md-6"><label class="form-label">Approved batch allocation</label><select class="form-select" name="outward_allocation_id" required><option value="">Select allocation</option><?php foreach ($issues as $issue): $allocationQuery=$pdo->prepare("SELECT a.id,a.quantity_issued-a.quantity_consumed-a.quantity_returned-a.quantity_rejected AS remaining,b.lot_number,c.component_code FROM outward_allocations a JOIN inventory_batches b ON b.id=a.batch_id JOIN components c ON c.id=b.component_id JOIN material_issue_items mi ON mi.id=a.material_issue_item_id WHERE mi.id=:id AND a.quantity_issued>a.quantity_consumed+a.quantity_returned+a.quantity_rejected ORDER BY b.received_date,b.id"); $allocationQuery->execute(['id'=>$issue['id']]); foreach ($allocationQuery->fetchAll() as $allocation): ?><option value="<?= e($allocation['id']) ?>"><?= e($allocation['component_code']) ?> · <?= e($allocation['lot_number']) ?> · <?= e($allocation['remaining']) ?> remaining</option><?php endforeach; endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Quantity used</label><input class="form-control" name="quantity_used" type="number" min="0.0001" step="0.0001" required></div><div class="col-12"><button class="btn btn-primary" type="submit">Record consumption</button></div></form></section><?php endif; ?>
<?php
$hasUnconsumedIssued = false;
foreach ($issues as $issueCheck) {
    $remCheck = (float)$issueCheck['quantity_issued'] - (float)$issueCheck['quantity_consumed'] - (float)$issueCheck['quantity_returned'] - (float)$issueCheck['quantity_rejected'];
    if ($remCheck > 0.00005 && $issueCheck['status'] === 'approved') {
        $hasUnconsumedIssued = true;
        break;
    }
}
?>
<section class="panel mb-4"><div class="d-flex justify-content-between align-items-center p-3 border-bottom"><h2 class="section-title m-0">Device serials and batch traceability</h2><?php if ($devices !== [] && $hasUnconsumedIssued && in_array($order['status'], ['in_progress','completed'], true)): ?><form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="sync_consumption"><input type="hidden" name="order_id" value="<?= e($order['id']) ?>"><button class="btn btn-sm btn-outline-primary" type="submit">Sync BOM consumption</button></form><?php endif; ?></div><div class="table-wrap"><table class="table"><thead><tr><th>Device serial</th><th>Manufactured</th><th>Operator</th><th>Status</th><th>Used component batches</th></tr></thead><tbody><?php foreach ($devices as $device): $usageQuery=$pdo->prepare('SELECT c.component_code,c.name,b.lot_number,i.reference_number,u.quantity_used,s.name AS supplier_name FROM device_component_batch_usage u JOIN components c ON c.id=u.component_id JOIN inventory_batches b ON b.id=u.component_batch_id JOIN material_inward i ON i.id=b.inward_id JOIN suppliers s ON s.id=b.supplier_id WHERE u.device_serial_id=:id ORDER BY c.component_code,b.received_date,b.id'); $usageQuery->execute(['id'=>$device['id']]); $usageRows=$usageQuery->fetchAll(); ?><tr><td><?= e($device['device_serial_number']) ?></td><td><?= e($device['manufacturing_date']) ?></td><td><?= e($device['operator_name']) ?></td><td><?= e($device['status']) ?></td><td><?php foreach($usageRows as $usage): ?><?= e($usage['component_code']) ?> · <?= e($usage['name']) ?> · <?= e($usage['supplier_name']) ?> · lot <?= e($usage['lot_number']) ?> · inward <?= e($usage['reference_number']) ?> · used <?= e($usage['quantity_used']) ?><br><?php endforeach; ?><?php if($usageRows===[]): ?>No actual batch consumption recorded.<?php endif; ?></td></tr><?php endforeach; ?><?php if($devices===[]): ?><tr><td colspan="5" class="text-secondary p-3">No device serials recorded yet.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="panel"><h2 class="section-title p-3 border-bottom m-0">Production and approval history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Time</th><th>Status</th><th>Note</th><th>By</th></tr></thead><tbody><?php foreach($traceHistory as $history): ?><tr><td><?= e($history['created_at']) ?></td><td><?= e($history['old_status']) ?> → <?= e($history['new_status']) ?></td><td><?= e($history['note']) ?></td><td><?= e($history['changed_by']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit production order</h2><?php if ($versions===[] || $boms===[] || false): ?><div class="empty-state p-0"><div><strong>Active BOM required</strong><span>Activate a PCB version, create an active BOM before planning production.</span></div></div><?php else: ?><form method="post" class="row g-3 js-bom-preview-form"><?= csrf_field() ?><input type="hidden" name="action" value="create"><div class="col-md-4"><label class="form-label">PCB version</label><select class="form-select" name="pcb_version_id" required><option value="">Select version</option><?php foreach($versions as $version): ?><option value="<?= e($version['id']) ?>"><?= e($version['model_code']) ?> · <?= e($version['version_number']) ?></option><?php endforeach; ?></select></div><div class="col-md-4"><label class="form-label">Published BOM revision</label><select class="form-select" name="bom_revision_id" required><option value="">Select matching BOM</option><?php foreach($boms as $bom): ?><option value="<?= e($bom['id']) ?>" data-version="<?= e($bom['pcb_version_id']) ?>"><?= e($bom['model_code']) ?> · <?= e($bom['version_number']) ?> · Rev <?= e($bom['revision_number']) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Planned quantity</label><input class="form-control" name="quantity_planned" type="number" min="0.0001" step="0.0001" required></div><div class="col-md-3"><label class="form-label">Planned start</label><input class="form-control" name="planned_start_date" type="date"></div><div class="col-md-3"><label class="form-label">Planned completion</label><input class="form-control" name="planned_completion_date" type="date"></div><div class="col-md-3"><label class="form-label">Manufacturer</label><input class="form-control" name="manufacturer_name" maxlength="200"></div><div class="col-md-3"><label class="form-label">Purpose / work order</label><input class="form-control" name="purpose" maxlength="2000"></div><div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"></textarea></div><div class="col-12 js-bom-preview-container"></div><div class="col-12"><button class="btn btn-primary" type="submit">Submit production order</button></div></form><?php endif; ?></section>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit multi-line production order</h2><form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="create"><div class="col-md-3"><label class="form-label">Planned start</label><input class="form-control" name="planned_start_date" type="date"></div><div class="col-md-3"><label class="form-label">Planned completion</label><input class="form-control" name="planned_completion_date" type="date"></div><div class="col-md-3"><label class="form-label">Manufacturer</label><input class="form-control" name="manufacturer_name" maxlength="200" value="<?= e($order['manufacturer_name'] ?? '') ?>"></div><div class="col-md-3"><label class="form-label">Purpose</label><input class="form-control" name="purpose"></div><div class="col-md-3"><label class="form-label">Notes</label><input class="form-control" name="notes"></div><?php for($line=0;$line<3;$line++): ?><fieldset class="col-12 border-top pt-3 js-bom-preview-group"><legend class="fs-6">Line <?= $line+1 ?> (leave blank to omit)</legend><div class="row g-2"><div class="col-md-4"><select class="form-select" name="items[<?=e($line)?>][pcb_version_id]"><option value="">Select PCB version</option><?php foreach($versions as $version): ?><option value="<?=e($version['id'])?>"><?=e($version['model_code'])?> · <?=e($version['version_number'])?></option><?php endforeach; ?></select></div><div class="col-md-4"><select class="form-select" name="items[<?=e($line)?>][bom_revision_id]"><option value="">Select active BOM</option><?php foreach($boms as $bom): ?><option value="<?=e($bom['id'])?>" data-version="<?=e($bom['pcb_version_id'])?>"><?=e($bom['model_code'])?> · <?=e($bom['version_number'])?> · Rev <?=e($bom['revision_number'])?></option><?php endforeach; ?></select></div><div class="col-md-2"><input class="form-control" name="items[<?=e($line)?>][quantity_planned]" type="number" min="0.0001" step="0.0001" placeholder="Quantity"></div><div class="col-md-2"><select class="form-select" name="items[<?=e($line)?>][legacy_unit_id]"><option value="" hidden></option><?php foreach($units as $unit): ?><option value="<?=e($unit['id'])?>"><?=e($unit['symbol'] ?: $unit['unit_code'])?></option><?php endforeach; ?></select></div><div class="col-12 js-bom-preview-container"></div></div></fieldset><?php endfor; ?><div class="col-12"><button class="btn btn-primary" type="submit">Submit multi-line order</button></div></form></section>
<section class="panel"><div class="table-wrap"><table class="table"><thead><tr><th>Order</th><th>PCB</th><th>Status</th><th>Planned dates</th><th>Created by</th></tr></thead><tbody><?php foreach($orders as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?= e($row['id']) ?>"><?= e($row['order_number']) ?></a></td><td><?= e($row['pcb']) ?></td><td><?= e(str_replace('_',' ',$row['status'])) ?></td><td><?= e($row['planned_start_date']) ?> – <?= e($row['planned_completion_date']) ?></td><td><?= e($row['creator_name']) ?></td></tr><?php endforeach; ?><?php if($orders===[]): ?><tr><td colspan="5" class="text-secondary p-3">No production orders found. <a href="<?= e(APP_BASE) ?>/manufacturing/index.php">Create a production order</a> after publishing a BOM.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>
<script>
(() => {
    const endpoint = <?= json_encode(APP_BASE . '/manufacturing/bom_requirements.php') ?>;

    function fmtQty(value) {
        const num = Number(value);
        return Number.isFinite(num) ? num.toFixed(4) : '0.0000';
    }

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }

    function initBomPreview(scope) {
        const versionSelect = scope.querySelector('select[name="pcb_version_id"], select[name$="[pcb_version_id]"]');
        const bomSelect = scope.querySelector('select[name="bom_revision_id"], select[name$="[bom_revision_id]"]');
        const qtyInput = scope.querySelector('input[name="quantity_planned"], input[name$="[quantity_planned]"]');
        const container = scope.querySelector('.js-bom-preview-container');
        if (!bomSelect || !qtyInput || !container) return;

        const orderItemId = scope.dataset.orderItemId || '';
        let loadedRows = [];
        let loadedBomId = '';
        let requestSeq = 0;
        let abortController = null;

        function filterBomOptions() {
            if (!versionSelect) return;
            const selectedVersion = versionSelect.value;
            let currentHidden = false;
            for (const option of bomSelect.options) {
                if (option.value === '') {
                    option.hidden = false;
                    continue;
                }
                const matches = !selectedVersion || option.dataset.version === selectedVersion;
                option.hidden = !matches;
                if (option.selected && !matches) currentHidden = true;
            }
            if (currentHidden) {
                bomSelect.value = '';
                loadedRows = [];
                loadedBomId = '';
                container.innerHTML = '';
            }
        }

        function renderRows() {
            const bomId = bomSelect.value;
            if (!bomId || loadedBomId !== bomId) {
                container.innerHTML = '';
                return;
            }
            const parsedQty = parseFloat(qtyInput.value);
            const plannedQty = Number.isFinite(parsedQty) && parsedQty > 0 ? parsedQty : 0;

            if (loadedRows.length === 0) {
                container.innerHTML = '<div class="alert alert-warning mb-0 small">No active BOM component rows found for the selected BOM revision.</div>';
                return;
            }

            const bodyHtml = loadedRows.map((row) => {
                // Compute every row strictly from its own independent data object.
                const perPcb = Number(row.required_per_pcb) || 0;
                const available = Number(row.available_quantity) || 0;
                const issued = Number(row.issued_quantity) || 0;
                const requiredTotal = Math.round(perPcb * plannedQty * 10000) / 10000;
                const shortage = Math.round(Math.max(requiredTotal - available, 0) * 10000) / 10000;

                const codeAndRef = [
                    row.component_code || '',
                    row.reference ? 'Ref: ' + row.reference : ''
                ].filter(Boolean).join(' · ') || 'Unmapped';
                const mfgAndMpn = [row.manufacturer || '', row.manufacturer_part_number || ''].filter(Boolean).join(' / ');
                const unmappedBadge = row.is_mapped ? '' : ' <span class="badge bg-warning text-dark">Unmapped</span>';
                const availClass = available <= 0.00005 ? 'text-danger fw-semibold' : '';
                const shortageClass = shortage > 0.00005 ? 'text-danger fw-semibold' : 'text-success';

                return '<tr>'
                    + '<td>' + escapeHtml(codeAndRef) + unmappedBadge + '</td>'
                    + '<td>' + escapeHtml(row.description || '') + '</td>'
                    + '<td>' + escapeHtml(mfgAndMpn) + '</td>'
                    + '<td>' + fmtQty(perPcb) + '</td>'
                    + '<td>' + fmtQty(requiredTotal) + '</td>'
                    + '<td class="' + availClass + '">' + fmtQty(available) + '</td>'
                    + '<td class="' + shortageClass + '">' + fmtQty(shortage) + '</td>'
                    + '<td>' + fmtQty(issued) + '</td>'
                    + '</tr>';
            }).join('');

            container.innerHTML = ''
                + '<div class="border rounded mt-2">'
                + '<div class="px-3 py-2 border-bottom bg-light-subtle d-flex justify-content-between align-items-center">'
                + '<strong class="small">BOM component stock preview (' + loadedRows.length + ' component row' + (loadedRows.length === 1 ? '' : 's') + ')</strong>'
                + '<span class="small text-secondary">Preview only — no stock is deducted on save</span>'
                + '</div>'
                + '<div class="table-wrap"><table class="table table-sm mb-0">'
                + '<thead><tr><th>Component</th><th>Description</th><th>Manufacturer / MPN</th><th>Required per PCB</th><th>Required total</th><th>Available</th><th>Shortage</th><th>Issued to order</th></tr></thead>'
                + '<tbody>' + bodyHtml + '</tbody>'
                + '</table></div></div>';
        }

        async function loadBomRows() {
            const bomId = bomSelect.value;
            const mySeq = ++requestSeq;
            if (abortController) {
                abortController.abort();
                abortController = null;
            }
            // Clear prior BOM rows immediately so stale stock is never shown for another BOM.
            loadedRows = [];
            loadedBomId = '';
            if (!bomId) {
                container.innerHTML = '';
                return;
            }
            container.innerHTML = '<div class="small text-secondary py-2">Loading BOM component stock…</div>';
            const parsedQty = parseFloat(qtyInput.value);
            const plannedQty = Number.isFinite(parsedQty) && parsedQty > 0 ? parsedQty : 0;
            const params = new URLSearchParams({
                bom_revision_id: bomId,
                quantity: String(plannedQty),
            });
            if (orderItemId) params.set('production_order_item_id', orderItemId);

            abortController = new AbortController();
            try {
                const response = await fetch(endpoint + '?' + params.toString(), {
                    headers: { 'Accept': 'application/json' },
                    cache: 'no-store',
                    signal: abortController.signal,
                });
                const payload = await response.json();
                if (mySeq !== requestSeq) return;
                if (!response.ok || !payload.ok || !Array.isArray(payload.rows)) {
                    container.innerHTML = '<div class="alert alert-danger mb-0 small">' + escapeHtml(payload.error || 'Could not load BOM component stock.') + '</div>';
                    return;
                }
                loadedBomId = String(payload.bom_revision_id);
                loadedRows = payload.rows;
                renderRows();
            } catch (err) {
                if (err && err.name === 'AbortError') return;
                if (mySeq !== requestSeq) return;
                container.innerHTML = '<div class="alert alert-danger mb-0 small">Could not load BOM component stock.</div>';
            }
        }

        if (versionSelect) {
            versionSelect.addEventListener('change', () => {
                filterBomOptions();
                loadBomRows();
            });
            filterBomOptions();
        }
        bomSelect.addEventListener('change', loadBomRows);
        qtyInput.addEventListener('input', () => {
            if (loadedBomId && loadedBomId === bomSelect.value) {
                renderRows();
            } else if (bomSelect.value) {
                loadBomRows();
            }
        });

        if (bomSelect.value) {
            loadBomRows();
        }
    }

    document.querySelectorAll('.js-bom-preview-form, .js-bom-preview-group').forEach(initBomPreview);
})();
</script>
<?php render_layout_end(); ?>
