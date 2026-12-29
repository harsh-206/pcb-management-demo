<?php
require_once __DIR__ . '/bootstrap.php';

const DOCUMENT_MAX_BYTES = 10485760;

function private_document_root(): string
{
    $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($documentRoot === false) {
        throw new RuntimeException('The web root could not be resolved.');
    }
    $configured = getenv('PRIVATE_STORAGE_PATH');
    $privateRoot = (is_string($configured) && trim($configured) !== '')
        ? trim($configured)
        : (dirname($documentRoot) . DIRECTORY_SEPARATOR . 'pcb_management_private');
    if (!is_dir($privateRoot) && !mkdir($privateRoot, 0700, true) && !is_dir($privateRoot)) {
        throw new RuntimeException('Private document storage could not be created.');
    }
    $resolvedRoot = realpath($privateRoot);
    $docRootPrefix = rtrim(strtolower($documentRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($resolvedRoot === false || str_starts_with(strtolower($resolvedRoot) . DIRECTORY_SEPARATOR, $docRootPrefix)) {
        throw new RuntimeException('Private document storage must be outside the public web root.');
    }
    return $resolvedRoot;
}

function validate_document_upload(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [];
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
        throw new InvalidArgumentException('The document upload did not complete successfully.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > DOCUMENT_MAX_BYTES) {
        throw new InvalidArgumentException('Documents must be between 1 byte and 10 MB.');
    }

    $originalName = basename((string) ($file['name'] ?? 'document'));
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $nameMatch = [];
    if (preg_match('/\A.{0,255}/us', $originalName, $nameMatch) === 1) {
        $originalName = $nameMatch[0];
    } else {
        $originalName = 'document.' . $extension;
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
    if (in_array($extension, ['docx', 'xlsx'], true)) {
        if (!class_exists(ZipArchive::class)) throw new InvalidArgumentException('Office document validation is unavailable.');
        $archive = new ZipArchive();
        $opened = $archive->open((string) $file['tmp_name'], ZipArchive::CHECKCONS);
        $expectedEntry = $extension === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
        $validOffice = $opened === true && $archive->locateName('[Content_Types].xml') !== false && $archive->locateName($expectedEntry) !== false;
        if ($opened === true) $archive->close();
        if (!$validOffice) throw new InvalidArgumentException('The uploaded Office document is not valid.');
        return [$originalName, $extension, 'application/vnd.openxmlformats-officedocument.' . ($extension === 'docx' ? 'wordprocessingml.document' : 'spreadsheetml.sheet'), $size];
    }

    $allowed = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/CDFV2', 'application/x-ole-storage'],
        'docx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls' => ['application/vnd.ms-excel', 'application/x-tika-msoffice', 'application/CDFV2', 'application/x-ole-storage'],
        'xlsx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'csv' => ['text/plain', 'text/csv', 'application/csv'],
        'txt' => ['text/plain'],
    ];
    if (!isset($allowed[$extension]) || !in_array($mime, $allowed[$extension], true)) {
        if (in_array($extension, ['docx', 'xlsx'], true) && $mime === 'application/zip' && class_exists(ZipArchive::class)) {
            $archive = new ZipArchive();
            $opened = $archive->open((string) $file['tmp_name'], ZipArchive::CHECKCONS);
            $expectedEntry = $extension === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
            $validOffice = $opened === true && $archive->locateName('[Content_Types].xml') !== false
                && $archive->locateName($expectedEntry) !== false;
            if ($opened === true) $archive->close();
            if ($validOffice) {
                return [$originalName, $extension, 'application/vnd.openxmlformats-officedocument.' . ($extension === 'docx' ? 'wordprocessingml' : 'spreadsheetml') . '.' . ($extension === 'docx' ? 'document' : 'sheet'), $size];
            }
        }
        throw new InvalidArgumentException('Allowed document types are PDF, DOC/DOCX, XLS/XLSX, JPG/JPEG, and PNG.');
    }
    return [$originalName, $extension, $mime, $size];
}

function store_private_document(PDO $pdo, array $file, string $entityType, int $entityId, int $userId): ?array
{
    $details = validate_document_upload($file);
    if ($details === []) {
        return null;
    }
    [$originalName, $extension, $mimeType, $size] = $details;
    $root = private_document_root();
    $storageKey = bin2hex(random_bytes(24));
    $destination = $root . DIRECTORY_SEPARATOR . $storageKey;
    if (!move_uploaded_file((string) $file['tmp_name'], $destination)) {
        throw new RuntimeException('The uploaded document could not be stored.');
    }
    chmod($destination, 0600);

    try {
        $revisionQuery = $pdo->prepare(
            'SELECT COALESCE(MAX(revision_number), 0) + 1
             FROM documents WHERE entity_type = :entity_type AND entity_id = :entity_id'
        );
        $revisionQuery->execute(['entity_type' => $entityType, 'entity_id' => $entityId]);
        $revision = (int) $revisionQuery->fetchColumn();
        $insert = $pdo->prepare(
            'INSERT INTO documents (entity_type, entity_id, original_name, storage_key, mime_type, file_size, sha256, revision_number, uploaded_by)
             VALUES (:entity_type, :entity_id, :original_name, :storage_key, :mime_type, :file_size, :sha256, :revision_number, :uploaded_by)
             RETURNING id'
        );
        $insert->execute([
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'original_name' => $originalName,
            'storage_key' => $storageKey,
            'mime_type' => $mimeType,
            'file_size' => $size,
            'sha256' => hash_file('sha256', $destination),
            'revision_number' => $revision,
            'uploaded_by' => $userId,
        ]);
        return ['id' => (int) $insert->fetchColumn(), 'storage_key' => $storageKey];
    } catch (Throwable $exception) {
        @unlink($destination);
        throw $exception;
    }
}

function remove_private_document_file(string $storageKey): void
{
    if (!preg_match('/\A[a-f0-9]{48}\z/', $storageKey)) {
        return;
    }
    $path = private_document_root() . DIRECTORY_SEPARATOR . $storageKey;
    if (is_file($path)) {
        @unlink($path);
    }
}

/**
 * Validate a QC document upload allowing general file formats up to DOCUMENT_MAX_BYTES,
 * while blocking executable/script extensions that pose server or XSS risk.
 */
function validate_qc_upload(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [];
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
        throw new InvalidArgumentException('The document upload did not complete successfully.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > DOCUMENT_MAX_BYTES) {
        throw new InvalidArgumentException('QC documents must be between 1 byte and 10 MB.');
    }

    $originalName = basename((string) ($file['name'] ?? 'document'));
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $blockedExtensions = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar',
        'exe', 'bat', 'cmd', 'com', 'msi', 'ps1', 'vbs', 'sh', 'bash',
        'js', 'mjs', 'cjs', 'html', 'htm', 'xhtml', 'svg', 'swf', 'htaccess',
    ];
    if ($extension !== '' && in_array($extension, $blockedExtensions, true)) {
        throw new InvalidArgumentException('Executable or script file formats are not allowed for security reasons.');
    }
    if (preg_match('/\A.{0,255}/us', $originalName, $nameMatch) === 1 && $nameMatch[0] !== '') {
        $originalName = $nameMatch[0];
    } else {
        $originalName = $extension !== '' ? ('document.' . $extension) : 'document';
    }
    $detectedMime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
    $mimeType = is_string($detectedMime) && $detectedMime !== '' ? $detectedMime : 'application/octet-stream';
    if (in_array($extension, ['docx', 'xlsx'], true) && class_exists(ZipArchive::class)) {
        $archive = new ZipArchive();
        $opened = $archive->open((string) $file['tmp_name'], ZipArchive::CHECKCONS);
        $expectedEntry = $extension === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
        $validOffice = $opened === true && $archive->locateName('[Content_Types].xml') !== false && $archive->locateName($expectedEntry) !== false;
        if ($opened === true) {
            $archive->close();
        }
        if ($validOffice) {
            $mimeType = 'application/vnd.openxmlformats-officedocument.' . ($extension === 'docx' ? 'wordprocessingml.document' : 'spreadsheetml.sheet');
        }
    }
    return [$originalName, $extension, $mimeType, $size];
}

/**
 * Store a QC document allowing safe general formats, returning its new DB row info.
 */
function store_private_qc_document(PDO $pdo, array $file, string $entityType, int $entityId, int $userId): ?array
{
    $details = validate_qc_upload($file);
    if ($details === []) {
        return null;
    }
    [$originalName, $extension, $mimeType, $size] = $details;
    $root = private_document_root();
    $storageKey = bin2hex(random_bytes(24));
    $destination = $root . DIRECTORY_SEPARATOR . $storageKey;
    if (!move_uploaded_file((string) $file['tmp_name'], $destination)) {
        throw new RuntimeException('The uploaded document could not be stored.');
    }
    chmod($destination, 0600);

    try {
        $revisionQuery = $pdo->prepare(
            'SELECT COALESCE(MAX(revision_number), 0) + 1
             FROM documents WHERE entity_type = :entity_type AND entity_id = :entity_id'
        );
        $revisionQuery->execute(['entity_type' => $entityType, 'entity_id' => $entityId]);
        $revision = (int) $revisionQuery->fetchColumn();
        $insert = $pdo->prepare(
            'INSERT INTO documents (entity_type, entity_id, original_name, storage_key, mime_type, file_size, sha256, revision_number, uploaded_by)
             VALUES (:entity_type, :entity_id, :original_name, :storage_key, :mime_type, :file_size, :sha256, :revision_number, :uploaded_by)
             RETURNING id'
        );
        $insert->execute([
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'original_name' => $originalName,
            'storage_key' => $storageKey,
            'mime_type' => $mimeType,
            'file_size' => $size,
            'sha256' => hash_file('sha256', $destination),
            'revision_number' => $revision,
            'uploaded_by' => $userId,
        ]);
        return ['id' => (int) $insert->fetchColumn(), 'storage_key' => $storageKey, 'original_name' => $originalName];
    } catch (Throwable $exception) {
        @unlink($destination);
        throw $exception;
    }
}

function render_document_list(PDO $pdo, string $entityType, int $entityId): void
{
    $query = $pdo->prepare(
        'SELECT id, original_name, revision_number, created_at
         FROM documents WHERE entity_type = :entity_type AND entity_id = :entity_id
         ORDER BY revision_number DESC, id DESC'
    );
    $query->execute(['entity_type' => $entityType, 'entity_id' => $entityId]);
    $documents = $query->fetchAll();
    if ($documents === []) {
        echo '<span class="text-secondary small">No documents attached.</span>';
        return;
    }
    echo '<ul class="list-unstyled mb-0">';
    foreach ($documents as $document) {
        echo '<li><a href="' . e(APP_BASE) . '/documents/download.php?id=' . e($document['id']) . '"><i class="bi bi-paperclip me-1"></i>'
            . e($document['original_name']) . '</a><span class="text-secondary small"> · rev ' . e($document['revision_number']) . '</span></li>';
    }
    echo '</ul>';
}
