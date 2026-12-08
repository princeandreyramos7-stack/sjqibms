<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_prep.php';
// Search for the BDRRMC member form (Disaster Management managers only): active officials (Officials) and active
// residents whose name matches 2+ typed characters, officials first, up to 15 of each. Returns name, a short detail
// (position / purok) and the contact number to fill in. The server re-reads the person on save.
require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!disaster_can_manage()) { http_response_code(403); echo json_encode(['error' => 'Access denied.']); exit; }
$connection = db();
$query = mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100);
if (!disaster_bdrrmc_ready($connection) || mb_strlen(preg_replace('/\s+/u', '', $query) ?? '') < 2) { echo json_encode(['results' => []]); exit; }

$like = '%' . addcslashes($query, '%_\\') . '%';
$results = [];
$statement = $connection->prepare("SELECT id, full_name, position, contact_number FROM barangay_personnel WHERE status <> 'inactive' AND full_name LIKE :q ORDER BY full_name LIMIT 15");
$statement->execute(['q' => $like]);
foreach ($statement->fetchAll() as $row) {
    $results[] = ['kind' => 'personnel', 'id' => (int) $row['id'], 'name' => residents_collapse((string) $row['full_name']), 'detail' => 'Official · ' . $row['position'], 'contact' => disaster_ph_mobile((string) $row['contact_number']) ?? ''];
}
$statement = $connection->prepare("SELECT id, first_name, middle_name, last_name, suffix, purok, contact_number FROM residents WHERE status = 'active' AND (CONCAT_WS(' ', first_name, middle_name, last_name, suffix) LIKE :q1 OR CONCAT_WS(' ', first_name, last_name) LIKE :q2) ORDER BY last_name, first_name, id LIMIT 15");
$statement->execute(['q1' => $like, 'q2' => $like]);
foreach ($statement->fetchAll() as $row) {
    $results[] = ['kind' => 'resident', 'id' => (int) $row['id'], 'name' => residents_full_name($row), 'detail' => 'Resident' . ($row['purok'] ? ' · Purok ' . $row['purok'] : ''), 'contact' => disaster_ph_mobile((string) $row['contact_number']) ?? ''];
}
echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
