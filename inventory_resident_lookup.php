<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
// Resident lookup for the Borrower's Slip (System Administrator and Treasurer): active residents whose name matches,
// with their Purok, address and contact number to fill the slip. Needs 2+ typed characters; at most 8 results.
// Read only; the slip form re-reads the chosen resident by ID on save.
require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!inventory_can_manage()) { http_response_code(403); echo json_encode(['error' => 'Access denied.']); exit; }
$query = mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100);
if (mb_strlen(preg_replace('/\s+/u', '', $query) ?? '') < 2) { echo json_encode(['results' => []]); exit; }
$like = '%' . addcslashes($query, '%_\\') . '%';
$statement = db()->prepare("SELECT id, first_name, middle_name, last_name, suffix, purok, address, contact_number FROM residents WHERE status = 'active' AND (CONCAT_WS(' ', first_name, middle_name, last_name, suffix) LIKE :a OR CONCAT_WS(' ', first_name, last_name) LIKE :b OR CONCAT_WS(', ', last_name, first_name) LIKE :c) ORDER BY last_name, first_name LIMIT 8");
$statement->execute(['a' => $like, 'b' => $like, 'c' => $like]);
$results = array_map(static fn (array $r): array => [
    'id' => (int) $r['id'],
    'name' => residents_full_name($r),
    'meta' => residents_purok_label((string) $r['purok']) . ($r['contact_number'] ? ' · ' . $r['contact_number'] : ''),
    'address' => residents_collapse((string) $r['address']),
    'contact' => (string) ($r['contact_number'] ?? ''),
], $statement->fetchAll());
echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
