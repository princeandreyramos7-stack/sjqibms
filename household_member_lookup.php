<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/households.php';
// Resident search for "Household Head and Members" on Add Household (staff who manage households only): name matches
// of 2+ characters, up to 20. A resident who already has a current household, or is not Active / Pending, is listed
// but cannot be added here (one active household per resident; transfers go through Manage Household Assignment).
// Read-only; the server checks every chosen resident again when the household is saved.
households_require_manage();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$connection = db();
$term = mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100);
if (mb_strlen(preg_replace('/\s+/u', '', $term) ?? '') < 2) { echo json_encode(['results' => []]); exit; }
$results = [];
// Edit Household passes its own id: its current members are not "in another household".
$household = filter_var($_GET['household'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
foreach (households_search_residents($connection, $term, $household) as $row) {
    $reason = $row['current_household_id'] !== null && (int) $row['current_household_id'] !== $household ? 'Already in household ' . $row['current_household_no'] . ' (use Transfer in Manage Household Assignment)'
        : ((int) $row['previous_member'] === 1 && (int) $row['current_household_id'] !== $household ? 'Previously a member of this household (rejoining is not supported)'
        : (!in_array($row['status'], ['active', 'pending'], true) ? residents_status_labels()[$row['status']] . ': change the status first' : null));
    $results[] = [
        'id' => (int) $row['id'],
        'name' => residents_full_name($row),
        'meta' => '#' . $row['id'] . ' · ' . ($row['birth_date'] ? 'Born ' . substr((string) $row['birth_date'], 0, 4) : 'Birth year unknown') . ' · ' . residents_purok_label((string) $row['purok']) . ' · ' . (residents_status_labels()[$row['status']] ?? $row['status']),
        'active' => $row['status'] === 'active',
        'sex' => (string) ($row['sex'] ?? ''),
        'blocked' => $reason,
    ];
}
echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
