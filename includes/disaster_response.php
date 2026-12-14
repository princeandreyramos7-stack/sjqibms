<?php
declare(strict_types=1);

require_once __DIR__ . '/disaster_prep.php';

// Disaster Management — response (migration 20261001_disaster_response): evacuation tracking and disaster alerts.
// A "family" is a household; a resident without a current household is checked in alone. The same family can be
// checked in at only one center at a time (checked here under a lock and guarded by a UNIQUE key in the table).
// A center is marked Full automatically when its evacuees reach the capacity, and Open again when space frees up.

function disaster_response_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $check = $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('drr_records', 'drr_evacuation_centers', 'drr_evacuations', 'drr_alerts', 'drr_alert_areas')");
        $ready = (int) $check->fetchColumn() === 5;
    }
    return $ready;
}

function disaster_format_datetime(?string $value): string
{
    if (!$value) return '';
    $date = date_create($value);
    return $date ? $date->format('M j, Y g:i A') : $value;
}

// "2026-09-26T14:30" (datetime-local) → "2026-09-26 14:30:00", or null when invalid.
function disaster_valid_datetime(string $value): ?string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
    return $parsed && $parsed->format('Y-m-d\TH:i') === $value ? $parsed->format('Y-m-d H:i:s') : null;
}

// Incidents a family can be checked in for (or relief given for): incident records that are not archived, cancelled or
// completed, plus the one already on a record.
function disaster_open_incidents(PDO $connection, ?int $include_id = null): array
{
    $statement = $connection->prepare("SELECT d.id, d.reference_no, d.title, d.status, d.record_date, a.name AS area_name FROM drr_records d INNER JOIN drr_areas a ON a.id = d.area_id WHERE d.record_type = 'incident' AND ((d.archived_at IS NULL AND d.status IN ('planned', 'monitoring', 'ongoing', 'recovery')) OR d.id = :include) ORDER BY d.record_date DESC, d.id DESC");
    $statement->execute(['include' => $include_id ?? 0]);
    return $statement->fetchAll();
}

// All incident records (any status) for filters and reports.
function disaster_all_incidents(PDO $connection): array
{
    return $connection->query("SELECT d.id, d.reference_no, d.title, d.status, d.archived_at FROM drr_records d WHERE d.record_type = 'incident' ORDER BY d.record_date DESC, d.id DESC")->fetchAll();
}

function disaster_incident_label(array $incident): string
{
    return $incident['reference_no'] . ' — ' . $incident['title'];
}

// ── Members and non-resident evacuees (migration 20261206_drr_evacuee_members) ──────────────────────────────
// drr_evacuee_members: who of the family came (members can leave before the rest); drr_evacuee_guests: evacuees who
// are not residents of the barangay. Before the migration the pages work as before (a count per family).

function disaster_members_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('drr_evacuee_members', 'drr_evacuee_guests')")->fetchColumn() === 2;
    return $ready;
}

// Persons of a check-in row (alias) still in the center: the persons checked in minus the members who already left.
function disaster_evac_persons_sql(PDO $connection, string $alias): string
{
    if (!disaster_members_ready($connection)) return "$alias.family_members";
    return "($alias.family_members - (SELECT COUNT(*) FROM drr_evacuee_members xm WHERE xm.evacuation_id = $alias.id AND xm.departed_at IS NOT NULL))";
}

// Persons in a center now (SQL on a center alias): families still there plus non-resident evacuees (1 + companions).
// Used by the Evacuation Centers list, so its occupancy is the same count as the Evacuees tab.
function disaster_center_occupied_sql(PDO $connection, string $center_alias): string
{
    $sql = '(SELECT COALESCE(SUM(' . disaster_evac_persons_sql($connection, 'oe') . "), 0) FROM drr_evacuations oe WHERE oe.center_id = $center_alias.id AND oe.departed_at IS NULL AND oe.archived_at IS NULL)";
    if (disaster_members_ready($connection)) $sql .= " + (SELECT COALESCE(SUM(1 + og.companions), 0) FROM drr_evacuee_guests og WHERE og.center_id = $center_alias.id AND og.departed_at IS NULL AND og.archived_at IS NULL)";
    return "($sql)";
}

// Evacuees currently in each center: persons (families still there + non-resident evacuees), families and non-resident
// groups. Keyed by center id.
function disaster_center_occupancy(PDO $connection): array
{
    $rows = $connection->query('SELECT e.center_id, COALESCE(SUM(' . disaster_evac_persons_sql($connection, 'e') . '), 0) AS persons, COUNT(*) AS families FROM drr_evacuations e WHERE e.departed_at IS NULL AND e.archived_at IS NULL GROUP BY e.center_id')->fetchAll();
    $occupancy = [];
    foreach ($rows as $row) $occupancy[(int) $row['center_id']] = ['persons' => (int) $row['persons'], 'families' => (int) $row['families'], 'guests' => 0];
    if (disaster_members_ready($connection)) {
        foreach ($connection->query('SELECT center_id, SUM(1 + companions) AS persons, COUNT(*) AS guests FROM drr_evacuee_guests WHERE departed_at IS NULL AND archived_at IS NULL GROUP BY center_id') as $row) {
            $entry = $occupancy[(int) $row['center_id']] ?? ['persons' => 0, 'families' => 0, 'guests' => 0];
            $entry['persons'] += (int) $row['persons'];
            $entry['guests'] = (int) $row['guests'];
            $occupancy[(int) $row['center_id']] = $entry;
        }
    }
    return $occupancy;
}

function disaster_center_persons(PDO $connection, int $center_id): int
{
    $statement = $connection->prepare('SELECT ' . disaster_center_occupied_sql($connection, 'c') . ' FROM drr_evacuation_centers c WHERE c.id = :center');
    $statement->execute(['center' => $center_id]);
    return (int) $statement->fetchColumn();
}

// SQL flags g_<group> for every vulnerable group of residents r, and the list of group keys.
function disaster_group_flags_sql(PDO $connection): array
{
    $keys = array_keys(disaster_vulnerable_groups());
    return [$keys, implode(', ', array_map(static fn (string $key): string => '(' . disaster_vulnerable_condition($connection, $key) . ") AS g_$key", $keys))];
}

function disaster_row_groups(array $row, array $keys): array
{
    return array_values(array_filter($keys, static fn (string $key): bool => (int) ($row['g_' . $key] ?? 0) === 1));
}

// Badges of a resident's vulnerable groups ("Priority" never names the reason except to Health Workers).
function disaster_group_badges(array $groups): string
{
    return implode(' ', array_map(static fn (string $group): string => '<span class="drr-group drr-group-' . e($group) . '">' . e(disaster_vulnerable_short_label($group)) . '</span>', $groups));
}

// Active members of a family (its current household members, the head first, or the resident alone) with birth date,
// sex and vulnerable groups.
function disaster_family_member_rows(PDO $connection, array $family): array
{
    [$keys, $flags] = disaster_group_flags_sql($connection);
    if ($family['household_id']) {
        $statement = $connection->prepare("SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.birth_date, r.sex, $flags FROM resident_households rh INNER JOIN residents r ON r.id = rh.resident_id WHERE rh.household_id = :household AND rh.left_at IS NULL AND r.status = 'active' ORDER BY r.id = :head DESC, r.birth_date IS NULL, r.birth_date, r.id");
        $statement->execute(['household' => $family['household_id'], 'head' => (int) ($family['resident']['household_head_resident_id'] ?? 0)]);
    } else {
        $statement = $connection->prepare("SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.birth_date, r.sex, $flags FROM residents r WHERE r.id = :id AND r.status = 'active'");
        $statement->execute(['id' => $family['resident_id']]);
    }
    return array_map(static fn (array $row): array => $row + ['groups' => disaster_row_groups($row, $keys)], $statement->fetchAll());
}

// Members recorded on check-ins, keyed by check-in id (with age, groups and when they left).
function disaster_checkin_members(PDO $connection, array $evacuation_ids): array
{
    $evacuation_ids = array_values(array_unique(array_map('intval', $evacuation_ids)));
    if ($evacuation_ids === [] || !disaster_members_ready($connection)) return [];
    [$keys, $flags] = disaster_group_flags_sql($connection);
    $marks = implode(', ', array_fill(0, count($evacuation_ids), '?'));
    $statement = $connection->prepare("SELECT m.id AS member_id, m.evacuation_id, m.departed_at AS member_departed_at, r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.birth_date, r.sex, r.purok, $flags FROM drr_evacuee_members m INNER JOIN residents r ON r.id = m.resident_id WHERE m.evacuation_id IN ($marks) ORDER BY m.evacuation_id, m.id");
    $statement->execute($evacuation_ids);
    $members = [];
    foreach ($statement->fetchAll() as $row) $members[(int) $row['evacuation_id']][] = $row + ['groups' => disaster_row_groups($row, $keys)];
    return $members;
}

// Re-applies the capacity rule to a (locked) center after evacuees arrive or leave: Full when the evacuees reach the
// capacity; back to Open when a Full center has space again. A Closed center is left as it is.
function disaster_apply_capacity_rule(PDO $connection, array $center): ?string
{
    $persons = disaster_center_persons($connection, (int) $center['id']);
    $status = $center['status'];
    if ($status === 'open' && $persons >= (int) $center['capacity']) $status = 'full';
    elseif ($status === 'full' && $persons < (int) $center['capacity']) $status = 'open';
    if ($status === $center['status']) return null;
    $connection->prepare('UPDATE drr_evacuation_centers SET status = :status, updated_by = :user WHERE id = :id')->execute(['status' => $status, 'user' => current_user()['id'], 'id' => $center['id']]);
    disaster_prep_audit($connection, 'center', (int) $center['id'], 'disaster_center_updated', ['name' => $center['name'], 'changed_fields' => ['status'], 'status_from' => $center['status'], 'status_to' => $status, 'reason' => 'capacity rule (' . $persons . ' of ' . $center['capacity'] . ' persons)']);
    return $status;
}

// ── Families ───────────────────────────────────────────────────────────────────

// The family a resident belongs to: their current primary household (with its current members), or the resident alone.
function disaster_family_for_resident(PDO $connection, int $resident_id): ?array
{
    $statement = $connection->prepare("SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.purok, r.status, h.id AS household_id, h.household_no, h.household_head_resident_id FROM residents r LEFT JOIN resident_households rh ON rh.resident_id = r.id AND rh.is_primary = 1 AND rh.left_at IS NULL LEFT JOIN households h ON h.id = rh.household_id WHERE r.id = :id LIMIT 1");
    $statement->execute(['id' => $resident_id]);
    $resident = $statement->fetch();
    if (!$resident) return null;
    if ($resident['household_id'] === null) return ['household_id' => null, 'resident_id' => (int) $resident['id'], 'key' => 'r' . $resident['id'], 'label' => residents_full_name($resident), 'members' => 1, 'resident' => $resident];
    $count = $connection->prepare("SELECT COUNT(*) FROM resident_households rh INNER JOIN residents r ON r.id = rh.resident_id WHERE rh.household_id = :household AND rh.left_at IS NULL AND r.status = 'active'");
    $count->execute(['household' => $resident['household_id']]);
    return ['household_id' => (int) $resident['household_id'], 'resident_id' => null, 'key' => 'h' . $resident['household_id'], 'label' => disaster_household_label($connection, (int) $resident['household_id']), 'members' => max(1, (int) $count->fetchColumn()), 'resident' => $resident];
}

// "HH-0001 · Dela Cruz family (head: Juan Dela Cruz)" style label.
function disaster_household_label(PDO $connection, int $household_id): string
{
    $statement = $connection->prepare('SELECT h.household_no, r.first_name, r.middle_name, r.last_name, r.suffix FROM households h LEFT JOIN residents r ON r.id = h.household_head_resident_id WHERE h.id = :id');
    $statement->execute(['id' => $household_id]);
    $row = $statement->fetch();
    if (!$row) return 'Household #' . $household_id;
    return $row['household_no'] . ($row['first_name'] ? ' · Head: ' . residents_full_name($row) : ' · No designated head');
}

// SQL expression (on alias e) naming the family of an evacuation / relief row, and the joins it needs.
function disaster_family_sql(string $alias): array
{
    return [
        "CASE WHEN $alias.household_id IS NOT NULL THEN CONCAT(fh.household_no, IF(fhr.id IS NULL, '', CONCAT(' · Head: ', CONCAT_WS(' ', fhr.first_name, fhr.last_name)))) ELSE CONCAT_WS(' ', fr.first_name, fr.middle_name, fr.last_name, fr.suffix) END",
        " LEFT JOIN households fh ON fh.id = $alias.household_id LEFT JOIN residents fhr ON fhr.id = fh.household_head_resident_id LEFT JOIN residents fr ON fr.id = $alias.resident_id",
    ];
}

// The family's current check-in (not departed, not archived), with the center name, or null.
function disaster_open_checkin(PDO $connection, string $family_key, bool $lock = false): ?array
{
    $statement = $connection->prepare('SELECT e.*, c.name AS center_name FROM drr_evacuations e INNER JOIN drr_evacuation_centers c ON c.id = e.center_id WHERE e.open_family_key = :key LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['key' => $family_key]);
    return $statement->fetch() ?: null;
}

function disaster_evacuation_find(PDO $connection, int $id, bool $lock = false): ?array
{
    [$family, $joins] = disaster_family_sql('e');
    $statement = $connection->prepare("SELECT e.*, $family AS family_label, c.name AS center_name, d.reference_no FROM drr_evacuations e INNER JOIN drr_evacuation_centers c ON c.id = e.center_id INNER JOIN drr_records d ON d.id = e.incident_id$joins WHERE e.id = :id LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

function disaster_center_lock(PDO $connection, int $id): ?array
{
    $statement = $connection->prepare('SELECT * FROM drr_evacuation_centers WHERE id = :id FOR UPDATE');
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

// The check-in form as sent (also used to show it again when the session expired, without saving anything).
function disaster_checkin_values(array $input): array
{
    $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    $ids = static fn ($list): array => array_values(array_unique(array_filter(array_map(static fn ($id): int => is_scalar($id) ? (int) $id : 0, is_array($list) ? $list : []), static fn (int $id): bool => $id > 0)));
    $member_input = is_array($input['member_ids'] ?? null) ? $input['member_ids'] : [];
    $count_input = is_array($input['family_members'] ?? null) ? $input['family_members'] : [];
    $remarks_input = is_array($input['family_remarks'] ?? null) ? $input['family_remarks'] : [];
    $values = ['incident_id' => $text('incident_id'), 'center_id' => $text('center_id'), 'arrived_at' => $text('arrived_at'), 'families' => []];
    foreach ($ids($input['families'] ?? []) as $resident_id) {
        $values['families'][] = [
            'resident_id' => $resident_id,
            'member_ids' => $ids($member_input[$resident_id] ?? []),
            'family_members' => is_scalar($count_input[$resident_id] ?? null) ? trim((string) $count_input[$resident_id]) : '',
            'remarks' => residents_collapse(is_string($remarks_input[$resident_id] ?? null) ? $remarks_input[$resident_id] : ''),
        ];
    }
    return $values;
}

// Check-in of one or more families at once (one incident, center and arrival time). Each family comes from the resident
// chosen (their household, or the resident alone) with the members who came and its own remarks. Saved together inside
// one transaction with the center row locked (so two check-ins at the same moment cannot overfill it): if one family
// cannot be checked in, nothing is saved and that family is named. Input: families[] = resident ids, member_ids[<id>][],
// family_members[<id>] (only before migration 20261206_drr_evacuee_members), family_remarks[<id>].
// Returns ['errors', 'values', 'family_errors' => [resident id => message]] or ['ids' => [...], 'message' => ...].
function disaster_checkin_families(PDO $connection, array $input): array
{
    $values = disaster_checkin_values($input);
    $track_members = disaster_members_ready($connection);
    $errors = [];
    $family_errors = [];
    $incident_id = filter_var($values['incident_id'], FILTER_VALIDATE_INT);
    $open_ids = array_map(static fn (array $i): int => (int) $i['id'], disaster_open_incidents($connection));
    if (!$incident_id || !in_array($incident_id, $open_ids, true)) $errors['incident_id'] = 'Select an ongoing incident.';
    $center_id = filter_var($values['center_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$center_id) $errors['center_id'] = 'Select an evacuation center.';
    $arrived = disaster_valid_datetime($values['arrived_at']);
    if ($arrived === null) $errors['arrived_at'] = 'Enter the arrival date and time.';
    elseif ($arrived > date('Y-m-d H:i:s', time() + 300)) $errors['arrived_at'] = 'The arrival time cannot be in the future.';
    elseif ($arrived < date('Y-m-d H:i:s', strtotime('-1 year'))) $errors['arrived_at'] = 'Enter an arrival time within the past year.';

    $families = [];
    $seen = [];
    foreach ($values['families'] as $index => $entry) {
        $resident_id = $entry['resident_id'];
        $family = disaster_family_for_resident($connection, $resident_id);
        if ($family === null) { $family_errors[$resident_id] = 'This resident is no longer in the resident records. Remove this family.'; continue; }
        if ($family['resident']['status'] !== 'active') { $family_errors[$resident_id] = 'Only active residents can be checked in. Remove this family.'; continue; }
        if (isset($seen[$family['key']])) { $family_errors[$resident_id] = 'This family is already in the list. Remove it.'; continue; }
        $seen[$family['key']] = true;
        $member_ids = [];
        if ($track_members) {
            // The members ticked, kept only if they are active members of this family; the count follows them.
            $family_ids = array_map(static fn (array $row): int => (int) $row['id'], disaster_family_member_rows($connection, $family));
            $member_ids = array_values(array_intersect($family_ids, $entry['member_ids']));
            $values['families'][$index]['member_ids'] = $member_ids;
            $members = count($member_ids);
            if ($members === 0) { $family_errors[$resident_id] = 'Tick at least one family member who came to the center.'; continue; }
            if ($members > 50) { $family_errors[$resident_id] = 'A check-in can have up to 50 persons.'; continue; }
        } else {
            $members = filter_var($entry['family_members'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
            if ($members === false) { $family_errors[$resident_id] = 'Enter the number of family members checked in (1 to 50).'; continue; }
        }
        if (mb_strlen($entry['remarks']) > 500) { $family_errors[$resident_id] = 'Keep the remarks to 500 characters.'; continue; }
        $families[] = ['family' => $family, 'resident_id' => $resident_id, 'member_ids' => $member_ids, 'members' => $members, 'remarks' => $entry['remarks']];
    }
    if ($values['families'] === []) $errors['families'] = 'Add at least one family.';
    elseif (count($values['families']) > 50) $errors['families'] = 'Check in up to 50 families at a time.';
    elseif ($family_errors !== []) $errors['families'] = count($family_errors) === 1 ? 'Check the family marked below.' : 'Check the families marked below.';
    if ($errors !== []) return ['errors' => $errors, 'values' => $values, 'family_errors' => $family_errors];

    $connection->beginTransaction();
    try {
        $center = disaster_center_lock($connection, $center_id);
        if ($center === null || $center['archived_at'] !== null) throw new DomainException('center_id|Select an evacuation center.');
        if (in_array($center['status'], ['closed', 'standby'], true)) throw new DomainException('center_id|' . $center['name'] . ' is ' . ($center['status'] === 'standby' ? 'on Standby' : 'Closed') . '. Open the center first (Evacuation Centers tab) or choose another center.');
        $current = disaster_center_persons($connection, $center_id);
        $space = (int) $center['capacity'] - $current;
        if ($center['status'] === 'full' || $space <= 0) throw new DomainException('center_id|' . $center['name'] . ' is Full (' . $current . ' of ' . $center['capacity'] . ' persons). Choose another center.');
        $total = array_sum(array_column($families, 'members'));
        if ($total > $space) throw new DomainException('families|' . $center['name'] . ' has space for only ' . $space . ' more person' . ($space === 1 ? '' : 's') . ', but the listed families have ' . $total . '. Remove a family or untick members, and check in the rest at another center.');
        foreach ($families as $entry) {
            $existing = disaster_open_checkin($connection, $entry['family']['key'], true);
            if ($existing !== null) $family_errors[$entry['resident_id']] = 'Already checked in at ' . $existing['center_name'] . ' since ' . disaster_format_datetime($existing['arrived_at']) . '. Check them out there first, or remove this family.';
        }
        if ($family_errors !== []) throw new DomainException('families|' . (count($family_errors) === 1 ? 'Check the family marked below.' : 'Check the families marked below.'));
        $user = current_user()['id'];
        $insert = $connection->prepare('INSERT INTO drr_evacuations (incident_id, center_id, household_id, resident_id, family_members, arrived_at, remarks, created_by, updated_by) VALUES (:incident, :center, :household, :resident, :members, :arrived, :remarks, :user, :updater)');
        $insert_member = $track_members ? $connection->prepare('INSERT INTO drr_evacuee_members (evacuation_id, resident_id) VALUES (:evacuation, :resident)') : null;
        $saved = [];
        foreach ($families as $entry) {
            $family = $entry['family'];
            $insert->execute(['incident' => $incident_id, 'center' => $center_id, 'household' => $family['household_id'], 'resident' => $family['resident_id'], 'members' => $entry['members'], 'arrived' => $arrived, 'remarks' => $entry['remarks'] === '' ? null : $entry['remarks'], 'user' => $user, 'updater' => $user]);
            $id = (int) $connection->lastInsertId();
            if ($insert_member !== null) foreach ($entry['member_ids'] as $member_id) $insert_member->execute(['evacuation' => $id, 'resident' => $member_id]);
            residents_audit($connection, 'disaster_evacuation', $id, 'disaster_evacuee_checked_in', ['name' => $family['label'], 'center' => $center['name'], 'persons' => $entry['members']]);
            $saved[] = $id;
        }
        $new_status = disaster_apply_capacity_rule($connection, $center);
        $connection->commit();
        $who = count($families) === 1 ? $families[0]['family']['label'] . ' (' . $total . ' person' . ($total === 1 ? '' : 's') . ')' : count($families) . ' families (' . $total . ' persons)';
        return ['ids' => $saved, 'message' => $who . ' checked in at ' . $center['name'] . '.' . ($new_status === 'full' ? ' The center is now Full.' : '')];
    } catch (DomainException $exception) {
        $connection->rollBack();
        [$field, $message] = explode('|', $exception->getMessage(), 2);
        return ['errors' => [$field => $message], 'values' => $values, 'family_errors' => $family_errors];
    } catch (PDOException $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        if (($exception->errorInfo[1] ?? 0) === 1062) return ['errors' => ['families' => 'One of these families was checked in by another user at the same moment. Review the list and submit again.'], 'values' => $values, 'family_errors' => $family_errors];
        throw $exception;
    }
}

// Check-in of a non-resident evacuee (and companions): same center rules as a family (locked center, Standby/Closed/Full
// refused, capacity). Returns ['errors', 'values'] or ['id', 'message'].
function disaster_guest_checkin(PDO $connection, array $input): array
{
    $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    $values = ['incident_id' => $text('incident_id'), 'center_id' => $text('center_id'), 'full_name' => disaster_title_case($text('full_name')), 'sex' => $text('sex'), 'age' => $text('age'), 'home_address' => residents_collapse($text('home_address')), 'contact_number' => residents_collapse($text('contact_number')), 'companions' => $text('companions') !== '' ? $text('companions') : '0', 'arrived_at' => $text('arrived_at'), 'remarks' => residents_collapse($text('remarks'))];
    $errors = [];
    $incident_id = filter_var($values['incident_id'], FILTER_VALIDATE_INT);
    if (!$incident_id || !in_array($incident_id, array_map(static fn (array $i): int => (int) $i['id'], disaster_open_incidents($connection)), true)) $errors['incident_id'] = 'Select an ongoing incident.';
    if ($error = disaster_person_name_error($values['full_name'], true, 'evacuee\'s name')) $errors['full_name'] = $error;
    if ($values['sex'] !== '' && !in_array($values['sex'], ['male', 'female'], true)) $errors['sex'] = 'Select the sex.';
    $age = null;
    if ($values['age'] !== '') {
        $age = filter_var($values['age'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 120]]);
        if ($age === false) { $errors['age'] = 'Enter the age in years (0 to 120).'; $age = null; }
    }
    if (mb_strlen($values['home_address']) < 3 || mb_strlen($values['home_address']) > 150) $errors['home_address'] = 'Enter the home barangay and town (3 to 150 characters), e.g. Brgy. Rang-ayan, Roxas.';
    $mobile = null;
    if ($values['contact_number'] !== '') {
        $mobile = disaster_ph_mobile($values['contact_number']);
        if ($mobile === null) $errors['contact_number'] = 'Enter a PH mobile number: 11 digits starting with 09 (for example 0917 123 4567).';
    }
    $companions = filter_var($values['companions'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 30]]);
    if ($companions === false) { $errors['companions'] = 'Enter the number of companions (0 to 30).'; $companions = 0; }
    $arrived = disaster_valid_datetime($values['arrived_at']);
    if ($arrived === null) $errors['arrived_at'] = 'Enter the arrival date and time.';
    elseif ($arrived > date('Y-m-d H:i:s', time() + 300)) $errors['arrived_at'] = 'The arrival time cannot be in the future.';
    elseif ($arrived < date('Y-m-d H:i:s', strtotime('-1 year'))) $errors['arrived_at'] = 'Enter an arrival time within the past year.';
    if (mb_strlen($values['remarks']) > 500) $errors['remarks'] = 'Keep the remarks to 500 characters.';
    $center_id = filter_var($values['center_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$center_id) $errors['center_id'] = 'Select an evacuation center.';
    if ($errors !== []) return ['errors' => $errors, 'values' => $values];

    $persons = 1 + $companions;
    $connection->beginTransaction();
    try {
        $center = disaster_center_lock($connection, $center_id);
        if ($center === null || $center['archived_at'] !== null) throw new DomainException('center_id|Select an evacuation center.');
        if (in_array($center['status'], ['closed', 'standby'], true)) throw new DomainException('center_id|' . $center['name'] . ' is ' . ($center['status'] === 'standby' ? 'on Standby' : 'Closed') . '. Open the center first (Evacuation Centers tab) or choose another center.');
        $current = disaster_center_persons($connection, $center_id);
        $space = (int) $center['capacity'] - $current;
        if ($space <= 0) throw new DomainException('center_id|' . $center['name'] . ' is Full (' . $current . ' of ' . $center['capacity'] . ' persons). Choose another center.');
        if ($persons > $space) throw new DomainException('companions|' . $center['name'] . ' has space for only ' . $space . ' more person' . ($space === 1 ? '' : 's') . '.');
        $user = current_user()['id'];
        $connection->prepare('INSERT INTO drr_evacuee_guests (incident_id, center_id, full_name, sex, age, home_address, contact_number, companions, arrived_at, remarks, created_by, updated_by) VALUES (:incident, :center, :name, :sex, :age, :home, :contact, :companions, :arrived, :remarks, :user, :updater)')
            ->execute(['incident' => $incident_id, 'center' => $center_id, 'name' => $values['full_name'], 'sex' => $values['sex'] === '' ? null : $values['sex'], 'age' => $age, 'home' => $values['home_address'], 'contact' => $mobile, 'companions' => $companions, 'arrived' => $arrived, 'remarks' => $values['remarks'] === '' ? null : $values['remarks'], 'user' => $user, 'updater' => $user]);
        $id = (int) $connection->lastInsertId();
        residents_audit($connection, 'disaster_evacuee_guest', $id, 'disaster_guest_checked_in', ['name' => $values['full_name'], 'center' => $center['name'], 'persons' => $persons]);
        $new_status = disaster_apply_capacity_rule($connection, $center);
        $connection->commit();
        return ['id' => $id, 'message' => $values['full_name'] . ($companions > 0 ? ' and ' . $companions . ' companion' . ($companions === 1 ? '' : 's') : '') . ' checked in at ' . $center['name'] . '.' . ($new_status === 'full' ? ' The center is now Full.' : '')];
    } catch (DomainException $exception) {
        $connection->rollBack();
        [$field, $message] = explode('|', $exception->getMessage(), 2);
        return ['errors' => [$field => $message], 'values' => $values];
    } catch (PDOException $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        throw $exception;
    }
}

function disaster_guest_find(PDO $connection, int $id, bool $lock = false): ?array
{
    $statement = $connection->prepare('SELECT g.*, c.name AS center_name FROM drr_evacuee_guests g INNER JOIN drr_evacuation_centers c ON c.id = g.center_id WHERE g.id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

// "Not yet evacuated" for the rescue team: active residents of the incident's affected Puroks (Whole barangay = every
// Purok) who are not in a center now and were not checked in for this incident, vulnerable residents first. Places
// (a school, the hall) have no residents, so they are listed separately.
function disaster_not_evacuated(PDO $connection, int $incident_id, int $limit = 500): array
{
    $result = ['rows' => [], 'total' => 0, 'puroks' => [], 'places' => []];
    $areas = disaster_details_ready($connection)
        ? $connection->prepare('SELECT a.name, a.area_type, a.purok FROM drr_record_areas ra INNER JOIN drr_areas a ON a.id = ra.area_id WHERE ra.record_id = :id')
        : $connection->prepare('SELECT a.name, a.area_type, a.purok FROM drr_records d INNER JOIN drr_areas a ON a.id = d.area_id WHERE d.id = :id');
    $areas->execute(['id' => $incident_id]);
    $options = residents_purok_options();
    $puroks = [];
    foreach ($areas->fetchAll() as $area) {
        if ($area['area_type'] === 'all_puroks') { $puroks = array_map('strval', array_keys($options)); break; }
        $purok = $area['area_type'] === 'purok' ? (trim((string) $area['purok']) !== '' ? trim((string) $area['purok']) : disaster_area_purok((string) $area['name'])) : null;
        if ($purok !== null && isset($options[$purok])) $puroks[$purok] = $purok;
        elseif ($area['area_type'] === 'place') $result['places'][] = $area['name'];
    }
    $puroks = array_values($puroks);
    sort($puroks);
    $result['puroks'] = array_map(static fn (string $purok): string => (string) ($options[$purok] ?? $purok), $puroks);
    if ($puroks === []) return $result;

    [$keys, $flags] = disaster_group_flags_sql($connection);
    $any = '(' . implode(' OR ', array_map(static fn (string $key): string => '(' . disaster_vulnerable_condition($connection, $key) . ')', $keys)) . ')';
    $params = $puroks;
    $marks = implode(', ', array_fill(0, count($puroks), '?'));
    $members = disaster_members_ready($connection)
        ? ' AND NOT EXISTS (SELECT 1 FROM drr_evacuee_members m INNER JOIN drr_evacuations me ON me.id = m.evacuation_id WHERE m.resident_id = r.id AND me.archived_at IS NULL AND (me.incident_id = ? OR (me.departed_at IS NULL AND m.departed_at IS NULL)))'
        : '';
    if ($members !== '') $params[] = $incident_id;
    // Check-ins without member rows (made before members were recorded): the whole family counts as evacuated.
    $no_members = disaster_members_ready($connection) ? ' AND NOT EXISTS (SELECT 1 FROM drr_evacuee_members m2 WHERE m2.evacuation_id = fe.id)' : '';
    $params[] = $incident_id;
    $sql = "SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.birth_date, r.sex, r.purok, r.address, r.contact_number, h.household_no, $flags, $any AS is_vulnerable"
        . " FROM residents r LEFT JOIN resident_households rh ON rh.resident_id = r.id AND rh.is_primary = 1 AND rh.left_at IS NULL LEFT JOIN households h ON h.id = rh.household_id"
        . " WHERE r.status = 'active' AND r.purok IN ($marks)$members"
        . " AND NOT EXISTS (SELECT 1 FROM drr_evacuations fe WHERE fe.archived_at IS NULL AND (fe.incident_id = ? OR fe.departed_at IS NULL) AND (fe.resident_id = r.id OR (fe.household_id IS NOT NULL AND fe.household_id = rh.household_id))$no_members)"
        . ' ORDER BY is_vulnerable DESC, r.purok, r.last_name, r.first_name, r.id';
    $statement = $connection->prepare($sql);
    $statement->execute($params);
    $rows = $statement->fetchAll();
    $result['total'] = count($rows);
    $result['rows'] = array_map(static fn (array $row): array => $row + ['groups' => disaster_row_groups($row, $keys)], array_slice($rows, 0, $limit));
    return $result;
}

// ── Alerts ─────────────────────────────────────────────────────────────────────

function disaster_alert_find(PDO $connection, int $id, bool $lock = false): ?array
{
    $statement = $connection->prepare('SELECT al.*, d.reference_no, d.title AS incident_title, cu.name AS created_by_name, lu.name AS lifted_by_name FROM drr_alerts al LEFT JOIN drr_records d ON d.id = al.incident_id LEFT JOIN users cu ON cu.id = al.created_by LEFT JOIN users lu ON lu.id = al.lifted_by WHERE al.id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

function disaster_alert_areas(PDO $connection, int $alert_id): array
{
    $statement = $connection->prepare('SELECT a.id, a.name FROM drr_alert_areas x INNER JOIN drr_areas a ON a.id = x.area_id WHERE x.alert_id = :alert ORDER BY a.sort_order, a.name');
    $statement->execute(['alert' => $alert_id]);
    return $statement->fetchAll();
}

function disaster_alert_status(array $alert): string
{
    return $alert['archived_at'] !== null ? 'withdrawn' : ($alert['lifted_at'] !== null ? 'lifted' : 'active');
}

function disaster_alert_status_badge(array $alert): string
{
    $status = disaster_alert_status($alert);
    return '<span class="resident-status resident-status-' . ['active' => 'deceased', 'lifted' => 'active', 'withdrawn' => 'inactive'][$status] . '">' . ['active' => 'Active', 'lifted' => 'Lifted', 'withdrawn' => 'Withdrawn'][$status] . '</span>';
}

function disaster_alert_validate(PDO $connection, array $input): array
{
    $values = [
        'title' => residents_collapse($input['title'] ?? ''),
        'message' => trim((string) ($input['message'] ?? '')),
        'alert_level' => (string) ($input['alert_level'] ?? ''),
        'incident_id' => trim((string) ($input['incident_id'] ?? '')),
        'areas' => array_values(array_unique(array_filter(array_map(static fn ($v): int => (int) $v, (array) ($input['areas'] ?? []))))),
    ];
    $errors = [];
    if (mb_strlen($values['title']) < 5 || mb_strlen($values['title']) > 150) $errors['title'] = 'Enter a title of 5 to 150 characters.';
    if (mb_strlen($values['message']) < 10 || mb_strlen($values['message']) > 2000) $errors['message'] = 'Enter the message (10 to 2,000 characters).';
    if (!array_key_exists($values['alert_level'], disaster_alert_levels())) $errors['alert_level'] = 'Select a warning level.';
    if ($values['incident_id'] !== '') {
        $open_ids = array_map(static fn (array $i): int => (int) $i['id'], disaster_open_incidents($connection));
        $incident = filter_var($values['incident_id'], FILTER_VALIDATE_INT);
        if (!$incident || !in_array($incident, $open_ids, true)) $errors['incident_id'] = 'Select an ongoing incident, or leave it blank.';
        else $values['incident_id'] = $incident;
    }
    $active_areas = array_map(static fn (array $a): int => (int) $a['id'], disaster_areas($connection));
    if ($values['areas'] === []) $errors['areas'] = 'Select at least one affected area.';
    elseif (array_diff($values['areas'], $active_areas) !== []) $errors['areas'] = 'Select areas from the list.';
    if ($values['incident_id'] === '') $values['incident_id'] = null;
    return ['values' => $values, 'errors' => $errors];
}

// Short text for the notification bell (user_notifications.message is at most 500 characters).
function disaster_alert_notice(array $values, array $area_names): array
{
    $level = disaster_alert_levels()[$values['alert_level']] ?? '';
    $message = 'Areas: ' . implode(', ', $area_names) . '. ' . preg_replace('/\s+/u', ' ', $values['message']);
    return [mb_substr($level . ': ' . $values['title'], 0, 200), mb_strimwidth($message, 0, 500, '…')];
}

// Sends the alert to every active account (staff and residents) through the notification bell.
function disaster_alert_notify(PDO $connection, int $alert_id, string $category, string $title, string $message): int
{
    $statement = $connection->prepare("INSERT IGNORE INTO user_notifications (recipient_user_id, category, entity_type, entity_id, title, message) SELECT id, :category, 'disaster_alert', :alert, :title, :message FROM users WHERE status = 'active'");
    $statement->execute(['category' => $category, 'alert' => $alert_id, 'title' => $title, 'message' => $message]);
    return $statement->rowCount();
}
