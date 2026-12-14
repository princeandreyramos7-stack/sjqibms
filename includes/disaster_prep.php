<?php
declare(strict_types=1);

require_once __DIR__ . '/disaster.php';

// Disaster Management — preparedness (migration 20260930_disaster_preparedness): evacuation centers, hazard-prone
// areas, BDRRMC members and emergency hotlines. Vulnerable Residents is read-only from the Residents module.

function disaster_prep_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $check = $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('drr_areas', 'drr_evacuation_centers', 'drr_hazard_areas', 'drr_contacts')");
        $ready = (int) $check->fetchColumn() === 4;
    }
    return $ready;
}

// Records kept by this file: table, list page, and the words used in messages.
function disaster_prep_kinds(): array
{
    return [
        'center' => ['table' => 'drr_evacuation_centers', 'list' => 'disaster_centers.php', 'noun' => 'evacuation center', 'audit' => 'disaster_center'],
        'hazard' => ['table' => 'drr_hazard_areas', 'list' => 'disaster_hazards.php', 'noun' => 'hazard-prone area', 'audit' => 'disaster_hazard'],
        'contact' => ['table' => 'drr_contacts', 'list' => 'disaster_contacts.php', 'noun' => 'contact', 'audit' => 'disaster_contact'],
    ];
}

// Module tabs shown on every Disaster Management list page.
// Four tabs. Evacuees and damage belong to an incident and are opened from it (they show under Incidents); the Risk
// Map holds the hazard-prone areas and the vulnerable residents per Purok. Alerts were removed (Announcements are used).
function disaster_tabs(string $active): string
{
    // Pages without a tab of their own highlight the tab they belong to: Damage → Incidents, Vulnerable list → Risk Profile.
    $active = ['evacuation' => 'evacuees', 'damage' => 'records', 'hazards' => 'risk', 'vulnerable' => 'risk'][$active] ?? $active;
    $tabs = ['records' => ['disaster.php', 'Incidents'], 'risk' => ['disaster_hazards.php', 'Risk Profile'], 'centers' => ['disaster_centers.php', 'Evacuation Centers'], 'evacuees' => ['disaster_evacuation.php', 'Evacuees'], 'contacts' => ['disaster_contacts.php', 'BDRRMC & Hotlines']];
    $html = '<nav class="announcement-tabs page-tabs drr-tabs" aria-label="Disaster Management sections">';
    foreach ($tabs as $key => [$href, $label]) $html .= '<a class="announcement-tab' . ($key === $active ? ' active" aria-current="page' : '') . '" href="' . e($href) . '">' . e($label) . '</a>';
    return $html . '</nav>';
}

// ── Labels ─────────────────────────────────────────────────────────────────────

// Standby (ready, not open yet), Open, Full and Closed. Full is not chosen by staff: it is shown automatically when the
// persons checked in reach the capacity (disaster_center_effective_status).
function disaster_center_statuses(): array
{
    return ['standby' => 'Standby', 'open' => 'Open', 'full' => 'Full', 'closed' => 'Closed'];
}

// Statuses staff can set on the form (Standby needs migration 20261206_drr_center_standby_facilities.sql).
function disaster_center_manual_statuses(): array
{
    $statuses = ['standby' => 'Standby', 'open' => 'Open', 'closed' => 'Closed'];
    if (!disaster_centers_v2_ready()) unset($statuses['standby']);
    return $statuses;
}

function disaster_centers_v2_ready(): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_evacuation_centers' AND ((COLUMN_NAME = 'status' AND COLUMN_TYPE LIKE '%standby%') OR COLUMN_NAME IN ('has_pwd_access', 'has_first_aid', 'has_women_area', 'has_generator'))")->fetchColumn() === 5;
    return $ready;
}

// Status to show: an Open (or already Full) center whose occupants reach the capacity is Full; a Full center with space
// again is Open. Standby and Closed are shown as set.
function disaster_center_effective_status(array $center, int $persons): string
{
    $status = (string) $center['status'];
    if (!in_array($status, ['open', 'full'], true)) return $status;
    return $persons >= (int) $center['capacity'] ? 'full' : 'open';
}

function disaster_center_status_badge(string $status): string
{
    $tone = ['standby' => 'pending', 'open' => 'active', 'closed' => 'inactive', 'full' => 'deceased'][$status] ?? 'inactive';
    return '<span class="resident-status resident-status-' . e($tone) . '">' . e(disaster_center_statuses()[$status] ?? ucfirst($status)) . '</span>';
}

function disaster_facilities(): array
{
    $facilities = ['has_toilets' => 'Toilets', 'has_water' => 'Water', 'has_electricity' => 'Electricity', 'has_kitchen' => 'Kitchen'];
    if (disaster_centers_v2_ready()) $facilities += ['has_pwd_access' => 'PWD ramp/accessible', 'has_first_aid' => 'First aid area', 'has_women_area' => 'Separate area for women & lactating mothers', 'has_generator' => 'Generator'];
    return $facilities;
}

// Names typed in lowercase or ALL CAPS become Title Case ("jamil tabuyo" → "Jamil Tabuyo"); words already written with
// capitals (BDRRMC, McArthur) are kept, and small joining words (of, and, sa, ng) stay lowercase inside a name.
function disaster_title_case(string $value): string
{
    $value = residents_collapse($value);
    if ($value === '') return '';
    $all_caps = mb_strtoupper($value) === $value;
    $words = explode(' ', $value);
    foreach ($words as $index => $word) {
        $lower = mb_strtolower($word);
        if (!$all_caps && $word !== $lower) continue;
        if ($index > 0 && in_array($lower, ['of', 'and', 'the', 'at', 'in', 'for', 'sa', 'ng'], true)) { $words[$index] = $lower; continue; }
        $words[$index] = preg_replace_callback("/(^|[(\-'.\/])(\p{Ll})/u", static fn (array $m): string => $m[1] . mb_strtoupper($m[2]), $lower) ?? $word;
    }
    return implode(' ', $words);
}

// PH mobile number in the stored form 09XXXXXXXXX ("0970 711 2132", "+63 970 711 2132" and "9707112132" are accepted);
// null when it is not a PH mobile number.
function disaster_ph_mobile(string $value): ?string
{
    if (preg_match('/[^\d\s+\-().]/', $value)) return null;   // letters or other symbols: not a phone number
    $digits = preg_replace('/\D/', '', $value) ?? '';
    if (strlen($digits) === 12 && str_starts_with($digits, '63')) $digits = '0' . substr($digits, 2);
    elseif (strlen($digits) === 10 && str_starts_with($digits, '9')) $digits = '0' . $digits;
    return preg_match('/^09\d{9}$/', $digits) ? $digits : null;
}

// "09707112132" → tappable "0970 711 2132"; other numbers are shown as stored.
function disaster_mobile_link(?string $number): string
{
    $mobile = disaster_ph_mobile((string) $number);
    if ($mobile === null) return disaster_tel_link($number);
    return '<a class="activity-detail-link drr-nowrap" href="tel:+63' . e(substr($mobile, 1)) . '">' . e(substr($mobile, 0, 4) . ' ' . substr($mobile, 4, 3) . ' ' . substr($mobile, 7)) . '</a>';
}

// Every hazard label, including types no longer offered, so older entries still display (Storm surge: the barangay is
// inland, Quirino, Isabela). Same list as the incident records (disaster_record_hazards).
function disaster_hazard_type_labels(): array
{
    return ['typhoon' => 'Typhoon/Strong wind', 'flood' => 'Flood', 'landslide' => 'Rain-induced landslide', 'fire' => 'Fire', 'earthquake' => 'Earthquake', 'drought' => 'Drought/El Niño', 'other' => 'Other', 'storm_surge' => 'Storm surge'];
}

// Typhoon, Earthquake and Drought need migration 20261205_drr_hazard_types.sql (new values of the hazard_type column).
function disaster_hazard_types_ready(): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_hazard_areas' AND COLUMN_NAME = 'hazard_type' AND COLUMN_TYPE LIKE '%typhoon%'")->fetchColumn() === 1;
    return $ready;
}

// Hazard types offered on the form and the filter.
function disaster_hazard_types(): array
{
    $offered = disaster_hazard_type_labels();
    unset($offered['storm_surge']);
    if (!disaster_hazard_types_ready()) unset($offered['typhoon'], $offered['earthquake'], $offered['drought']);
    return $offered;
}

function disaster_hazard_label(array $hazard): string
{
    return $hazard['hazard_type'] === 'other' && $hazard['hazard_other'] ? 'Other — ' . $hazard['hazard_other'] : (disaster_hazard_type_labels()[$hazard['hazard_type']] ?? $hazard['hazard_type']);
}

function disaster_risk_levels(): array
{
    return ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'];
}

function disaster_risk_badge(string $level): string
{
    return '<span class="drr-risk drr-risk-' . e($level) . '">' . e(disaster_risk_levels()[$level] ?? ucfirst($level)) . '</span>';
}

// BDRRMC v2 (migration 20261206_drr_bdrrmc): BDRRMC position, thematic area, trainings, the member picked from
// Residents / Officials, more roles and hotline categories, and the BDRRMC settings. Before it, the old form is kept.
function disaster_bdrrmc_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $columns = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_contacts' AND COLUMN_NAME IN ('resident_id', 'personnel_id', 'bdrrmc_position', 'thematic_area', 'trainings')")->fetchColumn();
        $settings = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_settings'")->fetchColumn();
        $ready = $columns === 5 && $settings === 1;
    }
    return $ready;
}

function disaster_member_roles(): array
{
    $roles = ['rescue' => 'Rescue', 'relief' => 'Relief', 'medical' => 'Medical', 'communication' => 'Communication', 'security' => 'Security'];
    if (disaster_bdrrmc_ready(db())) $roles += ['evacuation' => 'Evacuation / Camp Management', 'early_warning' => 'Early Warning'];
    return $roles + ['other' => 'Other'];
}

function disaster_hotline_categories(): array
{
    $categories = ['mdrrmo' => 'MDRRMO', 'bfp' => 'Fire (BFP)', 'pnp' => 'Police (PNP)', 'hospital' => 'Hospital / Health'];
    if (disaster_bdrrmc_ready(db())) $categories += ['rhu' => 'Rural Health Unit', 'red_cross' => 'Red Cross', 'electric_coop' => 'Electric Cooperative'];
    return $categories + ['other' => 'Other'];
}

// BDRRMC positions, Chairperson first (the list order).
function disaster_bdrrmc_positions(): array
{
    return ['chairperson' => 'Chairperson', 'vice_chairperson' => 'Vice Chairperson', 'team_leader' => 'Team Leader', 'secretary' => 'Secretary', 'member' => 'Member'];
}

// The four thematic areas of RA 10121 (the NDRRM framework), in order.
function disaster_thematic_areas(): array
{
    return ['prevention_mitigation' => 'Prevention & Mitigation', 'preparedness' => 'Preparedness', 'response' => 'Response', 'recovery_rehabilitation' => 'Recovery & Rehabilitation'];
}

// The thematic area a member's team belongs to, so the form asks for the team only: Early Warning is Preparedness, the
// response teams are Response, and "Other" is not set. A thematic area saved before (the old form asked for it) is kept.
function disaster_role_thematic_area(?string $role): ?string
{
    return match ((string) $role) {
        'early_warning' => 'preparedness',
        'rescue', 'relief', 'medical', 'communication', 'security', 'evacuation' => 'response',
        default => null,
    };
}

// The member's thematic area: the saved one, else the one of their team.
function disaster_member_area(array $member): ?string
{
    $saved = (string) ($member['thematic_area'] ?? '');
    return $saved !== '' ? $saved : disaster_role_thematic_area($member['member_role'] ?? null);
}

// The same rule in SQL, for the thematic area filter of the list (built from fixed keys only, no input).
function disaster_member_area_sql(): string
{
    $cases = [];
    foreach (['early_warning', 'rescue', 'relief', 'medical', 'communication', 'security', 'evacuation'] as $role) $cases[] = "WHEN '$role' THEN '" . disaster_role_thematic_area($role) . "'";
    return "COALESCE(thematic_area, CASE member_role " . implode(' ', $cases) . ' ELSE NULL END)';
}

// ORDER BY expressions that follow the label lists above (unknown / NULL values last).
function disaster_field_order(string $column, array $keys): string
{
    return 'FIELD(' . $column . ', ' . implode(', ', array_map(static fn (string $key): string => "'" . $key . "'", array_keys($keys))) . ') = 0, FIELD(' . $column . ', ' . implode(', ', array_map(static fn (string $key): string => "'" . $key . "'", array_keys($keys))) . ')';
}

// BDRRMC settings: EO / Resolution that created the BDRRMC (number and date) and its Chairperson (Punong Barangay).
function disaster_bdrrmc_setting_labels(): array
{
    return ['bdrrmc_order_no' => 'EO / Resolution No.', 'bdrrmc_order_date' => 'Date issued', 'bdrrmc_chairperson' => 'Chairperson (Punong Barangay)'];
}

function disaster_bdrrmc_settings(PDO $connection): array
{
    $settings = array_fill_keys(array_keys(disaster_bdrrmc_setting_labels()), '');
    if (!disaster_bdrrmc_ready($connection)) return $settings;
    $statement = $connection->query("SELECT s.setting_key, s.setting_value, s.updated_at, u.name AS updated_by_name FROM drr_settings s LEFT JOIN users u ON u.id = s.updated_by WHERE s.setting_key LIKE 'bdrrmc\\_%'");
    $updated = null;
    foreach ($statement->fetchAll() as $row) {
        if (!array_key_exists($row['setting_key'], $settings)) continue;
        $settings[$row['setting_key']] = (string) $row['setting_value'];
        if ($row['setting_value'] !== null && ($updated === null || $row['updated_at'] > $updated['at'])) $updated = ['at' => $row['updated_at'], 'by' => $row['updated_by_name']];
    }
    $settings['updated'] = $updated;
    return $settings;
}

// The current Punong Barangay from Officials, suggested as the Chairperson when none is saved yet.
function disaster_punong_barangay(PDO $connection): string
{
    try {
        $name = $connection->query("SELECT full_name FROM barangay_personnel WHERE status = 'active' AND (position LIKE '%Punong Barangay%' OR position LIKE '%Barangay Captain%' OR position LIKE '%Chairman%') ORDER BY id LIMIT 1")->fetchColumn();
        return is_string($name) ? $name : '';
    } catch (PDOException) {
        return '';
    }
}

// ── Shared lists for the hotline poster and the residents' Disaster Info page ─────────────────────────────────
// Current (not archived) evacuation centers, open first, then full, then closed.
function disaster_current_centers(PDO $connection): array
{
    return $connection->query("SELECT c.*, a.name AS area_name FROM drr_evacuation_centers c LEFT JOIN drr_areas a ON a.id = c.area_id WHERE c.archived_at IS NULL ORDER BY FIELD(c.status, 'open', 'full', 'standby', 'closed'), c.name")->fetchAll();
}

// Current (not archived) emergency hotlines by category.
function disaster_current_hotlines(PDO $connection): array
{
    return $connection->query("SELECT id, name, hotline_category, contact_number, alternate_number, notes FROM drr_contacts WHERE contact_type = 'hotline' AND archived_at IS NULL ORDER BY " . disaster_field_order('hotline_category', disaster_hotline_categories()) . ', name')->fetchAll();
}

// A number as a tap-to-call link (digits and a leading + only in the href).
function disaster_tel_link(?string $number): string
{
    $number = trim((string) $number);
    if ($number === '') return '';
    $dial = preg_replace('/(?!^\+)[^\d]/', '', $number) ?? '';
    return '<a class="activity-detail-link" href="tel:' . e($dial) . '">' . e($number) . '</a>';
}

// ── Shared validation ──────────────────────────────────────────────────────────

// Phone numbers: mobile (09XX XXX XXXX, +63…), landline ((078) 123-4567) or short hotlines (911). 3–15 digits.
function disaster_phone_error(string $value, bool $required, string $label = 'contact number'): ?string
{
    if ($value === '') return $required ? 'Enter the ' . $label . '.' : null;
    // Numbers only, 3 to 11 digits: mobile numbers (09171234567), landlines and short hotlines such as 911.
    if (!preg_match('/^\d{3,11}$/', $value)) return 'Enter the ' . $label . ' using numbers only, 3 to 11 digits (for example 09171234567 or 911).';
    return null;
}

function disaster_person_name_error(string $value, bool $required, string $label = 'name'): ?string
{
    if ($value === '') return $required ? 'Enter the ' . $label . '.' : null;
    if (mb_strlen($value) < 2 || mb_strlen($value) > 150 || !preg_match("/^\p{L}[\p{L}\p{M}\s.,'\-]*$/u", $value)) return 'Enter the ' . $label . ' (letters only, 2 to 150 characters).';
    return null;
}

function disaster_optional_count(string $value, int $max, string $message): array
{
    if ($value === '') return [null, null];
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
    return $number === false ? [$value, $message] : [$number, null];
}

// Area chosen on a form: must exist and be active, unless it is the one already on the record.
function disaster_area_error(PDO $connection, string $value, ?int $current): array
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $area = $id ? disaster_area($connection, $id) : null;
    if ($area === null) return [$value, 'Select an area.'];
    if ((int) $area['is_active'] !== 1 && $current !== (int) $id) return [$value, 'This area is no longer in use. Select another area.'];
    return [(int) $id, null];
}

// ── Finding records ────────────────────────────────────────────────────────────

function disaster_prep_find(PDO $connection, string $kind, int $id, bool $lock = false): ?array
{
    $table = disaster_prep_kinds()[$kind]['table'] ?? null;
    if ($table === null) return null;
    $join = $kind === 'contact' ? '' : ' INNER JOIN drr_areas a ON a.id = t.area_id';
    $statement = $connection->prepare('SELECT t.*' . ($kind === 'contact' ? '' : ', a.name AS area_name') . ", cu.name AS created_by_name, uu.name AS updated_by_name FROM $table t$join LEFT JOIN users cu ON cu.id = t.created_by LEFT JOIN users uu ON uu.id = t.updated_by WHERE t.id = :id LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

function disaster_prep_audit(PDO $connection, string $kind, int $id, string $action, array $details = []): void
{
    residents_audit($connection, disaster_prep_kinds()[$kind]['audit'], $id, $action, $details);
}

// Saves a new or edited center / hazard / contact inside a transaction. Editing re-reads the row with a lock and refuses
// when it changed after the form was opened (updated_at). Returns [id, message]; throws RuntimeException or PDOException.
function disaster_prep_save(PDO $connection, string $kind, array $fields, array $values, ?array $record, string $label): array
{
    $kinds = disaster_prep_kinds();
    $table = $kinds[$kind]['table'];
    $user = current_user()['id'];
    $params = array_intersect_key($values, array_flip($fields));
    $connection->beginTransaction();
    try {
        if ($record !== null) {
            $locked = disaster_prep_find($connection, $kind, (int) $record['id'], true);
            if (!$locked || $locked['updated_at'] !== $record['updated_at'] || $locked['archived_at'] !== null) throw new RuntimeException('This record was changed by another action after you opened it. Reload the page to review the latest information.');
            $changed = array_values(array_filter($fields, static fn (string $f): bool => (string) ($values[$f] ?? '') !== (string) ($locked[$f] ?? '')));
            if ($changed !== []) {
                $set = implode(', ', array_map(static fn (string $f): string => "$f = :$f", $fields));
                $connection->prepare("UPDATE $table SET $set, updated_by = :user WHERE id = :id")->execute($params + ['user' => $user, 'id' => $record['id']]);
                disaster_prep_audit($connection, $kind, (int) $record['id'], $kinds[$kind]['audit'] . '_updated', ['name' => $label, 'changed_fields' => $changed]);
            }
            $result = [(int) $record['id'], $changed === [] ? 'No changes were made.' : $label . ' was updated.'];
        } else {
            $columns = implode(', ', $fields);
            $placeholders = implode(', ', array_map(static fn (string $f): string => ":$f", $fields));
            $connection->prepare("INSERT INTO $table ($columns, created_by, updated_by) VALUES ($placeholders, :user, :updater)")->execute($params + ['user' => $user, 'updater' => $user]);
            $id = (int) $connection->lastInsertId();
            disaster_prep_audit($connection, $kind, $id, $kinds[$kind]['audit'] . '_created', ['name' => $label]);
            $result = [$id, $label . ' was added.'];
        }
        $connection->commit();
        return $result;
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        throw $exception;
    }
}

// ── Evacuation centers ─────────────────────────────────────────────────────────

function disaster_center_fields(): array
{
    return array_merge(['name', 'address', 'area_id', 'capacity'], array_keys(disaster_facilities()), ['contact_person', 'contact_number', 'status']);
}

function disaster_center_validate(PDO $connection, array $input, ?array $existing = null): array
{
    $values = [
        'name' => disaster_title_case(is_string($input['name'] ?? null) ? $input['name'] : ''),
        'address' => residents_collapse($input['address'] ?? ''),
        'area_id' => trim((string) ($input['area_id'] ?? '')),
        'capacity' => trim((string) ($input['capacity'] ?? '')),
        'contact_person' => disaster_title_case(is_string($input['contact_person'] ?? null) ? $input['contact_person'] : ''),
        'contact_number' => residents_collapse($input['contact_number'] ?? ''),
        'status' => (string) ($input['status'] ?? ''),
    ];
    foreach (array_keys(disaster_facilities()) as $facility) $values[$facility] = (string) ($input[$facility] ?? '') === '1' ? 1 : 0;
    $errors = [];
    if (mb_strlen($values['name']) < 3 || mb_strlen($values['name']) > 150) $errors['name'] = 'Enter the center name (3 to 150 characters).';
    if (mb_strlen($values['address']) < 3 || mb_strlen($values['address']) > 255) $errors['address'] = 'Enter the address (3 to 255 characters).';
    [$values['area_id'], $area_error] = disaster_area_error($connection, $values['area_id'], isset($existing['area_id']) ? (int) $existing['area_id'] : null);
    if ($area_error) $errors['area_id'] = $area_error;
    $capacity = filter_var($values['capacity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
    if ($capacity === false) $errors['capacity'] = 'Enter the capacity in persons (1 to 10,000).';
    else $values['capacity'] = $capacity;
    // A contact person saved before the letters-only rule (e.g. "Teresita M. Ramos (School Principal)") stays valid while unchanged.
    $saved_person = residents_collapse((string) ($existing['contact_person'] ?? ''));
    if (($saved_person === '' || $values['contact_person'] !== $saved_person) && $error = disaster_person_name_error($values['contact_person'], false, 'contact person\'s name')) $errors['contact_person'] = $error;
    if ($values['contact_number'] !== '') {
        $mobile = disaster_ph_mobile($values['contact_number']);
        if ($mobile === null) $errors['contact_number'] = 'Enter a PH mobile number: 11 digits starting with 09 (for example 0917 123 4567).';
        else $values['contact_number'] = $mobile;
    }
    // Full is automatic; a center already marked Full by the check-in keeps it when nothing else is chosen.
    $allowed = disaster_center_manual_statuses() + (($existing['status'] ?? '') === 'full' ? ['full' => 'Full'] : []);
    if (!array_key_exists($values['status'], $allowed)) $errors['status'] = 'Select a status.';
    foreach (['contact_person', 'contact_number'] as $nullable) if ($values[$nullable] === '') $values[$nullable] = null;
    return ['values' => $values, 'errors' => $errors];
}

// ── Hazard-prone areas ─────────────────────────────────────────────────────────

function disaster_hazard_fields(): array
{
    return ['area_id', 'hazard_type', 'hazard_other', 'risk_level', 'families_at_risk', 'notes'];
}

function disaster_hazard_validate(PDO $connection, array $input, ?array $existing = null): array
{
    $values = [
        'area_id' => trim((string) ($input['area_id'] ?? '')),
        'hazard_type' => (string) ($input['hazard_type'] ?? ''),
        'hazard_other' => residents_collapse($input['hazard_other'] ?? ''),
        'risk_level' => (string) ($input['risk_level'] ?? ''),
        'families_at_risk' => trim((string) ($input['families_at_risk'] ?? '')),
        'notes' => trim((string) ($input['notes'] ?? '')),
    ];
    $errors = [];
    [$values['area_id'], $area_error] = disaster_area_error($connection, $values['area_id'], isset($existing['area_id']) ? (int) $existing['area_id'] : null);
    if ($area_error) $errors['area_id'] = $area_error;
    // A type no longer offered (Storm surge) is accepted only on the entry that already has it.
    $allowed = disaster_hazard_types() + (($existing['hazard_type'] ?? '') === 'storm_surge' ? ['storm_surge' => 'Storm surge'] : []);
    if (!array_key_exists($values['hazard_type'], $allowed)) $errors['hazard_type'] = 'Select a hazard type.';
    elseif ($values['hazard_type'] === 'other' && (mb_strlen($values['hazard_other']) < 3 || mb_strlen($values['hazard_other']) > 100)) $errors['hazard_other'] = 'Describe the hazard when "Other" is selected (3 to 100 characters).';
    if ($values['hazard_type'] !== 'other') $values['hazard_other'] = '';
    if (!array_key_exists($values['risk_level'], disaster_risk_levels())) $errors['risk_level'] = 'Select a risk level.';
    [$values['families_at_risk'], $count_error] = disaster_optional_count($values['families_at_risk'], 10000, 'Enter the number of families at risk (0 to 10,000).');
    if ($count_error) $errors['families_at_risk'] = $count_error;
    if (mb_strlen($values['notes']) > 1000) $errors['notes'] = 'Notes must not exceed 1,000 characters.';
    // The same hazard is recorded once per area (archived entries do not count).
    if (!isset($errors['area_id']) && !isset($errors['hazard_type']) && !isset($errors['hazard_other'])) {
        $statement = $connection->prepare('SELECT COUNT(*) FROM drr_hazard_areas WHERE area_id = :area AND hazard_type = :type AND COALESCE(hazard_other, \'\') = :other AND archived_at IS NULL AND id <> :id');
        $statement->execute(['area' => $values['area_id'], 'type' => $values['hazard_type'], 'other' => $values['hazard_other'], 'id' => (int) ($existing['id'] ?? 0)]);
        if ((int) $statement->fetchColumn() > 0) $errors['hazard_type'] = 'This hazard is already recorded for this area. Edit the existing entry instead.';
    }
    foreach (['hazard_other', 'notes'] as $nullable) if ($values[$nullable] === '') $values[$nullable] = null;
    return ['values' => $values, 'errors' => $errors];
}

// The DRR area of a Purok in the Purok list of Residents (code '5' = Purok 5), or null when it has none yet.
function disaster_purok_area(PDO $connection, string $code): ?array
{
    $statement = $connection->prepare("SELECT id, name, area_type, purok, is_active FROM drr_areas WHERE area_type = 'purok' AND purok = :code ORDER BY is_active DESC, id LIMIT 1");
    $statement->execute(['code' => $code]);
    return $statement->fetch() ?: null;
}

// Creates the DRR area of a Purok from the Residents list (or returns the existing one). Called inside the caller's
// transaction when there is one. Returns the area id.
function disaster_purok_area_create(PDO $connection, string $code, string $name): int
{
    $area = disaster_purok_area($connection, $code) ?? disaster_area_by_name($connection, $name);
    if ($area !== null) return (int) $area['id'];
    $connection->prepare("INSERT INTO drr_areas (name, area_type, purok, sort_order, created_by) VALUES (:name, 'purok', :purok, :sort, :user)")->execute(['name' => $name, 'purok' => $code, 'sort' => min(99, 10 + (int) $code), 'user' => current_user()['id']]);
    $id = (int) $connection->lastInsertId();
    residents_audit($connection, 'disaster_area', $id, 'disaster_area_created', ['name' => $name, 'type' => disaster_area_types()['purok'], 'from' => 'Purok list (Residents)']);
    return $id;
}

// The Puroks on the hazard form: every Purok in the Purok list of Residents (Manage Puroks), so a Purok added there
// appears here automatically. code => ['name', 'area' => its DRR area or null (created when a hazard is saved for it),
// 'families' => households with at least one active member].
function disaster_hazard_puroks(PDO $connection): array
{
    $families = [];
    $statement = $connection->query("SELECT h.purok, COUNT(DISTINCT h.id) FROM households h INNER JOIN resident_households rh ON rh.household_id = h.id AND rh.is_primary = 1 AND rh.left_at IS NULL INNER JOIN residents r ON r.id = rh.resident_id AND r.status = 'active' GROUP BY h.purok");
    foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$purok, $count]) $families[(string) $purok] = (int) $count;
    $puroks = [];
    foreach (residents_purok_options() as $code => $name) $puroks[(string) $code] = ['name' => (string) $name, 'area' => disaster_purok_area($connection, (string) $code), 'families' => $families[(string) $code] ?? 0];
    return $puroks;
}

// Add Hazard Area: one hazard for several areas at once, each with its own risk level, clicked per area on the form
// (risk[area id] = low | medium | high; an area left without a level is not included). Puroks come from the Purok list
// of Residents (purok_risk[code] = level for a Purok that has no DRR area yet; it is created when saved). Buildings
// typed on the form (new_area[n] = name, new_risk[n] = level) are added to Areas when saved; Puroks cannot be typed.
// One entry is saved per area; a level on All Puroks covers every Purok, so a Purok with that same level is left out.
// Returns values (the shared fields), entries (one per area: area_id or null for a new one, name, risk_level, new, type)
// and errors; per-area problems are in errors['areas'].
function disaster_hazard_validate_many(PDO $connection, array $input): array
{
    // The shared fields (hazard, other, notes) use the one-area rules; the area and level are checked below per area.
    $common = disaster_hazard_validate($connection, ['area_id' => '', 'risk_level' => 'low', 'families_at_risk' => ''] + $input);
    $values = $common['values'];
    $errors = array_diff_key($common['errors'], ['area_id' => true, 'risk_level' => true]);
    $levels = disaster_risk_levels();
    $risks = is_array($input['risk'] ?? null) ? $input['risk'] : [];
    $new_names = is_array($input['new_area'] ?? null) ? $input['new_area'] : [];
    $new_risks = is_array($input['new_risk'] ?? null) ? $input['new_risk'] : [];
    $entries = [];
    $problems = [];
    foreach ($risks as $area_id => $level) {
        $level = is_string($level) ? $level : '';
        if ($level === '') continue;
        $id = filter_var($area_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $area = $id ? disaster_area($connection, (int) $id) : null;
        if ($area === null || (int) $area['is_active'] !== 1) { $problems[] = 'An area is no longer available. Reload the page and choose again.'; continue; }
        if (!isset($levels[$level])) { $problems[] = 'Choose Low, Medium or High for ' . $area['name'] . '.'; continue; }
        $entries[(int) $area['id']] = ['area_id' => (int) $area['id'], 'name' => (string) $area['name'], 'risk_level' => $level, 'new' => null, 'type' => (string) $area['area_type']];
    }
    // Puroks of the Residents list that have no DRR area yet.
    $purok_names = residents_purok_options();
    $purok_risks = is_array($input['purok_risk'] ?? null) ? $input['purok_risk'] : [];
    foreach ($purok_risks as $code => $level) {
        $level = is_string($level) ? $level : '';
        if ($level === '') continue;
        $code = (string) $code;
        if (!isset($purok_names[$code])) { $problems[] = 'A Purok is no longer in the Purok list. Reload the page and choose again.'; continue; }
        if (!isset($levels[$level])) { $problems[] = 'Choose Low, Medium or High for ' . $purok_names[$code] . '.'; continue; }
        $area = disaster_purok_area($connection, $code);
        if ($area !== null) $entries[(int) $area['id']] = ['area_id' => (int) $area['id'], 'name' => (string) $area['name'], 'risk_level' => $level, 'new' => null, 'type' => 'purok'];
        else $entries['purok:' . $code] = ['area_id' => null, 'name' => (string) $purok_names[$code], 'risk_level' => $level, 'new' => ['kind' => 'purok', 'purok' => $code], 'type' => 'purok'];
    }
    // Typed areas are Buildings; Puroks come only from the Purok list of Residents.
    foreach ($new_names as $n => $raw) {
        $name = residents_collapse(is_string($raw) ? $raw : '');
        if ($name === '') continue;
        $level = is_string($new_risks[$n] ?? null) ? $new_risks[$n] : '';
        if (preg_match('/^(?:purok\s*)?\d{1,2}$/iu', $name)) { $problems[] = '"' . $name . '": Puroks come from the Purok list in Residents (Manage Puroks); a Purok added there appears in the list here.'; continue; }
        if (!disaster_valid_area_name($name)) { $problems[] = '"' . mb_substr($name, 0, 40) . '": enter a building name of 2 to 120 characters (letters, numbers, spaces and & . , \' ( ) / -).'; continue; }
        if (!isset($levels[$level])) { $problems[] = 'Choose Low, Medium or High for ' . $name . '.'; continue; }
        $known = disaster_area_by_name($connection, $name);
        if ($known !== null) {
            // Typed although it is already in the list: the existing building is used.
            if ($known['area_type'] !== 'place') { $problems[] = $known['name'] . ' is not a building: click its risk level in the list above.'; continue; }
            if ((int) $known['is_active'] !== 1) { $problems[] = $known['name'] . ' is in Areas but inactive. Activate it on the Areas page first.'; continue; }
            $entries[(int) $known['id']] = ['area_id' => (int) $known['id'], 'name' => (string) $known['name'], 'risk_level' => $level, 'new' => null, 'type' => 'place'];
            continue;
        }
        $entries['new:' . mb_strtolower($name)] = ['area_id' => null, 'name' => $name, 'risk_level' => $level, 'new' => ['kind' => 'place', 'purok' => null], 'type' => 'place'];
    }
    // A level on All Puroks covers every Purok: a Purok with the same level is not saved again (only a Purok with a
    // different level gets its own entry).
    $all_levels = array_column(array_filter($entries, static fn (array $entry): bool => $entry['type'] === 'all_puroks'), 'risk_level');
    if ($all_levels !== []) $entries = array_filter($entries, static fn (array $entry): bool => !($entry['type'] === 'purok' && in_array($entry['risk_level'], $all_levels, true)));
    if ($problems !== []) $errors['areas'] = implode(' ', array_values(array_unique($problems)));
    elseif ($entries === []) $errors['areas'] = 'Click the risk level of at least one area.';
    // The same hazard is recorded once per area (archived entries do not count).
    if (!isset($errors['hazard_type']) && !isset($errors['hazard_other']) && $entries !== []) {
        $check = $connection->prepare('SELECT COUNT(*) FROM drr_hazard_areas WHERE area_id = :area AND hazard_type = :type AND COALESCE(hazard_other, \'\') = :other AND archived_at IS NULL');
        $taken = [];
        foreach ($entries as $entry) {
            if ($entry['area_id'] === null) continue;
            $check->execute(['area' => $entry['area_id'], 'type' => $values['hazard_type'], 'other' => (string) ($values['hazard_other'] ?? '')]);
            if ((int) $check->fetchColumn() > 0) $taken[] = $entry['name'];
        }
        if ($taken !== []) $errors['areas'] = trim(($errors['areas'] ?? '') . ' ' . disaster_hazard_label($values) . ' is already recorded for ' . implode(', ', $taken) . '. Remove ' . (count($taken) === 1 ? 'it' : 'them') . ' here, or edit the existing ' . (count($taken) === 1 ? 'entry' : 'entries') . ' in the list.');
    }
    return ['values' => $values, 'entries' => array_values($entries), 'errors' => $errors];
}

// Saves one entry per area in one transaction (all or nothing), adding the typed areas to Areas first. Returns the count.
function disaster_hazard_create_many(PDO $connection, array $values, array $entries): int
{
    $user = current_user()['id'];
    $audit = disaster_prep_kinds()['hazard']['audit'];
    $connection->beginTransaction();
    try {
        $insert = $connection->prepare('INSERT INTO drr_hazard_areas (area_id, hazard_type, hazard_other, risk_level, families_at_risk, notes, created_by, updated_by) VALUES (:area, :type, :other, :risk, NULL, :notes, :user, :updater)');
        foreach ($entries as $entry) {
            $area_id = $entry['area_id'];
            if ($area_id === null && $entry['new']['kind'] === 'purok') $area_id = disaster_purok_area_create($connection, (string) $entry['new']['purok'], $entry['name']);
            elseif ($area_id === null) {
                // Added by someone else at the same moment: that building is used.
                $found = disaster_area_by_name($connection, $entry['name']);
                if ($found !== null) $area_id = (int) $found['id'];
                else {
                    $connection->prepare("INSERT INTO drr_areas (name, area_type, created_by) VALUES (:name, 'place', :user)")->execute(['name' => $entry['name'], 'user' => $user]);
                    $area_id = (int) $connection->lastInsertId();
                    residents_audit($connection, 'disaster_area', $area_id, 'disaster_area_created', ['name' => $entry['name'], 'type' => disaster_area_types()['place']]);
                }
            }
            $insert->execute(['area' => $area_id, 'type' => $values['hazard_type'], 'other' => $values['hazard_other'], 'risk' => $entry['risk_level'], 'notes' => $values['notes'], 'user' => $user, 'updater' => $user]);
            disaster_prep_audit($connection, 'hazard', (int) $connection->lastInsertId(), $audit . '_created', ['name' => $entry['name'] . ' — ' . disaster_hazard_label($values), 'risk_level' => disaster_risk_levels()[$entry['risk_level']]]);
        }
        $connection->commit();
        return count($entries);
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        throw $exception;
    }
}

// Active hazards per type and area (hazard_type => [area id => risk level]) for the Add Hazard Area form, which marks an
// area that already has the chosen hazard. "Other" hazards are told apart by their description, so they are left out.
function disaster_hazard_recorded(PDO $connection, ?int $except_id = null): array
{
    $statement = $connection->prepare("SELECT area_id, hazard_type, risk_level FROM drr_hazard_areas WHERE archived_at IS NULL AND hazard_type <> 'other' AND id <> :id");
    $statement->execute(['id' => $except_id ?? 0]);
    $recorded = [];
    foreach ($statement->fetchAll() as $row) $recorded[(string) $row['hazard_type']][(string) $row['area_id']] = (string) $row['risk_level'];
    return $recorded;
}

// ── BDRRMC members and hotlines ────────────────────────────────────────────────

function disaster_contact_fields(?PDO $connection = null): array
{
    $fields = ['contact_type', 'name', 'member_role', 'hotline_category', 'position', 'contact_number', 'alternate_number', 'notes'];
    if ($connection !== null && disaster_bdrrmc_ready($connection)) $fields = array_merge($fields, ['resident_id', 'personnel_id', 'bdrrmc_position', 'thematic_area', 'trainings']);
    return $fields;
}

// The member picked in the form: an active resident or an active official (Officials). Returns
// ['resident_id', 'personnel_id', 'name', 'contact_number'], or null when the pick is no longer valid.
// $current keeps the record's own link valid on edit even when that person is no longer active.
function disaster_contact_person(PDO $connection, string $kind, int $id, ?array $current = null): ?array
{
    if ($kind === 'resident') {
        $statement = $connection->prepare('SELECT id, first_name, middle_name, last_name, suffix, contact_number, status FROM residents WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if (!$row || ($row['status'] !== 'active' && (int) ($current['resident_id'] ?? 0) !== $id)) return null;
        return ['resident_id' => (int) $row['id'], 'personnel_id' => null, 'name' => residents_full_name($row), 'contact_number' => (string) $row['contact_number']];
    }
    if ($kind === 'personnel') {
        $statement = $connection->prepare('SELECT id, full_name, contact_number, status FROM barangay_personnel WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if (!$row || ($row['status'] === 'inactive' && (int) ($current['personnel_id'] ?? 0) !== $id)) return null;
        return ['resident_id' => null, 'personnel_id' => (int) $row['id'], 'name' => residents_collapse((string) $row['full_name']), 'contact_number' => (string) $row['contact_number']];
    }
    return null;
}

function disaster_contact_validate(array $input, ?PDO $connection = null, ?array $record = null): array
{
    $v2 = $connection !== null && disaster_bdrrmc_ready($connection);
    $values = [
        'contact_type' => (string) ($input['contact_type'] ?? ''),
        'name' => residents_collapse($input['name'] ?? ''),
        'member_role' => (string) ($input['member_role'] ?? ''),
        'hotline_category' => (string) ($input['hotline_category'] ?? ''),
        'position' => residents_collapse($input['position'] ?? ''),
        'contact_number' => residents_collapse($input['contact_number'] ?? ''),
        'alternate_number' => residents_collapse($input['alternate_number'] ?? ''),
        'notes' => residents_collapse($input['notes'] ?? ''),
    ];
    if ($v2) $values += [
        'resident_id' => ctype_digit((string) ($input['resident_id'] ?? '')) ? (string) $input['resident_id'] : '',
        'personnel_id' => ctype_digit((string) ($input['personnel_id'] ?? '')) ? (string) $input['personnel_id'] : '',
        'bdrrmc_position' => (string) ($input['bdrrmc_position'] ?? ''),
        'thematic_area' => '',   // set from the team below
        'trainings' => residents_collapse($input['trainings'] ?? ''),
    ];
    $errors = [];
    if (!in_array($values['contact_type'], ['member', 'hotline'], true)) $errors['contact_type'] = 'Select Member or Hotline.';
    if ($values['contact_type'] === 'member') {
        // Picked from Residents / Officials: the name comes from that record (re-read here). Otherwise a typed name.
        $person = null;
        if ($v2 && $values['resident_id'] !== '') $person = disaster_contact_person($connection, 'resident', (int) $values['resident_id'], $record);
        elseif ($v2 && $values['personnel_id'] !== '') $person = disaster_contact_person($connection, 'personnel', (int) $values['personnel_id'], $record);
        if ($v2 && ($values['resident_id'] !== '' || $values['personnel_id'] !== '') && $person === null) {
            $errors['name'] = 'The selected person is no longer active. Pick someone else or type the name.';
            $values['resident_id'] = $values['personnel_id'] = '';
        } elseif ($person !== null) {
            $values['name'] = $person['name'];
            $values['resident_id'] = (string) ($person['resident_id'] ?? '');
            $values['personnel_id'] = (string) ($person['personnel_id'] ?? '');
        }
        if (!isset($errors['name']) && $error = disaster_person_name_error($values['name'], true, 'member\'s name')) $errors['name'] = $error;
        if (!array_key_exists($values['member_role'], disaster_member_roles())) $errors['member_role'] = 'Select the member\'s role or team.';
        if ($v2 && !array_key_exists($values['bdrrmc_position'], disaster_bdrrmc_positions())) $errors['bdrrmc_position'] = 'Select the member\'s BDRRMC position.';
        // Thematic area: no longer asked. It follows the team; a saved one is kept while the team stays the same.
        if ($v2) {
            $saved_area = (string) ($record['thematic_area'] ?? '');
            $values['thematic_area'] = $saved_area !== '' && (string) ($record['member_role'] ?? '') === $values['member_role'] ? $saved_area : (string) disaster_role_thematic_area($values['member_role']);
        }
        if ($v2 && mb_strlen($values['trainings']) > 255) $errors['trainings'] = 'Keep the trainings to 255 characters.';
        $values['hotline_category'] = '';
    } else {
        if (mb_strlen($values['name']) < 2 || mb_strlen($values['name']) > 150) $errors['name'] = 'Enter the office or hotline name (2 to 150 characters).';
        if ($values['contact_type'] === 'hotline' && !array_key_exists($values['hotline_category'], disaster_hotline_categories())) $errors['hotline_category'] = 'Select a category.';
        $values['member_role'] = '';
        if ($v2) foreach (['resident_id', 'personnel_id', 'bdrrmc_position', 'thematic_area', 'trainings'] as $member_only) $values[$member_only] = '';
    }
    if (mb_strlen($values['position']) > 100) $errors['position'] = 'Keep the position to 100 characters.';
    if ($error = disaster_phone_error($values['contact_number'], true)) $errors['contact_number'] = $error;
    if ($error = disaster_phone_error($values['alternate_number'], false, 'alternate number')) $errors['alternate_number'] = $error;
    if (mb_strlen($values['notes']) > 255) $errors['notes'] = 'Keep the notes to 255 characters.';
    foreach (['member_role', 'hotline_category', 'position', 'alternate_number', 'notes', 'resident_id', 'personnel_id', 'bdrrmc_position', 'thematic_area', 'trainings'] as $nullable) if (array_key_exists($nullable, $values) && $values[$nullable] === '') $values[$nullable] = null;
    return ['values' => $values, 'errors' => $errors];
}

// ── Vulnerable residents (read-only from Residents) ────────────────────────────
// Only what the Residents module records can be used: senior citizens and children under 5 come from the birth date;
// PWD and solo parents come from the checkboxes on the resident profile (once migration 20261007_resident_pwd_solo_parent
// is applied); the "Priority" group comes from the Health records (disaster_priority_visible()). A resident can be in more
// than one group (for example a senior citizen who is also a PWD) and is then listed once with every group shown.

function disaster_vulnerable_groups(): array
{
    $groups = ['senior' => 'Senior citizen (60+)', 'under5' => 'Child under 5'];
    if (residents_sector_ready(db())) $groups += ['pwd' => 'PWD (person with disability)', 'solo_parent' => 'Solo parent'];
    if (disaster_priority_visible()) $groups['priority'] = disaster_priority_reason_visible() ? 'Pregnant' : 'Priority';
    // Serious chronic illness is NOT listed here: it stays with the Health Workers (owner's decision, 2026-10-04).
    return $groups;
}

// "Priority": residents who are pregnant, inferred from the Health module (a prenatal visit in the last 280 days with no
// postnatal visit after it), so they are included in evacuation and relief planning. Pregnancy is sensitive personal
// information (Data Privacy Act), so the reason is shown only to Health Workers (owner's decision, 2026-10-07); everyone
// else who may see vulnerable residents' names (not the Treasurer) sees only "Priority", and the group key, filter value
// and badge class never name it. No health record or detail is ever shown here.
function disaster_priority_visible(): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'health_records'")->fetchColumn() === 1;
    return $ready && disaster_can_view_vulnerable();
}

function disaster_priority_reason_visible(): bool
{
    return has_role('health_worker');
}

// Short labels for badges and table cells.
function disaster_vulnerable_short_label(string $group): string
{
    return ['senior' => 'Senior', 'under5' => 'Under 5', 'pwd' => 'PWD', 'solo_parent' => 'Solo Parent', 'priority' => disaster_priority_reason_visible() ? 'Pregnant' : 'Priority'][$group] ?? $group;
}

// SQL condition for a group on residents r (dates computed here from today's date, quoted).
function disaster_vulnerable_condition(PDO $connection, string $group): string
{
    $today = new DateTimeImmutable('today');
    return match ($group) {
        // Age from the birth date; residents with no birth date (NULL, empty or 0000-00-00) are never counted.
        'senior' => "r.birth_date IS NOT NULL AND r.birth_date > '1000-01-01' AND TIMESTAMPDIFF(YEAR, r.birth_date, CURDATE()) >= 60",
        'under5' => "r.birth_date IS NOT NULL AND r.birth_date > '1000-01-01' AND r.birth_date <= CURDATE() AND TIMESTAMPDIFF(YEAR, r.birth_date, CURDATE()) < 5",
        'pwd' => 'r.is_pwd = 1',
        'solo_parent' => 'r.is_solo_parent = 1',
        'priority' => "EXISTS (SELECT 1 FROM health_records hp WHERE hp.resident_id = r.id AND hp.service = 'prenatal' AND hp.archived_at IS NULL AND hp.status <> 'cancelled' AND hp.service_date > " . $connection->quote($today->modify('-280 days')->format('Y-m-d')) . ' AND hp.service_date <= ' . $connection->quote($today->format('Y-m-d'))
            . " AND NOT EXISTS (SELECT 1 FROM health_records pn WHERE pn.resident_id = r.id AND pn.service = 'postnatal' AND pn.archived_at IS NULL AND pn.status <> 'cancelled' AND pn.service_date >= hp.service_date))",
    };
}

function disaster_vulnerable_state(array $input): array
{
    $state = [
        'q' => mb_substr(residents_collapse((string) ($input['q'] ?? '')), 0, 100),
        'purok' => residents_collapse((string) ($input['purok'] ?? '')),
        'group' => (string) ($input['group'] ?? ''),
    ];
    if (!array_key_exists($state['group'], disaster_vulnerable_groups())) $state['group'] = '';
    if (mb_strlen($state['purok']) > 80) $state['purok'] = '';
    return $state;
}

// Active residents in the chosen groups, ordered by Purok then name. Each row carries 'vulnerable_groups' (every group
// the resident belongs to, in the order of disaster_vulnerable_groups()).
function disaster_vulnerable_rows(PDO $connection, array $state): array
{
    $conditions = [];
    foreach (array_keys(disaster_vulnerable_groups()) as $group) $conditions[$group] = '(' . disaster_vulnerable_condition($connection, $group) . ')';
    $groups = $state['group'] === '' ? '(' . implode(' OR ', $conditions) . ')' : $conditions[$state['group']];
    $flags = implode(', ', array_map(static fn (string $group, string $condition): string => "($condition) AS g_$group", array_keys($conditions), $conditions));
    $where = ["r.status = 'active'", $groups];
    $params = [];
    if ($state['purok'] !== '') { $where[] = 'r.purok = :purok'; $params['purok'] = $state['purok']; }
    if ($state['q'] !== '') {
        $like = '%' . addcslashes($state['q'], '%_\\') . '%';
        $where[] = "(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name, r.suffix) LIKE :q1 OR CONCAT_WS(' ', r.first_name, r.last_name) LIKE :q2 OR r.address LIKE :q3)";
        $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
    }
    $statement = $connection->prepare("SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.birth_date, r.sex, r.purok, r.address, r.contact_number, $flags, h.household_no FROM residents r LEFT JOIN resident_households rh ON rh.resident_id = r.id AND rh.is_primary = 1 AND rh.left_at IS NULL LEFT JOIN households h ON h.id = rh.household_id WHERE " . implode(' AND ', $where) . ' ORDER BY r.purok, r.last_name, r.first_name, r.id');
    $statement->execute($params);
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['vulnerable_groups'] = array_values(array_filter(array_keys($conditions), static fn (string $group): bool => (int) $row['g_' . $group] === 1));
    }
    unset($row);
    return $rows;
}

// How many listed residents are in each group (a resident in two groups counts in both).
function disaster_vulnerable_counts(array $rows): array
{
    $counts = array_fill_keys(array_keys(disaster_vulnerable_groups()), 0);
    foreach ($rows as $row) foreach ($row['vulnerable_groups'] as $group) $counts[$group]++;
    return $counts;
}

// "5 senior citizens · 3 children under 5 · 2 PWD · 1 solo parent"
function disaster_vulnerable_summary(array $counts): string
{
    $words = ['senior' => ['senior citizen', 'senior citizens'], 'under5' => ['child under 5', 'children under 5'], 'pwd' => ['PWD', 'PWD'], 'solo_parent' => ['solo parent', 'solo parents'], 'priority' => disaster_priority_reason_visible() ? ['pregnant', 'pregnant'] : ['priority', 'priority']];
    $parts = [];
    foreach ($counts as $group => $count) $parts[] = $count . ' ' . $words[$group][$count === 1 ? 0 : 1];
    return implode(' · ', $parts);
}
// Age for the list: months for babies under 1 year, otherwise completed years.
function disaster_age_label(?string $birth_date): string
{
    $age = residents_age($birth_date);
    if ($age === null) return '—';
    if ($age > 0) return $age . ' yr' . ($age === 1 ? '' : 's');
    $months = (int) (new DateTimeImmutable((string) $birth_date))->diff(new DateTimeImmutable('today'))->format('%m');
    return $months . ' mo' . ($months === 1 ? '' : 's');
}

// Puroks offered in the filter: Purok 1–4 plus any other Purok still stored on an active resident's profile.
function disaster_vulnerable_puroks(PDO $connection): array
{
    $puroks = array_map('strval', array_keys(residents_purok_options()));
    foreach ($connection->query("SELECT DISTINCT purok FROM residents WHERE status = 'active' AND purok <> ''")->fetchAll(PDO::FETCH_COLUMN) as $value) if (!in_array((string) $value, $puroks, true)) $puroks[] = (string) $value;
    return $puroks;
}

// Rows grouped by Purok label, with the count of each group inside it.
function disaster_vulnerable_grouped(array $rows): array
{
    $groups = [];
    foreach ($rows as $row) {
        $label = residents_purok_label((string) $row['purok']);
        $groups[$label] ??= ['rows' => []];
        $groups[$label]['rows'][] = $row;
    }
    foreach ($groups as &$group) $group['counts'] = disaster_vulnerable_counts($group['rows']);
    unset($group);
    return $groups;
}
// ── Risk Profile: per Purok ───────────────────────────────────────────────────────
// The Purok a DRR area stands for: "Purok 3" → '3', "All Puroks" → '*', anything else (a building) → null.
function disaster_area_purok(string $area_name): ?string
{
    if (preg_match('/^Purok\s+(\S+)$/i', trim($area_name), $match)) return $match[1];
    return strcasecmp(trim($area_name), 'All Puroks') === 0 ? '*' : null;
}

// For Purok 1–4: families (households with at least one active member, from Households), the vulnerable residents
// by group (from Residents) and the current hazards recorded for that Purok or for All Puroks. Nothing is typed in.
function disaster_risk_by_purok(PDO $connection): array
{
    $puroks = [];
    foreach (residents_purok_options() as $value => $label) $puroks[(string) $value] = ['label' => $label, 'families' => 0, 'vulnerable' => array_fill_keys(array_keys(disaster_vulnerable_groups()), 0), 'vulnerable_total' => 0, 'hazards' => []];
    $statement = $connection->query("SELECT h.purok, COUNT(DISTINCT h.id) FROM households h INNER JOIN resident_households rh ON rh.household_id = h.id AND rh.is_primary = 1 AND rh.left_at IS NULL INNER JOIN residents r ON r.id = rh.resident_id AND r.status = 'active' GROUP BY h.purok");
    foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$purok, $count]) if (isset($puroks[(string) $purok])) $puroks[(string) $purok]['families'] = (int) $count;
    foreach (disaster_vulnerable_rows($connection, ['q' => '', 'purok' => '', 'group' => '']) as $row) {
        $purok = (string) $row['purok'];
        if (!isset($puroks[$purok])) continue;
        $puroks[$purok]['vulnerable_total']++;
        foreach ($row['vulnerable_groups'] as $group) $puroks[$purok]['vulnerable'][$group]++;
    }
    $hazards = $connection->query("SELECT h.*, a.name AS area_name, a.area_type, a.purok AS area_purok FROM drr_hazard_areas h INNER JOIN drr_areas a ON a.id = h.area_id WHERE h.archived_at IS NULL ORDER BY FIELD(h.risk_level, 'high', 'medium', 'low'), h.hazard_type")->fetchAll();
    foreach ($hazards as $hazard) {
        // The area's type decides: "All Puroks" → every Purok, a Purok area → that Purok (name used only as a fallback).
        $purok = match ((string) $hazard['area_type']) {
            'all_puroks' => '*',
            'purok' => trim((string) $hazard['area_purok']) !== '' ? trim((string) $hazard['area_purok']) : disaster_area_purok((string) $hazard['area_name']),
            default => disaster_area_purok((string) $hazard['area_name']),
        };
        // Purok keys such as '1' become integer array keys in PHP, so compare them as strings.
        foreach ($puroks as $key => &$entry) if ($purok === '*' || $purok === (string) $key) $entry['hazards'][] = $hazard;
        unset($entry);
    }
    return $puroks;
}

// Capacity check for the Evacuation Centers page: total capacity of the current (not archived) centers against the
// active residents living in Puroks with an active hazard (every Purok when a hazard covers "All Puroks").
function disaster_capacity_check(PDO $connection): array
{
    $capacity = (int) $connection->query('SELECT COALESCE(SUM(capacity), 0) FROM drr_evacuation_centers WHERE archived_at IS NULL')->fetchColumn();
    $options = residents_purok_options();
    $hazard_puroks = [];
    $hazards = $connection->query("SELECT a.name AS area_name, a.area_type, a.purok AS area_purok FROM drr_hazard_areas h INNER JOIN drr_areas a ON a.id = h.area_id WHERE h.archived_at IS NULL")->fetchAll();
    foreach ($hazards as $hazard) {
        $purok = match ((string) $hazard['area_type']) {
            'all_puroks' => '*',
            'purok' => trim((string) $hazard['area_purok']) !== '' ? trim((string) $hazard['area_purok']) : disaster_area_purok((string) $hazard['area_name']),
            default => disaster_area_purok((string) $hazard['area_name']),
        };
        if ($purok === '*') { $hazard_puroks = array_map('strval', array_keys($options)); break; }
        if ($purok !== null && isset($options[$purok])) $hazard_puroks[$purok] = $purok;
    }
    $hazard_puroks = array_values(array_unique($hazard_puroks));
    $persons = 0;
    if ($hazard_puroks !== []) {
        $marks = implode(', ', array_fill(0, count($hazard_puroks), '?'));
        $statement = $connection->prepare("SELECT COUNT(*) FROM residents WHERE status = 'active' AND purok IN ($marks)");
        $statement->execute($hazard_puroks);
        $persons = (int) $statement->fetchColumn();
    }
    sort($hazard_puroks);
    return ['capacity' => $capacity, 'persons' => $persons, 'puroks' => array_map(static fn (string $purok): string => (string) ($options[$purok] ?? $purok), $hazard_puroks)];
}

// Families at risk for a hazard row: the families of its Purok (all Puroks for "All Puroks"); null for a building.
function disaster_hazard_families(array $risk, string $area_name): ?int
{
    $purok = disaster_area_purok($area_name);
    if ($purok === null) return null;
    if ($purok === '*') return array_sum(array_column($risk, 'families'));
    return $risk[$purok]['families'] ?? null;
}

// Editable header of the printouts (templates/disaster/report_settings.php).
function disaster_report_settings(): array
{
    $settings = require __DIR__ . '/../templates/disaster/report_settings.php';
    $defaults = ['header_lines' => [], 'barangay_name' => '', 'office' => '', 'address' => '', 'logo' => '', 'records_title' => 'DISASTER RISK REDUCTION RECORDS', 'incident_title' => 'INCIDENT REPORT', 'incident_intro' => '', 'signatories' => []];
    $settings = is_array($settings) ? array_merge($defaults, $settings) : $defaults;
    if ($settings['logo'] !== '' && !is_file(__DIR__ . '/../' . $settings['logo'])) $settings['logo'] = '';
    return $settings;
}

// Active residents whose birth date is missing (they cannot be classified by age).
function disaster_vulnerable_unknown_count(PDO $connection): int
{
    return (int) $connection->query("SELECT COUNT(*) FROM residents WHERE status = 'active' AND (birth_date IS NULL OR birth_date < '1000-01-01' OR birth_date > CURDATE())")->fetchColumn();
}
