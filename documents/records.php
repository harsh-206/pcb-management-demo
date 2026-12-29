<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();
$userId=(int)current_user()['id'];
$error='';
$entities=[
    'component'=>['label'=>'Component','table'=>'components','query'=>'SELECT id,component_code || \' · \' || name AS label FROM components ORDER BY component_code'],
    'supplier'=>['label'=>'Supplier','table'=>'suppliers','query'=>'SELECT id,supplier_code || \' · \' || name AS label FROM suppliers ORDER BY supplier_code'],
    'pcb_version'=>['label'=>'PCB version / drawing','table'=>'pcb_versions','query'=>'SELECT v.id,m.model_code || \' · \' || v.version_number AS label FROM pcb_versions v JOIN pcb_models m ON m.id=v.model_id ORDER BY m.model_code,v.version_number'],
    'bom_revision'=>['label'=>'BOM revision','table'=>'bom_revisions','query'=>'SELECT r.id,m.model_code || \' · \' || v.version_number || \' · Rev \' || r.revision_number AS label FROM bom_revisions r JOIN pcb_versions v ON v.id=r.pcb_version_id JOIN pcb_models m ON m.id=v.model_id ORDER BY m.model_code,v.version_number,r.revision_number'],
    'material_inward'=>['label'=>'Component inward','table'=>'material_inward','query'=>'SELECT id,reference_number AS label FROM material_inward ORDER BY received_date DESC,id DESC'],
    'material_outward'=>['label'=>'Material issue','table'=>'material_outward','query'=>'SELECT id,reference_number AS label FROM material_outward ORDER BY requested_date DESC,id DESC'],
    'rejected_material'=>['label'=>'Rejected component','table'=>'rejected_materials','query'=>'SELECT id,component_id::text || \' · \' || COALESCE(lot_number,\'No lot\') AS label FROM rejected_materials ORDER BY rejected_date DESC,id DESC'],
    'pcb_inward'=>['label'=>'PCB inward','table'=>'pcb_inward_register','query'=>'SELECT id,reference_number AS label FROM pcb_inward_register ORDER BY received_date DESC,id DESC'],
    'finished_pcb_batch'=>['label'=>'Finished PCB batch','table'=>'finished_pcb_batches','query'=>'SELECT id,batch_number AS label FROM finished_pcb_batches ORDER BY received_date DESC,id DESC'],
    'pcb_dispatch'=>['label'=>'PCB dispatch / challan','table'=>'pcb_dispatch_register','query'=>'SELECT id,dispatch_reference AS label FROM pcb_dispatch_register ORDER BY dispatch_date DESC,id DESC'],
    'production_order'=>['label'=>'Production order','table'=>'production_orders','query'=>'SELECT id,order_number AS label FROM production_orders ORDER BY created_at DESC,id DESC'],
    'device_serial'=>['label'=>'Device serial / final record','table'=>'device_serial_number_register','query'=>'SELECT id,device_serial_number AS label FROM device_serial_number_register ORDER BY registered_at DESC,id DESC'],
    'qc_inspection'=>['label'=>'QC inspection / test report','table'=>'qc_inspections','query'=>'SELECT id,inspection_reference AS label FROM qc_inspections ORDER BY created_at DESC,id DESC'],
];
$entityType=(string)($_REQUEST['entity_type']??'');
if(!isset($entities[$entityType]))$entityType='';
$entityId=filter_var($_REQUEST['entity_id']??null,FILTER_VALIDATE_INT);
if($_SERVER['REQUEST_METHOD']==='POST'){
    require_valid_csrf();
    try{
        if($entityType===''||$entityId===false||$entityId===null||$entityId<1)throw new InvalidArgumentException('Choose a record to attach the document to.');
        if(($_FILES['document']['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)throw new InvalidArgumentException('Choose a file to upload.');
        $exists=$pdo->prepare('SELECT id FROM '.$entities[$entityType]['table'].' WHERE id=:id');$exists->execute(['id'=>$entityId]);
        if(!$exists->fetchColumn())throw new InvalidArgumentException('The selected record was not found.');
        $pdo->beginTransaction();
        store_private_document($pdo,$_FILES['document'],$entityType,$entityId,$userId);
        log_activity($pdo,$userId,'record_document_uploaded','Document Management','Added a document revision for '.$entities[$entityType]['label'].' #'.$entityId.'.');
        $pdo->commit();set_flash('success','Document uploaded as a new revision. Previous revisions were preserved.');redirect('documents/records.php?entity_type='.rawurlencode($entityType).'&entity_id='.(int)$entityId);
    }catch(InvalidArgumentException $exception){if($pdo->inTransaction())$pdo->rollBack();$error=$exception->getMessage();}
    catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();$error='The document could not be uploaded.';}
}
$records=[];
if($entityType!=='')$records=$pdo->query($entities[$entityType]['query'])->fetchAll();
$selectedRecord=null;
if($entityId!==false&&$entityId!==null&&$entityId>0&&$entityType!==''){
    $selected=$pdo->prepare('SELECT id FROM '.$entities[$entityType]['table'].' WHERE id=:id');$selected->execute(['id'=>$entityId]);
    if($selected->fetchColumn())$selectedRecord=(int)$entityId;
}
render_layout_start('Record Documents','record_documents');
?>
<div class="page-heading"><div><h1>Record Documents</h1><p>Secure document revisions attached to operational records.</p></div></div>
<?php if($error!==''): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif; ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Select record</h2><form method="get" class="row g-3"><div class="col-md-5"><label class="form-label">Record type</label><select class="form-select" name="entity_type" required><option value="">Select type</option><?php foreach($entities as $key=>$entity): ?><option value="<?=e($key)?>" <?=$entityType===$key?'selected':''?>><?=e($entity['label'])?></option><?php endforeach; ?></select></div><?php if($entityType!==''): ?><div class="col-md-5"><label class="form-label">Record</label><select class="form-select" name="entity_id" required><option value="">Select record</option><?php foreach($records as $record): ?><option value="<?=e($record['id'])?>" <?=(int)$record['id']===$selectedRecord?'selected':''?>><?=e($record['label'])?></option><?php endforeach; ?></select></div><?php endif; ?><div class="col-md-2 d-flex align-items-end"><button class="btn btn-outline-secondary w-100">Open</button></div></form></section>
<?php if($selectedRecord!==null): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Upload revision · <?=e($entities[$entityType]['label'])?> #<?=e($selectedRecord)?></h2><form method="post" enctype="multipart/form-data" class="row g-3"><?=csrf_field()?><input type="hidden" name="entity_type" value="<?=e($entityType)?>"><input type="hidden" name="entity_id" value="<?=e($selectedRecord)?>"><div class="col-md-9"><label class="form-label">File</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx" required></div><div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary w-100">Upload new revision</button></div></form></section><section class="panel p-4"><h2 class="section-title mt-0">Existing revisions</h2><?php render_document_list($pdo,$entityType,$selectedRecord); ?></section><?php endif; ?>
<?php render_layout_end(); ?>
