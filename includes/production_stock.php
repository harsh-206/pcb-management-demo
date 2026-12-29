<?php
declare(strict_types=1);

/**
 * Normalize a component identity token for case/whitespace-insensitive matching.
 */
function production_normalize_identity(?string $value): string
{
    $normalized = trim((string) $value);
    if ($normalized === '') {
        return '';
    }
    $collapsed = preg_replace('/\s+/u', ' ', $normalized);
    return mb_strtolower($collapsed ?? $normalized, 'UTF-8');
}

/**
 * Resolve an imported BOM line to an exact, unambiguous active component record
 * using existing identity fields (MPN, Manufacturer, Reference, Description).
 * Never guesses and never reuses a previous row's match.
 */
function production_resolve_component_for_import_line(PDO $pdo, array $line): ?array
{
    $mpn = production_normalize_identity($line['manufacturer_part_number'] ?? null);
    $manufacturer = production_normalize_identity($line['manufacturer'] ?? null);
    $reference = production_normalize_identity($line['reference_value'] ?? null);
    $description = production_normalize_identity($line['description'] ?? null);

    if ($mpn !== '') {
        $stmt = $pdo->prepare(
            "SELECT id, component_code, name, reference, description, manufacturer,
                    manufacturer_part_number, part_number, unit
               FROM components
              WHERE is_active = TRUE
                AND LOWER(BTRIM(COALESCE(manufacturer_part_number, ''))) = :mpn
              ORDER BY id"
        );
        $stmt->execute(['mpn' => $mpn]);
        $candidates = $stmt->fetchAll();

        if (count($candidates) === 1) {
            return $candidates[0];
        }
        if (count($candidates) > 1 && $manufacturer !== '') {
            $filtered = array_values(array_filter(
                $candidates,
                static fn(array $c): bool => production_normalize_identity($c['manufacturer'] ?? null) === $manufacturer
            ));
            if (count($filtered) === 1) {
                return $filtered[0];
            }
        }
        return null;
    }

    if ($reference !== '' && $description !== '') {
        $stmt = $pdo->prepare(
            "SELECT id, component_code, name, reference, description, manufacturer,
                    manufacturer_part_number, part_number, unit
               FROM components
              WHERE is_active = TRUE
                AND LOWER(BTRIM(COALESCE(reference, ''))) = :reference
                AND LOWER(BTRIM(COALESCE(description, name, ''))) = :description
              ORDER BY id"
        );
        $stmt->execute(['reference' => $reference, 'description' => $description]);
        $candidates = $stmt->fetchAll();
        if (count($candidates) === 1) {
            return $candidates[0];
        }
        if (count($candidates) > 1 && $manufacturer !== '') {
            $filtered = array_values(array_filter(
                $candidates,
                static fn(array $c): bool => production_normalize_identity($c['manufacturer'] ?? null) === $manufacturer
            ));
            if (count($filtered) === 1) {
                return $filtered[0];
            }
        }
        return null;
    }

    if ($description !== '' && $manufacturer !== '') {
        $stmt = $pdo->prepare(
            "SELECT id, component_code, name, reference, description, manufacturer,
                    manufacturer_part_number, part_number, unit
               FROM components
              WHERE is_active = TRUE
                AND LOWER(BTRIM(COALESCE(description, name, ''))) = :description
                AND LOWER(BTRIM(COALESCE(manufacturer, ''))) = :manufacturer
              ORDER BY id"
        );
        $stmt->execute(['description' => $description, 'manufacturer' => $manufacturer]);
        $candidates = $stmt->fetchAll();
        if (count($candidates) === 1) {
            return $candidates[0];
        }
    }

    return null;
}

/**
 * Fetch net issued quantity for one specific component and one specific production order line.
 */
function production_component_issued_quantity(PDO $pdo, int $productionOrderItemId, int $componentId): float
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(mi.quantity_issued - mi.quantity_returned - mi.quantity_rejected), 0)
           FROM material_issue_items mi
          WHERE mi.production_order_item_id = :item
            AND mi.component_id = :component
            AND mi.status = 'approved'"
    );
    $stmt->execute([
        'item' => $productionOrderItemId,
        'component' => $componentId,
    ]);
    return round(max(0.0, (float) $stmt->fetchColumn()), 4);
}

/**
 * Load all component requirement rows for a BOM revision independently.
 *
 * - Reads actual physical available stock for EACH component directly from Component Inventory
 *   (all eligible inventory_batches / stock_location_balances via component_available_quantity(),
 *   without restricting by pcb_version_id and without ever reusing a prior row's stock value).
 * - Calculates Required Total = BOM Qty per PCB * Planned Quantity.
 * - Calculates Shortage = MAX(Required Total - Available Stock, 0).
 * - Calculates Issued to Order strictly for the given production_order_item_id and component_id.
 * - Never modifies or deducts inventory.
 *
 * @return array<int, array<string, mixed>>
 */
function production_bom_requirements(
    PDO $pdo,
    int $bomRevisionId,
    float $plannedQuantity,
    ?int $productionOrderItemId = null
): array {
    if ($bomRevisionId < 1) {
        return [];
    }
    $safePlanned = max(0.0, $plannedQuantity);

    $itemStmt = $pdo->prepare(
        'SELECT bi.id AS bom_item_id,
                bi.component_id,
                bi.component_part_number,
                bi.required_quantity,
                bi.remarks AS bom_remarks,
                c.component_code,
                c.name,
                c.reference,
                c.description,
                c.manufacturer,
                c.manufacturer_part_number,
                c.part_number,
                c.unit
           FROM bom_items bi
           JOIN components c ON c.id = bi.component_id
          WHERE bi.bom_revision_id = :bom
          ORDER BY bi.id, c.component_code'
    );
    $itemStmt->execute(['bom' => $bomRevisionId]);
    $bomItems = $itemStmt->fetchAll();

    $rows = [];
    if ($bomItems !== []) {
        foreach ($bomItems as $item) {
            $componentId = (int) $item['component_id'];
            $requiredPerPcb = (float) $item['required_quantity'];
            $requiredTotal = round($requiredPerPcb * $safePlanned, 4);
            // Always fetch this exact component's actual physical stock independently.
            $availableStock = component_available_quantity($pdo, $componentId);
            $shortage = round(max($requiredTotal - $availableStock, 0.0), 4);
            $issuedQuantity = ($productionOrderItemId !== null && $productionOrderItemId > 0)
                ? production_component_issued_quantity($pdo, $productionOrderItemId, $componentId)
                : 0.0;

            $rows[] = [
                'source' => 'bom_item',
                'bom_item_id' => (int) $item['bom_item_id'],
                'component_id' => $componentId,
                'is_mapped' => true,
                'component_code' => (string) ($item['component_code'] ?? ''),
                'reference' => (string) ($item['reference'] ?? ''),
                'description' => (string) (($item['description'] ?? '') !== '' ? $item['description'] : ($item['name'] ?? '')),
                'manufacturer' => (string) ($item['manufacturer'] ?? ''),
                'manufacturer_part_number' => (string) (
                    ($item['manufacturer_part_number'] ?? '') !== ''
                        ? $item['manufacturer_part_number']
                        : (($item['component_part_number'] ?? '') !== ''
                            ? $item['component_part_number']
                            : ($item['part_number'] ?? ''))
                ),
                'unit' => (string) ($item['unit'] ?? ''),
                'required_per_pcb' => round($requiredPerPcb, 4),
                'required_total' => $requiredTotal,
                'available_quantity' => $availableStock,
                'shortage' => $shortage,
                'issued_quantity' => $issuedQuantity,
                'has_inventory' => $availableStock > 0.00005,
            ];
        }
        return $rows;
    }

    // Fallback for BOM revisions that only exist in bom_import_lines (exclude DNP and non-numeric rows).
    $importStmt = $pdo->prepare(
        "SELECT id, source_sheet, source_row, reference_value, qty, description,
                manufacturer, manufacturer_part_number, value1, footprint, assembly, is_dnp
           FROM bom_import_lines
          WHERE bom_revision_id = :bom
            AND is_dnp = FALSE
            AND UPPER(BTRIM(COALESCE(source_sheet, ''))) <> 'DNP'
            AND LOWER(BTRIM(COALESCE(assembly, ''))) <> 'dnp'
            AND BTRIM(COALESCE(qty, '')) ~ '^[0-9]+(\\.[0-9]+)?$'
          ORDER BY source_sheet, source_row, id"
    );
    $importStmt->execute(['bom' => $bomRevisionId]);
    foreach ($importStmt->fetchAll() as $line) {
        $requiredPerPcb = (float) trim((string) $line['qty']);
        if ($requiredPerPcb <= 0) {
            continue;
        }
        $requiredTotal = round($requiredPerPcb * $safePlanned, 4);
        $matched = production_resolve_component_for_import_line($pdo, $line);
        $componentId = $matched !== null ? (int) $matched['id'] : null;
        $availableStock = $componentId !== null ? component_available_quantity($pdo, $componentId) : 0.0;
        $shortage = round(max($requiredTotal - $availableStock, 0.0), 4);
        $issuedQuantity = ($componentId !== null && $productionOrderItemId !== null && $productionOrderItemId > 0)
            ? production_component_issued_quantity($pdo, $productionOrderItemId, $componentId)
            : 0.0;

        $rows[] = [
            'source' => 'bom_import_line',
            'bom_item_id' => (int) $line['id'],
            'component_id' => $componentId,
            'is_mapped' => $componentId !== null,
            'component_code' => $matched !== null ? (string) ($matched['component_code'] ?? '') : '',
            'reference' => (string) (($line['reference_value'] ?? '') !== '' ? $line['reference_value'] : ($matched['reference'] ?? '')),
            'description' => (string) (($line['description'] ?? '') !== '' ? $line['description'] : ($matched['description'] ?? ($matched['name'] ?? ''))),
            'manufacturer' => (string) (($line['manufacturer'] ?? '') !== '' ? $line['manufacturer'] : ($matched['manufacturer'] ?? '')),
            'manufacturer_part_number' => (string) (($line['manufacturer_part_number'] ?? '') !== '' ? $line['manufacturer_part_number'] : ($matched['manufacturer_part_number'] ?? '')),
            'unit' => $matched !== null ? (string) ($matched['unit'] ?? '') : '',
            'required_per_pcb' => round($requiredPerPcb, 4),
            'required_total' => $requiredTotal,
            'available_quantity' => $availableStock,
            'shortage' => $shortage,
            'issued_quantity' => $issuedQuantity,
            'has_inventory' => $availableStock > 0.00005,
        ];
    }

    return $rows;
}

/**
 * Compute FIFO-ordered available inventory batches for one component (read-only).
 * Matches the same physical stock rules as component_available_quantity().
 *
 * @return array<int, array<string, mixed>>
 */
function production_component_fifo_batches(PDO $pdo, int $componentId): array
{
    $stmt = $pdo->prepare(
        'SELECT b.id, b.lot_number, b.received_date, b.available_quantity
           FROM inventory_batches b
          WHERE b.component_id = :component
            AND b.available_quantity > 0
          ORDER BY b.received_date, b.id'
    );
    $stmt->execute(['component' => $componentId]);
    $eligible = [];
    foreach ($stmt->fetchAll() as $batch) {
        $available = (float) $batch['available_quantity'];
        if ($available > 0.00005) {
            $eligible[] = [
                'id' => (int) $batch['id'],
                'lot_number' => $batch['lot_number'],
                'received_date' => $batch['received_date'],
                'available_quantity' => round($available, 4),
            ];
        }
    }
    return $eligible;
}

/**
 * Record actual component batch consumption for completed production devices using FIFO
 * over the component batches previously issued to that production order line.
 *
 * - Never deducts inventory_batches (stock was already deducted during material issue).
 * - Processes every BOM component independently.
 * - Idempotent per (device_serial_id, component_id): skips devices whose expected
 *   BOM consumption has already been recorded so repeated completion/sync never duplicates.
 *
 * @param array<string, mixed> $orderItem Row from production_order_items (needs id, bom_revision_id)
 * @param array<int, int> $deviceIds Newly created or existing device_serial_number_register IDs
 * @return array<int, array<string, mixed>> Per-component consumption summary
 */
function production_record_bom_consumption(
    PDO $pdo,
    array $orderItem,
    array $deviceIds,
    int $userId,
    string $note = 'Auto-recorded on production completion.'
): array {
    $orderItemId = (int) ($orderItem['id'] ?? 0);
    $bomRevisionId = isset($orderItem['bom_revision_id']) ? (int) $orderItem['bom_revision_id'] : 0;
    if ($orderItemId < 1 || $bomRevisionId < 1 || $deviceIds === []) {
        return [];
    }

    $bomStmt = $pdo->prepare(
        'SELECT bi.id AS bom_item_id,
                bi.component_id,
                bi.required_quantity,
                c.component_code,
                c.name AS component_name
           FROM bom_items bi
           JOIN components c ON c.id = bi.component_id
          WHERE bi.bom_revision_id = :bom
          ORDER BY bi.id, bi.component_id'
    );
    $bomStmt->execute(['bom' => $bomRevisionId]);
    $bomRows = $bomStmt->fetchAll();
    if ($bomRows === []) {
        return [];
    }

    $summary = [];
    $allocSelect = $pdo->prepare(
        "SELECT a.id AS allocation_id,
                a.batch_id,
                a.quantity_issued,
                a.quantity_consumed,
                a.quantity_returned,
                a.quantity_rejected,
                mi.id AS issue_item_id,
                mi.unit_id,
                mi.quantity_issued AS item_issued,
                mi.quantity_consumed AS item_consumed,
                mi.quantity_returned AS item_returned,
                mi.quantity_rejected AS item_rejected
           FROM outward_allocations a
           JOIN material_issue_items mi ON mi.id = a.material_issue_item_id
           JOIN material_outward o ON o.id = mi.material_outward_id
           JOIN inventory_batches b ON b.id = a.batch_id
          WHERE mi.production_order_item_id = :item
            AND mi.component_id = :component
            AND mi.status = 'approved'
            AND o.status = 'approved'
          ORDER BY b.received_date, b.id, a.id
          FOR UPDATE OF a, mi"
    );
    $existingUsageStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(quantity_used), 0)
           FROM device_component_batch_usage
          WHERE device_serial_id = :device
            AND component_id = :component'
    );
    $upsertUsageStmt = $pdo->prepare(
        'INSERT INTO device_component_batch_usage
            (device_serial_id, material_issue_item_id, component_id, component_batch_id, quantity_used, unit_id, recorded_by)
         VALUES (:device, :issue_item, :component, :batch, :quantity, :unit, :user)
         ON CONFLICT (device_serial_id, component_id, component_batch_id)
         DO UPDATE SET quantity_used = device_component_batch_usage.quantity_used + EXCLUDED.quantity_used'
    );
    $updateAllocStmt = $pdo->prepare(
        'UPDATE outward_allocations
            SET quantity_consumed = quantity_consumed + :quantity
          WHERE id = :id'
    );
    $updateItemStmt = $pdo->prepare(
        'UPDATE material_issue_items
            SET quantity_consumed = quantity_consumed + :quantity,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = :id'
    );
    $insertHistStmt = $pdo->prepare(
        "INSERT INTO material_issue_batch_history
            (outward_allocation_id, event_type, quantity, note, changed_by)
         VALUES (:allocation, 'consumed', :quantity, :note, :user)"
    );

    foreach ($bomRows as $bomRow) {
        $componentId = (int) $bomRow['component_id'];
        $requiredPerPcb = round((float) $bomRow['required_quantity'], 4);
        if ($requiredPerPcb <= 0.00005) {
            continue;
        }

        $allocSelect->execute([
            'item' => $orderItemId,
            'component' => $componentId,
        ]);
        $allocations = $allocSelect->fetchAll();

        // Track remaining balances per allocation and per issue item inside this loop.
        $allocRemaining = [];
        $itemRemaining = [];
        foreach ($allocations as $idx => $alloc) {
            $allocRemaining[$idx] = round(
                max(0.0, (float) $alloc['quantity_issued'] - (float) $alloc['quantity_consumed'] - (float) $alloc['quantity_returned'] - (float) $alloc['quantity_rejected']),
                4
            );
            $iid = (int) $alloc['issue_item_id'];
            if (!array_key_exists($iid, $itemRemaining)) {
                $itemRemaining[$iid] = round(
                    max(0.0, (float) $alloc['item_issued'] - (float) $alloc['item_consumed'] - (float) $alloc['item_returned'] - (float) $alloc['item_rejected']),
                    4
                );
            }
        }

        $newlyConsumed = 0.0;
        $shortageFromIssued = 0.0;
        $expectedForDevices = 0.0;

        foreach ($deviceIds as $rawDeviceId) {
            $deviceId = (int) $rawDeviceId;
            if ($deviceId < 1) {
                continue;
            }
            $expectedForDevices = round($expectedForDevices + $requiredPerPcb, 4);

            $existingUsageStmt->execute([
                'device' => $deviceId,
                'component' => $componentId,
            ]);
            $alreadyUsed = round((float) $existingUsageStmt->fetchColumn(), 4);
            $needed = round($requiredPerPcb - $alreadyUsed, 4);
            if ($needed <= 0.00005) {
                continue;
            }

            foreach ($allocations as $idx => $alloc) {
                if ($needed <= 0.00005) {
                    break;
                }
                $iid = (int) $alloc['issue_item_id'];
                $availHere = min($allocRemaining[$idx], $itemRemaining[$iid]);
                if ($availHere <= 0.00005) {
                    continue;
                }
                $take = round(min($needed, $availHere), 4);
                if ($take <= 0.00005) {
                    continue;
                }
                $takeFormatted = number_format($take, 4, '.', '');

                $upsertUsageStmt->execute([
                    'device' => $deviceId,
                    'issue_item' => $iid,
                    'component' => $componentId,
                    'batch' => (int) $alloc['batch_id'],
                    'quantity' => $takeFormatted,
                    'unit' => $alloc['unit_id'] !== null ? (int) $alloc['unit_id'] : null,
                    'user' => $userId,
                ]);
                $updateAllocStmt->execute([
                    'quantity' => $takeFormatted,
                    'id' => (int) $alloc['allocation_id'],
                ]);
                $updateItemStmt->execute([
                    'quantity' => $takeFormatted,
                    'id' => $iid,
                ]);
                $insertHistStmt->execute([
                    'allocation' => (int) $alloc['allocation_id'],
                    'quantity' => $takeFormatted,
                    'note' => $note,
                    'user' => $userId,
                ]);

                $allocRemaining[$idx] = round($allocRemaining[$idx] - $take, 4);
                $itemRemaining[$iid] = round($itemRemaining[$iid] - $take, 4);
                $needed = round($needed - $take, 4);
                $newlyConsumed = round($newlyConsumed + $take, 4);
            }

            if ($needed > 0.00005) {
                $shortageFromIssued = round($shortageFromIssued + $needed, 4);
            }
        }

        $summary[] = [
            'component_id' => $componentId,
            'component_code' => (string) $bomRow['component_code'],
            'expected_total' => $expectedForDevices,
            'newly_consumed' => $newlyConsumed,
            'short_from_issued' => $shortageFromIssued,
        ];
    }

    return $summary;
}
