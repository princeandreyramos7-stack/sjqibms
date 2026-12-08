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

// Types offered on the Add/Edit form ("Response" is kept only as a label for older records).
function disaster_form_types(): array
{
    return ['incident' => 'Incident', 'drill' => 'Drill', 'preparedness' => 'Preparedness', 'mitigation' => 'Mitigation'];
}

function disaster_statuses(): array
{
    return ['planned' => 'Planned', 'monitoring' => 'Monitoring', 'ongoing' => 'Ongoing', 'recovery' => 'Recovery', 'completed' => 'Completed', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];
}

// Statuses of each type (migration 20261207_drr_record_form): Incident = Monitoring → Ongoing → Recovery → Closed;
// every other type = Planned → Ongoing → Completed / Cancelled. The first value of each list is not the default:
// see disaster_default_status().
function disaster_type_statuses(string $type): array
{
    $keys = $type === 'incident' ? ['monitoring', 'ongoing', 'recovery', 'closed'] : ['planned', 'ongoing', 'completed', 'cancelled'];
    return array_intersect_key(disaster_statuses(), array_flip($keys));
}

function disaster_default_status(string $type): string
{
    return $type === 'incident' ? 'ongoing' : 'planned';
}

// Incidents still being handled (Active Incidents card, incident pickers). "planned" covers records saved before the
// migration.
function disaster_active_statuses(): array
{
    return ['planned', 'monitoring', 'ongoing', 'recovery'];
}

function disaster_active_statuses_sql(): string
{
    return "'" . implode("', '", disaster_active_statuses()) . "'";
}

// Warning levels used for incidents (PAGASA-style colour-coded warnings).
function disaster_alert_levels(): array
{
    return ['advisory' => 'Advisory', 'yellow' => 'Yellow Warning', 'orange' => 'Orange Warning', 'red' => 'Red Warning'];
}

// Badge colours reuse the existing tones (same as the former sample page).
function disaster_status_badge(string $status): string
{
    $tone = ['planned' => 'pending', 'ongoing' => 'moved', 'monitoring' => 'pending', 'recovery' => 'moved', 'completed' => 'active', 'closed' => 'active', 'cancelled' => 'inactive'][$status] ?? 'inactive';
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

// Migration 20261207_drr_record_form: Recovery / Closed statuses, Venue and Most affected puroks. Until it is imported
// the form asks for it and every list keeps working with the older fields.
function disaster_form_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $table = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_record_priority_areas'")->fetchColumn();
        $venue = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_records' AND COLUMN_NAME = 'venue_area_id'")->fetchColumn();
        $status = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_records' AND COLUMN_NAME = 'status' AND COLUMN_TYPE LIKE '%''recovery''%' AND COLUMN_TYPE LIKE '%''closed''%'")->fetchColumn();
        $ready = $table === 1 && $venue === 1 && $status === 1 && disaster_details_ready($connection);
    }
    return $ready;
}

// Every hazard label (Drought and Other are kept for older records only).
function disaster_record_hazards(): array
{
    return ['typhoon' => 'Typhoon', 'flood' => 'Flood', 'fire' => 'Fire', 'earthquake' => 'Earthquake', 'landslide' => 'Landslide', 'drought' => 'Drought/El Niño', 'other' => 'Other'];
}

// Hazards offered on the form.
function disaster_form_hazards(): array
{
    return array_intersect_key(disaster_record_hazards(), array_flip(['typhoon', 'flood', 'fire', 'earthquake', 'landslide']));
}

// Alert levels offered on the form (stored in warning_level), for incidents and drills. Older values (Advisory,
// Rainfall Advisory) keep their label and stay on a record until it is changed.
function disaster_form_alert_levels(): array
{
    $levels = [];
    for ($number = 1; $number <= 5; $number++) $levels['signal_' . $number] = 'Signal No. ' . $number;
    return $levels + ['rainfall_yellow' => 'Yellow Rainfall', 'rainfall_orange' => 'Orange Rainfall', 'rainfall_red' => 'Red Rainfall'];
}

// Types that have a Venue (a building). Incidents and drills have a hazard and an alert level instead
// (disaster_hazard_record_types()).
function disaster_venue_record_types(): array
{
    return ['preparedness', 'mitigation'];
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
    $short = disaster_form_alert_levels()[$level] ?? $labels[$level];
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
        . ', (SELECT hc.name FROM drr_contacts hc WHERE hc.id = d.handled_by) AS handled_by_name'
        . (!disaster_form_ready($connection) ? '' : ", (SELECT GROUP_CONCAT(pa.name ORDER BY pa.sort_order, pa.name SEPARATOR ', ') FROM drr_record_priority_areas pr INNER JOIN drr_areas pa ON pa.id = pr.area_id WHERE pr.record_id = d.id) AS priority_area_names"
            . ', (SELECT GROUP_CONCAT(pr.area_id ORDER BY pr.area_id) FROM drr_record_priority_areas pr WHERE pr.record_id = d.id) AS priority_area_ids'
            . ', (SELECT va.name FROM drr_areas va WHERE va.id = d.venue_area_id) AS venue_name');
}

// Fills the new fields on rows read before the migration (or with no area rows yet), so every page works either way.
function disaster_normalize(array $row): array
{
    if (!array_key_exists('warning_level', $row)) $row['warning_level'] = ['advisory' => 'rainfall_advisory', 'yellow' => 'rainfall_yellow', 'orange' => 'rainfall_orange', 'red' => 'rainfall_red'][$row['alert_level'] ?? ''] ?? null;
    $row += ['hazard_type' => null, 'started_at' => null, 'ended_at' => null, 'barangay_action' => 'none', 'casualties_dead' => null, 'casualties_injured' => null, 'casualties_missing' => null, 'handled_by' => null, 'handled_by_name' => null, 'area_names' => null, 'area_ids' => null, 'venue_area_id' => null, 'venue_name' => null, 'priority_area_names' => null, 'priority_area_ids' => null];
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
    return ['all_puroks' => 'Whole barangay', 'purok' => 'Purok', 'place' => 'Building'];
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
    $statement = $connection->prepare('SELECT id, name, area_type, purok, is_active, created_by FROM drr_areas WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

// An area by its name, ignoring letter case and extra spaces (names are unique in drr_areas).
function disaster_area_by_name(PDO $connection, string $name): ?array
{
    $statement = $connection->prepare('SELECT id, name, area_type, purok, is_active, created_by FROM drr_areas WHERE LOWER(name) = LOWER(:name) LIMIT 1');
    $statement->execute(['name' => residents_collapse($name)]);
    return $statement->fetch() ?: null;
}

// Same rule as Manage Areas for building names.
function disaster_valid_area_name(string $name): bool
{
    return mb_strlen($name) >= 2 && mb_strlen($name) <= 120 && preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\s&.,\'()\/\-]*$/u', $name) === 1;
}

// Active buildings offered as Venue suggestions.
function disaster_venue_suggestions(PDO $connection): array
{
    return $connection->query("SELECT id, name FROM drr_areas WHERE area_type = 'place' AND is_active = 1 ORDER BY name")->fetchAll();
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

// Most affected puroks of a Whole-barangay record (need evacuation or rescue), in display order.
function disaster_record_priority_areas(PDO $connection, int $record_id): array
{
    if (!disaster_form_ready($connection)) return [];
    $statement = $connection->prepare('SELECT a.id, a.name, a.area_type, a.is_active FROM drr_record_priority_areas pa INNER JOIN drr_areas a ON a.id = pa.area_id WHERE pa.record_id = :id ORDER BY a.sort_order, a.name');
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
// venue_area_id once migration 20261207_drr_record_form is imported.
function disaster_fields(): array
{
    $fields = ['title', 'record_type', 'hazard_type', 'area_id', 'record_date', 'started_at', 'ended_at', 'status', 'description', 'incident_details', 'affected_families', 'affected_persons', 'casualties_dead', 'casualties_injured', 'casualties_missing', 'warning_level', 'barangay_action', 'handled_by'];
    if (disaster_form_ready(db())) $fields[] = 'venue_area_id';
    return $fields;
}

// Kept for incidents only.
function disaster_incident_fields(): array
{
    return ['affected_families', 'affected_persons', 'casualties_dead', 'casualties_injured', 'casualties_missing'];
}

// Server-side validation. $existing is the stored record when editing (a deactivated area, archived member or older
// value already on the record is kept). Returns the values to save, plus 'area_ids' (drr_record_areas) and
// 'priority_area_ids' (drr_record_priority_areas, Most affected puroks).
// Affected areas: Puroks only. "Whole barangay" ticked → the record's area is All Puroks and the ticked Puroks are the
// Most affected puroks (optional); not ticked → the ticked Puroks are the affected areas (at least one).
function disaster_validate(PDO $connection, array $input, ?array $existing = null): array
{
    $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    $ids = static fn (string $key): array => array_values(array_unique(array_filter(array_map(static fn ($id): int => is_scalar($id) ? (int) $id : 0, is_array($input[$key] ?? null) ? $input[$key] : []), static fn (int $id): bool => $id > 0)));
    $values = [
        'title' => residents_collapse($text('title')),
        'record_type' => $text('record_type'),
        'hazard_type' => $text('hazard_type'),
        'whole_barangay' => $text('whole_barangay') === '1',
        'area_ids' => $ids('area_ids'),
        'priority_area_ids' => [],
        'area_id' => null,
        'venue_area_id' => $text('venue_area_id'),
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
    $keep = static fn (string $field): string => (string) ($existing[$field] ?? '');

    if (mb_strlen($values['title']) < 3 || mb_strlen($values['title']) > 150) $errors['title'] = 'Enter a title of 3 to 150 characters.';
    // A type no longer offered (Response) stays only on a record that already has it.
    if (!array_key_exists($values['record_type'], disaster_form_types()) && !($values['record_type'] !== '' && $values['record_type'] === $keep('record_type') && array_key_exists($values['record_type'], disaster_types()))) $errors['record_type'] = 'Select a type.';
    $hazard_type = in_array($values['record_type'], disaster_hazard_record_types(), true);
    if ($hazard_type) {
        $hazard_ok = array_key_exists($values['hazard_type'], disaster_form_hazards()) || ($values['hazard_type'] !== '' && $values['hazard_type'] === $keep('hazard_type') && array_key_exists($values['hazard_type'], disaster_record_hazards()));
        if (!$hazard_ok) $errors['hazard_type'] = 'Select the hazard. It is required for incidents and drills.';
        $warning_ok = $values['warning_level'] === '' || array_key_exists($values['warning_level'], disaster_form_alert_levels()) || ($values['warning_level'] === $keep('warning_level') && array_key_exists($values['warning_level'], disaster_warning_levels()));
        if (!$warning_ok) $errors['warning_level'] = 'Select an alert level from the list.';
    } else {
        $values['hazard_type'] = '';
        $values['warning_level'] = '';
    }

    // Affected areas: Puroks only (a deactivated Purok already on the record is kept).
    $kept = array_map('intval', array_filter(explode(',', $keep('area_ids') . ',' . $keep('priority_area_ids'))));
    $puroks = [];
    foreach ($values['area_ids'] as $area_id) {
        $area = disaster_area($connection, $area_id);
        if ($area === null || $area['area_type'] !== 'purok') { $errors['area_ids'] = 'Select the puroks again.'; break; }
        if ((int) $area['is_active'] !== 1 && !in_array($area_id, $kept, true)) { $errors['area_ids'] = $area['name'] . ' is no longer in use. Untick it.'; break; }
        $puroks[] = $area;
    }
    $order = array_flip(array_map(static fn (array $area): int => (int) $area['id'], disaster_areas($connection, null, true)));
    usort($puroks, static fn (array $a, array $b): int => ($order[(int) $a['id']] ?? 0) <=> ($order[(int) $b['id']] ?? 0));
    $purok_ids = array_map(static fn (array $area): int => (int) $area['id'], $puroks);
    if ($values['whole_barangay']) {
        $whole = $connection->query("SELECT id FROM drr_areas WHERE area_type = 'all_puroks' ORDER BY id LIMIT 1")->fetchColumn();
        if ($whole === false) $errors['area_ids'] = 'The "All Puroks" area is missing. Check Manage Areas.';
        $values['area_ids'] = $whole === false ? [] : [(int) $whole];
        $values['priority_area_ids'] = $purok_ids;
    } else {
        $values['area_ids'] = $purok_ids;
        if ($purok_ids === [] && !isset($errors['area_ids'])) $errors['area_ids'] = 'Tick Whole barangay or at least one purok.';
    }
    $values['area_id'] = $values['area_ids'][0] ?? null;

    // Venue: a building, for Preparedness and Mitigation only (optional), typed by name. A name already in Manage Areas
    // (any letter case) uses that building, and turns it back on when it was deactivated; a new name is added as a
    // Building when the record is saved (disaster_form.php). 'venue_new' / 'venue_reactivate' tell the form what to do.
    $values['venue_name'] = residents_collapse($text('venue_name'));
    $values['venue_new'] = null;
    $values['venue_reactivate'] = null;
    $values['venue_area_id'] = '';
    if (in_array($values['record_type'], disaster_venue_record_types(), true) && $values['venue_name'] !== '') {
        $match = disaster_area_by_name($connection, $values['venue_name']);
        if ($match !== null && $match['area_type'] !== 'place') $errors['venue_name'] = $match['area_type'] === 'purok' ? $match['name'] . ' is a purok. Tick it under Affected areas instead.' : 'Type the name of a building.';
        elseif ($match !== null) {
            $values['venue_area_id'] = (int) $match['id'];
            $values['venue_name'] = $match['name'];
            if ((int) $match['is_active'] !== 1) $values['venue_reactivate'] = (int) $match['id'];
        } elseif (!disaster_valid_area_name($values['venue_name'])) $errors['venue_name'] = 'Enter a venue name of 2 to 120 characters (letters, numbers and . , \' ( ) / & -).';
        else $values['venue_new'] = $values['venue_name'];
    } else {
        $values['venue_name'] = '';
    }

    $start = disaster_parse_datetime($values['started_at']);
    if ($values['started_at'] === '') $errors['started_at'] = 'Enter the start date and time.';
    elseif ($start === null) $errors['started_at'] = 'Enter a valid start date and time.';
    elseif ($start < new DateTimeImmutable('2000-01-01')) $errors['started_at'] = 'Enter a realistic start date.';
    elseif ($start > $now->modify('+1 year')) $errors['started_at'] = 'Enter a start within the next year.';
    else { $values['started_at'] = $start->format('Y-m-d H:i:s'); $values['record_date'] = $start->format('Y-m-d'); }
    if ($values['ended_at'] !== '') {
        $end = disaster_parse_datetime($values['ended_at']);
        if ($end === null) $errors['ended_at'] = 'Enter a valid end date and time, or leave it blank.';
        elseif ($start !== null && $end < $start) $errors['ended_at'] = 'The end date cannot be earlier than the start date.';
        elseif ($end > $now->modify('+1 year')) $errors['ended_at'] = 'Enter an end within the next year.';
        else $values['ended_at'] = $end->format('Y-m-d H:i:s');
    }

    // Status: from the list of the record's type.
    $statuses = disaster_type_statuses($values['record_type']);
    if (!array_key_exists($values['status'], $statuses)) $errors['status'] = 'Select a status for this type.';
    elseif (in_array($values['status'], ['completed', 'closed'], true) && $start !== null && $start > $now) $errors['status'] = 'A record that has not started yet cannot be ' . $statuses[$values['status']] . '.';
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

    foreach (['hazard_type', 'ended_at', 'description', 'incident_details', 'affected_families', 'affected_persons', 'casualties_dead', 'casualties_injured', 'casualties_missing', 'warning_level', 'handled_by', 'venue_area_id'] as $nullable) if ($values[$nullable] === '') $values[$nullable] = null;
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
        'hazard' => "FIELD(d.hazard_type, 'typhoon', 'flood', 'fire', 'earthquake', 'landslide', 'drought', 'other')",
        'alert' => "FIELD(d.warning_level, 'advisory', 'rainfall_advisory', 'signal_1', 'rainfall_yellow', 'signal_2', 'rainfall_orange', 'signal_3', 'rainfall_red', 'signal_4', 'signal_5')",
        'status' => "FIELD(d.status, 'planned', 'monitoring', 'ongoing', 'recovery', 'completed', 'closed', 'cancelled')",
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
