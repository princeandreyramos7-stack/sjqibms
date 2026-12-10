<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();

// Serves the photo or scan of a signed Borrower's Slip (at release or at return) from private storage to the System
// Administrator and the Treasurer only. The file name comes from the database record, never from the request, and the
// type is re-checked. Images open in the browser inside a sandbox with no scripts; PDFs are downloaded.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$kind = (string) ($_GET['kind'] ?? '');
$slip = null;
if ($id && in_array($kind, ['release', 'return'], true) && inventory_slips_ready($connection)) {
    $statement = $connection->prepare('SELECT slip_no, release_file, release_file_name, return_file, return_file_name FROM inventory_borrow_slips WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $id]);
    $slip = $statement->fetch() ?: null;
}
$path = $slip ? inventory_slip_file_path($slip[$kind . '_file']) : null;
if ($path === null) { http_response_code(404); exit('File not found.'); }
$mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!array_key_exists($mime, inventory_slip_file_types())) { http_response_code(404); exit('File not found.'); }
$download = preg_replace('/[^A-Za-z0-9._\- ]/', '_', (string) ($slip[$kind . '_file_name'] ?: $slip['slip_no'] . '-' . $kind)) ?: 'signed-slip';
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: ' . ($mime === 'application/pdf' ? 'attachment' : 'inline') . '; filename="' . $download . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; sandbox");
readfile($path);
