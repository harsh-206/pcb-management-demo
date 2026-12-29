<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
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
    if ($id === false || $id === null || $id < 1 || !in_array($status, ['pending', 'returned', 'replacement_received', 'scrapped', 'closed'], true)
        || $note === '' || !is_numeric($replacement) || !is_numeric($scrapped) || (float)$replacement < 0 || (float)$scrapped < 0) {
        $error = 'Choose a disposition, provide a change note, and enter nonnegative replacement/scrap quantities.';
    } elseif ($status === 'returned' && ($returnReference === '' || $returnedDate === null)) {
        $error = 'Return reference and date are required when marking material returned.';
    } else {
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT id, status, return_reference, rejected_quantity FROM rejected_materials WHERE id = :id FOR UPDATE');
            $lock->execute(['id' => $id]);
            $record = $lock->fetch();
            if (!$record) throw new InvalidArgumentException('Rejected-material record not found.');
            if ((float)$replacement + (float)$scrapped > (float)$record['rejected_quantity'] + 0.00005) throw new InvalidArgumentException('Replacement received and scrapped quantities cannot exceed the rejected quantity.');
            if ($returnedDate !== null) {
                $parsedDate = DateTime::createFromFormat('!Y-m-d', $returnedDate);
                if (!$parsedDate || $parsedDate->format('Y-m-d') !== $returnedDate) throw new InvalidArgumentException('Enter a valid return date.');
            }
            $update = $pdo->prepare('UPDATE rejected_materials SET status=:status,return_reference=:return_reference,returned_date=:returned_date,replacement_received_quantity=:replacement,scrapped_quantity=:scrapped,inspection_reference=:inspection,remarks=:remarks,updated_by=:user,updated_at=CURRENT_TIMESTAMP WHERE id=:id');
            $update->execute(['status'=>$status,'return_reference'=>$returnReference?:null,'returned_date'=>$returnedDate,'replacement'=>$replacement,'scrapped'=>$scrapped,'inspection'=>$inspectionReference?:null,'remarks'=>trim((string)($_POST['remarks']??''))?:null,'user'=>$userId,'id'=>$id]);
            $history = $pdo->prepare('INSERT INTO rejected_material_history (rejected_material_id, old_status, new_status, note, changed_by) VALUES (:id, :old, :new, :note, :user)');
            $history->execute(['id' => $id, 'old' => $record['status'], 'new' => $status, 'note' => $note, 'user' => $userId]);
            log_activity($pdo, $userId, 'rejected_material_disposition_changed', 'Rejected Materials', 'Changed rejected material #' . $id . ' from ' . $record['status'] . ' to ' . $status . '.');
            $pdo->commit();
            set_flash('success', 'Rejected-material disposition updated and recorded.');
            redirect('quality_control/rejected_materials.php?view=' . $id);
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Disposition could not be saved.';
        }
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(c.component_code ILIKE :code OR c.name ILIKE :name OR r.lot_number ILIKE :lot OR s.name ILIKE :supplier OR i.reference_number ILIKE :inward)';
    foreach (['code', 'name', 'lot', 'supplier', 'inward'] as $key) $params[$key] = '%' . $search . '%';
}
if (in_array($statusFilter, ['pending', 'returned', 'replacement_received', 'scrapped', 'closed'], true)) {
    $conditions[] = 'r.status = :status';
    $params['status'] = $statusFilter;
}
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$joins = ' FROM rejected_materials r JOIN components c ON c.id = r.component_id JOIN suppliers s ON s.id = r.supplier_id JOIN material_inward i ON i.id = r.inward_id';
$count = $pdo->prepare('SELECT count(*)' . $joins . $where);
$count->execute($params);
$total = (int) $count->fetchColumn();
$list = $pdo->prepare('SELECT r.id, r.rejected_quantity, r.reason, r.rejected_date, r.status, r.return_reference, r.lot_number, c.component_code, c.name AS component_name, s.name AS supplier_name, i.reference_number' . $joins . $where . ' ORDER BY r.rejected_date DESC, r.id DESC LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $list->bindValue(':' . $key, $value);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT);
$list->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$list->execute();
$rows = $list->fetchAll();
$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT);
$detail = null;
$historyRows = [];
if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $query = $pdo->prepare('SELECT r.*, c.component_code, c.name AS component_name, c.unit, s.supplier_code, s.name AS supplier_name, i.reference_number, i.invoice_number FROM rejected_materials r JOIN components c ON c.id = r.component_id JOIN suppliers s ON s.id = r.supplier_id JOIN material_inward i ON i.id = r.inward_id WHERE r.id = :id');
    $query->execute(['id' => $viewId]);
    $detail = $query->fetch();
    if ($detail) {
        $query = $pdo->prepare('SELECT h.*, u.name AS changed_by FROM rejected_material_history h JOIN users u ON u.id = h.changed_by WHERE h.rejected_material_id = :id ORDER BY h.id DESC');
        $query->execute(['id' => $viewId]);
        $historyRows = $query->fetchAll();
    }
}
render_layout_start('Rejected Materials', 'rejected_materials');
?>
<div class="page-heading"><div><h1>Rejected &amp; Damaged Material</h1><p>Disposition is tracked separately and never enters usable inventory.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($detail): ?>
    <a class="btn btn-outline-secondary mb-3" href="rejected_materials.php"><i class="bi bi-arrow-left me-1"></i>All rejected material</a><section class="panel p-4 mb-4"><div class="d-flex justify-content-between"><div><h2 class="section-title mt-0"><?= e($detail['component_code']) ?> · <?= e($detail['component_name']) ?></h2><p><?= e($detail['supplier_code']) ?> · <?= e($detail['supplier_name']) ?> · Lot <?= e($detail['lot_number']) ?></p></div><span class="badge-status badge-inactive"><?= e(str_replace('_', ' ', $detail['status'])) ?></span></div><div class="row g-3"><div class="col-md-3"><span class="small text-secondary">Rejected quantity</span><div><?= e($detail['rejected_quantity']) ?> <?= e($detail['unit']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Date</span><div><?= e($detail['rejected_date']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Inward reference</span><div><?= e($detail['reference_number']) ?></div></div><div class="col-md-3"><span class="small text-secondary">Return reference</span><div><?= e($detail['return_reference']) ?></div></div><div class="col-12"><span class="small text-secondary">Reason</span><div><?= nl2br(e($detail['reason'])) ?></div></div><div class="col-12"><span class="small text-secondary">Remarks</span><div><?= nl2br(e($detail['remarks'])) ?></div></div><div class="col-12"><span class="small text-secondary">Source inward documents</span><?php render_document_list($pdo, 'material_inward', (int) $detail['inward_id']); ?></div></div>
    <?php if ($isAdmin): ?><hr><form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e($detail['id']) ?>"><div class="col-md-3"><label class="form-label">Disposition status</label><select class="form-select" name="status" required><?php foreach (['pending','returned','replacement_received','scrapped','closed'] as $status): ?><option value="<?= e($status) ?>" <?= $detail['status'] === $status ? 'selected' : '' ?>><?= e(ucfirst(str_replace('_', ' ', $status))) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Return reference</label><input class="form-control" name="return_reference" maxlength="120" value="<?= e($detail['return_reference']) ?>"></div><div class="col-md-2"><label class="form-label">Returned date</label><input class="form-control" name="returned_date" type="date" value="<?= e($detail['returned_date']) ?>"></div><div class="col-md-2"><label class="form-label">Inspection reference</label><input class="form-control" name="inspection_reference" value="<?= e($detail['inspection_reference']) ?>"></div><div class="col-md-2"><label class="form-label">Replacement received</label><input class="form-control" name="replacement_received_quantity" type="number" min="0" step="0.0001" value="<?= e($detail['replacement_received_quantity']) ?>"></div><div class="col-md-2"><label class="form-label">Scrapped quantity</label><input class="form-control" name="scrapped_quantity" type="number" min="0" step="0.0001" value="<?= e($detail['scrapped_quantity']) ?>"></div><div class="col-md-5"><label class="form-label">Change note</label><input class="form-control" name="note" maxlength="1000" required></div><div class="col-md-5"><label class="form-label">Remarks</label><input class="form-control" name="remarks" value="<?= e($detail['remarks']) ?>"></div><div class="col-12"><button class="btn btn-primary" type="submit">Save disposition</button></div></form><?php endif; ?></section>
    <section class="panel"><h2 class="section-title p-3 border-bottom m-0">Disposition history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Old status</th><th>New status</th><th>Change note</th><th>Changed by</th><th>Date</th></tr></thead><tbody><?php foreach ($historyRows as $item): ?><tr><td><?= e($item['old_status']) ?></td><td><?= e($item['new_status']) ?></td><td><?= e($item['note']) ?></td><td><?= e($item['changed_by']) ?></td><td><?= e($item['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
    <section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search component, supplier, lot, inward reference"></div><div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><?php foreach (['pending','returned','replacement_received','scrapped','closed'] as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst(str_replace('_',' ',$status))) ?></option><?php endforeach; ?></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit">Search</button></div></form><div class="table-wrap"><table class="table"><thead><tr><th>Component</th><th>Supplier</th><th>Batch / lot</th><th>Inward reference</th><th>Rejected quantity</th><th>Date</th><th>Status</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?= e($row['id']) ?>"><?= e($row['component_code']) ?> · <?= e($row['component_name']) ?></a></td><td><?= e($row['supplier_name']) ?></td><td><?= e($row['lot_number']) ?></td><td><?= e($row['reference_number']) ?></td><td><?= e($row['rejected_quantity']) ?></td><td><?= e($row['rejected_date']) ?></td><td><?= e(str_replace('_',' ',$row['status'])) ?></td></tr><?php endforeach; ?><?php if ($rows === []): ?><tr><td colspan="7" class="text-secondary p-3">No rejected or damaged material is recorded.</td></tr><?php endif; ?></tbody></table></div><?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page-1)*$perPage+1) ?>–<?= e(min($page*$perPage,$total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page>1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page-1 ?>">Previous</a><?php endif; ?><?php if ($page*$perPage<$total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page+1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php endif; ?>
<?php render_layout_end(); ?>
