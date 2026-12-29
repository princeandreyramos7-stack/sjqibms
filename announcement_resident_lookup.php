<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/announcements.php';
// Resident search for "Specific Residents" on the announcement form (staff who manage announcements only): active,
// not archived residents whose name matches 2+ typed characters, A–Z, up to 20. Returns the name and a short detail
// (Purok, whether the text can be sent, portal account). The server checks the picked residents again on save.
require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!announcements_can_manage()) { http_response_code(403); echo json_encode(['error' => 'Access denied.']); exit; }
$connection = db();
$query = mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100);
if (!announcements_recipients_ready($connection) || mb_strlen(preg_replace('/\s+/u', '', $query) ?? '') < 2) { echo json_encode(['results' => []]); exit; }
$like = '%' . addcslashes($query, '%_\\') . '%';
$archived = residents_archive_ready($connection) ? ' AND r.archived_at IS NULL' : '';
$statement = $connection->prepare("SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.purok, r.contact_number, EXISTS (SELECT 1 FROM users u WHERE u.resident_id = r.id AND u.status = 'active') AS has_account FROM residents r WHERE r.status = 'active'$archived AND (CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name, r.suffix) LIKE :a OR CONCAT_WS(' ', r.first_name, r.last_name) LIKE :b OR CONCAT_WS(', ', r.last_name, r.first_name) LIKE :c) ORDER BY r.last_name, r.first_name, r.id LIMIT 20");
$statement->execute(['a' => $like, 'b' => $like, 'c' => $like]);
echo json_encode(['results' => array_map('announcements_recipient_item', $statement->fetchAll())], JSON_UNESCAPED_UNICODE);
