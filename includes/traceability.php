<?php
declare(strict_types=1);

require_once __DIR__ . '/documents.php';

/**
 * Load all existing database traceability details for a finished PCB batch.
 * Never invents missing relationships.
 */
function qc_batch_traceability(PDO $pdo, int $batchId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT b.id AS finished_pcb_batch_id,
                b.batch_number,
                b.source_type,
                b.pcb_version_id,
                v.version_number,
                v.model_id AS pcb_model_id,
                m.model_code,
                m.name AS model_name,
                b.supplier_id,
                s.name AS supplier_name,
                b.pcb_inward_item_id,
                pi.id AS pcb_inward_id,
                pi.reference_number AS inward_reference,
                b.production_order_item_id,
                oi.production_order_id,
                po.order_number,
                COALESCE(b.bom_revision_id, oi.bom_revision_id) AS bom_revision_id,
                br.revision_number AS bom_revision_number,
                b.manufacturer_name,
                b.received_date,
                b.quantity_accepted,
                b.available_quantity,
                b.issued_quantity
           FROM finished_pcb_batches b
           JOIN pcb_versions v ON v.id = b.pcb_version_id
           JOIN pcb_models m ON m.id = v.model_id
           LEFT JOIN suppliers s ON s.id = b.supplier_id
           LEFT JOIN inward_item_details iid ON iid.id = b.pcb_inward_item_id
           LEFT JOIN pcb_inward_register pi ON pi.id = iid.pcb_inward_id
           LEFT JOIN production_order_items oi ON oi.id = b.production_order_item_id
           LEFT JOIN production_orders po ON po.id = oi.production_order_id
           LEFT JOIN bom_revisions br ON br.id = COALESCE(b.bom_revision_id, oi.bom_revision_id)
          WHERE b.id = :id"
    );
    $stmt->execute(['id' => $batchId]);
    $batch = $stmt->fetch();
    if (!$batch) {
        return null;
    }

    $serialStmt = $pdo->prepare(
        'SELECT id, serial_number, status
           FROM pcb_serial_numbers
          WHERE finished_pcb_batch_id = :batch
          ORDER BY serial_number'
    );
    $serialStmt->execute(['batch' => $batchId]);
    $batch['serials'] = $serialStmt->fetchAll();

    // Actual component batch usage linked to devices/serials in this batch.
    $usageStmt = $pdo->prepare(
        'SELECT DISTINCT c.id AS component_id, c.component_code, c.reference, c.description,
                ib.id AS component_batch_id, ib.lot_number, ib.received_date,
                mi.reference_number AS inward_reference, s.name AS supplier_name
           FROM pcb_serial_numbers ps
           JOIN device_serial_number_register d ON d.pcb_serial_number_id = ps.id
           JOIN device_component_batch_usage u ON u.device_serial_id = d.id
           JOIN components c ON c.id = u.component_id
           JOIN inventory_batches ib ON ib.id = u.component_batch_id
           JOIN material_inward mi ON mi.id = ib.inward_id
           JOIN suppliers s ON s.id = ib.supplier_id
          WHERE ps.finished_pcb_batch_id = :batch
          ORDER BY c.component_code, ib.lot_number'
    );
    $usageStmt->execute(['batch' => $batchId]);
    $batch['component_batches'] = $usageStmt->fetchAll();

    return $batch;
}

/**
 * Return the single current QC document for a finished PCB batch (if uploaded).
 */
function qc_current_doc_for_batch(PDO $pdo, int $batchId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT d.id, d.original_name, d.mime_type, d.file_size, d.created_at,
                r.id AS qc_report_id, r.title, r.remarks
           FROM qc_reports r
           JOIN documents d ON d.entity_type = 'qc_inspection' AND d.entity_id = r.id
          WHERE r.finished_pcb_batch_id = :batch
          ORDER BY d.created_at DESC, d.id DESC
          LIMIT 1"
    );
    $stmt->execute(['batch' => $batchId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Upload and replace the single current QC document for a finished PCB batch.
 * Automatically attaches model, version, batch, production order, serials, and component batch notes.
 * Deletes old files ONLY after the new upload and DB commit succeed.
 */
function qc_save_batch_document(
    PDO $pdo,
    int $batchId,
    array $file,
    int $userId,
    ?string $title = null,
    ?string $remarks = null
): array {
    $trace = qc_batch_traceability($pdo, $batchId);
    if (!$trace) {
        throw new InvalidArgumentException('Selected PCB batch was not found.');
    }

    $serialList = array_map(static fn(array $s): string => (string) $s['serial_number'], $trace['serials']);
    $serialSummary = $serialList !== [] ? implode(', ', $serialList) : null;
    if ($serialSummary !== null && mb_strlen($serialSummary, 'UTF-8') > 255) {
        $serialSummary = mb_substr($serialSummary, 0, 252, 'UTF-8') . '...';
    }

    $autoParts = ['Batch ' . $trace['batch_number'], $trace['model_code'] . ' ' . $trace['version_number']];
    if ($trace['order_number']) {
        $autoParts[] = 'PO ' . $trace['order_number'];
    }
    if ($trace['bom_revision_number']) {
        $autoParts[] = 'BOM Rev ' . $trace['bom_revision_number'];
    }
    if ($trace['component_batches'] !== []) {
        $compSummary = [];
        foreach ($trace['component_batches'] as $cb) {
            $compSummary[] = ($cb['component_code'] ?: 'Component') . ' lot ' . ($cb['lot_number'] ?: ('#' . $cb['component_batch_id']));
        }
        $autoParts[] = 'Component batches: ' . implode(', ', $compSummary);
    }
    $autoRemarks = implode(' · ', $autoParts);
    $finalRemarks = $remarks !== null && trim($remarks) !== '' ? trim($remarks) . ' | ' . $autoRemarks : $autoRemarks;
    $finalTitle = $title !== null && trim($title) !== ''
        ? trim($title)
        : ('QC - ' . $trace['model_code'] . ' ' . $trace['version_number'] . ' - Batch ' . $trace['batch_number']);

    $oldStorageKeys = [];
    $pdo->beginTransaction();
    try {
        // Find existing QC report(s) tied specifically to this finished PCB batch.
        $existingStmt = $pdo->prepare('SELECT id FROM qc_reports WHERE finished_pcb_batch_id = :batch ORDER BY id DESC FOR UPDATE');
        $existingStmt->execute(['batch' => $batchId]);
        $existingIds = array_map(static fn(array $r): int => (int) $r['id'], $existingStmt->fetchAll());

        if ($existingIds !== []) {
            $reportId = $existingIds[0];
            $update = $pdo->prepare(
                'UPDATE qc_reports
                    SET pcb_model_id = :model,
                        pcb_version_id = :version,
                        finished_pcb_batch_id = :batch,
                        production_order_id = :production,
                        serial_number = :serial,
                        title = :title,
                        remarks = :remarks,
                        updated_at = CURRENT_TIMESTAMP
                  WHERE id = :id'
            );
            $update->execute([
                'model' => (int) $trace['pcb_model_id'],
                'version' => (int) $trace['pcb_version_id'],
                'batch' => $batchId,
                'production' => $trace['production_order_id'] !== null ? (int) $trace['production_order_id'] : null,
                'serial' => $serialSummary,
                'title' => mb_substr($finalTitle, 0, 200, 'UTF-8'),
                'remarks' => $finalRemarks,
                'id' => $reportId,
            ]);
            // Collect all old document keys across any duplicate batch QC report rows.
            $ph = implode(',', array_fill(0, count($existingIds), '?'));
            $oldDocsStmt = $pdo->prepare("SELECT id, storage_key FROM documents WHERE entity_type = 'qc_inspection' AND entity_id IN ($ph) FOR UPDATE");
            $oldDocsStmt->execute($existingIds);
            $oldDocs = $oldDocsStmt->fetchAll();
            foreach ($oldDocs as $oldDoc) {
                $oldStorageKeys[] = (string) $oldDoc['storage_key'];
            }
        } else {
            $oldDocs = [];
            $insert = $pdo->prepare(
                'INSERT INTO qc_reports (pcb_model_id, pcb_version_id, finished_pcb_batch_id, production_order_id, component_id, bom_import_line_id, serial_number, title, remarks, created_by)
                 VALUES (:model, :version, :batch, :production, NULL, NULL, :serial, :title, :remarks, :user)
                 RETURNING id'
            );
            $insert->execute([
                'model' => (int) $trace['pcb_model_id'],
                'version' => (int) $trace['pcb_version_id'],
                'batch' => $batchId,
                'production' => $trace['production_order_id'] !== null ? (int) $trace['production_order_id'] : null,
                'serial' => $serialSummary,
                'title' => mb_substr($finalTitle, 0, 200, 'UTF-8'),
                'remarks' => $finalRemarks,
                'user' => $userId,
            ]);
            $reportId = (int) $insert->fetchColumn();
        }

        // Store the NEW document first; if validation or move fails, old document stays untouched.
        $stored = store_private_qc_document($pdo, $file, 'qc_inspection', $reportId, $userId);
        if ($stored === null) {
            throw new InvalidArgumentException('Choose a QC document file to upload.');
        }

        // Remove old document DB records after the new one is stored.
        if ($oldDocs !== []) {
            $oldDocIds = array_map(static fn(array $d): int => (int) $d['id'], $oldDocs);
            $delPh = implode(',', array_fill(0, count($oldDocIds), '?'));
            $delDocs = $pdo->prepare("DELETE FROM documents WHERE id IN ($delPh)");
            $delDocs->execute($oldDocIds);
        }

        // Clean up any duplicate report rows for the same batch.
        if (count($existingIds) > 1) {
            $dupIds = array_slice($existingIds, 1);
            $dupPh = implode(',', array_fill(0, count($dupIds), '?'));
            $pdo->prepare("DELETE FROM qc_reports WHERE id IN ($dupPh)")->execute($dupIds);
        }

        log_activity($pdo, $userId, 'qc_document_uploaded', 'Quality Control', 'Uploaded QC document "' . $stored['original_name'] . '" for PCB batch ' . $trace['batch_number'] . '.');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    // Delete old physical file(s) ONLY after transaction committed successfully.
    foreach ($oldStorageKeys as $key) {
        remove_private_document_file($key);
    }

    return $stored;
}

/**
 * Load all existing database traceability details for a PCB model/version,
 * aggregating all related batches, production orders, serial numbers, and component batches.
 * Never invents missing relationships.
 */
function qc_version_traceability(PDO $pdo, int $versionId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT v.id AS pcb_version_id,
                v.version_number,
                v.model_id AS pcb_model_id,
                m.model_code,
                m.name AS model_name
           FROM pcb_versions v
           JOIN pcb_models m ON m.id = v.model_id
          WHERE v.id = :version'
    );
    $stmt->execute(['version' => $versionId]);
    $version = $stmt->fetch();
    if (!$version) {
        return null;
    }

    $batchStmt = $pdo->prepare(
        'SELECT b.id, b.batch_number, b.source_type, b.production_order_item_id,
                oi.production_order_id, po.order_number, b.bom_revision_id, b.manufacturer_name
           FROM finished_pcb_batches b
           LEFT JOIN production_order_items oi ON oi.id = b.production_order_item_id
           LEFT JOIN production_orders po ON po.id = oi.production_order_id
          WHERE b.pcb_version_id = :version
          ORDER BY b.received_date DESC, b.id DESC'
    );
    $batchStmt->execute(['version' => $versionId]);
    $version['batches'] = $batchStmt->fetchAll();

    $serialStmt = $pdo->prepare(
        'SELECT ps.id, ps.serial_number, ps.status, b.batch_number
           FROM pcb_serial_numbers ps
           JOIN finished_pcb_batches b ON b.id = ps.finished_pcb_batch_id
          WHERE b.pcb_version_id = :version
          ORDER BY b.batch_number, ps.serial_number'
    );
    $serialStmt->execute(['version' => $versionId]);
    $version['serials'] = $serialStmt->fetchAll();

    $usageStmt = $pdo->prepare(
        'SELECT DISTINCT c.id AS component_id, c.component_code, ib.id AS component_batch_id, ib.lot_number,
                mi.reference_number AS inward_reference, s.name AS supplier_name
           FROM finished_pcb_batches b
           JOIN pcb_serial_numbers ps ON ps.finished_pcb_batch_id = b.id
           JOIN device_serial_number_register d ON d.pcb_serial_number_id = ps.id
           JOIN device_component_batch_usage u ON u.device_serial_id = d.id
           JOIN components c ON c.id = u.component_id
           JOIN inventory_batches ib ON ib.id = u.component_batch_id
           JOIN material_inward mi ON mi.id = ib.inward_id
           JOIN suppliers s ON s.id = ib.supplier_id
          WHERE b.pcb_version_id = :version
          ORDER BY c.component_code, ib.lot_number'
    );
    $usageStmt->execute(['version' => $versionId]);
    $version['component_batches'] = $usageStmt->fetchAll();

    return $version;
}

/**
 * Return the single current QC document for a PCB model/version record.
 */
function qc_current_doc_for_version(PDO $pdo, int $versionId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT d.id, d.original_name, d.mime_type, d.file_size, d.created_at,
                r.id AS qc_report_id, r.title, r.remarks, r.finished_pcb_batch_id, r.production_order_id, r.serial_number
           FROM qc_reports r
           JOIN documents d ON d.entity_type = 'qc_inspection' AND d.entity_id = r.id
          WHERE r.pcb_version_id = :version
          ORDER BY d.created_at DESC, d.id DESC
          LIMIT 1"
    );
    $stmt->execute(['version' => $versionId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Upload and replace the single current QC document for a PCB model/version.
 * Automatically links pcb_model_id, pcb_version_id, and all available related
 * batches, production orders, serial numbers, and component batches without
 * creating duplicate QC records.
 * Deletes old physical files ONLY after the new upload and DB commit succeed.
 */
function qc_save_version_document(
    PDO $pdo,
    int $versionId,
    array $file,
    int $userId,
    ?string $title = null,
    ?string $remarks = null
): array {
    $trace = qc_version_traceability($pdo, $versionId);
    if (!$trace) {
        throw new InvalidArgumentException('Selected PCB model/version was not found.');
    }

    $batchIds = array_map(static fn(array $b): int => (int) $b['id'], $trace['batches']);
    $batchNumbers = array_values(array_unique(array_map(static fn(array $b): string => (string) $b['batch_number'], $trace['batches'])));
    $poMap = [];
    foreach ($trace['batches'] as $b) {
        if (!empty($b['production_order_id']) && !empty($b['order_number'])) {
            $poMap[(int) $b['production_order_id']] = (string) $b['order_number'];
        }
    }
    $primaryBatchId = count($batchIds) === 1 ? $batchIds[0] : ($batchIds[0] ?? null);
    $primaryPoId = $poMap !== [] ? (int) array_key_first($poMap) : null;

    $serialList = array_values(array_unique(array_map(static fn(array $s): string => (string) $s['serial_number'], $trace['serials'])));
    $serialSummary = $serialList !== [] ? implode(', ', $serialList) : null;
    if ($serialSummary !== null && mb_strlen($serialSummary, 'UTF-8') > 255) {
        $serialSummary = mb_substr($serialSummary, 0, 252, 'UTF-8') . '...';
    }

    $autoParts = [$trace['model_code'] . ' ' . $trace['version_number']];
    if ($batchNumbers !== []) {
        $autoParts[] = 'Batches: ' . implode(', ', $batchNumbers);
    }
    if ($poMap !== []) {
        $autoParts[] = 'PO: ' . implode(', ', array_values($poMap));
    }
    if ($trace['component_batches'] !== []) {
        $compSummary = [];
        foreach ($trace['component_batches'] as $cb) {
            $compSummary[] = ($cb['component_code'] ?: 'Component') . ' lot ' . ($cb['lot_number'] ?: ('#' . $cb['component_batch_id']));
        }
        $autoParts[] = 'Component batches: ' . implode(', ', $compSummary);
    }
    $autoRemarks = implode(' · ', $autoParts);
    $finalRemarks = $remarks !== null && trim($remarks) !== '' ? trim($remarks) . ' | ' . $autoRemarks : $autoRemarks;
    $finalTitle = $title !== null && trim($title) !== ''
        ? trim($title)
        : ('QC - ' . $trace['model_code'] . ' ' . $trace['version_number']);

    $oldStorageKeys = [];
    $pdo->beginTransaction();
    try {
        // Keep exactly one current QC report per PCB model/version.
        $existingStmt = $pdo->prepare('SELECT id FROM qc_reports WHERE pcb_version_id = :version ORDER BY id DESC FOR UPDATE');
        $existingStmt->execute(['version' => $versionId]);
        $existingIds = array_map(static fn(array $r): int => (int) $r['id'], $existingStmt->fetchAll());

        if ($existingIds !== []) {
            $reportId = $existingIds[0];
            $update = $pdo->prepare(
                'UPDATE qc_reports
                    SET pcb_model_id = :model,
                        pcb_version_id = :version,
                        finished_pcb_batch_id = :batch,
                        production_order_id = :production,
                        serial_number = :serial,
                        title = :title,
                        remarks = :remarks,
                        updated_at = CURRENT_TIMESTAMP
                  WHERE id = :id'
            );
            $update->execute([
                'model' => (int) $trace['pcb_model_id'],
                'version' => $versionId,
                'batch' => $primaryBatchId,
                'production' => $primaryPoId,
                'serial' => $serialSummary,
                'title' => mb_substr($finalTitle, 0, 200, 'UTF-8'),
                'remarks' => $finalRemarks,
                'id' => $reportId,
            ]);
            $ph = implode(',', array_fill(0, count($existingIds), '?'));
            $oldDocsStmt = $pdo->prepare("SELECT id, storage_key FROM documents WHERE entity_type = 'qc_inspection' AND entity_id IN ($ph) FOR UPDATE");
            $oldDocsStmt->execute($existingIds);
            $oldDocs = $oldDocsStmt->fetchAll();
            foreach ($oldDocs as $oldDoc) {
                $oldStorageKeys[] = (string) $oldDoc['storage_key'];
            }
        } else {
            $oldDocs = [];
            $insert = $pdo->prepare(
                'INSERT INTO qc_reports (pcb_model_id, pcb_version_id, finished_pcb_batch_id, production_order_id, component_id, bom_import_line_id, serial_number, title, remarks, created_by)
                 VALUES (:model, :version, :batch, :production, NULL, NULL, :serial, :title, :remarks, :user)
                 RETURNING id'
            );
            $insert->execute([
                'model' => (int) $trace['pcb_model_id'],
                'version' => $versionId,
                'batch' => $primaryBatchId,
                'production' => $primaryPoId,
                'serial' => $serialSummary,
                'title' => mb_substr($finalTitle, 0, 200, 'UTF-8'),
                'remarks' => $finalRemarks,
                'user' => $userId,
            ]);
            $reportId = (int) $insert->fetchColumn();
        }

        // Store the NEW document first; if validation or move fails, old document stays intact.
        $stored = store_private_qc_document($pdo, $file, 'qc_inspection', $reportId, $userId);
        if ($stored === null) {
            throw new InvalidArgumentException('Choose a QC document file to upload.');
        }

        if ($oldDocs !== []) {
            $oldDocIds = array_map(static fn(array $d): int => (int) $d['id'], $oldDocs);
            $delPh = implode(',', array_fill(0, count($oldDocIds), '?'));
            $pdo->prepare("DELETE FROM documents WHERE id IN ($delPh)")->execute($oldDocIds);
        }

        if (count($existingIds) > 1) {
            $dupIds = array_slice($existingIds, 1);
            $dupPh = implode(',', array_fill(0, count($dupIds), '?'));
            $pdo->prepare("DELETE FROM qc_reports WHERE id IN ($dupPh)")->execute($dupIds);
        }

        log_activity($pdo, $userId, 'qc_document_uploaded', 'Quality Control', 'Uploaded current QC document "' . $stored['original_name'] . '" for ' . $trace['model_code'] . ' ' . $trace['version_number'] . '.');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    foreach ($oldStorageKeys as $key) {
        remove_private_document_file($key);
    }

    return $stored;
}

/**
 * Central database-wide traceability search.
 * Never invents missing relationships; explicitly returns nulls/empty arrays where unlinked.
 */
function traceability_search(PDO $pdo, string $q): array
{
    $term = trim($q);
    if ($term === '') {
        return ['pcb_batches' => [], 'component_batches' => [], 'qc_reports' => [], 'dispatches' => []];
    }
    $like = '%' . $term . '%';

    // 1. Matching finished PCB batches (via serial, batch, model, version, manufacturer, PO, dispatch/customer, component batch/ref, QC title/filename)
    $pcbSql = "SELECT DISTINCT b.id
                 FROM finished_pcb_batches b
                 JOIN pcb_versions v ON v.id = b.pcb_version_id
                 JOIN pcb_models m ON m.id = v.model_id
                 LEFT JOIN pcb_serial_numbers ps ON ps.finished_pcb_batch_id = b.id
                 LEFT JOIN production_order_items oi ON oi.id = b.production_order_item_id
                 LEFT JOIN production_orders po ON po.id = oi.production_order_id
                 LEFT JOIN suppliers s ON s.id = b.supplier_id
                 LEFT JOIN pcb_dispatch_items di ON di.finished_pcb_batch_id = b.id
                 LEFT JOIN pcb_dispatch_register dr ON dr.id = di.pcb_dispatch_id
                 LEFT JOIN customers cust ON cust.id = dr.customer_id
                 LEFT JOIN device_serial_number_register dsr ON dsr.pcb_serial_number_id = ps.id
                 LEFT JOIN device_component_batch_usage dcu ON dcu.device_serial_id = dsr.id
                 LEFT JOIN components comp ON comp.id = dcu.component_id
                 LEFT JOIN inventory_batches ib ON ib.id = dcu.component_batch_id
                 LEFT JOIN qc_reports qr ON qr.finished_pcb_batch_id = b.id
                 LEFT JOIN documents doc ON doc.entity_type = 'qc_inspection' AND doc.entity_id = qr.id
                WHERE b.batch_number ILIKE :q
                   OR ps.serial_number ILIKE :q
                   OR m.model_code ILIKE :q
                   OR m.name ILIKE :q
                   OR v.version_number ILIKE :q
                   OR COALESCE(b.manufacturer_name, '') ILIKE :q
                   OR COALESCE(po.order_number, '') ILIKE :q
                   OR COALESCE(s.name, '') ILIKE :q
                   OR COALESCE(dr.dispatch_reference, '') ILIKE :q
                   OR COALESCE(cust.name, '') ILIKE :q
                   OR COALESCE(ib.lot_number, '') ILIKE :q
                   OR COALESCE(comp.reference, '') ILIKE :q
                   OR COALESCE(comp.description, '') ILIKE :q
                   OR COALESCE(comp.manufacturer_part_number, '') ILIKE :q
                   OR COALESCE(comp.manufacturer, '') ILIKE :q
                   OR COALESCE(qr.title, '') ILIKE :q
                   OR COALESCE(doc.original_name, '') ILIKE :q
                ORDER BY b.id DESC
                LIMIT 50";
    $pcbStmt = $pdo->prepare($pcbSql);
    $pcbStmt->execute(['q' => $like]);
    $pcbBatches = [];
    foreach ($pcbStmt->fetchAll() as $row) {
        $bid = (int) $row['id'];
        $trace = qc_batch_traceability($pdo, $bid);
        if (!$trace) {
            continue;
        }
        $trace['qc_doc'] = qc_current_doc_for_batch($pdo, $bid);
        // Dispatch & return history for this batch
        $dispStmt = $pdo->prepare(
            "SELECT dr.id AS dispatch_id, dr.dispatch_reference, dr.dispatch_date, dr.challan_number,
                    cust.customer_code, cust.name AS customer_name, di.quantity,
                    COALESCE((SELECT string_agg(s2.serial_number, ', ' ORDER BY s2.serial_number)
                                FROM dispatch_serial_number_details dsd
                                JOIN pcb_serial_numbers s2 ON s2.id = dsd.pcb_serial_number_id
                               WHERE dsd.pcb_dispatch_item_id = di.id), '') AS dispatched_serials,
                    COALESCE((SELECT sum(ret.quantity) FROM pcb_dispatch_returns ret
                               WHERE ret.pcb_dispatch_item_id = di.id AND ret.status = 'approved'), 0) AS returned_qty
               FROM pcb_dispatch_items di
               JOIN pcb_dispatch_register dr ON dr.id = di.pcb_dispatch_id
               JOIN customers cust ON cust.id = dr.customer_id
              WHERE di.finished_pcb_batch_id = :batch
              ORDER BY dr.dispatch_date DESC, dr.id DESC"
        );
        $dispStmt->execute(['batch' => $bid]);
        $trace['dispatches'] = $dispStmt->fetchAll();
        $pcbBatches[] = $trace;
    }

    // 2. Matching component batches (lot, component ref/code/desc/MPN/mfg, inward ref, supplier, PO, PCB batch/serial)
    $compSql = "SELECT DISTINCT ib.id
                  FROM inventory_batches ib
                  JOIN components c ON c.id = ib.component_id
                  JOIN material_inward mi ON mi.id = ib.inward_id
                  JOIN suppliers s ON s.id = ib.supplier_id
                  LEFT JOIN outward_allocations oa ON oa.batch_id = ib.id
                  LEFT JOIN material_outward mo ON mo.id = oa.outward_id
                  LEFT JOIN material_issue_items mii ON mii.id = oa.material_issue_item_id
                  LEFT JOIN production_order_items oi ON oi.id = mii.production_order_item_id
                  LEFT JOIN production_orders po ON po.id = oi.production_order_id
                  LEFT JOIN device_component_batch_usage dcu ON dcu.component_batch_id = ib.id
                  LEFT JOIN device_serial_number_register dsr ON dsr.id = dcu.device_serial_id
                  LEFT JOIN pcb_serial_numbers ps ON ps.id = dsr.pcb_serial_number_id
                  LEFT JOIN finished_pcb_batches fb ON fb.id = ps.finished_pcb_batch_id
                 WHERE COALESCE(ib.lot_number, '') ILIKE :q
                    OR c.component_code ILIKE :q
                    OR COALESCE(c.reference, '') ILIKE :q
                    OR COALESCE(c.description, c.name, '') ILIKE :q
                    OR COALESCE(c.manufacturer, '') ILIKE :q
                    OR COALESCE(c.manufacturer_part_number, '') ILIKE :q
                    OR COALESCE(mi.manufacturer, '') ILIKE :q
                    OR mi.reference_number ILIKE :q
                    OR s.name ILIKE :q
                    OR COALESCE(po.order_number, '') ILIKE :q
                    OR COALESCE(fb.batch_number, '') ILIKE :q
                    OR COALESCE(ps.serial_number, '') ILIKE :q
                 ORDER BY ib.id DESC
                 LIMIT 50";
    $compStmt = $pdo->prepare($compSql);
    $compStmt->execute(['q' => $like]);
    $componentBatches = [];
    foreach ($compStmt->fetchAll() as $row) {
        $cbid = (int) $row['id'];
        $infoStmt = $pdo->prepare(
            "SELECT ib.id, ib.lot_number, ib.received_date, ib.quantity_accepted, ib.available_quantity, ib.issued_quantity, ib.rejected_quantity,
                    c.id AS component_id, c.component_code, c.reference, c.description, c.name AS component_name,
                    c.manufacturer AS component_manufacturer, c.manufacturer_part_number,
                    mi.id AS inward_id, mi.reference_number AS inward_reference, mi.manufacturer AS inward_manufacturer, mi.invoice_number,
                    s.name AS supplier_name
               FROM inventory_batches ib
               JOIN components c ON c.id = ib.component_id
               JOIN material_inward mi ON mi.id = ib.inward_id
               JOIN suppliers s ON s.id = ib.supplier_id
              WHERE ib.id = :id"
        );
        $infoStmt->execute(['id' => $cbid]);
        $cb = $infoStmt->fetch();
        if (!$cb) {
            continue;
        }
        $issueStmt = $pdo->prepare(
            "SELECT oa.id AS allocation_id, mo.id AS outward_id, mo.reference_number AS outward_reference,
                    oa.quantity_issued, oa.quantity_consumed, oa.quantity_returned, oa.quantity_rejected,
                    po.id AS production_order_id, po.order_number
               FROM outward_allocations oa
               JOIN material_outward mo ON mo.id = oa.outward_id
               LEFT JOIN material_issue_items mii ON mii.id = oa.material_issue_item_id
               LEFT JOIN production_order_items oi ON oi.id = mii.production_order_item_id
               LEFT JOIN production_orders po ON po.id = oi.production_order_id
              WHERE oa.batch_id = :batch
              ORDER BY oa.issued_at DESC, oa.id DESC"
        );
        $issueStmt->execute(['batch' => $cbid]);
        $cb['issues'] = $issueStmt->fetchAll();

        $usedStmt = $pdo->prepare(
            "SELECT dcu.quantity_used, dsr.device_serial_number, ps.id AS pcb_serial_id, ps.serial_number AS pcb_serial_number, ps.status AS serial_status,
                    fb.id AS finished_pcb_batch_id, fb.batch_number AS pcb_batch_number,
                    m.model_code, v.version_number,
                    (SELECT d.id FROM qc_reports r JOIN documents d ON d.entity_type='qc_inspection' AND d.entity_id=r.id WHERE r.finished_pcb_batch_id=fb.id ORDER BY d.created_at DESC, d.id DESC LIMIT 1) AS qc_doc_id,
                    (SELECT dr.id FROM dispatch_serial_number_details dsd JOIN pcb_dispatch_items di ON di.id=dsd.pcb_dispatch_item_id JOIN pcb_dispatch_register dr ON dr.id=di.pcb_dispatch_id WHERE dsd.pcb_serial_number_id=ps.id ORDER BY dr.id DESC LIMIT 1) AS dispatch_id,
                    (SELECT dr.dispatch_reference FROM dispatch_serial_number_details dsd JOIN pcb_dispatch_items di ON di.id=dsd.pcb_dispatch_item_id JOIN pcb_dispatch_register dr ON dr.id=di.pcb_dispatch_id WHERE dsd.pcb_serial_number_id=ps.id ORDER BY dr.id DESC LIMIT 1) AS dispatch_reference
               FROM device_component_batch_usage dcu
               JOIN device_serial_number_register dsr ON dsr.id = dcu.device_serial_id
               LEFT JOIN pcb_serial_numbers ps ON ps.id = dsr.pcb_serial_number_id
               LEFT JOIN finished_pcb_batches fb ON fb.id = ps.finished_pcb_batch_id
               LEFT JOIN pcb_versions v ON v.id = fb.pcb_version_id
               LEFT JOIN pcb_models m ON m.id = v.model_id
              WHERE dcu.component_batch_id = :batch
              ORDER BY dsr.device_serial_number"
        );
        $usedStmt->execute(['batch' => $cbid]);
        $cb['used_in'] = $usedStmt->fetchAll();
        $componentBatches[] = $cb;
    }

    // 3. Matching QC reports & documents
    $qcStmt = $pdo->prepare(
        "SELECT r.id, r.title, r.serial_number, r.remarks, r.created_at,
                r.pcb_model_id, r.pcb_version_id, r.finished_pcb_batch_id, r.production_order_id, r.component_id,
                m.model_code, v.version_number, fb.batch_number, po.order_number,
                d.id AS document_id, d.original_name
           FROM qc_reports r
           LEFT JOIN pcb_models m ON m.id = r.pcb_model_id
           LEFT JOIN pcb_versions v ON v.id = r.pcb_version_id
           LEFT JOIN finished_pcb_batches fb ON fb.id = r.finished_pcb_batch_id
           LEFT JOIN production_orders po ON po.id = r.production_order_id
           LEFT JOIN documents d ON d.entity_type = 'qc_inspection' AND d.entity_id = r.id
          WHERE r.title ILIKE :q
             OR COALESCE(r.serial_number, '') ILIKE :q
             OR COALESCE(d.original_name, '') ILIKE :q
             OR COALESCE(fb.batch_number, '') ILIKE :q
             OR COALESCE(m.model_code, '') ILIKE :q
             OR COALESCE(v.version_number, '') ILIKE :q
             OR COALESCE(po.order_number, '') ILIKE :q
          ORDER BY r.created_at DESC, r.id DESC
          LIMIT 50"
    );
    $qcStmt->execute(['q' => $like]);
    $qcReports = $qcStmt->fetchAll();

    return [
        'pcb_batches' => $pcbBatches,
        'component_batches' => $componentBatches,
        'qc_reports' => $qcReports,
    ];
}
