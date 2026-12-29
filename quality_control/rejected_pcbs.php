<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();
$isAdmin = (current_user()['role'] ?? '') === 'admin';
$userId = (int) current_user()['id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
    $status = (string) ($_POST['status'] ?? '');
    $note = trim((string) ($_POST['note'] ?? ''));
    $returnReference = trim((string) ($_POST['return_reference'] ?? ''));
    $inspectionReference = trim((string) ($_POST['inspection_reference'] ?? ''));
    $returnedDate = trim((string) ($_POST['returned_date'] ?? '')) ?: null;
    $replacement = trim((string) ($_POST['replacement_received_quantity'] ?? '0'));
    $scrapped = trim((string) ($_POST['scrapped_quantity'] ?? '0'));
    if ($id === false || $id === null || $id < 1 || !in_array($status, ['pending','returned','replacement_received','scrapped','closed'], true)
        || $note === '' || !is_numeric($replacement) || !is_numeric($scrapped) || (float)$replacement < 0 || (float)$scrapped < 0) {
        $error = 'Choose a disposition, provide a note, and enter nonnegative replacement/scrap quantities.';
    } elseif ($status === 'returned' && ($returnReference === '' || $returnedDate === null)) {
        $error = 'Return reference and date are required when marking PCBs returned.';
    } else {
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT id,status,rejected_quantity FROM rejected_pcb_register WHERE id=:id FOR UPDATE');
            $lock->execute(['id' => $id]);
            $record = $lock->fetch();
            if (!$record) throw new InvalidArgumentException('Rejected PCB record not found.');
            if ((float)$replacement + (float)$scrapped > (float)$record['rejected_quantity'] + 0.00005) throw new InvalidArgumentException('Replacement received and scrapped quantities cannot exceed the rejected quantity.');
            if ($returnedDate !== null) {
                $date = DateTime::createFromFormat('!Y-m-d', $returnedDate);
                if (!$date || $date->format('Y-m-d') !== $returnedDate) throw new InvalidArgumentException('Enter a valid return date.');
            }
            $pdo->prepare('UPDATE rejected_pcb_register SET status=:status,return_reference=:return_reference,returned_date=:returned_date,replacement_received_quantity=:replacement,scrapped_quantity=:scrapped,inspection_reference=:inspection,remarks=:remarks,updated_by=:user,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute([
                'status'=>$status,'return_reference'=>$returnReference?:null,'returned_date'=>$returnedDate,'replacement'=>$replacement,
                'scrapped'=>$scrapped,'inspection'=>$inspectionReference?:null,'remarks'=>trim((string)($_POST['remarks']??''))?:null,'user'=>$userId,'id'=>$id,
            ]);
            $pdo->prepare('INSERT INTO rejected_material_history (rejected_material_id,rejected_pcb_id,old_status,new_status,note,changed_by) VALUES (NULL,:id,:old,:new,:note,:user)')->execute(['id'=>$id,'old'=>$record['status'],'new'=>$status,'note'=>$note,'user'=>$userId]);
            log_activity($pdo,$userId,'rejected_pcb_disposition_changed','Rejected PCB','Changed rejected PCB disposition #' . $id . ' to ' . $status . '.');
            $pdo->commit(); set_flash('success','Rejected PCB disposition and history updated. Replacement quantity only enters usable stock through a separately approved PCB inward.'); redirect('quality_control/rejected_pcbs.php?view='.$id);
        } catch (InvalidArgumentException $exception) {
            if($pdo->inTransaction())$pdo->rollBack(); $error=$exception->getMessage();
        } catch (Throwable $exception) {
            if($pdo->inTransaction())$pdo->rollBack(); $error='Rejected-PCB disposition could not be saved.';
        }
    }
}

$search=trim((string)($_GET['q']??'')); $statusFilter=(string)($_GET['status']??'');
$conditions=[];$params=[];
if($search!==''){$conditions[]='(r.rejection_reference ILIKE :reference OR m.model_code ILIKE :model OR v.version_number ILIKE :version OR COALESCE(b.batch_number,d.batch_number) ILIKE :batch OR s.name ILIKE :supplier)';foreach(['reference','model','version','batch','supplier'] as $key)$params[$key]='%'.$search.'%';}
if(in_array($statusFilter,['pending','returned','replacement_received','scrapped','closed'],true)){$conditions[]='r.status=:status';$params['status']=$statusFilter;}
$where=$conditions===[]?'':' WHERE '.implode(' AND ',$conditions);
$from=' FROM rejected_pcb_register r JOIN pcb_versions v ON v.id=r.pcb_version_id JOIN pcb_models m ON m.id=v.model_id LEFT JOIN suppliers s ON s.id=r.supplier_id LEFT JOIN finished_pcb_batches b ON b.id=r.finished_pcb_batch_id LEFT JOIN inward_item_details d ON d.id=r.pcb_inward_item_id';
$count=$pdo->prepare('SELECT count(*)'.$from.$where);$count->execute($params);$total=(int)$count->fetchColumn();
$page=max(1,(int)($_GET['page']??1));$perPage=25;
$list=$pdo->prepare('SELECT r.id,r.rejection_reference,r.rejected_date,r.rejected_quantity,r.status,r.return_reference,r.inspection_reference,m.model_code,v.version_number,s.name AS supplier_name,COALESCE(b.batch_number,d.batch_number) AS batch_number'.$from.$where.' ORDER BY r.rejected_date DESC,r.id DESC LIMIT :limit OFFSET :offset');
foreach($params as $key=>$value)$list->bindValue(':'.$key,$value);$list->bindValue(':limit',$perPage,PDO::PARAM_INT);$list->bindValue(':offset',($page-1)*$perPage,PDO::PARAM_INT);$list->execute();$rows=$list->fetchAll();
$viewId=filter_var($_GET['view']??null,FILTER_VALIDATE_INT);$detail=null;$history=[];
if($viewId!==false&&$viewId!==null&&$viewId>0){$query=$pdo->prepare('SELECT r.*,m.model_code,m.name AS model_name,v.version_number,s.supplier_code,s.name AS supplier_name,COALESCE(b.batch_number,d.batch_number) AS batch_number FROM rejected_pcb_register r JOIN pcb_versions v ON v.id=r.pcb_version_id JOIN pcb_models m ON m.id=v.model_id LEFT JOIN suppliers s ON s.id=r.supplier_id LEFT JOIN finished_pcb_batches b ON b.id=r.finished_pcb_batch_id LEFT JOIN inward_item_details d ON d.id=r.pcb_inward_item_id WHERE r.id=:id');$query->execute(['id'=>$viewId]);$detail=$query->fetch();if($detail){$query=$pdo->prepare('SELECT h.old_status,h.new_status,h.note,h.created_at,u.name AS changed_by FROM rejected_material_history h JOIN users u ON u.id=h.changed_by WHERE h.rejected_pcb_id=:id ORDER BY h.id DESC');$query->execute(['id'=>$viewId]);$history=$query->fetchAll();}}
render_layout_start('Rejected PCBs','rejected_pcbs');
?>
<div class="page-heading"><div><h1>Rejected PCBs</h1><p>PCB rejects stay separate from component rejects and never count as usable finished stock.</p><a class="small text-success" href="<?=e(APP_BASE)?>/quality_control/rejected_materials.php">Component rejection register</a></div></div>
<?php if($error!==''): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if($detail): ?><a class="btn btn-outline-secondary mb-3" href="rejected_pcbs.php"><i class="bi bi-arrow-left me-1"></i>All rejected PCBs</a><section class="panel p-4 mb-4"><div class="d-flex justify-content-between"><div><h2 class="section-title mt-0"><?=e($detail['rejection_reference'])?></h2><p><?=e($detail['model_code'])?> · <?=e($detail['version_number'])?> · <?=e($detail['supplier_name'])?></p></div><span class="badge-status badge-inactive"><?=e(str_replace('_',' ',$detail['status']))?></span></div><div class="row g-3"><div class="col-md-3"><span class="small text-secondary">Batch / lot</span><div><?=e($detail['batch_number'])?></div></div><div class="col-md-3"><span class="small text-secondary">Rejected quantity</span><div><?=e($detail['rejected_quantity'])?></div></div><div class="col-md-3"><span class="small text-secondary">Inspection reference</span><div><?=e($detail['inspection_reference'])?></div></div><div class="col-md-3"><span class="small text-secondary">Return reference / date</span><div><?=e($detail['return_reference'])?> · <?=e($detail['returned_date'])?></div></div><div class="col-md-6"><span class="small text-secondary">Replacement received / scrapped</span><div><?=e($detail['replacement_received_quantity'])?> / <?=e($detail['scrapped_quantity'])?></div></div><div class="col-12"><span class="small text-secondary">Reason / remarks</span><div><?=nl2br(e($detail['reason']))?><br><?=nl2br(e($detail['remarks']))?></div></div></div>
<?php if($isAdmin): ?><hr><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="id" value="<?=e($detail['id'])?>"><div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status"><?php foreach(['pending','returned','replacement_received','scrapped','closed'] as $status): ?><option value="<?=e($status)?>" <?=$detail['status']===$status?'selected':''?>><?=e(ucfirst(str_replace('_',' ',$status)))?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Return reference</label><input class="form-control" name="return_reference" value="<?=e($detail['return_reference'])?>"></div><div class="col-md-3"><label class="form-label">Returned date</label><input class="form-control" type="date" name="returned_date" value="<?=e($detail['returned_date'])?>"></div><div class="col-md-3"><label class="form-label">Inspection reference</label><input class="form-control" name="inspection_reference" value="<?=e($detail['inspection_reference'])?>"></div><div class="col-md-3"><label class="form-label">Replacement received quantity</label><input class="form-control" type="number" name="replacement_received_quantity" min="0" step="0.0001" value="<?=e($detail['replacement_received_quantity'])?>"></div><div class="col-md-3"><label class="form-label">Scrapped quantity</label><input class="form-control" type="number" name="scrapped_quantity" min="0" step="0.0001" value="<?=e($detail['scrapped_quantity'])?>"></div><div class="col-md-3"><label class="form-label">Change note</label><input class="form-control" name="note" required></div><div class="col-md-3"><label class="form-label">Remarks</label><input class="form-control" name="remarks" value="<?=e($detail['remarks'])?>"></div><div class="col-12"><button class="btn btn-primary">Save disposition</button></div></form><?php endif; ?></section>
<section class="panel"><h2 class="section-title p-3 border-bottom m-0">Disposition history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Old status</th><th>New status</th><th>Note</th><th>By</th><th>Date</th></tr></thead><tbody><?php foreach($history as $event): ?><tr><td><?=e($event['old_status'])?></td><td><?=e($event['new_status'])?></td><td><?=e($event['note'])?></td><td><?=e($event['changed_by'])?></td><td><?=e($event['created_at'])?></td></tr><?php endforeach; ?><?php if($history===[]): ?><tr><td colspan="5" class="text-secondary p-3">No disposition changes recorded.</td><?php endif; ?></tbody></table></div></section>
<?php else: ?><section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?=e($search)?>" placeholder="Search rejected PCB, model, batch, supplier"></div><div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><?php foreach(['pending','returned','replacement_received','scrapped','closed'] as $status): ?><option value="<?=e($status)?>" <?=$statusFilter===$status?'selected':''?>><?=e(ucfirst(str_replace('_',' ',$status)))?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Rejection</th><th>Date</th><th>PCB</th><th>Supplier</th><th>Batch</th><th>Quantity</th><th>Inspection</th><th>Status</th></tr></thead><tbody><?php foreach($rows as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?=e($row['id'])?>"><?=e($row['rejection_reference'])?></a></td><td><?=e($row['rejected_date'])?></td><td><?=e($row['model_code'])?> · <?=e($row['version_number'])?></td><td><?=e($row['supplier_name'])?></td><td><?=e($row['batch_number'])?></td><td><?=e($row['rejected_quantity'])?></td><td><?=e($row['inspection_reference'])?></td><td><?=e($row['status'])?></td></tr><?php endforeach; ?><?php if($rows===[]): ?><tr><td colspan="8" class="text-secondary p-3">No rejected PCBs are recorded.</td></tr><?php endif; ?></tbody></table></div></section><?php endif; ?>
<?php render_layout_end(); ?>
