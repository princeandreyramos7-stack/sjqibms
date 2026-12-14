<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/assistance.php';
// Beneficiary list for Relief & Assistance (staff who record assistance only).
//   type=resident  : active residents (A–Z) — search by name.
//   type=household : households with at least one current active member — search by household no., head or member name.
// Choose a Purok or "All Puroks"; a priority group (PWD / Solo Parent / Senior Citizen 60+) or an added sector
// (group=sector_<id>, such as 4P's) narrows the list. First 50 results; each carries the
// priority groups (for a household, from its current members). The server reads the beneficiary again on save.
require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!assistance_can_manage()) { http_response_code(403); echo json_encode(['error' => 'Access denied.']); exit; }
$connection = db();
$empty = ['results' => [], 'total' => 0, 'searching' => false, 'purok' => null, 'group' => null];
if (!assistance_ready($connection)) { echo json_encode($empty); exit; }
$type = (string) ($_GET['type'] ?? 'resident') === 'household' ? 'household' : 'resident';
$group = (string) ($_GET['group'] ?? '');
$sector = assistance_sector_id($group);   // an added sector such as 4P's ('sector_4')
if ($sector === null && !array_key_exists($group, assistance_priority_groups())) $group = '';
$purok = residents_collapse((string) ($_GET['purok'] ?? ''));
$all_puroks = $purok === 'all';
if (!$all_puroks && ($purok === '' || !in_array($purok, disaster_vulnerable_puroks($connection), true))) { echo json_encode($empty); exit; }
// areas=1,3: All Puroks narrowed to the Puroks affected by the incident chosen on the form ("All affected Puroks").
$areas = $all_puroks ? array_values(array_intersect(array_map('trim', explode(',', (string) ($_GET['areas'] ?? ''))), disaster_vulnerable_puroks($connection))) : [];
$area_params = [];
foreach ($areas as $index => $area) $area_params['area' . $index] = $area;
$area_marks = implode(', ', array_map(static fn (string $key): string => ':' . $key, array_keys($area_params)));
$query = mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100);
// full=1: the list shown open under the search box (Household / One resident) — up to 200; a group list shows 50.
$limit = (string) ($_GET['full'] ?? '') === '1' ? 200 : 50;
// pick=1: "Select all" on the form — every match (up to the most that can be ticked), id, name and Purok only.
$pick_all = (string) ($_GET['pick'] ?? '') === '1';
$searching = mb_strlen(preg_replace('/\s+/u', '', $query) ?? '') >= 2;
$params = [];
$like = '%' . addcslashes($query, '%_\\') . '%';
$flag = ['pwd' => 'is_pwd', 'solo_parent' => 'is_solo_parent'][$group] ?? null;
$senior = $group === 'senior';
if ($type === 'resident') {
    $where = "r.status = 'active'";
    if (!$all_puroks) { $where .= ' AND r.purok = :purok'; $params['purok'] = $purok; }
    if ($area_params !== []) { $where .= " AND r.purok IN ($area_marks)"; $params += $area_params; }
    if ($flag !== null) $where .= " AND r.$flag = 1";
    if ($senior) { $where .= ' AND r.birth_date IS NOT NULL AND r.birth_date <= :senior'; $params['senior'] = assistance_senior_cutoff(); }
    if ($sector !== null) { $where .= ' AND EXISTS (SELECT 1 FROM resident_sector_members sm WHERE sm.resident_id = r.id AND sm.sector_id = :sector)'; $params['sector'] = $sector; }
    if ($searching) { $where .= " AND (CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name, r.suffix) LIKE :a OR CONCAT_WS(' ', r.first_name, r.last_name) LIKE :b OR CONCAT_WS(', ', r.last_name, r.first_name) LIKE :c)"; $params += ['a' => $like, 'b' => $like, 'c' => $like]; }
    if ($pick_all) {
        $statement = $connection->prepare("SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.purok FROM residents r WHERE $where ORDER BY r.last_name, r.first_name, r.id LIMIT " . ASSISTANCE_MAX_PICK);
        $statement->execute($params);
        echo json_encode(['results' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => residents_full_name($row), 'purok' => (string) $row['purok']], $statement->fetchAll())], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $count = $connection->prepare("SELECT COUNT(*) FROM residents r WHERE $where");
    $count->execute($params);
    // The whole list (not a search): how many have a birth date to check (age 120 or above, or none recorded).
    if (!$searching) {
        $odd_count = $connection->prepare("SELECT COUNT(*) FROM residents r WHERE $where AND (r.birth_date IS NULL OR r.birth_date <= :old)");
        $odd_count->execute($params + ['old' => (new DateTimeImmutable('today'))->modify('-' . ASSISTANCE_BIRTH_CHECK_AGE . ' years')->format('Y-m-d')]);
        $birth_check = (int) $odd_count->fetchColumn();
    }
    // All residents (no group): how many of them are below 18, shown with the payout list before saving.
    if ($group === '' && !$searching) {
        $minor_count = $connection->prepare("SELECT COUNT(*) FROM residents r WHERE $where AND r.birth_date IS NOT NULL AND r.birth_date > :adult");
        $minor_count->execute($params + ['adult' => (new DateTimeImmutable('today'))->modify('-18 years')->format('Y-m-d')]);
        $minors = (int) $minor_count->fetchColumn();
    }
    $statement = $connection->prepare("SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.birth_date, r.purok, r.is_pwd, r.is_solo_parent FROM residents r WHERE $where ORDER BY r.last_name, r.first_name, r.id LIMIT $limit");
    $statement->execute($params);
    $results = array_map(static function (array $row): array {
        $age = residents_age($row['birth_date']);
        $name = residents_full_name($row);
        return ['id' => (int) $row['id'], 'purok' => (string) $row['purok'], 'name' => $name, 'receiver' => $name, 'meta' => residents_purok_label((string) $row['purok']) . ($age !== null ? ' · ' . $age . ' yr' . ($age === 1 ? '' : 's') : ''), 'groups' => assistance_lookup_groups(assistance_beneficiary_groups('resident', $row)), 'check' => $age === null || $age >= ASSISTANCE_BIRTH_CHECK_AGE];
    }, $statement->fetchAll());
} else {
    $member = "FROM resident_households rh INNER JOIN residents m ON m.id = rh.resident_id WHERE rh.household_id = h.id AND rh.left_at IS NULL AND m.status = 'active'";
    $where = "EXISTS (SELECT 1 $member)" . (residents_household_lifecycle_ready($connection) ? ' AND h.closed_at IS NULL' : '');   // closed households receive nothing
    if (!$all_puroks) { $where .= ' AND h.purok = :purok'; $params['purok'] = $purok; }
    if ($area_params !== []) { $where .= " AND h.purok IN ($area_marks)"; $params += $area_params; }
    if ($flag !== null) $where .= " AND EXISTS (SELECT 1 $member AND m.$flag = 1)";
    if ($senior) { $where .= " AND EXISTS (SELECT 1 $member AND m.birth_date IS NOT NULL AND m.birth_date <= :senior)"; $params['senior'] = assistance_senior_cutoff(); }
    if ($sector !== null) { $where .= " AND EXISTS (SELECT 1 $member AND EXISTS (SELECT 1 FROM resident_sector_members sm WHERE sm.resident_id = m.id AND sm.sector_id = :sector))"; $params['sector'] = $sector; }
    // Any current member's name finds the household (full name with middle name and suffix, or first and last name).
    if ($searching) { $where .= " AND (h.household_no LIKE :a OR CONCAT_WS(' ', hr.first_name, hr.last_name) LIKE :b OR EXISTS (SELECT 1 $member AND (CONCAT_WS(' ', m.first_name, m.last_name) LIKE :c OR CONCAT_WS(' ', m.first_name, m.middle_name, m.last_name, m.suffix) LIKE :d)))"; $params += ['a' => $like, 'b' => $like, 'c' => $like, 'd' => $like]; }
    // With an incident chosen on the form, each household shows whether it was already served for it.
    $incident = filter_var($_GET['incident'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    $matched = $connection->prepare("SELECT m.first_name, m.middle_name, m.last_name, m.suffix FROM resident_households rh INNER JOIN residents m ON m.id = rh.resident_id WHERE rh.household_id = :household AND rh.left_at IS NULL AND m.status = 'active' AND (CONCAT_WS(' ', m.first_name, m.last_name) LIKE :c OR CONCAT_WS(' ', m.first_name, m.middle_name, m.last_name, m.suffix) LIKE :d) LIMIT 1");
    $from = "FROM households h LEFT JOIN residents hr ON hr.id = h.household_head_resident_id WHERE $where";
    if ($pick_all) {
        $statement = $connection->prepare("SELECT h.id, h.household_no, h.purok, hr.first_name, hr.middle_name, hr.last_name, hr.suffix $from ORDER BY h.household_no, h.id LIMIT " . ASSISTANCE_MAX_PICK);
        $statement->execute($params);
        echo json_encode(['results' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => assistance_household_label($row), 'purok' => (string) $row['purok']], $statement->fetchAll())], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $count = $connection->prepare("SELECT COUNT(*) $from");
    $count->execute($params);
    $statement = $connection->prepare("SELECT h.id $from ORDER BY h.household_no, h.id LIMIT $limit");
    $statement->execute($params);
    $results = [];
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $household_id) {
        $household = assistance_household($connection, (int) $household_id);
        if ($household === null) continue;
        $member_hit = '';
        if ($searching) {
            $matched->execute(['household' => $household['id'], 'c' => $like, 'd' => $like]);
            $hit = $matched->fetch();
            if ($hit && residents_full_name($hit) !== trim(residents_full_name($household))) $member_hit = ' · Member: ' . residents_full_name($hit);
        }
        $claim = $incident !== null ? assistance_household_claim($connection, (int) $household['id'], $incident) : null;
        $results[] = ['id' => (int) $household['id'], 'purok' => (string) $household['purok'], 'name' => assistance_household_label($household), 'receiver' => trim(residents_full_name($household)), 'members' => assistance_household_members($connection, (int) $household['id']), 'meta' => residents_purok_label((string) $household['purok']) . ' · ' . (int) $household['members'] . ' member' . ((int) $household['members'] === 1 ? '' : 's') . $member_hit, 'groups' => assistance_lookup_groups(assistance_beneficiary_groups('household', $household)), 'claimed' => $claim === null ? null : 'Already Claimed: ' . assistance_claim_text($claim)];
    }
}
echo json_encode(['results' => $results, 'total' => (int) $count->fetchColumn(), 'minors' => $minors ?? 0, 'birth_check' => $birth_check ?? 0, 'searching' => $searching, 'purok' => $all_puroks ? ($areas !== [] ? implode(' and ', array_map('residents_purok_label', $areas)) : 'all Puroks') : residents_purok_label($purok), 'group' => $group !== '' ? (assistance_priority_groups()[$group] ?? assistance_sector_groups()[$group]) : null], JSON_UNESCAPED_UNICODE);

function assistance_lookup_groups(array $groups): array
{
    return array_map(static fn (string $key): array => ['key' => $key, 'label' => assistance_priority_groups()[$key]], $groups);
}
