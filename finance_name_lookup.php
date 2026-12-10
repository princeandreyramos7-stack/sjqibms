<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
// Suggestions while the Treasurer types "Received from (source)" or "Payee (Pay to)": matching active residents (choosing
// one also links the resident) and names already used on earlier collections or disbursements of the same type, most
// used first. Needs 2+ typed characters; at most 6 of each. Read only; the server re-checks everything on save.
require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!finance_can('create') && !finance_can('edit')) { http_response_code(403); echo json_encode(['error' => 'Access denied.']); exit; }
$connection = db();
if (!finance_ready($connection)) { echo json_encode(['residents' => [], 'names' => []]); exit; }
$type = (string) ($_GET['type'] ?? '') === 'income' ? 'income' : 'expense';
$query = mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100);
if (mb_strlen(preg_replace('/\s+/u', '', $query) ?? '') < 2) { echo json_encode(['residents' => [], 'names' => []]); exit; }
$like = '%' . addcslashes($query, '%_\\') . '%';

$statement = $connection->prepare("SELECT id, first_name, middle_name, last_name, suffix, purok FROM residents WHERE status = 'active' AND (CONCAT_WS(' ', first_name, middle_name, last_name, suffix) LIKE :a OR CONCAT_WS(' ', first_name, last_name) LIKE :b OR CONCAT_WS(', ', last_name, first_name) LIKE :c) ORDER BY last_name, first_name, id LIMIT 6");
$statement->execute(['a' => $like, 'b' => $like, 'c' => $like]);
$residents = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => residents_full_name($r), 'meta' => residents_purok_label((string) $r['purok'])], $statement->fetchAll());
$taken = array_map(static fn (array $r): string => mb_strtolower($r['name'], 'UTF-8'), $residents);

$statement = $connection->prepare('SELECT payor_or_payee AS name, COUNT(*) AS uses, MAX(id) AS last_id FROM finance_transactions WHERE type = :type AND payor_or_payee LIKE :like GROUP BY payor_or_payee ORDER BY uses DESC, last_id DESC LIMIT 10');
$statement->execute(['type' => $type, 'like' => $like]);
$names = [];
foreach ($statement->fetchAll() as $row) {
    if (in_array(mb_strtolower((string) $row['name'], 'UTF-8'), $taken, true)) continue;   // shown as the resident instead
    $names[] = ['name' => (string) $row['name'], 'uses' => (int) $row['uses']];
    if (count($names) === 6) break;
}
echo json_encode(['residents' => $residents, 'names' => $names], JSON_UNESCAPED_UNICODE);
