<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/navigation.php';
require_once __DIR__ . '/residents.php';

// Document requests (document_requests table). Every request — online or staff-assisted — is created through
// documents_create_batch() (one row per document, sharing a batch code) and processed through document_action.php.
// Fees: the fee per copy × copies is fixed at approval; at release the amount is posted to Financial Management.
// Current schema supports: pending → approved, pending → rejected (reason kept in the audit trail), and existing released rows.
// Processing, Ready for Release, Cancelled, fees, claimant release records, templates and document notifications need the
// review-only migration in database/migrations/review/ (not imported).

// Requestable documents: name => description. Read from document_types (active types, managed by the System
// Administrator) once migration 20261204_document_types_fees.sql is imported; until then the interim list below.
function documents_types(): array
{
    static $types = null;
    if ($types !== null) return $types;
    $connection = db();
    if (documents_fees_ready($connection)) {
        $types = [];
        foreach (documents_type_rows($connection) as $row) $types[$row['name']] = (string) ($row['description'] ?? '');
        return $types;
    }
    return $types = documents_interim_types();
}

// INTERIM type list used only until the document_types table exists.
function documents_interim_types(): array
{
    return [
        'Barangay Clearance' => 'General clearance for employment, travel, banking, and other requirements.',
        'Certificate of Residency' => 'Certifies that you are a resident of Barangay San Jose.',
        'Certificate of Indigency' => 'For medical, burial, educational, or financial assistance applications.',
        'Certificate of Good Moral Character' => 'For school, scholarship, or employment requirements.',
        'Business Clearance' => 'Required for new or renewing small businesses operating in the barangay.',
        // 'Building / Construction Clearance' was removed by the owner (2026-10-04).
    ];
}

// ── Document types, fees and copies (migration 20261204_document_types_fees.sql) ─────────────────────────────

const DOCUMENTS_MAX_COPIES = 10;

// True once document_types exists and document_requests has the copies / fee / batch columns.
function documents_fees_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $tables = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_types'")->fetchColumn();
        $columns = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_requests' AND COLUMN_NAME IN ('batch_code', 'copies', 'unit_fee', 'amount_due', 'finance_transaction_id')")->fetchColumn();
        $ready = $tables === 1 && $columns === 5;
    }
    return $ready;
}

// Extra request columns to select once the fee columns exist (alias d = document_requests).
function documents_fee_select(PDO $connection): string
{
    return (documents_fees_ready($connection) ? ', d.batch_code, d.copies, d.unit_fee, d.amount_due, d.finance_transaction_id' . (documents_details_ready($connection) ? ', d.details' : '') : '')
        . (documents_needed_ready($connection) ? ', d.needed_by' : '');
}

// ── Date needed (migration 20261205_document_needed_by.sql) ─────────────────────────────────────────────────

const DOCUMENTS_NEEDED_MAX_DAYS = 90;

function documents_needed_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_requests' AND COLUMN_NAME = 'needed_by'")->fetchColumn() === 1;
    return $ready;
}

// Optional "date needed" from a request form (needed_by=YYYY-MM-DD): today up to 90 days ahead. Returns [value|null, error|null].
function documents_validate_needed_by(array $input): array
{
    $raw = trim((string) ($input['needed_by'] ?? ''));
    if ($raw === '') return [null, null];
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if ($date === false || $date->format('Y-m-d') !== $raw) return [null, 'Enter a valid date.'];
    $today = new DateTimeImmutable('today');
    if ($date < $today) return [null, 'The date needed cannot be in the past.'];
    if ($date > $today->modify('+' . DOCUMENTS_NEEDED_MAX_DAYS . ' days')) return [null, 'Choose a date within the next ' . DOCUMENTS_NEEDED_MAX_DAYS . ' days.'];
    return [$raw, null];
}

// Label for how soon an open request is needed: ['text', 'tone'] (tone: urgent, soon, later), or null when no date is
// set or the request is no longer open, e.g. "Needed by Mon, Dec 7 · in 2 days".
function documents_needed_label(?string $needed_by, string $status): ?array
{
    if ($needed_by === null || $needed_by === '' || !in_array($status, ['pending', 'approved'], true)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', substr($needed_by, 0, 10));
    if ($date === false) return null;
    $days = (int) (new DateTimeImmutable('today'))->diff($date)->format('%r%a');
    $when = match (true) {
        $days < 0 => 'date has passed',
        $days === 0 => 'today',
        $days === 1 => 'tomorrow',
        default => 'in ' . $days . ' days',
    };
    return ['Needed by ' . $date->format('D, M j, Y') . ' · ' . $when, $days <= 1 ? 'urgent' : ($days < 7 ? 'soon' : 'later')];
}

function documents_needed_badge(?string $needed_by, string $status): string
{
    $label = documents_needed_label($needed_by, $status);
    return $label === null ? '' : '<span class="document-needed is-' . e($label[1]) . '">' . e($label[0]) . '</span>';
}

// "Date needed" field shared by the staff and resident request forms (shown once the database update exists).
function documents_needed_field(PDO $connection, string $value, ?string $error): string
{
    if (!documents_needed_ready($connection)) return '';
    $today = date('Y-m-d');
    $max = (new DateTimeImmutable('today'))->modify('+' . DOCUMENTS_NEEDED_MAX_DAYS . ' days')->format('Y-m-d');
    return '<div class="document-needed-field"><label class="form-label" for="needed_by">Date needed <span class="activity-detail-muted">(optional)</span></label>'
        . '<input class="form-control' . ($error !== null ? ' is-invalid' : '') . '" type="date" id="needed_by" name="needed_by" value="' . e($value) . '" min="' . $today . '" max="' . $max . '">'
        . '<div class="form-text">The date the documents are needed. Requests needed soonest are processed first; there is no extra fee.</div>'
        . ($error !== null ? '<div class="invalid-feedback">' . e($error) . '</div>' : '') . '</div>';
}

function documents_format_date(?string $value): string
{
    if (!$value) return '';
    $date = date_create($value);
    return $date ? $date->format('M j, Y (l)') : $value;
}

// ── Request notifications (bell, user_notifications) ────────────────────────────────────────────────────────
// New request → every active System Administrator and Secretary (except the staff member who recorded it).
// Approved / Released / Rejected → the resident's own active account(s) (users.resident_id). Opening one goes to
// document_view.php, which applies its own access checks. Skipped silently when user_notifications is missing.

function documents_notify_staff(PDO $connection, int $request_id, string $title, string $message): void
{
    try {
        $connection->prepare("INSERT IGNORE INTO user_notifications (recipient_user_id, category, entity_type, entity_id, title, message) SELECT id, 'document_requested', 'document_request', :id, :title, :message FROM users WHERE status = 'active' AND role IN ('super_admin', 'secretary') AND id <> :actor")
            ->execute(['id' => $request_id, 'title' => mb_substr($title, 0, 200), 'message' => mb_strimwidth($message, 0, 500, '…'), 'actor' => (int) (current_user()['id'] ?? 0)]);
    } catch (PDOException) {
    }
}

function documents_notify_resident(PDO $connection, int $request_id, int $resident_id, string $category, string $title, string $message): void
{
    try {
        $connection->prepare("INSERT IGNORE INTO user_notifications (recipient_user_id, category, entity_type, entity_id, title, message) SELECT id, :category, 'document_request', :id, :title, :message FROM users WHERE status = 'active' AND resident_id = :resident")
            ->execute(['category' => $category, 'id' => $request_id, 'title' => mb_substr($title, 0, 200), 'message' => mb_strimwidth($message, 0, 500, '…'), 'resident' => $resident_id]);
    } catch (PDOException) {
    }
}

// ── Fee history (migration 20261205_document_fee_history.sql) ─────────────────────────────────────────────

const DOCUMENTS_FEE_NOTE_DAYS = 30;   // how long the "Fee updated" note is shown next to the fee on the request forms

function documents_fee_history_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_fee_changes'")->fetchColumn() === 1;
    return $ready;
}

// Records a fee change with its reason (inside the caller's transaction) and sends a bell notification to every active
// account, so residents and staff know why the amount differs. Returns the change ID.
function documents_record_fee_change(PDO $connection, int $type_id, string $name, string $old_fee, string $new_fee, string $reason): int
{
    $connection->prepare('INSERT INTO document_fee_changes (document_type_id, old_fee, new_fee, reason, changed_by) VALUES (:type, :old, :new, :reason, :user)')
        ->execute(['type' => $type_id, 'old' => $old_fee, 'new' => $new_fee, 'reason' => $reason, 'user' => (int) current_user()['id']]);
    $change_id = (int) $connection->lastInsertId();
    $message = documents_fee_label($new_fee) . ' (was ' . documents_fee_label($old_fee) . '). Reason: ' . rtrim($reason, '. ') . '. Requests already approved keep their amount.';
    $connection->prepare("INSERT IGNORE INTO user_notifications (recipient_user_id, category, entity_type, entity_id, title, message) SELECT id, 'document_fee_changed', 'document_fee_change', :id, :title, :message FROM users WHERE status = 'active'")
        ->execute(['id' => $change_id, 'title' => mb_substr('Fee updated: ' . $name, 0, 200), 'message' => mb_strimwidth($message, 0, 500, '…')]);
    return $change_id;
}

// Fee changes of one document, newest first.
function documents_fee_history(PDO $connection, int $type_id, int $limit = 10): array
{
    if (!documents_fee_history_ready($connection)) return [];
    $statement = $connection->prepare('SELECT c.old_fee, c.new_fee, c.reason, c.changed_at, u.name AS changed_by_name FROM document_fee_changes c LEFT JOIN users u ON u.id = c.changed_by WHERE c.document_type_id = :id ORDER BY c.changed_at DESC, c.id DESC LIMIT :limit');
    $statement->bindValue('id', $type_id, PDO::PARAM_INT);
    $statement->bindValue('limit', $limit, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

// Latest fee change of each document within the last 30 days: [document name => change row].
function documents_recent_fee_changes(PDO $connection): array
{
    static $recent = null;
    if ($recent !== null) return $recent;
    $recent = [];
    if (!documents_fee_history_ready($connection)) return $recent;
    $statement = $connection->prepare('SELECT t.name, c.old_fee, c.new_fee, c.reason, c.changed_at FROM document_fee_changes c INNER JOIN document_types t ON t.id = c.document_type_id WHERE c.changed_at >= DATE_SUB(NOW(), INTERVAL :days DAY) ORDER BY c.changed_at ASC, c.id ASC');
    $statement->bindValue('days', DOCUMENTS_FEE_NOTE_DAYS, PDO::PARAM_INT);
    $statement->execute();
    foreach ($statement->fetchAll() as $row) $recent[$row['name']] = $row;   // later rows overwrite: the latest change wins
    return $recent;
}

// "Fee updated Dec 5, 2026: ₱20.00 per copy (was Free)", or '' when the fee did not change recently.
function documents_fee_change_note(PDO $connection, string $type): string
{
    $change = documents_recent_fee_changes($connection)[$type] ?? null;
    if ($change === null) return '';
    return 'Fee updated ' . date('M j, Y', strtotime((string) $change['changed_at'])) . ': ' . documents_fee_label($change['new_fee']) . ' (was ' . documents_fee_label($change['old_fee']) . '). Reason: ' . $change['reason'];
}

// Document type rows (active only unless $all), in name order.
function documents_type_rows(PDO $connection, bool $all = false): array
{
    if (!documents_fees_ready($connection)) return [];
    return $connection->query('SELECT id, name, description, fee_amount, is_active, updated_at' . (documents_details_ready($connection) ? ', request_fields' : ', NULL AS request_fields') . ' FROM document_types' . ($all ? '' : ' WHERE is_active = 1') . ' ORDER BY is_active DESC, name')->fetchAll();
}

// Current fee per copy for an active type, by name (null when unknown or the table is not installed).
function documents_type_fee(PDO $connection, string $name): ?string
{
    if (!documents_fees_ready($connection)) return null;
    $statement = $connection->prepare('SELECT fee_amount FROM document_types WHERE name_normalized = :name LIMIT 1');
    $statement->execute(['name' => mb_strtolower(residents_collapse($name))]);
    $fee = $statement->fetchColumn();
    return $fee === false ? null : (string) $fee;
}

// Adding documents and setting fees: System Administrator.
function documents_can_manage_types(): bool
{
    return role_can('documents.types.manage');
}

function documents_peso(mixed $value): string
{
    return '₱' . number_format((float) $value, 2);
}

// "₱50.00 per copy" or "Free".
function documents_fee_label(mixed $fee): string
{
    return (float) $fee > 0 ? documents_peso($fee) . ' per copy' : 'Free';
}

// Validates a new or edited document type. Returns ['values', 'errors'].
function documents_validate_type(PDO $connection, array $input, ?int $id = null): array
{
    $values = [
        'name' => residents_collapse((string) ($input['name'] ?? '')),
        'description' => residents_collapse((string) ($input['description'] ?? '')),
        'fee_amount' => trim(str_replace([',', '₱', ' '], '', (string) ($input['fee_amount'] ?? ''))),
        'is_active' => $id === null ? 1 : (!empty($input['is_active']) ? 1 : 0),
        'request_fields' => '',
    ];
    $errors = [];
    // Fields the resident fills in for this document: one label per line.
    $lines = array_values(array_unique(array_filter(array_map(static fn (string $line): string => residents_collapse($line), preg_split('/\R/u', (string) ($input['request_fields'] ?? '')) ?: []))));
    $values['request_fields'] = implode("\n", $lines);
    if (count($lines) > 8) $errors['request_fields'] = 'List at most 8 fields.';
    foreach ($lines as $line) if (mb_strlen($line) < 2 || mb_strlen($line) > 60) $errors['request_fields'] = 'Each field name must be 2 to 60 characters.';
    if (mb_strlen($values['name']) < 3 || mb_strlen($values['name']) > 100) $errors['name'] = 'Enter the document name (3 to 100 characters).';
    elseif (!preg_match("/^[\p{L}\p{N}][\p{L}\p{N}\p{M}\s.,'()\/&\-]*$/u", $values['name'])) $errors['name'] = 'Use letters, numbers, spaces and . , \' ( ) / & - only.';
    else {
        $check = $connection->prepare('SELECT id FROM document_types WHERE name_normalized = :name AND id <> :id LIMIT 1');
        $check->execute(['name' => mb_strtolower($values['name']), 'id' => $id ?? 0]);
        if ($check->fetchColumn()) $errors['name'] = 'A document with this name already exists.';
        elseif ($id !== null) {
            // Requests store the document name, so a document that was already requested keeps its name (the fee is
            // looked up by name at approval). Add a new document and stop offering the old one instead.
            $current = $connection->prepare('SELECT t.name, (SELECT COUNT(*) FROM document_requests d WHERE LOWER(TRIM(d.document_type)) = t.name_normalized) AS used FROM document_types t WHERE t.id = :id');
            $current->execute(['id' => $id]);
            $row = $current->fetch();
            if ($row && (int) $row['used'] > 0 && mb_strtolower($row['name']) !== mb_strtolower($values['name'])) $errors['name'] = 'This document already has requests, so its name cannot be changed. Add a new document and uncheck "Offered" on this one instead.';
        }
    }
    if (mb_strlen($values['description']) > 300) $errors['description'] = 'The description must not exceed 300 characters.';
    if ($values['fee_amount'] === '') $values['fee_amount'] = '0';
    if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $values['fee_amount'])) $errors['fee_amount'] = 'Enter the fee per copy, for example 50 or 50.00 (0 for free).';
    else $values['fee_amount'] = number_format((float) $values['fee_amount'], 2, '.', '');
    return ['values' => $values, 'errors' => $errors];
}

// Saves a document type (insert when $id is null). Returns the type ID. Recorded in the Audit Logs.
function documents_save_type(PDO $connection, array $values, ?int $id = null): int
{
    $user = (int) current_user()['id'];
    $params = ['name' => $values['name'], 'normalized' => mb_strtolower($values['name']), 'description' => $values['description'] === '' ? null : $values['description'], 'fee' => $values['fee_amount'], 'active' => $values['is_active'], 'user' => $user];
    $with_fields = documents_details_ready($connection);
    if ($with_fields) $params['fields'] = ($values['request_fields'] ?? '') === '' ? null : $values['request_fields'];
    if ($id === null) {
        $connection->prepare('INSERT INTO document_types (name, name_normalized, description, fee_amount, is_active' . ($with_fields ? ', request_fields' : '') . ', created_by, updated_by) VALUES (:name, :normalized, :description, :fee, :active' . ($with_fields ? ', :fields' : '') . ', :user, :user2)')->execute($params + ['user2' => $user]);
        $id = (int) $connection->lastInsertId();
        residents_audit($connection, 'document_type', $id, 'document_type_added', ['name' => $values['name'], 'fee_amount' => $values['fee_amount']]);
        return $id;
    }
    $old = $connection->prepare('SELECT name, description, fee_amount, is_active' . ($with_fields ? ', request_fields' : '') . ' FROM document_types WHERE id = :id FOR UPDATE');
    $old->execute(['id' => $id]);
    $before = $old->fetch();
    if (!$before) throw new RuntimeException('This document type no longer exists.');
    $connection->prepare('UPDATE document_types SET name = :name, name_normalized = :normalized, description = :description, fee_amount = :fee, is_active = :active' . ($with_fields ? ', request_fields = :fields' : '') . ', updated_by = :user WHERE id = :id')->execute($params + ['id' => $id]);
    $changes = [];
    foreach (['name' => $values['name'], 'description' => $params['description'], 'fee_amount' => $values['fee_amount'], 'is_active' => $values['is_active']] + ($with_fields ? ['request_fields' => $params['fields']] : []) as $field => $after) {
        if ((string) $before[$field] !== (string) $after) $changes[$field] = ['old' => $before[$field], 'new' => $after];
    }
    if ($changes !== []) residents_audit($connection, 'document_type', $id, 'document_type_updated', ['name' => $values['name'], 'changes' => $changes]);
    return $id;
}

// ── Details filled in for each document, and several entries of one document (migration 20261205) ───────────────

const DOCUMENTS_MAX_ENTRIES = 5;          // entries (different details) of one document in a single request
const DOCUMENTS_DEFAULT_PURPOSE = 'For whatever legal purpose it may serve';

// True once document_requests.details and document_types.request_fields exist (and the fee update before them).
function documents_details_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = documents_fees_ready($connection) && (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'document_requests' AND COLUMN_NAME = 'details') OR (TABLE_NAME = 'document_types' AND COLUMN_NAME = 'request_fields'))")->fetchColumn() === 2;
    }
    return $ready;
}

// Fields printed on the barangay's official formats that the resident fills in (keyed by document name).
function documents_builtin_fields(): array
{
    return [
        'Business Clearance' => [
            'business_name' => ['label' => 'Name of business', 'required' => true, 'max' => 150, 'placeholder' => 'e.g. Cruz Sari-Sari Store'],
            'business_address' => ['label' => 'Business address', 'required' => true, 'max' => 200, 'placeholder' => 'e.g. Purok 2, San Jose, Quirino, Isabela'],
        ],
    ];
}

// Documents whose printed wording does not include a specific purpose ("for whatever legal purpose it may serve"):
// the purpose is optional there. Barangay Clearance prints the purpose; documents added by the Administrator ask for it.
function documents_purpose_optional(string $type): bool
{
    return in_array($type, ['Business Clearance', 'Certificate of Indigency', 'Certificate of Residency', 'Certificate of Good Moral Character'], true);
}

// Resident information a document prints and that is asked only when the resident's profile does not have it yet.
function documents_profile_fields(): array
{
    return [
        'civil_status' => ['label' => 'Civil status', 'types' => ['Barangay Clearance', 'Certificate of Indigency', 'Certificate of Residency', 'Certificate of Good Moral Character']],
        'years_of_residency' => ['label' => 'Years living in Barangay San Jose', 'types' => ['Barangay Clearance']],
    ];
}

// Which profile fields are missing for this resident (they are then asked on the request form).
function documents_profile_missing(?array $resident): array
{
    if ($resident === null) return [];
    $missing = [];
    if (trim((string) ($resident['civil_status'] ?? '')) === '') $missing[] = 'civil_status';
    if (($resident['residency_start_year'] ?? null) === null) $missing[] = 'years_of_residency';
    return $missing;
}

// Extra fields the Administrator lists for a document (document_types.request_fields, one label per line; a label
// ending in "(optional)" may be left blank). Keyed extra_0, extra_1 … in the form; stored by label.
function documents_custom_fields(PDO $connection): array
{
    static $fields = null;
    if ($fields !== null) return $fields;
    $fields = [];
    if (!documents_details_ready($connection)) return $fields;
    foreach ($connection->query('SELECT name, request_fields FROM document_types WHERE request_fields IS NOT NULL') as $row) {
        foreach (array_values(array_filter(array_map('trim', explode("\n", (string) $row['request_fields'])))) as $index => $label) {
            $fields[$row['name']]['extra_' . $index] = ['label' => $label, 'required' => !preg_match('/\(optional\)\s*$/i', $label), 'max' => 200, 'placeholder' => '', 'extra' => true];
        }
    }
    return $fields;
}

// Every field of one entry of a document, in form order (purpose first).
function documents_entry_fields(PDO $connection, string $type): array
{
    $optional = documents_purpose_optional($type);
    $fields = ['purpose' => ['label' => 'Purpose' . ($optional ? ' (optional)' : ''), 'required' => !$optional, 'max' => 500, 'placeholder' => $optional ? 'Leave blank for "' . DOCUMENTS_DEFAULT_PURPOSE . '"' : 'e.g. Employment requirement at ABC Company']];
    if (documents_details_ready($connection)) $fields += (documents_builtin_fields()[$type] ?? []) + (documents_custom_fields($connection)[$type] ?? []);
    return $fields;
}

// Same document with the same details = a duplicate. Profile values (civil status, years) are not part of it.
function documents_entry_signature(string $type, string $purpose, array $details): string
{
    unset($details['civil_status'], $details['years_of_residency']);
    $flat = [];
    array_walk_recursive($details, static function ($value, $key) use (&$flat): void { $flat[(string) $key] = mb_strtolower(residents_collapse((string) $value)); });
    ksort($flat);
    return sha1(mb_strtolower($type) . '|' . mb_strtolower(residents_collapse($purpose)) . '|' . json_encode($flat, JSON_UNESCAPED_UNICODE));
}

// Selected documents from a request form:
//   items[i][type], items[i][selected], items[i][entries][j][copies | purpose | business_name | extra_0 …]
//   person[civil_status], person[years_of_residency] (only when the resident's profile lacks them).
// Returns ['items' => list of [type, copies, purpose, details], 'state' => what to show again, 'errors' => [...]].
// Field errors are keyed "i.j.field" (or "person.field"); 'items' holds the summary message.
function documents_validate_items(PDO $connection, array $input, ?array $resident = null): array
{
    $types = documents_types();
    $order = array_flip(array_keys($types));
    $details_ready = documents_details_ready($connection);
    $items = [];
    $state = [];
    $errors = [];
    $seen = [];
    $needs = [];
    foreach ((array) ($input['items'] ?? []) as $item) {
        if (!is_array($item) || empty($item['selected'])) continue;
        $type = (string) ($item['type'] ?? '');
        if (!array_key_exists($type, $types)) { $errors['items'] = 'One of the selected documents is no longer available. Please choose again.'; continue; }
        $i = $order[$type];
        $entries = array_values(array_filter((array) ($item['entries'] ?? [[]]), 'is_array')) ?: [[]];
        if (count($entries) > DOCUMENTS_MAX_ENTRIES) { $errors['items'] = 'You can add at most ' . DOCUMENTS_MAX_ENTRIES . ' entries of ' . $type . ' in one request.'; $entries = array_slice($entries, 0, DOCUMENTS_MAX_ENTRIES); }
        $fields = documents_entry_fields($connection, $type);
        foreach ($entries as $j => $entry) {
            $state[$type][$j] = $entry;
            $copies = filter_var($entry['copies'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => DOCUMENTS_MAX_COPIES]]);
            if ($copies === false) $errors["$i.$j.copies"] = 'Enter 1 to ' . DOCUMENTS_MAX_COPIES . ' copies.';
            $values = [];
            foreach ($fields as $key => $field) {
                $value = residents_collapse((string) ($entry[$key] ?? ''));
                if ($value === '' && $field['required']) $errors["$i.$j.$key"] = 'Enter the ' . mb_strtolower(preg_replace('/\s*\(optional\)$/i', '', $field['label'])) . '.';
                elseif ($key === 'purpose' && $value !== '' && mb_strlen($value) < 5) $errors["$i.$j.$key"] = 'Describe the purpose in at least 5 characters.';
                elseif (mb_strlen($value) > $field['max']) $errors["$i.$j.$key"] = 'Use at most ' . $field['max'] . ' characters.';
                $values[$key] = $value;
            }
            $purpose = $values['purpose'] !== '' ? $values['purpose'] : DOCUMENTS_DEFAULT_PURPOSE;
            unset($values['purpose']);
            $details = [];
            foreach ($values as $key => $value) {
                if ($value === '') continue;
                if (!empty($fields[$key]['extra'])) $details['extra'][$fields[$key]['label']] = $value;
                else $details[$key] = $value;
            }
            $signature = documents_entry_signature($type, $purpose, $details);
            if (isset($seen[$signature])) $errors["$i.$j.purpose"] = 'This entry has the same details as another ' . $type . ' entry. Add copies to that entry instead.';
            $seen[$signature] = true;
            $items[] = ['type' => $type, 'copies' => $copies === false ? 1 : $copies, 'purpose' => $purpose, 'details' => $details, 'signature' => $signature];
        }
        foreach (documents_profile_fields() as $key => $field) if (in_array($type, $field['types'], true)) $needs[$key] = true;
    }
    // Civil status / years of residency, asked once for the person when the profile lacks them and a selected document prints them.
    $person = [];
    if ($details_ready) {
        foreach (documents_profile_missing($resident) as $key) {
            $raw = trim((string) ($input['person'][$key] ?? ''));
            $state['person'][$key] = $raw;
            if (!isset($needs[$key])) continue;
            if ($key === 'civil_status') {
                if (!array_key_exists($raw, residents_civil_status_labels())) $errors['person.civil_status'] = 'Select the civil status.';
                else $person[$key] = $raw;
            } else {
                $years = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 120]]);
                if ($years === false) $errors['person.years_of_residency'] = 'Enter the number of years (0 to 120).';
                else $person[$key] = $years;
            }
        }
        foreach ($items as &$entry) {
            foreach ($person as $key => $value) if (in_array($entry['type'], documents_profile_fields()[$key]['types'], true)) $entry['details'][$key] = $value;
        }
        unset($entry);
    }
    if ($items === [] && !isset($errors['items'])) $errors['items'] = 'Select at least one document.';
    elseif ($errors !== [] && !isset($errors['items'])) $errors['items'] = 'Please complete the highlighted fields of the selected documents.';
    return ['items' => $items, 'state' => $state, 'errors' => $errors];
}

// Labelled details of a request for display ([label, value] pairs), from document_requests.details.
function documents_details_list(array $request): array
{
    $details = json_decode((string) ($request['details'] ?? ''), true);
    if (!is_array($details)) return [];
    $labels = [];
    foreach (documents_builtin_fields() as $fields) foreach ($fields as $key => $field) $labels[$key] = $field['label'];
    foreach (documents_profile_fields() as $key => $field) $labels[$key] = $field['label'];
    $list = [];
    foreach ($details as $key => $value) {
        if ($key === 'extra' && is_array($value)) { foreach ($value as $label => $text) $list[] = [(string) $label, (string) $text]; continue; }
        if ($key === 'civil_status') $value = residents_civil_status_labels()[$value] ?? $value;
        $list[] = [$labels[$key] ?? ucfirst(str_replace('_', ' ', (string) $key)), (string) $value];
    }
    return $list;
}

// Document picker shared by the staff and resident request forms. One card per document: a checkbox, the fee per copy
// and one or more entries (each with its own fields and copies; "Add another" adds an entry with different details).
// $state = [document type => list of entry values] for checked documents (+ 'person' => profile answers); $errors as
// returned by documents_validate_items(); $resident = the resident the request is for (to ask missing profile fields).
// assets/js/app.js ([data-doc-items]) adds/removes entries, disables unchecked cards and shows the estimated total.
function documents_item_picker(PDO $connection, array $state, array $errors = [], ?array $resident = null): string
{
    $fees = documents_fees_ready($connection);
    $details_ready = documents_details_ready($connection);
    $fee_of = [];
    foreach (documents_type_rows($connection) as $row) $fee_of[$row['name']] = (string) $row['fee_amount'];
    $error = static fn (string $key): string => isset($errors[$key]) ? '<div class="invalid-feedback d-block">' . e($errors[$key]) . '</div>' : '';
    $invalid = static fn (string $key): string => isset($errors[$key]) ? ' is-invalid' : '';
    $html = '';

    // Resident information missing from the profile: asked once, shown only while a document that prints it is selected.
    $missing = $details_ready ? documents_profile_missing($resident) : [];
    if ($missing !== []) {
        $html .= '<div class="document-person" data-doc-person>';
        foreach ($missing as $key) {
            $field = documents_profile_fields()[$key];
            $value = (string) ($state['person'][$key] ?? '');
            $html .= '<div class="document-person-field" data-doc-needs="' . e(implode('|', $field['types'])) . '" hidden><label class="form-label" for="person-' . e($key) . '">' . e($field['label']) . ' <span class="resident-required" aria-hidden="true">*</span></label>';
            if ($key === 'civil_status') {
                $html .= '<select class="form-select' . $invalid('person.' . $key) . '" id="person-civil_status" name="person[civil_status]" required disabled><option value="">Select</option>';
                foreach (residents_civil_status_labels() as $option => $label) $html .= '<option value="' . e($option) . '"' . ($value === $option ? ' selected' : '') . '>' . e($label) . '</option>';
                $html .= '</select>';
            } else {
                $html .= '<input class="form-control' . $invalid('person.' . $key) . '" type="number" id="person-years_of_residency" name="person[years_of_residency]" min="0" max="120" inputmode="numeric" value="' . e($value) . '" required disabled>';
            }
            $html .= '<div class="form-text">Not in the resident profile yet; printed on ' . e(implode(', ', $field['types'])) . '.</div>' . $error('person.' . $key) . '</div>';
        }
        $html .= '</div>';
    }

    $html .= '<div class="document-type-grid document-item-grid" data-doc-items>';
    $index = 0;
    foreach (documents_types() as $type => $description) {
        $checked = isset($state[$type]);
        $entries = $checked ? array_values($state[$type]) : [[]];
        $fee = $fee_of[$type] ?? '0.00';
        $fields = documents_entry_fields($connection, $type);
        $id = 'doc-item-' . $index;
        $entry_html = static function (string $j, array $values, bool $removable) use ($index, $fields, $fees, $error, $invalid, $id): string {
            $base = 'items[' . $index . '][entries][' . $j . ']';
            $out = '<div class="document-entry" data-doc-entry><div class="document-entry-head"><span data-doc-entry-label>Entry</span><button class="document-entry-remove" type="button" data-doc-entry-remove aria-label="Remove this entry"' . ($removable ? '' : ' hidden') . '>&times;</button></div>';
            foreach ($fields as $key => $field) {
                $field_id = $id . '-' . $j . '-' . $key;
                $out .= '<div class="document-entry-field"><label class="form-label" for="' . e($field_id) . '">' . e($field['label']) . ($field['required'] ? ' <span class="resident-required" aria-hidden="true">*</span>' : '') . '</label>'
                    . ($key === 'purpose'
                        ? '<textarea class="form-control form-control-sm' . $invalid("$index.$j.$key") . '" id="' . e($field_id) . '" name="' . $base . '[' . $key . ']" rows="2" maxlength="' . $field['max'] . '" placeholder="' . e($field['placeholder']) . '"' . ($field['required'] ? ' required' : '') . '>' . e((string) ($values[$key] ?? '')) . '</textarea>'
                        : '<input class="form-control form-control-sm' . $invalid("$index.$j.$key") . '" id="' . e($field_id) . '" name="' . $base . '[' . $key . ']" maxlength="' . $field['max'] . '" placeholder="' . e($field['placeholder']) . '" value="' . e((string) ($values[$key] ?? '')) . '"' . ($field['required'] ? ' required' : '') . '>')
                    . $error("$index.$j.$key") . '</div>';
            }
            if ($fees) $out .= '<span class="document-item-copies"><label for="' . e($id . '-' . $j) . '-copies">Copies</label><input class="form-control form-control-sm' . $invalid("$index.$j.copies") . '" type="number" id="' . e($id . '-' . $j) . '-copies" name="' . $base . '[copies]" value="' . e((string) ($values['copies'] ?? 1)) . '" min="1" max="' . DOCUMENTS_MAX_COPIES . '" inputmode="numeric" data-doc-item-copies></span>' . $error("$index.$j.copies");
            return $out . '</div>';
        };
        $html .= '<div class="document-type document-item" data-doc-item="' . e($type) . '">'
            . '<input type="hidden" name="items[' . $index . '][type]" value="' . e($type) . '">'
            . '<input type="checkbox" id="' . $id . '" name="items[' . $index . '][selected]" value="1"' . ($checked ? ' checked' : '') . ' data-doc-item-check data-fee="' . e($fee) . '">'
            . '<label for="' . $id . '"><strong>' . e($type) . '</strong>' . ($description !== '' ? '<small>' . e($description) . '</small>' : '') . ($fees ? '<span class="document-item-fee">' . e(documents_fee_label($fee)) . '</span>' : '') . (($note = documents_fee_change_note($connection, $type)) !== '' ? '<span class="document-fee-note">' . e($note) . '</span>' : '') . '</label>'
            . '<fieldset class="document-entries" data-doc-entries' . ($checked ? '' : ' disabled hidden') . '><legend class="gate-visually-hidden">' . e($type) . ' details</legend>';
        foreach ($entries as $j => $values) $html .= $entry_html((string) $j, (array) $values, count($entries) > 1);
        $html .= '<template data-doc-entry-template>' . $entry_html('__J__', [], true) . '</template>'
            . '<button class="btn btn-light btn-sm document-entry-add" type="button" data-doc-entry-add data-max="' . DOCUMENTS_MAX_ENTRIES . '">+ Add another (different details)</button>'
            . '</fieldset></div>';
        $index++;
    }
    $html .= '</div>';
    if ($fees) $html .= '<p class="document-item-total" data-doc-items-total aria-live="polite"></p>';
    return $html;
}

// Form state for a preselected document (?type= or a template shortcut): one empty entry.
function documents_picker_state(string $type): array
{
    return $type !== '' && array_key_exists($type, documents_types()) ? [$type => [[]]] : [];
}

// Every request of a submission (same batch code), oldest first. Legacy requests without a batch return only themselves.
function documents_batch(PDO $connection, array $request): array
{
    if (!documents_fees_ready($connection) || empty($request['batch_code'])) return [$request];
    $statement = $connection->prepare('SELECT d.id, d.document_type, d.status, d.reference_code, d.copies, d.unit_fee, d.amount_due, d.finance_transaction_id FROM document_requests d WHERE d.batch_code = :batch ORDER BY d.id');
    $statement->execute(['batch' => $request['batch_code']]);
    return $statement->fetchAll();
}

// Amount the resident pays for one request: the recorded amount once approved, otherwise the current fee × copies (estimate).
function documents_amount(PDO $connection, array $request): array
{
    $copies = max(1, (int) ($request['copies'] ?? 1));
    if (isset($request['amount_due']) && $request['amount_due'] !== null) return ['unit' => (string) $request['unit_fee'], 'copies' => $copies, 'total' => (string) $request['amount_due'], 'final' => true];
    $unit = documents_type_fee($connection, (string) $request['document_type']);
    // Approved or released before fees existed: no amount was fixed, so none is shown or collected.
    if (($request['status'] ?? 'pending') !== 'pending') return ['unit' => null, 'copies' => $copies, 'total' => null, 'final' => false, 'legacy' => true];
    return ['unit' => $unit, 'copies' => $copies, 'total' => $unit === null ? null : number_format((float) $unit * $copies, 2, '.', ''), 'final' => false];
}

// Records the collected fee in Financial Management as a posted collection (Income · Service Fees), inside the caller's
// release transaction, and notifies the Treasurer. Returns the finance transaction ID, or null when there is nothing to
// collect or Financial Management is not installed.
function documents_post_payment(PDO $connection, array $request, string $received_by): ?int
{
    require_once __DIR__ . '/finance.php';
    $amount = (string) ($request['amount_due'] ?? '0');
    if ((float) $amount <= 0 || !finance_ready($connection)) return null;
    $category = $connection->query("SELECT id FROM finance_categories WHERE type = 'income' AND is_allotment = 0 AND is_active = 1 ORDER BY (name = 'Service Fees') DESC, sort_order, id LIMIT 1")->fetchColumn();
    if (!$category) throw new RuntimeException('Financial Management has no active income category for document fees. Ask the Treasurer to add one (for example, Service Fees). The request stays Approved.');
    $reference = (string) $request['reference_code'];
    $exists = $connection->prepare('SELECT COUNT(*) FROM finance_transactions WHERE reference_no = :reference');
    $exists->execute(['reference' => $reference]);
    if ((int) $exists->fetchColumn() > 0) throw new RuntimeException('Financial Management already has a record numbered ' . $reference . '. Nothing was changed.');
    $copies = (int) ($request['copies'] ?? 1);
    $payor = mb_substr(residents_full_name($request), 0, 150);
    $description = mb_substr('Document fee: ' . $request['document_type'] . ' × ' . $copies . ' cop' . ($copies === 1 ? 'y' : 'ies') . ' (' . $reference . ')', 0, 255);
    $remarks = 'Collected when the document was released. Fee ' . documents_peso($request['unit_fee']) . ' × ' . $copies . '. Received by: ' . $received_by . '.';
    $user = (int) current_user()['id'];
    $connection->prepare("INSERT INTO finance_transactions (reference_no, ref_kind, ref_year, ref_seq, type, transaction_date, category_id, description, amount, payor_or_payee, resident_id, payment_mode, status, remarks, created_by, updated_by) VALUES (:reference, 'or', NULL, NULL, 'income', CURDATE(), :category, :description, :amount, :payor, :resident, 'cash', 'posted', :remarks, :user, :user2)")
        ->execute(['reference' => $reference, 'category' => (int) $category, 'description' => $description, 'amount' => $amount, 'payor' => $payor, 'resident' => (int) $request['resident_id'], 'remarks' => $remarks, 'user' => $user, 'user2' => $user]);
    $finance_id = (int) $connection->lastInsertId();
    finance_audit($connection, $finance_id, 'finance_created', ['reference' => $reference, 'source' => 'document_release', 'document_request_id' => (int) $request['id'], 'amount' => $amount]);
    finance_notify($connection, $finance_id, 'treasurer', 'finance_document_fee', 'Document fee collected: ' . $reference, documents_peso($amount) . ' from ' . $payor . ' for ' . $request['document_type'] . ' (' . $copies . ' cop' . ($copies === 1 ? 'y' : 'ies') . ').');
    return $finance_id;
}

function documents_status_labels(): array
{
    return ['pending' => 'Pending Review', 'approved' => 'Approved', 'released' => 'Released', 'rejected' => 'Rejected'];
}

function documents_status_badge(string $status): string
{
    $tone = ['pending' => 'pending', 'approved' => 'moved', 'released' => 'active', 'rejected' => 'deceased'][$status] ?? 'inactive';
    $label = ['pending' => 'Pending', 'approved' => 'Approved', 'released' => 'Released', 'rejected' => 'Rejected'][$status] ?? ucfirst($status);
    return '<span class="resident-status resident-status-' . e($tone) . '">' . e($label) . '</span>';
}

function documents_can_process(): bool
{
    return role_can('documents.process');
}

// The signed-in resident's linked profile (users.resident_id), or null when the account is not linked yet.
function documents_resident_profile(PDO $connection): ?array
{
    $statement = $connection->prepare('SELECT r.id, r.first_name, r.middle_name, r.last_name, r.suffix, r.birth_date, r.sex, r.civil_status, r.contact_number, r.address, r.purok, r.status' . (residents_residency_ready($connection) ? ', r.residency_start_year' : '') . ' FROM users u INNER JOIN residents r ON r.id = u.resident_id WHERE u.id = :user_id LIMIT 1');
    $statement->execute(['user_id' => current_user()['id']]);
    $row = $statement->fetch();
    return $row ?: null;
}

function documents_validate_request(array $input): array
{
    $type = (string) ($input['document_type'] ?? '');
    $purpose = trim(preg_replace('/\s+/u', ' ', (string) ($input['purpose'] ?? '')) ?? '');
    $errors = [];
    if (!array_key_exists($type, documents_types())) $errors['document_type'] = 'Select a document type.';
    if (mb_strlen($purpose) < 5 || mb_strlen($purpose) > 500) $errors['purpose'] = 'Describe the purpose in 5 to 500 characters.';
    return ['values' => ['document_type' => $type, 'purpose' => $purpose], 'errors' => $errors];
}

function documents_generate_reference(PDO $connection): string
{
    $check = $connection->prepare('SELECT 1 FROM document_requests WHERE reference_code = :code');
    do {
        $code = 'DOC-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $check->execute(['code' => $code]);
    } while ($check->fetchColumn());
    return $code;
}

function documents_audit(PDO $connection, int $request_id, string $action, array $details = []): void
{
    residents_audit($connection, 'document', $request_id, $action, $details);
}

function documents_for_resident(PDO $connection, int $resident_id, int $limit = 50): array
{
    $statement = $connection->prepare('SELECT d.id, d.document_type, d.purpose, d.status, d.reference_code, d.requested_at, d.approved_at, d.released_at' . documents_fee_select($connection) . ' FROM document_requests d WHERE d.resident_id = :resident_id ORDER BY d.requested_at DESC, d.id DESC LIMIT :limit');
    $statement->bindValue('resident_id', $resident_id, PDO::PARAM_INT);
    $statement->bindValue('limit', $limit, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

function documents_format_datetime(?string $value): string
{
    if (!$value) return '';
    $date = date_create($value);
    return $date ? $date->format('M j, Y g:i A') : $value;
}

// ── Request lookup and access ────────────────────────────────────────────────

// Loads one request by its numeric ID (never by the displayed reference) with the resident and approver names.
function documents_find(PDO $connection, int $id): ?array
{
    $residency = residents_residency_ready($connection) ? ' r.residency_start_year,' : '';
    $statement = $connection->prepare('SELECT d.id, d.resident_id, d.document_type, d.purpose, d.status, d.reference_code, d.requested_at, d.approved_at, d.released_at, d.approved_by' . documents_fee_select($connection) . ', r.first_name, r.middle_name, r.last_name, r.suffix, r.civil_status, r.address, r.purok,' . $residency . ' r.status AS resident_status, a.name AS approver_name FROM document_requests d INNER JOIN residents r ON r.id = d.resident_id LEFT JOIN users a ON a.id = d.approved_by WHERE d.id = :id LIMIT 1');
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row ?: null;
}

// Staff with document processing rights see every request; a resident sees only requests for their own linked profile.
// Anyone else — including another resident — gets nothing (callers answer 404 so request IDs are not confirmed).
function documents_can_view_request(PDO $connection, array $request): bool
{
    if (documents_can_process()) return true;
    if (!has_role('resident', 'health_worker')) return false;   // Health Workers request documents for themselves too
    $profile = documents_resident_profile($connection);
    return $profile !== null && (int) $profile['id'] === (int) $request['resident_id'];
}

// Processing history from the audit trail (who did what, when, and the recorded reason). Oldest first.
function documents_history(PDO $connection, int $request_id): array
{
    $statement = $connection->prepare("SELECT l.action, l.details, l.created_at, u.name AS actor_name, u.role AS actor_role FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity_type = 'document' AND l.entity_id = :id ORDER BY l.created_at ASC, l.id ASC");
    $statement->execute(['id' => $request_id]);
    $labels = ['document_requested' => 'Request submitted', 'document_approved' => 'Request approved', 'document_rejected' => 'Request rejected', 'document_released' => 'Document released'];
    $history = [];
    foreach ($statement->fetchAll() as $row) {
        $details = json_decode((string) $row['details'], true);
        $history[] = [
            'action' => $row['action'],
            'label' => $labels[$row['action']] ?? 'Recorded update',
            'actor' => $row['actor_name'] ?: 'Unavailable account',
            'actor_role' => $row['actor_role'],
            'at' => (string) $row['created_at'],
            'reason' => is_array($details) && isset($details['reason']) ? (string) $details['reason'] : null,
            'source' => is_array($details) && isset($details['source']) ? (string) $details['source'] : null,
            'received_by' => is_array($details) && isset($details['received_by']) ? (string) $details['received_by'] : null,
        ];
    }
    return $history;
}

// Request source, derived from the recorded submission (explicit 'source' when present, otherwise the submitting account's role).
function documents_request_source(array $history): ?string
{
    foreach ($history as $entry) {
        if ($entry['action'] !== 'document_requested') continue;
        $source = $entry['source'] ?? ($entry['actor_role'] === 'resident' ? 'online' : ($entry['actor_role'] !== null ? 'staff' : null));
        return match ($source) { 'online' => 'Online (resident account)', 'staff' => 'Staff-assisted', default => null };
    }
    return null;
}

function documents_rejection_reason(array $history): ?string
{
    foreach (array_reverse($history) as $entry) {
        if ($entry['action'] === 'document_rejected') return $entry['reason'];
    }
    return null;
}

// ── Centralized request creation (online and staff-assisted) ──────────────────

// Raised when the resident already has an open request for the same document; carries that request so staff pages can
// link straight to it (to release or reject it).
final class DocumentOpenRequestException extends RuntimeException
{
    public function __construct(string $message, public readonly int $request_id, public readonly string $reference, public readonly string $status)
    {
        parent::__construct($message);
    }
}

// Creates one request (kept for single-document callers); see documents_create_batch().
function documents_create_request(PDO $connection, int $resident_id, string $document_type, string $purpose, string $source, int $max_open = 10): array
{
    $created = documents_create_batch($connection, $resident_id, [['type' => $document_type, 'copies' => 1, 'purpose' => $purpose, 'details' => []]], $source, $max_open);
    return ['id' => $created['ids'][0], 'reference' => $created['references'][0], 'batch' => $created['batch']];
}

// Creates one request per entry ($items = list of [type, copies, purpose, details] from documents_validate_items())
// inside one transaction; all of them share a batch code so they are shown together. The same document may be
// requested again only with different details: an open (Pending or Approved) request with the same document, purpose
// and details blocks the entry. $source is 'online' or 'staff'; the caller has already authorized the actor and resolved
// $resident_id (online: from the signed-in account's linked profile; staff: a selected existing resident).
function documents_create_batch(PDO $connection, int $resident_id, array $items, string $source, int $max_open = 10, ?string $needed_by = null): array
{
    $with_needed = documents_needed_ready($connection);
    if ($items === []) throw new RuntimeException('Select at least one document.');
    $fees = documents_fees_ready($connection);
    $with_details = documents_details_ready($connection);
    $connection->beginTransaction();
    try {
        $resident = $connection->prepare('SELECT id, status FROM residents WHERE id = :id FOR UPDATE');
        $resident->execute(['id' => $resident_id]);
        $row = $resident->fetch();
        if (!$row) throw new RuntimeException('The selected resident profile no longer exists.');
        if ($row['status'] !== 'active') throw new RuntimeException('Only active resident profiles can request documents.');
        // Locks the resident's open requests so two quick submissions cannot both pass these checks.
        $open = $connection->prepare("SELECT id, document_type, purpose, reference_code, status" . ($with_details ? ', details' : '') . " FROM document_requests WHERE resident_id = :resident_id AND status IN ('pending', 'approved') FOR UPDATE");
        $open->execute(['resident_id' => $resident_id]);
        $open_rows = $open->fetchAll();
        foreach ($items as $item) {
            foreach ($open_rows as $open_row) {
                if ($open_row['document_type'] !== $item['type']) continue;
                // Before the details update every open request of the same document counts as the same request.
                $same = !$with_details || documents_entry_signature($open_row['document_type'], (string) $open_row['purpose'], (array) (json_decode((string) ($open_row['details'] ?? ''), true) ?: [])) === documents_entry_signature($item['type'], $item['purpose'], $item['details']);
                if ($same) throw new DocumentOpenRequestException('There is already an open request for a ' . $open_row['document_type'] . ' with the same details for this resident (' . $open_row['reference_code'] . ', ' . (documents_status_labels()[$open_row['status']] ?? $open_row['status']) . '). ' . ($open_row['status'] === 'approved' ? 'It is waiting to be released' : 'It is waiting for review') . '; change the purpose or details if this is a different request.', (int) $open_row['id'], (string) $open_row['reference_code'], (string) $open_row['status']);
            }
        }
        if (count($open_rows) + count($items) > $max_open) throw new RuntimeException('A resident can have at most ' . $max_open . ' open requests at a time' . ($open_rows !== [] ? ' (' . count($open_rows) . ' still open)' : '') . '.');
        $batch = $fees ? 'REQ-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4))) : null;
        $columns = 'resident_id, document_type, purpose, reference_code' . ($fees ? ', copies, batch_code' : '') . ($with_details ? ', details' : '') . ($with_needed ? ', needed_by' : '');
        $placeholders = ':resident_id, :document_type, :purpose, :reference' . ($fees ? ', :copies, :batch' : '') . ($with_details ? ', :details' : '') . ($with_needed ? ', :needed_by' : '');
        $insert = $connection->prepare("INSERT INTO document_requests ($columns) VALUES ($placeholders)");
        $ids = [];
        $references = [];
        foreach ($items as $item) {
            $reference = documents_generate_reference($connection);
            $params = ['resident_id' => $resident_id, 'document_type' => (string) $item['type'], 'purpose' => (string) $item['purpose'], 'reference' => $reference];
            if ($fees) $params += ['copies' => (int) $item['copies'], 'batch' => $batch];
            if ($with_details) $params['details'] = $item['details'] === [] ? null : json_encode($item['details'], JSON_UNESCAPED_UNICODE);
            if ($with_needed) $params['needed_by'] = $needed_by;
            $insert->execute($params);
            $id = (int) $connection->lastInsertId();
            documents_audit($connection, $id, 'document_requested', ['reference_code' => $reference, 'document_type' => (string) $item['type'], 'copies' => $fees ? (int) $item['copies'] : 1, 'batch_code' => $batch, 'needed_by' => $needed_by, 'resident_id' => $resident_id, 'source' => $source]);
            $ids[] = $id;
            $references[] = $reference;
        }
        // One notification per submission for the staff who process requests (linked to its first document).
        $who = $connection->prepare('SELECT first_name, middle_name, last_name, suffix FROM residents WHERE id = :id');
        $who->execute(['id' => $resident_id]);
        $names = [];
        foreach ($items as $item) $names[] = $item['type'] . ((int) $item['copies'] > 1 ? ' ×' . (int) $item['copies'] : '');
        documents_notify_staff($connection, $ids[0], 'New document request: ' . residents_full_name($who->fetch() ?: []),
            count($ids) . ' document' . (count($ids) === 1 ? '' : 's') . ': ' . implode(', ', $names) . '.' . ($needed_by !== null ? ' Needed by ' . date('D, M j, Y', strtotime($needed_by)) . '.' : '') . ' ' . ($source === 'online' ? 'Submitted online.' : 'Recorded by staff.') . ' Reference ' . $references[0] . (count($ids) > 1 ? ' and ' . (count($ids) - 1) . ' more' : '') . '.');
        $connection->commit();
        return ['ids' => $ids, 'references' => $references, 'batch' => $batch];
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        throw $exception;
    }
}

// ── Protected document renderer (shared by preview, print and — after approval — PDF) ─────────────

// Placeholders the renderer understands. Anything else in a template is shown as a visible [unknown] marker.
function documents_placeholders(): array
{
    return [
        'resident_full_name' => 'Resident full name',
        'resident_address' => 'Resident address',
        'resident_purok' => 'Resident Purok',
        'document_type' => 'Document type',
        'document_title' => 'Document title',
        'document_purpose' => 'Stated purpose',
        'document_date' => 'Document date',
        'request_reference' => 'Request reference number',
        'authorized_signatory_name' => 'Authorized signatory name',
        'authorized_signatory_position' => 'Authorized signatory position',
        'resident_name_caps' => 'Resident name (capitals, middle initial)',
        'resident_civil_status_text' => 'Resident civil status',
        'resident_civil_status_choice' => 'Resident civil status (or single/married/widow)',
        'resident_purok_label' => 'Resident Purok (e.g. Purok 1)',
        'resident_years_of_residency' => 'Years of residency',
        'issued_day' => 'Day issued',
        'issued_day_suffix' => 'Day suffix (st, nd, rd, th)',
        'issued_month' => 'Month issued',
        'issued_year' => 'Year issued',
        'business_name' => 'Name of business',
        'business_address' => 'Business address',
    ];
}

// Values come only from verified database records. Signatories are not stored yet, so their placeholders stay visibly
// unfilled instead of inventing names or positions.
function documents_placeholder_values(?array $request): array
{
    if ($request === null) return [];
    // Answers filled in on the request: printed details, and civil status / years of residency when the profile lacks them.
    $details = json_decode((string) ($request['details'] ?? ''), true);
    $details = is_array($details) ? $details : [];
    if (trim((string) ($request['civil_status'] ?? '')) === '' && isset($details['civil_status'])) $request['civil_status'] = (string) $details['civil_status'];
    if (($request['residency_start_year'] ?? null) === null && isset($details['years_of_residency'])) $request['residency_start_year'] = (int) date('Y') - (int) $details['years_of_residency'];
    $blank = str_repeat("\u{00A0}", 40);   // an empty line to fill in by hand, as on the paper form
    return [
        'business_name' => isset($details['business_name']) ? mb_strtoupper((string) $details['business_name']) : $blank,
        'business_address' => isset($details['business_address']) ? (string) $details['business_address'] : $blank,
        'resident_full_name' => residents_full_name($request),
        'resident_address' => residents_collapse((string) $request['address']),
        'resident_purok' => (string) $request['purok'],
        'document_type' => (string) $request['document_type'],
        'document_title' => mb_strtoupper((string) $request['document_type']),
        'document_purpose' => (string) $request['purpose'],
        'document_date' => date('F j, Y'),
        'request_reference' => (string) $request['reference_code'],
    ] + documents_official_format_values($request);
}

// Values used by the barangay's official document formats (Barangay Clearance, Certificate of Indigency), all taken from the
// resident's record and the issue date. Unknown civil status leaves a blank line to be filled in by hand (Clearance) or the
// printed "single/married/widow" choice (Indigency), as on the paper forms.
function documents_official_format_values(array $request): array
{
    $middle = residents_collapse((string) ($request['middle_name'] ?? ''));
    $name = residents_collapse(implode(' ', [(string) $request['first_name'], $middle !== '' ? mb_substr($middle, 0, 1) . '.' : '', (string) $request['last_name'], (string) ($request['suffix'] ?? '')]));
    $civil = ['single' => 'single', 'married' => 'married', 'widowed' => 'widow', 'separated' => 'separated'][(string) ($request['civil_status'] ?? '')] ?? '';
    $day = (int) date('j');
    $suffix = in_array($day % 100, [11, 12, 13], true) ? 'th' : (['st', 'nd', 'rd'][$day % 10 - 1] ?? 'th');
    return [
        'resident_name_caps' => mb_strtoupper($name),
        'resident_civil_status_text' => $civil !== '' ? $civil : str_repeat("\u{00A0}", 16),
        'resident_civil_status_choice' => $civil !== '' ? $civil : 'single/married/widow',
        'resident_purok_label' => residents_purok_label((string) $request['purok']),
        // Blank line (to fill in by hand) when the years of residency are not recorded.
        'resident_years_of_residency' => ($years = residents_years_of_residency($request['residency_start_year'] ?? null)) !== null ? (string) $years : str_repeat("\u{00A0}", 6),
        'issued_day' => (string) $day,
        'issued_day_suffix' => $suffix,
        'issued_month' => date('F'),
        'issued_year' => date('Y'),
    ];
}

// Keeps only a small allowlist of formatting tags with a class attribute; removes scripts, styles, event handlers,
// links, forms and every other attribute, so template content can never execute code.
function documents_sanitize_template(string $html): string
{
    $allowed = ['div', 'p', 'br', 'strong', 'b', 'em', 'i', 'u', 'sup', 'span', 'h1', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'header', 'footer', 'section', 'hr'];
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><div id="sjq-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $root = $document->getElementById('sjq-root');
    if ($root === null) return '';
    $walk = static function (DOMNode $node) use (&$walk, $allowed): void {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (!in_array($tag, $allowed, true)) {
                    // Dangerous containers are dropped with their content; other unknown tags keep only their text.
                    if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta', 'form', 'input', 'button', 'textarea', 'select', 'svg', 'math', 'template'], true)) {
                        $node->removeChild($child);
                        continue;
                    }
                    $walk($child);
                    while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                    $node->removeChild($child);
                    continue;
                }
                foreach (iterator_to_array($child->attributes) as $attribute) {
                    $keep = $attribute->name === 'class' && preg_match('/^[a-z0-9 _-]{1,120}$/i', $attribute->value);
                    if (!$keep) $child->removeAttribute($attribute->name);
                }
                $walk($child);
            } elseif ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);
            }
        }
    };
    $walk($root);
    $out = '';
    foreach ($root->childNodes as $child) $out .= $document->saveHTML($child);
    return $out;
}

// Sanitizes the template, then replaces {{placeholder}} tokens with HTML-escaped values. Missing values render as a
// visible bracketed label (for example "[Authorized signatory name]") so nothing is silently fabricated.
function documents_render_template(string $template_html, array $values): string
{
    $safe = documents_sanitize_template($template_html);
    $labels = documents_placeholders();
    return (string) preg_replace_callback('/\{\{\s*([a-z_]{1,60})\s*\}\}/', static function (array $match) use ($values, $labels): string {
        $key = $match[1];
        if (isset($values[$key]) && $values[$key] !== '') return e($values[$key]);
        return '<span class="doc-missing">[' . e($labels[$key] ?? 'Unknown placeholder: ' . $key) . ']</span>';
    }, $safe);
}

// Development-only sample layout shipped as a file (never stored in the database, never approved). It is neutral for every
// document type: the title comes from {{document_title}} and the body contains no certification wording. Any approved
// template for the type (documents_type_template) always takes priority over it.
function documents_sample_template(): string
{
    $path = __DIR__ . '/../templates/documents/sample_barangay_clearance.html';
    return is_file($path) ? (string) file_get_contents($path) : '';
}

// Featured (Frequently Used) templates: approved, non-sample templates of active types, max four, in slot order.
// Returns [] until the template tables exist; nothing is created or approved automatically.
function documents_featured_templates(PDO $connection): array
{
    if (!documents_templates_installed($connection)) return [];
    return $connection->query("SELECT t.id, t.title, ty.name AS document_type, ty.description FROM document_featured_templates f INNER JOIN document_templates t ON t.id = f.document_template_id INNER JOIN document_types ty ON ty.id = t.document_type_id WHERE t.status = 'approved' AND t.is_development_sample = 0 AND ty.is_active = 1 ORDER BY f.position LIMIT 4")->fetchAll();
}

// One approved, active, non-sample template by ID (used to validate template shortcuts server-side), or null.
function documents_approved_template(PDO $connection, int $template_id): ?array
{
    if (!documents_templates_installed($connection)) return null;
    $statement = $connection->prepare("SELECT t.id, t.title, ty.name AS document_type FROM document_templates t INNER JOIN document_types ty ON ty.id = t.document_type_id WHERE t.id = :id AND t.status = 'approved' AND t.is_development_sample = 0 AND ty.is_active = 1 LIMIT 1");
    $statement->execute(['id' => $template_id]);
    return $statement->fetch() ?: null;
}

// The latest approved, non-sample template for an active document type (by name), or null. Never falls back to the sample.
function documents_type_template(PDO $connection, string $document_type): ?array
{
    if (!documents_templates_installed($connection)) return null;
    $statement = $connection->prepare("SELECT t.id, t.title, t.version_no, t.body FROM document_templates t INNER JOIN document_types ty ON ty.id = t.document_type_id WHERE ty.name = :type AND ty.is_active = 1 AND t.status = 'approved' AND t.is_development_sample = 0 ORDER BY t.version_no DESC LIMIT 1");
    $statement->execute(['type' => $document_type]);
    return $statement->fetch() ?: null;
}

// The barangay's official paper formats, shipped as template files (provided by the barangay): used for preview and printing
// when no database-approved template exists for the type. 'layout' => 'official-format' tells the page to render the sheet
// full-bleed (the format draws its own page border, seals and watermark).
function documents_official_format_files(): array
{
    return [
        'Barangay Clearance' => ['file' => 'barangay_clearance.html', 'title' => 'Barangay Clearance — Official Format'],
        'Certificate of Indigency' => ['file' => 'certificate_of_indigency.html', 'title' => 'Certificate of Indigency — Official Format'],
        'Business Clearance' => ['file' => 'business_clearance.html', 'title' => 'Business Clearance — Official Format'],
        'Certificate of Good Moral Character' => ['file' => 'good_moral_certification.html', 'title' => 'Good Moral Certification — Official Format'],
        'Certificate of Residency' => ['file' => 'certificate_of_residency.html', 'title' => 'Certificate of Residency — Official Format'],
    ];
}

function documents_official_format_template(string $document_type): ?array
{
    $format = documents_official_format_files()[$document_type] ?? null;
    $path = $format ? __DIR__ . '/../templates/documents/' . $format['file'] : null;
    if ($path === null || !is_file($path)) return null;
    return ['id' => null, 'title' => $format['title'], 'version_no' => 1, 'body' => (string) file_get_contents($path), 'layout' => 'official-format'];
}

// Template used for preview and printing: a database-approved template first, then the barangay's official format file.
function documents_print_template(PDO $connection, string $document_type): ?array
{
    return documents_type_template($connection, $document_type) ?? documents_official_format_template($document_type);
}

// ── Status-based actions (shared by the list and the details page; document_action.php enforces the same rules) ──

// Actions staff may start for a status. Processing / Ready for Release only exist after the database update.
function documents_status_actions(string $status): array
{
    return match ($status) {
        'pending', 'processing' => ['approve', 'reject'],
        'approved' => ['release'], // an approved request only proceeds to release (no Cancel Request action)
        'ready_for_release' => ['release'],
        default => [],
    };
}

// Release checklist for an approved request. Items the current database cannot record are reported as unmet, so the
// Release workflow shows exactly what is missing instead of releasing without verification.
function documents_release_requirements(PDO $connection, array $request): array
{
    $installed = documents_templates_installed($connection);
    $needs_update = 'Needs the Documents database update';
    return [
        ['Request approved', in_array($request['status'], ['approved', 'ready_for_release'], true), null],
        ['Approved document template available', false, $installed ? 'No approved template for this type' : 'Template library not installed'],
        ['Document prepared', false, $needs_update],
        ['Physical signing confirmed', false, $needs_update],
        ['Payment verified or exemption recorded', false, 'No fee or payment records yet — needs the Documents database update and the official fee schedule'],
        ['Claimant identity verified', false, 'No claimant verification records yet — needs the Documents database update'],
        ['Representative authorization (when not the resident)', false, $needs_update],
    ];
}

// Blocked-action explanations, also used by document_action.php so the page and the endpoint say the same thing.
function documents_blocked_message(string $action): string
{
    return match ($action) {
        'release' => 'Release is not available yet: claimant verification, physical-signing confirmation and payment verification cannot be recorded until the Documents database update is approved and imported. The request stays Approved.',
        'cancel' => 'Approved requests cannot be cancelled; they proceed to release. The request stays Approved.',
        default => 'This action is not available.',
    };
}

// ── Development test release (retired) ─────────────────────────────────────────
// The session-only test release is switched off: the official Release (document_action.php) now saves the release, so
// a request is never shown as "Released (Test)" while its saved status is still Approved.
function documents_test_release_enabled(): bool
{
    return false;
}

// The current user's test release for a request, or null. Test releases live only in this user's server-side session:
// document_requests cannot tell a test release from an official one, so nothing is written to the database.
function documents_test_release(array $request): ?array
{
    if (!documents_test_release_enabled() || $request['status'] !== 'approved') return null;
    return $_SESSION['documents_test_releases'][(int) $request['id']] ?? null;
}

function documents_test_release_badge(): string
{
    return '<span class="resident-status document-test-badge">Released (Test)</span>';
}

// Status-dependent action buttons. Every button opens the shared confirmation dialog first; nothing is submitted on click.
// $return is a validated list query string ('' for the details page) so the list can be restored after the action.
// Buttons use the shared .doc-action-btn style; the caller's .doc-action-group container sets their size.
function documents_action_buttons(PDO $connection, array $request, string $return = ''): string
{
    if (!documents_can_process()) return '';
    // A test-released request shows the Released state: no processing actions (the details page offers Reset Test Release).
    if (documents_test_release($request) !== null) return '';
    $name = residents_full_name($request);
    $rows = [['Reference', $request['reference_code']], ['Resident', $name], ['Document type', $request['document_type']], ['Current status', documents_status_labels()[$request['status']] ?? ucfirst($request['status'])]];
    if (!empty($request['needed_by'])) $rows[] = ['Date needed', documents_format_date($request['needed_by']) . (($label = documents_needed_label($request['needed_by'], $request['status'])) !== null ? ' — ' . $label[0] : '')];
    $release_message = 'Hand the signed document to the resident or their representative, then record who received it. The request becomes Released and the resident may request this document again.';
    if (documents_fees_ready($connection)) {
        $amount = documents_amount($connection, $request);
        $rows[] = ['Copies', (string) $amount['copies']];
        if ($amount['total'] !== null) $rows[] = [$amount['final'] ? 'Amount to pay' : 'Amount to pay (on approval)', (float) $amount['total'] > 0 ? documents_peso($amount['total']) . ' (' . documents_peso($amount['unit']) . ' × ' . $amount['copies'] . ')' : 'Free'];
        if ($amount['final'] && (float) $amount['total'] > 0) $release_message = 'Collect ' . documents_peso($amount['total']) . ' from the claimant and hand over the signed document, then record who received it. The payment is recorded automatically in Financial Management for the Treasurer.';
    }
    $details = json_encode($rows, JSON_UNESCAPED_UNICODE);
    $hidden = csrf_field() . '<input type="hidden" name="id" value="' . e((string) $request['id']) . '">' . ($return !== '' ? '<input type="hidden" name="return" value="' . e($return) . '">' : '');
    $html = '';
    foreach (documents_status_actions($request['status']) as $action) {
        $html .= match ($action) {
            'approve' => '<form method="post" action="document_action.php" class="doc-action-form">' . $hidden . '<input type="hidden" name="action" value="approve"><button class="btn doc-action-btn is-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Confirm Document Approval" data-dialog-message="Are you sure you want to approve this document request?" data-dialog-details="' . e($details) . '" data-dialog-confirm="Confirm Approval" data-dialog-dismiss="Cancel">Approve</button></form>',
            'reject' => '<form method="post" action="document_action.php" class="doc-action-form">' . $hidden . '<input type="hidden" name="action" value="reject"><input type="hidden" name="reason" value=""><button class="btn doc-action-btn is-danger" type="submit" data-form-confirm="custom" data-dialog-heading="Reject Document Request" data-dialog-message="The reason is recorded and shown to the resident." data-dialog-details="' . e($details) . '" data-dialog-reason="Reason for Rejection" data-dialog-confirm="Confirm Rejection" data-dialog-dismiss="Cancel" data-dialog-danger="true">Reject</button></form>',
            // Official release: records the release date and time, the releasing staff member and the person who received it.
            'release' => '<form method="post" action="document_action.php" class="doc-action-form">' . $hidden . '<input type="hidden" name="action" value="release"><input type="hidden" name="reason" value=""><button class="btn doc-action-btn is-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Release Document" data-dialog-message="' . e($release_message) . '" data-dialog-details="' . e($details) . '" data-dialog-reason="Received by (full name of the person who claimed the document)" data-dialog-confirm="Confirm Release" data-dialog-dismiss="Cancel">Release</button></form>',
            default => '',
        };
    }
    return $html;
}

// True once the approved template tables exist (the review-only migration has been imported).
function documents_templates_installed(PDO $connection): bool
{
    static $installed = null;
    if ($installed === null) {
        $check = $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('document_types', 'document_templates', 'document_featured_templates')");
        $installed = (int) $check->fetchColumn() === 3;
    }
    return $installed;
}
