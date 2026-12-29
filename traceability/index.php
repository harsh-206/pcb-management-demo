<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/traceability.php';
require_login();

$q = trim((string) ($_GET['q'] ?? ''));
$results = $q !== '' ? traceability_search($pdo, $q) : ['pcb_batches' => [], 'component_batches' => [], 'qc_reports' => []];
$totalMatches = count($results['pcb_batches']) + count($results['component_batches']) + count($results['qc_reports']);

render_layout_start('Traceability Search', 'traceability');
?>
<div class="page-heading">
    <div>
        <h1>Central Traceability Search</h1>
        <p>Search across the live database using any PCB serial, PCB batch, model/version, component reference/description, component lot, manufacturer, production order, dispatch reference, customer, or QC document.</p>
    </div>
</div>

<section class="panel p-3 mb-4">
    <form method="get" class="row g-2">
        <div class="col-md-10">
            <input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Search serial number, batch/lot, model/version, component, manufacturer, PO, dispatch, customer, or QC filename" autofocus>
        </div>
        <div class="col-md-2">
            <button class="btn btn-primary w-100" type="submit"><i class="bi bi-search me-1"></i>Search</button>
        </div>
    </form>
</section>

<?php if ($q === ''): ?>
    <section class="panel p-4 text-secondary">Enter any identifier above to inspect real database traceability chains.</section>
<?php elseif ($totalMatches === 0): ?>
    <section class="panel p-4 text-secondary">No matching PCB batches, component batches, or QC records found for <strong><?= e($q) ?></strong>.</section>
<?php else: ?>
    <?php if ($results['pcb_batches'] !== []): ?>
    <section class="panel mb-4">
        <h2 class="section-title p-3 border-bottom m-0">PCB Batch &amp; Serial Traceability (<?= count($results['pcb_batches']) ?>)</h2>
        <div class="p-3 d-grid gap-3">
            <?php foreach ($results['pcb_batches'] as $pb): ?>
                <div class="border rounded p-3">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                        <div>
                            <h3 class="h6 mb-1">
                                Batch <a class="text-success fw-semibold" href="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb&amp;batch=<?= e($pb['finished_pcb_batch_id']) ?>"><?= e($pb['batch_number']) ?></a>
                                · <?= e($pb['model_code']) ?> <?= e($pb['version_number']) ?> (<?= e($pb['model_name']) ?>)
                            </h3>
                            <div class="small text-secondary">
                                Source: <?= e($pb['source_type']) ?>
                                · Manufacturer: <?= $pb['manufacturer_name'] ? e($pb['manufacturer_name']) : '<span class="text-warning">Not linked</span>' ?>
                                · Accepted: <?= e($pb['quantity_accepted']) ?> · Available: <?= e($pb['available_quantity']) ?> · Dispatched: <?= e($pb['issued_quantity']) ?>
                            </div>
                        </div>
                        <?php if ($pb['qc_doc']): ?>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= e(APP_BASE) ?>/documents/download.php?id=<?= e($pb['qc_doc']['id']) ?>&amp;action=view" target="_blank"><i class="bi bi-file-earmark-check me-1"></i>View QC (<?= e($pb['qc_doc']['original_name']) ?>)</a>
                        <?php else: ?>
                            <span class="small text-secondary">QC: Not uploaded</span>
                        <?php endif; ?>
                    </div>
                    <div class="row g-2 small">
                        <div class="col-md-4"><strong>Production Order / BOM:</strong><br>
                            <?php if ($pb['production_order_id']): ?>
                                <a href="<?= e(APP_BASE) ?>/manufacturing/index.php?view=<?= e($pb['production_order_id']) ?>"><?= e($pb['order_number']) ?></a>
                                <?= $pb['bom_revision_number'] ? ' · BOM Rev ' . e($pb['bom_revision_number']) : '' ?>
                            <?php elseif ($pb['pcb_inward_id']): ?>
                                Supplier inward <a href="<?= e(APP_BASE) ?>/pcb_inward/index.php?view=<?= e($pb['pcb_inward_id']) ?>"><?= e($pb['inward_reference']) ?></a> (<?= e($pb['supplier_name']) ?>)
                            <?php else: ?>
                                <span class="text-warning">Not linked</span>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-4"><strong>PCB Serial Numbers:</strong><br>
                            <?php if ($pb['serials'] !== []): ?>
                                <?php foreach ($pb['serials'] as $sn): ?>
                                    <span class="badge bg-light text-dark border me-1 mb-1"><?= e($sn['serial_number']) ?> (<?= e($sn['status']) ?>)</span>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="text-warning">No serials recorded</span>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-4"><strong>Component Batches Used:</strong><br>
                            <?php if ($pb['component_batches'] !== []): ?>
                                <?php foreach ($pb['component_batches'] as $cb): ?>
                                    <div><a href="<?= e(APP_BASE) ?>/inventory/index.php?tab=components&amp;batch=<?= e($cb['component_batch_id']) ?>"><?= e($cb['component_code']) ?> · lot <?= e($cb['lot_number']) ?></a> (<?= e($cb['supplier_name']) ?> · <?= e($cb['inward_reference']) ?>)</div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="text-warning">No component batch usage linked</span>
                            <?php endif; ?>
                        </div>
                        <div class="col-12 border-top pt-2 mt-2"><strong>Dispatch / Return History:</strong>
                            <?php if ($pb['dispatches'] !== []): ?>
                                <?php foreach ($pb['dispatches'] as $disp): ?>
                                    <div class="mt-1">
                                        Dispatch <a href="<?= e(APP_BASE) ?>/dispatch/index.php?view=<?= e($disp['dispatch_id']) ?>"><?= e($disp['dispatch_reference']) ?></a>
                                        · <?= e($disp['dispatch_date']) ?> · Customer: <?= e($disp['customer_name']) ?>
                                        · Qty: <?= e($disp['quantity']) ?>
                                        <?= $disp['dispatched_serials'] ? ' · Serials: ' . e($disp['dispatched_serials']) : '' ?>
                                        <?= (float) $disp['returned_qty'] > 0 ? ' · Returned: ' . e($disp['returned_qty']) : '' ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="text-secondary">Not dispatched yet.</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($results['component_batches'] !== []): ?>
    <section class="panel mb-4">
        <h2 class="section-title p-3 border-bottom m-0">Component Batch Traceability (<?= count($results['component_batches']) ?>)</h2>
        <div class="p-3 d-grid gap-3">
            <?php foreach ($results['component_batches'] as $cb): ?>
                <div class="border rounded p-3">
                    <h3 class="h6 mb-1">
                        Lot <a class="text-success fw-semibold" href="<?= e(APP_BASE) ?>/inventory/index.php?tab=components&amp;batch=<?= e($cb['id']) ?>"><?= e($cb['lot_number'] ?: ('#' . $cb['id'])) ?></a>
                        · <?= e($cb['component_code']) ?> <?= $cb['reference'] ? '(' . e($cb['reference']) . ')' : '' ?> — <?= e($cb['description'] ?: $cb['component_name']) ?>
                    </h3>
                    <div class="small text-secondary mb-2">
                        Inward: <a href="<?= e(APP_BASE) ?>/material_inward/index.php?view=<?= e($cb['inward_id']) ?>"><?= e($cb['inward_reference']) ?></a>
                        · Supplier: <?= e($cb['supplier_name']) ?>
                        · Manufacturer: <?= e($cb['inward_manufacturer'] ?: $cb['component_manufacturer'] ?: 'Not linked') ?>
                        · Accepted: <?= e($cb['quantity_accepted']) ?> · Available: <?= e($cb['available_quantity']) ?> · Issued: <?= e($cb['issued_quantity']) ?>
                    </div>
                    <div class="row g-2 small">
                        <div class="col-md-6"><strong>Material Issues &amp; Production Orders:</strong><br>
                            <?php if ($cb['issues'] !== []): ?>
                                <?php foreach ($cb['issues'] as $iss): ?>
                                    <div>
                                        <a href="<?= e(APP_BASE) ?>/material_outward/index.php?view=<?= e($iss['outward_id']) ?>"><?= e($iss['outward_reference']) ?></a>
                                        · Issued <?= e($iss['quantity_issued']) ?> / Consumed <?= e($iss['quantity_consumed']) ?> / Returned <?= e($iss['quantity_returned']) ?> / Rejected <?= e($iss['quantity_rejected']) ?>
                                        <?php if ($iss['production_order_id']): ?>
                                            → <a href="<?= e(APP_BASE) ?>/manufacturing/index.php?view=<?= e($iss['production_order_id']) ?>"><?= e($iss['order_number']) ?></a>
                                        <?php else: ?>
                                            · <span class="text-warning">No production order linked</span>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="text-secondary">No material issues recorded for this batch.</span>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6"><strong>Used in PCB Batches / Serials / QC / Dispatch:</strong><br>
                            <?php if ($cb['used_in'] !== []): ?>
                                <?php foreach ($cb['used_in'] as $u): ?>
                                    <div>
                                        Serial <?= e($u['pcb_serial_number'] ?: $u['device_serial_number']) ?> (used <?= e($u['quantity_used']) ?>)
                                        <?php if ($u['finished_pcb_batch_id']): ?>
                                            → Batch <a href="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb&amp;batch=<?= e($u['finished_pcb_batch_id']) ?>"><?= e($u['pcb_batch_number']) ?></a> (<?= e($u['model_code']) ?> <?= e($u['version_number']) ?>)
                                        <?php endif; ?>
                                        <?php if ($u['qc_doc_id']): ?>
                                            · <a href="<?= e(APP_BASE) ?>/documents/download.php?id=<?= e($u['qc_doc_id']) ?>&amp;action=view" target="_blank">QC</a>
                                        <?php endif; ?>
                                        <?php if ($u['dispatch_id']): ?>
                                            · Dispatch <a href="<?= e(APP_BASE) ?>/dispatch/index.php?view=<?= e($u['dispatch_id']) ?>"><?= e($u['dispatch_reference']) ?></a>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="text-warning">No PCB serial consumption linked yet.</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($results['qc_reports'] !== []): ?>
    <section class="panel mb-4">
        <h2 class="section-title p-3 border-bottom m-0">Matching QC Documents (<?= count($results['qc_reports']) ?>)</h2>
        <div class="table-wrap"><table class="table mb-0"><thead><tr><th>Title</th><th>Model / Version</th><th>PCB Batch</th><th>Serial / PO</th><th>File</th></tr></thead><tbody>
        <?php foreach ($results['qc_reports'] as $qr): ?>
            <tr>
                <td><?= e($qr['title']) ?><div class="small text-secondary"><?= e($qr['remarks']) ?></div></td>
                <td><?= e($qr['model_code']) ?> <?= e($qr['version_number']) ?></td>
                <td><?php if ($qr['finished_pcb_batch_id']): ?><a href="<?= e(APP_BASE) ?>/inventory/index.php?tab=pcb&amp;batch=<?= e($qr['finished_pcb_batch_id']) ?>"><?= e($qr['batch_number']) ?></a><?php else: ?><span class="text-warning">Not linked</span><?php endif; ?></td>
                <td><?= e($qr['serial_number']) ?><?php if ($qr['production_order_id']): ?> · <a href="<?= e(APP_BASE) ?>/manufacturing/index.php?view=<?= e($qr['production_order_id']) ?>"><?= e($qr['order_number']) ?></a><?php endif; ?></td>
                <td><?php if ($qr['document_id']): ?><a href="<?= e(APP_BASE) ?>/documents/download.php?id=<?= e($qr['document_id']) ?>&amp;action=view" target="_blank">View</a> · <a href="<?= e(APP_BASE) ?>/documents/download.php?id=<?= e($qr['document_id']) ?>">Download</a> · <?= e($qr['original_name']) ?><?php else: ?><span class="text-secondary">No file</span><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    </section>
    <?php endif; ?>
<?php endif; ?>
<?php render_layout_end(); ?>
