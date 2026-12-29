<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_login();
$isAdmin = true; // Employees share full operational permissions with Admin.

$reports = [
    'component_stock' => ['title' => 'Component stock', 'sql' => <<<'SQL'
SELECT c.component_code,c.name,c.unit,COALESCE(sum(b.available_quantity),0) AS available_quantity,
       COALESCE(sum(b.reserved_quantity),0) AS reserved_quantity,COALESCE(sum(b.issued_quantity),0) AS issued_quantity,
       COALESCE(sum(b.rejected_quantity),0) AS rejected_quantity
FROM components c LEFT JOIN inventory_batches b ON b.component_id=c.id AND b.received_date BETWEEN :date_from AND :date_to
GROUP BY c.id ORDER BY c.component_code
SQL
    ],
    'finished_pcb_stock' => ['title' => 'Finished PCB stock', 'sql' => <<<'SQL'
SELECT m.model_code,v.version_number,b.batch_number,b.source_type,b.quantity_accepted,b.available_quantity,
       b.reserved_quantity,b.issued_quantity,b.rejected_quantity,b.is_qc_released,u.symbol AS unit,
       COALESCE(s.name,po.order_number) AS source_reference
FROM finished_pcb_batches b JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
LEFT JOIN units_of_measure u ON u.id=b.unit_id LEFT JOIN suppliers s ON s.id=b.supplier_id
LEFT JOIN production_order_items oi ON oi.id=b.production_order_item_id LEFT JOIN production_orders po ON po.id=oi.production_order_id
WHERE b.received_date BETWEEN :date_from AND :date_to ORDER BY m.model_code,v.version_number,b.received_date,b.batch_number
SQL
    ],
    'batch_lot_stock' => ['title' => 'Batch / lot-wise stock', 'sql' => <<<'SQL'
SELECT 'component' AS stock_type,c.component_code AS item,b.lot_number AS batch,b.received_date,b.available_quantity,b.reserved_quantity,b.issued_quantity,b.unit,NULL::text AS location_code
FROM inventory_batches b JOIN components c ON c.id=b.component_id
WHERE b.received_date BETWEEN :component_from AND :component_to
UNION ALL
SELECT 'finished_pcb',m.model_code || ' ' || v.version_number,b.batch_number,b.received_date,b.available_quantity,b.reserved_quantity,b.issued_quantity,u.symbol,NULL::text
FROM finished_pcb_batches b JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
LEFT JOIN units_of_measure u ON u.id=b.unit_id
WHERE b.received_date BETWEEN :pcb_from AND :pcb_to ORDER BY received_date,item,batch
SQL
    ],
    'supplier_inward' => ['title' => 'Supplier-wise inward', 'sql' => <<<'SQL'
SELECT s.supplier_code,s.name AS supplier,i.reference_number,i.received_date,c.component_code,c.name AS component,
       i.quantity_received,i.accepted_quantity,i.rejected_quantity,i.unit,i.status
FROM material_inward i JOIN suppliers s ON s.id=i.supplier_id JOIN components c ON c.id=i.component_id
WHERE i.received_date BETWEEN :date_from AND :date_to ORDER BY s.name,i.received_date DESC
SQL
    ],
    'component_inward' => ['title' => 'Component inward register', 'sql' => <<<'SQL'
SELECT i.reference_number,i.received_date,s.name AS supplier,c.component_code,c.name AS component,
       i.supplier_lot_number,i.quantity_received,i.accepted_quantity,i.rejected_quantity,i.unit,i.status,u.name AS created_by
FROM material_inward i JOIN suppliers s ON s.id=i.supplier_id JOIN components c ON c.id=i.component_id JOIN users u ON u.id=i.created_by
WHERE i.received_date BETWEEN :date_from AND :date_to ORDER BY i.received_date DESC,i.id DESC
SQL
    ],
    'pcb_inward' => ['title' => 'PCB inward register', 'sql' => <<<'SQL'
SELECT r.reference_number,r.received_date,s.name AS supplier,m.model_code,v.version_number,d.batch_number,
       d.quantity_received,d.accepted_quantity,d.rejected_quantity,u.symbol AS unit,d.inspection_status,r.status
FROM pcb_inward_register r JOIN suppliers s ON s.id=r.supplier_id JOIN inward_item_details d ON d.pcb_inward_id=r.id
JOIN pcb_versions v ON v.id=d.pcb_version_id JOIN pcb_models m ON m.id=v.model_id LEFT JOIN units_of_measure u ON u.id=d.unit_id
WHERE r.received_date BETWEEN :date_from AND :date_to ORDER BY r.received_date DESC,r.id DESC
SQL
    ],
    'material_outward' => ['title' => 'Material outward register', 'sql' => <<<'SQL'
SELECT o.reference_number,o.requested_date,c.component_code,c.name AS component,o.quantity_requested,o.quantity_issued,c.unit,
       o.production_reference,po.order_number,o.status,creator.name AS requested_by,approver.name AS approved_by
FROM material_outward o JOIN components c ON c.id=o.component_id JOIN users creator ON creator.id=o.requested_by
LEFT JOIN users approver ON approver.id=o.decided_by LEFT JOIN production_orders po ON po.id=o.production_order_id
WHERE o.requested_date BETWEEN :date_from AND :date_to ORDER BY o.requested_date DESC,o.id DESC
SQL
    ],
    'pcb_dispatch' => ['title' => 'PCB dispatch register', 'sql' => <<<'SQL'
SELECT d.dispatch_reference,d.dispatch_date,c.customer_code,c.name AS customer,m.model_code,v.version_number,
       b.batch_number,i.quantity,u.symbol AS unit,d.challan_number,d.transport_details,d.status
FROM pcb_dispatch_register d JOIN customers c ON c.id=d.customer_id JOIN pcb_dispatch_items i ON i.pcb_dispatch_id=d.id
JOIN finished_pcb_batches b ON b.id=i.finished_pcb_batch_id JOIN pcb_versions v ON v.id=i.pcb_version_id
JOIN pcb_models m ON m.id=v.model_id JOIN units_of_measure u ON u.id=i.unit_id
WHERE d.dispatch_date BETWEEN :date_from AND :date_to ORDER BY d.dispatch_date DESC,d.id DESC
SQL
    ],
    'customer_dispatch' => ['title' => 'Customer-wise dispatch', 'sql' => <<<'SQL'
SELECT c.customer_code,c.name AS customer,d.dispatch_reference,d.dispatch_date,m.model_code,v.version_number,
       b.batch_number,i.quantity,u.symbol AS unit,d.challan_number,d.status
FROM customers c JOIN pcb_dispatch_register d ON d.customer_id=c.id JOIN pcb_dispatch_items i ON i.pcb_dispatch_id=d.id
JOIN finished_pcb_batches b ON b.id=i.finished_pcb_batch_id JOIN pcb_versions v ON v.id=i.pcb_version_id
JOIN pcb_models m ON m.id=v.model_id JOIN units_of_measure u ON u.id=i.unit_id
WHERE d.dispatch_date BETWEEN :date_from AND :date_to ORDER BY c.name,d.dispatch_date DESC
SQL
    ],
    'rejected_component' => ['title' => 'Rejected component report', 'sql' => <<<'SQL'
SELECT r.rejected_date,c.component_code,c.name AS component,s.name AS supplier,r.lot_number,i.reference_number,
       r.rejected_quantity,r.replacement_received_quantity,r.scrapped_quantity,r.inspection_reference,r.status,r.reason
FROM rejected_materials r JOIN components c ON c.id=r.component_id JOIN suppliers s ON s.id=r.supplier_id
JOIN material_inward i ON i.id=r.inward_id WHERE r.rejected_date BETWEEN :date_from AND :date_to
ORDER BY r.rejected_date DESC,r.id DESC
SQL
    ],
    'rejected_pcb' => ['title' => 'Rejected PCB report', 'sql' => <<<'SQL'
SELECT r.rejected_date,m.model_code,v.version_number,COALESCE(b.batch_number,d.batch_number) AS batch,
       s.name AS supplier,r.rejected_quantity,r.replacement_received_quantity,r.scrapped_quantity,
       r.inspection_reference,r.status,r.reason
FROM rejected_pcb_register r JOIN pcb_versions v ON v.id=r.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
LEFT JOIN finished_pcb_batches b ON b.id=r.finished_pcb_batch_id LEFT JOIN inward_item_details d ON d.id=r.pcb_inward_item_id
LEFT JOIN suppliers s ON s.id=r.supplier_id WHERE r.rejected_date BETWEEN :date_from AND :date_to
ORDER BY r.rejected_date DESC,r.id DESC
SQL
    ],
    'production_orders' => ['title' => 'Production order report', 'sql' => <<<'SQL'
SELECT o.order_number,o.status,o.planned_start_date,o.planned_completion_date,o.actual_start_at,o.actual_completion_at,
       m.model_code,v.version_number,r.revision_number,i.quantity_planned,i.quantity_completed,u.symbol AS unit,
       creator.name AS created_by,approver.name AS approved_by
FROM production_orders o JOIN production_order_items i ON i.production_order_id=o.id
JOIN pcb_versions v ON v.id=i.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
LEFT JOIN bom_revisions r ON r.id=i.bom_revision_id LEFT JOIN units_of_measure u ON u.id=i.unit_id
JOIN users creator ON creator.id=o.created_by LEFT JOIN users approver ON approver.id=o.approved_by
WHERE o.created_at::date BETWEEN :date_from AND :date_to ORDER BY o.created_at DESC,o.id DESC
SQL
    ],
    'manufacturing' => ['title' => 'Manufacturing output report', 'sql' => <<<'SQL'
SELECT b.received_date AS manufacturing_date,b.batch_number,m.model_code,v.version_number,b.quantity_accepted,
       b.available_quantity,b.reserved_quantity,b.issued_quantity,b.is_qc_released,o.order_number
FROM finished_pcb_batches b JOIN production_order_items i ON i.id=b.production_order_item_id
JOIN production_orders o ON o.id=i.production_order_id JOIN pcb_versions v ON v.id=b.pcb_version_id
JOIN pcb_models m ON m.id=v.model_id WHERE b.source_type='manufactured'
AND b.received_date BETWEEN :date_from AND :date_to ORDER BY b.received_date DESC,b.id DESC
SQL
    ],
    'device_serials' => ['title' => 'Device serial number report', 'sql' => <<<'SQL'
SELECT d.device_serial_number,d.manufacturing_date,d.status,operator.name AS operator,
       o.order_number,m.model_code,v.version_number,d.registered_at
FROM device_serial_number_register d LEFT JOIN users operator ON operator.id=d.operator_id
LEFT JOIN production_order_items i ON i.id=d.production_order_item_id LEFT JOIN production_orders o ON o.id=i.production_order_id
LEFT JOIN pcb_versions v ON v.id=i.pcb_version_id LEFT JOIN pcb_models m ON m.id=v.model_id
WHERE COALESCE(d.manufacturing_date,d.registered_at::date) BETWEEN :date_from AND :date_to
ORDER BY d.registered_at DESC,d.id DESC
SQL
    ],
    'component_traceability' => ['title' => 'Device component batch traceability', 'sql' => <<<'SQL'
SELECT d.device_serial_number,d.manufacturing_date,o.order_number,m.model_code,v.version_number,r.revision_number,
    c.component_code,c.name AS component,s.name AS supplier,b.lot_number,mi.reference_number AS inward_reference,
    u.quantity_used,issue.quantity_issued,issue.quantity_consumed
FROM device_component_batch_usage u JOIN device_serial_number_register d ON d.id=u.device_serial_id
JOIN production_order_items oi ON oi.id=d.production_order_item_id JOIN production_orders o ON o.id=oi.production_order_id
JOIN pcb_versions v ON v.id=oi.pcb_version_id JOIN pcb_models m ON m.id=v.model_id LEFT JOIN bom_revisions r ON r.id=oi.bom_revision_id
JOIN components c ON c.id=u.component_id JOIN inventory_batches b ON b.id=u.component_batch_id
JOIN suppliers s ON s.id=b.supplier_id JOIN material_inward mi ON mi.id=b.inward_id
JOIN material_issue_items issue ON issue.id=u.material_issue_item_id
WHERE COALESCE(d.manufacturing_date,d.registered_at::date) BETWEEN :date_from AND :date_to
ORDER BY d.device_serial_number,c.component_code,b.received_date,b.id
SQL
    ],
    'reverse_traceability' => ['title' => 'Reverse component batch traceability', 'sql' => <<<'SQL'
SELECT b.id AS component_batch_id,b.lot_number,s.name AS supplier,mi.reference_number,d.device_serial_number,
       d.manufacturing_date,o.order_number,m.model_code,v.version_number,c.component_code,c.name AS component,u.quantity_used
FROM inventory_batches b JOIN suppliers s ON s.id=b.supplier_id JOIN material_inward mi ON mi.id=b.inward_id
JOIN components c ON c.id=b.component_id JOIN device_component_batch_usage u ON u.component_batch_id=b.id
JOIN device_serial_number_register d ON d.id=u.device_serial_id LEFT JOIN production_order_items oi ON oi.id=d.production_order_item_id
LEFT JOIN production_orders o ON o.id=oi.production_order_id LEFT JOIN pcb_versions v ON v.id=oi.pcb_version_id LEFT JOIN pcb_models m ON m.id=v.model_id
WHERE b.received_date BETWEEN :date_from AND :date_to AND (:batch_id=0 OR b.id=:batch_id)
ORDER BY b.id,d.device_serial_number
SQL
    ],
    'pcb_serial_traceability' => ['title' => 'PCB serial traceability', 'sql' => <<<'SQL'
SELECT ps.serial_number AS pcb_serial,b.batch_number,m.model_code,v.version_number,
       po.order_number,COALESCE(po.manufacturer_name,b.manufacturer_name) AS manufacturer,
       br.revision_number,c.component_code,c.name AS component,s.name AS supplier,
       ib.lot_number,mi.reference_number AS inward_reference,oa.quantity_issued,
       dr.dispatch_reference,dr.dispatch_date
FROM pcb_serial_numbers ps
JOIN finished_pcb_batches b ON b.id=ps.finished_pcb_batch_id
JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
LEFT JOIN production_order_items oi ON oi.id=b.production_order_item_id
LEFT JOIN production_orders po ON po.id=oi.production_order_id
LEFT JOIN bom_revisions br ON br.id=oi.bom_revision_id
LEFT JOIN dispatch_serial_number_details ds ON ds.pcb_serial_number_id=ps.id
LEFT JOIN pcb_dispatch_items di ON di.id=ds.pcb_dispatch_item_id
LEFT JOIN pcb_dispatch_register dr ON dr.id=di.pcb_dispatch_id
LEFT JOIN device_serial_number_register dsr ON dsr.pcb_serial_number_id=ps.id
LEFT JOIN device_component_batch_usage u ON u.device_serial_id=dsr.id
LEFT JOIN components c ON c.id=u.component_id LEFT JOIN inventory_batches ib ON ib.id=u.component_batch_id
LEFT JOIN suppliers s ON s.id=ib.supplier_id LEFT JOIN material_inward mi ON mi.id=ib.inward_id
LEFT JOIN material_issue_items miit ON miit.id=u.material_issue_item_id
LEFT JOIN outward_allocations oa ON oa.material_issue_item_id=miit.id AND oa.batch_id=ib.id
WHERE (:serial_search='' OR ps.serial_number ILIKE '%'||:serial_search||'%')
  AND b.received_date BETWEEN :date_from AND :date_to
ORDER BY ps.serial_number,c.component_code
SQL
    ],
    'component_batch_traceability' => ['title' => 'Component batch traceability', 'sql' => <<<'SQL'
SELECT ib.lot_number,c.component_code,c.name AS component,c.manufacturer_part_number,
       s.name AS supplier,mi.reference_number AS inward_reference,ib.received_date,
       ib.quantity_accepted,ib.issued_quantity,ib.available_quantity,
       po.order_number,COALESCE(po.manufacturer_name,mo.manufacturer_name) AS manufacturer,
       b.batch_number,ps.serial_number,dr.dispatch_reference,dr.dispatch_date
FROM inventory_batches ib
JOIN components c ON c.id=ib.component_id JOIN suppliers s ON s.id=ib.supplier_id
JOIN material_inward mi ON mi.id=ib.inward_id
LEFT JOIN outward_allocations oa ON oa.batch_id=ib.id
LEFT JOIN material_issue_items miit ON miit.id=oa.material_issue_item_id
LEFT JOIN material_outward mo ON mo.id=oa.outward_id
LEFT JOIN production_orders po ON po.id=mo.production_order_id
LEFT JOIN production_order_items oi ON oi.production_order_id=po.id
LEFT JOIN finished_pcb_batches b ON b.production_order_item_id=oi.id
LEFT JOIN pcb_serial_numbers ps ON ps.finished_pcb_batch_id=b.id
LEFT JOIN dispatch_serial_number_details ds ON ds.pcb_serial_number_id=ps.id
LEFT JOIN pcb_dispatch_items di ON di.id=ds.pcb_dispatch_item_id
LEFT JOIN pcb_dispatch_register dr ON dr.id=di.pcb_dispatch_id
WHERE (:batch_search='' OR ib.lot_number ILIKE '%'||:batch_search||'%'
   OR c.component_code ILIKE '%'||:batch_search||'%'
   OR c.manufacturer_part_number ILIKE '%'||:batch_search||'%')
  AND ib.received_date BETWEEN :date_from AND :date_to
ORDER BY ib.received_date DESC,ib.lot_number,ps.serial_number
SQL
    ],
    'qc_document_search' => ['title' => 'QC and component document search', 'sql' => <<<'SQL'
SELECT d.original_name,d.mime_type,d.file_size,d.entity_type,d.entity_id,d.revision_number,
       d.created_at,u.name AS uploaded_by
FROM documents d JOIN users u ON u.id=d.uploaded_by
WHERE (:document_search='' OR d.original_name ILIKE '%'||:document_search||'%')
  AND d.created_at::date BETWEEN :date_from AND :date_to
ORDER BY d.created_at DESC,d.id DESC
SQL
    ],
    'qc_inspections' => ['title' => 'QC inspection report', 'sql' => <<<'SQL'
SELECT i.inspection_reference,s.name AS stage,s.subject_scope,i.status,i.inspected_at,inspector.name AS inspector,
       t.test_code,t.name AS test,r.result_status,r.measured_value,t.measurement_unit,r.remarks
FROM qc_inspections i JOIN qc_inspection_stages s ON s.id=i.stage_id
LEFT JOIN users inspector ON inspector.id=i.inspector_id LEFT JOIN qc_inspection_results r ON r.inspection_id=i.id
LEFT JOIN qc_test_templates t ON t.id=r.test_template_id
WHERE COALESCE(i.inspected_at::date,i.created_at::date) BETWEEN :date_from AND :date_to
ORDER BY i.created_at DESC,i.id DESC,t.sequence_number
SQL
    ],
    'final_inspections' => ['title' => 'Final device inspection report', 'sql' => <<<'SQL'
SELECT d.device_serial_number,o.order_number,m.model_code,v.version_number,i.inspection_reference,
       i.status AS inspection_status,i.inspected_at,inspector.name AS inspector,t.name AS test,r.result_status,r.measured_value,t.measurement_unit
FROM qc_inspections i JOIN qc_inspection_stages s ON s.id=i.stage_id AND s.subject_scope='final_device'
JOIN device_serial_number_register d ON d.id=i.device_serial_id LEFT JOIN production_order_items oi ON oi.id=d.production_order_item_id
LEFT JOIN production_orders o ON o.id=oi.production_order_id LEFT JOIN pcb_versions v ON v.id=oi.pcb_version_id LEFT JOIN pcb_models m ON m.id=v.model_id
LEFT JOIN users inspector ON inspector.id=i.inspector_id LEFT JOIN qc_inspection_results r ON r.inspection_id=i.id
LEFT JOIN qc_test_templates t ON t.id=r.test_template_id
WHERE COALESCE(i.inspected_at::date,i.created_at::date) BETWEEN :date_from AND :date_to
ORDER BY i.created_at DESC,d.device_serial_number,t.sequence_number
SQL
    ],
    'stock_movements' => ['title' => 'Stock movement history', 'sql' => <<<'SQL'
SELECT x.movement_at,x.stock_type,x.movement_type,x.batch_reference,x.quantity,x.reference_type,x.reference_id,
       x.reason,x.performed_by,x.approved_by
FROM (
    SELECT sm.created_at AS movement_at,'component' AS stock_type,sm.movement_type,
           c.component_code || ' · ' || COALESCE(b.lot_number,'') AS batch_reference,sm.quantity,sm.reference_type,sm.reference_id,
           sm.reason,p.name AS performed_by,a.name AS approved_by
    FROM stock_movements sm JOIN inventory_batches b ON b.id=sm.batch_id JOIN components c ON c.id=sm.component_id
    JOIN users p ON p.id=sm.performed_by LEFT JOIN users a ON a.id=sm.approved_by
    UNION ALL
    SELECT fm.created_at,'finished_pcb',fm.movement_type,m.model_code || ' ' || v.version_number || ' · ' || b.batch_number,
           fm.quantity,fm.reference_type,fm.reference_id,fm.reason,p.name,a.name
    FROM finished_pcb_stock_movements fm JOIN finished_pcb_batches b ON b.id=fm.finished_pcb_batch_id
    JOIN pcb_versions v ON v.id=b.pcb_version_id JOIN pcb_models m ON m.id=v.model_id
    JOIN users p ON p.id=fm.performed_by LEFT JOIN users a ON a.id=fm.approved_by
) x
WHERE x.movement_at::date BETWEEN :date_from AND :date_to ORDER BY x.movement_at DESC
SQL
    ],
    'user_activity' => ['title' => 'User activity and approvals', 'admin' => true, 'sql' => <<<'SQL'
SELECT l.created_at,l.action,l.module,l.description,u.name,u.username
FROM activity_logs l LEFT JOIN users u ON u.id=l.user_id
WHERE l.created_at::date BETWEEN :date_from AND :date_to ORDER BY l.created_at DESC,l.id DESC
SQL
    ],
];

$reportId = (string) ($_GET['report'] ?? 'component_stock');
if (!isset($reports[$reportId])) $reportId = 'component_stock';
$report = $reports[$reportId];
if (($report['admin'] ?? false) && (current_user()['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('You do not have permission to access this report.');
}
$dateFrom = trim((string) ($_GET['date_from'] ?? date('Y-m-01')));
$dateTo = trim((string) ($_GET['date_to'] ?? date('Y-m-d')));
$from = DateTime::createFromFormat('!Y-m-d', $dateFrom);
$to = DateTime::createFromFormat('!Y-m-d', $dateTo);
if (!$from || $from->format('Y-m-d') !== $dateFrom || !$to || $to->format('Y-m-d') !== $dateTo || $dateTo < $dateFrom) {
    $dateFrom = date('Y-m-01');
    $dateTo = date('Y-m-d');
}
$batchId = max(0, (int) ($_GET['batch_id'] ?? 0));
$serialSearch = trim((string) ($_GET['serial_search'] ?? ''));
$batchSearch = trim((string) ($_GET['batch_search'] ?? ''));
$documentSearch = trim((string) ($_GET['document_search'] ?? ''));
$params = ['date_from' => $dateFrom, 'date_to' => $dateTo];
if ($reportId === 'batch_lot_stock') $params = ['component_from' => $dateFrom, 'component_to' => $dateTo, 'pcb_from' => $dateFrom, 'pcb_to' => $dateTo];
if ($reportId === 'reverse_traceability') $params['batch_id'] = $batchId;
if ($reportId === 'pcb_serial_traceability') $params['serial_search'] = $serialSearch;
if ($reportId === 'component_batch_traceability') $params['batch_search'] = $batchSearch;
if ($reportId === 'qc_document_search') $params['document_search'] = $documentSearch;
$count = $pdo->prepare('SELECT count(*) FROM (' . $report['sql'] . ') report_rows');
$count->execute($params);
$total = (int) $count->fetchColumn();
$export = (string) ($_GET['export'] ?? '') === 'csv';
if ($export) {
    $query = $pdo->prepare($report['sql']);
    $query->execute($params);
    $rows = $query->fetchAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $reportId . '-' . $dateFrom . '-to-' . $dateTo . '.csv"');
    header('Cache-Control: private, no-store');
    $output = fopen('php://output', 'wb');
    if ($rows !== []) {
        fputcsv($output, array_keys($rows[0]));
        foreach ($rows as $row) fputcsv($output, array_values($row));
    }
    fclose($output);
    exit;
}
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 100;
$query = $pdo->prepare($report['sql'] . ' LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $query->bindValue(':' . $key, $value);
$query->bindValue(':limit', $perPage, PDO::PARAM_INT);
$query->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$query->execute();
$rows = $query->fetchAll();
$columns = $rows === [] ? [] : array_keys($rows[0]);
$reverseBatches = $pdo->query('SELECT id,lot_number FROM inventory_batches ORDER BY received_date DESC,id DESC LIMIT 500')->fetchAll();
render_layout_start('Reports', 'reports');
?>
<div class="page-heading"><div><h1>Reports</h1><p>Operational registers and traceability from live PostgreSQL records.</p></div><a class="btn btn-outline-secondary" href="?report=<?= e($reportId) ?>&date_from=<?= e($dateFrom) ?>&date_to=<?= e($dateTo) ?>&batch_id=<?= e($batchId) ?>&export=csv"><i class="bi bi-download me-1"></i>Export CSV</a></div>
<section class="panel p-3 mb-4"><form method="get" class="row g-3 align-items-end"><div class="col-md-4"><label class="form-label">Report</label><select class="form-select" name="report"><?php foreach($reports as $key=>$option): if(($option['admin']??false)&&!$isAdmin) continue; ?><option value="<?=e($key)?>" <?=$reportId===$key?'selected':''?>><?=e($option['title'])?></option><?php endforeach; ?></select></div><div class="col-md-2"><label class="form-label">From</label><input class="form-control" type="date" name="date_from" value="<?=e($dateFrom)?>" required></div><div class="col-md-2"><label class="form-label">To</label><input class="form-control" type="date" name="date_to" value="<?=e($dateTo)?>" required></div><?php if($reportId==='reverse_traceability'): ?><div class="col-md-2"><label class="form-label">Component batch</label><select class="form-select" name="batch_id"><option value="0">All batches</option><?php foreach($reverseBatches as $batch): ?><option value="<?=e($batch['id'])?>" <?=(int)$batch['id']===$batchId?'selected':''?>><?=e($batch['lot_number'])?:'Batch '.$batch['id']?></option><?php endforeach; ?></select></div><?php endif; ?><?php if($reportId==='pcb_serial_traceability'): ?><div class="col-md-2"><label class="form-label">PCB serial</label><input class="form-control" name="serial_search" value="<?=e($serialSearch)?>"></div><?php endif; ?><?php if($reportId==='component_batch_traceability'): ?><div class="col-md-2"><label class="form-label">Batch / component</label><input class="form-control" name="batch_search" value="<?=e($batchSearch)?>"></div><?php endif; ?><?php if($reportId==='qc_document_search'): ?><div class="col-md-2"><label class="form-label">Document name</label><input class="form-control" name="document_search" value="<?=e($documentSearch)?>"></div><?php endif; ?><div class="col-md-2"><button class="btn btn-primary w-100" type="submit">Run report</button></div></form></section>
<section class="panel"><div class="d-flex justify-content-between align-items-center p-3 border-bottom"><h2 class="section-title m-0"><?=e($report['title'])?></h2><span class="small text-secondary"><?=e($total)?> rows</span></div><?php if($columns===[]): ?><div class="empty-state"><span class="empty-state-icon"><i class="bi bi-bar-chart"></i></span><div><strong>No records in this range</strong><span>Choose another date range or report.</span></div></div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><?php foreach($columns as $column): ?><th><?=e(str_replace('_',' ',$column))?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($rows as $row): ?><tr><?php foreach($columns as $column): ?><td><?=e($row[$column])?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php if($total>$perPage): ?><nav class="d-flex justify-content-between p-3"><span><?=e(($page-1)*$perPage+1)?>–<?=e(min($page*$perPage,$total))?> of <?=e($total)?></span><span class="d-flex gap-2"><?php if($page>1): ?><a class="btn btn-sm btn-outline-secondary" href="?report=<?=e($reportId)?>&date_from=<?=e($dateFrom)?>&date_to=<?=e($dateTo)?>&batch_id=<?=e($batchId)?>&page=<?=$page-1?>">Previous</a><?php endif; ?><?php if($page*$perPage<$total): ?><a class="btn btn-sm btn-outline-secondary" href="?report=<?=e($reportId)?>&date_from=<?=e($dateFrom)?>&date_to=<?=e($dateTo)?>&batch_id=<?=e($batchId)?>&page=<?=$page+1?>">Next</a><?php endif; ?></span></nav><?php endif; ?></section>
<?php render_layout_end(); ?>
