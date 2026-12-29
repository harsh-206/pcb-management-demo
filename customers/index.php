<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();

$userId = (int) current_user()['id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $pdo->beginTransaction();
        if (!in_array($action, ['create', 'update', 'toggle_status'], true)) {
            throw new InvalidArgumentException('Choose a valid customer action.');
        }

        $customerId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $values = [];
        if ($action !== 'toggle_status') {
            $code = strtoupper(trim((string) ($_POST['customer_code'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $gstNumber = strtoupper(trim((string) ($_POST['gst_number'] ?? '')));
            if (!preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,63}\z/', $code)) {
                throw new InvalidArgumentException('Customer code must use letters, numbers, dot, underscore, or hyphen.');
            }
            if ($name === '' || strlen($name) > 200) {
                throw new InvalidArgumentException('Enter a customer name up to 200 characters.');
            }
            if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254)) {
                throw new InvalidArgumentException('Enter a valid email address up to 254 characters.');
            }
            if (strlen($gstNumber) > 30) {
                throw new InvalidArgumentException('GST number must be 30 characters or fewer.');
            }
            $status = (string) ($_POST['status'] ?? 'active');
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new InvalidArgumentException('Choose a valid customer status.');
            }
            $values = [
                'customer_code' => $code,
                'name' => $name,
                'contact_person' => trim((string) ($_POST['contact_person'] ?? '')) ?: null,
                'phone' => trim((string) ($_POST['phone'] ?? '')) ?: null,
                'email' => $email ?: null,
                'address' => trim((string) ($_POST['address'] ?? '')) ?: null,
                'gst_number' => $gstNumber ?: null,
                'status' => $status,
                'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
            ];
            foreach (['contact_person' => 150, 'phone' => 50] as $field => $limit) {
                if ($values[$field] !== null && strlen($values[$field]) > $limit) {
                    throw new InvalidArgumentException('One or more customer fields exceed their allowed length.');
                }
            }
        }

        if ($action === 'create') {
            $insert = $pdo->prepare(
                'INSERT INTO customers (customer_code, name, contact_person, phone, email, address, gst_number, status, notes, created_by)
                 VALUES (:customer_code, :name, :contact_person, :phone, :email, :address, :gst_number, :status, :notes, :user)
                 RETURNING id'
            );
            $insert->execute($values + ['user' => $userId]);
            $customerId = (int) $insert->fetchColumn();
            $event = 'customer_created';
            $description = 'Created customer ' . $values['customer_code'] . '.';
        } else {
            if ($customerId === false || $customerId === null || $customerId < 1) {
                throw new InvalidArgumentException('Select a valid customer.');
            }
            $lock = $pdo->prepare('SELECT customer_code, status FROM customers WHERE id = :id FOR UPDATE');
            $lock->execute(['id' => $customerId]);
            $existing = $lock->fetch();
            if (!$existing) {
                throw new InvalidArgumentException('Customer not found.');
            }
            if ($action === 'toggle_status') {
                $status = $existing['status'] === 'active' ? 'inactive' : 'active';
                $update = $pdo->prepare('UPDATE customers SET status = :status, updated_by = :user, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
                $update->execute(['status' => $status, 'user' => $userId, 'id' => $customerId]);
                $event = 'customer_status_changed';
                $description = 'Changed customer ' . $existing['customer_code'] . ' status to ' . $status . '.';
            } else {
                $update = $pdo->prepare(
                    'UPDATE customers SET customer_code = :customer_code, name = :name, contact_person = :contact_person, phone = :phone,
                     email = :email, address = :address, gst_number = :gst_number, status = :status, notes = :notes,
                     updated_by = :user, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
                );
                $update->execute($values + ['user' => $userId, 'id' => $customerId]);
                $event = 'customer_updated';
                $description = 'Updated customer ' . $values['customer_code'] . '.';
            }
        }

        $history = $pdo->prepare('INSERT INTO customer_history (customer_id, event_type, detail, changed_by) VALUES (:id, :event, CAST(:detail AS JSONB), :user)');
        $history->execute([
            'id' => $customerId,
            'event' => $event,
            'detail' => json_encode($action === 'toggle_status' ? ['status' => $status] : $values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'user' => $userId,
        ]);
        log_activity($pdo, $userId, $event, 'Customers', $description);
        $pdo->commit();
        set_flash('success', $action === 'create' ? 'Customer created.' : 'Customer changes saved.');
        redirect('customers/index.php?view=' . (int) $customerId);
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getCode() === '23505' ? 'That customer code is already in use.' : 'The customer could not be saved.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The customer could not be saved.';
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(customer_code ILIKE :code OR name ILIKE :name OR contact_person ILIKE :contact OR gst_number ILIKE :gst)';
    foreach (['code', 'name', 'contact', 'gst'] as $key) $params[$key] = '%' . $search . '%';
}
if (in_array($statusFilter, ['active', 'inactive'], true)) {
    $conditions[] = 'status = :status';
    $params['status'] = $statusFilter;
}
$where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$count = $pdo->prepare('SELECT count(*) FROM customers' . $where);
$count->execute($params);
$total = (int) $count->fetchColumn();
$list = $pdo->prepare('SELECT id, customer_code, name, contact_person, phone, email, gst_number, status FROM customers' . $where . ' ORDER BY name, customer_code LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $list->bindValue(':' . $key, $value);
$list->bindValue(':limit', $perPage, PDO::PARAM_INT);
$list->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$list->execute();
$customers = $list->fetchAll();

$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT);
$customer = null;
$dispatchHistory = [];
$customerHistory = [];
if ($viewId !== false && $viewId !== null && $viewId > 0) {
    $detail = $pdo->prepare('SELECT * FROM customers WHERE id = :id');
    $detail->execute(['id' => $viewId]);
    $customer = $detail->fetch();
    if ($customer) {
        $history = $pdo->prepare(
            "SELECT d.id, d.dispatch_reference, d.dispatch_date, d.status, d.challan_number,
                    COALESCE(sum(i.quantity), 0) AS quantity,
                    string_agg(DISTINCT m.model_code || ' ' || v.version_number, ', ' ORDER BY m.model_code || ' ' || v.version_number) AS pcb_versions
             FROM pcb_dispatch_register d
             LEFT JOIN pcb_dispatch_items i ON i.pcb_dispatch_id = d.id
             LEFT JOIN pcb_versions v ON v.id = i.pcb_version_id
             LEFT JOIN pcb_models m ON m.id = v.model_id
             WHERE d.customer_id = :id
             GROUP BY d.id
             ORDER BY d.dispatch_date DESC, d.id DESC"
        );
        $history->execute(['id' => $viewId]);
        $dispatchHistory = $history->fetchAll();
        $history = $pdo->prepare('SELECT h.event_type, h.detail, h.created_at, u.name AS changed_by FROM customer_history h JOIN users u ON u.id = h.changed_by WHERE h.customer_id = :id ORDER BY h.id DESC');
        $history->execute(['id' => $viewId]);
        $customerHistory = $history->fetchAll();
    }
}

render_layout_start('Customers', 'customers');
?>
<div class="page-heading">
    <div><h1>Customers</h1><p>Customer contacts and dispatch history.</p></div>
</div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($customer): ?>
    <a class="btn btn-outline-secondary mb-3" href="<?= e(APP_BASE) ?>/customers/index.php"><i class="bi bi-arrow-left me-1"></i>All customers</a>
    <section class="panel p-4 mb-4">
        <div class="d-flex justify-content-between gap-3"><div><h2 class="section-title mt-0"><?= e($customer['customer_code']) ?> · <?= e($customer['name']) ?></h2><p><?= e($customer['contact_person']) ?> · <?= e($customer['phone']) ?> · <?= e($customer['email']) ?></p></div><span class="badge-status <?= $customer['status'] === 'active' ? 'badge-active' : 'badge-inactive' ?>"><?= e($customer['status']) ?></span></div>
        <div class="row g-3 mb-4"><div class="col-md-6"><span class="small text-secondary">Address</span><div><?= nl2br(e($customer['address'])) ?></div></div><div class="col-md-3"><span class="small text-secondary">GST number</span><div><?= e($customer['gst_number'] ?: 'Not provided') ?></div></div><div class="col-md-3"><span class="small text-secondary">Notes</span><div><?= nl2br(e($customer['notes'])) ?></div></div></div>
        <details><summary class="text-success fw-semibold">Edit customer</summary>
            <form method="post" class="row g-3 pt-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= e($customer['id']) ?>">
                <div class="col-md-3"><label class="form-label">Customer code</label><input class="form-control" name="customer_code" maxlength="64" value="<?= e($customer['customer_code']) ?>" required></div>
                <div class="col-md-5"><label class="form-label">Customer name</label><input class="form-control" name="name" maxlength="200" value="<?= e($customer['name']) ?>" required></div>
                <div class="col-md-4"><label class="form-label">Contact person</label><input class="form-control" name="contact_person" maxlength="150" value="<?= e($customer['contact_person']) ?>"></div>
                <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="phone" maxlength="50" value="<?= e($customer['phone']) ?>"></div>
                <div class="col-md-3"><label class="form-label">Email</label><input class="form-control" name="email" type="email" maxlength="254" value="<?= e($customer['email']) ?>"></div>
                <div class="col-md-3"><label class="form-label">GST number</label><input class="form-control" name="gst_number" maxlength="30" value="<?= e($customer['gst_number']) ?>"></div>
                <div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status"><option value="active" <?= $customer['status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $customer['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
                <div class="col-md-6"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2"><?= e($customer['address']) ?></textarea></div>
                <div class="col-md-6"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"><?= e($customer['notes']) ?></textarea></div>
                <div class="col-12"><button class="btn btn-primary" type="submit">Save customer</button></div>
            </form>
        </details>
        <form method="post" class="mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_status"><input type="hidden" name="id" value="<?= e($customer['id']) ?>"><button class="btn btn-sm btn-outline-secondary" type="submit"><?= $customer['status'] === 'active' ? 'Deactivate customer' : 'Activate customer' ?></button></form>
    </section>
    <section class="panel"><h2 class="section-title p-3 border-bottom m-0">PCB dispatch history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Dispatch</th><th>Date</th><th>PCB model/version</th><th>Quantity</th><th>Challan</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($dispatchHistory as $dispatch): ?><tr><td><?= e($dispatch['dispatch_reference']) ?></td><td><?= e($dispatch['dispatch_date']) ?></td><td><?= e($dispatch['pcb_versions']) ?></td><td><?= e($dispatch['quantity']) ?></td><td><?= e($dispatch['challan_number']) ?></td><td><?= e($dispatch['status']) ?></td></tr><?php endforeach; ?>
    <?php if ($dispatchHistory === []): ?><tr><td colspan="6" class="text-secondary p-3">No PCB dispatches are recorded for this customer.</td></tr><?php endif; ?>
    </tbody></table></div></section>
    <section class="panel mt-4"><h2 class="section-title p-3 border-bottom m-0">Customer record history</h2><div class="table-wrap"><table class="table"><thead><tr><th>Event</th><th>Details</th><th>Changed by</th><th>Date</th></tr></thead><tbody>
    <?php foreach ($customerHistory as $event): ?><tr><td><?= e($event['event_type']) ?></td><td><?= e($event['detail']) ?></td><td><?= e($event['changed_by']) ?></td><td><?= e($event['created_at']) ?></td></tr><?php endforeach; ?>
    <?php if ($customerHistory === []): ?><tr><td colspan="4" class="text-secondary p-3">No customer changes are recorded.</td></tr><?php endif; ?>
    </tbody></table></div></section>
<?php else: ?>
    <section class="panel p-4 mb-4"><h2 class="section-title mt-0">Add customer</h2><form method="post" class="row g-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="create">
        <div class="col-md-3"><label class="form-label">Customer code</label><input class="form-control" name="customer_code" maxlength="64" required></div><div class="col-md-5"><label class="form-label">Customer name</label><input class="form-control" name="name" maxlength="200" required></div><div class="col-md-4"><label class="form-label">Contact person</label><input class="form-control" name="contact_person" maxlength="150"></div>
        <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="phone" maxlength="50"></div><div class="col-md-3"><label class="form-label">Email</label><input class="form-control" name="email" type="email" maxlength="254"></div><div class="col-md-3"><label class="form-label">GST number</label><input class="form-control" name="gst_number" maxlength="30"></div><div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
        <div class="col-md-6"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2"></textarea></div><div class="col-md-6"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"></textarea></div>
        <div class="col-12"><button class="btn btn-primary" type="submit">Create customer</button></div>
    </form></section>
    <section class="panel"><form method="get" class="row g-2 p-3 border-bottom"><div class="col-md-8"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search customer code, name, contact, GST"></div><div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div><div class="col-md-2"><button class="btn btn-outline-secondary w-100" type="submit"><i class="bi bi-search"></i> Search</button></div></form>
        <div class="table-wrap"><table class="table"><thead><tr><th>Customer code</th><th>Name</th><th>Contact person</th><th>Phone</th><th>Email</th><th>GST</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($customers as $row): ?><tr><td><a class="text-success fw-semibold" href="?view=<?= e($row['id']) ?>"><?= e($row['customer_code']) ?></a></td><td><?= e($row['name']) ?></td><td><?= e($row['contact_person']) ?></td><td><?= e($row['phone']) ?></td><td><?= e($row['email']) ?></td><td><?= e($row['gst_number']) ?></td><td><?= e($row['status']) ?></td></tr><?php endforeach; ?>
        <?php if ($customers === []): ?><tr><td colspan="7" class="text-secondary p-3">No customers match. Enter actual customer information when available.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if ($total > $perPage): ?><nav class="d-flex justify-content-between p-3"><span><?= e(($page - 1) * $perPage + 1) ?>–<?= e(min($page * $perPage, $total)) ?> of <?= e($total) ?></span><span class="d-flex gap-2"><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page * $perPage < $total): ?><a class="btn btn-sm btn-outline-secondary" href="?q=<?= rawurlencode($search) ?>&status=<?= rawurlencode($statusFilter) ?>&page=<?= $page + 1 ?>">Next</a><?php endif; ?></span></nav><?php endif; ?>
    </section>
<?php endif; ?>
<?php render_layout_end(); ?>
