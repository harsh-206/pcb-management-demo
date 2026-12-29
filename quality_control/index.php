<?php
require_once dirname(__DIR__) . '/includes/layout.php';
redirect('quality_control/documents.php');
require_login();
/* Legacy inspection page is retained for historical data; new navigation uses document management only. */

require_once dirname(__DIR__) . '/includes/documents.php';
require_login();

$isAdmin = (current_user()['role'] ?? '') === 'admin';
$userId = (int) current_user()['id'];
$error = '';
$scopes = [
    'component_inward' => 'Incoming component',
    'pcb_inward' => 'Incoming PCB',
    'in_process' => 'In-process production',
    'finished_pcb' => 'Finished PCB',
    'final_device' => 'Final device',
];
$scopeColumns = [
    'component_inward' => 'component_inward_id',
    'pcb_inward' => 'pcb_inward_id',
    'in_process' => 'production_order_item_id',
    'finished_pcb' => 'finished_pcb_batch_id',
    'final_device' => 'device_serial_id',
];

function qc_boolean(mixed $value): bool
{
    return in_array($value, [true, 1, '1', 't', 'true'], true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($action === 'add_stage') {
            $code = strtoupper(trim((string) ($_POST['stage_code'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? ''));
            $scope = (string) ($_POST['subject_scope'] ?? '');
            $sequence = filter_var($_POST['sequence_number'] ?? 1, FILTER_VALIDATE_INT);
            if (!preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,63}\z/', $code) || $name === '' || strlen($name) > 150
                || !isset($scopes[$scope]) || $sequence === false || $sequence < 1) {
                throw new InvalidArgumentException('Enter a stage code, name, scope, and positive sequence.');
            }
            $pdo->prepare('INSERT INTO qc_inspection_stages (stage_code,name,subject_scope,sequence_number,created_by) VALUES (:code,:name,:scope,:sequence,:user)')->execute(['code' => $code, 'name' => $name, 'scope' => $scope, 'sequence' => $sequence, 'user' => $userId]);
            log_activity($pdo, $userId, 'qc_stage_created', 'Quality Control', 'Created QC stage ' . $code . '.');
            $pdo->commit(); set_flash('success', 'Inspection stage created.'); redirect('quality_control/index.php?tab=templates');
        }
        if ($action === 'edit_stage') {
            $stageId = filter_var($_POST['stage_id'] ?? null, FILTER_VALIDATE_INT);
            $code = strtoupper(trim((string) ($_POST['stage_code'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? ''));
            $scope = (string) ($_POST['subject_scope'] ?? '');
            $sequence = filter_var($_POST['sequence_number'] ?? null, FILTER_VALIDATE_INT);
            if ($stageId === false || $stageId === null || $stageId < 1 || !preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,63}\z/', $code)
                || $name === '' || strlen($name) > 150 || !isset($scopes[$scope]) || $sequence === false || $sequence < 1) {
                throw new InvalidArgumentException('Enter a valid stage code, name, scope, and sequence.');
            }
            $pdo->prepare('UPDATE qc_inspection_stages SET stage_code=:code,name=:name,subject_scope=:scope,sequence_number=:sequence,is_active=:active,updated_at=CURRENT_TIMESTAMP WHERE id=:id')
                ->execute(['code' => $code, 'name' => $name, 'scope' => $scope, 'sequence' => $sequence, 'active' => pg_bool(isset($_POST['is_active'])), 'id' => $stageId]);
            log_activity($pdo, $userId, 'qc_stage_updated', 'Quality Control', 'Updated QC stage ' . $code . '.');
            $pdo->commit(); set_flash('success', 'Inspection stage updated.'); redirect('quality_control/index.php?tab=templates');
        }
        if ($action === 'toggle_stage') {
            $stageId = filter_var($_POST['stage_id'] ?? null, FILTER_VALIDATE_INT);
            if ($stageId === false || $stageId === null || $stageId < 1) throw new InvalidArgumentException('Choose a valid stage.');
            $pdo->prepare('UPDATE qc_inspection_stages SET is_active=NOT is_active,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['id' => $stageId]);
            log_activity($pdo, $userId, 'qc_stage_status_changed', 'Quality Control', 'Changed QC stage status ' . $stageId . '.');
            $pdo->commit(); set_flash('success', 'Inspection stage status updated.'); redirect('quality_control/index.php?tab=templates');
        }
        if ($action === 'add_test') {
            $stageId = filter_var($_POST['stage_id'] ?? null, FILTER_VALIDATE_INT);
            $code = strtoupper(trim((string) ($_POST['test_code'] ?? '')));
            $name = trim((string) ($_POST['test_name'] ?? ''));
            $criteria = trim((string) ($_POST['acceptance_criteria'] ?? ''));
            $unit = trim((string) ($_POST['measurement_unit'] ?? ''));
            $sequence = filter_var($_POST['sequence_number'] ?? 1, FILTER_VALIDATE_INT);
            if ($stageId === false || $stageId === null || $stageId < 1 || !preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,63}\z/', $code)
                || $name === '' || strlen($name) > 150 || $criteria === '' || $sequence === false || $sequence < 1
                || (isset($_POST['requires_measurement']) && $unit === '')) {
                throw new InvalidArgumentException('Enter test name, code, acceptance criteria, and a unit when measurement is required.');
            }
            $pdo->prepare('INSERT INTO qc_test_templates (stage_id,test_code,name,acceptance_criteria,measurement_unit,is_required,requires_measurement,sequence_number,created_by) VALUES (:stage,:code,:name,:criteria,:unit,:required,:measurement,:sequence,:user)')->execute([
                'stage' => $stageId, 'code' => $code, 'name' => $name, 'criteria' => $criteria, 'unit' => $unit ?: null,
                'required' => pg_bool(isset($_POST['is_required'])), 'measurement' => pg_bool(isset($_POST['requires_measurement'])),
                'sequence' => $sequence, 'user' => $userId,
            ]);
            log_activity($pdo, $userId, 'qc_test_template_created', 'Quality Control', 'Added inspection test ' . $code . '.');
            $pdo->commit(); set_flash('success', 'Inspection test added.'); redirect('quality_control/index.php?tab=templates');
        }

        if ($action === 'edit_test') {
            $testId = filter_var($_POST['test_id'] ?? null, FILTER_VALIDATE_INT);
            $stageId = filter_var($_POST['stage_id'] ?? null, FILTER_VALIDATE_INT);
            $code = strtoupper(trim((string) ($_POST['test_code'] ?? '')));
            $name = trim((string) ($_POST['test_name'] ?? ''));
            $criteria = trim((string) ($_POST['acceptance_criteria'] ?? ''));
            $unit = trim((string) ($_POST['measurement_unit'] ?? ''));
            $sequence = filter_var($_POST['sequence_number'] ?? null, FILTER_VALIDATE_INT);
            $requiresMeasurement = isset($_POST['requires_measurement']);
            if ($testId === false || $testId === null || $testId < 1 || $stageId === false || $stageId === null || $stageId < 1
                || !preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,63}\z/', $code) || $name === '' || strlen($name) > 150
                || $criteria === '' || $sequence === false || $sequence < 1 || ($requiresMeasurement && $unit === '')) {
                throw new InvalidArgumentException('Enter valid test fields and a unit when measurement is required.');
            }
            $pdo->prepare('UPDATE qc_test_templates SET stage_id=:stage,test_code=:code,name=:name,acceptance_criteria=:criteria,measurement_unit=:unit,is_required=:required,requires_measurement=:measurement,sequence_number=:sequence,is_active=:active,updated_at=CURRENT_TIMESTAMP WHERE id=:id')
                ->execute(['stage' => $stageId, 'code' => $code, 'name' => $name, 'criteria' => $criteria, 'unit' => $unit ?: null,
                    'required' => pg_bool(isset($_POST['is_required'])), 'measurement' => pg_bool($requiresMeasurement),
                    'sequence' => $sequence, 'active' => pg_bool(isset($_POST['is_active'])), 'id' => $testId]);
            log_activity($pdo, $userId, 'qc_test_template_updated', 'Quality Control', 'Updated inspection test ' . $code . '.');
            $pdo->commit(); set_flash('success', 'Inspection test updated.'); redirect('quality_control/index.php?tab=templates');
        }
        if ($action === 'toggle_test') {
            $testId = filter_var($_POST['test_id'] ?? null, FILTER_VALIDATE_INT);
            if ($testId === false || $testId === null || $testId < 1) throw new InvalidArgumentException('Choose a valid test.');
            $pdo->prepare('UPDATE qc_test_templates SET is_active=NOT is_active,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['id' => $testId]);
            log_activity($pdo, $userId, 'qc_test_template_status_changed', 'Quality Control', 'Changed inspection test status ' . $testId . '.');
            $pdo->commit(); set_flash('success', 'Inspection test status updated.'); redirect('quality_control/index.php?tab=templates');
        }
        if ($action === 'create_inspection') {
            $stageId = filter_var($_POST['stage_id'] ?? null, FILTER_VALIDATE_INT);
            $subjectValue = explode(':', (string) ($_POST['subject'] ?? ''));
            $subjectScope = $subjectValue[0] ?? '';
            $subjectId = filter_var($subjectValue[1] ?? null, FILTER_VALIDATE_INT);
            if ($stageId === false || $stageId === null || $stageId < 1 || !isset($scopeColumns[$subjectScope]) || $subjectId === false || $subjectId === null || $subjectId < 1) {
                throw new InvalidArgumentException('Choose an active inspection stage and a matching subject.');
            }
            $stageQuery = $pdo->prepare('SELECT id,subject_scope FROM qc_inspection_stages WHERE id=:id AND is_active=TRUE');
            $stageQuery->execute(['id' => $stageId]);
            $stage = $stageQuery->fetch();
            if (!$stage || $stage['subject_scope'] !== $subjectScope) throw new InvalidArgumentException('The selected subject does not match the inspection stage scope.');
            $subjectTable = [
                'component_inward' => 'material_inward',
                'pcb_inward' => 'pcb_inward_register',
                'in_process' => 'production_order_items',
                'finished_pcb' => 'finished_pcb_batches',
                'final_device' => 'device_serial_number_register',
            ][$subjectScope];
            $exists = $pdo->prepare('SELECT id FROM ' . $subjectTable . ' WHERE id=:id');
            $exists->execute(['id' => $subjectId]);
            if (!$exists->fetchColumn()) throw new InvalidArgumentException('Inspection subject not found.');
            $reference = 'QC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $column = $scopeColumns[$subjectScope];
            $insert = $pdo->prepare('INSERT INTO qc_inspections (inspection_reference,stage_id,' . $column . ',status,created_by,remarks) VALUES (:reference,:stage,:subject,\'pending\',:user,:remarks) RETURNING id');
            $insert->execute(['reference' => $reference, 'stage' => $stageId, 'subject' => $subjectId, 'user' => $userId, 'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null]);
            $inspectionId = (int) $insert->fetchColumn();
            store_private_document($pdo, $_FILES['document'] ?? [], 'qc_inspection', $inspectionId, $userId);
            log_activity($pdo, $userId, 'qc_inspection_created', 'Quality Control', 'Created inspection ' . $reference . '.');
            $pdo->commit(); set_flash('success', 'Inspection created. Record the configured test results.'); redirect('quality_control/index.php?view=' . $inspectionId);
        }

        $inspectionId = filter_var($_POST['inspection_id'] ?? null, FILTER_VALIDATE_INT);
        if ($inspectionId === false || $inspectionId === null || $inspectionId < 1) throw new InvalidArgumentException('Choose a valid inspection.');
        $inspectionLock = $pdo->prepare('SELECT * FROM qc_inspections WHERE id=:id FOR UPDATE');
        $inspectionLock->execute(['id' => $inspectionId]);
        $inspection = $inspectionLock->fetch();
        if (!$inspection || $inspection['status'] === 'released') throw new InvalidArgumentException('Inspection is not available for changes.');
        if ($action === 'save_results') {
            $templateQuery = $pdo->prepare('SELECT * FROM qc_test_templates WHERE stage_id=:stage AND is_active=TRUE ORDER BY sequence_number,id');
            $templateQuery->execute(['stage' => $inspection['stage_id']]);
            $templates = $templateQuery->fetchAll();
            if ($templates === []) throw new InvalidArgumentException('Configure at least one test for this stage before recording results.');
            $statuses = (array) ($_POST['result_status'] ?? []);
            $measurements = (array) ($_POST['measured_value'] ?? []);
            $resultNotes = (array) ($_POST['result_remarks'] ?? []);
            $allRequiredPass = true;
            $hasFail = false; $hasHold = false; $hasRework = false; $saved = 0;
            foreach ($templates as $template) {
                $testId = (int) $template['id'];
                $status = (string) ($statuses[$testId] ?? '');
                if ($status === '') {
                    if (qc_boolean($template['is_required'])) $allRequiredPass = false;
                    continue;
                }
                if (!in_array($status, ['pass','fail','hold','rework'], true)) throw new InvalidArgumentException('Choose a valid result for each test.');
                $measurement = trim((string) ($measurements[$testId] ?? ''));
                if (qc_boolean($template['requires_measurement']) && $measurement === '') throw new InvalidArgumentException('Enter the required measurement for ' . $template['name'] . '.');
                $upsert = $pdo->prepare('INSERT INTO qc_inspection_results (inspection_id,test_template_id,result_status,measured_value,remarks,performed_by) VALUES (:inspection,:template,:status,:measurement,:remarks,:user) ON CONFLICT (inspection_id,test_template_id) DO UPDATE SET result_status=EXCLUDED.result_status,measured_value=EXCLUDED.measured_value,remarks=EXCLUDED.remarks,performed_by=EXCLUDED.performed_by,performed_at=CURRENT_TIMESTAMP');
                $upsert->execute(['inspection' => $inspectionId, 'template' => $testId, 'status' => $status, 'measurement' => $measurement ?: null, 'remarks' => trim((string) ($resultNotes[$testId] ?? '')) ?: null, 'user' => $userId]);
                $saved++;
                if (qc_boolean($template['is_required']) && $status !== 'pass') $allRequiredPass = false;
                if ($status === 'fail') $hasFail = true;
                if ($status === 'hold') $hasHold = true;
                if ($status === 'rework') $hasRework = true;
            }
            if ($saved === 0) throw new InvalidArgumentException('Record at least one configured test result.');
            $newStatus = $hasFail ? 'fail' : ($hasHold ? 'hold' : ($hasRework ? 'rework' : ($allRequiredPass ? 'pass' : 'in_progress')));
            $pdo->prepare('UPDATE qc_inspections SET status=:status,inspector_id=:user,inspected_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP,remarks=COALESCE(:remarks,remarks) WHERE id=:id')->execute(['status' => $newStatus, 'user' => $userId, 'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null, 'id' => $inspectionId]);
            log_activity($pdo, $userId, 'qc_results_saved', 'Quality Control', 'Saved inspection results for ' . $inspection['inspection_reference'] . '.');
        } elseif ($action === 'release') {

            if ($inspection['status'] !== 'pass') throw new InvalidArgumentException('Only a passing inspection can be released.');
            $missing = $pdo->prepare("SELECT count(*) FROM qc_test_templates t LEFT JOIN qc_inspection_results r ON r.test_template_id=t.id AND r.inspection_id=:inspection WHERE t.stage_id=:stage AND t.is_active=TRUE AND t.is_required=TRUE AND (r.id IS NULL OR r.result_status<>'pass')");
            $missing->execute(['inspection' => $inspectionId, 'stage' => $inspection['stage_id']]);
            if ((int) $missing->fetchColumn() > 0) throw new InvalidArgumentException('Every required inspection test must pass before release.');
            $pdo->prepare("UPDATE qc_inspections SET status='released',released_by=:user,released_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['user' => $userId, 'id' => $inspectionId]);
            if ($inspection['finished_pcb_batch_id'] !== null) {
                $batchLock = $pdo->prepare('SELECT id,is_qc_released,reserved_quantity FROM finished_pcb_batches WHERE id=:id FOR UPDATE');
                $batchLock->execute(['id' => $inspection['finished_pcb_batch_id']]);
                $batch = $batchLock->fetch();
                if ($batch && !in_array($batch['is_qc_released'], [true,1,'1','t','true'], true)) {
                    $pdo->prepare('UPDATE finished_pcb_batches SET available_quantity=available_quantity+reserved_quantity,reserved_quantity=0,is_qc_released=TRUE,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute(['id' => $batch['id']]);
                    $pdo->prepare('UPDATE stock_location_balances SET available_quantity=available_quantity+reserved_quantity,reserved_quantity=0,updated_at=CURRENT_TIMESTAMP WHERE finished_pcb_batch_id=:id')->execute(['id' => $batch['id']]);
                    $pdo->prepare("UPDATE pcb_serial_numbers SET status='available',updated_at=CURRENT_TIMESTAMP WHERE finished_pcb_batch_id=:id AND status='reserved'")->execute(['id' => $batch['id']]);
                }
            }
            if ($inspection['device_serial_id'] !== null) {
                $device = $pdo->prepare('SELECT status FROM device_serial_number_register WHERE id=:id FOR UPDATE');
                $device->execute(['id' => $inspection['device_serial_id']]);
                $oldStatus = (string) $device->fetchColumn();
                $pdo->prepare("UPDATE device_serial_number_register SET status='tested',updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['id' => $inspection['device_serial_id']]);
                $pdo->prepare("INSERT INTO device_serial_history (device_serial_id,old_status,new_status,note,changed_by) VALUES (:id,:old,'tested','Released final device inspection.',:user)")->execute(['id' => $inspection['device_serial_id'], 'old' => $oldStatus, 'user' => $userId]);
            }
            log_activity($pdo, $userId, 'qc_inspection_released', 'Quality Control', 'Released inspection ' . $inspection['inspection_reference'] . '.');
        } else {
            throw new InvalidArgumentException('Choose a valid inspection action.');
        }
        $pdo->commit();
        set_flash('success', $action === 'release' ? 'Inspection released.' : 'Inspection results saved.');
        redirect('quality_control/index.php?view=' . $inspectionId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getCode() === '23505' ? 'That inspection stage or test code already exists.' : 'The quality-control transaction failed.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The quality-control transaction failed.';
    }
}

$tab = (string) ($_GET['tab'] ?? 'inspections');
if (!in_array($tab, ['inspections','templates'], true)) $tab='inspections';
$stages = $pdo->query('SELECT s.*,u.name AS creator_name FROM qc_inspection_stages s JOIN users u ON u.id=s.created_by ORDER BY s.subject_scope,s.sequence_number,s.name')->fetchAll();
$templates = $pdo->query('SELECT t.*,s.name AS stage_name,s.subject_scope FROM qc_test_templates t JOIN qc_inspection_stages s ON s.id=t.stage_id ORDER BY s.subject_scope,s.sequence_number,t.sequence_number,t.name')->fetchAll();
foreach ($stages as &$stage) $stage['is_active'] = qc_boolean($stage['is_active']);
unset($stage);
foreach ($templates as &$template) {
    $template['is_required'] = qc_boolean($template['is_required']);
    $template['requires_measurement'] = qc_boolean($template['requires_measurement']);
    $template['is_active'] = qc_boolean($template['is_active']);
}
unset($template);
$subjects = [];
$subjectQueries = [
    'component_inward' => "SELECT i.id,i.reference_number AS label FROM material_inward i ORDER BY i.created_at DESC LIMIT 200",
    'pcb_inward' => "SELECT id,reference_number AS label FROM pcb_inward_register ORDER BY created_at DESC LIMIT 200",
    'in_process' => "SELECT i.id,o.order_number || ' · ' || m.model_code || ' ' || v.version_number AS label FROM production_order_items i JOIN production_orders o ON o.id=i.production_order_id JOIN pcb_versions v ON v.id=i.pcb_version_id JOIN pcb_models m ON m.id=v.model_id ORDER BY o.created_at DESC LIMIT 200",
    'finished_pcb' => "SELECT b.id,m.model_code || ' ' || v.version_number || ' · ' || b.batch_number AS label FROM finished_pcb_batches b JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id ORDER BY b.created_at DESC LIMIT 200",
    'final_device' => "SELECT id,device_serial_number AS label FROM device_serial_number_register ORDER BY registered_at DESC LIMIT 200",
];
foreach ($subjectQueries as $scope => $sql) $subjects[$scope] = $pdo->query($sql)->fetchAll();
$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$conditions=[]; $params=[];
if($search!==''){ $conditions[]='(i.inspection_reference ILIKE :reference OR s.name ILIKE :stage)'; $params['reference']='%'.$search.'%'; $params['stage']='%'.$search.'%'; }
if(in_array($statusFilter,['pending','in_progress','pass','fail','hold','rework','released'],true)){ $conditions[]='i.status=:status'; $params['status']=$statusFilter; }
$where=$conditions===[]?'':' WHERE '.implode(' AND ',$conditions);
$list=$pdo->prepare('SELECT i.id,i.inspection_reference,i.status,i.created_at,s.name AS stage_name,s.subject_scope,u.name AS creator_name FROM qc_inspections i JOIN qc_inspection_stages s ON s.id=i.stage_id JOIN users u ON u.id=i.created_by'.$where.' ORDER BY i.created_at DESC,i.id DESC LIMIT 100');
$list->execute($params); $inspections=$list->fetchAll();
$viewId=filter_var($_GET['view']??null,FILTER_VALIDATE_INT); $inspection=null; $results=[]; $inspectionTemplates=[];
if($viewId!==false&&$viewId!==null&&$viewId>0){
    $query=$pdo->prepare('SELECT i.*,s.name AS stage_name,s.subject_scope,u.name AS creator_name,inspector.name AS inspector_name,release_user.name AS released_by_name FROM qc_inspections i JOIN qc_inspection_stages s ON s.id=i.stage_id JOIN users u ON u.id=i.created_by LEFT JOIN users inspector ON inspector.id=i.inspector_id LEFT JOIN users release_user ON release_user.id=i.released_by WHERE i.id=:id');
    $query->execute(['id'=>$viewId]); $inspection=$query->fetch();
    if($inspection){
        $query=$pdo->prepare('SELECT t.*,r.id AS result_id,r.result_status,r.measured_value,r.remarks AS result_remarks,r.performed_by,r.performed_at FROM qc_test_templates t LEFT JOIN qc_inspection_results r ON r.test_template_id=t.id AND r.inspection_id=:inspection WHERE t.stage_id=:stage AND t.is_active=TRUE ORDER BY t.sequence_number,t.name');
        $query->execute(['inspection'=>$viewId,'stage'=>$inspection['stage_id']]); $inspectionTemplates=$query->fetchAll();
        foreach ($inspectionTemplates as &$template) {
            $template['is_required'] = qc_boolean($template['is_required']);
            $template['requires_measurement'] = qc_boolean($template['requires_measurement']);
        }
        unset($template);
        $query=$pdo->prepare('SELECT r.*,t.name AS test_name,u.name AS performer FROM qc_inspection_results r JOIN qc_test_templates t ON t.id=r.test_template_id JOIN users u ON u.id=r.performed_by WHERE r.inspection_id=:id ORDER BY t.sequence_number,t.name');
        $query->execute(['id'=>$viewId]); $results=$query->fetchAll();
    }
}
render_layout_start('Quality Control', 'quality_control');
?>
<div class="page-heading"><div><h1>Quality Control</h1><p>Inspection criteria are configured by administrators; no factory limits are prefilled.</p></div><div class="d-flex gap-2"><a class="btn <?=$tab==='inspections'?'btn-primary':'btn-outline-secondary'?>" href="?tab=inspections">Inspections</a><?php if($isAdmin): ?><a class="btn <?=$tab==='templates'?'btn-primary':'btn-outline-secondary'?>" href="?tab=templates">Templates</a><?php endif; ?></div></div>
<?php if($error!==''): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if($inspection): ?><a class="btn btn-outline-secondary mb-3" href="?tab=inspections"><i class="bi bi-arrow-left me-1"></i>All inspections</a><section class="panel p-4 mb-4"><div class="d-flex justify-content-between"><div><h2 class="section-title mt-0"><?=e($inspection['inspection_reference'])?></h2><p><?=e($inspection['stage_name'])?> · <?=e($scopes[$inspection['subject_scope']]??$inspection['subject_scope'])?></p></div><span class="badge-status <?=$inspection['status']==='released'?'badge-active':'badge-inactive'?>"><?=e($inspection['status'])?></span></div><div class="row g-3"><div class="col-md-4"><span class="small text-secondary">Inspector</span><div><?=e($inspection['inspector_name']?:'Not assigned')?></div></div><div class="col-md-4"><span class="small text-secondary">Inspected at</span><div><?=e($inspection['inspected_at'])?></div></div><div class="col-md-4"><span class="small text-secondary">Released by</span><div><?=e($inspection['released_by_name'])?></div></div><div class="col-12"><span class="small text-secondary">Remarks</span><div><?=nl2br(e($inspection['remarks']))?></div><?php render_document_list($pdo,'qc_inspection',(int)$inspection['id']); ?></div></div></section>
<?php if($inspection['status']!=='released'): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Record test results</h2><form method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="save_results"><input type="hidden" name="inspection_id" value="<?=e($inspection['id'])?>"><div class="table-wrap"><table class="table"><thead><tr><th>Test</th><th>Acceptance criteria</th><th>Result</th><th>Measurement</th><th>Remarks</th></tr></thead><tbody><?php foreach($inspectionTemplates as $template): ?><tr><td><?=e($template['name'])?><?=$template['is_required']?' *':''?></td><td><?=nl2br(e($template['acceptance_criteria']))?></td><td><select class="form-select" name="result_status[<?=e($template['id'])?>]"><option value="">Not recorded</option><?php foreach(['pass','fail','hold','rework'] as $status): ?><option value="<?=e($status)?>" <?=$template['result_status']===$status?'selected':''?>><?=e(ucfirst($status))?></option><?php endforeach; ?></select></td><td><input class="form-control" name="measured_value[<?=e($template['id'])?>]" value="<?=e($template['measured_value'])?>" placeholder="<?=e($template['measurement_unit'])?>" <?=$template['requires_measurement']?'required':''?>></td><td><input class="form-control" name="result_remarks[<?=e($template['id'])?>]" value="<?=e($template['result_remarks'])?>"></td></tr><?php endforeach; ?></tbody></table></div><div class="row g-3 mt-2"><div class="col-md-8"><label class="form-label">Inspection remarks</label><input class="form-control" name="remarks" value="<?=e($inspection['remarks'])?>"></div><div class="col-md-4"><label class="form-label">Report attachment</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-12"><button class="btn btn-primary" type="submit">Save results</button></div></div></form>
<?php if($inspection['status']==='pass'): ?><form method="post" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="release"><input type="hidden" name="inspection_id" value="<?=e($inspection['id'])?>"><button class="btn btn-outline-success" type="submit">Release inspection</button></form><?php endif; ?></section><?php endif; ?>
<section class="panel"><h2 class="section-title p-3 border-bottom m-0">Recorded results</h2><div class="table-wrap"><table class="table"><thead><tr><th>Test</th><th>Result</th><th>Measurement</th><th>Remarks</th><th>Performed by</th><th>Date</th></tr></thead><tbody><?php foreach($results as $result): ?><tr><td><?=e($result['test_name'])?></td><td><?=e($result['result_status'])?></td><td><?=e($result['measured_value'])?></td><td><?=e($result['remarks'])?></td><td><?=e($result['performer'])?></td><td><?=e($result['performed_at'])?></td></tr><?php endforeach; ?><?php if($results===[]): ?><tr><td colspan="6" class="text-secondary p-3">No test results recorded.</td></tr><?php endif; ?></tbody></table></div></section>
<?php elseif($tab==='templates'): ?>
<?php if($isAdmin): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Configure inspection stage</h2><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="add_stage"><div class="col-md-3"><label class="form-label">Stage code</label><input class="form-control" name="stage_code" maxlength="64" required></div><div class="col-md-4"><label class="form-label">Stage name</label><input class="form-control" name="name" maxlength="150" required></div><div class="col-md-3"><label class="form-label">Inspection scope</label><select class="form-select" name="subject_scope" required><?php foreach($scopes as $scope=>$label): ?><option value="<?=e($scope)?>"><?=e($label)?></option><?php endforeach; ?></select></div><div class="col-md-1"><label class="form-label">Order</label><input class="form-control" type="number" name="sequence_number" min="1" value="1" required></div><div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary">Add</button></div></form></section>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Configure test</h2><?php if($stages===[]): ?><p class="text-secondary">Add a stage before its tests.</p><?php else: ?><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="add_test"><div class="col-md-3"><label class="form-label">Stage</label><select class="form-select" name="stage_id" required><?php foreach($stages as $stage): ?><option value="<?=e($stage['id'])?>"><?=e($stage['name'])?> · <?=e($scopes[$stage['subject_scope']])?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">Test code</label><input class="form-control" name="test_code" maxlength="64" required></div><div class="col-md-3"><label class="form-label">Test name</label><input class="form-control" name="test_name" maxlength="150" required></div><div class="col-md-4"><label class="form-label">Acceptance criteria</label><input class="form-control" name="acceptance_criteria" required></div><div class="col-md-3"><label class="form-label">Measurement unit</label><input class="form-control" name="measurement_unit" maxlength="40"></div><div class="col-md-2"><label class="form-label">Sequence</label><input class="form-control" name="sequence_number" type="number" min="1" value="1"></div><div class="col-md-3"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" name="is_required" checked><label class="form-check-label">Required to release</label></div></div><div class="col-md-3"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" name="requires_measurement"><label class="form-check-label">Measurement required</label></div></div><div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary">Add test</button></div></form><?php endif; ?></section><?php endif; ?>
<?php if($isAdmin): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Manage stages</h2><?php foreach($stages as $stage): ?><form method="post" class="row g-2 border-bottom py-2"><?=csrf_field()?><input type="hidden" name="action" value="edit_stage"><input type="hidden" name="stage_id" value="<?=e($stage['id'])?>"><div class="col-md-2"><input class="form-control" name="stage_code" value="<?=e($stage['stage_code'])?>" maxlength="64" required></div><div class="col-md-3"><input class="form-control" name="name" value="<?=e($stage['name'])?>" maxlength="150" required></div><div class="col-md-3"><select class="form-select" name="subject_scope"><?php foreach($scopes as $scope=>$label): ?><option value="<?=e($scope)?>" <?=$stage['subject_scope']===$scope?'selected':''?>><?=e($label)?></option><?php endforeach; ?></select></div><div class="col-md-1"><input class="form-control" type="number" name="sequence_number" min="1" value="<?=e($stage['sequence_number'])?>" required></div><div class="col-md-1"><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="is_active" <?=$stage['is_active']?'checked':''?>><label class="form-check-label">Active</label></div></div><div class="col-md-1"><button class="btn btn-outline-primary w-100" type="submit">Save</button></div></form><form method="post" class="text-end mb-2"><?=csrf_field()?><input type="hidden" name="action" value="toggle_stage"><input type="hidden" name="stage_id" value="<?=e($stage['id'])?>"><button class="btn btn-sm btn-outline-secondary" type="submit">Toggle active</button></form><?php endforeach; ?><?php if($stages===[]): ?><p class="text-secondary mb-0">No stages configured.</p><?php endif; ?></section>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Manage tests</h2><?php foreach($templates as $template): ?><form method="post" class="row g-2 border-bottom py-2"><?=csrf_field()?><input type="hidden" name="action" value="edit_test"><input type="hidden" name="test_id" value="<?=e($template['id'])?>"><div class="col-md-2"><select class="form-select" name="stage_id"><?php foreach($stages as $stage): ?><option value="<?=e($stage['id'])?>" <?= (int)$stage['id']===(int)$template['stage_id']?'selected':''?>><?=e($stage['name'])?></option><?php endforeach; ?></select></div><div class="col-md-1"><input class="form-control" name="test_code" value="<?=e($template['test_code'])?>" maxlength="64" required></div><div class="col-md-2"><input class="form-control" name="test_name" value="<?=e($template['name'])?>" maxlength="150" required></div><div class="col-md-2"><input class="form-control" name="acceptance_criteria" value="<?=e($template['acceptance_criteria'])?>" required></div><div class="col-md-1"><input class="form-control" name="measurement_unit" value="<?=e($template['measurement_unit'])?>" placeholder="Unit"></div><div class="col-md-1"><input class="form-control" type="number" name="sequence_number" min="1" value="<?=e($template['sequence_number'])?>" required></div><div class="col-md-1"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_required" <?=$template['is_required']?'checked':''?>>Required</div><div class="form-check"><input class="form-check-input" type="checkbox" name="requires_measurement" <?=$template['requires_measurement']?'checked':''?>>Measure</div></div><div class="col-md-1"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_active" <?=$template['is_active']?'checked':''?>>Active</div></div><div class="col-md-1"><button class="btn btn-outline-primary w-100" type="submit">Save</button></div></form><form method="post" class="text-end mb-2"><?=csrf_field()?><input type="hidden" name="action" value="toggle_test"><input type="hidden" name="test_id" value="<?=e($template['id'])?>"><button class="btn btn-sm btn-outline-secondary" type="submit">Toggle active</button></form><?php endforeach; ?><?php if($templates===[]): ?><p class="text-secondary mb-0">No tests configured.</p><?php endif; ?></section><?php endif; ?>
<section class="panel"><h2 class="section-title p-3 border-bottom m-0">Configured stages and tests</h2><div class="table-wrap"><table class="table"><thead><tr><th>Stage</th><th>Scope</th><th>Test</th><th>Acceptance criteria</th><th>Measurement</th><th>Required</th></tr></thead><tbody><?php foreach($templates as $template): ?><tr><td><?=e($template['stage_name'])?></td><td><?=e($scopes[$template['subject_scope']])?></td><td><?=e($template['test_code'])?> · <?=e($template['name'])?></td><td><?=e($template['acceptance_criteria'])?></td><td><?=e($template['measurement_unit'])?></td><td><?=$template['is_required']?'Yes':'No'?></td></tr><?php endforeach; ?><?php if($templates===[]): ?><tr><td colspan="6" class="text-secondary p-3">No QC tests are configured. Administrators define applicable factory criteria.</td></tr><?php endif; ?></tbody></table></div></section>
<?php else: ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Create inspection</h2><?php if($stages===[]): ?><div class="empty-state p-0"><div><strong>QC configuration required</strong><span>An administrator must configure inspection stages and criteria first.</span></div></div><?php else: ?><form method="post" enctype="multipart/form-data" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="create_inspection"><div class="col-md-4"><label class="form-label">Inspection stage</label><select class="form-select" name="stage_id" required><?php foreach($stages as $stage): if(!$stage['is_active']) continue; ?><option value="<?=e($stage['id'])?>" data-scope="<?=e($stage['subject_scope'])?>"><?=e($stage['name'])?> · <?=e($scopes[$stage['subject_scope']])?></option><?php endforeach; ?></select></div><div class="col-md-8"><label class="form-label">Inspection subject</label><select class="form-select" name="subject" required><?php foreach($subjects as $scope=>$rows): if($rows===[]) continue; ?><optgroup label="<?=e($scopes[$scope])?>"><?php foreach($rows as $subject): ?><option value="<?=e($scope)?>:<?=e($subject['id'])?>" data-scope="<?=e($scope)?>"><?=e($subject['label'])?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></div><div class="col-md-8"><label class="form-label">Remarks</label><input class="form-control" name="remarks"></div><div class="col-md-4"><label class="form-label">Inspection attachment</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-12"><button class="btn btn-primary">Create inspection</button></div></form><script>
const stageSelect=document.querySelector('select[name="stage_id"]');const subjectSelect=document.querySelector('select[name="subject"]');const filterSubjects=()=>{const scope=stageSelect?.selectedOptions[0]?.dataset.scope;for(const option of subjectSelect?.querySelectorAll('option')??[])option.hidden=option.dataset.scope!==scope;for(const group of subjectSelect?.querySelectorAll('optgroup')??[])group.hidden=group.querySelectorAll('option:not([hidden])').length===0;if(subjectSelect?.selectedOptions[0]?.hidden)subjectSelect.value='';};stageSelect?.addEventListener('change',filterSubjects);filterSubjects();
</script><?php endif; ?></section>
<section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><input type="hidden" name="tab" value="inspections"><div class="col-md-8"><input class="form-control" name="q" value="<?=e($search)?>" placeholder="Search inspection reference or stage"></div><div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><?php foreach(['pending','in_progress','pass','fail','hold','rework','released'] as $status): ?><option value="<?=e($status)?>" <?=$statusFilter===$status?'selected':''?>><?=e(ucfirst(str_replace('_',' ',$status)))?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Inspection</th><th>Stage</th><th>Scope</th><th>Status</th><th>Created</th><th>Inspector</th></tr></thead><tbody><?php foreach($inspections as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?=e($row['id'])?>"><?=e($row['inspection_reference'])?></a></td><td><?=e($row['stage_name'])?></td><td><?=e($scopes[$row['subject_scope']])?></td><td><?=e($row['status'])?></td><td><?=e($row['created_at'])?></td><td><?=e($row['creator_name'])?></td></tr><?php endforeach; ?><?php if($inspections===[]): ?><tr><td colspan="6" class="text-secondary p-3">No inspections match the selected filters.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>
<?php render_layout_end(); ?>
