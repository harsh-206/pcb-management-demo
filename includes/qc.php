<?php
require_once __DIR__ . '/bootstrap.php';

function qc_scope_has_required_stages(PDO $pdo, string $scope): bool
{
    $query = $pdo->prepare(
        'SELECT EXISTS (
            SELECT 1 FROM qc_inspection_stages s
            JOIN qc_test_templates t ON t.stage_id=s.id
            WHERE s.subject_scope=:scope AND s.is_active=TRUE AND t.is_active=TRUE AND t.is_required=TRUE
        )'
    );
    $query->execute(['scope' => $scope]);
    return in_array($query->fetchColumn(), [true, 1, '1', 't', 'true'], true);
}

function require_qc_release(PDO $pdo, string $scope, string $subjectColumn, int $subjectId): void
{
    $allowedColumns = [
        'component_inward' => 'component_inward_id',
        'pcb_inward' => 'pcb_inward_id',
        'in_process' => 'production_order_item_id',
        'finished_pcb' => 'finished_pcb_batch_id',
        'final_device' => 'device_serial_id',
    ];
    if (!isset($allowedColumns[$scope]) || $allowedColumns[$scope] !== $subjectColumn) {
        throw new LogicException('Invalid QC subject scope.');
    }
    $query = $pdo->prepare(
        'SELECT s.name
         FROM qc_inspection_stages s
         WHERE s.subject_scope=:scope AND s.is_active=TRUE
           AND EXISTS (SELECT 1 FROM qc_test_templates t WHERE t.stage_id=s.id AND t.is_active=TRUE AND t.is_required=TRUE)
           AND NOT EXISTS (
               SELECT 1 FROM qc_inspections i
               WHERE i.stage_id=s.id AND i.' . $subjectColumn . '=:subject AND i.status=\'released\'
           )
         ORDER BY s.sequence_number,s.id LIMIT 1'
    );
    $query->execute(['scope' => $scope, 'subject' => $subjectId]);
    $stage = $query->fetchColumn();
    if ($stage !== false) {
        throw new InvalidArgumentException('QC release is required for inspection stage: ' . $stage . '.');
    }
}
