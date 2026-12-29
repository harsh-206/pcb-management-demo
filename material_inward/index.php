<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_once dirname(__DIR__) . '/includes/qc.php';
require_login();
$isAdmin = (current_user()['role'] ?? '') === 'admin';
$userId = (int) current_user()['id'];
$error = '';

function inward_quantity(string $value): bool
{
    return is_numeric($value) && (float) $value >= 0 && (float) $value < 100000000000000;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? 'submit');
    $inwardId = filter_var($_POST['inward_id'] ?? null, FILTER_VALIDATE_INT);
    try {
        $pdo->beginTransaction();
        if ($action === 'submit') {
            $supplierId = filter_var($_POST['supplier_id'] ?? null, FILTER_VALIDATE_INT);
            $componentId = filter_var($_POST['component_id'] ?? null, FILTER_VALIDATE_INT);
            $versionId = filter_var($_POST['pcb_version_id'] ?? null, FILTER_VALIDATE_INT);
            $locationId = null;
            $received = trim((string) ($_POST['quantity_received'] ?? ''));
            $accepted = trim((string) ($_POST['accepted_quantity'] ?? ''));
            $rejected = trim((string) ($_POST['rejected_quantity'] ?? ''));
            $unit = null;
            $receivedDate = trim((string) ($_POST['received_date'] ?? ''));
            if ($supplierId === false || $supplierId === null || $componentId === false || $componentId === null || !inward_quantity($received) || (float) $received <= 0 || !inward_quantity($accepted) || !inward_quantity($rejected) || abs((float) $received - (float) $accepted - (float) $rejected) > 0.00005  || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $receivedDate)) {
                throw new InvalidArgumentException('Enter a date, component, supplier, positive received quantity, and accepted/rejected quantities that total the receipt.');
            }
            $supplierCheck = $pdo->prepare("SELECT id FROM suppliers WHERE id = :id AND status = 'active'");
            $supplierCheck->execute(['id' => $supplierId]);
            if (!$supplierCheck->fetch()) throw new InvalidArgumentException('Material inward requires an active, approved supplier.');
            $componentCheck = $pdo->prepare('SELECT id, unit, unit_id FROM components WHERE id = :id AND is_active = TRUE');
            $componentCheck->execute(['id' => $componentId]);
            $component = $componentCheck->fetch();
            if (!$component) throw new InvalidArgumentException('Select an active component.');

            if ($versionId !== false && $versionId !== null && $versionId > 0) {
                $versionCheck = $pdo->prepare('SELECT id FROM pcb_versions WHERE id = :id AND status <> \'obsolete\'');
                $versionCheck->execute(['id' => $versionId]);
                if (!$versionCheck->fetch()) throw new InvalidArgumentException('Select a valid compatible PCB version.');
            } else {
                $versionId = null;
            }
            if ($locationId === false || $locationId < 1) $locationId = null;
            $inspectionStatus = (float) $accepted === (float) $received ? 'accepted' : ((float) $rejected === (float) $received ? 'rejected' : 'partially_accepted');
            $reference = 'IN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insert = $pdo->prepare(
                "INSERT INTO material_inward (reference_number, received_date, supplier_id, invoice_number, challan_number, component_id, pcb_version_id, manufacturer, supplier_lot_number, quantity_received, accepted_quantity, rejected_quantity, unit, unit_id, storage_location_id, inspection_status, status, remarks, created_by, submitted_at)
                 VALUES (:reference, :received_date, :supplier, :invoice, :challan, :component, :version, :manufacturer, :lot, :received, :accepted, :rejected, :unit, :unit_id, :location, :inspection, 'approved', :remarks, :user, CURRENT_TIMESTAMP) RETURNING id"
            );
            $insert->execute([
                'reference' => $reference,
                'received_date' => $receivedDate,
                'supplier' => $supplierId,
                'invoice' => trim((string) ($_POST['invoice_number'] ?? '')) ?: null,
                'challan' => trim((string) ($_POST['challan_number'] ?? '')) ?: null,
                'component' => $componentId,
                'version' => $versionId,
                'manufacturer' => trim((string) ($_POST['manufacturer'] ?? '')) ?: null,
                'lot' => trim((string) ($_POST['supplier_lot_number'] ?? '')) ?: null,
                'received' => $received,
                'accepted' => $accepted,
                'rejected' => $rejected,
                'unit' => $component['unit'] ?? null,
                'unit_id' => $component['unit_id'],
                'location' => $locationId,
                'inspection' => $inspectionStatus,
                'remarks' => trim((string) ($_POST['remarks'] ?? '')) ?: null,
                'user' => $userId,
            ]);
            $inwardId = (int) $insert->fetchColumn();
            store_private_document($pdo, $_FILES['document'] ?? [], 'material_inward', $inwardId, $userId);
            $history = $pdo->prepare("INSERT INTO inward_history (inward_id, event_type, old_status, new_status, note, changed_by) VALUES (:id, 'recorded', NULL, 'approved', 'Direct entry; approval workflow removed.', :user)");
            $history->execute(['id' => $inwardId, 'user' => $userId]);
            if ((float) $accepted > 0) {
                $batch = $pdo->prepare("INSERT INTO inventory_batches (component_id,supplier_id,inward_id,lot_number,pcb_version_id,storage_location_id,received_date,quantity_accepted,available_quantity,rejected_quantity,unit,unit_id) VALUES (:component,:supplier,:inward,:lot,:version,:location,:received,:accepted,:accepted,:rejected,:unit,:unit_id) RETURNING id");
                $batch->execute(['component'=>$componentId,'supplier'=>$supplierId,'inward'=>$inwardId,'lot'=>trim((string)($_POST['supplier_lot_number']??'')) ?: null,'version'=>$versionId,'location'=>$locationId,'received'=>$receivedDate,'accepted'=>$accepted,'rejected'=>$rejected,'unit'=>$unit,'unit_id'=>$component['unit_id']]);
                $batchId=(int)$batch->fetchColumn();
                if ($locationId !== null) $pdo->prepare('INSERT INTO stock_location_balances (component_batch_id,storage_location_id,available_quantity) VALUES (:batch,:location,:quantity)')->execute(['batch'=>$batchId,'location'=>$locationId,'quantity'=>$accepted]);
                $pdo->prepare("INSERT INTO stock_movements (batch_id,component_id,movement_type,quantity,reference_type,reference_id,to_location_id,reason,performed_by,approved_by) VALUES (:batch,:component,'inward',:quantity,'material_inward',:reference,:location,'Direct inward entry.',:user,:user)")->execute(['batch'=>$batchId,'component'=>$componentId,'quantity'=>$accepted,'reference'=>$inwardId,'location'=>$locationId,'user'=>$userId]);
            }
            if ((float) $rejected > 0) {
                $rejectedRecord=$pdo->prepare("INSERT INTO rejected_materials (component_id,supplier_id,lot_number,inward_id,rejected_quantity,reason,rejected_date,status,remarks,created_by) VALUES (:component,:supplier,:lot,:inward,:quantity,:reason,:date,'pending',:remarks,:user) RETURNING id");
                $rejectedRecord->execute(['component'=>$componentId,'supplier'=>$supplierId,'lot'=>trim((string)($_POST['supplier_lot_number']??'')) ?: null,'inward'=>$inwardId,'quantity'=>$rejected,'reason'=>trim((string)($_POST['remarks']??'')) ?: 'Rejected quantity from direct inward','date'=>$receivedDate,'remarks'=>trim((string)($_POST['remarks']??'')) ?: null,'user'=>$userId]);
                $rejectedId=(int)$rejectedRecord->fetchColumn();
                $pdo->prepare("INSERT INTO rejected_material_history (rejected_material_id,old_status,new_status,note,changed_by) VALUES (:id,NULL,'pending','Created from direct inward entry.',:user)")->execute(['id'=>$rejectedId,'user'=>$userId]);
            }
            log_activity($pdo, $userId, 'material_inward_recorded', 'Material Inward', 'Recorded inward ' . $reference . ' directly.');
            $pdo->commit();
            set_flash('success', 'Material inward recorded directly; usable stock updated.');
            redirect('material_inward/index.php?view=' . $inwardId);
        }

        throw new InvalidArgumentException('The approval workflow has been removed. Submit records directly.');

        if (!$isAdmin) throw new InvalidArgumentException('Only administrators can decide inward approvals.');
        if ($inwardId === false || $inwardId === null || $inwardId < 1) throw new InvalidArgumentException('Select a valid inward record.');
        $lock = $pdo->prepare('SELECT * FROM material_inward WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $inwardId]);
        $inward = $lock->fetch();
        if (!$inward || $inward['status'] !== 'submitted') throw new InvalidArgumentException('Only submitted inward records can be decided.');
        if ((int) $inward['created_by'] === $userId) throw new InvalidArgumentException('A user cannot approve their own component inward.');
        $decisionNote = trim((string) ($_POST['decision_note'] ?? ''));
        if ($action === 'approve') {
            require_qc_release($pdo, 'component_inward', 'component_inward_id', $inwardId);
            if ((float) $inward['accepted_quantity'] + (float) $inward['rejected_quantity'] !== (float) $inward['quantity_received'] && abs((float) $inward['accepted_quantity'] + (float) $inward['rejected_quantity'] - (float) $inward['quantity_received']) > 0.00005) {
                throw new InvalidArgumentException('Accepted and rejected quantities must classify the entire receipt before approval.');
            }
            if ((float) $inward['rejected_quantity'] > 0 && $decisionNote === '' && trim((string) $inward['remarks']) === '') {
                throw new InvalidArgumentException('Add an inspection reason for rejected quantity before approval.');
            }
            $update = $pdo->prepare("UPDATE material_inward SET status = 'approved', decided_by = :user, decided_at = CURRENT_TIMESTAMP, decision_note = :note, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
            $update->execute(['user' => $userId, 'note' => $decisionNote ?: null, 'id' => $inwardId]);
            if ((float) $inward['accepted_quantity'] > 0) {
                $batch = $pdo->prepare(
                    'INSERT INTO inventory_batches (component_id, supplier_id, inward_id, lot_number, pcb_version_id, storage_location_id, received_date, quantity_accepted, available_quantity, rejected_quantity, unit, unit_id)
                     VALUES (:component, :supplier, :inward, :lot, :version, :location, :received, :accepted, :available, :rejected, :unit, :unit_id) RETURNING id'
                );
                $batch->execute([
                    'component' => $inward['component_id'], 'supplier' => $inward['supplier_id'], 'inward' => $inwardId,
                    'lot' => $inward['supplier_lot_number'], 'version' => $inward['pcb_version_id'], 'location' => $inward['storage_location_id'],
                    'received' => $inward['received_date'], 'accepted' => $inward['accepted_quantity'], 'available' => $inward['accepted_quantity'], 'rejected' => $inward['rejected_quantity'], 'unit' => $inward['unit'], 'unit_id' => $inward['unit_id'],
                ]);
                $batchId = (int) $batch->fetchColumn();
                if ($inward['storage_location_id'] !== null) {
                    $locationBalance = $pdo->prepare('INSERT INTO stock_location_balances (component_batch_id, storage_location_id, available_quantity) VALUES (:batch, :location, :quantity)');
                    $locationBalance->execute(['batch' => $batchId, 'location' => $inward['storage_location_id'], 'quantity' => $inward['accepted_quantity']]);
                }
                $movement = $pdo->prepare("INSERT INTO stock_movements (batch_id, component_id, movement_type, quantity, reference_type, reference_id, to_location_id, reason, performed_by, approved_by) VALUES (:batch, :component, 'inward', :quantity, 'material_inward', :reference, :location, :reason, :performer, :approver)");
                $movement->execute(['batch' => $batchId, 'component' => $inward['component_id'], 'quantity' => $inward['accepted_quantity'], 'reference' => $inwardId, 'location' => $inward['storage_location_id'], 'reason' => 'Approved accepted quantity.', 'performer' => $userId, 'approver' => $userId]);
            }
            if ((float) $inward['rejected_quantity'] > 0) {
                $rejected = $pdo->prepare("INSERT INTO rejected_materials (component_id, supplier_id, lot_number, inward_id, rejected_quantity, reason, rejected_date, status, remarks, created_by) VALUES (:component, :supplier, :lot, :inward, :quantity, :reason, :date, 'pending', :remarks, :user) RETURNING id");
                $rejected->execute([
                    'component' => $inward['component_id'], 'supplier' => $inward['supplier_id'], 'lot' => $inward['supplier_lot_number'],
                    'inward' => $inwardId, 'quantity' => $inward['rejected_quantity'], 'reason' => $decisionNote ?: (string) $inward['remarks'],
                    'date' => $inward['received_date'], 'remarks' => $inward['remarks'], 'user' => $userId,
                ]);
                $rejectedId = (int) $rejected->fetchColumn();
                $rejectedHistory = $pdo->prepare("INSERT INTO rejected_material_history (rejected_material_id, old_status, new_status, note, changed_by) VALUES (:id, NULL, 'pending', 'Created from approved inward inspection.', :user)");
                $rejectedHistory->execute(['id' => $rejectedId, 'user' => $userId]);
            }
            $event = 'approved';
            $newStatus = 'approved';
        } elseif ($action === 'reject') {
            if ($decisionNote === '') throw new InvalidArgumentException('Provide a reason for rejecting the inward entry.');
            $update = $pdo->prepare("UPDATE material_inward SET status = 'rejected', decided_by = :user, decided_at = CURRENT_TIMESTAMP, decision_note = :note, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
            $update->execute(['user' => $userId, 'note' => $decisionNote, 'id' => $inwardId]);
            $rejected = $pdo->prepare("INSERT INTO rejected_materials (component_id, supplier_id, lot_number, inward_id, rejected_quantity, reason, rejected_date, status, remarks, created_by) VALUES (:component, :supplier, :lot, :inward, :quantity, :reason, :date, 'pending', :remarks, :user) RETURNING id");
            $rejected->execute(['component' => $inward['component_id'], 'supplier' => $inward['supplier_id'], 'lot' => $inward['supplier_lot_number'], 'inward' => $inwardId, 'quantity' => $inward['quantity_received'], 'reason' => $decisionNote, 'date' => $inward['received_date'], 'remarks' => $inward['remarks'], 'user' => $userId]);
            $rejectedId = (int) $rejected->fetchColumn();
            $rejectedHistory = $pdo->prepare("INSERT INTO rejected_material_history (rejected_material_id, old_status, new_status, note, changed_by) VALUES (:id, NULL, 'pending', 'Created from rejected inward entry.', :user)");
            $rejectedHistory->execute(['id' => $rejectedId, 'user' => $userId]);
            $event = 'rejected';
            $newStatus = 'rejected';
        } else {
            throw new InvalidArgumentException('Unknown inward action.');
        }
        $history = $pdo->prepare('INSERT INTO inward_history (inward_id, event_type, old_status, new_status, note, changed_by) VALUES (:id, :event, :old, :new, :note, :user)');
        $history->execute(['id' => $inwardId, 'event' => $event, 'old' => 'submitted', 'new' => $newStatus, 'note' => $decisionNote ?: null, 'user' => $userId]);
        log_activity($pdo, $userId, 'material_inward_' . $event, 'Material Inward', ucfirst($event) . ' inward ' . $inward['reference_number'] . '.');
        $pdo->commit();
        set_flash('success', $action === 'approve' ? 'Inward approved; only accepted quantity entered usable inventory.' : 'Inward rejected; no quantity entered usable inventory.');
        redirect('material_inward/index.php?view=' . $inwardId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The inward transaction could not be completed. No stock change was committed.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The inward transaction could not be completed. No stock change was committed.';
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$conditions = [];
$params = [];
if ($search !== '') { $conditions[] = '(i.reference_number ILIKE :reference OR i.invoice_number ILIKE :invoice OR i.supplier_lot_number ILIKE :lot OR c.name ILIKE :component)'; foreach (['reference', 'invoice', 'lot', 'component'] as $key) $params[$key] = '%' . $search . '%'; }
if (in_array($statusFilter, ['draft', 'submitted', 'approved', 'rejected'], true)) { $conditions[] = 'i.status = :status'; $params['status'] = $statusFilter; }
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$baseJoin = ' FROM material_inward i JOIN suppliers s ON s.id = i.supplier_id JOIN components c ON c.id = i.component_id';
$count = $pdo->prepare('SELECT count(*)' . $baseJoin . $where); $count->execute($params); $total = (int) $count->fetchColumn();
$list = $pdo->prepare('SELECT i.id, i.reference_number, i.received_date, i.quantity_received, i.accepted_quantity, i.rejected_quantity, i.unit, i.status, s.name AS supplier_name, c.component_code, c.name AS component_name' . $baseJoin . $where . ' ORDER BY i.received_date DESC, i.id DESC LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $list->bindValue(':' . $key, $value);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT); $list->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT); $list->execute(); $rows = $list->fetchAll();
$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT); $detail = null; $historyRows = [];
if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $query = $pdo->prepare('SELECT i.*, s.name AS supplier_name, s.supplier_code, c.component_code, c.name AS component_name, v.version_number, m.name AS model_name, NULL::text AS location_name, u.name AS creator_name FROM material_inward i JOIN suppliers s ON s.id = i.supplier_id JOIN components c ON c.id = i.component_id LEFT JOIN pcb_versions v ON v.id = i.pcb_version_id LEFT JOIN pcb_models m ON m.id = v.model_id JOIN users u ON u.id = i.created_by WHERE i.id = :id');
    $query->execute(['id' => $viewId]); $detail = $query->fetch();
    if ($detail) { $detail['total_available_quantity'] = component_available_quantity($pdo, (int)$detail['component_id']); $query = $pdo->prepare('SELECT h.*, u.name AS changed_by FROM inward_history h JOIN users u ON u.id = h.changed_by WHERE h.inward_id = :id ORDER BY h.id DESC'); $query->execute(['id' => $viewId]); $historyRows = $query->fetchAll(); }
}
$suppliers = $pdo->query("SELECT id, supplier_code, name FROM suppliers WHERE status = 'active' ORDER BY name")->fetchAll();
$components = $pdo->query('SELECT id, component_code, name, unit FROM components WHERE is_active = TRUE ORDER BY name')->fetchAll();
foreach ($components as &$component) $component['available_quantity'] = component_available_quantity($pdo, (int) $component['id']);
unset($component);
$versions = $pdo->query("SELECT v.id, v.version_number, m.name AS model_name FROM pcb_versions v JOIN pcb_models m ON m.id = v.model_id WHERE v.status <> 'obsolete' ORDER BY m.name, v.version_number")->fetchAll();

render_layout_start('Material Inward', 'material_inward');
?>
<div class="page-heading"><div><h1>Material Inward</h1><p>Direct goods receipt entries and stock records.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($detail): ?>
    <a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/material_inward/index.php"><i class="bi bi-arrow-left me-1"></i>All inward entries</a><section class="panel p-4 mb-4"><div class="d-flex justify-content-between"><div><h2 class="section-title mt-0"><?= e($detail['reference_number']) ?></h2><p><?= e($detail['received_date']) ?> · <?= e($detail['supplier_code']) ?> · <?= e($detail['supplier_name']) ?></p></div><span class="badge-status <?= $detail['status'] === 'approved' ? 'badge-active' : 'badge-inactive' ?>"><?= e($detail['status']) ?></span></div><div class="row g-3"><div class="col-md-3"><span class="small text-secondary">Component</span><div><?= e($detail['component_code']) ?> · <?= e($detail['component_name']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Lot / manufacturer</span><div><?= e($detail['supplier_lot_number']) ?> · <?= e($detail['manufacturer']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Invoice / challan</span><div><?= e($detail['invoice_number']) ?> · <?= e($detail['challan_number']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Compatible PCB</span><div><?= e($detail['model_name']) ?> <?= e($detail['version_number']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Received</span><div><?= e($detail['quantity_received']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Accepted</span><div><?= e($detail['accepted_quantity']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Rejected</span><div><?= e($detail['rejected_quantity']) ?></div></div><div class="col-md-3"></div><div class="col-md-3"><span class="small text-secondary">Total available stock</span><div><strong><?= e(number_format((float)$detail['total_available_quantity'],4,'.','')) ?></strong></div></div><div class="col-12"><span class="small text-secondary">Remarks / decision</span><div><?= nl2br(e($detail['remarks'])) ?><br><?= nl2br(e($detail['decision_note'])) ?></div></div><div class="col-12"><span class="small text-secondary">Invoice, challan, and inspection documents</span><?php render_document_list($pdo, 'material_inward', (int) $detail['id']); ?></div></div>
    </section>
    <section class="panel"><h2 class="section-title p-3 border-bottom m-0">Approval history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Event</th><th>Status</th><th>Note</th><th>By</th><th>Date</th></tr></thead><tbody><?php foreach ($historyRows as $item): ?><tr><td><?= e($item['event_type']) ?></td><td><?= e($item['old_status']) ?> → <?= e($item['new_status']) ?></td><td><?= e($item['note']) ?></td><td><?= e($item['changed_by']) ?></td><td><?= e($item['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
    <section class="panel p-4 mb-4"><h2 class="section-title mt-0">Submit goods receipt</h2><?php if ($suppliers === [] || $components === []): ?><div class="empty-state p-0"><div><strong>Masters required</strong><span>Configure an active supplier and active component before recording inward material.</span></div></div><?php else: ?><form method="post" enctype="multipart/form-data" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="submit"><div class="col-md-3"><label class="form-label">Received date</label><input class="form-control" type="date" name="received_date" value="<?= e(date('Y-m-d')) ?>" required></div><div class="col-md-3"><label class="form-label">Supplier</label><select class="form-select" name="supplier_id" required><option value="">Select supplier</option><?php foreach ($suppliers as $supplier): ?><option value="<?= e($supplier['id']) ?>"><?= e($supplier['supplier_code']) ?> · <?= e($supplier['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Component</label><select class="form-select" name="component_id" required><option value="">Select component</option><?php foreach ($components as $component): ?><option value="<?= e($component['id']) ?>" ><?= e($component['component_code']) ?> · <?= e($component['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">PCB compatibility (optional)</label><select class="form-select" name="pcb_version_id"><option value="">General use</option><?php foreach ($versions as $version): ?><option value="<?= e($version['id']) ?>"><?= e($version['model_name']) ?> · <?= e($version['version_number']) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Invoice number</label><input class="form-control" name="invoice_number" maxlength="100"></div><div class="col-md-3"><label class="form-label">Challan number</label><input class="form-control" name="challan_number" maxlength="100"></div><div class="col-md-3"><label class="form-label">Manufacturer</label><input class="form-control" name="manufacturer" maxlength="200"></div><div class="col-md-3"><label class="form-label">Supplier batch / lot</label><input class="form-control" name="supplier_lot_number" maxlength="120"></div><div class="col-md-3"><label class="form-label">Quantity received</label><input class="form-control" name="quantity_received" type="number" min="0.0001" step="0.0001" required></div><div class="col-md-3"><label class="form-label">Accepted quantity</label><input class="form-control" name="accepted_quantity" type="number" min="0" step="0.0001" value="0" required></div><div class="col-md-3"><label class="form-label">Rejected quantity</label><input class="form-control" name="rejected_quantity" type="number" min="0" step="0.0001" value="0" required></div><div class="col-md-4"></div><div class="col-md-4"><label class="form-label">Supporting invoice / inspection document</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-md-4"><label class="form-label">Remarks / rejection reason</label><input class="form-control" name="remarks"></div><div class="col-12"><button class="btn btn-primary" type="submit">Submit for approval</button></div></form><?php endif; ?></section>
    <section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search inward reference, invoice, lot, component"></div><div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><?php foreach (['submitted','approved','rejected'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Reference</th><th>Date</th><th>Supplier</th><th>Component</th><th>Received</th><th>Accepted / rejected</th><th>Status</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?= e($row['id']) ?>"><?= e($row['reference_number']) ?></a></td><td><?= e($row['received_date']) ?></td><td><?= e($row['supplier_name']) ?></td><td><?= e($row['component_code']) ?> · <?= e($row['component_name']) ?></td><td><?= e($row['quantity_received']) ?></td><td><?= e($row['accepted_quantity']) ?> / <?= e($row['rejected_quantity']) ?></td><td><?= e($row['status']) ?></td></tr><?php endforeach; ?><?php if ($rows === []): ?><tr><td colspan="7" class="text-secondary p-3">No inward entries found.</td></tr><?php endif; ?></tbody></table></div><?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page-1)*$perPage+1) ?>–<?= e(min($page*$perPage,$total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page>1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page-1 ?>">Previous</a><?php endif; ?><?php if ($page*$perPage<$total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page+1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php endif; ?>
<?php render_layout_end(); ?>
