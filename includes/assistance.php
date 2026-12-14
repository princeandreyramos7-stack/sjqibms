<?php
declare(strict_types=1);

require_once __DIR__ . '/disaster_recovery.php';   // incidents, evacuations, date / name helpers (also loads inventory.php)

// Relief & Assistance (migrations 20261008_relief_assistance and 20261009_relief_assistance_complete): every relief and
// assistance given by the barangay — disaster relief (linked to a Disaster Management incident) and regular ayuda —
// to ONE resident or ONE household. Each record is either Cash or In-kind (Inventory items).
//   * In-kind items follow the Inventory module's own issue rules (only supplies that can be issued, never more than on
//     hand, the Low Stock rule, an 'issued' movement whose id is kept on the line) in the same transaction.
//   * Cash from the Barangay Fund may be linked to an existing, released Financial Management disbursement (DV). This
//     module never creates financial transactions; the linked cash never exceeds the disbursement amount.
//   * Status: Scheduled (planned; no stock is deducted) → Given (stock deducted) or Void (kept on record with a reason;
//     items of a Given record return to stock). Records are never deleted.
//   * Priority group: PWD and Solo Parent from the resident profile and Senior Citizen (60+, from the birth date; for a
//     household, from its current members), saved as a snapshot when the record is made; no group = All residents.
//   * Payouts (migration 20261210_relief_assistance_payouts): the Scheduled records made at once for a group are one
//     payout (PAY-2026-0001) with its progress, Distribution Sheet, proof files and Close Payout (the records not claimed
//     are voided with the reason). The staff member who released each record is kept (given_by).
// Access: role_can('assistance.manage') records, edits, voids and closes payouts (System Administrator, Secretary,
// Officials, Punong Barangay); role_can('assistance.release') also marks Scheduled assistance as Given and uploads proof
// (the Treasurer, as the officer who releases cash and supplies). Everyone with the menu item can view and print.
// The Treasurer and the Secretary never see Medical or Medicine Assistance, nor records with Medical inventory items
// (health information stays with the Health Workers; same rule as Inventory's inventory_hide_medical(); see
// assistance_hidden_sql()). The Secretary, who records assistance, is not offered Medical or Medical items either.

const ASSISTANCE_MAX_LINES = 30;   // items ticked on one record
// Most names that can be ticked for one payout (Group → Only the names I select).
const ASSISTANCE_MAX_PICK = 2000;
const ASSISTANCE_PURPOSE_MIN = 10;
const ASSISTANCE_FILE_MAX_BYTES = 10 * 1024 * 1024;
const ASSISTANCE_SENIOR_AGE = 60;
// Age at or above which (or with no birth date) a resident is flagged "Check birth date" in the beneficiary lists.
const ASSISTANCE_BIRTH_CHECK_AGE = 120;

function assistance_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $tables = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('assistance_distributions', 'assistance_items', 'inventory_items', 'inventory_movements', 'households', 'drr_records', 'finance_transactions')")->fetchColumn();
        $columns = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assistance_distributions' AND COLUMN_NAME IN ('household_id', 'incident_id', 'status', 'source', 'finance_transaction_id', 'ref_seq')")->fetchColumn();
        $ready = $tables === 7 && $columns === 6 && residents_sector_ready($connection);
    }
    return $ready;
}

function assistance_can_view(): bool
{
    return can_access_navigation('assistance');
}

function assistance_can_manage(): bool
{
    return assistance_can_view() && role_can('assistance.manage');
}

// Marks Scheduled assistance as Given (releases it) and uploads proof: the managers and the Treasurer.
function assistance_can_release(): bool
{
    return assistance_can_view() && role_can('assistance.release');
}

function assistance_require_view(): void
{
    require_auth();
    if (!assistance_can_view()) { http_response_code(403); exit('Access denied.'); }
}

function assistance_require_manage(): void
{
    require_auth();
    if (!assistance_can_manage()) { http_response_code(403); exit('Access denied.'); }
}

function assistance_require_release(): void
{
    require_auth();
    if (!assistance_can_release()) { http_response_code(403); exit('Access denied.'); }
}

// Payouts, Senior Citizen, Released by and proof files (migration 20261210_relief_assistance_payouts).
function assistance_payouts_ready(?PDO $connection = null): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $connection ??= db();
            $tables = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('assistance_payouts', 'assistance_attachments')")->fetchColumn();
            $columns = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assistance_distributions' AND (COLUMN_NAME IN ('payout_id', 'given_by', 'given_at') OR (COLUMN_NAME = 'priority_groups' AND COLUMN_TYPE LIKE '%senior%'))")->fetchColumn();
            $ready = $tables === 2 && $columns === 4;
        } catch (PDOException) {
            $ready = false;
        }
    }
    return $ready;
}

// ── Health information (the Treasurer and the Secretary) ───────────────────────

// The Treasurer and the Secretary never see Medical or Medicine Assistance, nor any record with a Medical inventory
// item (as in Inventory, where both never see the Medical category; see inventory_hide_medical()).
function assistance_hide_health(): bool
{
    return has_role('treasurer', 'secretary');
}

// Extra WHERE condition (" AND ...") on an inventory_items alias that leaves out Medical items for the Treasurer and
// the Secretary; '' for everyone else. Built from constants only (no user input).
function assistance_hidden_items_sql(string $alias = 'i'): string
{
    if (!assistance_hide_health()) return '';
    return " AND NOT EXISTS (SELECT 1 FROM inventory_categories hc WHERE hc.id = $alias.category_id AND hc.name = 'Medical')";
}

function assistance_health_categories(): array
{
    return ['medical', 'medicine'];
}

// Extra WHERE condition (" AND ...") on an assistance_distributions alias; '' for everyone but the Treasurer. Built from
// constants only (no user input).
function assistance_hidden_sql(string $alias = 'a'): string
{
    if (!assistance_hide_health()) return '';
    return " AND $alias.assistance_type NOT IN ('medical', 'medicine') AND NOT EXISTS (SELECT 1 FROM assistance_items hx INNER JOIN inventory_items hi ON hi.id = hx.item_id INNER JOIN inventory_categories hc ON hc.id = hi.category_id WHERE hx.distribution_id = $alias.id AND hc.name = 'Medical')";
}

// Whether the signed-in user may see this record (assistance_find() row).
function assistance_record_visible(PDO $connection, array $entry): bool
{
    if (!assistance_hide_health()) return true;
    $statement = $connection->prepare('SELECT COUNT(*) FROM assistance_distributions a WHERE a.id = :id' . assistance_hidden_sql('a'));
    $statement->execute(['id' => (int) $entry['id']]);
    return (int) $statement->fetchColumn() === 1;
}

// Categories offered in filters (the Treasurer's and the Secretary's lists have no Medical or Medicine Assistance).
function assistance_visible_categories(): array
{
    return assistance_hide_health() ? array_diff_key(assistance_categories(), array_flip(assistance_health_categories())) : assistance_categories();
}

// ── Lists ───────────────────────────────────────────────────────────────────────

// The categories offered on the form. Rice is recorded under Food, Medicine under Medical and Cash Assistance under
// Financial (the Form of assistance already says Cash or In-kind).
function assistance_categories(): array
{
    return ['food' => 'Food Assistance', 'educational' => 'Educational Assistance', 'medical' => 'Medical Assistance', 'hygiene' => 'Hygiene Assistance', 'financial' => 'Financial Assistance', 'other' => 'Other'];
}

// Categories no longer offered: older records keep them and still show their label.
function assistance_retired_categories(): array
{
    return ['rice' => 'Rice Assistance', 'medicine' => 'Medicine Assistance', 'cash' => 'Cash Assistance', 'burial' => 'Burial Assistance'];
}

function assistance_category_label(?string $category): string
{
    return (assistance_categories() + assistance_retired_categories())[(string) $category] ?? ucfirst((string) $category);
}

// The stored values a category filter matches: Food includes the older Rice records, Medical the older Medicine
// records and Financial the older Cash Assistance records.
function assistance_category_members(string $category): array
{
    return ['food' => ['food', 'rice'], 'medical' => ['medical', 'medicine'], 'financial' => ['financial', 'cash']][$category] ?? [$category];
}

// SQL for a category filter with named placeholders (:{$prefix}0, :{$prefix}1 …). Returns [sql, params].
function assistance_category_filter(string $column, string $category, string $prefix): array
{
    $params = [];
    foreach (assistance_category_members($category) as $index => $value) $params[$prefix . $index] = $value;
    return [$column . ' IN (:' . implode(', :', array_keys($params)) . ')', $params];
}

// Dropdown options: the categories offered (short names) plus, when editing, an older category the record still has.
// The Secretary is not offered Medical (assistance_visible_categories()).
function assistance_category_options(?string $current = null): array
{
    $options = array_map(static fn (string $label): string => str_replace(' Assistance', '', $label), assistance_visible_categories());
    if ($current !== null && $current !== '' && !array_key_exists($current, $options)) $options[$current] = str_replace(' Assistance', '', assistance_category_label($current)) . ' (no longer offered)';
    return $options;
}

function assistance_forms(): array
{
    return ['cash' => 'Cash', 'in_kind' => 'Inventory item'];
}

function assistance_sources(): array
{
    return ['barangay_fund' => 'Barangay Fund', 'barangay_inventory' => 'Barangay Inventory', 'donation' => 'Donation', 'municipal_government' => 'Municipal Government', 'provincial_government' => 'Provincial Government', 'national_agency' => 'National Government Agency', 'ngo' => 'NGO', 'other' => 'Other'];
}

// Where the CASH came from, grouped for the dropdown. In-kind assistance always comes from Barangay Inventory (the items
// are deducted from stock; where each item came from is its Source of funds in Inventory), so it is not chosen. NGO is
// recorded under Donation now; older NGO records keep their label. $current: a value an edited record already has.
function assistance_source_groups(?string $current = null): array
{
    $groups = [
        'Barangay' => ['barangay_fund' => 'Barangay Fund'],
        'Government' => ['municipal_government' => 'Municipal Government', 'provincial_government' => 'Provincial Government', 'national_agency' => 'National Government Agency'],
        'Donor and others' => ['donation' => 'Donation (person, company or NGO)', 'other' => 'Other'],
    ];
    if ($current !== null && $current !== '' && $current !== 'barangay_inventory' && !array_key_exists($current, assistance_cash_sources())) $groups['Earlier value'] = [$current => (assistance_sources()[$current] ?? $current) . ' (no longer offered)'];
    return $groups;
}

function assistance_cash_sources(): array
{
    return ['barangay_fund' => true, 'municipal_government' => true, 'provincial_government' => true, 'national_agency' => true, 'donation' => true, 'other' => true];
}

// Source filter (list and report): Donation includes the older NGO records.
function assistance_source_filter_options(): array
{
    $labels = assistance_sources();
    return ['barangay_fund' => $labels['barangay_fund'], 'barangay_inventory' => 'Barangay Inventory', 'municipal_government' => $labels['municipal_government'], 'provincial_government' => $labels['provincial_government'], 'national_agency' => $labels['national_agency'], 'donation' => 'Donation (incl. NGO)', 'other' => $labels['other']];
}

// SQL for a source filter with named placeholders. Returns [sql, params].
function assistance_source_filter(string $column, string $source, string $prefix): array
{
    $params = [];
    foreach ($source === 'donation' ? ['donation', 'ngo'] : [$source] as $index => $value) $params[$prefix . $index] = $value;
    return [$column . ' IN (:' . implode(', :', array_keys($params)) . ')', $params];
}

// Sources whose details (donor, NGO or other giver) are required.
function assistance_sources_needing_details(): array
{
    return ['donation', 'ngo', 'other'];
}

function assistance_statuses(): array
{
    return ['scheduled' => 'Scheduled', 'given' => 'Given', 'void' => 'Void'];
}

// Senior Citizen needs the migration (the SET column gets the value 'senior').
function assistance_priority_groups(): array
{
    return ['pwd' => 'PWD', 'solo_parent' => 'Solo Parent'] + (assistance_payouts_ready() ? ['senior' => 'Senior Citizen'] : []);
}

// Born on or before this date = Senior Citizen (60 years and above) today.
function assistance_senior_cutoff(): string
{
    return (new DateTimeImmutable('today'))->modify('-' . ASSISTANCE_SENIOR_AGE . ' years')->format('Y-m-d');
}

// The groups that receive one Scheduled record each (a payout list): residents, or households for All households.
// The sectors added in Residents (4P's and others) follow as 'sector_<id>'.
function assistance_payout_groups(): array
{
    return ['all' => 'All residents', 'households' => 'All households', 'pwd' => 'PWD', 'solo_parent' => 'Solo Parent'] + (assistance_payouts_ready() ? ['senior' => 'Senior Citizens'] : []) + assistance_sector_groups();
}

// Every sector added in Residents (not PWD / Solo Parent, which are their own groups): id => ['name', 'archived'].
// Archived sectors are kept so older payouts still show their name; read once per request.
function assistance_sector_rows(): array
{
    static $rows = null;
    if ($rows !== null) return $rows;
    $rows = [];
    foreach (residents_custom_sectors(db(), true) as $sector) $rows[(int) $sector['id']] = ['name' => (string) $sector['name'], 'archived' => $sector['archived_at'] !== null];
    return $rows;
}

// The sectors offered as payout groups: 'sector_4' => "4P's" (archived sectors are left out).
function assistance_sector_groups(): array
{
    $groups = [];
    foreach (assistance_sector_rows() as $id => $sector) if (!$sector['archived']) $groups['sector_' . $id] = $sector['name'];
    return $groups;
}

// The sector id of a 'sector_<id>' group still offered, or null.
function assistance_sector_id(string $group): ?int
{
    return isset(assistance_sector_groups()[$group]) ? (int) substr($group, 7) : null;
}

// Who a payout was for: the group name (the sector name for a sector payout), with "(selected names)" when only the
// names ticked on the form received it.
function assistance_payout_group_label(array $payout): string
{
    if ($payout['recipient_group'] === 'sector') {
        $sector = assistance_sector_rows()[(int) ($payout['sector_id'] ?? 0)] ?? null;
        $label = $sector === null ? 'Sector' : $sector['name'] . ($sector['archived'] ? ' (archived sector)' : '');
    } else {
        $label = assistance_payout_groups()[$payout['recipient_group']] ?? (string) $payout['recipient_group'];
    }
    if (($payout['recipient_mode'] ?? 'everyone') !== 'selected') return $label;
    // Ticked one by one (Individual, Household, or older payouts of a group with only the names selected).
    return ['all' => 'Selected residents', 'households' => 'Selected households'][$payout['recipient_group']] ?? $label . ' (selected names)';
}

// Names of the residents (or households) ticked on the form, kept when the form is shown again: id => name.
function assistance_pick_names(PDO $connection, bool $households, array $ids): array
{
    $ids = array_values(array_map('intval', $ids));
    if ($ids === []) return [];
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    $statement = $connection->prepare($households
        ? "SELECT h.id, h.household_no, hr.first_name, hr.middle_name, hr.last_name, hr.suffix FROM households h LEFT JOIN residents hr ON hr.id = h.household_head_resident_id WHERE h.id IN ($marks)"
        : "SELECT id, first_name, middle_name, last_name, suffix FROM residents WHERE id IN ($marks)");
    $statement->execute($ids);
    $names = [];
    foreach ($statement->fetchAll() as $row) $names[(int) $row['id']] = $households ? assistance_household_label($row) : residents_full_name($row);
    return $names;
}

function assistance_payout_statuses(): array
{
    return ['open' => 'Open', 'closed' => 'Closed'];
}

function assistance_attachment_kinds(): array
{
    return ['signed_list' => 'Signed distribution sheet', 'acknowledgment' => 'Signed acknowledgment', 'photo' => 'Photo of the distribution', 'other' => 'Other proof'];
}

function assistance_status_badge(string $status): string
{
    $tone = ['scheduled' => 'pending', 'given' => 'active', 'void' => 'inactive'][$status] ?? 'inactive';
    return '<span class="resident-status resident-status-' . e($tone) . '">' . e(assistance_statuses()[$status] ?? ucfirst($status)) . '</span>';
}

// Groups from a SET value ('pwd,solo_parent') or a list.
function assistance_group_list(string|array $groups): array
{
    $list = is_array($groups) ? $groups : array_filter(explode(',', $groups));
    return array_values(array_filter(array_keys(assistance_priority_groups()), static fn (string $key): bool => in_array($key, $list, true)));
}

function assistance_group_badges(string|array $groups, bool $general = true): string
{
    $list = assistance_group_list($groups);
    if ($list === []) return $general ? '<span class="drr-group ast-group-general">All residents</span>' : '';
    return implode(' ', array_map(static fn (string $group): string => '<span class="drr-group drr-group-' . e($group) . '">' . e(assistance_priority_groups()[$group]) . '</span>', $list));
}

function assistance_group_text(string|array $groups): string
{
    $list = assistance_group_list($groups);
    return $list === [] ? 'All residents' : implode(', ', array_map(static fn (string $g): string => assistance_priority_groups()[$g], $list));
}

function assistance_peso(mixed $value): string
{
    return '₱' . number_format((float) $value, 2);
}

// "1,500.5" → "1500.50"; null when not a positive amount with at most two decimals (DECIMAL(12,2)).
function assistance_parse_cash(string $value): ?string
{
    $value = str_replace([',', ' ', '₱'], '', trim($value));
    if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value)) return null;
    [$whole, $cents] = array_pad(explode('.', $value), 2, '');
    $normalized = (ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0')) . '.' . str_pad($cents, 2, '0');
    return $normalized === '0.00' ? null : $normalized;
}

function assistance_cents(mixed $value): int
{
    return (int) round(((float) $value) * 100);
}

// ── Beneficiaries ───────────────────────────────────────────────────────────────

// Active resident (the browser only sends the id; everything is read again here).
function assistance_resident(PDO $connection, int $id): ?array
{
    $statement = $connection->prepare("SELECT id, first_name, middle_name, last_name, suffix, birth_date, purok, status, is_pwd, is_solo_parent FROM residents WHERE id = :id LIMIT 1");
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row ?: null;
}

// Household with its head's name, current active members and their priority groups.
function assistance_household(PDO $connection, int $id): ?array
{
    $statement = $connection->prepare(assistance_household_columns($connection) . ' FROM households h LEFT JOIN residents hr ON hr.id = h.household_head_resident_id WHERE h.id = :id LIMIT 1');
    $statement->execute(['id' => $id, 'senior' => assistance_senior_cutoff()]);
    $row = $statement->fetch();
    return $row ?: null;
}

// SELECT list of a household with its head, current active members and their priority groups (needs :senior).
function assistance_household_columns(PDO $connection): string
{
    $members = "FROM resident_households rh INNER JOIN residents m ON m.id = rh.resident_id WHERE rh.household_id = h.id AND rh.left_at IS NULL AND m.status = 'active'";
    return "SELECT h.id, h.household_no, h.purok, h.address, hr.first_name, hr.middle_name, hr.last_name, hr.suffix, (SELECT COUNT(*) $members) AS members, (SELECT COALESCE(MAX(m.is_pwd), 0) $members) AS has_pwd, (SELECT COALESCE(MAX(m.is_solo_parent), 0) $members) AS has_solo_parent, (SELECT COALESCE(MAX(m.birth_date IS NOT NULL AND m.birth_date <= :senior), 0) $members) AS has_senior" . (residents_household_lifecycle_ready($connection) ? ', h.closed_at' : ', NULL AS closed_at');
}

// Full names of the household's current active members (for "Received by").
function assistance_household_members(PDO $connection, int $household_id): array
{
    $statement = $connection->prepare("SELECT m.first_name, m.middle_name, m.last_name, m.suffix FROM resident_households rh INNER JOIN residents m ON m.id = rh.resident_id WHERE rh.household_id = :id AND rh.left_at IS NULL AND m.status = 'active' ORDER BY m.last_name, m.first_name, m.id");
    $statement->execute(['id' => $household_id]);
    return array_map('residents_full_name', $statement->fetchAll());
}

// "Received by" rule: the beneficiary (for a household, one of its current members) — or a representative, whose
// relationship to the beneficiary must then be given. Returns an error or null.
function assistance_receiver_error(PDO $connection, string $type, int $beneficiary_id, string $beneficiary_name, string $received, string $relationship): ?string
{
    if ($received === '' || $relationship !== '') return null;
    $names = $type === 'household' ? assistance_household_members($connection, $beneficiary_id) : [$beneficiary_name];
    foreach ($names as $name) if (mb_strtolower(residents_collapse($name)) === mb_strtolower($received)) return null;
    return $type === 'household' ? 'The receiver is not a current member of this household. Enter their relationship to the household (representative).' : 'The receiver is not the beneficiary. Enter their relationship to the beneficiary (representative).';
}

// "received it on Dec 8, 2026 (AST-2026-0004), received by Juan Dela Cruz" / "is scheduled for ..." from a record row.
function assistance_claim_text(array $record): string
{
    $given = ($record['status'] ?? 'given') === 'given';
    return ($given ? 'received it on ' : 'is scheduled to receive it on ') . disaster_format_date($record['given_on']) . ' (' . $record['reference_no'] . ')' . ($given && trim((string) ($record['received_by'] ?? '')) !== '' ? ', received by ' . trim((string) $record['received_by']) : '');
}

// Claim status of a household for an incident (or null when not yet served): the first record that is not void.
function assistance_household_claim(PDO $connection, int $household_id, int $incident_id): ?array
{
    $statement = $connection->prepare("SELECT reference_no, given_on, status, received_by FROM assistance_distributions WHERE household_id = :household AND incident_id = :incident AND status <> 'void' ORDER BY given_on, id LIMIT 1");
    $statement->execute(['household' => $household_id, 'incident' => $incident_id]);
    return $statement->fetch() ?: null;
}

function assistance_household_label(array $household): string
{
    $head = trim(residents_full_name($household));
    return 'Household ' . $household['household_no'] . ($head !== '' ? ' (' . $head . ')' : '');
}

// Priority groups of a resident or household row.
function assistance_beneficiary_groups(string $type, array $row): array
{
    $senior = isset(assistance_priority_groups()['senior']) && ($type === 'household'
        ? (int) ($row['has_senior'] ?? 0) === 1
        : ($age = residents_age($row['birth_date'] ?? null)) !== null && $age >= ASSISTANCE_SENIOR_AGE);
    return $type === 'household'
        ? array_values(array_filter([(int) $row['has_pwd'] === 1 ? 'pwd' : null, (int) $row['has_solo_parent'] === 1 ? 'solo_parent' : null, $senior ? 'senior' : null]))
        : array_values(array_filter([(int) $row['is_pwd'] === 1 ? 'pwd' : null, (int) $row['is_solo_parent'] === 1 ? 'solo_parent' : null, $senior ? 'senior' : null]));
}

// Name for lists and the printout from a joined assistance row (see assistance_select()).
function assistance_beneficiary_label(array $row): string
{
    if ($row['household_id'] !== null) {
        $head = trim(residents_full_name(['first_name' => $row['head_first_name'], 'middle_name' => $row['head_middle_name'], 'last_name' => $row['head_last_name'], 'suffix' => $row['head_suffix']]));
        return 'Household ' . $row['household_no'] . ($head !== '' ? ' (' . $head . ')' : '');
    }
    return residents_full_name($row);
}

function assistance_beneficiary_purok(array $row): string
{
    return residents_purok_label((string) ($row['household_id'] !== null ? $row['h_purok'] : $row['r_purok']));
}

// ── Reading records ─────────────────────────────────────────────────────────────

function assistance_select(): string
{
    // After the payouts migration: who released it (given_by) and the payout. Before it, the same columns are NULL.
    $upgrade = assistance_payouts_ready()
        ? ['gu.name AS given_by_name, p.payout_no, p.status AS payout_status', ' LEFT JOIN users gu ON gu.id = a.given_by LEFT JOIN assistance_payouts p ON p.id = a.payout_id']
        : ['NULL AS given_by_name, NULL AS given_at, NULL AS payout_id, NULL AS payout_no, NULL AS payout_status', ''];
    return "SELECT a.*, r.first_name, r.middle_name, r.last_name, r.suffix, r.purok AS r_purok, h.household_no, h.purok AS h_purok, hr.first_name AS head_first_name, hr.middle_name AS head_middle_name, hr.last_name AS head_last_name, hr.suffix AS head_suffix, d.reference_no AS incident_reference, d.title AS incident_title, f.reference_no AS finance_reference, f.amount AS finance_amount, f.release_date AS finance_release_date, cu.name AS created_by_name, uu.name AS updated_by_name, au.name AS archived_by_name, {$upgrade[0]} FROM assistance_distributions a LEFT JOIN residents r ON r.id = a.resident_id LEFT JOIN households h ON h.id = a.household_id LEFT JOIN residents hr ON hr.id = h.household_head_resident_id LEFT JOIN drr_records d ON d.id = a.incident_id LEFT JOIN finance_transactions f ON f.id = a.finance_transaction_id LEFT JOIN users cu ON cu.id = a.created_by LEFT JOIN users uu ON uu.id = a.updated_by LEFT JOIN users au ON au.id = a.archived_by{$upgrade[1]}";
}

// Cash from the Barangay Fund with no disbursement (DV) linked: a reminder, not a block (K9).
function assistance_missing_dv(array $row): bool
{
    return assistance_form_of($row) === 'cash' && ($row['source'] ?? null) === 'barangay_fund' && $row['finance_transaction_id'] === null && ($row['status'] ?? '') !== 'void';
}

function assistance_missing_dv_sql(string $alias = 'a'): string
{
    return "$alias.assistance_form = 'cash' AND $alias.source = 'barangay_fund' AND $alias.finance_transaction_id IS NULL";
}

function assistance_find(PDO $connection, int $id, bool $lock = false): ?array
{
    $statement = $connection->prepare(assistance_select() . ' WHERE a.id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

function assistance_items(PDO $connection, int $distribution_id): array
{
    $statement = $connection->prepare('SELECT x.id, x.item_id, x.quantity, x.unit, x.inventory_movement_id, i.item_code, i.name FROM assistance_items x INNER JOIN inventory_items i ON i.id = x.item_id WHERE x.distribution_id = :id ORDER BY i.name');
    $statement->execute(['id' => $distribution_id]);
    return $statement->fetchAll();
}

// Form of a record (records from the first version may have no form: cash when an amount is recorded).
function assistance_form_of(array $row): string
{
    return $row['assistance_form'] ?? ($row['cash_amount'] !== null ? 'cash' : 'in_kind');
}

// "₱1,000.00" or "2 packs Food pack, 5 kg Rice".
function assistance_given_text(array $row, array $lines): string
{
    $parts = $row['cash_amount'] !== null ? [assistance_peso($row['cash_amount'])] : [];
    foreach ($lines as $line) $parts[] = number_format((int) $line['quantity']) . ' ' . $line['unit'] . ' ' . $line['name'];
    return implode(', ', $parts);
}

// Other records (not void) of the same resident or household, newest first.
function assistance_history(PDO $connection, array $entry, int $limit = 10): array
{
    $column = $entry['household_id'] !== null ? 'household_id' : 'resident_id';
    $statement = $connection->prepare("SELECT a.id, a.reference_no, a.assistance_type, a.purpose, a.cash_amount, a.given_on, a.status FROM assistance_distributions a WHERE a.$column = :beneficiary AND a.id <> :id AND a.status <> 'void'" . assistance_hidden_sql('a') . " ORDER BY a.given_on DESC, a.id DESC LIMIT " . (int) $limit);
    $statement->execute(['beneficiary' => $entry[$column], 'id' => (int) $entry['id']]);
    return $statement->fetchAll();
}

// ── Inventory and Finance ───────────────────────────────────────────────────────

// What a supply is given for (Inventory's "Used for Relief & Assistance"), or NULL before that migration.
function assistance_use_column(PDO $connection): string
{
    return inventory_assistance_use_ready($connection) ? 'i.assistance_use' : 'NULL AS assistance_use';
}

// The current category an older one is recorded under (Rice: Food, Medicine: Medical, Cash Assistance: Financial).
function assistance_category_canonical(string $category): string
{
    return ['rice' => 'food', 'medicine' => 'medical', 'cash' => 'financial'][$category] ?? $category;
}

// Supplies that can be given out now (same rule as Inventory's Issue Supplies).
function assistance_supplies(PDO $connection): array
{
    $rows = $connection->query("SELECT i.id, i.item_code, i.name, i.item_type, i.quantity, i.unit, i.status, i.archived_at, " . assistance_use_column($connection) . " FROM inventory_items i WHERE i.item_type = 'supply' AND i.archived_at IS NULL AND i.quantity > 0" . assistance_hidden_items_sql('i') . " ORDER BY i.name")->fetchAll();
    return array_values(array_filter($rows, 'inventory_can_issue'));
}

// Items that may be planned on a Scheduled record: every supply that is not archived (stock is checked when given).
// The Treasurer and the Secretary never see Medical items here (assistance_hidden_items_sql()); a Medical item posted
// anyway is refused, as it is not in this list.
function assistance_plannable_items(PDO $connection): array
{
    return $connection->query("SELECT i.id, i.item_code, i.name, i.quantity, i.unit, i.status, " . assistance_use_column($connection) . " FROM inventory_items i WHERE i.item_type = 'supply' AND i.archived_at IS NULL" . assistance_hidden_items_sql('i') . " ORDER BY i.name")->fetchAll();
}

// Released disbursements (DV) with the cash not yet linked to other assistance. Only the reference, release date, amount
// and remaining amount are shown to assistance staff (the rest of the financial record stays in Financial Management).
function assistance_finance_options(PDO $connection, ?int $exclude_assistance_id = null, ?int $include_id = null): array
{
    $statement = $connection->prepare("SELECT f.id, f.reference_no, f.release_date, f.amount, COALESCE((SELECT SUM(a.cash_amount) FROM assistance_distributions a WHERE a.finance_transaction_id = f.id AND a.status <> 'void' AND a.id <> :exclude), 0) AS linked FROM finance_transactions f WHERE (f.type = 'expense' AND f.ref_kind = 'dv' AND f.status = 'released') OR f.id = :include ORDER BY f.release_date DESC, f.id DESC LIMIT 200");
    $statement->execute(['exclude' => $exclude_assistance_id ?? 0, 'include' => $include_id ?? 0]);
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) $row['remaining'] = number_format(max(0, assistance_cents($row['amount']) - assistance_cents($row['linked'])) / 100, 2, '.', '');
    unset($row);
    return $rows;
}

// Checks a disbursement link: released DV and enough unlinked amount. Returns an error or null.
function assistance_finance_error(PDO $connection, int $finance_id, string $cash, ?int $exclude_assistance_id, bool $lock = false): ?string
{
    $statement = $connection->prepare("SELECT id, reference_no, type, ref_kind, status, amount FROM finance_transactions WHERE id = :id LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $finance_id]);
    $finance = $statement->fetch();
    if (!$finance || $finance['type'] !== 'expense' || $finance['ref_kind'] !== 'dv' || $finance['status'] !== 'released') return 'Select a released disbursement (DV) from Financial Management.';
    $linked = $connection->prepare("SELECT COALESCE(SUM(cash_amount), 0) FROM assistance_distributions WHERE finance_transaction_id = :id AND status <> 'void' AND id <> :exclude");
    $linked->execute(['id' => $finance_id, 'exclude' => $exclude_assistance_id ?? 0]);
    $remaining = assistance_cents($finance['amount']) - assistance_cents($linked->fetchColumn());
    if (assistance_cents($cash) > $remaining) return 'Only ' . assistance_peso($remaining / 100) . ' of ' . $finance['reference_no'] . ' is not yet linked to other assistance.';
    return null;
}

// Deducts stock for each line of a record and keeps the Inventory movement id on the line. Throws DomainException
// ('items|message') when an item can no longer be given.
function assistance_issue_items(PDO $connection, int $distribution_id, array $wanted, string $reference, string $beneficiary, string $purpose, bool $lines_exist): array
{
    ksort($wanted);   // lock items in a fixed order so two records at once cannot deadlock
    $locked = [];
    foreach ($wanted as $item_id => $quantity) {
        $item = inventory_find($connection, (int) $item_id, true);
        if ($item === null || !inventory_can_issue($item)) throw new DomainException('items|' . ($item ? $item['name'] : 'An item') . ' can no longer be given out (only supplies with stock on hand).');
        if ($quantity > (int) $item['quantity']) throw new DomainException('items|Only ' . number_format((int) $item['quantity']) . ' ' . $item['unit'] . ' of ' . $item['name'] . ' are on hand.');
        $locked[$item_id] = $item;
    }
    $user = current_user()['id'];
    $given = [];
    foreach ($wanted as $item_id => $quantity) {
        $item = $locked[$item_id];
        $on_hand = (int) $item['quantity'] - $quantity;
        $status = inventory_status_after($item, $on_hand, 0);
        $connection->prepare('UPDATE inventory_items SET quantity = :quantity, status = :status, updated_by = :user WHERE id = :id')->execute(['quantity' => $on_hand, 'status' => $status, 'user' => $user, 'id' => $item_id]);
        inventory_log_movement($connection, (int) $item_id, 'issued', -$quantity, $on_hand, mb_substr('Assistance ' . $reference . ' (' . $purpose . ')', 0, 255), $status !== $item['status'] ? (string) $item['status'] : null, $status !== $item['status'] ? $status : null, mb_substr($beneficiary, 0, 150));
        $movement_id = (int) $connection->lastInsertId();
        if ($lines_exist) {
            $connection->prepare('UPDATE assistance_items SET inventory_movement_id = :movement, unit = :unit WHERE distribution_id = :distribution AND item_id = :item')->execute(['movement' => $movement_id, 'unit' => $item['unit'], 'distribution' => $distribution_id, 'item' => $item_id]);
        } else {
            $connection->prepare('INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (:distribution, :item, :quantity, :unit, :movement)')->execute(['distribution' => $distribution_id, 'item' => $item_id, 'quantity' => $quantity, 'unit' => $item['unit'], 'movement' => $movement_id]);
        }
        inventory_audit($connection, (int) $item_id, 'inventory_issued', ['item_code' => $item['item_code'], 'quantity' => $quantity, 'recipient' => $beneficiary, 'reference' => $reference]);
        $given[] = $quantity . ' ' . $item['unit'] . ' ' . $item['name'];
    }
    return $given;
}

// Returns to stock every line of a record whose stock was deducted ('adjusted' movement).
function assistance_return_items(PDO $connection, array $entry, string $reason): int
{
    $lines = array_filter(assistance_items($connection, (int) $entry['id']), static fn (array $line): bool => $line['inventory_movement_id'] !== null);
    usort($lines, static fn (array $a, array $b): int => (int) $a['item_id'] <=> (int) $b['item_id']);
    $user = current_user()['id'];
    foreach ($lines as $line) {
        $item = inventory_find($connection, (int) $line['item_id'], true);
        if ($item === null) continue;
        $on_hand = (int) $item['quantity'] + (int) $line['quantity'];
        $status = inventory_status_after($item, $on_hand, 0);
        $connection->prepare('UPDATE inventory_items SET quantity = :quantity, status = :status, updated_by = :user WHERE id = :id')->execute(['quantity' => $on_hand, 'status' => $status, 'user' => $user, 'id' => $item['id']]);
        inventory_log_movement($connection, (int) $item['id'], 'adjusted', (int) $line['quantity'], $on_hand, mb_substr('Assistance ' . $entry['reference_no'] . ' voided: ' . $reason, 0, 255), $status !== $item['status'] ? (string) $item['status'] : null, $status !== $item['status'] ? $status : null);
    }
    return count($lines);
}

// ── Saving ──────────────────────────────────────────────────────────────────────

// One-time form token (in the session) so a double click or a resubmitted page cannot record the same assistance twice.
function assistance_form_token(): string
{
    $tokens = array_slice((array) ($_SESSION['assistance_form_tokens'] ?? []), -20, 20, true);
    $token = bin2hex(random_bytes(16));
    $tokens[$token] = time();
    $_SESSION['assistance_form_tokens'] = $tokens;
    return $token;
}

function assistance_form_token_valid(string $token): bool
{
    return $token !== '' && isset($_SESSION['assistance_form_tokens'][$token]);
}

function assistance_form_token_used(string $token): void
{
    unset($_SESSION['assistance_form_tokens'][$token]);
}

function assistance_lines(array $input): array
{
    $ids = (array) ($input['item_id'] ?? []);
    $quantities = (array) ($input['quantity'] ?? []);
    $lines = [];
    foreach (array_slice($ids, 0, ASSISTANCE_MAX_LINES, true) as $index => $raw_id) {
        $raw_id = trim((string) $raw_id);
        $raw_quantity = trim((string) ($quantities[$index] ?? ''));
        if ($raw_id === '' && $raw_quantity === '') continue;
        $lines[] = ['item_id' => $raw_id, 'quantity' => $raw_quantity];
    }
    return $lines;
}

// Puroks affected by each incident (its Affected areas in Disaster Management): incident id => ['all'] for the whole
// barangay, or the Purok values. An incident at a place only (a school, the hall) has none. Used to set the Purok of
// the beneficiary list when the incident is chosen.
function assistance_incident_puroks(PDO $connection, array $incident_ids): array
{
    $ids = array_values(array_unique(array_map('intval', $incident_ids)));
    if ($ids === []) return [];
    static $linked = null;
    if ($linked === null) $linked = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drr_record_areas'")->fetchColumn() === 1;
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    // Several affected areas (drr_record_areas); a record without them uses its main area.
    $statement = $connection->prepare($linked
        ? "SELECT d.id, a.area_type, a.purok, a.sort_order FROM drr_records d INNER JOIN drr_areas a ON a.id = d.area_id WHERE d.id IN ($marks) AND NOT EXISTS (SELECT 1 FROM drr_record_areas x WHERE x.record_id = d.id)
           UNION ALL SELECT ra.record_id, a.area_type, a.purok, a.sort_order FROM drr_record_areas ra INNER JOIN drr_areas a ON a.id = ra.area_id WHERE ra.record_id IN ($marks) ORDER BY sort_order"
        : "SELECT d.id, a.area_type, a.purok, a.sort_order FROM drr_records d INNER JOIN drr_areas a ON a.id = d.area_id WHERE d.id IN ($marks)");
    $statement->execute($linked ? array_merge($ids, $ids) : $ids);
    $puroks = [];
    foreach ($statement->fetchAll() as $row) {
        $id = (int) $row['id'];
        if ($row['area_type'] === 'all_puroks') $puroks[$id] = ['all'];
        elseif ($row['area_type'] === 'purok' && trim((string) $row['purok']) !== '' && ($puroks[$id] ?? []) !== ['all']) $puroks[$id][] = (string) $row['purok'];
    }
    return array_map(static fn (array $list): array => array_values(array_unique($list)), $puroks);
}

// The Beneficiary choice of the form: 'household', 'resident', a payout group key, or 'group' (no group chosen yet).
function assistance_beneficiary_choice(array $input): string
{
    $type = (string) ($input['beneficiary_type'] ?? '');
    if ($type === 'group') {
        $group = (string) ($input['beneficiary_group'] ?? '');
        return array_key_exists($group, assistance_payout_groups()) ? $group : 'group';
    }
    return in_array($type, array_merge(array_keys(assistance_payout_groups()), ['resident', 'household']), true) ? $type : 'resident';
}

// Values of the form (strings, as typed).
function assistance_input(array $input): array
{
    return [
        'record_as' => (string) ($input['record_as'] ?? 'given') === 'scheduled' ? 'scheduled' : 'given',
        // Beneficiary: Household, One resident (a link for one resident), or Group with the group chosen from the list
        // (beneficiary_group): All residents, All households, PWD, Solo Parent, Senior Citizens or an added sector
        // (sector_<id>). A group sent directly as beneficiary_type (older links) is accepted too. 'group' with no
        // valid group chosen stays 'group' (an error on save).
        'beneficiary_choice' => assistance_beneficiary_choice($input),
        'beneficiary_type' => (string) ($input['beneficiary_type'] ?? 'resident') === 'household' ? 'household' : 'resident',
        'resident_id' => trim((string) ($input['resident_id'] ?? '')),
        'household_id' => trim((string) ($input['household_id'] ?? '')),
        'group_purok' => residents_collapse((string) ($input['group_purok'] ?? 'all')),   // PWD / Solo Parent: 'all' or one Purok
        // Group: everyone in it, or only the names ticked (resident ids, or household ids for All households).
        'group_pick' => (string) ($input['group_pick'] ?? '') === 'selected' ? 'selected' : 'everyone',
        'selected_ids' => array_values(array_unique(array_filter(array_map(static fn ($id): int|false => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), array_slice(is_array($input['selected_ids'] ?? null) ? $input['selected_ids'] : [], 0, ASSISTANCE_MAX_PICK)), static fn ($id): bool => $id !== false))),
        'incident_id' => trim((string) ($input['incident_id'] ?? '')),
        'assistance_type' => (string) ($input['assistance_type'] ?? ''),
        'assistance_form' => (string) ($input['assistance_form'] ?? ''),
        'cash_amount' => trim((string) ($input['cash_amount'] ?? '')),
        'source' => (string) ($input['source'] ?? ''),
        'source_details' => residents_collapse($input['source_details'] ?? ''),
        'finance_transaction_id' => trim((string) ($input['finance_transaction_id'] ?? '')),
        'purpose' => trim(preg_replace('/[ \t]+/', ' ', (string) ($input['purpose'] ?? '')) ?? ''),
        'given_on' => trim((string) ($input['given_on'] ?? '')),
        'received_by' => residents_collapse($input['received_by'] ?? ''),
        'receiver_relationship' => residents_collapse($input['receiver_relationship'] ?? ''),
        'document_no' => residents_collapse($input['document_no'] ?? ''),
        'remarks' => residents_collapse($input['remarks'] ?? ''),
        'lines' => assistance_lines($input),
        'confirm_duplicate' => (string) ($input['confirm_duplicate'] ?? '') === '1',
        // All residents: residents below 18 are included only after this is ticked (see assistance_create_group()).
        'confirm_minors' => (string) ($input['confirm_minors'] ?? '') === '1',
    ];
}

// Values of a stored record, for the edit form.
function assistance_values_from(array $entry, array $lines): array
{
    return [
        'record_as' => $entry['status'] === 'scheduled' ? 'scheduled' : 'given',
        'beneficiary_choice' => $entry['household_id'] !== null ? 'household' : 'resident',
        'beneficiary_type' => $entry['household_id'] !== null ? 'household' : 'resident',
        'resident_id' => (string) ($entry['resident_id'] ?? ''), 'household_id' => (string) ($entry['household_id'] ?? ''), 'group_purok' => 'all', 'group_pick' => 'everyone', 'selected_ids' => [],
        'incident_id' => (string) ($entry['incident_id'] ?? ''), 'assistance_type' => (string) $entry['assistance_type'], 'assistance_form' => assistance_form_of($entry),
        'cash_amount' => (string) ($entry['cash_amount'] ?? ''), 'source' => (string) ($entry['source'] ?? ''), 'source_details' => (string) ($entry['source_details'] ?? ''),
        'finance_transaction_id' => (string) ($entry['finance_transaction_id'] ?? ''), 'purpose' => (string) $entry['purpose'], 'given_on' => (string) $entry['given_on'],
        'received_by' => (string) $entry['received_by'], 'receiver_relationship' => (string) ($entry['receiver_relationship'] ?? ''), 'document_no' => (string) ($entry['document_no'] ?? ''), 'remarks' => (string) ($entry['remarks'] ?? ''),
        'lines' => array_map(static fn (array $line): array => ['item_id' => (string) $line['item_id'], 'quantity' => (string) $line['quantity']], $lines),
        'confirm_duplicate' => false,
        'confirm_minors' => false,
    ];
}

// Fields that can still be changed on a Given record (item, quantity, amount, beneficiary and form need Void + new record).
function assistance_given_editable(): array
{
    return ['incident_id', 'purpose', 'received_by', 'receiver_relationship', 'document_no', 'remarks', 'source_details', 'finance_transaction_id'];
}

// Validates the form. $existing is the record being edited (null when creating). $group = true for PWD / Solo Parent,
// where every recorded PWD / Solo Parent receives it (the beneficiary and receiver come from the list, not the form).
// Returns ['values', 'errors', 'resolved' => [beneficiary, groups, cash, wanted, finance_id, incident_id, name]].
function assistance_validate(PDO $connection, array $input, ?array $existing = null, bool $group = false): array
{
    $values = assistance_input($input);
    $limited = $existing !== null && $existing['status'] === 'given';
    if ($limited) {
        // Only the editable fields come from the form; everything else stays as recorded.
        $stored = assistance_values_from($existing, assistance_items($connection, (int) $existing['id']));
        foreach ($stored as $key => $value) if (!in_array($key, assistance_given_editable(), true)) $values[$key] = $value;
    }
    if ($existing !== null && $existing['status'] === 'scheduled') $values['record_as'] = 'scheduled';   // Given only through Mark as Given
    $errors = [];
    $resolved = ['beneficiary' => null, 'groups' => [], 'cash' => null, 'wanted' => [], 'finance_id' => null, 'incident_id' => null, 'name' => '', 'default_receiver' => ''];

    // Beneficiary (for PWD / Solo Parent the recipients are read in assistance_create_group())
    if (!$group && $values['beneficiary_type'] === 'household') {
        $household_id = filter_var($values['household_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $household = $household_id ? assistance_household($connection, $household_id) : null;
        if ($household === null) $errors['beneficiary'] = 'Select a household from the household records.';
        elseif (!$limited && $household['closed_at'] !== null) $errors['beneficiary'] = 'Household ' . $household['household_no'] . ' is closed, so it can no longer receive assistance.';
        elseif (!$limited && (int) $household['members'] === 0) $errors['beneficiary'] = 'This household has no current active members.';
        else { $resolved['beneficiary'] = $household; $resolved['groups'] = assistance_beneficiary_groups('household', $household); $resolved['name'] = assistance_household_label($household); $resolved['default_receiver'] = trim(residents_full_name($household)); }
    } elseif (!$group) {
        $resident_id = filter_var($values['resident_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $resident = $resident_id ? assistance_resident($connection, $resident_id) : null;
        if ($resident === null) $errors['beneficiary'] = 'Select a resident from the resident records.';
        elseif (!$limited && $resident['status'] !== 'active') $errors['beneficiary'] = 'Only active residents can receive assistance.';
        elseif (!$limited && $values['beneficiary_choice'] === 'pwd' && (int) $resident['is_pwd'] !== 1) $errors['beneficiary'] = 'Select a resident recorded as PWD, or choose All residents.';
        elseif (!$limited && $values['beneficiary_choice'] === 'solo_parent' && (int) $resident['is_solo_parent'] !== 1) $errors['beneficiary'] = 'Select a resident recorded as a Solo Parent, or choose All residents.';
        else { $resolved['beneficiary'] = $resident; $resolved['groups'] = assistance_beneficiary_groups('resident', $resident); $resolved['name'] = residents_full_name($resident); $resolved['default_receiver'] = $resolved['name']; }
    }
    if ($limited) $resolved['groups'] = assistance_group_list((string) $existing['priority_groups']);

    // Incident (optional)
    if ($values['incident_id'] !== '') {
        $incident_id = filter_var($values['incident_id'], FILTER_VALIDATE_INT);
        $allowed = array_map(static fn (array $i): int => (int) $i['id'], disaster_recovery_incidents($connection, $existing['incident_id'] ?? null));
        if (!$incident_id || !in_array($incident_id, $allowed, true)) $errors['incident_id'] = 'Select an incident from Disaster Management, or leave it blank.';
        else $resolved['incident_id'] = $incident_id;
    }

    if (!$limited) {
        // An edit may keep an older category the record already has (Rice, Medicine, Cash Assistance).
        if (!array_key_exists($values['assistance_type'], assistance_categories()) && !($existing !== null && $values['assistance_type'] === (string) $existing['assistance_type'])) $errors['assistance_type'] = 'Select the assistance category.';
        // Health information stays with the Health Workers: the Secretary (and the Treasurer) never record Medical.
        elseif (assistance_hide_health() && in_array($values['assistance_type'], assistance_health_categories(), true)) $errors['assistance_type'] = 'Medical Assistance is recorded by the System Administrator, the Punong Barangay or an Official. Select another category.';
        if (!array_key_exists($values['assistance_form'], assistance_forms())) $errors['assistance_form'] = 'Select the form of assistance.';
        // In-kind: always Barangay Inventory. Cash: one of the cash sources (an edit may keep an older one such as NGO).
        if ($values['assistance_form'] === 'in_kind') $values['source'] = 'barangay_inventory';
        elseif (!isset(assistance_cash_sources()[$values['source']]) && !($existing !== null && $values['source'] === (string) $existing['source'] && array_key_exists($values['source'], assistance_sources()) && $values['source'] !== 'barangay_inventory')) $errors['source'] = 'Select where the cash came from.';
        // Combinations that contradict themselves (the other category / form pairs are allowed, e.g. cash for medicine).
        if (!isset($errors['assistance_type']) && in_array($values['assistance_type'], ['financial', 'cash'], true) && $values['assistance_form'] === 'in_kind') $errors['assistance_type'] = 'Financial Assistance is given as Cash. Choose another category for Inventory items (e.g. Food).';
        // Food and Hygiene are goods: given as Inventory items, not cash (an edit may keep what an older record has).
        $kept_cash = $existing !== null && $values['assistance_type'] === (string) $existing['assistance_type'] && assistance_form_of($existing) === 'cash';
        if (!isset($errors['assistance_type']) && in_array($values['assistance_type'], ['food', 'rice', 'hygiene'], true) && $values['assistance_form'] === 'cash' && !$kept_cash) $errors['assistance_type'] = 'Food and Hygiene are given as Inventory items. For cash, choose Financial, ' . (assistance_hide_health() ? '' : 'Medical, ') . 'Educational or Other.';
        if (!isset($errors['source']) && $values['source'] === 'barangay_inventory' && $values['assistance_form'] === 'cash') $errors['source'] = 'Barangay Inventory gives items, not cash. Choose where the cash came from (e.g. Barangay Fund).';
    }
    // Who gave it must be known for donations, NGOs and other sources (name of the donor, organization or program).
    if (in_array($values['source'], assistance_sources_needing_details(), true) && (mb_strlen($values['source_details']) < 2 || mb_strlen($values['source_details']) > 150)) $errors['source_details'] = $values['source'] === 'donation' ? 'Enter the name of the donor (2 to 150 characters).' : ($values['source'] === 'ngo' ? 'Enter the name of the NGO (2 to 150 characters).' : 'Describe the source (2 to 150 characters).');
    elseif (mb_strlen($values['source_details']) > 150) $errors['source_details'] = 'Keep the source details to 150 characters.';
    // The purpose is printed on the acknowledgment and identifies the payout list, so it must be descriptive.
    if (mb_strlen($values['purpose']) < ASSISTANCE_PURPOSE_MIN || mb_strlen($values['purpose']) > 255) $errors['purpose'] = 'Describe the purpose or reason in ' . ASSISTANCE_PURPOSE_MIN . ' to 255 characters, e.g. Ayuda para sa PWD – October 2026.';

    // Cash or items
    if ($values['assistance_form'] === 'cash') {
        $resolved['cash'] = assistance_parse_cash($values['cash_amount']);
        if (!$limited && $resolved['cash'] === null) $errors['cash_amount'] = 'Enter an amount greater than zero, with up to two decimals (e.g. 1500.00).';
        if ($values['finance_transaction_id'] !== '') {
            $finance_id = filter_var($values['finance_transaction_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($values['source'] !== 'barangay_fund') $errors['finance_transaction_id'] = 'Only cash from the Barangay Fund is linked to a disbursement.';
            elseif (!$finance_id) $errors['finance_transaction_id'] = 'Select a released disbursement (DV) from Financial Management.';
            elseif ($resolved['cash'] !== null && ($error = assistance_finance_error($connection, $finance_id, $resolved['cash'], $existing !== null ? (int) $existing['id'] : null)) !== null) $errors['finance_transaction_id'] = $error;
            else $resolved['finance_id'] = $finance_id;
        }
    } elseif ($values['assistance_form'] === 'in_kind') {
        if ($values['finance_transaction_id'] !== '') $errors['finance_transaction_id'] = 'Only cash assistance is linked to a disbursement.';
        if (!$limited) {
            foreach ($values['lines'] as $line) {
                $item_id = filter_var($line['item_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $quantity = filter_var($line['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
                if (!$item_id || $quantity === false) { $errors['items'] = 'Enter a whole-number quantity of at least 1 for each ticked item.'; continue; }
                $resolved['wanted'][$item_id] = ($resolved['wanted'][$item_id] ?? 0) + $quantity;
            }
            if (count(is_array($input['item_id'] ?? null) ? $input['item_id'] : []) > ASSISTANCE_MAX_LINES) $errors['items'] = 'Tick up to ' . ASSISTANCE_MAX_LINES . ' items for one record.';
            if ($resolved['wanted'] === [] && !isset($errors['items'])) $errors['items'] = 'Tick at least one item and enter its quantity.';
            if (!isset($errors['items'])) {
                $known = array_column(assistance_plannable_items($connection), null, 'id');
                // Items already on a Scheduled record may stay even if Inventory now marks them for something else.
                $had = $existing !== null ? array_map('intval', array_column(assistance_items($connection, (int) $existing['id']), 'item_id')) : [];
                $wanted_use = assistance_category_canonical($values['assistance_type']);
                foreach ($resolved['wanted'] as $item_id => $quantity) {
                    if (!isset($known[$item_id])) { $errors['items'] = 'Select items from the Inventory list.'; break; }
                    $use = $known[$item_id]['assistance_use'];
                    if ($use !== null && $use !== $wanted_use && !in_array((int) $item_id, $had, true) && !isset($errors['assistance_type'])) {
                        $errors['items'] = $use === 'none'
                            ? $known[$item_id]['name'] . ' is marked "Not for assistance" in Inventory. Choose another item.'
                            : $known[$item_id]['name'] . ' is marked for ' . (inventory_assistance_uses()[$use] ?? $use) . ' in Inventory. Choose an item for ' . str_replace(' Assistance', '', assistance_category_label($values['assistance_type'])) . ', or change the category.';
                        break;
                    }
                    if ($values['record_as'] === 'given' && $quantity > (int) $known[$item_id]['quantity']) { $errors['items'] = 'Only ' . number_format((int) $known[$item_id]['quantity']) . ' ' . $known[$item_id]['unit'] . ' of ' . $known[$item_id]['name'] . ' are on hand.'; break; }
                }
            }
        }
    }

    // Dates and receiver
    $date = disaster_valid_date($values['given_on']);
    $today = new DateTimeImmutable('today');
    if ($date === null) $errors['given_on'] = 'Enter a valid date.';
    elseif ($values['record_as'] === 'given' && $date > $today) $errors['given_on'] = 'The date given cannot be in the future. Record it as Scheduled instead.';
    elseif ($values['record_as'] === 'scheduled' && $date > $today->modify('+1 year')) $errors['given_on'] = 'Schedule it within the next year.';
    elseif ($date < $today->modify('-1 year') && ($existing === null || $values['given_on'] !== (string) $existing['given_on'])) $errors['given_on'] = 'Enter a date within the past year.';
    if (!$group && ($values['record_as'] === 'given' || $values['received_by'] !== '')) {
        if ($error = disaster_person_name_error($values['received_by'], $values['record_as'] === 'given', 'name of the person who received the assistance')) $errors['received_by'] = $error;
    }
    if (!$group && !isset($errors['received_by']) && $resolved['beneficiary'] !== null && ($error = assistance_receiver_error($connection, $values['beneficiary_type'], (int) $resolved['beneficiary']['id'], $resolved['name'], $values['received_by'], $values['receiver_relationship'])) !== null) $errors['receiver_relationship'] = $error;
    if (!$group && $values['receiver_relationship'] !== '' && (mb_strlen($values['receiver_relationship']) > 60 || !preg_match("/^\p{L}[\p{L}\p{M}\s.,'\-\/]*$/u", $values['receiver_relationship']))) $errors['receiver_relationship'] = 'Enter the relationship in words (up to 60 characters), e.g. Daughter.';
    if ($values['document_no'] !== '' && (mb_strlen($values['document_no']) > 60 || !preg_match('/^[\p{L}0-9][\p{L}0-9 .\/#\-]*$/u', $values['document_no']))) $errors['document_no'] = 'Enter the slip or voucher no. with up to 60 letters, numbers, spaces, dots, slashes, # or dashes.';
    if (mb_strlen($values['remarks']) > 500) $errors['remarks'] = 'Keep the remarks to 500 characters.';

    // Same beneficiary again (not void): same incident, or same purpose when no incident. Checked for a new record, and
    // for a Scheduled record whose beneficiary, incident or purpose was changed (the record itself is left out).
    $self = $existing !== null ? (int) $existing['id'] : 0;
    $check = $existing === null || ($existing['status'] === 'scheduled' && (
        $values['beneficiary_type'] !== (string) $existing['beneficiary_type']
        || ($resolved['beneficiary'] !== null && (int) $resolved['beneficiary']['id'] !== (int) ($values['beneficiary_type'] === 'household' ? $existing['household_id'] : $existing['resident_id']))
        || (string) ($resolved['incident_id'] ?? '') !== (string) ($existing['incident_id'] ?? '')
        || ($resolved['incident_id'] === null && $values['purpose'] !== (string) $existing['purpose'])));
    if ($check && $resolved['beneficiary'] !== null && !isset($errors['purpose'])) {
        $column = $values['beneficiary_type'] === 'household' ? 'household_id' : 'resident_id';
        $match = $resolved['incident_id'] !== null ? 'incident_id = :match' : 'incident_id IS NULL AND purpose = :match';
        $statement = $connection->prepare("SELECT reference_no, given_on, status, received_by FROM assistance_distributions WHERE $column = :beneficiary AND $match AND status <> 'void' AND id <> :self ORDER BY given_on, id");
        $statement->execute(['beneficiary' => $resolved['beneficiary']['id'], 'match' => $resolved['incident_id'] ?? $values['purpose'], 'self' => $self]);
        $previous = $statement->fetchAll();
        // A household whose current member already received it on their own (the same rule as "Households not yet
        // served"): a warning to confirm, not a block, because a member's own assistance may be separate from the family's.
        $members_served = [];
        if ($previous === [] && $values['beneficiary_type'] === 'household') {
            $statement = $connection->prepare("SELECT a.reference_no, a.given_on, a.status, a.received_by, m.first_name, m.middle_name, m.last_name, m.suffix FROM assistance_distributions a INNER JOIN resident_households rh ON rh.resident_id = a.resident_id AND rh.household_id = :household AND rh.is_primary = 1 AND rh.left_at IS NULL INNER JOIN residents m ON m.id = a.resident_id WHERE a.$match AND a.status <> 'void' AND a.id <> :self ORDER BY a.given_on, a.id");
            $statement->execute(['household' => $resolved['beneficiary']['id'], 'match' => $resolved['incident_id'] ?? $values['purpose'], 'self' => $self]);
            $members_served = $statement->fetchAll();
        }
        if ($members_served !== [] && !$values['confirm_duplicate']) $errors['confirm_duplicate'] = 'A member of ' . $resolved['name'] . ' already has assistance ' . ($resolved['incident_id'] !== null ? 'for this incident' : 'for the same purpose') . ' (' . implode(', ', array_map(static fn (array $p): string => residents_full_name($p) . ': ' . $p['reference_no'] . ' on ' . disaster_format_date($p['given_on']), $members_served)) . '). Tick the box to record it for the household too.';
        // A household claims once per incident (or per purpose when there is no incident): no override. A resident may get
        // more than one (for example their own and their household's), so for residents it stays a warning to confirm.
        if ($previous !== [] && $values['beneficiary_type'] === 'household') $errors['beneficiary'] = 'Already Claimed: ' . $resolved['name'] . ' ' . assistance_claim_text($previous[0]) . ($resolved['incident_id'] !== null ? ' for this incident' : ' for the same purpose') . '. A household can claim only once.';
        elseif ($previous !== [] && !$values['confirm_duplicate']) $errors['confirm_duplicate'] = $resolved['name'] . ' already has assistance ' . ($resolved['incident_id'] !== null ? 'for this incident' : 'for the same purpose') . ' (' . implode(', ', array_map(static fn (array $p): string => $p['reference_no'] . ' on ' . disaster_format_date($p['given_on']), $previous)) . '). Tick the box to record it again anyway.';
    }
    return ['values' => $values, 'errors' => $errors, 'resolved' => $resolved];
}

function assistance_next_reference(PDO $connection): array
{
    $year = (int) date('Y');
    $statement = $connection->prepare('SELECT COALESCE(MAX(ref_seq), 0) FROM assistance_distributions WHERE ref_year = :year FOR UPDATE');
    $statement->execute(['year' => $year]);
    $seq = (int) $statement->fetchColumn() + 1;
    return ['reference_no' => sprintf('AST-%d-%04d', $year, $seq), 'ref_year' => $year, 'ref_seq' => $seq];
}

// Inserts ONE record inside the caller's transaction (Given: stock deducted now; Scheduled: items planned only).
// $beneficiary = ['type' => resident|household, 'id', 'name', 'groups' => [...]]. Returns ['id', 'reference', 'given'].
function assistance_insert_record(PDO $connection, array $values, array $resolved, array $beneficiary, string $received, ?string $relationship, ?int $payout_id = null): array
{
    $reference = assistance_next_reference($connection);
    $user = current_user()['id'];
    $household = $beneficiary['type'] === 'household';
    $params = ['reference' => $reference['reference_no'], 'year' => $reference['ref_year'], 'seq' => $reference['ref_seq'], 'type' => $beneficiary['type'], 'resident' => $household ? null : $beneficiary['id'], 'household' => $household ? $beneficiary['id'] : null, 'groups' => implode(',', $beneficiary['groups']), 'incident' => $resolved['incident_id'], 'category' => $values['assistance_type'], 'form' => $values['assistance_form'], 'source' => $values['source'], 'source_details' => $values['source_details'] === '' ? null : $values['source_details'], 'purpose' => $values['purpose'], 'cash' => $values['assistance_form'] === 'cash' ? $resolved['cash'] : null, 'finance' => $resolved['finance_id'], 'status' => $values['record_as'], 'received' => $received, 'relationship' => $relationship, 'document' => $values['document_no'] === '' ? null : $values['document_no'], 'date' => $values['given_on'], 'remarks' => $values['remarks'] === '' ? null : $values['remarks'], 'user' => $user, 'user2' => $user];
    if (assistance_payouts_ready($connection)) {
        // Released by: the user recording it as Given now (a Scheduled record gets it when marked as Given).
        $given = $values['record_as'] === 'given';
        $connection->prepare('INSERT INTO assistance_distributions (reference_no, ref_year, ref_seq, beneficiary_type, resident_id, household_id, priority_groups, incident_id, payout_id, assistance_type, assistance_form, source, source_details, purpose, cash_amount, finance_transaction_id, status, received_by, receiver_relationship, given_by, given_at, document_no, given_on, remarks, created_by, updated_by) VALUES (:reference, :year, :seq, :type, :resident, :household, :groups, :incident, :payout, :category, :form, :source, :source_details, :purpose, :cash, :finance, :status, :received, :relationship, :given_by, ' . ($given ? 'NOW()' : 'NULL') . ', :document, :date, :remarks, :user, :user2)')
            ->execute($params + ['payout' => $payout_id, 'given_by' => $given ? $user : null]);
    } else {
        $connection->prepare('INSERT INTO assistance_distributions (reference_no, ref_year, ref_seq, beneficiary_type, resident_id, household_id, priority_groups, incident_id, assistance_type, assistance_form, source, source_details, purpose, cash_amount, finance_transaction_id, status, received_by, receiver_relationship, document_no, given_on, remarks, created_by, updated_by) VALUES (:reference, :year, :seq, :type, :resident, :household, :groups, :incident, :category, :form, :source, :source_details, :purpose, :cash, :finance, :status, :received, :relationship, :document, :date, :remarks, :user, :user2)')
            ->execute($params);
    }
    $id = (int) $connection->lastInsertId();
    $given = $values['assistance_form'] === 'cash' ? [assistance_peso($resolved['cash']) . ' cash'] : [];
    if ($values['assistance_form'] === 'in_kind') {
        if ($values['record_as'] === 'given') {
            $given = assistance_issue_items($connection, $id, $resolved['wanted'], $reference['reference_no'], $beneficiary['name'], $values['purpose'], false);
        } else {
            $known = array_column(assistance_plannable_items($connection), null, 'id');
            $insert = $connection->prepare('INSERT INTO assistance_items (distribution_id, item_id, quantity, unit) VALUES (:distribution, :item, :quantity, :unit)');
            foreach ($resolved['wanted'] as $item_id => $quantity) { $insert->execute(['distribution' => $id, 'item' => $item_id, 'quantity' => $quantity, 'unit' => $known[$item_id]['unit']]); $given[] = $quantity . ' ' . $known[$item_id]['unit'] . ' ' . $known[$item_id]['name']; }
        }
    }
    residents_audit($connection, 'assistance', $id, $values['record_as'] === 'given' ? 'assistance_given' : 'assistance_scheduled', ['reference' => $reference['reference_no'], 'name' => $beneficiary['name'], 'category' => assistance_category_label($values['assistance_type']), 'form' => $values['assistance_form'], 'given' => implode(', ', $given), 'source' => assistance_sources()[$values['source']], 'incident_id' => $resolved['incident_id'], 'group' => $beneficiary['group_label'] ?? null, 'repeat' => $values['confirm_duplicate'] ? 'yes' : 'no']);
    if ($resolved['finance_id'] !== null) residents_audit($connection, 'assistance', $id, 'assistance_finance_linked', ['reference' => $reference['reference_no'], 'finance_reference' => assistance_finance_reference($connection, $resolved['finance_id'])]);
    return ['id' => $id, 'reference' => $reference['reference_no'], 'given' => $given];
}

// Runs $work in a transaction; retries when two users took the same AST number at the same moment (duplicate key).
function assistance_transaction(PDO $connection, callable $work, array $values): array
{
    for ($attempt = 1; ; $attempt++) {
        $connection->beginTransaction();
        try {
            $result = $work();
            $connection->commit();
            return $result;
        } catch (DomainException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            [$field, $message] = explode('|', $exception->getMessage(), 2);
            return ['errors' => [$field => $message], 'values' => $values];
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            if ($attempt < 3 && ($exception->errorInfo[1] ?? 0) === 1062) continue;
            throw $exception;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }
}

// Creates a record for one resident or household, or — when a payout group is chosen (All residents, All households,
// PWD, Solo Parent, Senior Citizens) — one Scheduled record for EVERY resident or household in it (in the chosen Purok
// or all Puroks). Returns ['id', 'message'], ['redirect', 'message'] (group) or ['errors', 'values'].
function assistance_create(PDO $connection, array $input): array
{
    $chosen = assistance_input($input);
    $choice = $chosen['beneficiary_choice'];
    if (array_key_exists($choice, assistance_payout_groups())) return assistance_create_group($connection, $input, $choice);
    // Household or Individual with two or more ticked (a fire in one Purok, educational assistance for some students):
    // one payout of Scheduled records, for the households or residents selected. One ticked is the usual single record.
    if (in_array($choice, ['household', 'resident'], true) && count($chosen['selected_ids']) > 1) return assistance_create_group($connection, $input, $choice === 'household' ? 'households' : 'all', true);
    if ($choice === 'group') {
        $checked = assistance_validate($connection, $input, null, true);
        return ['errors' => ['beneficiary' => 'Select the group that receives it.'] + $checked['errors'], 'values' => $checked['values']];
    }
    $checked = assistance_validate($connection, $input);
    if ($checked['errors'] !== []) return ['errors' => $checked['errors'], 'values' => $checked['values']];
    $values = $checked['values'];
    $resolved = $checked['resolved'];
    return assistance_transaction($connection, static function () use ($connection, $values, $resolved): array {
        if ($resolved['finance_id'] !== null && ($error = assistance_finance_error($connection, $resolved['finance_id'], (string) $resolved['cash'], null, true)) !== null) throw new DomainException('finance_transaction_id|' . $error);
        $beneficiary = ['type' => $values['beneficiary_type'], 'id' => (int) $resolved['beneficiary']['id'], 'name' => $resolved['name'], 'groups' => $resolved['groups']];
        $record = assistance_insert_record($connection, $values, $resolved, $beneficiary, $values['received_by'], $values['receiver_relationship'] === '' ? null : $values['receiver_relationship']);
        return ['id' => $record['id'], 'message' => $record['reference'] . ': ' . implode(', ', $record['given']) . ($values['record_as'] === 'given' ? ' given to ' : ' scheduled for ') . $resolved['name'] . '.' . ($values['assistance_form'] === 'in_kind' && $values['record_as'] === 'given' ? ' Inventory stock was updated.' : '')];
    }, $values);
}

// Recipients of a payout group, in one Purok or all: active residents (all; PWD / Solo Parent from the profile; Senior
// Citizens 60+ from the birth date; an added sector such as 4P's from its members), A–Z — or, for All households, the open households with current active members.
function assistance_group_recipients(PDO $connection, string $group, string $purok): array
{
    if ($group === 'households') return assistance_household_recipients($connection, $purok);
    $params = $purok === 'all' ? [] : ['purok' => $purok];
    $sector = assistance_sector_id($group);
    $flag = $sector !== null
        ? ' AND EXISTS (SELECT 1 FROM resident_sector_members sm WHERE sm.resident_id = residents.id AND sm.sector_id = :sector)'
        : (['pwd' => ' AND is_pwd = 1', 'solo_parent' => ' AND is_solo_parent = 1', 'senior' => ' AND birth_date IS NOT NULL AND birth_date <= :senior'][$group] ?? '');
    if ($group === 'senior') $params['senior'] = assistance_senior_cutoff();
    if ($sector !== null) $params['sector'] = $sector;
    $statement = $connection->prepare("SELECT id, first_name, middle_name, last_name, suffix, birth_date, purok, is_pwd, is_solo_parent FROM residents WHERE status = 'active'$flag" . ($purok === 'all' ? '' : ' AND purok = :purok') . ' ORDER BY last_name, first_name, id');
    $statement->execute($params);
    return $statement->fetchAll();
}

// Open households with current active members (the same rule as choosing one household), by Purok and number.
function assistance_household_recipients(PDO $connection, string $purok): array
{
    $open = residents_household_lifecycle_ready($connection) ? ' AND h.closed_at IS NULL' : '';
    $statement = $connection->prepare(assistance_household_columns($connection) . " FROM households h LEFT JOIN residents hr ON hr.id = h.household_head_resident_id WHERE EXISTS (SELECT 1 FROM resident_households rx INNER JOIN residents mx ON mx.id = rx.resident_id WHERE rx.household_id = h.id AND rx.left_at IS NULL AND mx.status = 'active')$open" . ($purok === 'all' ? '' : ' AND h.purok = :purok') . ' ORDER BY h.purok, h.household_no, h.id');
    $statement->execute(['senior' => assistance_senior_cutoff()] + ($purok === 'all' ? [] : ['purok' => $purok]));
    return $statement->fetchAll();
}

// Word used in messages for a payout group ("all 12 PWD in Purok 1").
function assistance_group_noun(string $group): string
{
    return ['all' => 'residents', 'households' => 'households', 'senior' => 'Senior Citizens'][$group] ?? assistance_priority_groups()[$group] ?? assistance_sector_groups()[$group] ?? 'residents';
}

// A payout group: the same assistance for everyone in it — one SCHEDULED record each (a payout list). Nothing is deducted
// and nobody is recorded as having received it yet: each one is marked as Given on the Claim List when they (or a
// representative) claim it, and only then are the items deducted from stock. After the payouts migration the records
// are kept together as one payout (PAY-…), with its progress, Distribution Sheet, proof files and Close Payout.
// All households: a household claims once per incident (or purpose), so households that already have it are left out.
// $chosen: Household or Individual with several ticked (from any Purok); they are checked against all open households
// or active residents, and the payout is for their Purok when they are all in one.
function assistance_create_group(PDO $connection, array $input, string $group, bool $chosen = false): array
{
    $input['record_as'] = 'scheduled';
    $checked = assistance_validate($connection, $input, null, true);
    $values = $checked['values'];
    $resolved = $checked['resolved'];
    $errors = $checked['errors'];
    $households = $group === 'households';
    $label = assistance_group_noun($group);
    $purok = $chosen ? 'all' : $values['group_purok'];
    if ($purok !== 'all' && !in_array($purok, disaster_vulnerable_puroks($connection), true)) $errors['beneficiary'] = 'Select a Purok, or All Puroks.';
    $recipients = isset($errors['beneficiary']) ? [] : assistance_group_recipients($connection, $group, $purok);
    $picked = $chosen || $values['group_pick'] === 'selected';
    // An incident chosen: only the Puroks it affected (its Affected areas in Disaster Management) receive it. The whole
    // barangay, or an incident at a place only, limits nothing.
    $incident_id = $resolved['incident_id'] !== null ? (int) $resolved['incident_id'] : null;
    $affected = $incident_id !== null ? (assistance_incident_puroks($connection, [$incident_id])[$incident_id] ?? []) : [];
    $area_only = $affected !== [] && $affected !== ['all'] ? $affected : null;
    $area_names = $area_only !== null ? implode(', ', array_map('residents_purok_label', $area_only)) : '';
    if ($area_only !== null && !isset($errors['beneficiary'])) {
        if ($purok !== 'all' && !in_array($purok, $area_only, true)) $errors['beneficiary'] = residents_purok_label($purok) . ' is not an affected area of this incident (' . $area_names . '). Choose an affected Purok, or change the incident.';
        else {
            $inside = static fn (array $r): bool => in_array((string) $r['purok'], $area_only, true);
            if ($picked) {
                $wanted = array_flip($values['selected_ids']);
                $outside = count(array_filter($recipients, static fn (array $r): bool => isset($wanted[(int) $r['id']]) && !$inside($r)));
                if ($outside > 0) $errors['beneficiary'] = $outside . ' of the selected ' . ($chosen ? ($households ? 'households' : 'residents') : 'names') . ' ' . ($outside === 1 ? 'is' : 'are') . ' outside the affected area of this incident (' . $area_names . '). Untick them, or change the incident.';
            }
            $recipients = array_values(array_filter($recipients, $inside));
            if ($purok === 'all' && count($area_only) === 1) $purok = $area_only[0];
        }
    }
    $place = $purok === 'all' ? ($area_only !== null ? $area_names : 'the barangay') : residents_purok_label($purok);
    if (!isset($errors['beneficiary']) && $recipients === []) $errors['beneficiary'] = match ($group) {
        'all' => 'There are no active residents in ' . $place . '.',
        'households' => 'There are no open households with active members in ' . $place . '.',
        'senior' => 'No active residents aged ' . ASSISTANCE_SENIOR_AGE . ' or above are recorded in ' . $place . '. Check the birth dates on the resident profiles.',
        default => 'No active residents are recorded as ' . $label . ' in ' . $place . '. Tick ' . $label . ' under Sector on the resident profiles first.',
    };
    // Only the names ticked (educational assistance and other assistance for some of the group): each must still be
    // in the group and Purok chosen.
    if ($picked && !isset($errors['beneficiary']) && $recipients !== []) {
        if ($values['selected_ids'] === []) $errors['beneficiary'] = 'Tick the names that receive it, or choose Everyone in the group.';
        else {
            $wanted = array_flip($values['selected_ids']);
            $kept = array_values(array_filter($recipients, static fn (array $r): bool => isset($wanted[(int) $r['id']])));
            $missing = count($values['selected_ids']) - count($kept);
            if ($missing > 0) $errors['beneficiary'] = $chosen
                ? ($households
                    ? $missing . ' of the selected households ' . ($missing === 1 ? 'is' : 'are') . ' closed or no longer have active members. Check the list and tick the households again.'
                    : $missing . ' of the selected residents ' . ($missing === 1 ? 'is' : 'are') . ' no longer active. Check the list and tick the residents again.')
                : $missing . ' of the selected ' . ($missing === 1 ? 'name is' : 'names are') . ' no longer in ' . $label . ' in ' . $place . '. Check the list and tick the names again.';
            $recipients = $kept;
        }
    }
    // Households or residents ticked one by one: the payout is for their Purok when they are all in one.
    if ($chosen && $recipients !== []) {
        $puroks = array_values(array_unique(array_map(static fn (array $h): string => (string) $h['purok'], $recipients)));
        if (count($puroks) === 1 && in_array($puroks[0], disaster_vulnerable_puroks($connection), true)) {
            $purok = $puroks[0];
            $place = residents_purok_label($purok);
        }
    }
    $match = $resolved['incident_id'] !== null ? 'incident_id = :match' : 'incident_id IS NULL AND purpose = :match';
    $for = $resolved['incident_id'] !== null ? 'for this incident' : 'for the same purpose';
    $left_out = 0;
    if ($households && $recipients !== [] && !isset($errors['purpose'])) {
        $statement = $connection->prepare("SELECT DISTINCT household_id FROM assistance_distributions WHERE household_id IS NOT NULL AND $match AND status <> 'void'");
        $statement->execute(['match' => $resolved['incident_id'] ?? $values['purpose']]);
        $claimed = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        $before = count($recipients);
        $recipients = array_values(array_filter($recipients, static fn (array $h): bool => !in_array((int) $h['id'], $claimed, true)));
        $left_out = $before - count($recipients);
        if ($recipients === []) $errors['beneficiary'] = ($picked ? 'Every selected household' : 'Every household in ' . $place) . ' already has assistance ' . $for . '. A household can claim only once.';
    }
    $count = count($recipients);
    // All residents includes children: shown and confirmed before the payout list is made.
    // (Residents ticked one by one were chosen on purpose, children included: no confirmation.)
    $minors = $group === 'all' && !$chosen ? count(array_filter($recipients, static fn (array $r): bool => ($age = residents_age($r['birth_date'])) !== null && $age < 18)) : 0;
    if ($minors > 0 && !$values['confirm_minors']) $errors['confirm_minors'] = $minors . ' of the ' . $count . ' residents in ' . $place . ' are below 18 years old (children). Tick the box to include them, or choose All households or a priority group instead.';
    $total_cash = $resolved['cash'] !== null ? number_format(assistance_cents($resolved['cash']) * $count / 100, 2, '.', '') : null;
    if ($count > 0 && $resolved['finance_id'] !== null && !isset($errors['finance_transaction_id']) && ($error = assistance_finance_error($connection, $resolved['finance_id'], (string) $total_cash, null)) !== null) $errors['finance_transaction_id'] = 'The total for ' . $count . ' ' . $label . ' is ' . assistance_peso($total_cash) . '. ' . $error;
    if ($count > 0 && !isset($errors['purpose'])) {
        $ids = implode(',', array_map(static fn (array $r): int => (int) $r['id'], $recipients));
        if ($households) {
            // A current member already received it on their own (the same rule as for one household): confirm first.
            $statement = $connection->prepare("SELECT DISTINCT rh.household_id FROM assistance_distributions a INNER JOIN resident_households rh ON rh.resident_id = a.resident_id AND rh.is_primary = 1 AND rh.left_at IS NULL WHERE rh.household_id IN ($ids) AND a.$match AND a.status <> 'void'");
            $statement->execute(['match' => $resolved['incident_id'] ?? $values['purpose']]);
            $already = count($statement->fetchAll(PDO::FETCH_COLUMN));
            if ($already > 0 && !$values['confirm_duplicate']) $errors['confirm_duplicate'] = $already . ' of the ' . $count . ' households have a member who already received assistance ' . $for . ' on their own. Tick the box to include these households too.';
        } else {
            $statement = $connection->prepare("SELECT DISTINCT resident_id FROM assistance_distributions WHERE resident_id IN ($ids) AND $match AND status <> 'void'");
            $statement->execute(['match' => $resolved['incident_id'] ?? $values['purpose']]);
            $already = count($statement->fetchAll(PDO::FETCH_COLUMN));
            if ($already > 0 && !$values['confirm_duplicate']) $errors['confirm_duplicate'] = $already . ' of the ' . $count . ' ' . $label . ' already have assistance ' . $for . '. Tick the box to give it to all ' . $count . ' again anyway.';
        }
    }
    if ($errors !== []) return ['errors' => $errors, 'values' => $values];
    if ($chosen) $values['group_pick'] = 'selected';   // the payout lists only the households or residents ticked

    return assistance_transaction($connection, static function () use ($connection, $values, $resolved, $recipients, $label, $count, $total_cash, $place, $group, $purok, $households, $left_out, $picked): array {
        if ($resolved['finance_id'] !== null && ($error = assistance_finance_error($connection, $resolved['finance_id'], (string) $total_cash, null, true)) !== null) throw new DomainException('finance_transaction_id|' . $error);
        $payout = assistance_payouts_ready($connection) ? assistance_insert_payout($connection, $values, $resolved, $group, $purok, $count) : null;
        $references = [];
        foreach ($recipients as $recipient) {
            $name = $households ? assistance_household_label($recipient) : residents_full_name($recipient);
            $beneficiary = ['type' => $households ? 'household' : 'resident', 'id' => (int) $recipient['id'], 'name' => $name, 'groups' => assistance_beneficiary_groups($households ? 'household' : 'resident', $recipient), 'group_label' => $label];
            try {
                $record = assistance_insert_record($connection, $values, $resolved, $beneficiary, '', null, $payout['id'] ?? null);
            } catch (DomainException $exception) {
                throw new DomainException('items|' . explode('|', $exception->getMessage(), 2)[1] . ' (while giving to ' . $name . '; nothing was recorded)');
            }
            $references[] = $record['reference'];
        }
        $each = $values['assistance_form'] === 'cash' ? assistance_peso($resolved['cash']) . ' each (' . assistance_peso($total_cash) . ' total)' : 'the same items each';
        $message = ($payout !== null ? $payout['payout_no'] . ': s' : 'S') . 'cheduled for ' . ($picked ? $count . ' selected ' : 'all ' . $count . ' ') . $label . ' in ' . $place . ': ' . $each . '. References ' . $references[0] . ($count > 1 ? ' to ' . end($references) : '') . '.'
            . ($left_out > 0 ? ' ' . $left_out . ' household' . ($left_out === 1 ? '' : 's') . ' that already had it ' . ($resolved['incident_id'] !== null ? 'for this incident' : 'for this purpose') . ' were left out.' : '')
            . ' Mark each one as Given on the Claim List when they claim it' . ($values['assistance_form'] === 'in_kind' ? '; the items are deducted from stock then.' : '.');
        return ['redirect' => $payout !== null ? 'assistance_payout.php?id=' . $payout['id'] : 'assistance_claims.php?q=' . rawurlencode(mb_substr($values['purpose'], 0, 100)), 'message' => $message];
    }, $values);
}

// ── Payouts ─────────────────────────────────────────────────────────────────────

function assistance_next_payout_no(PDO $connection): array
{
    $year = (int) date('Y');
    $statement = $connection->prepare('SELECT COALESCE(MAX(ref_seq), 0) FROM assistance_payouts WHERE ref_year = :year FOR UPDATE');
    $statement->execute(['year' => $year]);
    $seq = (int) $statement->fetchColumn() + 1;
    return ['payout_no' => sprintf('PAY-%d-%04d', $year, $seq), 'ref_year' => $year, 'ref_seq' => $seq];
}

// Inserts the payout (inside the caller's transaction). Returns ['id', 'payout_no'].
function assistance_insert_payout(PDO $connection, array $values, array $resolved, string $group, string $purok, int $count): array
{
    $number = assistance_next_payout_no($connection);
    $sector = assistance_sector_id($group);
    $connection->prepare('INSERT INTO assistance_payouts (payout_no, ref_year, ref_seq, title, recipient_group, sector_id, recipient_mode, purok, incident_id, assistance_type, assistance_form, cash_amount, source, scheduled_on, created_by) VALUES (:no, :year, :seq, :title, :grp, :sector, :mode, :purok, :incident, :category, :form, :cash, :source, :date, :user)')
        ->execute(['no' => $number['payout_no'], 'year' => $number['ref_year'], 'seq' => $number['ref_seq'], 'title' => $values['purpose'], 'grp' => $sector !== null ? 'sector' : $group, 'sector' => $sector, 'mode' => $values['group_pick'], 'purok' => $purok === 'all' ? null : $purok, 'incident' => $resolved['incident_id'], 'category' => $values['assistance_type'], 'form' => $values['assistance_form'], 'cash' => $values['assistance_form'] === 'cash' ? $resolved['cash'] : null, 'source' => $values['source'], 'date' => $values['given_on'], 'user' => current_user()['id']]);
    $id = (int) $connection->lastInsertId();
    residents_audit($connection, 'assistance_payout', $id, 'assistance_payout_created', ['payout' => $number['payout_no'], 'title' => $values['purpose'], 'group' => (assistance_payout_groups()[$group] ?? $group) . ($values['group_pick'] === 'selected' ? ' (selected names)' : ''), 'purok' => $purok === 'all' ? 'All Puroks' : residents_purok_label($purok), 'recipients' => $count]);
    return ['id' => $id, 'payout_no' => $number['payout_no']];
}

function assistance_payout_select(): string
{
    return 'SELECT p.*, d.reference_no AS incident_reference, d.title AS incident_title, cu.name AS created_by_name, xu.name AS closed_by_name FROM assistance_payouts p LEFT JOIN drr_records d ON d.id = p.incident_id LEFT JOIN users cu ON cu.id = p.created_by LEFT JOIN users xu ON xu.id = p.closed_by';
}

function assistance_payout_find(PDO $connection, int $id, bool $lock = false): ?array
{
    $statement = $connection->prepare(assistance_payout_select() . ' WHERE p.id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

// The Treasurer never sees a payout for Medical or Medicine Assistance.
function assistance_payout_visible(array $payout): bool
{
    return !assistance_hide_health() || !in_array((string) $payout['assistance_type'], assistance_health_categories(), true);
}

function assistance_payout_hidden_sql(string $alias = 'p'): string
{
    return assistance_hide_health() ? " AND $alias.assistance_type NOT IN ('medical', 'medicine')" : '';
}

// Progress of payouts: records, given, waiting (scheduled), unclaimed (void) and cash, keyed by payout id.
function assistance_payout_progress(PDO $connection, array $payout_ids): array
{
    $payout_ids = array_values(array_unique(array_map('intval', $payout_ids)));
    if ($payout_ids === []) return [];
    $ids = implode(',', $payout_ids);
    $rows = $connection->query("SELECT payout_id, COUNT(*) AS records, SUM(status = 'given') AS given, SUM(status = 'scheduled') AS waiting, SUM(status = 'void') AS void, COALESCE(SUM(IF(status = 'given', cash_amount, 0)), 0) AS cash_given, COALESCE(SUM(IF(status <> 'void', cash_amount, 0)), 0) AS cash_planned FROM assistance_distributions WHERE payout_id IN ($ids) GROUP BY payout_id")->fetchAll();
    $progress = [];
    foreach ($rows as $row) $progress[(int) $row['payout_id']] = $row;
    return $progress;
}

function assistance_payout_status_badge(string $status): string
{
    return '<span class="resident-status resident-status-' . ($status === 'open' ? 'pending' : 'inactive') . '">' . e(assistance_payout_statuses()[$status] ?? ucfirst($status)) . '</span>';
}

// "12 of 20 claimed" with a bar (void / not claimed records are not counted).
function assistance_payout_meter(int $given, int $recipients): string
{
    $percent = $recipients > 0 ? (int) floor($given * 100 / $recipients) : 0;
    return '<span class="ast-meter" role="img" aria-label="' . e($given . ' of ' . $recipients . ' claimed') . '"><span class="ast-meter-bar"><span style="width: ' . $percent . '%"></span></span><span class="ast-meter-text">' . e(number_format($given) . ' of ' . number_format($recipients) . ' claimed') . '</span></span>';
}

// Close Payout: every record not claimed yet (Scheduled) becomes Void with the reason; nothing was deducted for them,
// so no stock moves. The payout and its records are kept. Throws RuntimeException.
function assistance_close_payout(PDO $connection, int $id, string $reason): string
{
    $reason = residents_collapse($reason);
    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) throw new RuntimeException('Give the reason for closing the payout (5 to 200 characters), e.g. Payout period ended.');
    $connection->beginTransaction();
    try {
        $payout = assistance_payout_find($connection, $id, true);
        if ($payout === null) throw new RuntimeException('The payout no longer exists.');
        if ($payout['status'] === 'closed') throw new RuntimeException($payout['payout_no'] . ' is already closed.');
        $statement = $connection->prepare("SELECT id, reference_no FROM assistance_distributions WHERE payout_id = :id AND status = 'scheduled' ORDER BY id FOR UPDATE");
        $statement->execute(['id' => $id]);
        $waiting = $statement->fetchAll();
        $user = current_user()['id'];
        $void = $connection->prepare("UPDATE assistance_distributions SET status = 'void', archived_at = NOW(), archived_by = :user, archive_reason = :reason, updated_by = :user2 WHERE id = :id AND status = 'scheduled'");
        $record_reason = mb_substr('Not claimed (' . $payout['payout_no'] . ' closed): ' . $reason, 0, 255);
        foreach ($waiting as $row) {
            $void->execute(['user' => $user, 'user2' => $user, 'reason' => $record_reason, 'id' => $row['id']]);
            residents_audit($connection, 'assistance', (int) $row['id'], 'assistance_voided', ['reference' => $row['reference_no'], 'status_from' => 'scheduled', 'reason' => $record_reason, 'items_returned' => 0]);
        }
        $connection->prepare("UPDATE assistance_payouts SET status = 'closed', closed_at = NOW(), closed_by = :user, close_reason = :reason WHERE id = :id")->execute(['user' => $user, 'reason' => $reason, 'id' => $id]);
        residents_audit($connection, 'assistance_payout', $id, 'assistance_payout_closed', ['payout' => $payout['payout_no'], 'reason' => $reason, 'unclaimed_voided' => count($waiting)]);
        $connection->commit();
        return $payout['payout_no'] . ' is now closed.' . (count($waiting) > 0 ? ' ' . count($waiting) . ' record' . (count($waiting) === 1 ? ' that was' : 's that were') . ' not claimed ' . (count($waiting) === 1 ? 'is' : 'are') . ' now Void (kept on record).' : ' Everyone had claimed it.');
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        throw $exception;
    }
}

// ── Proof files (storage/assistance, served by assistance_file.php) ─────────────

function assistance_file_root(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'assistance';
}

function assistance_file_types(): array
{
    return ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
}

// Validates an uploaded photo or PDF scan (size and real type checked on the server) and stores it under a random name.
function assistance_store_file(array $file): array
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose the photo or scan to upload.');
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('The file is larger than 10 MB.');
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) throw new RuntimeException('The file could not be uploaded. Please try again.');
    $path = (string) $file['tmp_name'];
    $size = (int) filesize($path);
    if ($size < 1 || $size > ASSISTANCE_FILE_MAX_BYTES) throw new RuntimeException('The file is larger than 10 MB.');
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $extension = assistance_file_types()[$mime] ?? null;
    if ($extension === null) throw new RuntimeException('Upload a JPG, PNG or WebP photo, or a PDF scan.');
    if ($extension === 'pdf' ? (string) file_get_contents($path, false, null, 0, 5) !== '%PDF-' : @getimagesize($path) === false) throw new RuntimeException('The file could not be read. Upload a clear photo or PDF scan.');
    $directory = assistance_file_root();
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('The upload folder could not be prepared.');
    $name = bin2hex(random_bytes(16)) . '.' . $extension;
    if (!move_uploaded_file($path, $directory . DIRECTORY_SEPARATOR . $name)) throw new RuntimeException('The file could not be stored. Please try again.');
    $original = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', basename(str_replace('\\', '/', (string) ($file['name'] ?? '')))));
    return ['file' => $name, 'file_name' => mb_substr($original !== '' ? $original : $name, 0, 150), 'file_size' => $size];
}

function assistance_file_path(?string $stored_name): ?string
{
    if ($stored_name === null || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|pdf)$/', $stored_name)) return null;
    $path = assistance_file_root() . DIRECTORY_SEPARATOR . $stored_name;
    return is_file($path) ? $path : null;
}

// Files (not archived) of a payout or of one record, newest first.
function assistance_attachments(PDO $connection, string $parent, int $id): array
{
    $column = $parent === 'payout' ? 'payout_id' : 'distribution_id';
    $statement = $connection->prepare("SELECT f.*, u.name AS uploaded_by_name FROM assistance_attachments f LEFT JOIN users u ON u.id = f.uploaded_by WHERE f.$column = :id AND f.archived_at IS NULL ORDER BY f.uploaded_at DESC, f.id DESC");
    $statement->execute(['id' => $id]);
    return $statement->fetchAll();
}

// Uploads a proof file to a payout or a record (the caller checks access). Returns the message.
function assistance_attach_file(PDO $connection, string $parent, int $id, array $file, string $kind, string $description): string
{
    if (!array_key_exists($kind, assistance_attachment_kinds())) throw new RuntimeException('Choose what the file is.');
    $description = residents_collapse($description);
    if (mb_strlen($description) > 150) throw new RuntimeException('Keep the description to 150 characters.');
    $label = $parent === 'payout' ? (assistance_payout_find($connection, $id)['payout_no'] ?? null) : (assistance_find($connection, $id)['reference_no'] ?? null);
    if ($label === null) throw new RuntimeException('The record no longer exists.');
    $stored = assistance_store_file($file);
    $connection->prepare('INSERT INTO assistance_attachments (payout_id, distribution_id, kind, description, file, file_name, file_size, uploaded_by) VALUES (:payout, :record, :kind, :description, :file, :name, :size, :user)')
        ->execute(['payout' => $parent === 'payout' ? $id : null, 'record' => $parent === 'payout' ? null : $id, 'kind' => $kind, 'description' => $description === '' ? null : $description, 'file' => $stored['file'], 'name' => $stored['file_name'], 'size' => $stored['file_size'], 'user' => current_user()['id']]);
    residents_audit($connection, $parent === 'payout' ? 'assistance_payout' : 'assistance', $id, 'assistance_file_uploaded', ['reference' => $label, 'kind' => assistance_attachment_kinds()[$kind], 'file' => $stored['file_name']]);
    return assistance_attachment_kinds()[$kind] . ' uploaded for ' . $label . '.';
}

// Archives a proof file (the file stays in storage and on record). Returns ['message', 'parent', 'parent_id'].
function assistance_archive_file(PDO $connection, int $file_id): array
{
    $statement = $connection->prepare('SELECT f.*, p.payout_no, a.reference_no FROM assistance_attachments f LEFT JOIN assistance_payouts p ON p.id = f.payout_id LEFT JOIN assistance_distributions a ON a.id = f.distribution_id WHERE f.id = :id LIMIT 1');
    $statement->execute(['id' => $file_id]);
    $row = $statement->fetch();
    if (!$row || $row['archived_at'] !== null) throw new RuntimeException('The file was already removed.');
    $connection->prepare('UPDATE assistance_attachments SET archived_at = NOW(), archived_by = :user WHERE id = :id AND archived_at IS NULL')->execute(['user' => current_user()['id'], 'id' => $file_id]);
    $payout = $row['payout_id'] !== null;
    residents_audit($connection, $payout ? 'assistance_payout' : 'assistance', (int) ($payout ? $row['payout_id'] : $row['distribution_id']), 'assistance_file_archived', ['reference' => $payout ? $row['payout_no'] : $row['reference_no'], 'file' => $row['file_name']]);
    return ['message' => $row['file_name'] . ' was removed from the list (kept in the archive).', 'parent' => $payout ? 'payout' : 'record', 'parent_id' => (int) ($payout ? $row['payout_id'] : $row['distribution_id'])];
}

function assistance_finance_reference(PDO $connection, ?int $finance_id): ?string
{
    if ($finance_id === null) return null;
    $statement = $connection->prepare('SELECT reference_no FROM finance_transactions WHERE id = :id');
    $statement->execute(['id' => $finance_id]);
    return $statement->fetchColumn() ?: null;
}

// Edits a Scheduled record (everything) or a Given record (details only). Returns ['id', 'message'] or ['errors', 'values'].
function assistance_update(PDO $connection, int $id, array $input, string $expected_updated_at): array
{
    $entry = assistance_find($connection, $id);
    if ($entry === null || $entry['status'] === 'void') return ['errors' => ['form' => 'This record can no longer be edited.'], 'values' => assistance_input($input)];
    $checked = assistance_validate($connection, $input, $entry);
    if ($checked['errors'] !== []) return ['errors' => $checked['errors'], 'values' => $checked['values']];
    $values = $checked['values'];
    $resolved = $checked['resolved'];
    $connection->beginTransaction();
    try {
        $locked = assistance_find($connection, $id, true);
        if ($locked === null || $locked['updated_at'] !== $expected_updated_at || $locked['status'] !== $entry['status']) throw new DomainException('form|This record was changed by another user after you opened it. Reload the page and try again.');
        if ($resolved['finance_id'] !== null && ($error = assistance_finance_error($connection, $resolved['finance_id'], (string) ($locked['status'] === 'given' ? $locked['cash_amount'] : $resolved['cash']), $id, true)) !== null) throw new DomainException('finance_transaction_id|' . $error);
        $user = current_user()['id'];
        $new = [
            'incident_id' => $resolved['incident_id'], 'purpose' => $values['purpose'], 'received_by' => $values['received_by'],
            'receiver_relationship' => $values['receiver_relationship'] === '' ? null : $values['receiver_relationship'], 'document_no' => $values['document_no'] === '' ? null : $values['document_no'],
            'remarks' => $values['remarks'] === '' ? null : $values['remarks'], 'source_details' => $values['source_details'] === '' ? null : $values['source_details'], 'finance_transaction_id' => $resolved['finance_id'],
        ];
        if ($locked['status'] === 'scheduled') {
            $household = $values['beneficiary_type'] === 'household';
            $new += [
                'beneficiary_type' => $values['beneficiary_type'], 'resident_id' => $household ? null : $resolved['beneficiary']['id'], 'household_id' => $household ? $resolved['beneficiary']['id'] : null,
                'priority_groups' => implode(',', $resolved['groups']), 'assistance_type' => $values['assistance_type'], 'assistance_form' => $values['assistance_form'], 'source' => $values['source'],
                'cash_amount' => $values['assistance_form'] === 'cash' ? $resolved['cash'] : null, 'given_on' => $values['given_on'],
            ];
        }
        $changes = [];
        foreach ($new as $field => $value) {
            $old = $locked[$field];
            if ((string) $old !== (string) $value) $changes[$field] = ['old' => $old, 'new' => $value];
        }
        $lines_changed = false;
        if ($locked['status'] === 'scheduled') {
            $current = [];
            foreach (assistance_items($connection, $id) as $line) $current[(int) $line['item_id']] = (int) $line['quantity'];
            $wanted = $values['assistance_form'] === 'in_kind' ? $resolved['wanted'] : [];
            ksort($current); ksort($wanted);
            if ($current !== $wanted) {
                $lines_changed = true;
                $connection->prepare('DELETE FROM assistance_items WHERE distribution_id = :id AND inventory_movement_id IS NULL')->execute(['id' => $id]);
                $known = array_column(assistance_plannable_items($connection), null, 'id');
                $insert = $connection->prepare('INSERT INTO assistance_items (distribution_id, item_id, quantity, unit) VALUES (:distribution, :item, :quantity, :unit)');
                foreach ($wanted as $item_id => $quantity) $insert->execute(['distribution' => $id, 'item' => $item_id, 'quantity' => $quantity, 'unit' => $known[$item_id]['unit']]);
                $changes['items'] = ['old' => $current, 'new' => $wanted];
            }
        }
        if ($changes === []) { $connection->rollBack(); return ['id' => $id, 'message' => 'No changes were made.']; }
        $set = implode(', ', array_map(static fn (string $field): string => "$field = :$field", array_keys($new)));
        $connection->prepare("UPDATE assistance_distributions SET $set, updated_by = :updated_by WHERE id = :id")->execute($new + ['updated_by' => $user, 'id' => $id]);
        residents_audit($connection, 'assistance', $id, 'assistance_updated', ['reference' => $locked['reference_no'], 'changed_fields' => array_keys($changes)]);
        if (array_key_exists('finance_transaction_id', $changes)) {
            if ($locked['finance_transaction_id'] !== null) residents_audit($connection, 'assistance', $id, 'assistance_finance_unlinked', ['reference' => $locked['reference_no'], 'finance_reference' => $locked['finance_reference']]);
            if ($resolved['finance_id'] !== null) residents_audit($connection, 'assistance', $id, 'assistance_finance_linked', ['reference' => $locked['reference_no'], 'finance_reference' => assistance_finance_reference($connection, $resolved['finance_id'])]);
        }
        $connection->commit();
        return ['id' => $id, 'message' => $locked['reference_no'] . ' was updated.' . ($lines_changed ? ' The planned items were updated.' : '')];
    } catch (DomainException $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        [$field, $message] = explode('|', $exception->getMessage(), 2);
        return ['errors' => [$field => $message], 'values' => $values];
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        throw $exception;
    }
}

// Scheduled → Given: deducts the planned items from stock now. Throws RuntimeException with a message for the user.
function assistance_mark_given(PDO $connection, int $id, array $input): string
{
    $date_input = trim((string) ($input['given_on'] ?? ''));
    $received = residents_collapse($input['received_by'] ?? '');
    $relationship = residents_collapse($input['receiver_relationship'] ?? '');
    $date = disaster_valid_date($date_input);
    if ($date === null || $date > new DateTimeImmutable('today') || $date < (new DateTimeImmutable('today'))->modify('-1 year')) throw new RuntimeException('Enter the date it was given (today or within the past year, not in the future).');
    if ($error = disaster_person_name_error($received, true, 'name of the person who received the assistance')) throw new RuntimeException($error);
    if ($relationship !== '' && (mb_strlen($relationship) > 60 || !preg_match("/^\p{L}[\p{L}\p{M}\s.,'\-\/]*$/u", $relationship))) throw new RuntimeException('Enter the relationship in words (up to 60 characters).');
    $connection->beginTransaction();
    try {
        $entry = assistance_find($connection, $id, true);
        if ($entry === null || $entry['status'] !== 'scheduled' || !assistance_record_visible($connection, $entry)) throw new RuntimeException('Only a Scheduled record can be marked as Given.');
        $name = assistance_beneficiary_label($entry);
        $household = $entry['household_id'] !== null;
        // The beneficiary must still be able to receive it (the same rule as a new record).
        if ($household) {
            $current = assistance_household($connection, (int) $entry['household_id']);
            if ($current === null || $current['closed_at'] !== null) throw new RuntimeException($name . ' is closed, so it can no longer receive assistance. Void this record instead.');
            if ((int) $current['members'] === 0) throw new RuntimeException($name . ' has no current active members. Void this record instead.');
        } else {
            $current = assistance_resident($connection, (int) $entry['resident_id']);
            if ($current === null || $current['status'] !== 'active') throw new RuntimeException($name . ' is no longer an active resident' . ($current !== null ? ' (' . ucfirst((string) $current['status']) . ')' : '') . ', so it can no longer be given. Void this record instead.');
        }
        if (($error = assistance_receiver_error($connection, $household ? 'household' : 'resident', (int) ($household ? $entry['household_id'] : $entry['resident_id']), residents_full_name($entry), $received, $relationship)) !== null) throw new RuntimeException($error);
        $given = [];
        if (assistance_form_of($entry) === 'in_kind') {
            $wanted = [];
            foreach (assistance_items($connection, $id) as $line) $wanted[(int) $line['item_id']] = (int) $line['quantity'];
            if ($wanted === []) throw new RuntimeException('This record has no items. Edit it first.');
            try {
                $given = assistance_issue_items($connection, $id, $wanted, $entry['reference_no'], $name, $entry['purpose'], true);
            } catch (DomainException $exception) {
                throw new RuntimeException(explode('|', $exception->getMessage(), 2)[1]);
            }
        } else {
            $given = [assistance_peso($entry['cash_amount']) . ' cash'];
        }
        // Released by: the user who marks it as Given (after the payouts migration).
        $released = assistance_payouts_ready($connection) ? ', given_by = :given_by, given_at = NOW()' : '';
        $connection->prepare("UPDATE assistance_distributions SET status = 'given', given_on = :date, received_by = :received, receiver_relationship = :relationship$released, updated_by = :user WHERE id = :id")->execute(['date' => $date_input, 'received' => $received, 'relationship' => $relationship === '' ? null : $relationship, 'user' => current_user()['id'], 'id' => $id] + ($released !== '' ? ['given_by' => current_user()['id']] : []));
        residents_audit($connection, 'assistance', $id, 'assistance_marked_given', ['reference' => $entry['reference_no'], 'name' => $name, 'given' => implode(', ', $given)]);
        $connection->commit();
        return $entry['reference_no'] . ' is now Given: ' . implode(', ', $given) . ' to ' . $name . '.' . (assistance_form_of($entry) === 'in_kind' ? ' Inventory stock was updated.' : '');
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        throw $exception;
    }
}

// Void: the record is kept with the reason; items of a Given record are returned to stock. Throws RuntimeException.
function assistance_void(PDO $connection, int $id, string $reason): string
{
    $reason = residents_collapse($reason);
    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) throw new RuntimeException('Give the reason for voiding (5 to 255 characters).');
    $connection->beginTransaction();
    try {
        $entry = assistance_find($connection, $id, true);
        if ($entry === null) throw new RuntimeException('The record no longer exists.');
        if ($entry['status'] === 'void') throw new RuntimeException('This record is already void.');
        $returned = $entry['status'] === 'given' ? assistance_return_items($connection, $entry, $reason) : 0;
        $connection->prepare("UPDATE assistance_distributions SET status = 'void', archived_at = NOW(), archived_by = :user, archive_reason = :reason, updated_by = :user2 WHERE id = :id")->execute(['user' => current_user()['id'], 'user2' => current_user()['id'], 'reason' => $reason, 'id' => $id]);
        residents_audit($connection, 'assistance', $id, 'assistance_voided', ['reference' => $entry['reference_no'], 'name' => assistance_beneficiary_label($entry), 'status_from' => $entry['status'], 'reason' => $reason, 'items_returned' => $returned]);
        $connection->commit();
        return $entry['reference_no'] . ' is now Void.' . ($returned > 0 ? ' Its items were returned to Inventory stock.' : '');
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        throw $exception;
    }
}

// ── List ────────────────────────────────────────────────────────────────────────

function assistance_list_state(array $input): array
{
    $state = [
        'q' => mb_substr(residents_collapse((string) ($input['q'] ?? '')), 0, 100),
        'form' => (string) ($input['form'] ?? ''),
        'group' => (string) ($input['group'] ?? ''),
        'category' => (string) ($input['category'] ?? ''),
        'source' => (string) ($input['source'] ?? ''),
        'incident' => (string) ($input['incident'] ?? ''),
        'from' => disaster_valid_date((string) ($input['from'] ?? '')) ? (string) $input['from'] : '',
        'to' => disaster_valid_date((string) ($input['to'] ?? '')) ? (string) $input['to'] : '',
        'status' => (string) ($input['status'] ?? ''),
        'dv' => (string) ($input['dv'] ?? '') === 'missing' ? 'missing' : '',   // cash from the Barangay Fund with no DV linked
        'page' => max(1, (int) ($input['page'] ?? 1)),
    ];
    if (!array_key_exists($state['form'], assistance_forms())) $state['form'] = '';
    if (!array_key_exists($state['group'], assistance_priority_groups() + ['general' => ''])) $state['group'] = '';
    if (!array_key_exists($state['category'], assistance_visible_categories())) $state['category'] = '';
    if (!array_key_exists($state['source'], assistance_source_filter_options())) $state['source'] = '';
    if ($state['incident'] !== 'none' && !ctype_digit($state['incident'])) $state['incident'] = '';
    if (!array_key_exists($state['status'], assistance_statuses())) $state['status'] = '';
    if ($state['from'] !== '' && $state['to'] !== '' && $state['from'] > $state['to']) [$state['from'], $state['to']] = [$state['to'], $state['from']];
    return $state;
}

// WHERE on the assistance_select() joins. Status '' shows Scheduled and Given (Void only when chosen).
function assistance_list_where(array $state, ?string $status = null): array
{
    $status ??= $state['status'];
    $where = [$status === '' ? "a.status <> 'void'" : 'a.status = :status'];
    $params = $status === '' ? [] : ['status' => $status];
    if ($state['q'] !== '') {
        $like = '%' . addcslashes($state['q'], '%_\\') . '%';
        $where[] = "(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name, r.suffix) LIKE :q1 OR CONCAT_WS(' ', r.first_name, r.last_name) LIKE :q2 OR h.household_no LIKE :q3 OR CONCAT_WS(' ', hr.first_name, hr.last_name) LIKE :q4 OR a.reference_no LIKE :q5 OR a.purpose LIKE :q6 OR a.received_by LIKE :q7 OR a.document_no LIKE :q8)";
        for ($i = 1; $i <= 8; $i++) $params["q$i"] = $like;
    }
    if ($state['form'] !== '') { $where[] = 'COALESCE(a.assistance_form, IF(a.cash_amount IS NULL, \'in_kind\', \'cash\')) = :form'; $params['form'] = $state['form']; }
    if ($state['group'] === 'general') $where[] = "a.priority_groups = ''";
    elseif ($state['group'] !== '') { $where[] = 'FIND_IN_SET(:grp, a.priority_groups) > 0'; $params['grp'] = $state['group']; }
    if ($state['category'] !== '') { [$category_sql, $category_params] = assistance_category_filter('a.assistance_type', $state['category'], 'category'); $where[] = $category_sql; $params += $category_params; }
    if ($state['source'] !== '') { [$source_sql, $source_params] = assistance_source_filter('a.source', $state['source'], 'source'); $where[] = $source_sql; $params += $source_params; }
    if ($state['incident'] === 'none') $where[] = 'a.incident_id IS NULL';
    elseif ($state['incident'] !== '') { $where[] = 'a.incident_id = :incident'; $params['incident'] = (int) $state['incident']; }
    if ($state['from'] !== '') { $where[] = 'a.given_on >= :from'; $params['from'] = $state['from']; }
    if ($state['to'] !== '') { $where[] = 'a.given_on <= :to'; $params['to'] = $state['to']; }
    if (($state['dv'] ?? '') === 'missing') $where[] = assistance_missing_dv_sql('a');
    return [implode(' AND ', $where) . assistance_hidden_sql('a'), $params];
}

// Given cash from the Barangay Fund with no disbursement (DV) linked (the reminder on the list).
function assistance_missing_dv_count(PDO $connection): int
{
    return (int) $connection->query("SELECT COUNT(*) FROM assistance_distributions a WHERE a.status = 'given' AND " . assistance_missing_dv_sql('a') . assistance_hidden_sql('a'))->fetchColumn();
}

// Cards: records, beneficiaries, cash and item quantity. They follow the filters; with Status "All" they count Given
// records only (Scheduled and Void are counted only when that status is chosen).
function assistance_summary(PDO $connection, array $state): array
{
    [$where, $params] = assistance_list_where($state, $state['status'] === '' ? 'given' : $state['status']);
    $joins = ' FROM assistance_distributions a LEFT JOIN residents r ON r.id = a.resident_id LEFT JOIN households h ON h.id = a.household_id LEFT JOIN residents hr ON hr.id = h.household_head_resident_id';
    $statement = $connection->prepare("SELECT COUNT(*) AS records, COUNT(DISTINCT CONCAT(IF(a.household_id IS NULL, 'r', 'h'), COALESCE(a.household_id, a.resident_id))) AS beneficiaries, COALESCE(SUM(a.cash_amount), 0) AS cash$joins WHERE $where");
    $statement->execute($params);
    $summary = $statement->fetch();
    $items = $connection->prepare("SELECT COALESCE(SUM(x.quantity), 0) FROM assistance_items x INNER JOIN assistance_distributions a ON a.id = x.distribution_id LEFT JOIN residents r ON r.id = a.resident_id LEFT JOIN households h ON h.id = a.household_id LEFT JOIN residents hr ON hr.id = h.household_head_resident_id WHERE $where");
    $items->execute($params);
    $summary['items'] = (int) $items->fetchColumn();
    return $summary;
}

// Families evacuated for an incident (check-ins not removed) with no assistance (not void) for that incident yet.
function assistance_unserved(PDO $connection, int $incident_id): array
{
    [$family, $joins] = disaster_family_sql('e');
    $statement = $connection->prepare("SELECT e.household_id, e.resident_id, MAX($family) AS family_label, MAX(e.family_members) AS persons, GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR ', ') AS centers, MAX(e.departed_at IS NULL) AS in_center FROM drr_evacuations e INNER JOIN drr_evacuation_centers c ON c.id = e.center_id$joins WHERE e.incident_id = :incident AND e.archived_at IS NULL AND NOT EXISTS (SELECT 1 FROM assistance_distributions a WHERE a.incident_id = e.incident_id AND a.status <> 'void' AND ((e.household_id IS NOT NULL AND a.household_id = e.household_id) OR (e.resident_id IS NOT NULL AND a.resident_id = e.resident_id))) GROUP BY e.household_id, e.resident_id ORDER BY family_label");
    $statement->execute(['incident' => $incident_id]);
    return $statement->fetchAll();
}

// Every open household with active members that has no assistance (not void) for the incident yet, neither as a
// household nor through one of its current members: the "no one left out" list. Ordered by Purok and number.
function assistance_households_unserved(PDO $connection, int $incident_id, int $limit = 300): array
{
    $open = residents_household_lifecycle_ready($connection) ? ' AND h.closed_at IS NULL' : '';
    $members = "FROM resident_households rh INNER JOIN residents m ON m.id = rh.resident_id WHERE rh.household_id = h.id AND rh.is_primary = 1 AND rh.left_at IS NULL AND m.status = 'active'";
    $statement = $connection->prepare("SELECT h.id, h.household_no, h.purok, hr.first_name, hr.middle_name, hr.last_name, hr.suffix, (SELECT COUNT(*) $members) AS members FROM households h LEFT JOIN residents hr ON hr.id = h.household_head_resident_id WHERE EXISTS (SELECT 1 $members)$open AND NOT EXISTS (SELECT 1 FROM assistance_distributions a WHERE a.incident_id = :incident AND a.status <> 'void' AND (a.household_id = h.id OR a.resident_id IN (SELECT rh2.resident_id FROM resident_households rh2 WHERE rh2.household_id = h.id AND rh2.is_primary = 1 AND rh2.left_at IS NULL))) ORDER BY h.purok, h.household_no LIMIT " . max(1, $limit));
    $statement->execute(['incident' => $incident_id]);
    return $statement->fetchAll();
}

// Editable header and signatories of the Acknowledgment printout (templates/assistance/print_settings.php).
function assistance_print_settings(): array
{
    $settings = require __DIR__ . '/../templates/assistance/print_settings.php';
    $defaults = ['header_lines' => [], 'barangay_name' => '', 'office' => '', 'address' => '', 'logo' => '', 'title' => 'ACKNOWLEDGMENT RECEIPT', 'statement' => '', 'noted_by' => ['name' => '', 'position' => ''], 'sheet_title' => 'DISTRIBUTION SHEET', 'sheet_statement' => 'We acknowledge that we received the assistance listed opposite our names.'];
    $settings = is_array($settings) ? array_merge($defaults, $settings) : $defaults;
    if ($settings['logo'] !== '' && !is_file(__DIR__ . '/../' . $settings['logo'])) $settings['logo'] = '';
    return $settings;
}
