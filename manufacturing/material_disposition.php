<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();
$isAdmin = true; // Employees share full operational permissions with Admin.

$statusFilter=(string)($_GET['status']??'');
$where=in_array($statusFilter,['approved','in_progress','completed'],true)?' WHERE o.status=:order_status':'';
$sql="SELECT a.id AS allocation_id,a.quantity_issued,a.quantity_consumed,a.quantity_returned,a.quantity_rejected,
             mi.id AS issue_item_id,mi.quantity_issued AS item_issued,mi.quantity_consumed AS item_consumed,
             mi.quantity_returned AS item_returned,mi.quantity_rejected AS item_rejected,
             o.id AS order_id,o.order_number,o.status AS order_status,mo.reference_number,
             c.id AS component_id,c.component_code,c.name AS component_name,b.id AS batch_id,b.lot_number,b.received_date,
             s.name AS supplier_name,i.reference_number AS inward_reference,
             creator.name AS requester,
             COALESCE((
                 SELECT string_agg(d.device_serial_number || ' (' || u.quantity_used::text || ')', ', ' ORDER BY d.device_serial_number)
                   FROM device_component_batch_usage u
                   JOIN device_serial_number_register d ON d.id=u.device_serial_id
                  WHERE u.component_batch_id=b.id
                    AND u.component_id=c.id
                    AND u.material_issue_item_id=mi.id
             ), '') AS used_on_serials
      FROM outward_allocations a
      JOIN material_issue_items mi ON mi.id=a.material_issue_item_id
      JOIN material_outward mo ON mo.id=mi.material_outward_id
      JOIN production_order_items oi ON oi.id=mi.production_order_item_id
      JOIN production_orders o ON o.id=oi.production_order_id
      JOIN components c ON c.id=mi.component_id
      JOIN inventory_batches b ON b.id=a.batch_id
      JOIN suppliers s ON s.id=b.supplier_id
      JOIN material_inward i ON i.id=b.inward_id
      JOIN users creator ON creator.id=mo.requested_by" . $where . "
      ORDER BY o.created_at DESC,o.order_number,c.component_code,b.received_date,b.id";
$query=$pdo->prepare($sql);
if($where!=='')$query->execute(['order_status'=>$statusFilter]);else$query->execute();
$allocations=$query->fetchAll();
render_layout_start('Material Returns and Rejections','material_disposition');
?>
<div class="page-heading"><div><h1>Material Returns and Rejections</h1><p>Batch-level reconciliation synchronized with Production Management. Remaining = Issued − Consumed − Returned − Rejected.</p></div></div>
<section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-10"><label class="visually-hidden" for="orderStatus">Production status</label><select class="form-select" id="orderStatus" name="status"><option value="">All production orders</option><?php foreach(['approved','in_progress','completed'] as $status): ?><option value="<?=e($status)?>" <?=$statusFilter===$status?'selected':''?>><?=e(ucfirst(str_replace('_',' ',$status)))?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100">Filter</button></div></form>
<div class="table-wrap"><table class="table"><thead><tr><th>Production order / issue</th><th>Component</th><th>Batch / inward</th><th>Issued</th><th>Consumed</th><th>Returned</th><th>Rejected</th><th>Remaining</th><th>Disposition</th></tr></thead><tbody>
<?php foreach($allocations as $row): $remaining=round((float)$row['quantity_issued']-(float)$row['quantity_consumed']-(float)$row['quantity_returned']-(float)$row['quantity_rejected'],4); $displayRemaining=max(0.0,$remaining); ?><tr><td><a class="text-success fw-semibold" href="<?=e(APP_BASE)?>/manufacturing/index.php?view=<?=e($row['order_id'])?>"><?=e($row['order_number'])?></a><span class="d-block small text-secondary"><?=e($row['reference_number'])?> · <?=e($row['requester'])?></span></td><td><?=e($row['component_code'])?> · <?=e($row['component_name'])?></td><td><?=e($row['lot_number'])?><span class="d-block small text-secondary"><?=e($row['supplier_name'])?> · <?=e($row['inward_reference'])?></span><?php if($row['used_on_serials']!==''): ?><span class="d-block small text-secondary">Serials: <?=e($row['used_on_serials'])?></span><?php endif; ?></td><td><?=e(number_format((float)$row['quantity_issued'],4,'.',''))?></td><td><?=e(number_format((float)$row['quantity_consumed'],4,'.',''))?></td><td><?=e(number_format((float)$row['quantity_returned'],4,'.',''))?></td><td><?=e(number_format((float)$row['quantity_rejected'],4,'.',''))?></td><td class="<?=$displayRemaining>0.00005?'fw-semibold':'text-secondary'?>"><?=e(number_format($displayRemaining,4,'.',''))?></td><td>
<?php if($isAdmin && $displayRemaining>0.00005 && $row['order_status']!=='submitted'): ?><form method="post" action="<?=e(APP_BASE)?>/manufacturing/index.php?view=<?=e($row['order_id'])?>" class="d-grid gap-2" style="min-width:230px"><?=csrf_field()?><input type="hidden" name="action" value="record_disposition"><input type="hidden" name="return_to" value="material_disposition"><input type="hidden" name="order_id" value="<?=e($row['order_id'])?>"><input type="hidden" name="outward_allocation_id" value="<?=e($row['allocation_id'])?>"><select class="form-select form-select-sm" name="disposition" required><option value="">Select</option><option value="returned">Return to stock</option><option value="rejected">Reject / scrap</option></select><input class="form-control form-control-sm" type="number" name="quantity" min="0.0001" max="<?=e(number_format($displayRemaining,4,'.',''))?>" step="0.0001" required><input class="form-control form-control-sm" name="disposition_note" maxlength="1000" placeholder="Reason" required><button class="btn btn-sm btn-primary" type="submit">Record disposition</button></form><?php else: ?><span class="small text-secondary">No unused remaining quantity</span><?php endif; ?></td></tr><?php endforeach; ?>
<?php if($allocations===[]): ?><tr><td colspan="9" class="text-secondary p-3">No production-linked batch allocations are recorded.</td></tr><?php endif; ?>
</tbody></table></div></section>
<?php render_layout_end(); ?>
