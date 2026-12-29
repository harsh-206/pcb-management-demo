<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();

$isAdmin = (current_user()['role'] ?? '') === 'admin';
$userId = (int) current_user()['id'];
$error = '';

function dispatch_valid_date(string $value): bool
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
            $customerId = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT);
            $modelId = filter_var($_POST['pcb_model_id'] ?? null, FILTER_VALIDATE_INT);
            $batchId = filter_var($_POST['finished_pcb_batch_id'] ?? null, FILTER_VALIDATE_INT);
            $versionId = filter_var($_POST['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
            $productionOrderId = filter_var($_POST['production_order_id'] ?? null, FILTER_VALIDATE_INT);
            $productionOrderId = $productionOrderId && $productionOrderId > 0 ? $productionOrderId : null;
            $quantity = trim((string) ($_POST['quantity'] ?? ''));
            $date = trim((string) ($_POST['dispatch_date'] ?? ''));
            if ($customerId === false || $customerId === null || $batchId === false || $batchId === null
                || !preg_match('/\A\d+\z/', $quantity) || (float) $quantity <= 0 || (float) $quantity >= 100000000000000
                || !dispatch_valid_date($date)) {
                throw new InvalidArgumentException('Choose a customer and finished-PCB batch, then enter a valid date and positive whole dispatch quantity.');
            }
            $qtyInt = (int) $quantity;
            $customer = $pdo->prepare("SELECT id FROM customers WHERE id=:id AND status='active'");
            $customer->execute(['id' => $customerId]);
            if (!$customer->fetchColumn()) throw new InvalidArgumentException('Choose an active customer.');
            $batchQuery = $pdo->prepare(
                "SELECT b.id,b.pcb_version_id,v.model_id,b.available_quantity,b.is_qc_released,b.has_individual_serials,
                        (SELECT count(*) FROM pcb_serial_numbers sx WHERE sx.finished_pcb_batch_id=b.id) AS total_serial_count
                   FROM finished_pcb_batches b
                   JOIN pcb_versions v ON v.id=b.pcb_version_id
                  WHERE b.id=:id
                  FOR UPDATE OF b"
            );
            $batchQuery->execute(['id' => $batchId]);
            $batch = $batchQuery->fetch();
            if (!$batch || !in_array($batch['is_qc_released'], [true,1,'1','t','true'], true) || (float) $batch['available_quantity'] + 0.00005 < (float) $qtyInt) {
                throw new InvalidArgumentException('The selected batch is held for QC or does not have enough available finished-PCB stock.');
            }
            if ($versionId && (int)$versionId !== (int)$batch['pcb_version_id']) {
                throw new InvalidArgumentException('The selected PCB version does not match the finished-PCB batch.');
            }
            if ($modelId && (int)$modelId !== (int)$batch['model_id']) {
                throw new InvalidArgumentException('The selected PCB model does not match the finished-PCB batch.');
            }
            $reference = strtoupper(trim((string) ($_POST['dispatch_reference'] ?? '')));
            if ($reference === '') throw new InvalidArgumentException('Enter a dispatch reference.');
            $duplicateReference = $pdo->prepare('SELECT id FROM pcb_dispatch_register WHERE dispatch_reference=:reference LIMIT 1 FOR UPDATE');
            $duplicateReference->execute(['reference'=>$reference]);
            if ($duplicateReference->fetchColumn()) throw new InvalidArgumentException('This dispatch reference has already been used.');
            $register = $pdo->prepare("INSERT INTO pcb_dispatch_register (dispatch_reference,dispatch_date,customer_id,status,challan_number,transport_details,purpose,remarks,production_order_id,manufacturer_name,invoice_number,created_by,approved_by,approved_at,dispatched_at) VALUES (:reference,:date,:customer,'dispatched',:challan,:transport,:purpose,:remarks,:production,:manufacturer,:invoice,:user,:user,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP) RETURNING id");
            $register->execute(['reference' => $reference, 'date' => $date, 'customer' => $customerId, 'challan' => trim((string) ($_POST['challan_number'] ?? '')) ?: null, 'transport' => trim((string) ($_POST['transport_details'] ?? '')) ?: null, 'purpose' => trim((string) ($_POST['purpose'] ?? '')) ?: null, 'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null, 'production' => $productionOrderId, 'manufacturer' => trim((string) ($_POST['manufacturer_name'] ?? '')) ?: null, 'invoice' => trim((string) ($_POST['invoice_number'] ?? '')) ?: null, 'user' => $userId]);
            $dispatchId = (int) $register->fetchColumn();
            $item = $pdo->prepare('INSERT INTO pcb_dispatch_items (pcb_dispatch_id,finished_pcb_batch_id,pcb_version_id,quantity,remarks) VALUES (:dispatch,:batch,:version,:quantity,:remarks) RETURNING id');
            $item->execute(['dispatch' => $dispatchId, 'batch' => $batchId, 'version' => $batch['pcb_version_id'], 'quantity' => $qtyInt, 'remarks' => trim((string) ($_POST['item_remarks'] ?? '')) ?: null]);
            $itemId=(int)$item->fetchColumn();
            $serialSelection = $_POST['serial_numbers'] ?? [];
            $serialText = is_array($serialSelection) ? implode("\n", array_map('strval', $serialSelection)) : trim((string) $serialSelection);
            $serials = preg_split('/\R/u', $serialText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $serials = array_values(array_filter(array_map(static fn(string $serial): string => trim($serial), $serials), static fn(string $serial): bool => $serial !== ''));
            $isSerialized = in_array($batch['has_individual_serials'], [true,1,'1','t','true'], true) || (int) $batch['total_serial_count'] > 0;
            if ($isSerialized) {
                if (count(array_unique($serials)) !== count($serials)) {
                    throw new InvalidArgumentException('Duplicate serial numbers are not allowed in a dispatch.');
                }
                if (count($serials) !== $qtyInt) {
                    throw new InvalidArgumentException('Select exactly one unique available serial number for each dispatched finished PCB.');
                }
                foreach ($serials as $serial) {
                    $serialCheck = $pdo->prepare("SELECT id FROM pcb_serial_numbers WHERE serial_number=:serial AND finished_pcb_batch_id=:batch AND status='available' FOR UPDATE");
                    $serialCheck->execute(['serial'=>$serial,'batch'=>$batchId]);
                    $serialId = $serialCheck->fetchColumn();
                    if (!$serialId) throw new InvalidArgumentException('Serial number ' . $serial . ' is unavailable, already dispatched, or belongs to another batch.');
                }
            } elseif ($serials !== []) {
                throw new InvalidArgumentException('This finished-PCB batch is quantity tracked and does not accept individual serial numbers.');
            }
            if ($isSerialized) {
                foreach ($serials as $serial) {
                    $serialUpdate = $pdo->prepare("UPDATE pcb_serial_numbers SET status='dispatched',updated_at=CURRENT_TIMESTAMP WHERE serial_number=:serial AND finished_pcb_batch_id=:batch AND status='available' RETURNING id");
                    $serialUpdate->execute(['serial'=>$serial,'batch'=>$batchId]);
                    $serialId=(int)$serialUpdate->fetchColumn();
                    if (!$serialId) throw new RuntimeException('Serial status changed during dispatch.');
                    $detailInsert=$pdo->prepare('INSERT INTO dispatch_serial_number_details (pcb_dispatch_item_id,finished_pcb_batch_id,pcb_serial_number_id,added_by) VALUES (:item,:batch,:serial,:user)');
                    $detailInsert->execute(['item'=>$itemId,'batch'=>$batchId,'serial'=>$serialId,'user'=>$userId]);
                    // Keep linked device serial status synchronized ('shipped' is the terminal dispatched status in schema check).
                    $pdo->prepare("UPDATE device_serial_number_register SET status='shipped',customer_id=:customer,updated_at=CURRENT_TIMESTAMP WHERE pcb_serial_number_id=:serial")->execute(['customer'=>$customerId,'serial'=>$serialId]);
                }
            }
            $batchUpdate=$pdo->prepare('UPDATE finished_pcb_batches SET available_quantity=available_quantity-:q,issued_quantity=issued_quantity+:q,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND available_quantity>=:minimum');
            $batchUpdate->execute(['q'=>$qtyInt,'id'=>$batchId,'minimum'=>$qtyInt]); if($batchUpdate->rowCount()!=1) throw new RuntimeException('Finished-PCB stock changed.');
            $pdo->prepare("INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id,movement_type,quantity,reference_type,reference_id,reason,performed_by,approved_by) VALUES (:batch,'dispatch',:quantity,'pcb_dispatch',:reference,'Direct PCB dispatch.',:user,:user)")->execute(['batch'=>$batchId,'quantity'=>$qtyInt,'reference'=>$dispatchId,'user'=>$userId]);
            $pdo->prepare("INSERT INTO pcb_dispatch_history (pcb_dispatch_id,event_type,old_status,new_status,note,changed_by) VALUES (:id,'direct_dispatch',NULL,'dispatched','Direct dispatch; approval workflow removed.',:user)")->execute(['id' => $dispatchId, 'user' => $userId]);
            log_activity($pdo, $userId, 'pcb_dispatch_recorded', 'PCB Dispatch', 'Recorded dispatch ' . $reference . ' directly.');
            $pdo->commit();
            set_flash('success', 'PCB dispatch recorded directly; finished stock updated.');
            redirect('dispatch/index.php?view=' . $dispatchId);
        }
        if ($action === 'return_submit') {
            $dispatchId = filter_var($_POST['dispatch_id'] ?? null, FILTER_VALIDATE_INT);
            $itemId = filter_var($_POST['dispatch_item_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = trim((string) ($_POST['return_quantity'] ?? ''));
            $date = trim((string) ($_POST['returned_date'] ?? ''));
            $reason = trim((string) ($_POST['return_reason'] ?? ''));
            if ($dispatchId === false || $dispatchId === null || $itemId === false || $itemId === null
                || !is_numeric($quantity) || (float) $quantity <= 0 || !dispatch_valid_date($date) || $reason === '') {
                throw new InvalidArgumentException('Choose a dispatch item and enter a valid return date, quantity, and reason.');
            }
            $dispatchCheck = $pdo->prepare("SELECT id,status FROM pcb_dispatch_register WHERE id=:id AND status='dispatched' FOR UPDATE");
            $dispatchCheck->execute(['id' => $dispatchId]);
            $dispatchCheckRow = $dispatchCheck->fetch();
            if (!$dispatchCheckRow) throw new InvalidArgumentException('Only dispatched PCB records can be returned.');
            $itemQuery = $pdo->prepare('SELECT i.*,b.has_individual_serials FROM pcb_dispatch_items i JOIN finished_pcb_batches b ON b.id=i.finished_pcb_batch_id WHERE i.id=:id AND i.pcb_dispatch_id=:dispatch FOR UPDATE');
            $itemQuery->execute(['id' => $itemId, 'dispatch' => $dispatchId]);
            $item = $itemQuery->fetch();
            if (!$item) throw new InvalidArgumentException('Choose a valid dispatched item.');
            $returnedQuery = $pdo->prepare("SELECT COALESCE(SUM(quantity),0) FROM pcb_dispatch_returns WHERE pcb_dispatch_item_id=:item AND status='approved'");
            $returnedQuery->execute(['item' => $itemId]);
            if ((float) $returnedQuery->fetchColumn() + (float) $quantity > (float) $item['quantity'] + 0.00005) throw new InvalidArgumentException('Returned quantity cannot exceed the dispatched quantity.');
            $reference = 'PCB-RTN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $returnInsert = $pdo->prepare("INSERT INTO pcb_dispatch_returns (return_reference,pcb_dispatch_id,pcb_dispatch_item_id,finished_pcb_batch_id,quantity,reason,returned_date,status,created_by,decided_by,decided_at) VALUES (:reference,:dispatch,:item,:batch,:quantity,:reason,:date,'approved',:user,:user,CURRENT_TIMESTAMP) RETURNING id");
            $returnInsert->execute(['reference' => $reference, 'dispatch' => $dispatchId, 'item' => $itemId, 'batch' => $item['finished_pcb_batch_id'], 'quantity' => $quantity, 'reason' => $reason, 'date' => $date, 'user' => $userId]);
            $returnId = (int) $returnInsert->fetchColumn();
            $serialText = trim((string) ($_POST['return_serial_numbers'] ?? ''));
            $serials = preg_split('/\R/u', $serialText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $serials = array_map(static fn(string $serial): string => trim($serial), $serials);
            if (in_array($item['has_individual_serials'], [true,1,'1','t','true'], true)) {
                if (floor((float)$quantity) !== (float)$quantity || count($serials) !== (int)$quantity || count(array_unique($serials)) !== count($serials)) throw new InvalidArgumentException('Enter one unique dispatched serial per returned PCB.');
                foreach ($serials as $serial) {
                    $serialQuery = $pdo->prepare("SELECT s.id FROM pcb_serial_numbers s JOIN dispatch_serial_number_details d ON d.pcb_serial_number_id=s.id JOIN pcb_dispatch_items i ON i.id=d.pcb_dispatch_item_id WHERE s.serial_number=:serial AND s.finished_pcb_batch_id=:batch AND i.id=:item AND s.status='dispatched' FOR UPDATE");
                    $serialQuery->execute(['serial' => $serial, 'batch' => $item['finished_pcb_batch_id'], 'item' => $itemId]);
                    $serialId = $serialQuery->fetchColumn();
                    if (!$serialId) throw new InvalidArgumentException('A returned serial is not dispatched on this item.');
                    $pdo->prepare('INSERT INTO pcb_dispatch_return_serials (pcb_dispatch_return_id,pcb_serial_number_id) VALUES (:return,:serial)')->execute(['return' => $returnId, 'serial' => $serialId]);
                }
            } elseif ($serials !== []) throw new InvalidArgumentException('This quantity-tracked batch cannot use individual return serials.');
            $pdo->prepare('UPDATE finished_pcb_batches SET available_quantity=available_quantity+:quantity,issued_quantity=GREATEST(issued_quantity-:quantity,0),updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['quantity'=>$quantity,'id'=>$item['finished_pcb_batch_id']]);
            if(in_array($item['has_individual_serials'],[true,1,'1','t','true'],true)){$pdo->prepare("UPDATE pcb_serial_numbers SET status='available',updated_at=CURRENT_TIMESTAMP WHERE id IN (SELECT pcb_serial_number_id FROM pcb_dispatch_return_serials WHERE pcb_dispatch_return_id=:return)")->execute(['return'=>$returnId]);}
            $pdo->prepare("INSERT INTO pcb_dispatch_history (pcb_dispatch_id,event_type,old_status,new_status,note,changed_by) VALUES (:id,'return_recorded','dispatched','dispatched',:note,:user)")->execute(['id' => $dispatchId, 'note' => $reference . ': ' . $reason . ' Direct return.', 'user' => $userId]);
            log_activity($pdo, $userId, 'pcb_dispatch_return_recorded', 'PCB Dispatch', 'Recorded PCB dispatch return ' . $reference . ' directly.');
            $pdo->commit(); set_flash('success', 'PCB dispatch return recorded directly and stock restored.'); redirect('dispatch/index.php?view=' . $dispatchId);
        }

        throw new InvalidArgumentException('The approval workflow has been removed. Submit dispatches and returns directly.');

        if (!$isAdmin) throw new InvalidArgumentException('Only administrators can decide PCB dispatches and returns.');
        if (in_array($action, ['return_approve','return_reject'], true)) {
            $returnId = filter_var($_POST['return_id'] ?? null, FILTER_VALIDATE_INT);
            $note = trim((string) ($_POST['decision_note'] ?? ''));
            if ($returnId === false || $returnId === null) throw new InvalidArgumentException('Choose a valid dispatch return.');
            $returnQuery = $pdo->prepare('SELECT r.*,d.created_by AS dispatch_created_by FROM pcb_dispatch_returns r JOIN pcb_dispatch_register d ON d.id=r.pcb_dispatch_id WHERE r.id=:id FOR UPDATE');
            $returnQuery->execute(['id' => $returnId]);
            $return = $returnQuery->fetch();
            if (!$return || $return['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted dispatch returns can be decided.');
            if ($action === 'return_reject') {
                if ($note === '') throw new InvalidArgumentException('Provide a rejection reason for the PCB dispatch return.');
                $pdo->prepare("UPDATE pcb_dispatch_returns SET status='rejected',decided_by=:user,decided_at=CURRENT_TIMESTAMP,decision_note=:note,updated_at=CURRENT_TIMESTAMP WHERE id=:id")
                    ->execute(['user'=>$userId,'note'=>$note,'id'=>$returnId]);
            } else {
                $batchLock = $pdo->prepare('SELECT * FROM finished_pcb_batches WHERE id=:id FOR UPDATE');
                $batchLock->execute(['id'=>$return['finished_pcb_batch_id']]);
                $batch=$batchLock->fetch();
                if(!$batch) throw new InvalidArgumentException('Returned finished-PCB batch not found.');
                $pdo->prepare('UPDATE finished_pcb_batches SET available_quantity=available_quantity+:quantity,issued_quantity=GREATEST(issued_quantity-:quantity,0),updated_at=CURRENT_TIMESTAMP WHERE id=:id')
                    ->execute(['quantity'=>$return['quantity'],'id'=>$return['finished_pcb_batch_id']]);
                $locationQuery=$pdo->prepare('SELECT storage_location_id FROM pcb_dispatch_item_locations WHERE pcb_dispatch_item_id=:item ORDER BY id LIMIT 1');
                $locationQuery->execute(['item'=>$return['pcb_dispatch_item_id']]);
                $locationId=$locationQuery->fetchColumn();
                if(!$locationId) throw new InvalidArgumentException('Original dispatch location cannot be determined for the return.');
                $pdo->prepare('INSERT INTO stock_location_balances (finished_pcb_batch_id,storage_location_id,available_quantity,reserved_quantity) VALUES (:batch,:location,:quantity,0) ON CONFLICT (finished_pcb_batch_id,storage_location_id) WHERE finished_pcb_batch_id IS NOT NULL DO UPDATE SET available_quantity=stock_location_balances.available_quantity+EXCLUDED.available_quantity,updated_at=CURRENT_TIMESTAMP')
                    ->execute(['batch'=>$return['finished_pcb_batch_id'],'location'=>$locationId,'quantity'=>$return['quantity']]);
                $pdo->prepare("UPDATE pcb_dispatch_returns SET status='approved',decided_by=:user,decided_at=CURRENT_TIMESTAMP,decision_note=:note,updated_at=CURRENT_TIMESTAMP WHERE id=:id")
                    ->execute(['user'=>$userId,'note'=>$note ?: null,'id'=>$returnId]);
                $serialRows=$pdo->prepare('SELECT pcb_serial_number_id FROM pcb_dispatch_return_serials WHERE pcb_dispatch_return_id=:id');
                $serialRows->execute(['id'=>$returnId]);
                foreach($serialRows->fetchAll() as $serialRow) $pdo->prepare("UPDATE pcb_serial_numbers SET status='available',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND status='dispatched'")->execute(['id'=>$serialRow['pcb_serial_number_id']]);
            }
            $pdo->prepare("INSERT INTO pcb_dispatch_history (pcb_dispatch_id,event_type,old_status,new_status,note,changed_by) VALUES (:dispatch,:event,'dispatched','dispatched',:note,:user)")
                ->execute(['dispatch'=>$return['pcb_dispatch_id'],'event'=>'return_'.$action,'note'=>$action==='return_reject'?$note:'Dispatch return approved.','user'=>$userId]);
            log_activity($pdo,$userId,'pcb_dispatch_'.$action,'PCB Dispatch','Decided PCB dispatch return '.$returnId.'.');
            $pdo->commit(); set_flash('success',$action==='return_approve'?'PCB dispatch return approved and stock restored.':'PCB dispatch return rejected.'); redirect('dispatch/index.php?view='.$return['pcb_dispatch_id']);
        }
        $dispatchId = filter_var($_POST['dispatch_id'] ?? null, FILTER_VALIDATE_INT);
        if ($dispatchId === false || $dispatchId === null || $dispatchId < 1) throw new InvalidArgumentException('Choose a valid dispatch.');
        $dispatchLock = $pdo->prepare('SELECT * FROM pcb_dispatch_register WHERE id=:id FOR UPDATE');
        $dispatchLock->execute(['id' => $dispatchId]);
        $dispatch = $dispatchLock->fetch();
        if (!$dispatch || $dispatch['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted dispatches can be decided.');
        if ((int) $dispatch['created_by'] === $userId) throw new InvalidArgumentException('A user cannot approve their own PCB dispatch.');
        $itemQuery = $pdo->prepare('SELECT * FROM pcb_dispatch_items WHERE pcb_dispatch_id=:id ORDER BY id FOR UPDATE');
        $itemQuery->execute(['id' => $dispatchId]);
        $items = $itemQuery->fetchAll();
        if (count($items) !== 1) throw new InvalidArgumentException('This screen supports one batch per dispatch register.');
        $item = $items[0];
        $note = trim((string) ($_POST['decision_note'] ?? ''));

        if ($action === 'reject') {
            if ($note === '') throw new InvalidArgumentException('Provide a reason for rejecting the dispatch.');
            $pdo->prepare("UPDATE pcb_dispatch_register SET status='rejected',approved_by=:user,approved_at=CURRENT_TIMESTAMP,rejection_reason=:reason,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['user' => $userId, 'reason' => $note, 'id' => $dispatchId]);
            $pdo->prepare("INSERT INTO pcb_dispatch_history (pcb_dispatch_id,event_type,old_status,new_status,note,changed_by) VALUES (:id,'rejected','submitted','rejected',:note,:user)")->execute(['id' => $dispatchId, 'note' => $note, 'user' => $userId]);
            log_activity($pdo, $userId, 'pcb_dispatch_rejected', 'PCB Dispatch', 'Rejected dispatch ' . $dispatch['dispatch_reference'] . '.');
        } elseif ($action === 'approve') {
            $batchQuery = $pdo->prepare('SELECT * FROM finished_pcb_batches WHERE id=:id FOR UPDATE');
            $batchQuery->execute(['id' => $item['finished_pcb_batch_id']]);
            $batch = $batchQuery->fetch();
            $quantity = (float) $item['quantity'];
            if (!$batch || !in_array($batch['is_qc_released'], [true,1,'1','t','true'], true) || (float) $batch['available_quantity'] + 0.00005 < $quantity) throw new InvalidArgumentException('Finished-PCB stock is held for QC or has changed; dispatch cannot proceed.');
            $serials = preg_split('/\R/u', trim((string) ($_POST['serial_numbers'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $serials = array_map(static fn(string $serial): string => trim($serial), $serials);
            if (in_array($batch['has_individual_serials'], [true, 1, '1', 't', 'true'], true)) {
                if (floor($quantity) !== $quantity || count($serials) !== (int) $quantity || count(array_unique($serials)) !== count($serials)) {
                    throw new InvalidArgumentException('This batch is individually serialized; enter one unique available serial for every dispatched PCB.');
                }
            } elseif ($serials !== []) {
                throw new InvalidArgumentException('This batch is tracked by quantity; no individual PCB serials are registered.');
            }
            $locationQuery = $pdo->prepare('SELECT id,storage_location_id,available_quantity FROM stock_location_balances WHERE finished_pcb_batch_id=:batch AND available_quantity>0 ORDER BY storage_location_id,id FOR UPDATE');
            $locationQuery->execute(['batch' => $batch['id']]);
            $locationRows = $locationQuery->fetchAll();
            $remaining = $quantity;
            $movement = $pdo->prepare("INSERT INTO finished_pcb_stock_movements (finished_pcb_batch_id,movement_type,quantity,reference_type,reference_id,from_location_id,reason,performed_by,approved_by) VALUES (:batch,'dispatch',:quantity,'pcb_dispatch',:reference,:location,:reason,:user,:user)");
            foreach ($locationRows as $locationRow) {
                if ($remaining <= 0.00005) break;
                $take = min((float) $locationRow['available_quantity'], $remaining);
                if ($take <= 0) continue;
                $amount = number_format($take, 4, '.', '');
                $debit = $pdo->prepare('UPDATE stock_location_balances SET available_quantity=available_quantity-:quantity,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND available_quantity>=:minimum');
                $debit->execute(['quantity' => $amount, 'id' => $locationRow['id'], 'minimum' => $amount]);
                if ($debit->rowCount() !== 1) throw new RuntimeException('Finished-PCB location stock changed; retry approval.');
                $pdo->prepare('INSERT INTO pcb_dispatch_item_locations (pcb_dispatch_item_id,storage_location_id,quantity) VALUES (:item,:location,:quantity)')->execute(['item' => $item['id'], 'location' => $locationRow['storage_location_id'], 'quantity' => $amount]);
                $movement->execute(['batch' => $batch['id'], 'quantity' => $amount, 'reference' => $dispatchId, 'location' => $locationRow['storage_location_id'], 'reason' => 'Approved direct PCB dispatch.', 'user' => $userId]);
                $remaining = round($remaining - $take, 4);
            }
            if ($remaining > 0.00005) throw new InvalidArgumentException('Location balances do not cover the finished batch available balance. Reconcile locations before dispatch.');
            $batchUpdate = $pdo->prepare('UPDATE finished_pcb_batches SET available_quantity=available_quantity-:quantity,issued_quantity=issued_quantity+:quantity,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND available_quantity>=:minimum');
            $batchUpdate->execute(['quantity' => $item['quantity'], 'id' => $batch['id'], 'minimum' => $item['quantity']]);
            if ($batchUpdate->rowCount() !== 1) throw new RuntimeException('Finished-PCB stock changed; retry approval.');
            foreach ($serials as $serial) {
                if ($serial === '' || strlen($serial) > 160) throw new InvalidArgumentException('PCB serial numbers must be 1-160 characters.');
                $serialQuery = $pdo->prepare("SELECT id FROM pcb_serial_numbers WHERE serial_number=:serial AND finished_pcb_batch_id=:batch AND status='available' FOR UPDATE");
                $serialQuery->execute(['serial' => $serial, 'batch' => $batch['id']]);
                $serialId = $serialQuery->fetchColumn();
                if ($serialId === false) throw new InvalidArgumentException('A serial is unavailable, dispatched, or belongs to another batch.');
                $pdo->prepare('INSERT INTO dispatch_serial_number_details (pcb_dispatch_item_id,finished_pcb_batch_id,pcb_serial_number_id,added_by) VALUES (:item,:batch,:serial,:user)')->execute(['item' => $item['id'], 'batch' => $batch['id'], 'serial' => $serialId, 'user' => $userId]);
                $pdo->prepare("UPDATE pcb_serial_numbers SET status='dispatched',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND status='available'")->execute(['id' => $serialId]);
            }
            $pdo->prepare("UPDATE pcb_dispatch_register SET status='dispatched',approved_by=:user,approved_at=CURRENT_TIMESTAMP,dispatched_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['user' => $userId, 'id' => $dispatchId]);
            $pdo->prepare("INSERT INTO pcb_dispatch_history (pcb_dispatch_id,event_type,old_status,new_status,note,changed_by) VALUES (:id,'dispatched','submitted','dispatched',:note,:user)")->execute(['id' => $dispatchId, 'note' => $note ?: null, 'user' => $userId]);
            log_activity($pdo, $userId, 'pcb_dispatch_approved', 'PCB Dispatch', 'Approved and dispatched ' . $dispatch['dispatch_reference'] . '.');
        } else {
            throw new InvalidArgumentException('Choose approve or reject.');
        }
        $pdo->commit();
        set_flash('success', $action === 'approve' ? 'Dispatch approved; finished PCB stock only was reduced.' : 'Dispatch rejected; no stock was changed.');
        redirect('dispatch/index.php?view=' . $dispatchId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log(sprintf('[PCB Dispatch] PDOException (SQLSTATE %s) user=%d action=%s: %s', $exception->getCode(), $userId, $action, $exception->getMessage()));
        if ($exception->getCode() === '23505') {
            $error = 'That dispatch reference or PCB serial number has already been dispatched.';
        } else {
            $error = 'The dispatch could not be completed. No stock change was committed.';
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log(sprintf('[PCB Dispatch] %s user=%d action=%s: %s', $exception::class, $userId, $action, $exception->getMessage()));
        $error = 'The dispatch could not be completed. No stock change was committed.';
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$whereParts = [];
$params = [];
if ($search !== '') { $whereParts[]='(d.dispatch_reference ILIKE :reference OR c.name ILIKE :customer OR b.batch_number ILIKE :batch OR m.model_code ILIKE :model)'; foreach(['reference','customer','batch','model'] as $key) $params[$key]='%'.$search.'%'; }
$where = $whereParts===[]?'':' WHERE '.implode(' AND ',$whereParts);
$count=$pdo->prepare('SELECT count(*) FROM pcb_dispatch_register d JOIN customers c ON c.id=d.customer_id LEFT JOIN pcb_dispatch_items i ON i.pcb_dispatch_id=d.id LEFT JOIN finished_pcb_batches b ON b.id=i.finished_pcb_batch_id LEFT JOIN pcb_versions v ON v.id=i.pcb_version_id LEFT JOIN pcb_models m ON m.id=v.model_id'.$where);
$count->execute($params); $total=(int)$count->fetchColumn();
$page=max(1,(int)($_GET['page']??1)); $perPage=25;
$list=$pdo->prepare('SELECT d.*,c.customer_code,c.name AS customer_name,u.name AS creator_name,a.name AS approver_name,i.quantity,b.batch_number,m.model_code,v.version_number FROM pcb_dispatch_register d JOIN customers c ON c.id=d.customer_id JOIN users u ON u.id=d.created_by LEFT JOIN users a ON a.id=d.approved_by LEFT JOIN pcb_dispatch_items i ON i.pcb_dispatch_id=d.id LEFT JOIN finished_pcb_batches b ON b.id=i.finished_pcb_batch_id LEFT JOIN pcb_versions v ON v.id=i.pcb_version_id LEFT JOIN pcb_models m ON m.id=v.model_id '.$where.' ORDER BY d.dispatch_date DESC,d.id DESC LIMIT :limit OFFSET :offset');
foreach($params as $key=>$value) $list->bindValue(':'.$key,$value);
$list->bindValue(':limit',$perPage,PDO::PARAM_INT); $list->bindValue(':offset',($page-1)*$perPage,PDO::PARAM_INT); $list->execute(); $dispatches=$list->fetchAll();
$viewId=filter_var($_GET['view']??null,FILTER_VALIDATE_INT); $detail=null; $detailItems=[]; $serialDetails=[]; $historyRows=[]; $returnRows=[];
if($viewId!==false&&$viewId!==null&&$viewId>0){
    $query=$pdo->prepare('SELECT d.*,c.customer_code,c.name AS customer_name,u.name AS creator_name,a.name AS approver_name FROM pcb_dispatch_register d JOIN customers c ON c.id=d.customer_id JOIN users u ON u.id=d.created_by LEFT JOIN users a ON a.id=d.approved_by WHERE d.id=:id'); $query->execute(['id'=>$viewId]); $detail=$query->fetch();
    if($detail){
        $query=$pdo->prepare('SELECT i.*,b.batch_number,b.has_individual_serials,b.available_quantity,m.model_code,v.version_number FROM pcb_dispatch_items i JOIN finished_pcb_batches b ON b.id=i.finished_pcb_batch_id JOIN pcb_versions v ON v.id=i.pcb_version_id JOIN pcb_models m ON m.id=v.model_id WHERE i.pcb_dispatch_id=:id'); $query->execute(['id'=>$viewId]); $detailItems=$query->fetchAll();
        $query=$pdo->prepare('SELECT s.serial_number,s.status FROM dispatch_serial_number_details d JOIN pcb_serial_numbers s ON s.id=d.pcb_serial_number_id JOIN pcb_dispatch_items i ON i.id=d.pcb_dispatch_item_id WHERE i.pcb_dispatch_id=:id ORDER BY s.serial_number'); $query->execute(['id'=>$viewId]); $serialDetails=$query->fetchAll();
        $query=$pdo->prepare('SELECT h.*,u.name AS changed_by FROM pcb_dispatch_history h JOIN users u ON u.id=h.changed_by WHERE h.pcb_dispatch_id=:id ORDER BY h.id DESC'); $query->execute(['id'=>$viewId]); $historyRows=$query->fetchAll();
        $query=$pdo->prepare('SELECT r.*,u.name AS creator_name,d.name AS decided_by_name FROM pcb_dispatch_returns r JOIN users u ON u.id=r.created_by LEFT JOIN users d ON d.id=r.decided_by WHERE r.pcb_dispatch_id=:id ORDER BY r.created_at DESC');
        $query->execute(['id'=>$viewId]); $returnRows=$query->fetchAll();
    }
}
$customers=$pdo->query("SELECT id,customer_code,name FROM customers WHERE status='active' ORDER BY name")->fetchAll();
$models=$pdo->query("SELECT id,model_code,name FROM pcb_models WHERE is_active=TRUE ORDER BY name,model_code")->fetchAll();
$versions=$pdo->query("SELECT v.id,v.model_id,m.model_code,v.version_number FROM pcb_versions v JOIN pcb_models m ON m.id=v.model_id WHERE v.status='active' AND m.is_active=TRUE ORDER BY m.name,v.version_number")->fetchAll();
$productionOrders=$pdo->query("SELECT o.id,o.order_number,COALESCE(o.manufacturer_name,'') AS manufacturer_name FROM production_orders o WHERE o.status IN ('approved','in_progress','completed') ORDER BY o.created_at DESC,o.id DESC LIMIT 200")->fetchAll();
$batches=$pdo->query("SELECT b.id,b.batch_number,b.pcb_version_id,v.model_id,b.available_quantity,(b.has_individual_serials OR EXISTS (SELECT 1 FROM pcb_serial_numbers sx WHERE sx.finished_pcb_batch_id=b.id)) AS has_individual_serials,m.model_code,v.version_number,COALESCE((SELECT string_agg(s.serial_number,',' ORDER BY s.serial_number) FROM pcb_serial_numbers s WHERE s.finished_pcb_batch_id=b.id AND s.status='available'),'') AS available_serials FROM finished_pcb_batches b JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id WHERE b.is_qc_released=TRUE AND b.available_quantity>0 ORDER BY m.name,v.version_number,b.received_date,b.id")->fetchAll();
render_layout_start('PCB Dispatch', 'pcb_dispatch');
?>
<div class="page-heading"><div><h1>PCB Dispatch</h1><p>Customer dispatch reduces approved finished-PCB stock only; component inventory is not touched.</p></div></div>
<?php if($error!==''): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if($detail): ?><a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/dispatch/index.php"><i class="bi bi-arrow-left me-1"></i>All dispatches</a><section class="panel p-4 mb-4"><div class="d-flex justify-content-between"><div><h2 class="section-title mt-0"><?=e($detail['dispatch_reference'])?></h2><p><?=e($detail['customer_code'])?> · <?=e($detail['customer_name'])?> · <?=e($detail['dispatch_date'])?></p></div></div><div class="row g-3"><div class="col-md-3"><span class="small text-secondary">Challan</span><div><?=e($detail['challan_number'])?></div></div><div class="col-md-4"><span class="small text-secondary">Transport</span><div><?=e($detail['transport_details'])?></div></div><div class="col-md-2"><span class="small text-secondary">Created by</span><div><?=e($detail['creator_name'])?></div></div><div class="col-md-3"><span class="small text-secondary">Approved by</span><div><?=e($detail['approver_name'])?></div></div></div><div class="table-wrap mt-3"><table class="table"><thead><tr><th>PCB</th><th>Batch</th><th>Quantity</th><th>Serial tracking</th></tr></thead><tbody><?php foreach($detailItems as $item): ?><tr><td><?=e($item['model_code'])?> · <?=e($item['version_number'])?></td><td><?=e($item['batch_number'])?></td><td><?=e($item['quantity'])?></td><td><?=$item['has_individual_serials']?'Individual serials required':'Quantity tracked'?></td></tr><?php endforeach; ?></tbody></table></div>
<?php if(false): ?><form method="post" class="row g-3 mt-2"><?=csrf_field()?><input type="hidden" name="dispatch_id" value="<?=e($detail['id'])?>"><div class="col-md-8"><label class="form-label">Individual PCB serials, one per line when batch is serialized</label><textarea class="form-control" name="serial_numbers" rows="3"></textarea></div><div class="col-md-4"><label class="form-label">Decision note</label><input class="form-control" name="decision_note" maxlength="1000"><button class="btn btn-primary w-100 mt-2" name="action" value="approve">Approve and dispatch</button><button class="btn btn-outline-danger w-100 mt-2" name="action" value="reject">Reject</button></div></form><?php endif; ?></section>
<?php if($detail['status']==='dispatched'): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit PCB dispatch return</h2><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="return_submit"><input type="hidden" name="dispatch_id" value="<?=e($detail['id'])?>"><div class="col-md-4"><label class="form-label">Dispatch item</label><select class="form-select" name="dispatch_item_id" required><?php foreach($detailItems as $item): ?><option value="<?=e($item['id'])?>"><?=e($item['batch_number'])?> · <?=e($item['quantity'])?> dispatched</option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Return quantity</label><input class="form-control" type="number" name="return_quantity" min="0.0001" step="0.0001" required></div><div class="col-md-3"><label class="form-label">Returned date</label><input class="form-control" type="date" name="returned_date" value="<?=e(date('Y-m-d'))?>" required></div><div class="col-md-3"><label class="form-label">Reason</label><input class="form-control" name="return_reason" required></div><div class="col-md-12"><label class="form-label">Serialized batch: returned serial numbers, one per line</label><textarea class="form-control" name="return_serial_numbers" rows="2"></textarea></div><div class="col-12"><button class="btn btn-primary" type="submit">Submit return</button></div></form></section>
<section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Dispatch returns</h2><div class="table-wrap"><table class="table"><thead><tr><th>Reference</th><th>Quantity</th><th>Reason</th><th>Status</th><th>Submitted by</th><th>Decision</th></tr></thead><tbody><?php foreach($returnRows as $ret): ?><tr><td><?=e($ret['return_reference'])?></td><td><?=e($ret['quantity'])?></td><td><?=e($ret['reason'])?></td><td><?=e($ret['status'])?></td><td><?=e($ret['creator_name'])?></td><td><?php if(false && $ret['status']==='submitted'): ?><form method="post" class="d-flex gap-2"><?=csrf_field()?><input type="hidden" name="action" value="return_approve"><input type="hidden" name="return_id" value="<?=e($ret['id'])?>"><input class="form-control form-control-sm" name="decision_note" placeholder="Decision note"><button class="btn btn-sm btn-primary" type="submit">Approve</button></form><form method="post" class="mt-1"><?=csrf_field()?><input type="hidden" name="action" value="return_reject"><input type="hidden" name="return_id" value="<?=e($ret['id'])?>"><input class="form-control form-control-sm mb-1" name="decision_note" placeholder="Required rejection reason"><button class="btn btn-sm btn-outline-danger" type="submit">Reject</button></form><?php else: ?><?=e($ret['decision_note'])?><?php endif; ?></td></tr><?php endforeach; ?><?php if($returnRows===[]): ?><tr><td colspan="6" class="text-secondary p-3">No dispatch returns recorded.</td></tr><?php endif; ?></tbody></table></div></section><?php endif; ?>
<section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Dispatched PCB serials</h2><div class="table-wrap"><table class="table"><thead><tr><th>Serial</th><th>Status</th></tr></thead><tbody><?php foreach($serialDetails as $serial): ?><tr><td><?=e($serial['serial_number'])?></td><td><?=e($serial['status'])?></td></tr><?php endforeach; ?><?php if($serialDetails===[]): ?><tr><td colspan="2" class="text-secondary p-3">This dispatch is tracked by batch quantity only.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="panel"><h2 class="section-title p-3 border-bottom m-0">Dispatch history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Date</th><th>Event</th><th>Note</th><th>By</th></tr></thead><tbody><?php foreach($historyRows as $event): ?><tr><td><?=e($event['created_at'])?></td><td><?=e($event['event_type'])?> · <?=e($event['old_status'])?> → <?=e($event['new_status'])?></td><td><?=e($event['note'])?></td><td><?=e($event['changed_by'])?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit PCB Dispatch</h2><?php if($customers===[]): ?><div class="alert alert-warning py-2">No active customers are available. Add an active customer before dispatch.</div><?php endif; ?><?php if($batches===[]): ?><div class="alert alert-warning py-2">No finished PCB batches with available stock are available.</div><?php endif; ?><form method="post" class="row g-3" id="dispatchForm"><?=csrf_field()?><input type="hidden" name="action" value="submit"><div class="col-md-3"><label class="form-label">Dispatch date</label><input class="form-control" type="date" name="dispatch_date" value="<?=e(date('Y-m-d'))?>" required></div><div class="col-md-4"><label class="form-label">Customer</label><select class="form-select" name="customer_id" required><option value="">Select customer</option><?php foreach($customers as $customer): ?><option value="<?=e($customer['id'])?>"><?=e($customer['customer_code'])?> · <?=e($customer['name'])?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">PCB model</label><select class="form-select" id="dispatchModel" name="pcb_model_id" required><option value="">Select model</option><?php foreach($models as $model): ?><option value="<?=e($model['id'])?>"><?=e($model['model_code'])?> · <?=e($model['name'])?></option><?php endforeach; ?></select></div>
<div class="col-md-2"><label class="form-label">PCB version</label><select class="form-select" name="pcb_version_id" id="dispatchVersion" required disabled><option value="">Select version</option><?php foreach($versions as $version): ?><option value="<?=e($version['id'])?>" data-model="<?=e($version['model_id'])?>"><?=e($version['model_code'])?> · <?=e($version['version_number'])?></option><?php endforeach; ?></select></div><div class="col-md-5"><label class="form-label">Finished PCB batch number</label><select class="form-select" name="finished_pcb_batch_id" id="dispatchBatch" required disabled><option value="">Select model &amp; version first</option></select></div><div class="col-md-2"><label class="form-label">Available quantity</label><input class="form-control" id="dispatchAvailableQty" value="0" readonly></div><div class="col-md-2"><label class="form-label">Dispatch quantity</label><input class="form-control" type="number" name="quantity" id="dispatchQuantity" min="1" step="1" required disabled></div><div class="col-md-3"><label class="form-label">Production order (optional)</label><select class="form-select" name="production_order_id"><option value="">None</option><?php foreach($productionOrders as $order): ?><option value="<?=e($order['id'])?>" data-manufacturer="<?=e($order['manufacturer_name'])?>"><?=e($order['order_number'])?></option><?php endforeach; ?></select></div><div class="col-md-4"><label class="form-label">Manufacturer</label><input class="form-control" name="manufacturer_name" id="dispatchManufacturer" maxlength="200"></div><div class="col-md-4"><label class="form-label">Dispatch Reference</label><input class="form-control" name="dispatch_reference" maxlength="80" required></div><div class="col-md-4"><label class="form-label">Invoice number (optional)</label><input class="form-control" name="invoice_number" maxlength="100"></div><div class="col-md-4"><label class="form-label">Challan number</label><input class="form-control" name="challan_number" maxlength="100"></div><div class="col-md-4"><label class="form-label">Transport details</label><input class="form-control" name="transport_details"></div><div class="col-md-4"><label class="form-label">Individual PCB Serial Numbers</label><select class="form-select" name="serial_numbers[]" id="dispatchSerials" multiple size="5" disabled></select><div class="form-text" id="dispatchSerialHelp">Select a batch to load its available serial numbers.</div></div><div class="col-md-6"><label class="form-label">Purpose</label><textarea class="form-control" name="purpose" rows="2"></textarea></div><div class="col-md-6"><label class="form-label">Remarks</label><textarea class="form-control" name="remarks" rows="2"></textarea></div><div class="col-md-12"><label class="form-label">Item remarks</label><input class="form-control" name="item_remarks"></div><div class="col-12"><span class="small text-danger d-none" id="dispatchStockMessage"></span><button class="btn btn-primary" id="dispatchSubmit" type="submit" disabled>Submit Dispatch</button></div></form></section>
<script>
(() => {
    const stockApi = <?= json_encode(APP_BASE . '/dispatch/stock_options.php') ?>;
    const dispatchForm = document.querySelector('#dispatchForm');
    const dispatchModel = document.querySelector('#dispatchModel');
    const dispatchVersion = document.querySelector('#dispatchVersion');
    const dispatchBatch = document.querySelector('#dispatchBatch');
    const dispatchAvailable = document.querySelector('#dispatchAvailableQty');
    const dispatchQuantity = document.querySelector('#dispatchQuantity');
    const dispatchSerials = document.querySelector('#dispatchSerials');
    const dispatchSerialHelp = document.querySelector('#dispatchSerialHelp');
    const dispatchStockMessage = document.querySelector('#dispatchStockMessage');
    const dispatchSubmit = document.querySelector('#dispatchSubmit');
    const productionOrder = document.querySelector('[name="production_order_id"]');
    const manufacturer = document.querySelector('#dispatchManufacturer');

    let modelSeq = 0;
    let versionSeq = 0;
    let batchSeq = 0;
    let activeVersionController = null;
    let activeBatchController = null;
    let selectedBatchTracked = false;
    let selectedBatchAvailable = 0;

    function fmtQty(value) {
        const num = Number(value);
        if (!Number.isFinite(num) || num <= 0) return '0';
        return Number.isInteger(num) ? String(num) : num.toFixed(4);
    }

    function setStockMessage(message) {
        if (!dispatchStockMessage) return;
        if (message) {
            dispatchStockMessage.textContent = message;
            dispatchStockMessage.classList.remove('d-none');
            dispatchStockMessage.classList.add('d-block', 'mb-2');
        } else {
            dispatchStockMessage.textContent = '';
            dispatchStockMessage.classList.add('d-none');
            dispatchStockMessage.classList.remove('d-block', 'mb-2');
        }
    }

    function clearBatchAndSerials(placeholderText = 'Select model & version first') {
        if (activeBatchController) {
            activeBatchController.abort();
            activeBatchController = null;
        }
        batchSeq++;
        selectedBatchTracked = false;
        selectedBatchAvailable = 0;
        if (dispatchBatch) {
            dispatchBatch.innerHTML = '<option value="">' + placeholderText + '</option>';
            dispatchBatch.value = '';
            dispatchBatch.disabled = true;
        }
        if (dispatchSerials) {
            dispatchSerials.innerHTML = '';
            dispatchSerials.disabled = true;
        }
        if (dispatchSerialHelp) {
            dispatchSerialHelp.textContent = 'Select a batch to load its available serial numbers.';
        }
        if (dispatchQuantity) {
            dispatchQuantity.value = '';
            dispatchQuantity.removeAttribute('max');
            dispatchQuantity.disabled = true;
        }
    }

    function validateDispatchSubmit() {
        if (!dispatchSubmit || !dispatchForm) return;
        const customer = dispatchForm.querySelector('[name="customer_id"]');
        const reference = dispatchForm.querySelector('[name="dispatch_reference"]');
        const qtyRaw = dispatchQuantity?.value?.trim() || '';
        const qty = parseInt(qtyRaw, 10);
        const qtyValid = /^\d+$/.test(qtyRaw) && Number.isFinite(qty) && qty >= 1 && qty <= selectedBatchAvailable;
        const selectedSerialCount = dispatchSerials ? dispatchSerials.selectedOptions.length : 0;
        const serialsValid = !selectedBatchTracked || selectedSerialCount === qty;

        dispatchSubmit.disabled = !(
            customer?.value &&
            dispatchModel?.value &&
            dispatchVersion?.value &&
            dispatchBatch?.value &&
            reference?.value?.trim() &&
            selectedBatchAvailable > 0 &&
            qtyValid &&
            serialsValid
        );
    }

    async function handleModelChange() {
        const mySeq = ++modelSeq;
        if (activeVersionController) {
            activeVersionController.abort();
            activeVersionController = null;
        }
        versionSeq++;
        const modelId = dispatchModel?.value || '';

        // Always reset version, batch, serials, available qty, and dispatch qty on model change.
        if (dispatchVersion) {
            dispatchVersion.innerHTML = '<option value="">Select version</option>';
            dispatchVersion.value = '';
            dispatchVersion.disabled = true;
        }
        if (dispatchAvailable) dispatchAvailable.value = '0';
        clearBatchAndSerials('Select version first');
        setStockMessage('');
        validateDispatchSubmit();

        if (!modelId) return;

        try {
            const response = await fetch(stockApi + '?model_id=' + encodeURIComponent(modelId), {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            });
            const data = await response.json();
            if (mySeq !== modelSeq) return;
            if (!response.ok || !data.ok || !Array.isArray(data.versions)) {
                setStockMessage(data.error || 'Could not load PCB versions.');
                return;
            }
            if (data.versions.length === 0) {
                setStockMessage('No active versions found for the selected PCB model.');
                return;
            }
            for (const version of data.versions) {
                const opt = document.createElement('option');
                opt.value = String(version.id);
                opt.textContent = version.model_code + ' · ' + version.version_number;
                dispatchVersion.appendChild(opt);
            }
            dispatchVersion.disabled = false;
        } catch (err) {
            if (mySeq !== modelSeq) return;
            setStockMessage('Could not load PCB versions.');
        }
    }

    async function handleVersionChange() {
        const mySeq = ++versionSeq;
        if (activeVersionController) {
            activeVersionController.abort();
            activeVersionController = null;
        }
        const modelId = dispatchModel?.value || '';
        const versionId = dispatchVersion?.value || '';

        clearBatchAndSerials('Loading batches…');
        if (dispatchAvailable) dispatchAvailable.value = '0';
        setStockMessage('');
        validateDispatchSubmit();

        if (!modelId || !versionId) {
            clearBatchAndSerials('Select model & version first');
            return;
        }

        activeVersionController = new AbortController();
        try {
            const params = new URLSearchParams({ model_id: modelId, version_id: versionId });
            const response = await fetch(stockApi + '?' + params.toString(), {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
                signal: activeVersionController.signal,
            });
            const data = await response.json();
            if (mySeq !== versionSeq) return;
            if (!response.ok || !data.ok || !Array.isArray(data.batches)) {
                clearBatchAndSerials('No batches available');
                setStockMessage(data.error || 'Could not load finished PCB stock.');
                return;
            }
            const totalAvailable = Number(data.available_quantity) || 0;
            if (dispatchAvailable) dispatchAvailable.value = fmtQty(totalAvailable);

            if (data.batches.length === 0 || totalAvailable <= 0) {
                clearBatchAndSerials('No available batches');
                setStockMessage('No available finished PCB stock for the selected model and version.');
                validateDispatchSubmit();
                return;
            }

            dispatchBatch.innerHTML = '<option value="">Select batch</option>';
            for (const batch of data.batches) {
                const opt = document.createElement('option');
                opt.value = String(batch.id);
                opt.dataset.available = String(batch.available_quantity);
                opt.dataset.tracked = batch.is_serialized ? '1' : '0';
                opt.textContent = batch.batch_number + ' · Avail: ' + fmtQty(batch.available_quantity) + (batch.is_serialized ? ' · Serial tracked' : '');
                dispatchBatch.appendChild(opt);
            }
            dispatchBatch.disabled = false;
            validateDispatchSubmit();
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (mySeq !== versionSeq) return;
            clearBatchAndSerials('Error loading batches');
            setStockMessage('Could not load finished PCB stock.');
        }
    }

    async function handleBatchChange() {
        const mySeq = ++batchSeq;
        if (activeBatchController) {
            activeBatchController.abort();
            activeBatchController = null;
        }
        selectedBatchTracked = false;
        selectedBatchAvailable = 0;
        if (dispatchSerials) {
            dispatchSerials.innerHTML = '';
            dispatchSerials.disabled = true;
        }
        if (dispatchQuantity) {
            dispatchQuantity.value = '';
            dispatchQuantity.removeAttribute('max');
            dispatchQuantity.disabled = true;
        }
        setStockMessage('');
        const batchId = dispatchBatch?.value || '';
        if (!batchId) {
            if (dispatchVersion?.value) {
                handleVersionChange();
            } else if (dispatchAvailable) {
                dispatchAvailable.value = '0';
            }
            validateDispatchSubmit();
            return;
        }

        if (dispatchSerialHelp) dispatchSerialHelp.textContent = 'Loading batch quantity and serial numbers…';
        activeBatchController = new AbortController();
        try {
            const response = await fetch(stockApi + '?batch_id=' + encodeURIComponent(batchId), {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
                signal: activeBatchController.signal,
            });
            const data = await response.json();
            if (mySeq !== batchSeq) return;
            if (!response.ok || !data.ok || !data.batch) {
                setStockMessage(data.error || 'Could not load batch details.');
                validateDispatchSubmit();
                return;
            }
            const batch = data.batch;
            selectedBatchAvailable = Number(batch.available_quantity) || 0;
            selectedBatchTracked = Boolean(batch.is_serialized);
            if (dispatchAvailable) dispatchAvailable.value = fmtQty(selectedBatchAvailable);

            if (selectedBatchAvailable <= 0) {
                setStockMessage('Selected batch has no available stock.');
                if (dispatchSerialHelp) dispatchSerialHelp.textContent = 'No available stock in this batch.';
                validateDispatchSubmit();
                return;
            }

            if (dispatchQuantity) {
                dispatchQuantity.max = String(Math.floor(selectedBatchAvailable));
                dispatchQuantity.disabled = false;
            }

            const serials = Array.isArray(batch.serials) ? batch.serials : [];
            if (selectedBatchTracked) {
                for (const serial of serials) {
                    const opt = document.createElement('option');
                    opt.value = serial;
                    opt.textContent = serial;
                    dispatchSerials.appendChild(opt);
                }
                dispatchSerials.disabled = serials.length === 0;
                if (dispatchSerialHelp) {
                    dispatchSerialHelp.textContent = serials.length > 0
                        ? 'Select exactly one serial number for each dispatched PCB (' + serials.length + ' available).'
                        : 'No available serial numbers in this batch.';
                }
            } else {
                if (dispatchSerialHelp) {
                    dispatchSerialHelp.textContent = 'Quantity-tracked batch (no individual serial numbers required).';
                }
            }
            validateDispatchSubmit();
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (mySeq !== batchSeq) return;
            setStockMessage('Could not load batch details.');
            validateDispatchSubmit();
        }
    }

    dispatchModel?.addEventListener('change', handleModelChange);
    dispatchVersion?.addEventListener('change', handleVersionChange);
    dispatchBatch?.addEventListener('change', handleBatchChange);
    dispatchForm?.addEventListener('input', validateDispatchSubmit);
    dispatchForm?.addEventListener('change', validateDispatchSubmit);
    productionOrder?.addEventListener('change', () => {
        const option = productionOrder.selectedOptions[0];
        if (option?.dataset.manufacturer && manufacturer) {
            manufacturer.value = option.dataset.manufacturer;
        }
    });

    // Clear initial static options on version selector until a model is picked.
    if (dispatchVersion && !dispatchModel?.value) {
        dispatchVersion.innerHTML = '<option value="">Select version</option>';
        dispatchVersion.disabled = true;
    }
    validateDispatchSubmit();
})();
</script>
<section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-10"><input class="form-control" name="q" value="<?=e($search)?>" placeholder="Search dispatch, customer, batch, PCB"></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Dispatch</th><th>Date</th><th>Customer</th><th>PCB</th><th>Batch</th><th>Quantity</th><th>Challan</th></tr></thead><tbody><?php foreach($dispatches as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?=e($row['id'])?>"><?=e($row['dispatch_reference'])?></a></td><td><?=e($row['dispatch_date'])?></td><td><?=e($row['customer_code'])?> · <?=e($row['customer_name'])?></td><td><?=e($row['model_code'])?> · <?=e($row['version_number'])?></td><td><?=e($row['batch_number'])?></td><td><?=e($row['quantity'])?></td><td><?=e($row['challan_number'])?></td></tr><?php endforeach; ?><?php if($dispatches===[]): ?><tr><td colspan="7" class="text-secondary p-3">No PCB outward transactions found. <a href="<?= e(APP_BASE) ?>/dispatch/index.php">Record PCB outward</a> after finished stock is received.</td></tr><?php endif; ?></tbody></table></div><?php if($total>$perPage): ?><nav class="d-flex justify-content-between p-3"><span><?=e(($page-1)*$perPage+1)?>–<?=e(min($page*$perPage,$total))?> of <?=e($total)?></span><span class="d-flex gap-2"><?php if($page>1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?=rawurlencode($search)?>&page=<?=$page-1?>">Previous</a><?php endif; ?><?php if($page*$perPage<$total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?=rawurlencode($search)?>&page=<?=$page+1?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php endif; ?>
<?php render_layout_end(); ?>
