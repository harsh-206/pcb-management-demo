<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();
$isAdmin = true; // Employees share full operational permissions with Admin.
$userId = (int) current_user()['id'];
$error = '';

function supplier_payload(): array
{
    $code = strtoupper(trim((string) ($_POST['supplier_code'] ?? '')));
    $name = trim((string) ($_POST['name'] ?? ''));
    if (!preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,63}\z/', $code)) {
        throw new InvalidArgumentException('Supplier ID must use letters, numbers, dot, underscore, or hyphen.');
    }
    if ($name === '' || strlen($name) > 200) {
        throw new InvalidArgumentException('Enter a supplier name up to 200 characters.');
    }
    $email = trim((string) ($_POST['email'] ?? ''));
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254)) {
        throw new InvalidArgumentException('Enter a valid email address up to 254 characters.');
    }
    $gst = strtoupper(trim((string) ($_POST['gst_number'] ?? '')));
    if ($gst !== '' && !preg_match('/\A[A-Z0-9]{15}\z/', $gst)) {
        throw new InvalidArgumentException('GST number must contain 15 letters or numbers.');
    }
    $status = (string) ($_POST['status'] ?? 'active');
    if (!in_array($status, ['active', 'inactive'], true)) {
        throw new InvalidArgumentException('Select a valid supplier status.');
    }
    return [
        'supplier_code' => $code,
        'name' => $name,
        'contact_person' => trim((string) ($_POST['contact_person'] ?? '')) ?: null,
        'phone' => trim((string) ($_POST['phone'] ?? '')) ?: null,
        'email' => $email ?: null,
        'address' => trim((string) ($_POST['address'] ?? '')) ?: null,
        'gst_number' => $gst ?: null,
        'status' => $status,
        'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if ($action === 'save') {
            $values = supplier_payload();
            $supplierId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if ($supplierId === false || $supplierId === null || $supplierId < 1) {
                $insert = $pdo->prepare(
                    'INSERT INTO suppliers (supplier_code, name, contact_person, phone, email, address, gst_number, status, is_approved, notes, created_by)
                     VALUES (:supplier_code, :name, :contact_person, :phone, :email, :address, :gst_number, :status, TRUE, :notes, :created_by) RETURNING id'
                );
                $insert->execute($values + ['created_by' => $userId]);
                $supplierId = (int) $insert->fetchColumn();
                $event = 'created';
            } else {
                $lock = $pdo->prepare('SELECT id FROM suppliers WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $supplierId]);
                if (!$lock->fetch()) throw new InvalidArgumentException('Supplier not found.');
                $update = $pdo->prepare(
                    'UPDATE suppliers SET supplier_code = :supplier_code, name = :name, contact_person = :contact_person, phone = :phone,
                     email = :email, address = :address, gst_number = :gst_number, status = :status, notes = :notes,
                     updated_by = :updated_by, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
                );
                $update->execute($values + ['updated_by' => $userId, 'id' => $supplierId]);
                $event = 'updated';
            }
            $history = $pdo->prepare('INSERT INTO supplier_history (supplier_id, event_type, detail, changed_by) VALUES (:id, :event, CAST(:detail AS JSONB), :user)');
            $history->execute(['id' => $supplierId, 'event' => $event, 'detail' => json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'user' => $userId]);
            store_private_document($pdo, $_FILES['document'] ?? [], 'supplier', $supplierId, $userId);
            log_activity($pdo, $userId, 'supplier_' . $event, 'Suppliers', ucfirst($event) . ' supplier ' . $values['supplier_code'] . '.');
            $pdo->commit();
            set_flash('success', $event === 'created' ? 'Supplier recorded directly.' : 'Supplier details updated.');
            redirect('suppliers/index.php?view=' . $supplierId);
        }

        throw new InvalidArgumentException('Supplier approval workflow has been removed. Suppliers are recorded directly.');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getCode() === '23505' ? 'That supplier ID is already in use.' : 'The supplier change could not be saved.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The supplier change could not be saved. Check the attachment and entered details.';
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(name ILIKE :search_name OR supplier_code ILIKE :search_code OR contact_person ILIKE :search_contact OR gst_number ILIKE :search_gst)';
    foreach (['search_name', 'search_code', 'search_contact', 'search_gst'] as $key) $params[$key] = '%' . $search . '%';
}
if (in_array($statusFilter, ['active', 'inactive'], true)) {
    $conditions[] = 'status = :status';
    $params['status'] = $statusFilter;
}
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$count = $pdo->prepare('SELECT count(*) FROM suppliers' . $where);
$count->execute($params);
$total = (int) $count->fetchColumn();
$list = $pdo->prepare('SELECT id, supplier_code, name, contact_person, phone, email, status, is_approved FROM suppliers' . $where . ' ORDER BY name, supplier_code LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $list->bindValue(':' . $key, $value);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT);
$list->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$list->execute();
$suppliers = $list->fetchAll();
$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT);
$supplier = null;
$history = [];
$components = [];
if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $query = $pdo->prepare('SELECT * FROM suppliers WHERE id = :id');
    $query->execute(['id' => $viewId]);
    $supplier = $query->fetch();
    if ($supplier) {
        $query = $pdo->prepare('SELECT h.event_type, h.detail, h.created_at, u.name AS changed_by FROM supplier_history h JOIN users u ON u.id = h.changed_by WHERE h.supplier_id = :id ORDER BY h.id DESC');
        $query->execute(['id' => $viewId]);
        $history = $query->fetchAll();
        $query = $pdo->prepare('SELECT c.id, c.component_code, c.name, s.approved_make, s.is_approved FROM component_supplier_sources s JOIN components c ON c.id = s.component_id WHERE s.supplier_id = :id ORDER BY c.name');
        $query->execute(['id' => $viewId]);
        $components = $query->fetchAll();
    }
}
render_layout_start('Suppliers', 'suppliers');
?>
<div class="page-heading"><div><h1>Suppliers</h1><p>Supplier records and component sources.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($supplier): ?>
    <a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/suppliers/index.php"><i class="bi bi-arrow-left me-1"></i>All suppliers</a>
    <section class="panel p-4 mb-4">
        <div class="d-flex justify-content-between gap-3"><div><h2 class="section-title mt-0"><?= e($supplier['supplier_code']) ?> · <?= e($supplier['name']) ?></h2><p><?= e($supplier['contact_person']) ?> · <?= e($supplier['phone']) ?> · <?= e($supplier['email']) ?></p></div><div><span class="badge-status <?= $supplier['is_approved'] ? 'badge-active' : 'badge-inactive' ?>"><?= $supplier['is_approved'] ? 'Approved' : 'Not approved' ?></span> <span class="badge-status <?= $supplier['status'] === 'active' ? 'badge-active' : 'badge-inactive' ?>"><?= e($supplier['status']) ?></span></div></div>
        <div class="row g-3 mb-4"><div class="col-md-6"><span class="small text-secondary">Address</span><div><?= nl2br(e($supplier['address'])) ?></div></div><div class="col-md-3"><span class="small text-secondary">GST number</span><div><?= e($supplier['gst_number'] ?: 'Not provided') ?></div></div><div class="col-md-3"><span class="small text-secondary">Notes</span><div><?= nl2br(e($supplier['notes'])) ?></div></div><div class="col-12"><span class="small text-secondary">Supplier documents</span><?php render_document_list($pdo, 'supplier', (int) $supplier['id']); ?></div></div>
        <?php if (false): ?><div class="d-flex flex-wrap gap-2 mb-3"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_approval"><input type="hidden" name="supplier_id" value="<?= e($supplier['id']) ?>"><button class="btn btn-sm <?= $supplier['is_approved'] ? 'btn-outline-danger' : 'btn-primary' ?>" type="submit"><?= $supplier['is_approved'] ? 'Remove approval' : 'Approve supplier' ?></button></form></div>
        <details><summary class="text-success fw-semibold">Edit supplier</summary><form method="post" enctype="multipart/form-data" class="row g-3 pt-3">
            <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= e($supplier['id']) ?>">
            <div class="col-md-3"><label class="form-label">Supplier ID</label><input class="form-control" name="supplier_code" value="<?= e($supplier['supplier_code']) ?>" maxlength="64" required></div><div class="col-md-5"><label class="form-label">Supplier name</label><input class="form-control" name="name" value="<?= e($supplier['name']) ?>" maxlength="200" required></div><div class="col-md-4"><label class="form-label">Contact person</label><input class="form-control" name="contact_person" value="<?= e($supplier['contact_person']) ?>" maxlength="150"></div>
            <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?= e($supplier['phone']) ?>" maxlength="50"></div><div class="col-md-3"><label class="form-label">Email</label><input class="form-control" name="email" type="email" value="<?= e($supplier['email']) ?>" maxlength="254"></div><div class="col-md-3"><label class="form-label">GST number</label><input class="form-control" name="gst_number" value="<?= e($supplier['gst_number']) ?>" maxlength="15"></div><div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status"><option value="active" <?= $supplier['status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $supplier['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
            <div class="col-md-6"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2"><?= e($supplier['address']) ?></textarea></div><div class="col-md-6"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"><?= e($supplier['notes']) ?></textarea></div><div class="col-md-6"><label class="form-label">Add document revision</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-md-6 d-flex align-items-end"><button class="btn btn-primary" type="submit">Save supplier</button></div>
        </form></details><?php endif; ?>
    </section>
    <section class="panel mb-4"><h2 class="section-title p-3 border-bottom m-0">Component sources</h2><div class="table-wrap"><table class="table"><thead><tr><th>Component ID</th><th>Component</th><th>Approved make</th><th>Source approval</th></tr></thead><tbody><?php foreach ($components as $component): ?><tr><td><?= e($component['component_code']) ?></td><td><?= e($component['name']) ?></td><td><?= e($component['approved_make']) ?></td><td><?= $component['is_approved'] ? 'Approved' : 'Not approved' ?></td></tr><?php endforeach; ?><?php if ($components === []): ?><tr><td colspan="4" class="text-secondary">No component source links.</td></tr><?php endif; ?></tbody></table></div></section>
    <section class="panel"><h2 class="section-title p-3 border-bottom m-0">Supplier change history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Event</th><th>Detail</th><th>Changed by</th><th>Date</th></tr></thead><tbody><?php foreach ($history as $item): ?><tr><td><?= e($item['event_type']) ?></td><td><?= e($item['detail']) ?></td><td><?= e($item['changed_by']) ?></td><td><?= e($item['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
    <?php if ($isAdmin): ?><section class="panel p-4 mb-4"><h2 class="section-title mt-0">Add supplier</h2><form method="post" enctype="multipart/form-data" class="row g-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="save"><div class="col-md-3"><label class="form-label">Supplier ID</label><input class="form-control" name="supplier_code" maxlength="64" required></div><div class="col-md-5"><label class="form-label">Supplier name</label><input class="form-control" name="name" maxlength="200" required></div><div class="col-md-4"><label class="form-label">Contact person</label><input class="form-control" name="contact_person" maxlength="150"></div><div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="phone" maxlength="50"></div><div class="col-md-3"><label class="form-label">Email</label><input class="form-control" name="email" type="email" maxlength="254"></div><div class="col-md-3"><label class="form-label">GST number (optional)</label><input class="form-control" name="gst_number" maxlength="15"></div><div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div><div class="col-md-6"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2"></textarea></div><div class="col-md-6"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"></textarea></div><div class="col-md-6"><label class="form-label">Supplier document</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx"></div><div class="col-md-6 d-flex align-items-end"><button class="btn btn-primary" type="submit">Create supplier</button></div>
    </form></section><?php endif; ?>
    <section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search supplier name, ID, contact, GST"></div><div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i> Search</button></div></form>
        <?php if ($suppliers === []): ?><div class="empty-state"><span class="empty-state-icon"><i class="bi bi-truck"></i></span><div><strong>No suppliers found</strong><span>Add actual supplier details when available.</span></div></div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Supplier ID</th><th>Name</th><th>Contact</th><th>Phone</th><th>Email</th><th></th><th>Status</th></tr></thead><tbody><?php foreach ($suppliers as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?= e($row['id']) ?>"><?= e($row['supplier_code']) ?></a></td><td><?= e($row['name']) ?></td><td><?= e($row['contact_person']) ?></td><td><?= e($row['phone']) ?></td><td><?= e($row['email']) ?></td><td><?= $row['is_approved'] ? 'Approved' : 'Pending' ?></td><td><?= e($row['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        <?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page - 1) * $perPage + 1) ?>–<?= e(min($page * $perPage, $total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page * $perPage < $total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page + 1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?>
    </section>
<?php endif; ?>
<?php render_layout_end(); ?>
