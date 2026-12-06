<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/navigation.php';
require_once __DIR__ . '/residents.php';

// Disaster Management / BDRRMC (drr_areas, drr_records; migration 20260929_disaster_records). The Barangay Kagawad
// (BDRRMC) and the System Administrator add and edit; the Secretary views only (the sidebar item's other role). Health
// Workers, the Treasurer and residents see Disaster Info (disaster_info.php) instead. Records are archived, never deleted.

function disaster_can_manage(): bool
{
    return has_role('super_admin', 'official');
}

function disaster_can_view(): bool
{
    return can_access_navigation('disaster');
}

// Names of vulnerable residents (seniors, young children, PWD, solo parents, health priority): System Administrator,
// BDRRMC and Secretary.
function disaster_can_view_vulnerable(): bool
{
    return disaster_can_view() && !has_role('treasurer');
}

function disaster_require_manage(): void
{
    require_auth();
    if (!disaster_can_manage()) { http_response_code(403); exit('Access denied.'); }
}

function disaster_require_view(): void
{
    require_auth();
    if (!disaster_can_view()) { http_response_code(403); exit('Access denied.'); }
}

function disaster_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $check = $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('drr_areas', 'drr_records')");
        $ready = (int) $check->fetchColumn() === 2;
    }
    return $ready;
}

// ── Labels ─────────────────────────────────────────────────────────────────────

function disaster_types(): array
{
    return ['preparedness' => 'Preparedness', 'incident' => 'Incident', 'response' => 'Response', 'drill' => 'Drill', 'mitigation' => 'Mitigation'];
}

function disaster_statuses(): array
{
    return ['planned' => 'Planned', 'ongoing' => 'Ongoing', 'monitoring' => 'Monitoring', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
}

// Warning levels used for incidents (PAGASA-style colour-coded warnings).
function disaster_alert_levels(): array
{
    return ['advisory' => 'Advisory', 'yellow' => 'Yellow Warning', 'orange' => 'Orange Warning', 'red' => 'Red Warning'];
}

// Badge colours reuse the existing tones (same as the former sample page).
function disaster_status_badge(string $status): string
{
    $tone = ['planned' => 'pending', 'ongoing' => 'moved', 'monitoring' => 'pending', 'completed' => 'active', 'cancelled' => 'inactive'][$status] ?? 'inactive';
    return '<span class="resident-status resident-status-' . e($tone) . '">' . e(disaster_statuses()[$status] ?? ucfirst($status)) . '</span>';
}

function disaster_alert_badge(?string $level): string
{
    if ($level === null || !isset(disaster_alert_levels()[$level])) return '';
    return '<span class="drr-alert drr-alert-' . e($level) . '">' . e(disaster_alert_levels()[$level]) . '</span>';
}

function disaster_format_date(?string $value): string
{
    if (!$value) return '';
    $date = date_create($value);
    return $date ? $date->format('M j, Y') : $value;
}

function disaster_valid_date(string $value): ?DateTimeImmutable
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $parsed && $parsed->format('Y-m-d') === $value ? $parsed : null;
}

// ── Record details (migration 20261205_drr_record_details) ──────────────────────
// Hazard type, PAGASA warning by hazard, barangay action, start/end date & time, casualties, handled by and several
// affected areas (drr_record_areas). Before the migration is imported the form asks for it, and the list and view fill
// the new fields from the old ones (disaster_normalize).

function disaster_details_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $table = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_record_areas'")->fetchColumn();
        $columns = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_records' AND COLUMN_NAME IN ('hazard_type', 'started_at', 'ended_at', 'warning_level', 'barangay_action', 'casualties_dead', 'casualties_injured', 'casualties_missing', 'handled_by')")->fetchColumn();
        $ready = $table === 1 && $columns === 9;
    }
    return $ready;
}

function disaster_record_hazards(): array
{
    return ['typhoon' => 'Typhoon', 'flood' => 'Flood', 'landslide' => 'Rain-induced landslide', 'fire' => 'Fire', 'earthquake' => 'Earthquake', 'drought' => 'Drought/El Niño', 'other' => 'Other'];
}

// Record types that need a hazard type.
function disaster_hazard_record_types(): array
{
    return ['incident', 'drill'];
}

// PAGASA warnings offered for each hazard ('' = every other hazard). "None" is the empty value.
function disaster_warning_groups(): array
{
    $signals = [];
    for ($number = 1; $number <= 5; $number++) $signals['signal_' . $number] = 'Tropical Cyclone Wind Signal No. ' . $number;
    $rainfall = ['rainfall_advisory' => 'Rainfall Advisory', 'rainfall_yellow' => 'Yellow Rainfall Warning', 'rainfall_orange' => 'Orange Rainfall Warning', 'rainfall_red' => 'Red Rainfall Warning'];
    return ['typhoon' => $signals, 'flood' => $rainfall, 'landslide' => $rainfall, '' => ['advisory' => 'Advisory']];
}

function disaster_warning_options(?string $hazard): array
{
    $groups = disaster_warning_groups();
    return $groups[(string) $hazard] ?? $groups[''];
}

function disaster_warning_levels(): array
{
    return array_merge(...array_values(disaster_warning_groups()));
}

// Badge in the existing warning colours; wind signals use a short label (the full one is the tooltip).
function disaster_warning_badge(?string $level): string
{
    $labels = disaster_warning_levels();
    if ($level === null || !isset($labels[$level])) return '';
    $tone = ['advisory' => 'advisory', 'rainfall_advisory' => 'advisory', 'rainfall_yellow' => 'yellow', 'rainfall_orange' => 'orange', 'rainfall_red' => 'red', 'signal_1' => 'advisory', 'signal_2' => 'yellow', 'signal_3' => 'orange', 'signal_4' => 'red', 'signal_5' => 'red'][$level];
    $short = str_starts_with($level, 'signal_') ? 'Signal No. ' . substr($level, 7) : $labels[$level];
    return '<span class="drr-alert drr-alert-' . e($tone) . '" title="' . e($labels[$level]) . '">' . e($short) . '</span>';
}

function disaster_barangay_actions(): array
{
    return ['none' => 'None', 'monitoring' => 'Monitoring', 'preemptive' => 'Preemptive Evacuation', 'forced' => 'Forced Evacuation'];
}

// "2026-12-05T08:30" (date & time field) → DateTimeImmutable, or null.
function disaster_parse_datetime(string $value): ?DateTimeImmutable
{
    $value = str_replace(' ', 'T', trim($value));
    foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value);
        if ($parsed && $parsed->format($format) === $value) return $parsed;
    }
    return null;
}

// Date with the time; records moved over from the old date-only field (00:00) show the date only.
function disaster_record_datetime(?string $value): string
{
    if (!$value) return '';
    $date = date_create($value);
    if (!$date) return $value;
    return $date->format('H:i:s') === '00:00:00' ? $date->format('M j, Y') : $date->format('M j, Y g:i A');
}

// "Dec 5, 2026 8:00 AM – 5:00 PM", "Dec 5, 2026 8:00 AM – Dec 7, 2026" or the start alone.
function disaster_record_period(array $row): string
{
    $start = disaster_record_datetime($row['started_at'] ?? null);
    if (empty($row['ended_at'])) return $start;
    $same_day = substr((string) $row['started_at'], 0, 10) === substr((string) $row['ended_at'], 0, 10);
    $end = $same_day && substr((string) $row['ended_at'], 11, 8) !== '00:00:00' ? (date_create((string) $row['ended_at']) ?: null)?->format('g:i A') ?? '' : disaster_record_datetime($row['ended_at']);
    return $start . ' – ' . $end;
}

// Days an Ongoing / Monitoring record has been open, when it started more than 14 days ago (null otherwise).
function disaster_open_days(array $row): ?int
{
    if (($row['archived_at'] ?? null) !== null || !in_array($row['status'] ?? '', ['ongoing', 'monitoring'], true)) return null;
    $start = strtotime((string) ($row['started_at'] ?? ''));
    if ($start === false) return null;
    $seconds = time() - $start;
    return $seconds > 14 * 86400 ? intdiv($seconds, 86400) : null;
}

function disaster_open_badge(array $row): string
{
    $days = disaster_open_days($row);
    return $days === null ? '' : '<span class="drr-alert drr-alert-orange" title="Still ' . e(strtolower(disaster_statuses()[$row['status']] ?? '')) . ' since ' . e(disaster_record_datetime($row['started_at'])) . '">Open for ' . e(number_format($days)) . ' days</span>';
}

// Extra columns for a query on drr_records d: every affected area ("All Puroks" shown as Whole barangay) and the
// handling member's name. Empty before the migration.
function disaster_record_extra_sql(PDO $connection): string
{
    if (!disaster_details_ready($connection)) return '';
    return ", (SELECT GROUP_CONCAT(IF(xa.area_type = 'all_puroks', 'Whole barangay', xa.name) ORDER BY xa.sort_order, xa.name SEPARATOR ', ') FROM drr_record_areas xr INNER JOIN drr_areas xa ON xa.id = xr.area_id WHERE xr.record_id = d.id) AS area_names"
        . ', (SELECT GROUP_CONCAT(xr.area_id ORDER BY xr.area_id) FROM drr_record_areas xr WHERE xr.record_id = d.id) AS area_ids'
        . ', (SELECT hc.name FROM drr_contacts hc WHERE hc.id = d.handled_by) AS handled_by_name';
}

// Fills the new fields on rows read before the migration (or with no area rows yet), so every page works either way.
function disaster_normalize(array $row): array
{
    if (!array_key_exists('warning_level', $row)) $row['warning_level'] = ['advisory' => 'rainfall_advisory', 'yellow' => 'rainfall_yellow', 'orange' => 'rainfall_orange', 'red' => 'rainfall_red'][$row['alert_level'] ?? ''] ?? null;
    $row += ['hazard_type' => null, 'started_at' => null, 'ended_at' => null, 'barangay_action' => 'none', 'casualties_dead' => null, 'casualties_injured' => null, 'casualties_missing' => null, 'handled_by' => null, 'handled_by_name' => null, 'area_names' => null, 'area_ids' => null];
    if (!$row['started_at'] && !empty($row['record_date'])) $row['started_at'] = $row['record_date'] . ' 00:00:00';
    if (!$row['area_names']) $row['area_names'] = ($row['area_type'] ?? '') === 'all_puroks' ? 'Whole barangay' : (string) ($row['area_name'] ?? '');
    if (!$row['area_ids'] && !empty($row['area_id'])) $row['area_ids'] = (string) $row['area_id'];
    return $row;
}

// BDRRMC members for "Handled by": current ones, plus the record's member even when archived.
function disaster_members(PDO $connection, ?int $include_id = null): array
{
    $statement = $connection->prepare("SELECT id, name, position, archived_at FROM drr_contacts WHERE contact_type = 'member' AND (archived_at IS NULL OR id = :include) ORDER BY name, id");
    $statement->execute(['include' => $include_id ?? 0]);
    return $statement->fetchAll();
}

// ── Areas ──────────────────────────────────────────────────────────────────────

function disaster_area_types(): array
{
    return ['all_puroks' => 'Whole barangay', 'purok' => 'Purok', 'place' => 'Place'];
}

// Areas offered in the form: active ones, plus the record's current area even when it was deactivated.
function disaster_areas(PDO $connection, ?int $include_id = null, bool $all = false): array
{
    $statement = $connection->prepare('SELECT id, name, area_type, purok, is_active FROM drr_areas' . ($all ? '' : ' WHERE is_active = 1 OR id = :include') . ' ORDER BY sort_order, name');
    $statement->execute($all ? [] : ['include' => $include_id ?? 0]);
    return $statement->fetchAll();
}

function disaster_area(PDO $connection, int $id): ?array
{
    $statement = $connection->prepare('SELECT id, name, area_type, purok, is_active FROM drr_areas WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

// ── Records ────────────────────────────────────────────────────────────────────

function disaster_find(PDO $connection, int $id, bool $lock = false): ?array
{
    $statement = $connection->prepare('SELECT d.*, a.name AS area_name, a.area_type, a.is_active AS area_active, cu.name AS created_by_name, uu.name AS updated_by_name, au.name AS archived_by_name' . disaster_record_extra_sql($connection) . ' FROM drr_records d INNER JOIN drr_areas a ON a.id = d.area_id LEFT JOIN users cu ON cu.id = d.created_by LEFT JOIN users uu ON uu.id = d.updated_by LEFT JOIN users au ON au.id = d.archived_by WHERE d.id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row ? disaster_normalize($row) : null;
}

// Affected areas of a record, in display order (Whole barangay first, then the Puroks, then places).
function disaster_record_areas(PDO $connection, int $record_id): array
{
    if (!disaster_details_ready($connection)) return [];
    $statement = $connection->prepare('SELECT a.id, a.name, a.area_type, a.is_active FROM drr_record_areas ra INNER JOIN drr_areas a ON a.id = ra.area_id WHERE ra.record_id = :id ORDER BY a.sort_order, a.name');
    $statement->execute(['id' => $record_id]);
    return $statement->fetchAll();
}

// Next reference number for the current year: DRR-2026-01, DRR-2026-02, … (restarts at 01 every January).
// Called inside the saving transaction; the unique keys are the final guard.
function disaster_next_reference(PDO $connection): array
{
    $year = (int) date('Y');
    $statement = $connection->prepare('SELECT COALESCE(MAX(ref_seq), 0) FROM drr_records WHERE ref_year = :year FOR UPDATE');
    $statement->execute(['year' => $year]);
    $seq = (int) $statement->fetchColumn() + 1;
    return ['reference_no' => sprintf('DRR-%d-%02d', $year, $seq), 'ref_year' => $year, 'ref_seq' => $seq];
}

// Columns the form saves (area_id is the first affected area and record_date the start's date: other pages read them).
function disaster_fields(): array
{
    return ['title', 'record_type', 'hazard_type', 'area_id', 'record_date', 'started_at', 'ended_at', 'status', 'description', 'incident_details', 'affected_families', 'affected_persons', 'casualties_dead', 'casualties_injured', 'casualties_missing', 'warning_level', 'barangay_action', 'handled_by'];
}

// Kept for incidents only.
function disaster_incident_fields(): array
{
    return ['affected_families', 'affected_persons', 'casualties_dead', 'casualties_injured', 'casualties_missing', 'warning_level'];
}

// Server-side validation. $existing is the stored record when editing (a deactivated area or archived member already on
// the record is kept). area_ids holds the affected areas to save in drr_record_areas.
function disaster_validate(PDO $connection, array $input, ?array $existing = null): array
{
    $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    $area_input = is_array($input['area_ids'] ?? null) ? $input['area_ids'] : [];
    $values = [
        'title' => residents_collapse($text('title')),
        'record_type' => $text('record_type'),
        'hazard_type' => $text('hazard_type'),
        'area_ids' => array_values(array_unique(array_filter(array_map(static fn ($id): int => is_scalar($id) ? (int) $id : 0, $area_input), static fn (int $id): bool => $id > 0))),
        'area_id' => null,
        'record_date' => '',
        'started_at' => $text('started_at'),
        'ended_at' => $text('ended_at'),
        'status' => $text('status'),
        'description' => $text('description'),
        'incident_details' => $text('incident_details'),
        'affected_families' => $text('affected_families'),
        'affected_persons' => $text('affected_persons'),
        'casualties_dead' => $text('casualties_dead'),
        'casualties_injured' => $text('casualties_injured'),
        'casualties_missing' => $text('casualties_missing'),
        'warning_level' => $text('warning_level'),
        'barangay_action' => $text('barangay_action') !== '' ? $text('barangay_action') : 'none',
        'handled_by' => $text('handled_by'),
    ];
    $errors = [];
    $now = new DateTimeImmutable();

    if (mb_strlen($values['title']) < 3 || mb_strlen($values['title']) > 150) $errors['title'] = 'Enter a title of 3 to 150 characters.';
    if (!array_key_exists($values['record_type'], disaster_types())) $errors['record_type'] = 'Select a type.';
    if (in_array($values['record_type'], disaster_hazard_record_types(), true)) {
        if (!array_key_exists($values['hazard_type'], disaster_record_hazards())) $errors['hazard_type'] = 'Select the hazard type.';
    } else {
        $values['hazard_type'] = '';
    }

    // Affected areas: at least one. Whole barangay covers every area, so the others are left out when it is ticked.
    $kept = array_map('intval', array_filter(explode(',', (string) ($existing['area_ids'] ?? ''))));
    $areas = [];
    foreach ($values['area_ids'] as $area_id) {
        $area = disaster_area($connection, $area_id);
        if ($area === null) { $errors['area_ids'] = 'Select the affected areas again.'; break; }
        if ((int) $area['is_active'] !== 1 && !in_array($area_id, $kept, true)) { $errors['area_ids'] = $area['name'] . ' is no longer in use. Untick it or select another area.'; break; }
        $areas[] = $area;
    }
    if ($values['area_ids'] === []) $errors['area_ids'] = 'Select at least one affected area.';
    $whole = array_values(array_filter($areas, static fn (array $area): bool => $area['area_type'] === 'all_puroks'));
    if ($whole !== []) $areas = [$whole[0]];
    $order = array_flip(array_map(static fn (array $area): int => (int) $area['id'], disaster_areas($connection, null, true)));
    usort($areas, static fn (array $a, array $b): int => ($order[(int) $a['id']] ?? 0) <=> ($order[(int) $b['id']] ?? 0));
    $values['area_ids'] = array_map(static fn (array $area): int => (int) $area['id'], $areas);
    $values['area_id'] = $values['area_ids'][0] ?? null;

    $start = disaster_parse_datetime($values['started_at']);
    if ($values['started_at'] === '') $errors['started_at'] = 'Enter the start date and time.';
    elseif ($start === null) $errors['started_at'] = 'Enter a valid start date and time.';
    elseif ($start < new DateTimeImmutable('2000-01-01')) $errors['started_at'] = 'Enter a realistic start date.';
    elseif ($start > $now->modify('+1 year')) $errors['started_at'] = 'Enter a start within the next year.';
    else { $values['started_at'] = $start->format('Y-m-d H:i:s'); $values['record_date'] = $start->format('Y-m-d'); }
    if ($values['ended_at'] !== '') {
        $end = disaster_parse_datetime($values['ended_at']);
        if ($end === null) $errors['ended_at'] = 'Enter a valid end date and time, or leave it blank.';
        elseif ($start !== null && $end < $start) $errors['ended_at'] = 'The end cannot be before the start.';
        elseif ($end > $now->modify('+1 year')) $errors['ended_at'] = 'Enter an end within the next year.';
        else $values['ended_at'] = $end->format('Y-m-d H:i:s');
    }
    if (!array_key_exists($values['status'], disaster_statuses())) $errors['status'] = 'Select a status.';
    elseif ($values['status'] === 'completed' && $start !== null && $start > $now) $errors['status'] = 'A record that has not started yet cannot be Completed. Use Planned.';
    if (mb_strlen($values['description']) > 2000) $errors['description'] = 'What happened must not exceed 2,000 characters.';
    if (mb_strlen($values['incident_details']) > 2000) $errors['incident_details'] = 'Actions taken must not exceed 2,000 characters.';

    if ($values['record_type'] === 'incident') {
        $counts = ['affected_families' => [10000, 'Enter the number of affected families'], 'affected_persons' => [100000, 'Enter the number of affected persons'], 'casualties_dead' => [10000, 'Enter the number of dead'], 'casualties_injured' => [10000, 'Enter the number of injured'], 'casualties_missing' => [10000, 'Enter the number of missing persons']];
        foreach ($counts as $field => [$max, $message]) {
            if ($values[$field] === '') continue;
            $number = filter_var($values[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
            if ($number === false) $errors[$field] = $message . ' (0 to ' . number_format($max) . ').';
            else $values[$field] = $number;
        }
        if (!isset($errors['affected_families']) && !isset($errors['affected_persons']) && is_int($values['affected_families']) && is_int($values['affected_persons']) && $values['affected_persons'] < $values['affected_families']) $errors['affected_persons'] = 'Affected persons cannot be fewer than affected families.';
        if ($values['warning_level'] !== '' && !isset($errors['hazard_type']) && !array_key_exists($values['warning_level'], disaster_warning_options($values['hazard_type']))) $errors['warning_level'] = 'Select a warning level that matches the hazard type.';
        if (!array_key_exists($values['barangay_action'], disaster_barangay_actions())) $errors['barangay_action'] = 'Select the barangay action.';
    } else {
        foreach (disaster_incident_fields() as $field) $values[$field] = '';   // only kept for incidents
        $values['barangay_action'] = 'none';
    }

    if ($values['handled_by'] !== '') {
        $member_id = filter_var($values['handled_by'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $member = null;
        if ($member_id) foreach (disaster_members($connection, (int) ($existing['handled_by'] ?? 0) ?: null) as $row) if ((int) $row['id'] === $member_id) $member = $row;
        if ($member === null) $errors['handled_by'] = 'Select a BDRRMC member from the list.';
        else $values['handled_by'] = $member_id;
    }

    foreach (['hazard_type', 'ended_at', 'description', 'incident_details', 'affected_families', 'affected_persons', 'casualties_dead', 'casualties_injured', 'casualties_missing', 'warning_level', 'handled_by'] as $nullable) if ($values[$nullable] === '') $values[$nullable] = null;
    return ['values' => $values, 'errors' => $errors];
}

function disaster_audit(PDO $connection, int $id, string $action, array $details = []): void
{
    residents_audit($connection, 'disaster', $id, $action, $details);
}

// ── List state (search, filters, sorting, paging — all kept in the URL) ──────────

function disaster_sort_columns(): array
{
    return [
        'reference' => 'd.ref_year %1$s, d.ref_seq',
        'title' => 'd.title',
        'type' => "FIELD(d.record_type, 'preparedness', 'incident', 'response', 'drill', 'mitigation')",
        'area' => 'a.name',
        'date' => disaster_details_ready(db()) ? 'd.started_at' : 'd.record_date',
        'status' => "FIELD(d.status, 'planned', 'ongoing', 'monitoring', 'completed', 'cancelled')",
    ];
}

// Validated list settings from the query string (unknown values fall back to the defaults: newest date first).
function disaster_list_state(array $input): array
{
    $date = static fn (string $value): string => disaster_valid_date($value) ? $value : '';
    $state = [
        'q' => mb_substr(residents_collapse((string) ($input['q'] ?? '')), 0, 100),
        'status' => (string) ($input['status'] ?? ''),
        'type' => (string) ($input['type'] ?? ''),
        'area' => filter_var($input['area'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
        // Show: Current (default) or Archived. Old links with status=archived still open the archived list.
        'archived' => (string) ($input['archived'] ?? '') === '1' || (string) ($input['status'] ?? '') === 'archived',
        'from' => $date((string) ($input['from'] ?? '')),
        'to' => $date((string) ($input['to'] ?? '')),
        'sort' => (string) ($input['sort'] ?? 'date'),
        'dir' => (string) ($input['dir'] ?? 'desc'),
        'page' => max(1, (int) ($input['page'] ?? 1)),
    ];
    if (!array_key_exists($state['status'], disaster_statuses())) $state['status'] = '';
    if (!array_key_exists($state['type'], disaster_types())) $state['type'] = '';
    if ($state['from'] !== '' && $state['to'] !== '' && $state['from'] > $state['to']) [$state['from'], $state['to']] = [$state['to'], $state['from']];
    if (!array_key_exists($state['sort'], disaster_sort_columns())) $state['sort'] = 'date';
    if (!in_array($state['dir'], ['asc', 'desc'], true)) $state['dir'] = 'desc';
    return $state;
}

// Query string of the non-default settings (so shared links stay short).
function disaster_query_string(array $state): string
{
    return http_build_query(array_filter([
        'q' => $state['q'], 'status' => $state['status'], 'type' => $state['type'], 'area' => $state['area'], 'from' => $state['from'], 'to' => $state['to'], 'archived' => !empty($state['archived']) ? '1' : '',
        'sort' => $state['sort'] === 'date' ? '' : $state['sort'], 'dir' => $state['dir'] === 'desc' ? '' : $state['dir'],
        'page' => ($state['page'] ?? 1) > 1 ? $state['page'] : '',
    ], static fn ($value): bool => $value !== null && $value !== ''));
}

function disaster_state_filtered(array $state): bool
{
    return $state['q'] !== '' || $state['status'] !== '' || $state['type'] !== '' || $state['area'] !== null || $state['from'] !== '' || $state['to'] !== '' || !empty($state['archived']);
}

// WHERE conditions and parameters for the list. Archived records appear only under Show: Archived.
// The Area filter matches any of a record's affected areas; a Purok also matches Whole barangay records.
function disaster_list_where(array $state): array
{
    $details = disaster_details_ready(db());
    $where = [!empty($state['archived']) ? 'd.archived_at IS NOT NULL' : 'd.archived_at IS NULL'];
    $params = [];
    if ($state['q'] !== '') {
        $like = '%' . addcslashes($state['q'], '%_\\') . '%';
        $parts = [];
        foreach (['d.reference_no', 'd.title', 'd.description', 'd.incident_details', 'a.name'] as $index => $column) { $parts[] = "$column LIKE :search$index"; $params['search' . $index] = $like; }
        if ($details) { $parts[] = 'EXISTS (SELECT 1 FROM drr_record_areas sr INNER JOIN drr_areas sa ON sa.id = sr.area_id WHERE sr.record_id = d.id AND sa.name LIKE :search_area)'; $params['search_area'] = $like; }
        $where[] = '(' . implode(' OR ', $parts) . ')';
    }
    if ($state['status'] !== '') { $where[] = 'd.status = :status'; $params['status'] = $state['status']; }
    if ($state['type'] !== '') { $where[] = 'd.record_type = :type'; $params['type'] = $state['type']; }
    if ($state['area'] !== null && $details) {
        $where[] = "EXISTS (SELECT 1 FROM drr_record_areas fr INNER JOIN drr_areas fa ON fa.id = fr.area_id WHERE fr.record_id = d.id AND (fr.area_id = :area OR (fa.area_type = 'all_puroks' AND EXISTS (SELECT 1 FROM drr_areas fp WHERE fp.id = :area_purok AND fp.area_type = 'purok'))))";
        $params['area'] = $state['area'];
        $params['area_purok'] = $state['area'];
    } elseif ($state['area'] !== null) { $where[] = 'd.area_id = :area'; $params['area'] = $state['area']; }
    if ($state['from'] !== '') { $where[] = 'd.record_date >= :from'; $params['from'] = $state['from']; }
    if ($state['to'] !== '') { $where[] = 'd.record_date <= :to'; $params['to'] = $state['to']; }
    return [$where, $params];
}

// Every record matching the list filters, in the list's order (for the Excel and PDF exports).
function disaster_records_rows(PDO $connection, array $state, int $limit = 5000): array
{
    [$where, $params] = disaster_list_where($state);
    $statement = $connection->prepare('SELECT d.*, a.name AS area_name, a.area_type' . disaster_record_extra_sql($connection) . ' FROM drr_records d INNER JOIN drr_areas a ON a.id = d.area_id WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . disaster_sort_sql($state['sort'], $state['dir']) . ' LIMIT ' . max(1, $limit));
    $statement->execute($params);
    return array_map('disaster_normalize', $statement->fetchAll());
}

// One-line description of the active filters, for printouts and the audit log.
function disaster_filter_summary(PDO $connection, array $state): string
{
    $parts = [];
    if (!empty($state['archived'])) $parts[] = 'Archived';
    if ($state['status'] !== '') $parts[] = disaster_statuses()[$state['status']] ?? '';
    if ($state['type'] !== '') $parts[] = disaster_types()[$state['type']] ?? '';
    if ($state['area'] !== null && ($area = disaster_area($connection, $state['area']))) $parts[] = $area['area_type'] === 'all_puroks' ? 'Whole barangay' : $area['name'];
    if ($state['from'] !== '' || $state['to'] !== '') $parts[] = ($state['from'] !== '' ? disaster_format_date($state['from']) : 'start') . ' to ' . ($state['to'] !== '' ? disaster_format_date($state['to']) : 'today');
    if ($state['q'] !== '') $parts[] = 'Search: ' . $state['q'];
    return $parts === [] ? 'All records' : implode(' · ', array_filter($parts));
}

function disaster_sort_sql(string $sort, string $dir): string
{
    $direction = $dir === 'asc' ? 'ASC' : 'DESC';
    $column = sprintf(disaster_sort_columns()[$sort] ?? disaster_sort_columns()['date'], $direction);
    return "$column $direction, d.ref_year $direction, d.ref_seq $direction, d.id";
}
