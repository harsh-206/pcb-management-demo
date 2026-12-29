<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_once dirname(__DIR__) . '/includes/traceability.php';
require_login();

$q = trim((string) ($_GET['q'] ?? ''));
$params = [];
$where = ' WHERE TRUE';
if ($q !== '') {
    $where = " WHERE (r.title ILIKE :q OR COALESCE(r.serial_number,'') ILIKE :q OR COALESCE(r.remarks,'') ILIKE :q OR m.model_code ILIKE :q OR v.version_number ILIKE :q OR b.batch_number ILIKE :q OR po.order_number ILIKE :q OR c.reference ILIKE :q OR c.description ILIKE :q OR c.manufacturer_part_number ILIKE :q OR l.reference_value ILIKE :q OR d.original_name ILIKE :q)";
    $params['q'] = '%' . $q . '%';
}

$sql = "SELECT r.*, m.model_code, v.version_number, b.batch_number, po.order_number,
               c.reference AS component_reference, c.manufacturer_part_number AS component_mpn, c.description AS component_description,
               l.source_sheet, l.reference_value AS bom_reference, l.description AS bom_description
          FROM qc_reports r
          LEFT JOIN pcb_models m ON m.id = r.pcb_model_id
          LEFT JOIN pcb_versions v ON v.id = r.pcb_version_id
          LEFT JOIN finished_pcb_batches b ON b.id = r.finished_pcb_batch_id
          LEFT JOIN production_orders po ON po.id = r.production_order_id
          LEFT JOIN components c ON c.id = r.component_id
          LEFT JOIN bom_import_lines l ON l.id = r.bom_import_line_id
          LEFT JOIN documents d ON d.entity_type = 'qc_inspection' AND d.entity_id = r.id
          $where
         GROUP BY r.id, m.model_code, v.version_number, b.batch_number, po.order_number,
                  c.reference, c.manufacturer_part_number, c.description,
                  l.source_sheet, l.reference_value, l.description
         ORDER BY r.updated_at DESC, r.id DESC";
$st = $pdo->prepare($sql);
$st->execute($params);
$reports = $st->fetchAll();

render_layout_start('Quality Control', 'quality_control');
?>
<div class="page-heading">
    <div>
        <h1>Quality Control</h1>
        <p>Current QC documents uploaded from PCB Inventory with automatic model, version, batch, serial, production order, and component batch traceability.</p>
    </div>
</div>
<section class="panel">
    <form method="get" class="row g-2 p-3 border-bottom">
        <div class="col-md-10">
            <input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Search title, filename, model, version, batch, serial, production order or component">
        </div>
        <div class="col-md-2">
            <button class="btn btn-outline-secondary w-100" type="submit">Search</button>
        </div>
    </form>
    <div class="table-wrap">
        <table class="table mb-0">
            <thead>
                <tr>
                    <th>Title</th>
                    <th>Model / version</th>
                    <th>Batch</th>
                    <th>Serial / production</th>
                    <th>Related Component / BOM</th>
                    <th>Document</th>
                    <th>Updated</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reports as $r):
                    $ds = $pdo->prepare("SELECT id, original_name, created_at FROM documents WHERE entity_type='qc_inspection' AND entity_id=:id ORDER BY created_at DESC, id DESC");
                    $ds->execute(['id' => $r['id']]);
                    $docs = $ds->fetchAll();
                ?>
                <tr>
                    <td>
                        <?= e($r['title']) ?>
                        <?php if ($r['remarks']): ?>
                            <div class="small text-secondary"><?= e($r['remarks']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><?= e($r['model_code']) ?> <?= e($r['version_number']) ?></td>
                    <td>
                        <?php if ($r['finished_pcb_batch_id']): ?>
                            <a class="text-success fw-semibold" href="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb&amp;batch=<?= e($r['finished_pcb_batch_id']) ?>"><?= e($r['batch_number']) ?></a>
                        <?php else: ?>
                            <span class="text-secondary small">Not linked</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?= e($r['serial_number']) ?>
                        <?php if ($r['production_order_id']): ?>
                            <div class="small"><a href="<?= e(APP_BASE) ?>/manufacturing/index.php?view=<?= e($r['production_order_id']) ?>"><?= e($r['order_number']) ?></a></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?= e($r['component_reference']) ?> <?= e($r['component_mpn']) ?>
                        <?php if ($r['bom_reference']): ?><div class="small text-secondary"><?= e($r['bom_reference']) ?></div><?php endif; ?>
                    </td>
                    <td>
                        <?php foreach ($docs as $d): ?>
                            <div><?= e($d['original_name']) ?></div>
                        <?php endforeach; ?>
                        <?php if ($docs === []): ?><span class="text-secondary small">No file</span><?php endif; ?>
                    </td>
                    <td class="text-nowrap"><?= e($r['updated_at'] ?: $r['created_at']) ?></td>
                    <td class="text-nowrap">
                        <?php foreach ($docs as $d): ?>
                            <a class="btn btn-sm btn-outline-secondary me-1" href="<?= e(APP_BASE) ?>/documents/download.php?id=<?= e($d['id']) ?>&amp;action=view" target="_blank">View</a>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= e(APP_BASE) ?>/documents/download.php?id=<?= e($d['id']) ?>">Download</a>
                        <?php endforeach; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$reports): ?>
                    <tr><td colspan="8" class="text-secondary p-3">No QC documents uploaded. Upload QC documents from the Available stock by PCB model and version table in <a href="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb">PCB Inventory</a>.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php render_layout_end(); ?>
