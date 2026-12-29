<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/production_stock.php';
require_login();

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$bomRevisionId = filter_var($_GET['bom_revision_id'] ?? null, FILTER_VALIDATE_INT);
$quantityRaw = trim((string) ($_GET['quantity'] ?? '0'));
$orderItemId = filter_var($_GET['production_order_item_id'] ?? null, FILTER_VALIDATE_INT);
$orderItemId = ($orderItemId !== false && $orderItemId !== null && $orderItemId > 0) ? (int) $orderItemId : null;

if ($bomRevisionId === false || $bomRevisionId === null || $bomRevisionId < 1) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Select a valid BOM revision.']);
    exit;
}

$quantity = (is_numeric($quantityRaw) && (float) $quantityRaw > 0 && (float) $quantityRaw < 100000000000000)
    ? (float) $quantityRaw
    : 0.0;

try {
    $bomCheck = $pdo->prepare(
        "SELECT r.id, r.pcb_version_id, r.revision_number, m.model_code, v.version_number
           FROM bom_revisions r
           JOIN pcb_versions v ON v.id = r.pcb_version_id
           JOIN pcb_models m ON m.id = v.model_id
          WHERE r.id = :bom"
    );
    $bomCheck->execute(['bom' => $bomRevisionId]);
    $bom = $bomCheck->fetch();
    if (!$bom) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'BOM revision not found.']);
        exit;
    }

    $rows = production_bom_requirements($pdo, (int) $bomRevisionId, $quantity, $orderItemId);
    echo json_encode([
        'ok' => true,
        'bom_revision_id' => (int) $bom['id'],
        'pcb_version_id' => (int) $bom['pcb_version_id'],
        'label' => $bom['model_code'] . ' · ' . $bom['version_number'] . ' · Rev ' . $bom['revision_number'],
        'quantity' => $quantity,
        'rows' => $rows,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    error_log(sprintf(
        '[BOM Requirements API] %s bom=%d: %s',
        $exception::class,
        (int) $bomRevisionId,
        $exception->getMessage()
    ));
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load BOM component requirements.']);
}
