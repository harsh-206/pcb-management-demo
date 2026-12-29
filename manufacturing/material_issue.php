<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_once dirname(__DIR__) . '/includes/production_stock.php';
require_login();

$userId = (int) current_user()['id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    try {
        $orderItemId = filter_var($_POST['production_order_item_id'] ?? null, FILTER_VALIDATE_INT);
        $componentId = filter_var($_POST['component_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = trim((string) ($_POST['quantity_requested'] ?? ''));
        $requestedDate = trim((string) ($_POST['requested_date'] ?? ''));
        $purpose = trim((string) ($_POST['purpose'] ?? ''));
        $date = DateTime::createFromFormat('!Y-m-d', $requestedDate);
        if ($orderItemId === false || $orderItemId === null || $orderItemId < 1 || $componentId === false || $componentId === null || $componentId < 1
            || !is_numeric($quantity) || (float) $quantity <= 0 || (float) $quantity >= 100000000000000
            || !$date || $date->format('Y-m-d') !== $requestedDate || $purpose === '' || strlen($purpose) > 2000) {
            throw new InvalidArgumentException('Choose a production item and BOM component, then enter a valid date, quantity, and purpose.');
        }
        $pdo->beginTransaction();
        $query = $pdo->prepare(
            "SELECT i.id,i.production_order_id,i.pcb_version_id,i.bom_revision_id,i.quantity_planned,
                    o.order_number,o.status AS order_status,bi.required_quantity,c.unit,c.unit_id
             FROM production_order_items i
             JOIN production_orders o ON o.id=i.production_order_id
             JOIN bom_items bi ON bi.bom_revision_id=i.bom_revision_id
             JOIN components c ON c.id=bi.component_id
             WHERE i.id=:item AND bi.component_id=:component AND o.status IN ('approved','in_progress')
             FOR UPDATE OF i,o"
        );
        $query->execute(['item' => $orderItemId, 'component' => $componentId]);
        $item = $query->fetch();
        if (!$item) throw new InvalidArgumentException('The selected component is not in an approved or in-progress production BOM.');
        $required = (float) $item['required_quantity'] * (float) $item['quantity_planned'];
        $issuedQuery = $pdo->prepare(
            "SELECT COALESCE(SUM(quantity_requested-quantity_returned-quantity_rejected),0)
             FROM material_issue_items
             WHERE production_order_item_id=:item AND component_id=:component AND status IN ('submitted','approved')"
        );
        $issuedQuery->execute(['item' => $orderItemId, 'component' => $componentId]);
        $alreadyRequested = (float) $issuedQuery->fetchColumn();
        if ($alreadyRequested + (float) $quantity > $required + 0.00005) {
            throw new InvalidArgumentException('Requested quantity would exceed the BOM requirement for this production order.');
        }

        $reference = 'OUT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $insert = $pdo->prepare(
            "INSERT INTO material_outward (reference_number,requested_date,component_id,pcb_version_id,production_order_id,production_reference,quantity_requested,unit,unit_id,purpose,remarks,manufacturer_name,requested_by,status)
             VALUES (:reference,:date,:component,:version,:order,:production,:quantity,:unit,:unit_id,:purpose,:remarks,:manufacturer,:user,'approved') RETURNING id"
        );
        $insert->execute([
            'reference' => $reference,
            'date' => $requestedDate,
            'component' => $componentId,
            'version' => $item['pcb_version_id'],
            'order' => $item['production_order_id'],
            'production' => $item['order_number'],
            'quantity' => $quantity,
            'unit' => $item['unit'],
            'unit_id' => $item['unit_id'],
            'purpose' => $purpose,
            'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null,
            'manufacturer' => trim((string) ($_POST['manufacturer_name'] ?? '')) ?: null,
            'user' => $userId,
        ]);
        $outwardId = (int) $insert->fetchColumn();
        $link = $pdo->prepare('UPDATE material_issue_items SET production_order_item_id=:item WHERE material_outward_id=:outward AND legacy_source=TRUE');
        $link->execute(['item' => $orderItemId, 'outward' => $outwardId]);
        if ($link->rowCount() !== 1) throw new RuntimeException('The issue line could not be linked to the production order.');
        store_private_document($pdo, $_FILES['document'] ?? [], 'material_outward', $outwardId, $userId);
        if (component_available_quantity($pdo, $componentId) + 0.00005 < (float) $quantity) {
            throw new InvalidArgumentException('Insufficient available stock in Component Inventory. No stock change was committed.');
        }
        $batches=$pdo->prepare('SELECT id,available_quantity FROM inventory_batches WHERE component_id=:component AND available_quantity>0 ORDER BY received_date,id FOR UPDATE');
        $batches->execute(['component'=>$componentId]);
        $remaining=(float)$quantity;
        foreach($batches->fetchAll() as $batch){
            if($remaining<=0.00005)break;
            $take=min((float)$batch['available_quantity'],$remaining);
            if($take<=0.00005)continue;
            $takeNumber=number_format($take,4,'.','');
            $debit=$pdo->prepare('UPDATE inventory_batches SET available_quantity=available_quantity-:q,issued_quantity=issued_quantity+:q,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND available_quantity>=:minimum');
            $debit->execute(['q'=>$takeNumber,'id'=>$batch['id'],'minimum'=>$takeNumber]);
            if($debit->rowCount()!=1)throw new RuntimeException('Inventory changed during issue.');
            $allocation=$pdo->prepare('INSERT INTO outward_allocations (outward_id,batch_id,quantity_issued) VALUES (:outward,:batch,:quantity) RETURNING id');
            $allocation->execute(['outward'=>$outwardId,'batch'=>$batch['id'],'quantity'=>$takeNumber]);
            $allocationId=(int)$allocation->fetchColumn();
            $pdo->prepare("INSERT INTO material_issue_batch_history (outward_allocation_id,event_type,quantity,note,changed_by) VALUES (:allocation,'issued',:quantity,'Direct production FIFO issue.',:user)")->execute(['allocation'=>$allocationId,'quantity'=>$takeNumber,'user'=>$userId]);
            $pdo->prepare("INSERT INTO stock_movements (batch_id,component_id,movement_type,quantity,reference_type,reference_id,from_location_id,reason,performed_by,approved_by) VALUES (:batch,:component,'issue',:quantity,'material_outward',:reference,NULL,'Direct production FIFO issue.',:user,:user)")->execute(['batch'=>$batch['id'],'component'=>$componentId,'quantity'=>$takeNumber,'reference'=>$outwardId,'user'=>$userId]);
            $remaining=round($remaining-$take,4);
        }
        if($remaining>0.00005)throw new InvalidArgumentException('Insufficient eligible stock. No stock change was committed.');
        $pdo->prepare("UPDATE material_outward SET quantity_issued=quantity_requested,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['id'=>$outwardId]);
        $pdo->prepare("INSERT INTO outward_history (outward_id,event_type,old_status,new_status,note,changed_by) VALUES (:id,'direct_fifo',NULL,'approved','Direct production FIFO issue.',:user)")->execute(['id' => $outwardId, 'user' => $userId]);
        log_activity($pdo, $userId, 'production_material_issue_recorded', 'Manufacturing', 'Recorded material issue ' . $reference . ' directly for ' . $item['order_number'] . '.');
        $pdo->commit();
        set_flash('success', 'Production material issue recorded directly using FIFO.');
        redirect('material_outward/index.php?view=' . $outwardId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The production issue could not be saved. No stock was changed.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The production issue could not be saved. No stock was changed.';
    }
}

$productionItems = $pdo->query(
    "SELECT i.id,i.quantity_planned,o.order_number,o.status,o.planned_start_date,m.model_code,v.version_number,r.revision_number
     FROM production_order_items i JOIN production_orders o ON o.id=i.production_order_id
     JOIN pcb_versions v ON v.id=i.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
     LEFT JOIN bom_revisions r ON r.id=i.bom_revision_id
     WHERE o.status IN ('approved','in_progress') AND i.status IN ('planned','in_progress')
     ORDER BY o.planned_start_date NULLS LAST,o.order_number"
)->fetchAll();
$requirements = $pdo->query(
    "SELECT i.id AS production_order_item_id,b.component_id,o.order_number,m.model_code,v.version_number,
            c.component_code,c.name AS component_name,c.manufacturer,c.manufacturer_part_number,c.unit,
            b.required_quantity*i.quantity_planned AS required_quantity
     FROM production_order_items i JOIN production_orders o ON o.id=i.production_order_id
     JOIN bom_items b ON b.bom_revision_id=i.bom_revision_id JOIN components c ON c.id=b.component_id
     JOIN pcb_versions v ON v.id=i.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
     WHERE o.status IN ('approved','in_progress') AND i.status IN ('planned','in_progress')
     ORDER BY o.order_number,b.id,c.component_code"
)->fetchAll();
foreach ($requirements as &$requirementRow) {
    $reqComponentId = (int) $requirementRow['component_id'];
    $reqOrderItemId = (int) $requirementRow['production_order_item_id'];
    $reqTotal = round((float) $requirementRow['required_quantity'], 4);
    $reqAvailable = component_available_quantity($pdo, $reqComponentId);
    $reqIssued = production_component_issued_quantity($pdo, $reqOrderItemId, $reqComponentId);
    $requirementRow['available_quantity'] = $reqAvailable;
    $requirementRow['issued_quantity'] = $reqIssued;
    $requirementRow['shortage'] = round(max($reqTotal - $reqAvailable, 0.0), 4);
}
unset($requirementRow);
$requests = $pdo->query(
    'SELECT mi.id,mi.quantity_requested,mi.quantity_issued,mi.status,o.reference_number,po.order_number,oi.production_order_id,
            c.component_code,c.name AS component_name,u.name AS requester
     FROM material_issue_items mi JOIN material_outward o ON o.id=mi.material_outward_id
     JOIN production_orders po ON po.id=o.production_order_id JOIN components c ON c.id=mi.component_id
     JOIN production_order_items oi ON oi.id=mi.production_order_item_id
     JOIN users u ON u.id=mi.created_by WHERE mi.production_order_item_id IS NOT NULL
     ORDER BY mi.created_at DESC,mi.id DESC LIMIT 100'
)->fetchAll();
render_layout_start('Production Material Issue', 'production_material_issue');
?>
<div class="page-heading"><div><h1>Production Material Issue</h1><p>Request only BOM quantities for approved production orders; stock is deducted after approval.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit material issue</h2>
<?php if ($requirements === []): ?><div class="empty-state p-0"><div><strong>Approved production order required</strong><span>Approve a production order before requesting its BOM components.</span></div></div><?php else: ?>
<form method="post" enctype="multipart/form-data" class="row g-3"><?= csrf_field() ?>
<div class="col-md-4"><label class="form-label">Production item</label><select class="form-select" name="production_order_item_id" required><option value="">Select order</option><?php foreach ($productionItems as $item): ?><option value="<?= e($item['id']) ?>"><?= e($item['order_number']) ?> · <?= e($item['model_code']) ?> <?= e($item['version_number']) ?> · Rev <?= e($item['revision_number']) ?></option><?php endforeach; ?></select></div>
<div class="col-md-4"><label class="form-label">BOM component</label><select class="form-select" name="component_id" required><option value="">Select component</option><?php foreach ($requirements as $requirement): ?><option value="<?= e($requirement['component_id']) ?>" data-order-item="<?= e($requirement['production_order_item_id']) ?>"><?= e($requirement['order_number']) ?> · <?= e($requirement['component_code']) ?> · Req <?= e(number_format((float)$requirement['required_quantity'],4,'.','')) ?> · Avail <?= e(number_format((float)$requirement['available_quantity'],4,'.','')) ?> · Issued <?= e(number_format((float)$requirement['issued_quantity'],4,'.','')) ?> · Short <?= e(number_format((float)$requirement['shortage'],4,'.','')) ?></option><?php endforeach; ?></select></div>
<div class="col-md-2"><label class="form-label">Request date</label><input class="form-control" type="date" name="requested_date" value="<?= e(date('Y-m-d')) ?>" required></div><div class="col-md-2"><label class="form-label">Quantity</label><input class="form-control" type="number" name="quantity_requested" min="0.0001" step="0.0001" required></div>
<div class="col-md-4"><label class="form-label">Manufacturer</label><input class="form-control" name="manufacturer_name" maxlength="200" placeholder="Outside manufacturer"></div><div class="col-md-4"><label class="form-label">Purpose</label><input class="form-control" name="purpose" maxlength="2000" value="Production material issue" required></div><div class="col-md-4"><label class="form-label">Supporting document</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-12"><button class="btn btn-primary" type="submit">Submit for approval</button></div></form>
<?php endif; ?></section>
<section class="panel"><h2 class="section-title p-3 border-bottom m-0">Production-linked issues</h2><div class="table-wrap"><table class="table"><thead><tr><th>Issue reference</th><th>Production order</th><th>Component</th><th>Requested / issued</th><th>Status</th><th>Requester</th></tr></thead><tbody><?php foreach($requests as $request): ?><tr><td><a href="<?= e(APP_BASE) ?>/material_outward/index.php?view=<?= e($request['id']) ?>"><?= e($request['reference_number']) ?></a></td><td><a href="<?= e(APP_BASE) ?>/manufacturing/index.php?view=<?= e($request['production_order_id']) ?>"><?= e($request['order_number']) ?></a></td><td><?= e($request['component_code']) ?> · <?= e($request['component_name']) ?></td><td><?= e($request['quantity_requested']) ?> / <?= e($request['quantity_issued']) ?></td><td><?= e($request['status']) ?></td><td><?= e($request['requester']) ?></td></tr><?php endforeach; ?><?php if($requests===[]): ?><tr><td colspan="6" class="text-secondary p-3">No material issues recorded. Create a production order and record a real issue after component inward.</td></tr><?php endif; ?></tbody></table></div></section>
<script>
document.querySelectorAll('select[name="production_order_item_id"], select[name="component_id"]').forEach((select) => select.addEventListener('change', () => {
    const itemSelect = document.querySelector('select[name="production_order_item_id"]');
    const componentSelect = document.querySelector('select[name="component_id"]');
    const selectedItem = itemSelect?.value;
    for (const option of componentSelect?.options ?? []) {
        option.hidden = option.value !== '' && option.dataset.orderItem !== selectedItem;
    }
    if (componentSelect?.selectedOptions[0]?.hidden) componentSelect.value = '';
}));
</script>
<?php render_layout_end(); ?>
