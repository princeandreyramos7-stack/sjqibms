<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/assistance.php';
assistance_require_view();
$connection = db();

// Serves a proof file of Relief & Assistance (payout or record) from private storage to staff who can view the module.
// The Treasurer cannot open files of Medical or Medicine Assistance. The stored name comes from the database, never from
// the request, and the type is checked again. Images open in the browser inside a sandbox with no scripts; PDFs are
// downloaded. Archived files are not served.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$row = null;
if ($id && assistance_ready($connection) && assistance_payouts_ready($connection)) {
    $statement = $connection->prepare('SELECT f.*, p.assistance_type AS payout_type FROM assistance_attachments f LEFT JOIN assistance_payouts p ON p.id = f.payout_id WHERE f.id = :id AND f.archived_at IS NULL LIMIT 1');
    $statement->execute(['id' => $id]);
    $row = $statement->fetch() ?: null;
}
if ($row !== null) {
    $visible = $row['payout_id'] !== null
        ? assistance_payout_visible(['assistance_type' => $row['payout_type']])
        : (($entry = assistance_find($connection, (int) $row['distribution_id'])) !== null && assistance_record_visible($connection, $entry));
    if (!$visible) $row = null;
}
$path = $row ? assistance_file_path($row['file']) : null;
if ($path === null) { http_response_code(404); exit('File not found.'); }
$mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!array_key_exists($mime, assistance_file_types())) { http_response_code(404); exit('File not found.'); }
$download = preg_replace('/[^A-Za-z0-9._\- ]/', '_', (string) $row['file_name']) ?: 'assistance-proof';
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: ' . ($mime === 'application/pdf' ? 'attachment' : 'inline') . '; filename="' . $download . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; sandbox");
readfile($path);
