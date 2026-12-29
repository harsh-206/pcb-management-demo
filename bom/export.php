<?php
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_login();

$revisionId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($revisionId === false || $revisionId === null || $revisionId < 1) {
    http_response_code(404);
    exit('BOM revision not found.');
}
$query = $pdo->prepare(
    'SELECT m.name AS model_name, v.version_number, r.revision_number, r.effective_date,
            c.component_code, c.name AS component_name, i.component_part_number,
            i.required_quantity, i.remarks
     FROM bom_revisions r
     JOIN pcb_versions v ON v.id = r.pcb_version_id
     JOIN pcb_models m ON m.id = v.model_id
     LEFT JOIN bom_items i ON i.bom_revision_id = r.id
     LEFT JOIN components c ON c.id = i.component_id
     WHERE r.id = :id
     ORDER BY c.name, c.component_code'
);
$query->execute(['id' => $revisionId]);
$rows = $query->fetchAll();
if ($rows === []) {
    http_response_code(404);
    exit('BOM revision not found.');
}
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="bom-revision-' . (int) $revisionId . '.csv"');
header('Cache-Control: private, no-store');
$output = fopen('php://output', 'wb');
fputcsv($output, ['PCB Model', 'PCB Version', 'BOM Revision', 'Effective Date', 'Component ID', 'Component', 'Part Number', 'Required Quantity', 'Remarks']);
foreach ($rows as $row) {
    fputcsv($output, [
        $row['model_name'], $row['version_number'], $row['revision_number'], $row['effective_date'],
        $row['component_code'], $row['component_name'], $row['component_part_number'],
        $row['required_quantity'], $row['remarks'],
    ]);
}
fclose($output);
