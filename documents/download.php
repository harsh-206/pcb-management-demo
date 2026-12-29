<?php
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($id === false || $id === null || $id < 1) {
    http_response_code(404);
    exit('Document not found.');
}
$query = $pdo->prepare(
    'SELECT storage_key, original_name, mime_type, file_size
     FROM documents WHERE id = :id'
);
$query->execute(['id' => $id]);
$document = $query->fetch();
if (!is_array($document) || !preg_match('/\A[a-f0-9]{48}\z/', $document['storage_key'])) {
    http_response_code(404);
    exit('Document not found.');
}

$root = private_document_root();
$path = $root . DIRECTORY_SEPARATOR . $document['storage_key'];
$resolvedPath = realpath($path);
if ($resolvedPath === false || dirname($resolvedPath) !== $root || !is_file($resolvedPath)) {
    http_response_code(404);
    exit('Document not found.');
}

$name = (string) $document['original_name'];
$fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'document';
header('Content-Type: ' . $document['mime_type']);
header('Content-Length: ' . (int) $document['file_size']);
$browserViewTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'text/plain'];
if (($_GET['action'] ?? '') === 'view' && in_array((string) $document['mime_type'], $browserViewTypes, true)) {
    header('Content-Disposition: inline; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
} else {
    header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
}
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($resolvedPath);
