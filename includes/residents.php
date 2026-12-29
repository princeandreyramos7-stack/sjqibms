<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/navigation.php';
require_once __DIR__ . '/dashboard_stats.php';

// Viewing follows the existing Residents navigation roles; managing follows the announcement-management roles (super_admin, secretary).
function residents_can_view(): bool
{
    return can_access_navigation('residents');
}

function residents_can_manage(): bool
{
    return role_can('residents.manage');
}

function residents_require_view(): void
{
    require_auth();
    if (!residents_can_view()) {
        http_response_code(403);
        exit('Access denied.');
    }
}

function residents_require_manage(): void
{
    require_auth();
    if (!residents_can_manage()) {
        http_response_code(403);
        exit('Access denied.');
    }
}

// Option lists mirror the live ENUM definitions of residents.status, residents.sex and residents.civil_status.
function residents_status_labels(): array
{
    return ['active' => 'Active', 'pending' => 'Pending', 'inactive' => 'Inactive', 'moved' => 'Moved', 'deceased' => 'Deceased'];
}

// The statuses Change Resident Status offers from the current one. Pending is only for a new profile waiting for
// verification, so a verified resident is never put back to Pending (an Active resident can become Inactive, Moved or
// Deceased). A Pending profile can still be given any of the other statuses.
function residents_status_targets(string $from): array
{
    $targets = residents_status_labels();
    unset($targets[$from], $targets['pending']);
    return $targets;
}

// ── Archive / Delete (migration 20261217_residents_archive) ────────────────────
// A resident who is no longer Active (Inactive, Moved, Deceased) or a Pending profile that will not be approved can be
// archived: hidden from the Residents list (Status: Archived) and restorable. The Secretary and the System Administrator
// archive and restore; only the System Administrator deletes, and only an archived resident with no records anywhere
// (owner's decision, 2026-12-17). Before the migration is run, none of this is offered.
function residents_archive_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'residents' AND COLUMN_NAME IN ('archived_at', 'archived_by', 'archive_reason')")->fetchColumn() === 3;
    return $ready;
}

// Statuses that can be archived. An Active resident gets a status first (Change Status), which also handles the household.
function residents_archivable_statuses(): array
{
    return ['inactive', 'moved', 'deceased', 'pending'];
}

function residents_can_delete(): bool
{
    return residents_can_manage() && has_role('super_admin');
}

// Why an archived resident cannot be deleted: the modules that still have records of the resident (empty = can be
// deleted). Health records are only called "other records", so their existence is not shown outside Health.
// Household membership history and sector tags are removed with the resident; registration applications and household
// member requests are kept without the link.
function residents_delete_blockers(PDO $connection, int $id): array
{
    $checks = [
        ['document_requests', 'resident_id', 'Documents'],
        ['assistance_distributions', 'resident_id', 'Relief & Assistance'],
        ['drr_relief_distributions', 'resident_id', 'Relief & Assistance'],
        ['drr_evacuations', 'resident_id', 'Disaster Management (evacuation)'],
        ['drr_evacuee_members', 'resident_id', 'Disaster Management (evacuation)'],
        ['drr_contacts', 'resident_id', 'BDRRMC & Hotlines'],
        ['finance_transactions', 'resident_id', 'Financial Management'],
        ['complaint_cases', 'complainant_resident_id', 'Blotter & Complaints'],
        ['complaint_cases', 'respondent_resident_id', 'Blotter & Complaints'],
        ['case_persons', 'resident_id', 'Blotter & Complaints'],
        ['case_hearing_participants', 'resident_id', 'Blotter & Complaints'],
        ['inventory_borrow_slips', 'resident_id', 'Inventory (borrowed items)'],
        ['households', 'household_head_resident_id', 'Household Head of a household'],
        ['users', 'resident_id', 'a login account'],
        ['health_records', 'resident_id', 'other records'],
        ['health_immunizations', 'resident_id', 'other records'],
        ['health_nutrition', 'resident_id', 'other records'],
        ['health_pregnancies', 'resident_id', 'other records'],
        ['health_chronic_cases', 'resident_id', 'other records'],
    ];
    $existing = $connection->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN);
    $found = [];
    foreach ($checks as [$table, $column, $label]) {
        if (isset($found[$label]) || !in_array($column, $existing[$table] ?? [], true)) continue;
        // Table and column names come from the fixed list above, never from input.
        $statement = $connection->prepare("SELECT 1 FROM `$table` WHERE `$column` = :id LIMIT 1");
        $statement->execute(['id' => $id]);
        if ($statement->fetchColumn()) $found[$label] = true;
    }
    return array_keys($found);
}

// "Documents, Relief & Assistance and a login account".
function residents_join_labels(array $labels): string
{
    if (count($labels) < 2) return implode('', $labels);
    $last = array_pop($labels);
    return implode(', ', $labels) . ' and ' . $last;
}

// Statuses whose linked login account is suspended (they no longer live in the barangay or are not current residents).
function residents_no_login_statuses(): array
{
    return ['moved', 'deceased', 'inactive'];
}

function residents_sex_labels(): array
{
    return ['male' => 'Male', 'female' => 'Female', 'other' => 'Other'];
}

function residents_civil_status_labels(): array
{
    return ['single' => 'Single', 'married' => 'Married', 'widowed' => 'Widowed', 'separated' => 'Separated', 'other' => 'Other'];
}

function residents_relationships(): array
{
    return ['Spouse', 'Son', 'Daughter', 'Father', 'Mother', 'Brother', 'Sister', 'Grandchild', 'Grandparent', 'Other relative', 'Non-relative'];
}

// Relationship choices that match the member's sex (Husband / Son / Father … for male, Wife / Daughter / Mother … for
// female); anyone else gets the neutral list above (Spouse, Grandchild, …).
function residents_relationship_options(?string $sex): array
{
    return match ($sex) {
        'male' => ['Husband', 'Son', 'Father', 'Brother', 'Grandson', 'Grandfather', 'Son-in-law', 'Father-in-law', 'Brother-in-law', 'Nephew', 'Uncle', 'Cousin', 'Other relative', 'Non-relative'],
        'female' => ['Wife', 'Daughter', 'Mother', 'Sister', 'Granddaughter', 'Grandmother', 'Daughter-in-law', 'Mother-in-law', 'Sister-in-law', 'Niece', 'Aunt', 'Cousin', 'Other relative', 'Non-relative'],
        default => residents_relationships(),
    };
}

// Every accepted relationship (the neutral list plus the male and female ones), so older values such as "Spouse" stay valid.
function residents_relationship_valid(string $relationship): bool
{
    return in_array($relationship, array_merge(residents_relationships(), residents_relationship_options('male'), residents_relationship_options('female')), true);
}

// A relationship that only fits the other sex (for example "Wife" for a male resident).
function residents_relationship_conflicts(string $relationship, ?string $sex): bool
{
    if (!in_array($sex, ['male', 'female'], true) || $relationship === '') return false;
    $other = residents_relationship_options($sex === 'male' ? 'female' : 'male');
    return in_array($relationship, $other, true) && !in_array($relationship, residents_relationship_options($sex), true);
}

// The head's spouse: Husband, Wife or the older neutral "Spouse".
function residents_spouse_relationships(): array
{
    return ['Spouse', 'Husband', 'Wife'];
}

// A spouse of the household head must be of the other sex (when both are recorded), and a household has one spouse of
// the head. $head_sex is the head's sex; $other_spouse is the name of another member already recorded as the spouse.
function residents_spouse_rule_error(string $relationship, ?string $sex, ?string $head_sex, ?string $other_spouse, string $name = 'this resident'): ?string
{
    if (!in_array($relationship, residents_spouse_relationships(), true)) return null;
    if (in_array($sex, ['male', 'female'], true) && $sex === $head_sex) return '"' . $relationship . '" cannot be chosen for ' . $name . ': the household head is also ' . $sex . '.';
    if ($other_spouse !== null) return $other_spouse . ' is already recorded as the spouse of the household head, so ' . $name . ' cannot also be "' . $relationship . '".';
    return null;
}

// The same check against a stored household: its head's sex and any other current member recorded as the spouse.
function residents_household_spouse_error(PDO $connection, int $household_id, ?int $resident_id, string $relationship, ?string $sex, string $name = 'this resident'): ?string
{
    if (!in_array($relationship, residents_spouse_relationships(), true)) return null;
    $head = $connection->prepare('SELECT h.household_head_resident_id, r.sex FROM households h LEFT JOIN residents r ON r.id = h.household_head_resident_id WHERE h.id = :id');
    $head->execute(['id' => $household_id]);
    $row = $head->fetch() ?: [];
    $head_id = isset($row['household_head_resident_id']) ? (int) $row['household_head_resident_id'] : 0;
    if ($head_id === 0 || $head_id === $resident_id) return null;
    $spouse = $connection->prepare('SELECT r.first_name, r.middle_name, r.last_name, r.suffix FROM resident_households rh INNER JOIN residents r ON r.id = rh.resident_id WHERE rh.household_id = :household AND rh.is_primary = 1 AND rh.left_at IS NULL AND rh.resident_id <> :resident AND rh.resident_id <> :head AND rh.relationship_to_head IN (:spouse, :husband, :wife) LIMIT 1');
    $spouse->execute(['household' => $household_id, 'resident' => $resident_id ?? 0, 'head' => $head_id, 'spouse' => 'Spouse', 'husband' => 'Husband', 'wife' => 'Wife']);
    $other = $spouse->fetch();
    return residents_spouse_rule_error($relationship, $sex, $row['sex'] ?? null, $other ? residents_full_name($other) : null, $name);
}

function residents_collapse(?string $value): string
{
    return trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
}

function residents_normalize_name(?string $value): string
{
    return mb_strtolower(residents_collapse($value), 'UTF-8');
}

function residents_full_name(array $resident): string
{
    return residents_collapse(implode(' ', [$resident['first_name'] ?? '', $resident['middle_name'] ?? '', $resident['last_name'] ?? '', $resident['suffix'] ?? '']));
}

function residents_age(?string $birth_date): ?int
{
    return demographic_age($birth_date);
}

function residents_format_date(?string $value): string
{
    if (!$value) return '';
    $date = date_create($value);
    return $date ? $date->format('M j, Y') : $value;
}

function residents_valid_date(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return null;
    return $date;
}

// ── Health Worker Purok assignment (table health_worker_puroks, migration 20261016_health_worker_portal) ──
// The Puroks assigned to a Health Worker account (empty: none assigned).
function health_worker_puroks(PDO $connection, int $user_id): array
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'health_worker_puroks'")->fetchColumn() === 1;
    if (!$ready) return [];
    $statement = $connection->prepare('SELECT purok FROM health_worker_puroks WHERE user_id = :id ORDER BY purok');
    $statement->execute(['id' => $user_id]);
    return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

// The Puroks the signed-in user is limited to: a Health Worker with assigned Puroks sees only health records (Health
// list, history, reports, resident picker) of residents in those Puroks. Residents and Households pages also apply it
// as a safeguard, although Health Workers no longer open them. Null means no limit (every other role, or a Health
// Worker with none assigned).
function residents_purok_scope(PDO $connection): ?array
{
    $user = current_user();
    if (($user['role'] ?? '') !== 'health_worker') return null;
    $puroks = health_worker_puroks($connection, (int) $user['id']);
    return $puroks === [] ? null : $puroks;
}

// SQL condition and parameters for that limit on a residents column (e.g. 'purok' or 'r.purok'); ['1 = 1', []] when none.
function residents_purok_scope_sql(PDO $connection, string $column, string $prefix = 'scope'): array
{
    $scope = residents_purok_scope($connection);
    if ($scope === null) return ['1 = 1', []];
    $names = [];
    $params = [];
    foreach (array_values($scope) as $index => $purok) { $names[] = ':' . $prefix . $index; $params[$prefix . $index] = $purok; }
    return ["$column IN (" . implode(', ', $names) . ')', $params];
}

function residents_in_scope(PDO $connection, ?string $purok): bool
{
    $scope = residents_purok_scope($connection);
    return $scope === null || in_array((string) $purok, $scope, true);
}

// Oldest realistic age for a resident. A birthdate that makes someone older is almost always a typing error in the year.
const RESIDENTS_MAX_AGE = 120;

// The earliest birthdate accepted today: someone born on it turns RESIDENTS_MAX_AGE + 1 tomorrow, so is still
// RESIDENTS_MAX_AGE today (the date field's min and the "Check birthdate" filter use it).
function residents_oldest_birth_date(): DateTimeImmutable
{
    return (new DateTimeImmutable('today'))->modify('-' . (RESIDENTS_MAX_AGE + 1) . ' years')->modify('+1 day');
}

// True when a recorded birthdate makes the resident older than RESIDENTS_MAX_AGE (shown as "Check birthdate").
function residents_birth_date_suspect(?string $birth_date): bool
{
    $age = residents_age($birth_date);
    return $age !== null && $age > RESIDENTS_MAX_AGE;
}

// $existing is the stored record when editing: birthdate and sex stay optional for legacy profiles that never had them, but cannot be cleared once recorded.
function residents_validate(array $input, ?array $existing = null): array
{
    $values = [];
    foreach (['first_name', 'middle_name', 'last_name', 'suffix', 'contact_number', 'purok'] as $field) {
        $values[$field] = residents_collapse($input[$field] ?? '');
    }
    $values['address'] = trim((string) ($input['address'] ?? ''));
    $values['birth_date'] = trim((string) ($input['birth_date'] ?? ''));
    $values['sex'] = (string) ($input['sex'] ?? '');
    $values['civil_status'] = (string) ($input['civil_status'] ?? '');
    $errors = [];

    $name_pattern = "/^\p{L}[\p{L}\p{M}\s.'\-]*$/u";
    foreach (['first_name' => 'First name', 'last_name' => 'Last name'] as $field => $label) {
        if ($values[$field] === '') $errors[$field] = "$label is required.";
        elseif (mb_strlen($values[$field]) > 80) $errors[$field] = "$label must not exceed 80 characters.";
        elseif (!preg_match($name_pattern, $values[$field])) $errors[$field] = "$label may contain only letters, spaces, periods, apostrophes and hyphens.";
    }
    if ($values['middle_name'] !== '' && (mb_strlen($values['middle_name']) > 80 || !preg_match($name_pattern, $values['middle_name']))) $errors['middle_name'] = 'Enter a valid middle name of up to 80 characters.';
    if ($values['suffix'] !== '' && (mb_strlen($values['suffix']) > 20 || !preg_match('/^[\p{L}0-9.\s]+$/u', $values['suffix']))) $errors['suffix'] = 'Enter a valid suffix of up to 20 characters, such as Jr. or III.';

    $birth_required = $existing === null || !empty($existing['birth_date']);
    if ($values['birth_date'] === '') {
        if ($birth_required) $errors['birth_date'] = 'Birthdate is required.';
    } else {
        $birth = residents_valid_date($values['birth_date']);
        // At most RESIDENTS_MAX_AGE years old. An older birthdate already on the profile may be kept unchanged (so the rest
        // of the profile can still be edited); the list flags it under "Check birthdate".
        $unchanged = $existing !== null && (string) ($existing['birth_date'] ?? '') === $values['birth_date'];
        if ($birth === null) $errors['birth_date'] = 'Enter a valid birthdate.';
        elseif ($birth > new DateTimeImmutable('today')) $errors['birth_date'] = 'Birthdate cannot be in the future.';
        elseif (!$unchanged && residents_birth_date_suspect($values['birth_date'])) $errors['birth_date'] = 'This birthdate makes the resident older than ' . RESIDENTS_MAX_AGE . ' years. Check the year (for example 1998, not 1898).';
    }

    $sex_required = $existing === null || !empty($existing['sex']);
    if ($values['sex'] === '') {
        if ($sex_required) $errors['sex'] = 'Sex is required.';
    } elseif (!array_key_exists($values['sex'], residents_sex_labels())) {
        $errors['sex'] = 'Select a valid sex.';
    }
    if ($values['civil_status'] !== '' && !array_key_exists($values['civil_status'], residents_civil_status_labels())) $errors['civil_status'] = 'Select a valid civil status.';

    // Mobile number: exactly 11 digits starting with 09, numbers only (the form that SMS texts use). Optional.
    if ($values['contact_number'] !== '' && !preg_match('/^09\d{9}$/', $values['contact_number'])) {
        $errors['contact_number'] = 'Enter an 11-digit mobile number starting with 09, numbers only (for example 09171234567).';
    }
    if (($purok_error = residents_purok_error($values['purok'], $existing['purok'] ?? null)) !== null) $errors['purok'] = $purok_error;
    // Address is optional (every resident lives in the barangay): left blank, it becomes "Purok 2, San Jose, Quirino,
    // Isabela" from the Purok, so documents still print a full address.
    if ($values['address'] === '') {
        if ($purok_error === null && $values['purok'] !== '') $values['address'] = residents_default_address($values['purok']);
    } elseif (mb_strlen($values['address']) > 500) $errors['address'] = 'Address must not exceed 500 characters.';

    foreach (['middle_name', 'suffix', 'birth_date', 'sex', 'civil_status', 'contact_number'] as $nullable) {
        if ($values[$nullable] === '') $values[$nullable] = null;
    }
    return ['values' => $values, 'errors' => $errors];
}

// ── Years of residency (residents.residency_start_year, added by the review migration 20260926_resident_years_of_residency) ──
// Staff enter the number of years; the starting year is stored so the count stays correct as time passes. Until the
// migration is applied the column is absent and every caller behaves exactly as before.
function residents_residency_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $check = $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'residents' AND COLUMN_NAME = 'residency_start_year'");
        $ready = (int) $check->fetchColumn() === 1;
    }
    return $ready;
}

function residents_years_of_residency(mixed $start_year): ?int
{
    if ($start_year === null || $start_year === '') return null;
    return max(0, (int) date('Y') - (int) $start_year);
}

// Validates the optional "Years of residency" input (whole years, 0–120, not more than the resident's age when the
// birthdate is known). Returns the value to show again, the starting year to store (null when left blank) and any error.
function residents_validate_residency(array $input, ?string $birth_date): array
{
    $raw = trim((string) ($input['years_of_residency'] ?? ''));
    if ($raw === '') return ['input' => '', 'start_year' => null, 'error' => null];
    if (!preg_match('/^\d{1,3}$/', $raw) || (int) $raw > 120) return ['input' => $raw, 'start_year' => null, 'error' => 'Enter the number of years as a whole number from 0 to 120.'];
    $years = (int) $raw;
    $age = residents_age($birth_date);
    if ($age !== null && $years > $age) return ['input' => $raw, 'start_year' => null, 'error' => 'Years of residency cannot be more than the resident’s age (' . $age . ').'];
    return ['input' => (string) $years, 'start_year' => (int) date('Y') - $years, 'error' => null];
}

// ── PWD and Solo Parent (residents.is_pwd / is_solo_parent, review migration 20261007_resident_pwd_solo_parent) ──
// Checkboxes on the resident profile. Until the migration is applied the columns are absent and every caller behaves
// exactly as before (nothing is shown, counted or saved).
function residents_sector_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $check = $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'residents' AND COLUMN_NAME IN ('is_pwd', 'is_solo_parent')");
        $ready = (int) $check->fetchColumn() === 2;
    }
    return $ready;
}

function residents_sector_labels(): array
{
    return ['is_pwd' => 'PWD', 'is_solo_parent' => 'Solo Parent'];
}

// The checkbox values from a submitted form (1 when ticked, otherwise 0).
function residents_sector_input(array $input): array
{
    $values = [];
    foreach (array_keys(residents_sector_labels()) as $field) $values[$field] = (string) ($input[$field] ?? '') === '1' ? 1 : 0;
    return $values;
}

// The Sector choice is required: "None" (sector_none=1), or one or more sectors (PWD, Solo Parent and any added sector;
// $custom_count = how many added sectors are ticked) — never None together with a sector.
function residents_sector_error(array $input, array $sector, int $custom_count = 0): ?string
{
    $none = (string) ($input['sector_none'] ?? '') === '1';
    $ticked = array_sum($sector) + $custom_count;
    if ($none && $ticked > 0) return 'Select None only when the resident belongs to no sector.';
    if (!$none && $ticked === 0) return 'Select None, or tick the sectors the resident belongs to.';
    return null;
}

// "PWD" / "Solo Parent" tags for a resident row (empty when none applies or the columns are absent).
function residents_sector_tags(array $resident): string
{
    $html = '';
    foreach (residents_sector_labels() as $field => $label) if ((int) ($resident[$field] ?? 0) === 1) $html .= ' <span class="resident-tag resident-tag-' . e(str_replace('is_', '', $field)) . '">' . e($label) . '</span>';
    // Added sectors: 'custom_sectors' (names joined with "|") when the query selected them.
    foreach (array_filter(explode('|', (string) ($resident['custom_sectors'] ?? ''))) as $name) $html .= ' <span class="resident-tag">' . e($name) . '</span>';
    return $html;
}

function residents_find(PDO $connection, int $id, bool $lock = false): ?array
{
    $residency = residents_residency_ready($connection) ? ' residency_start_year,' : '';
    $residency .= residents_sector_ready($connection) ? ' is_pwd, is_solo_parent,' : '';
    $residency .= residents_archive_ready($connection) ? ' archived_at, archived_by, archive_reason,' : '';
    $statement = $connection->prepare('SELECT id, user_id, first_name, middle_name, last_name, suffix, birth_date, sex, civil_status, contact_number, address, purok,' . $residency . ' status, created_at, updated_at FROM residents WHERE id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row ?: null;
}

// Exact: same normalized first and last name and the same birthdate, with middle name and suffix agreeing whenever both are recorded.
// Possible: same normalized first and last name with a different or missing birthdate, or same last name and birthdate with a different first name.
// Every status is checked, so a moved or deceased profile still blocks a duplicate.
function residents_duplicates(PDO $connection, array $values, ?int $exclude_id = null): array
{
    $statement = $connection->prepare("SELECT id, first_name, middle_name, last_name, suffix, birth_date, purok, status FROM residents WHERE LOWER(TRIM(REGEXP_REPLACE(last_name, '[[:space:]]+', ' '))) = :last_name" . ($exclude_id !== null ? ' AND id <> :exclude_id' : '') . ' ORDER BY id');
    $params = ['last_name' => residents_normalize_name($values['last_name'])];
    if ($exclude_id !== null) $params['exclude_id'] = $exclude_id;
    $statement->execute($params);
    $first = residents_normalize_name($values['first_name']);
    $middle = residents_normalize_name($values['middle_name'] ?? '');
    $suffix = residents_normalize_name(str_replace('.', '', (string) ($values['suffix'] ?? '')));
    $birth = $values['birth_date'] ?? null;
    $matches = ['exact' => [], 'possible' => []];
    foreach ($statement->fetchAll() as $row) {
        $same_first = residents_normalize_name($row['first_name']) === $first;
        $same_birth = $birth !== null && $row['birth_date'] !== null && $row['birth_date'] === $birth;
        $row_middle = residents_normalize_name($row['middle_name']);
        $row_suffix = residents_normalize_name(str_replace('.', '', (string) $row['suffix']));
        $middle_agrees = $middle === '' || $row_middle === '' || $middle === $row_middle;
        $suffix_agrees = $suffix === '' || $row_suffix === '' || $suffix === $row_suffix;
        $summary = ['id' => (int) $row['id'], 'name' => residents_full_name($row), 'birth_date' => $row['birth_date'], 'purok' => $row['purok'], 'status' => $row['status']];
        if ($same_first && $same_birth && $middle_agrees && $suffix_agrees) $matches['exact'][] = $summary;
        elseif ($same_first || $same_birth) $matches['possible'][] = $summary;
    }
    return $matches;
}

function residents_duplicate_ids(array $matches): array
{
    $ids = array_merge(array_column($matches['exact'], 'id'), array_column($matches['possible'], 'id'));
    sort($ids);
    return $ids;
}

// Server-side duplicate gate. An override is accepted only when the reviewer confirmed, gave a reason, named one of the listed matches,
// and the matches reviewed on screen still cover every match found now (a newly appearing match forces a fresh review).
function residents_duplicate_review(array $matches, array $input): array
{
    $ids = residents_duplicate_ids($matches);
    if ($ids === []) return ['blocked' => false, 'override' => null, 'errors' => []];
    $reviewed = array_values(array_filter(array_map('intval', explode(',', (string) ($input['reviewed_match_ids'] ?? ''))), static fn (int $id): bool => $id > 0));
    sort($reviewed);
    if (($input['duplicate_override'] ?? '') !== '1' || $reviewed === [] || array_diff($ids, $reviewed) !== []) return ['blocked' => true, 'override' => null, 'errors' => []];
    $errors = [];
    $reason = trim((string) ($input['override_reason'] ?? ''));
    $reference = filter_var($input['override_resident_id'] ?? null, FILTER_VALIDATE_INT);
    if (mb_strlen($reason) < 15 || mb_strlen($reason) > 500) $errors['override_reason'] = 'Explain how identity was verified (15 to 500 characters).';
    if (!$reference || !in_array($reference, $ids, true)) $errors['override_resident_id'] = 'Select the existing resident record you reviewed.';
    if ($errors !== []) return ['blocked' => true, 'override' => null, 'errors' => $errors];
    return ['blocked' => false, 'override' => ['reason' => $reason, 'reviewed_resident_id' => $reference, 'matched_resident_ids' => $ids, 'exact_match_ids' => array_column($matches['exact'], 'id')], 'errors' => []];
}

// ── Puroks and Sectors (tables puroks, resident_sectors, resident_sector_members; migration
// 20261207_resident_puroks_sectors). Until it is imported, Purok 1–4 and PWD / Solo Parent are used as before. ──
function residents_groups_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('puroks', 'resident_sectors', 'resident_sector_members')")->fetchColumn() === 3;
    return $ready;
}

// Every Purok row (archived ones too), in display order; read once per request.
function residents_purok_rows(): array
{
    static $rows = null;
    if ($rows !== null) return $rows;
    $connection = db();
    if (!residents_groups_ready($connection)) {
        $rows = [];
        foreach (['1', '2', '3', '4'] as $index => $code) $rows[] = ['id' => null, 'code' => $code, 'name' => 'Purok ' . $code, 'sort_order' => $index + 1, 'archived_at' => null];
        return $rows;
    }
    return $rows = $connection->query('SELECT id, code, name, sort_order, archived_at FROM puroks ORDER BY sort_order, CAST(code AS UNSIGNED), name')->fetchAll();
}

// The Puroks offered everywhere (Residents, Households, Health, Disaster, Documents, Assistance, Announcements,
// Registration): code => name, archived ones left out. The code is what is stored on records ('1' = Purok 1).
function residents_purok_options(): array
{
    $options = [];
    foreach (residents_purok_rows() as $row) if ($row['archived_at'] === null) $options[(string) $row['code']] = $row['name'];
    return $options;
}

// The name of a stored Purok code (archived Puroks keep their name); older free-text values are shown as recorded.
// The address used when none is typed: "Purok 2, San Jose, Quirino, Isabela".
function residents_default_address(string $purok): string
{
    require_once __DIR__ . '/../config/site.php';
    return residents_purok_label($purok) . ', ' . preg_replace('/^Barangay\s+/i', '', BARANGAY_NAME) . ', ' . BARANGAY_LOCATION;
}

function residents_purok_label(?string $purok): string
{
    $purok = (string) $purok;
    foreach (residents_purok_rows() as $row) if ((string) $row['code'] === $purok) return $row['name'];
    return $purok;
}

// A Purok must be one in the list, except that an edit may keep the value already on the record (an archived Purok or
// an older free-text value).
function residents_purok_error(string $purok, ?string $current = null, string $label = 'Purok'): ?string
{
    if ($purok === '') return "$label is required.";
    if (array_key_exists($purok, residents_purok_options()) || ($current !== null && $current !== '' && $purok === $current)) return null;
    return 'Select a Purok from the list.';
}

// Select options: the Puroks in use plus, when editing, the record's current value so it is not silently replaced.
function residents_purok_select_options(?string $current = null): array
{
    $options = residents_purok_options();
    if ($current !== null && $current !== '' && !array_key_exists($current, $options)) {
        $label = residents_purok_label($current);
        $options[$current] = $label . ($label === $current ? ' (current, not in the Purok list)' : ' (archived)');
    }
    return $options;
}

// Sectors added by the office (not PWD / Solo Parent, which are columns on residents). Archived ones only on request.
function residents_custom_sectors(PDO $connection, bool $with_archived = false): array
{
    if (!residents_groups_ready($connection)) return [];
    return $connection->query('SELECT id, name, archived_at FROM resident_sectors WHERE is_builtin = 0' . ($with_archived ? '' : ' AND archived_at IS NULL') . ' ORDER BY sort_order, name')->fetchAll();
}

// The added sectors a resident belongs to: id => name.
function residents_resident_custom_sectors(PDO $connection, int $resident_id): array
{
    if (!residents_groups_ready($connection)) return [];
    $statement = $connection->prepare('SELECT s.id, s.name FROM resident_sector_members m INNER JOIN resident_sectors s ON s.id = m.sector_id WHERE m.resident_id = :id ORDER BY s.sort_order, s.name');
    $statement->execute(['id' => $resident_id]);
    return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
}

// Ticked added sectors from a submitted form: ids of active sectors, plus archived ones the resident already has.
function residents_custom_sector_input(PDO $connection, array $input, array $current_ids = []): array
{
    $allowed = array_map(static fn (array $row): int => (int) $row['id'], residents_custom_sectors($connection));
    $ids = array_map('intval', is_array($input['sector_ids'] ?? null) ? $input['sector_ids'] : []);
    $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => in_array($id, $allowed, true) || in_array($id, $current_ids, true))));
    sort($ids);
    return $ids;
}

// Replaces the resident's added-sector memberships with $ids (link rows only). Returns true when they changed.
function residents_save_custom_sectors(PDO $connection, int $resident_id, array $ids): bool
{
    if (!residents_groups_ready($connection)) return false;
    $current = array_map('intval', array_keys(residents_resident_custom_sectors($connection, $resident_id)));
    sort($current);
    sort($ids);
    if ($current === $ids) return false;
    $connection->prepare('DELETE FROM resident_sector_members WHERE resident_id = :id')->execute(['id' => $resident_id]);
    $insert = $connection->prepare('INSERT INTO resident_sector_members (resident_id, sector_id) VALUES (:resident, :sector)');
    foreach ($ids as $sector_id) $insert->execute(['resident' => $resident_id, 'sector' => $sector_id]);
    return true;
}

// Age groups (completed years, as residents_age() computes them). Brackets match the dashboard's age statistics, with infants listed separately.
function residents_age_groups(): array
{
    return [
        'infant' => ['label' => 'Infants', 'range' => 'Under 1 year', 'min' => 0, 'max' => 0],
        'child' => ['label' => 'Children', 'range' => '1–12 years', 'min' => 1, 'max' => 12],
        'teen' => ['label' => 'Teenagers', 'range' => '13–17 years', 'min' => 13, 'max' => 17],
        'adult' => ['label' => 'Adults', 'range' => '18–59 years', 'min' => 18, 'max' => 59],
        'senior' => ['label' => 'Senior Citizens', 'range' => '60 years and above', 'min' => 60, 'max' => null],
    ];
}

// SQL condition on residents.birth_date for an age group key or 'unknown' (no valid birthdate). Dates are computed here from
// today's date, so the database and residents_age() always agree; they are generated values, quoted for the query.
function residents_age_group_condition(PDO $connection, string $group): ?string
{
    $today = new DateTimeImmutable('today');
    if ($group === 'unknown') return 'birth_date IS NULL OR birth_date > ' . $connection->quote($today->format('Y-m-d'));
    // "Check birthdate": older than RESIDENTS_MAX_AGE (still counted with the Senior Citizens; listed to be corrected).
    if ($group === 'check') return 'birth_date IS NOT NULL AND birth_date < ' . $connection->quote(residents_oldest_birth_date()->format('Y-m-d'));
    $definition = residents_age_groups()[$group] ?? null;
    if ($definition === null) return null;
    // Age >= min  <=>  born on or before today minus min years; age <= max  <=>  born after today minus (max + 1) years.
    $condition = 'birth_date <= ' . $connection->quote($today->modify('-' . $definition['min'] . ' years')->format('Y-m-d'));
    if ($definition['max'] !== null) $condition .= ' AND birth_date > ' . $connection->quote($today->modify('-' . ($definition['max'] + 1) . ' years')->format('Y-m-d'));
    return $condition;
}

// Resident counts per age group, plus 'unknown'. $where_sql (" WHERE ...") and $params optionally narrow the residents counted.
function residents_age_group_counts(PDO $connection, string $where_sql = '', array $params = []): array
{
    $cases = [];
    foreach (array_merge(['unknown'], array_keys(residents_age_groups())) as $group) $cases[] = 'WHEN ' . residents_age_group_condition($connection, $group) . ' THEN ' . $connection->quote($group);
    $statement = $connection->prepare('SELECT CASE ' . implode(' ', $cases) . ' END AS age_group, COUNT(*) FROM residents' . $where_sql . ' GROUP BY age_group');
    $statement->execute($params);
    return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
}

function residents_puroks(PDO $connection): array
{
    return $connection->query("SELECT purok FROM residents WHERE purok <> '' UNION SELECT purok FROM households WHERE purok <> '' ORDER BY purok")->fetchAll(PDO::FETCH_COLUMN);
}

// Household lifecycle columns (migration 20261208_households_lifecycle_profile): households.closed_at (Close Household)
// and resident_households.left_reason. Before it is imported households cannot be closed and no reason is kept.
function residents_household_lifecycle_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'households' AND COLUMN_NAME IN ('closed_at', 'closed_by', 'closed_reason')) OR (TABLE_NAME = 'resident_households' AND COLUMN_NAME = 'left_reason'))")->fetchColumn() === 4;
    return $ready;
}

// Open households offered when assigning or transferring a resident (closed households take no new members).
function residents_household_options(PDO $connection): array
{
    $open = residents_household_lifecycle_ready($connection) ? ' WHERE h.closed_at IS NULL' : '';
    return $connection->query('SELECT h.id, h.household_no, h.address, h.purok, h.household_head_resident_id, hr.first_name, hr.middle_name, hr.last_name, hr.suffix FROM households h LEFT JOIN residents hr ON hr.id = h.household_head_resident_id' . $open . ' ORDER BY h.household_no')->fetchAll();
}

function residents_household_label(array $household): string
{
    $head = $household['household_head_resident_id'] ? residents_full_name($household) : 'No designated head';
    return $household['household_no'] . ' — ' . $head . ' — ' . residents_collapse($household['address']) . ' (' . residents_purok_label($household['purok']) . ')';
}

// Household section input shared by registration and the Manage Household page. $allow_later is false where an assignment is mandatory.
// $sex and $resident_id (when known) let the relationship be checked against the resident's sex and the chosen household.
function residents_validate_household(PDO $connection, array $input, bool $allow_later = true, ?string $sex = null, ?int $resident_id = null): array
{
    $mode = (string) ($input['household_mode'] ?? ($allow_later ? 'later' : ''));
    $allowed = $allow_later ? ['existing', 'new', 'later'] : ['existing', 'new'];
    $result = ['mode' => $mode, 'household_id' => null, 'relationship' => null, 'new' => ['household_no' => '', 'address' => '', 'purok' => ''], 'make_head' => (string) ($input['new_household_head'] ?? '') === '1'];
    $errors = [];
    if (!in_array($mode, $allowed, true)) return ['values' => $result, 'errors' => ['household_mode' => 'Select a household option.']];
    if ($mode === 'later') return ['values' => $result, 'errors' => []];

    $relationship = residents_collapse($input['relationship_to_head'] ?? '');
    if ($relationship !== '' && !residents_relationship_valid($relationship)) $errors['relationship_to_head'] = 'Select a valid relationship.';
    elseif (residents_relationship_conflicts($relationship, $sex)) $errors['relationship_to_head'] = '"' . $relationship . '" does not match the sex of this resident. Choose another relationship.';
    $result['relationship'] = $relationship === '' ? null : $relationship;

    if ($mode === 'existing') {
        $household_id = filter_var($input['household_id'] ?? null, FILTER_VALIDATE_INT);
        $statement = $connection->prepare('SELECT id' . (residents_household_lifecycle_ready($connection) ? ', closed_at' : ', NULL AS closed_at') . ' FROM households WHERE id = :id');
        $statement->execute(['id' => $household_id ?: 0]);
        $found = $statement->fetch();
        if (!$household_id || !$found) $errors['household_id'] = 'Select an existing household.';
        elseif ($found['closed_at'] !== null) $errors['household_id'] = 'That household is closed. Reopen it first, or choose another household.';
        elseif (!isset($errors['relationship_to_head']) && ($spouse_error = residents_household_spouse_error($connection, (int) $household_id, $resident_id, $relationship, $sex)) !== null) $errors['relationship_to_head'] = $spouse_error;
        $result['household_id'] = $household_id ?: null;
    } else {
        $new = ['household_no' => residents_collapse($input['new_household_no'] ?? ''), 'address' => trim((string) ($input['new_household_address'] ?? '')), 'purok' => residents_collapse($input['new_household_purok'] ?? '')];
        if ($new['household_no'] === '' || mb_strlen($new['household_no']) > 50 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9\-\/ ]*$/', $new['household_no'])) $errors['new_household_no'] = 'Enter a household number of up to 50 letters, digits, hyphens or slashes.';
        else {
            $statement = $connection->prepare('SELECT id FROM households WHERE household_no = :household_no');
            $statement->execute(['household_no' => $new['household_no']]);
            if ($statement->fetchColumn()) $errors['new_household_no'] = 'This household number is already registered.';
        }
        if ($new['address'] === '' || mb_strlen($new['address']) > 500) $errors['new_household_address'] = 'Household address is required (up to 500 characters).';
        if (($purok_error = residents_purok_error($new['purok'], null, 'Household Purok')) !== null) $errors['new_household_purok'] = $purok_error;
        $result['new'] = $new;
    }
    return ['values' => $result, 'errors' => $errors];
}

function residents_current_membership(PDO $connection, int $resident_id, bool $lock = false): ?array
{
    $statement = $connection->prepare('SELECT rh.resident_id, rh.household_id, rh.relationship_to_head, rh.joined_at, h.household_no, h.address, h.purok, h.household_head_resident_id, hr.first_name, hr.middle_name, hr.last_name, hr.suffix FROM resident_households rh INNER JOIN households h ON h.id = rh.household_id LEFT JOIN residents hr ON hr.id = h.household_head_resident_id WHERE rh.resident_id = :resident_id AND rh.is_primary = 1 AND rh.left_at IS NULL LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['resident_id' => $resident_id]);
    $row = $statement->fetch();
    return $row ?: null;
}

function residents_membership_history(PDO $connection, int $resident_id): array
{
    $statement = $connection->prepare('SELECT rh.household_id, rh.relationship_to_head, rh.is_primary, rh.joined_at, rh.left_at' . (residents_household_lifecycle_ready($connection) ? ', rh.left_reason' : ', NULL AS left_reason') . ', h.household_no FROM resident_households rh INNER JOIN households h ON h.id = rh.household_id WHERE rh.resident_id = :resident_id AND NOT (rh.is_primary = 1 AND rh.left_at IS NULL) ORDER BY rh.joined_at DESC, rh.created_at DESC');
    $statement->execute(['resident_id' => $resident_id]);
    return $statement->fetchAll();
}

// Current, Active primary members: the only residents eligible to be designated Household Head.
function residents_household_members(PDO $connection, int $household_id): array
{
    $statement = $connection->prepare("SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.birth_date, r.sex, r.status, rh.relationship_to_head, rh.joined_at FROM resident_households rh INNER JOIN residents r ON r.id = rh.resident_id WHERE rh.household_id = :household_id AND rh.is_primary = 1 AND rh.left_at IS NULL ORDER BY r.last_name, r.first_name, r.id");
    $statement->execute(['household_id' => $household_id]);
    return $statement->fetchAll();
}

function residents_is_current_active_member(PDO $connection, int $household_id, int $resident_id): bool
{
    $statement = $connection->prepare("SELECT 1 FROM resident_households rh INNER JOIN residents r ON r.id = rh.resident_id WHERE rh.household_id = :household_id AND rh.resident_id = :resident_id AND rh.is_primary = 1 AND rh.left_at IS NULL AND r.status = 'active'");
    $statement->execute(['household_id' => $household_id, 'resident_id' => $resident_id]);
    return (bool) $statement->fetchColumn();
}

// Creates the household when requested, then opens the resident's current primary membership. Must run inside the caller's transaction.
// resident_households has a (resident_id, household_id) primary key, so rejoining a household the resident previously left would overwrite
// that history row; this is refused instead.
function residents_open_membership(PDO $connection, int $resident_id, array $household): int
{
    if ($household['mode'] === 'new') {
        $insert = $connection->prepare('INSERT INTO households (household_no, address, purok) VALUES (:household_no, :address, :purok)');
        $insert->execute($household['new']);
        $household_id = (int) $connection->lastInsertId();
        residents_audit($connection, 'household', $household_id, 'household_created', ['household_no' => $household['new']['household_no'], 'first_member_resident_id' => $resident_id]);
    } else {
        $household_id = (int) $household['household_id'];
        $lock = $connection->prepare('SELECT id' . (residents_household_lifecycle_ready($connection) ? ', closed_at' : ', NULL AS closed_at') . ' FROM households WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $household_id]);
        $found = $lock->fetch();
        if (!$found) throw new RuntimeException('The selected household no longer exists.');
        if ($found['closed_at'] !== null) throw new RuntimeException('The selected household is closed. Reopen it first, or choose another household.');
    }
    $previous = $connection->prepare('SELECT 1 FROM resident_households WHERE resident_id = :resident_id AND household_id = :household_id');
    $previous->execute(['resident_id' => $resident_id, 'household_id' => $household_id]);
    if ($previous->fetchColumn()) throw new RuntimeException('This resident already has a membership record for that household. Rejoining a previous household is not supported without overwriting its history.');
    $membership = $connection->prepare('INSERT INTO resident_households (resident_id, household_id, relationship_to_head, is_primary, joined_at) VALUES (:resident_id, :household_id, :relationship, 1, :joined_at)');
    $membership->execute(['resident_id' => $resident_id, 'household_id' => $household_id, 'relationship' => $household['relationship'], 'joined_at' => date('Y-m-d')]);
    // A new household created for this resident (a married child moving out, someone living alone): they become its
    // head when "Make this resident the head" is ticked.
    if ($household['mode'] === 'new' && !empty($household['make_head'])) {
        $connection->prepare('UPDATE households SET household_head_resident_id = :head WHERE id = :id')->execute(['head' => $resident_id, 'id' => $household_id]);
        residents_audit($connection, 'household', $household_id, 'household_head_changed', ['previous_head_resident_id' => null, 'new_head_resident_id' => $resident_id, 'reason' => 'Head of the new household']);
    }
    return $household_id;
}

// Closes the current primary membership (history is kept, with $reason such as "Moved to P1-0002" once the lifecycle
// migration is imported) and clears any Household Head designation held by the resident.
function residents_close_membership(PDO $connection, int $resident_id, string $left_at, ?string $reason = null): array
{
    $membership = residents_current_membership($connection, $resident_id, true);
    $closed = null;
    if ($membership !== null) {
        if ($membership['joined_at'] !== null && $left_at < $membership['joined_at']) throw new RuntimeException('The effective date cannot be earlier than the date the resident joined the household (' . residents_format_date($membership['joined_at']) . ').');
        $with_reason = residents_household_lifecycle_ready($connection);
        $close = $connection->prepare('UPDATE resident_households SET left_at = :left_at' . ($with_reason ? ', left_reason = :reason' : '') . ' WHERE resident_id = :resident_id AND household_id = :household_id AND is_primary = 1 AND left_at IS NULL');
        $close->execute(['left_at' => $left_at, 'resident_id' => $resident_id, 'household_id' => $membership['household_id']] + ($with_reason ? ['reason' => $reason === null ? null : mb_substr($reason, 0, 150)] : []));
        $closed = (int) $membership['household_id'];
    }
    $heads = $connection->prepare('SELECT id FROM households WHERE household_head_resident_id = :resident_id FOR UPDATE');
    $heads->execute(['resident_id' => $resident_id]);
    $cleared = array_map('intval', $heads->fetchAll(PDO::FETCH_COLUMN));
    if ($cleared !== []) {
        $clear = $connection->prepare('UPDATE households SET household_head_resident_id = NULL WHERE household_head_resident_id = :resident_id');
        $clear->execute(['resident_id' => $resident_id]);
    }
    return ['closed_household_id' => $closed, 'cleared_head_household_ids' => $cleared];
}

// The open household this resident heads (null when none): a head cannot leave (Moved / Deceased / Inactive, or move
// to another household) while others still live there, until the head role is transferred or the household is closed.
// 'others' = other current members of that household.
function residents_headed_household(PDO $connection, int $resident_id): ?array
{
    $open = residents_household_lifecycle_ready($connection) ? ' AND h.closed_at IS NULL' : '';
    $statement = $connection->prepare('SELECT h.id, h.household_no, (SELECT COUNT(*) FROM resident_households o WHERE o.household_id = h.id AND o.is_primary = 1 AND o.left_at IS NULL AND o.resident_id <> :resident_other) AS others FROM households h WHERE h.household_head_resident_id = :resident' . $open . ' LIMIT 1');
    $statement->execute(['resident' => $resident_id, 'resident_other' => $resident_id]);
    $row = $statement->fetch();
    return $row ?: null;
}

// Refuses (RuntimeException) when the resident heads an open household where others still live: the head role must be
// transferred first (or the household closed when the head is its only member).
function residents_require_not_head_with_members(PDO $connection, int $resident_id): void
{
    $headed = residents_headed_household($connection, $resident_id);
    if ($headed !== null && (int) $headed['others'] > 0) throw new RuntimeException('This resident is the Household Head of ' . $headed['household_no'] . ', where ' . $headed['others'] . ' other member' . ((int) $headed['others'] === 1 ? '' : 's') . ' still live. Transfer the head role to another member first (Households → ' . $headed['household_no'] . ' → Transfer Head Role).');
}

function residents_audit(PDO $connection, string $entity_type, int $id, string $action, array $details = []): void
{
    $statement = $connection->prepare('INSERT INTO audit_logs (user_id, action, entity_type, entity_id, ip_address, user_agent, details) VALUES (:user_id, :action, :type, :id, :ip, :agent, :details)');
    $statement->execute(['user_id' => current_user()['id'], 'action' => $action, 'type' => $entity_type, 'id' => $id, 'ip' => $_SERVER['REMOTE_ADDR'] ?? null, 'agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500), 'details' => $details === [] ? '{}' : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
}

function residents_status_badge(string $status): string
{
    return '<span class="resident-status resident-status-' . e($status) . '">' . e(residents_status_labels()[$status] ?? ucfirst($status)) . '</span>';
}
