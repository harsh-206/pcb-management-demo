<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$modelId = filter_var($_GET['model_id'] ?? null, FILTER_VALIDATE_INT);
$versionId = filter_var($_GET['version_id'] ?? null, FILTER_VALIDATE_INT);
$batchId = filter_var($_GET['batch_id'] ?? null, FILTER_VALIDATE_INT);

try {
    if ($batchId !== false && $batchId !== null && $batchId > 0) {
        $batchStmt = $pdo->prepare(
            "SELECT b.id,
                    b.batch_number,
                    b.pcb_version_id,
                    v.model_id,
                    m.model_code,
                    v.version_number,
                    b.available_quantity,
                    b.is_qc_released,
                    (b.has_individual_serials OR EXISTS (
                        SELECT 1 FROM pcb_serial_numbers sx WHERE sx.finished_pcb_batch_id = b.id
                    )) AS is_serialized
               FROM finished_pcb_batches b
               JOIN pcb_versions v ON v.id = b.pcb_version_id
               JOIN pcb_models m ON m.id = v.model_id
              WHERE b.id = :batch"
        );
        $batchStmt->execute(['batch' => $batchId]);
        $batch = $batchStmt->fetch();
        if (!$batch) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Finished PCB batch not found.']);
            exit;
        }
        $isReleased = in_array($batch['is_qc_released'], [true, 1, '1', 't', 'true'], true);
        $availableQty = $isReleased ? max(0.0, (float) $batch['available_quantity']) : 0.0;
        $isSerialized = in_array($batch['is_serialized'], [true, 1, '1', 't', 'true'], true);

        $serialStmt = $pdo->prepare(
            "SELECT serial_number
               FROM pcb_serial_numbers
              WHERE finished_pcb_batch_id = :batch
                AND status = 'available'
              ORDER BY serial_number"
        );
        $serialStmt->execute(['batch' => $batchId]);
        $serials = $isReleased && $availableQty > 0.00005
            ? array_map(static fn(array $r): string => (string) $r['serial_number'], $serialStmt->fetchAll())
            : [];

        echo json_encode([
            'ok' => true,
            'batch' => [
                'id' => (int) $batch['id'],
                'batch_number' => (string) $batch['batch_number'],
                'model_id' => (int) $batch['model_id'],
                'pcb_version_id' => (int) $batch['pcb_version_id'],
                'model_code' => (string) $batch['model_code'],
                'version_number' => (string) $batch['version_number'],
                'available_quantity' => round($availableQty, 4),
                'is_serialized' => $isSerialized,
                'serials' => $serials,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($versionId !== false && $versionId !== null && $versionId > 0) {
        $versionStmt = $pdo->prepare(
            "SELECT v.id, v.model_id, m.model_code, v.version_number
               FROM pcb_versions v
               JOIN pcb_models m ON m.id = v.model_id
              WHERE v.id = :version
                AND v.status = 'active'"
        );
        $versionStmt->execute(['version' => $versionId]);
        $version = $versionStmt->fetch();
        if (!$version || ($modelId !== false && $modelId !== null && $modelId > 0 && (int) $version['model_id'] !== (int) $modelId)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Selected PCB version does not belong to the selected model.']);
            exit;
        }

        $batchesStmt = $pdo->prepare(
            "SELECT b.id,
                    b.batch_number,
                    b.pcb_version_id,
                    b.available_quantity,
                    b.received_date,
                    (b.has_individual_serials OR EXISTS (
                        SELECT 1 FROM pcb_serial_numbers sx WHERE sx.finished_pcb_batch_id = b.id
                    )) AS is_serialized,
                    (SELECT count(*) FROM pcb_serial_numbers sa
                      WHERE sa.finished_pcb_batch_id = b.id AND sa.status = 'available') AS available_serial_count
               FROM finished_pcb_batches b
              WHERE b.pcb_version_id = :version
                AND b.is_qc_released = TRUE
                AND b.available_quantity > 0
              ORDER BY b.received_date, b.id"
        );
        $batchesStmt->execute(['version' => $versionId]);
        $batches = [];
        $totalAvailable = 0.0;
        foreach ($batchesStmt->fetchAll() as $row) {
            $avail = round((float) $row['available_quantity'], 4);
            $totalAvailable = round($totalAvailable + $avail, 4);
            $batches[] = [
                'id' => (int) $row['id'],
                'batch_number' => (string) $row['batch_number'],
                'pcb_version_id' => (int) $row['pcb_version_id'],
                'available_quantity' => $avail,
                'received_date' => (string) $row['received_date'],
                'is_serialized' => in_array($row['is_serialized'], [true, 1, '1', 't', 'true'], true),
                'available_serial_count' => (int) $row['available_serial_count'],
            ];
        }

        echo json_encode([
            'ok' => true,
            'model_id' => (int) $version['model_id'],
            'pcb_version_id' => (int) $version['id'],
            'available_quantity' => $totalAvailable,
            'batches' => $batches,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($modelId !== false && $modelId !== null && $modelId > 0) {
        $versionsStmt = $pdo->prepare(
            "SELECT v.id, v.model_id, m.model_code, v.version_number
               FROM pcb_versions v
               JOIN pcb_models m ON m.id = v.model_id
              WHERE v.model_id = :model
                AND v.status = 'active'
              ORDER BY v.version_number, v.id"
        );
        $versionsStmt->execute(['model' => $modelId]);
        $versions = array_map(
            static fn(array $v): array => [
                'id' => (int) $v['id'],
                'model_id' => (int) $v['model_id'],
                'model_code' => (string) $v['model_code'],
                'version_number' => (string) $v['version_number'],
            ],
            $versionsStmt->fetchAll()
        );

        echo json_encode([
            'ok' => true,
            'model_id' => (int) $modelId,
            'versions' => $versions,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Provide model_id, version_id, or batch_id.']);
} catch (Throwable $exception) {
    error_log(sprintf('[Dispatch Stock API] %s: %s', $exception::class, $exception->getMessage()));
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load finished PCB stock options.']);
}
