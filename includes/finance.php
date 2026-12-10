<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/navigation.php';
require_once __DIR__ . '/residents.php';

// Financial Management — access control (Phase 1).
//   Barangay Treasurer   : full access (record, edit before approval, cancel, release, budget, categories, reports).
//   System Administrator : views everything and approves or rejects disbursements (the Punong Barangay role was removed
//                          by the owner on 2026-10-04); cannot create, edit, release or cancel, nor set the budget or
//                          beginning balance.
//   Punong Barangay      : kept for any existing account (view, reports); no longer approves.
//   Everyone else: no access.
// Every page and action calls finance_require(); buttons are hidden with finance_can(). The role is re-read from the
// database on each request, so an account whose role was changed (or that was suspended) loses access at once, even
// before it signs out.

function finance_permissions(): array
{
    return [
        'view' => ['treasurer', 'punong_barangay', 'super_admin'],
        'create' => ['treasurer'],
        'edit' => ['treasurer'],
        'cancel' => ['treasurer'],
        'release' => ['treasurer'],
        'approve' => ['super_admin'],
        'budget' => ['treasurer'],
        'budget_lock' => ['super_admin'],   // Approve & Lock / Unlock the year's budget (migration 20261208_finance_budget_lock)
        'close_month' => ['treasurer'],     // Month Closing: close a month, ask to reopen it (migration 20261209_finance_month_closing)
        'reopen_month' => ['super_admin'],  // Month Closing: reopen the latest closed month (with a reason) or decline a request
        'categories' => ['treasurer'],
        'reports' => ['treasurer', 'punong_barangay', 'super_admin'],
        'audit' => ['treasurer', 'punong_barangay', 'super_admin'],
    ];
}

// The signed-in user's current role from the database (null when signed out, not active, or changed since sign-in).
function finance_role(): ?string
{
    static $cache = [];
    $user = current_user();
    if ($user === null) return null;
    $id = (int) $user['id'];
    if (!array_key_exists($id, $cache)) {
        try {
            $statement = db()->prepare('SELECT role, status FROM users WHERE id = :id LIMIT 1');
            $statement->execute(['id' => $id]);
            $row = $statement->fetch();
            $cache[$id] = $row && $row['status'] === 'active' && $row['role'] === ($user['role'] ?? null) ? (string) $row['role'] : null;
        } catch (PDOException) {
            $cache[$id] = null;
        }
    }
    return $cache[$id];
}

function finance_can(string $action): bool
{
    $role = finance_role();
    return $role !== null && in_array($role, finance_permissions()[$action] ?? [], true);
}

function finance_require(string $action = 'view'): void
{
    require_auth();
    if (!finance_can($action)) { http_response_code(403); exit('Access denied.'); }
}

function finance_role_label(?string $role = null): string
{
    return ['treasurer' => 'Barangay Treasurer', 'punong_barangay' => 'Punong Barangay', 'super_admin' => 'System Administrator'][$role ?? (string) finance_role()] ?? '';
}


function finance_peso(mixed $value): string
{
    return '₱' . number_format((float) $value, 2);
}

// ── Phase 2: collections and disbursements (migration 20261004_finance_transactions) ─────────────────────────────

const FINANCE_ATTACHMENT_MAX_BYTES = 10 * 1024 * 1024;

function finance_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $check = $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('finance_categories', 'finance_transactions', 'finance_attachments')");
        $ready = (int) $check->fetchColumn() === 3;
    }
    return $ready;
}

function finance_types(): array
{
    return ['income' => 'Income', 'expense' => 'Expense'];
}

function finance_statuses(): array
{
    return ['posted' => 'Posted', 'pending_approval' => 'Pending Approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'released' => 'Released', 'cancelled' => 'Cancelled'];
}

// Labels for every stored mode (older records may still show Check, Bank Transfer or Other).
function finance_payment_modes(): array
{
    return ['cash' => 'Cash', 'check' => 'Check', 'bank_transfer' => 'Bank Transfer', 'other' => 'Other'];
}

// Modes allowed for new collections ($for = 'collection') and releases ('release'). Before the Cash in Bank migration
// (20261209_finance_bank_accounts) the barangay accepts and pays out cash only. After it, a collection is received in
// cash (Cash on Hand) or deposited straight to the bank (Cash in Bank, e.g. the NTA share), and a disbursement is paid in
// cash (from Cash on Hand) or by check or bank transfer (from Cash in Bank).
function finance_payment_mode_options(string $for = 'collection'): array
{
    if (!finance_bank_ready(db())) return ['cash' => 'Cash'];
    return $for === 'release'
        ? ['cash' => 'Cash (from Cash on Hand)', 'check' => 'Check (from Cash in Bank)', 'bank_transfer' => 'Bank Transfer (from Cash in Bank)']
        : ['cash' => 'Cash (into Cash on Hand)', 'bank_transfer' => 'Direct bank deposit (into Cash in Bank)'];
}

// ── Cash on Hand and Cash in Bank (migration 20261209_finance_bank_accounts) ─────────────────────────────────────
// Each posted collection and released disbursement belongs to one account (finance_transactions.fund_account), decided
// by its mode of payment. Deposits (cash to bank) and Withdrawals (bank to cash) in finance_transfers move money between
// them without changing the total. Records from before the migration all count in Cash on Hand.

function finance_bank_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = (int) $connection->query("SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_transfers')
            + (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'finance_transactions' AND COLUMN_NAME = 'fund_account') OR (TABLE_NAME = 'finance_opening_balances' AND COLUMN_NAME = 'bank_amount')))")->fetchColumn() === 3;
    }
    return $ready;
}

function finance_accounts(): array
{
    return ['cash' => 'Cash on Hand', 'bank' => 'Cash in Bank'];
}

// The account a mode of payment uses: check and bank transfer are Cash in Bank, everything else Cash on Hand.
function finance_mode_account(?string $mode): string
{
    return in_array((string) $mode, ['check', 'bank_transfer'], true) ? 'bank' : 'cash';
}

function finance_transfer_kinds(): array
{
    return ['deposit' => 'Deposit (Cash on Hand to Cash in Bank)', 'withdrawal' => 'Withdrawal (Cash in Bank to Cash on Hand)'];
}

// The beginning balance split into its two accounts, in cents (all Cash on Hand before the migration).
function finance_opening_split(?array $opening): array
{
    if ($opening === null) return ['cash' => 0, 'bank' => 0];
    $bank = finance_cents((string) ($opening['bank_amount'] ?? '0'));
    return ['cash' => finance_cents((string) $opening['amount']) - $bank, 'bank' => $bank];
}

// Net movement of one account per day ('Y-m-d' => signed cents): its posted collections, its released disbursements and
// the transfers (a deposit takes money out of Cash on Hand and puts it in Cash in Bank; a withdrawal the other way).
// $exclude / $exclude_transfer leave one record out; $before keeps only the days before that date.
function finance_account_days(PDO $connection, string $account, int $exclude = 0, int $exclude_transfer = 0, ?string $before = null): array
{
    $sign = $account === 'bank' ? 1 : -1;
    $statement = $connection->prepare("SELECT d, SUM(v) AS v FROM (
            SELECT transaction_date AS d, amount AS v FROM finance_transactions WHERE type = 'income' AND status = 'posted' AND fund_account = :a1 AND id <> :x1
            UNION ALL SELECT release_date AS d, 0 - amount AS v FROM finance_transactions WHERE type = 'expense' AND status = 'released' AND fund_account = :a2 AND id <> :x2
            UNION ALL SELECT transfer_date AS d, CASE WHEN kind = 'deposit' THEN :s1 * amount ELSE :s2 * amount END AS v FROM finance_transfers WHERE status = 'posted' AND id <> :x3
        ) m" . ($before !== null ? ' WHERE d < :before' : '') . ' GROUP BY d ORDER BY d');
    $statement->execute(['a1' => $account, 'a2' => $account, 'x1' => $exclude, 'x2' => $exclude, 's1' => $sign, 's2' => -$sign, 'x3' => $exclude_transfer] + ($before !== null ? ['before' => $before] : []));
    $days = [];
    foreach ($statement->fetchAll() as $row) $days[(string) $row['d']] = finance_cents($row['v']);
    return $days;
}

// Current balance of each account in cents (['cash' => …, 'bank' => …]); the beginning balance is always included.
// With $before, the balance at the start of that day (the beginning balance counts when dated on or before $to).
function finance_account_balances(PDO $connection, ?string $before = null, ?string $to = null): array
{
    $opening = finance_opening($connection);
    $split = $opening !== null && ($to === null || (string) $opening['as_of_date'] <= $to) ? finance_opening_split($opening) : ['cash' => 0, 'bank' => 0];
    if (!finance_bank_ready($connection)) {
        $total = finance_lowest_balance_days($connection, 0, $before);
        return ['cash' => $split['cash'] + $split['bank'] + array_sum($total), 'bank' => 0];
    }
    foreach (['cash', 'bank'] as $account) $split[$account] += array_sum(finance_account_days($connection, $account, 0, 0, $before));
    return $split;
}

function finance_status_badge(string $status): string
{
    $tone = ['posted' => 'active', 'pending_approval' => 'pending', 'approved' => 'moved', 'rejected' => 'deceased', 'released' => 'active', 'cancelled' => 'inactive'][$status] ?? 'inactive';
    return '<span class="resident-status resident-status-' . e($tone) . '">' . e(finance_statuses()[$status] ?? ucfirst($status)) . '</span>';
}

function finance_format_date(?string $value): string
{
    if (!$value) return '';
    $date = date_create($value);
    return $date ? $date->format('M j, Y') : $value;
}

function finance_format_datetime(?string $value): string
{
    if (!$value) return '';
    $date = date_create($value);
    return $date ? $date->format('M j, Y g:i A') : $value;
}

function finance_valid_date(string $value): ?DateTimeImmutable
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $parsed && $parsed->format('Y-m-d') === $value ? $parsed : null;
}

// A collection of this amount or more needs a confirmation tick ("the amount is correct") before it is posted, to catch
// typing errors such as an extra zero. It is not a maximum: no limit per official receipt was found in the COA/DBM rules,
// so since 2026-12-09 larger collections are allowed once confirmed. Allotments and donations need no confirmation.
function finance_collection_confirm_from(): string
{
    return '10000.00';
}

// Collections that need no amount confirmation: the Allotment (NTA share, the barangay's fund) and donations (an income
// category whose name starts with "Donation", e.g. Donations). See finance_collection_confirm_from().
function finance_collection_unlimited(?array $category): bool
{
    if ($category === null || ($category['type'] ?? 'income') !== 'income') return false;
    return (int) ($category['is_allotment'] ?? 0) === 1 || str_starts_with(mb_strtolower(trim((string) ($category['name'] ?? '')), 'UTF-8'), 'donation');
}

// "12,300.5" → "12300.50"; null when not a positive amount with at most two decimals (max 99,999,999,999.99).
function finance_parse_amount(string $value): ?string
{
    $value = str_replace([',', ' ', '₱'], '', trim($value));
    if (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $value)) return null;
    [$whole, $cents] = array_pad(explode('.', $value), 2, '');
    $normalized = ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0');
    $normalized .= '.' . str_pad($cents, 2, '0');
    return $normalized === '0.00' ? null : $normalized;
}

// ── Categories ─────────────────────────────────────────────────────────────────

// Categories for a form: active ones of the type (or all types), plus the one already on a record.
function finance_categories(PDO $connection, ?string $type = null, ?int $include_id = null, bool $all = false): array
{
    $where = [];
    $params = [];
    if ($type !== null) { $where[] = 'type = :type'; $params['type'] = $type; }
    if (!$all) { $where[] = '(is_active = 1 OR id = :include)'; $params['include'] = $include_id ?? 0; }
    $statement = $connection->prepare('SELECT id, name, type, is_allotment, is_active FROM finance_categories' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY type, sort_order, name');
    $statement->execute($params);
    return $statement->fetchAll();
}

function finance_category(PDO $connection, int $id): ?array
{
    $statement = $connection->prepare('SELECT id, name, type, is_allotment, is_active FROM finance_categories WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

// A category name as typed (spaces collapsed): 2 to 80 letters, numbers and simple punctuation. Null when valid.
function finance_category_name_error(string $name): ?string
{
    return mb_strlen($name) < 2 || mb_strlen($name) > 80 || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\s&.,\'()\/\-]*$/u', $name) ? 'Enter a category name of 2 to 80 characters.' : null;
}

// Adds a category (Treasurer: Categories page, or "Add a new category" on the record form) and records it in the audit
// log. Names are unique across Income and Expense; a duplicate throws a PDOException with error 1062.
function finance_category_create(PDO $connection, string $name, string $type): int
{
    $connection->prepare('INSERT INTO finance_categories (name, type, created_by) VALUES (:name, :type, :user)')->execute(['name' => $name, 'type' => $type, 'user' => current_user()['id']]);
    $id = (int) $connection->lastInsertId();
    residents_audit($connection, 'finance_category', $id, 'finance_category_created', ['name' => $name, 'type' => $type]);
    return $id;
}

// ── Transactions ───────────────────────────────────────────────────────────────

function finance_find(PDO $connection, int $id, bool $lock = false): ?array
{
    $statement = $connection->prepare('SELECT t.*, c.name AS category_name, c.is_allotment, r.first_name, r.middle_name, r.last_name, r.suffix, cu.name AS created_by_name, uu.name AS updated_by_name, au.name AS approved_by_name, ju.name AS rejected_by_name, ru.name AS released_by_name, xu.name AS cancelled_by_name FROM finance_transactions t INNER JOIN finance_categories c ON c.id = t.category_id LEFT JOIN residents r ON r.id = t.resident_id LEFT JOIN users cu ON cu.id = t.created_by LEFT JOIN users uu ON uu.id = t.updated_by LEFT JOIN users au ON au.id = t.approved_by LEFT JOIN users ju ON ju.id = t.rejected_by LEFT JOIN users ru ON ru.id = t.released_by LEFT JOIN users xu ON xu.id = t.cancelled_by WHERE t.id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

// Next automatic number: DV-2026-12-0045 (expenses: year, month of issue and a serial with ONE series per year, as in
// COA/BLGF voucher numbering; the serial continues across months and restarts every new year, so DV-2026-12-0045 is
// followed by DV-2027-01-0001), NTA-2026-01 … (allotments). Older DVs keep their numbers (DV-2026-0001). Called inside
// the saving transaction; the UNIQUE keys (ref_kind, ref_year, ref_seq) and (reference_no) are the final guard.
function finance_next_reference(PDO $connection, string $kind, int $year, int $month = 0): array
{
    $statement = $connection->prepare('SELECT COALESCE(MAX(ref_seq), 0) FROM finance_transactions WHERE ref_kind = :kind AND ref_year = :year FOR UPDATE');
    $statement->execute(['kind' => $kind, 'year' => $year]);
    $seq = (int) $statement->fetchColumn() + 1;
    $month = $month >= 1 && $month <= 12 ? $month : (int) date('n');
    return ['reference_no' => $kind === 'dv' ? sprintf('DV-%d-%02d-%04d', $year, $month, $seq) : sprintf('NTA-%d-%02d', $year, $seq), 'ref_kind' => $kind, 'ref_year' => $year, 'ref_seq' => $seq];
}

// ── Cash position (blocks a disbursement the fund cannot cover) ──────────────────────────────────────────────────
// Current balance   = beginning balance + posted collections (cancelled ORs excluded) − released disbursements.
// Committed         = disbursements Pending Approval or Approved but not yet released (rejected/cancelled never count).
// Available for DVs = current balance − committed. $exclude_id leaves one disbursement out of "committed" (the one being
// edited, approved or released), so it is not counted against itself. $approved_only counts only Approved disbursements
// as committed: used at release, where an approved voucher is not held back by others that are merely pending.
function finance_cash_position(PDO $connection, int $exclude_id = 0, bool $approved_only = false): array
{
    $statement = $connection->prepare("SELECT COALESCE(SUM(CASE WHEN type = 'income' AND status = 'posted' THEN amount END), 0) AS collections,
            COALESCE(SUM(CASE WHEN type = 'expense' AND status = 'released' THEN amount END), 0) AS released,
            COALESCE(SUM(CASE WHEN type = 'expense' AND status IN (" . ($approved_only ? "'approved'" : "'pending_approval', 'approved'") . ") AND id <> :exclude THEN amount END), 0) AS committed
        FROM finance_transactions");
    $statement->execute(['exclude' => $exclude_id]);
    $row = $statement->fetch();
    $opening = finance_opening($connection);
    $balance = ($opening !== null ? finance_cents($opening['amount']) : 0) + finance_cents($row['collections']) - finance_cents($row['released']);
    $committed = finance_cents($row['committed']);
    // The two accounts add up to the balance (transfers move money between them).
    $accounts = finance_bank_ready($connection) ? finance_account_balances($connection) : ['cash' => $balance, 'bank' => 0];
    return ['balance' => finance_from_cents($balance), 'committed' => finance_from_cents($committed), 'available' => finance_from_cents($balance - $committed), 'cash' => finance_from_cents($accounts['cash']), 'bank' => finance_from_cents($accounts['bank'])];
}

// Null when the fund can cover $amount, otherwise the message that blocks the save, approval or release. Saving and
// approving use "Available for new DVs"; releasing an approved DV only needs the cash on hand less the OTHER approved
// DVs (pending ones wait their turn), so it is never paid out of money the fund does not hold.
// At release, $account (cash / bank, from the mode of payment) must also hold the amount itself.
function finance_cash_error(PDO $connection, string $amount, int $exclude_id = 0, string $action = 'saved', ?string $account = null): ?string
{
    $release = $action === 'released';
    $cash = finance_cash_position($connection, $exclude_id, $release);
    if (finance_cents($amount) <= finance_cents($cash['available'])) {
        if ($account === null || !finance_bank_ready($connection) || finance_cents($amount) <= finance_cents($cash[$account])) return null;
        $other = $account === 'cash' ? 'bank' : 'cash';
        $labels = finance_accounts();
        return 'Not enough ' . $labels[$account] . ': this disbursement of ' . finance_peso($amount) . ' cannot be paid ' . ($account === 'cash' ? 'in cash' : 'from the bank') . '. ' . $labels[$account] . ' has ' . finance_peso($cash[$account]) . ' and ' . $labels[$other] . ' has ' . finance_peso($cash[$other]) . '. ' . ($account === 'cash' ? 'Pay by check or bank transfer, or record a Withdrawal from the bank first.' : 'Pay in cash, or record a Deposit to the bank first.');
    }
    return 'Not enough cash: this disbursement of ' . finance_peso($amount) . ' cannot be ' . $action . '. ' . ($release ? 'Cash available for release' : 'Available for new disbursements') . ' is ' . finance_peso(max(0, finance_cents($cash['available'])) / 100) . ' (current balance ' . finance_peso($cash['balance']) . ' less ' . finance_peso($cash['committed']) . ' for other disbursements ' . ($release ? 'approved but not yet released' : 'pending approval or approved but not yet released') . ').';
}

// Serializes the cash checks of saves, approvals and releases (MySQL/MariaDB named lock, released with the connection
// or by finance_cash_unlock), so two disbursements cannot both be passed against the same cash at the same moment.
function finance_cash_lock(PDO $connection): void
{
    $statement = $connection->query("SELECT GET_LOCK('sjqibms_finance_cash', 10)");
    if ((int) $statement->fetchColumn() !== 1) throw new RuntimeException('Another financial transaction is being saved. Please try again.');
}

function finance_cash_unlock(PDO $connection): void
{
    try { $connection->query("SELECT RELEASE_LOCK('sjqibms_finance_cash')"); } catch (PDOException) {}
}

// ── OR number sequence (gap warning) ─────────────────────────────────────────────────────────────────────────────
// Official receipts are numbered OR-YYYY-n. Every OR on record counts as used, cancelled ones included (a cancelled OR
// is accounted for, not missing). Returns the missing ranges per year between the lowest and highest OR of that year:
// ['ranges' => [['from' => 'OR-2026-0583', 'to' => 'OR-2026-0585', 'count' => 3], ...], 'missing' => total].
function finance_or_gaps(PDO $connection, ?int $year = null): array
{
    $statement = $connection->prepare("SELECT reference_no FROM finance_transactions WHERE ref_kind = 'or'" . ($year !== null ? ' AND reference_no LIKE :prefix' : ''));
    $statement->execute($year !== null ? ['prefix' => 'OR-' . $year . '-%'] : []);
    $years = [];
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $reference) {
        if (!preg_match('/^OR-(\d{4})-(\d{1,10})$/', (string) $reference, $m)) continue;
        $years[$m[1]]['numbers'][(int) $m[2]] = true;
        $years[$m[1]]['width'] = max($years[$m[1]]['width'] ?? 0, strlen($m[2]));
    }
    ksort($years);
    $ranges = [];
    $missing = 0;
    foreach ($years as $y => $info) {
        $numbers = array_keys($info['numbers']);
        sort($numbers);
        $format = static fn (int $n): string => sprintf('OR-%s-%0' . $info['width'] . 'd', $y, $n);
        for ($i = 1, $count = count($numbers); $i < $count; $i++) {
            if ($numbers[$i] - $numbers[$i - 1] <= 1) continue;
            $from = $numbers[$i - 1] + 1;
            $to = $numbers[$i] - 1;
            $ranges[] = ['from' => $format($from), 'to' => $format($to), 'count' => $to - $from + 1];
            $missing += $to - $from + 1;
        }
    }
    return ['ranges' => $ranges, 'missing' => $missing];
}

// One-line warning for the gaps (null when the sequence is complete); at most $limit ranges are named.
function finance_or_gap_message(array $gaps, int $limit = 5): ?string
{
    if ($gaps['ranges'] === []) return null;
    $named = array_map(static fn (array $r): string => $r['count'] === 1 ? $r['from'] : $r['from'] . ' to ' . $r['to'], array_slice($gaps['ranges'], 0, $limit));
    $more = count($gaps['ranges']) - count($named);
    return 'Gap in the OR number sequence: ' . number_format($gaps['missing']) . ' OR number' . ($gaps['missing'] === 1 ? ' is' : 's are') . ' not recorded (' . implode(', ', $named) . ($more > 0 ? ', and ' . $more . ' more range' . ($more === 1 ? '' : 's') : '') . '). Record the missing collections, or record and cancel any spoiled receipts so every OR is accounted for.';
}

function finance_resident(PDO $connection, int $id): ?array
{
    $statement = $connection->prepare('SELECT id, first_name, middle_name, last_name, suffix, purok, status FROM residents WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
}

// Disbursements (DVs) linked to a resident, newest first, for "Payments received" on the resident's profile. Every
// status is listed (rejected and cancelled ones are shown as such); only released ones count as paid.
function finance_resident_payments(PDO $connection, int $resident_id, int $limit = 100): array
{
    $statement = $connection->prepare("SELECT t.id, t.reference_no, t.transaction_date, t.release_date, t.description, t.amount, t.status, c.name AS category_name FROM finance_transactions t INNER JOIN finance_categories c ON c.id = t.category_id WHERE t.resident_id = :resident AND t.type = 'expense' ORDER BY t.transaction_date DESC, t.id DESC LIMIT :limit");
    $statement->bindValue('resident', $resident_id, PDO::PARAM_INT);
    $statement->bindValue('limit', $limit, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

// Fields the Treasurer enters. payment_mode / check_no are entered for Income here and for Expenses at release.
// payee_tin (disbursements only) is included once its migration (20261208_finance_payee_tin.sql) has been run.
function finance_fields(): array
{
    $fields = ['transaction_date', 'category_id', 'description', 'amount', 'payor_or_payee', 'resident_id', 'payment_mode', 'check_no', 'remarks'];
    if (finance_payee_tin_ready(db())) $fields[] = 'payee_tin';
    if (finance_bank_ready(db())) $fields[] = 'fund_account';
    return $fields;
}

// True once finance_transactions has the approval_remarks column (20261209_finance_approval_remarks.sql).
function finance_approval_remarks_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_transactions' AND COLUMN_NAME = 'approval_remarks'")->fetchColumn() === 1;
    return $ready;
}

// True once finance_transactions has the payee_tin column.
function finance_payee_tin_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_transactions' AND COLUMN_NAME = 'payee_tin'")->fetchColumn() === 1;
    return $ready;
}

// Payee TIN as stored and shown: 9 to 12 digits in groups of three, e.g. 123-456-789 or 123-456-789-000. Spaces and
// dashes typed by the user are ignored. Returns '' for an empty entry and null when it is not 9 to 12 digits.
function finance_tin_normalize(string $input): ?string
{
    $digits = preg_replace('/[\s\-]+/', '', trim($input)) ?? '';
    if ($digits === '') return '';
    if (!preg_match('/^\d{9,12}$/', $digits)) return null;
    return implode('-', str_split($digits, 3));
}

// Server-side validation of a new record, or of an Expense edited while Pending Approval ($existing).
function finance_validate(PDO $connection, array $input, ?array $existing = null): array
{
    $values = [
        'type' => $existing['type'] ?? (string) ($input['type'] ?? ''),
        'or_number' => strtoupper(preg_replace('/\s+/', '', (string) ($input['or_number'] ?? '')) ?? ''),
        'transaction_date' => trim((string) ($input['transaction_date'] ?? '')),
        'category_id' => trim((string) ($input['category_id'] ?? '')),
        'description' => residents_collapse($input['description'] ?? ''),
        'amount' => trim((string) ($input['amount'] ?? '')),
        'payor_or_payee' => residents_collapse($input['payor_or_payee'] ?? ''),
        'payee_tin' => trim((string) ($input['payee_tin'] ?? '')),
        'resident_id' => trim((string) ($input['resident_id'] ?? '')),
        'payment_mode' => (string) ($input['payment_mode'] ?? ''),
        'check_no' => strtoupper(residents_collapse($input['check_no'] ?? '')),
        'remarks' => trim((string) ($input['remarks'] ?? '')),
    ];
    $errors = [];
    $today = new DateTimeImmutable('today');
    if (!array_key_exists($values['type'], finance_types())) $errors['type'] = 'Select Income or Expense.';
    $income = $values['type'] === 'income';

    $category = null;
    $category_id = filter_var($values['category_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($category_id) $category = finance_category($connection, $category_id);
    if ($category === null || ($values['type'] !== '' && $category['type'] !== $values['type'])) $errors['category_id'] = 'Select a category for ' . ($income ? 'income' : 'expenses') . '.';
    elseif ((int) $category['is_active'] !== 1 && (int) ($existing['category_id'] ?? 0) !== (int) $category_id) $errors['category_id'] = 'This category is no longer in use. Select another category.';
    else $values['category_id'] = (int) $category_id;
    $allotment = $category !== null && (int) $category['is_allotment'] === 1 && $income;

    // OR number: typed for income except allotments (NTA-YYYY-## is automatic); expenses get DV-YYYY-MM-#### automatically.
    if ($income && !$allotment && $existing === null) {
        if (!preg_match('/^OR-\d{4}-\d{1,10}$/', $values['or_number'])) $errors['or_number'] = 'Enter the official receipt number, for example OR-2026-0412.';
        else {
            $statement = $connection->prepare('SELECT COUNT(*) FROM finance_transactions WHERE reference_no = :reference');
            $statement->execute(['reference' => $values['or_number']]);
            if ((int) $statement->fetchColumn() > 0) $errors['or_number'] = 'This OR number is already recorded. Each official receipt number can be used only once.';
        }
    }

    $date = finance_valid_date($values['transaction_date']);
    if ($date === null) $errors['transaction_date'] = 'Enter a valid date.';
    elseif ($date < new DateTimeImmutable('2000-01-01')) $errors['transaction_date'] = 'Enter a realistic date.';
    elseif ($income && $date > $today) $errors['transaction_date'] = 'A collection cannot be dated in the future.';
    elseif (!$income && $date > $today->modify('+1 year')) $errors['transaction_date'] = 'Enter a date within the next year.';
    elseif (($earliest = finance_earliest_date($connection)) !== null && $values['transaction_date'] < $earliest) $errors['transaction_date'] = 'The date cannot be before the beginning balance date (' . finance_format_date($earliest) . ').';
    // Month Closing: no new record in a closed month (a pending disbursement keeps its own date when it is edited).
    elseif (($existing === null || $values['transaction_date'] !== (string) $existing['transaction_date']) && ($closed = finance_closed_error($connection, $values['transaction_date'], 'added')) !== null) $errors['transaction_date'] = $closed;

    if (mb_strlen($values['description']) < 3 || mb_strlen($values['description']) > 255) $errors['description'] = 'Enter a description of 3 to 255 characters.';
    $amount = finance_parse_amount($values['amount']);
    if ($amount === null) $errors['amount'] = 'Enter an amount greater than zero, with up to two decimals (e.g. 12300.00).';
    else {
        $values['amount'] = $amount;
        // A large collection (except allotments and donations) is posted only after the "amount is correct" tick.
        if ($income && !finance_collection_unlimited($category) && finance_cents($amount) >= finance_cents(finance_collection_confirm_from()) && (string) ($input['confirm_amount'] ?? '') !== '1') $errors['confirm_amount'] = 'Check the amount, then tick the box to confirm that ' . finance_peso($amount) . ' is correct.';
    }
    if (mb_strlen($values['payor_or_payee']) < 2 || mb_strlen($values['payor_or_payee']) > 150) $errors['payor_or_payee'] = $income ? 'Enter where the money came from (2 to 150 characters).' : 'Enter the payee (2 to 150 characters).';
    // Payee TIN: optional, disbursements only.
    if ($income) $values['payee_tin'] = '';
    elseif (($tin = finance_tin_normalize($values['payee_tin'])) === null) $errors['payee_tin'] = 'Enter a TIN of 9 to 12 digits, for example 123-456-789-000, or leave it blank.';
    else $values['payee_tin'] = $tin;

    if ($values['resident_id'] !== '') {
        $resident_id = filter_var($values['resident_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $resident = $resident_id ? finance_resident($connection, $resident_id) : null;
        if ($resident === null) $errors['resident_id'] = 'Select the resident again, or clear the resident link.';
        else $values['resident_id'] = (int) $resident_id;
    }

    if ($income) {
        if (!array_key_exists($values['payment_mode'], finance_payment_mode_options('collection'))) $errors['payment_mode'] = 'Select how the money was received.';
        elseif ($values['payment_mode'] === 'check' && !preg_match('/^[A-Z0-9\-]{3,40}$/', $values['check_no'])) $errors['check_no'] = 'Enter the check number (letters, numbers and dashes).';
        // A direct bank deposit may carry the deposit slip or transfer reference (optional).
        elseif ($values['payment_mode'] === 'bank_transfer' && $values['check_no'] !== '' && !preg_match('/^[A-Z0-9\-\/ ]{3,40}$/', $values['check_no'])) $errors['check_no'] = 'Enter the deposit or transfer reference (letters, numbers, dashes), or leave it blank.';
        if (!in_array($values['payment_mode'], ['check', 'bank_transfer'], true)) $values['check_no'] = '';
        $values['fund_account'] = finance_mode_account($values['payment_mode']);
    } else {
        $values['payment_mode'] = '';   // recorded when the disbursement is released
        $values['check_no'] = '';
        $values['fund_account'] = 'cash';   // set from the mode of payment when it is released
    }
    if (mb_strlen($values['remarks']) > 1000) $errors['remarks'] = 'Remarks must not exceed 1,000 characters.';
    foreach (['resident_id', 'payee_tin', 'payment_mode', 'check_no', 'remarks'] as $nullable) if ($values[$nullable] === '') $values[$nullable] = null;
    $values['is_allotment'] = $allotment;
    return ['values' => $values, 'errors' => $errors];
}

// Old and new values of the changed fields (for the audit history). Money is compared as DECIMAL text.
function finance_changes(array $old, array $new, array $fields): array
{
    $changes = [];
    foreach ($fields as $field) {
        $before = $old[$field] ?? null;
        $after = $new[$field] ?? null;
        if ((string) $before !== (string) $after) $changes[$field] = ['old' => $before, 'new' => $after];
    }
    return $changes;
}

function finance_audit(PDO $connection, int $id, string $action, array $details = []): void
{
    residents_audit($connection, 'finance', $id, $action, $details);
}

// Bell notifications (existing user_notifications table) to every active account of the given role.
function finance_notify(PDO $connection, int $transaction_id, string $role, string $category, string $title, string $message): void
{
    $statement = $connection->prepare("INSERT IGNORE INTO user_notifications (recipient_user_id, category, entity_type, entity_id, title, message) SELECT id, :category, 'finance_transaction', :id, :title, :message FROM users WHERE role = :role AND status = 'active'");
    $statement->execute(['category' => $category, 'id' => $transaction_id, 'title' => mb_substr($title, 0, 200), 'message' => mb_strimwidth($message, 0, 500, '…'), 'role' => $role]);
}

// What the signed-in user may do with a record now (also enforced again by finance_action.php).
function finance_allowed_actions(array $row): array
{
    $status = (string) $row['status'];
    // 'closed': a posted collection or released disbursement dated in a closed month (Month Closing) cannot be cancelled.
    $book_date = $status === 'posted' ? (string) ($row['transaction_date'] ?? '') : ($status === 'released' ? (string) ($row['release_date'] ?? '') : '');
    $through = $book_date !== '' ? finance_closed_through(db()) : null;
    return [
        'closed' => $through !== null && $book_date <= $through,
        'edit' => finance_can('edit') && $row['type'] === 'expense' && $status === 'pending_approval',
        'approve' => finance_can('approve') && $row['type'] === 'expense' && $status === 'pending_approval',
        'reject' => finance_can('approve') && $row['type'] === 'expense' && $status === 'pending_approval',
        'release' => finance_can('release') && $row['type'] === 'expense' && $status === 'approved',
        'cancel' => finance_can('cancel') && !in_array($status, ['cancelled', 'rejected'], true),
        'attach' => finance_can('create') && $status !== 'cancelled',
    ];
}

// ── List state (tabs, search, filters, sorting, paging — all kept in the URL) ─────────────────────────────────

function finance_tabs(): array
{
    return ['' => 'All', 'collections' => 'Collections', 'disbursements' => 'Disbursements', 'pending' => 'Pending Approval'];
}

function finance_sort_columns(): array
{
    return [
        'date' => 't.transaction_date',
        'reference' => 't.reference_no',
        'description' => 't.description',
        'category' => 'c.name',
        'type' => 't.type',
        'amount' => 't.amount',
        'status' => "FIELD(t.status, 'pending_approval', 'approved', 'released', 'posted', 'rejected', 'cancelled')",
    ];
}

function finance_list_state(array $input): array
{
    $date = static fn (string $value): string => finance_valid_date($value) ? $value : '';
    $state = [
        'tab' => (string) ($input['tab'] ?? ''),
        'q' => mb_substr(residents_collapse((string) ($input['q'] ?? '')), 0, 100),
        'status' => (string) ($input['status'] ?? ''),
        'type' => (string) ($input['type'] ?? ''),
        'category' => filter_var($input['category'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
        'from' => $date((string) ($input['from'] ?? '')),
        'to' => $date((string) ($input['to'] ?? '')),
        'sort' => (string) ($input['sort'] ?? 'date'),
        'dir' => (string) ($input['dir'] ?? 'desc'),
        'page' => max(1, (int) ($input['page'] ?? 1)),
    ];
    if (!array_key_exists($state['tab'], finance_tabs())) $state['tab'] = '';
    if (!array_key_exists($state['status'], finance_statuses())) $state['status'] = '';
    if (!array_key_exists($state['type'], finance_types())) $state['type'] = '';
    if ($state['from'] !== '' && $state['to'] !== '' && $state['from'] > $state['to']) [$state['from'], $state['to']] = [$state['to'], $state['from']];
    if (!array_key_exists($state['sort'], finance_sort_columns())) $state['sort'] = 'date';
    if (!in_array($state['dir'], ['asc', 'desc'], true)) $state['dir'] = 'desc';
    return $state;
}

function finance_query_string(array $state): string
{
    return http_build_query(array_filter([
        'tab' => $state['tab'], 'q' => $state['q'], 'status' => $state['status'], 'type' => $state['type'], 'category' => $state['category'], 'from' => $state['from'], 'to' => $state['to'],
        'sort' => $state['sort'] === 'date' ? '' : $state['sort'], 'dir' => $state['dir'] === 'desc' ? '' : $state['dir'],
        'page' => ($state['page'] ?? 1) > 1 ? $state['page'] : '',
    ], static fn ($value): bool => $value !== null && $value !== ''));
}

function finance_state_filtered(array $state): bool
{
    return $state['q'] !== '' || $state['status'] !== '' || $state['type'] !== '' || $state['category'] !== null || $state['from'] !== '' || $state['to'] !== '';
}

function finance_list_where(array $state): array
{
    $where = [];
    $params = [];
    if ($state['tab'] === 'collections') $where[] = "t.type = 'income'";
    elseif ($state['tab'] === 'disbursements') $where[] = "t.type = 'expense'";
    elseif ($state['tab'] === 'pending') $where[] = "t.status = 'pending_approval'";
    if ($state['q'] !== '') {
        $like = '%' . addcslashes($state['q'], '%_\\') . '%';
        $parts = [];
        foreach (['t.reference_no', 't.description', 't.payor_or_payee', 't.check_no', 't.remarks', 'c.name'] as $index => $column) { $parts[] = "$column LIKE :search$index"; $params['search' . $index] = $like; }
        $where[] = '(' . implode(' OR ', $parts) . ')';
    }
    if ($state['status'] !== '') { $where[] = 't.status = :status'; $params['status'] = $state['status']; }
    if ($state['type'] !== '') { $where[] = 't.type = :type'; $params['type'] = $state['type']; }
    if ($state['category'] !== null) { $where[] = 't.category_id = :category'; $params['category'] = $state['category']; }
    if ($state['from'] !== '') { $where[] = 't.transaction_date >= :from'; $params['from'] = $state['from']; }
    if ($state['to'] !== '') { $where[] = 't.transaction_date <= :to'; $params['to'] = $state['to']; }
    return [$where === [] ? ['1 = 1'] : $where, $params];
}

function finance_sort_sql(string $sort, string $dir): string
{
    $column = finance_sort_columns()[$sort] ?? finance_sort_columns()['date'];
    $direction = $dir === 'asc' ? 'ASC' : 'DESC';
    return "$column $direction, t.id $direction";
}

function finance_pending_count(PDO $connection): int
{
    return (int) $connection->query("SELECT COUNT(*) FROM finance_transactions WHERE status = 'pending_approval'")->fetchColumn();
}

// ── Phase 3: budget, summary cards and cashbook (migration 20261005_finance_budgets) ───────────────────────────
// Totals always use posted collections and released disbursements only; pending, approved, rejected and cancelled
// records never count. A disbursement belongs to the budget year of its transaction date (the DV year).

function finance_budget_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_budgets'")->fetchColumn() === 1;
    return $ready;
}

// Module sections shown on every Financial Management list page.
function finance_nav(string $active): string
{
    $tabs = ['transactions' => ['finance.php', 'Transactions'], 'budget' => ['finance_budget.php', 'Budget'], 'cashbook' => ['finance_cashbook.php', 'Cashbook'], 'reports' => ['finance_reports.php', 'Reports'], 'opening' => ['finance_opening.php', 'Beginning Balance'], 'closing' => ['finance_closing.php', 'Month Closing']];
    $html = '<nav class="announcement-tabs page-tabs fin-sections" aria-label="Financial Management sections">';
    foreach ($tabs as $key => [$href, $label]) $html .= '<a class="announcement-tab' . ($key === $active ? ' active" aria-current="page' : '') . '" href="' . e($href) . '">' . e($label) . '</a>';
    return $html . '</nav>';
}

// Adds or subtracts two DECIMAL(14,2) strings exactly (cents as integers; no floating-point rounding).
function finance_cents(mixed $value): int
{
    $value = trim((string) $value);
    if (preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $value, $m)) return ($m[1] === '-' ? -1 : 1) * ((int) $m[2] * 100 + (int) str_pad($m[3] ?? '0', 2, '0'));
    return (int) round((float) $value * 100);
}

function finance_from_cents(int $cents): string
{
    return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
}

// Whether finance_budgets has the Draft / Locked columns yet (migration 20261208_finance_budget_lock). Without them the
// budget works as before: always editable by the Treasurer, and reports use the amounts as entered.
function finance_budget_lock_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = finance_budget_ready($connection) && (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_budgets' AND COLUMN_NAME IN ('status', 'approved_amount', 'locked_by', 'locked_at', 'archived_at', 'archived_by')")->fetchColumn() === 6;
    return $ready;
}

// Status of one year's budget: 'empty' (nothing entered), 'draft' or 'locked'; who approved and locked it and when (kept
// after an unlock as the last approval); whether an approved amount exists (what reports use); and the last unlock with
// its reason, from the audit log.
function finance_budget_status(PDO $connection, int $year): array
{
    $status = ['status' => 'empty', 'locked_by_name' => null, 'locked_at' => null, 'has_approved' => false, 'entries' => 0, 'unlock' => null];
    if (!finance_budget_lock_ready($connection)) return $status;
    $statement = $connection->prepare("SELECT MAX(b.status = 'locked') AS locked, SUM(b.archived_at IS NULL) AS entries, MAX(b.approved_amount IS NOT NULL) AS has_approved, MAX(b.locked_at) AS locked_at,
            (SELECT u.name FROM finance_budgets x INNER JOIN users u ON u.id = x.locked_by WHERE x.budget_year = :y2 AND x.locked_at IS NOT NULL ORDER BY x.locked_at DESC LIMIT 1) AS locked_by_name
        FROM finance_budgets b WHERE b.budget_year = :y1");
    $statement->execute(['y1' => $year, 'y2' => $year]);
    $row = $statement->fetch();
    if ($row && $row['locked'] !== null) {   // at least one row for the year
        $status['entries'] = (int) $row['entries'];
        $status['has_approved'] = (int) $row['has_approved'] === 1;
        $status['locked_at'] = $row['locked_at'];
        $status['locked_by_name'] = $row['locked_by_name'];
        $status['status'] = (int) $row['locked'] === 1 ? 'locked' : ($status['entries'] === 0 && !$status['has_approved'] ? 'empty' : 'draft');
    }
    if ($status['status'] === 'draft') {
        $unlock = $connection->prepare("SELECT l.details, l.created_at, u.name FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity_type = 'finance_budget' AND l.entity_id = :year AND l.action IN ('finance_budget_locked', 'finance_budget_unlocked') ORDER BY l.created_at DESC, l.id DESC LIMIT 1");
        $unlock->execute(['year' => $year]);
        $last = $unlock->fetch();
        if ($last) {
            $details = json_decode((string) $last['details'], true) ?: [];
            if (isset($details['reason'])) $status['unlock'] = ['by' => $last['name'] ?: 'Unavailable account', 'at' => $last['created_at'], 'reason' => (string) $details['reason']];
        }
    }
    return $status;
}

// Lock, unlock and save entries of one year's budget, newest first, for the Budget page (Treasurer, Punong Barangay and
// System Administrator: finance_can('audit')).
function finance_budget_history(PDO $connection, int $year, int $limit = 20): array
{
    $statement = $connection->prepare("SELECT l.action, l.details, l.created_at, u.name AS user_name, u.role AS user_role FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity_type = 'finance_budget' AND l.entity_id = :year ORDER BY l.created_at DESC, l.id DESC LIMIT :lim");
    $statement->bindValue('year', $year, PDO::PARAM_INT);
    $statement->bindValue('lim', $limit, PDO::PARAM_INT);
    $statement->execute();
    $labels = ['finance_budget_updated' => 'Draft saved', 'finance_budget_locked' => 'Approved and locked', 'finance_budget_unlocked' => 'Unlocked (returned to Draft)', 'finance_budget_unlock_requested' => 'Unlock requested', 'finance_budget_unlock_declined' => 'Unlock request declined', 'finance_budget_submitted' => 'Sent for approval'];
    $history = [];
    foreach ($statement->fetchAll() as $row) {
        $details = json_decode((string) $row['details'], true) ?: [];
        $changes = [];
        foreach ((array) ($details['changes'] ?? []) as $category => $change) $changes[] = [(string) $category, ($change['old'] ?? null) === null ? 'Not set' : finance_peso($change['old']), ($change['new'] ?? null) === null ? 'Removed' : finance_peso($change['new'])];
        $notes = array_values(array_filter([isset($details['reason']) ? 'Reason: ' . $details['reason'] : null, isset($details['remarks']) ? 'Remarks: ' . $details['remarks'] : null, isset($details['draft_total']) ? 'Draft total: ' . finance_peso($details['draft_total']) : null, isset($details['total']) ? 'Total approved: ' . finance_peso($details['total']) : null]));
        $history[] = ['label' => $labels[$row['action']] ?? ucfirst(str_replace('_', ' ', (string) $row['action'])), 'user' => $row['user_name'] ?: 'Unavailable account', 'role' => finance_role_label($row['user_role']) ?: '', 'at' => $row['created_at'], 'changes' => $changes, 'notes' => $notes];
    }
    return $history;
}

// Bell notification to the Treasurer when a year's budget is approved and locked, or unlocked (entity finance_budget,
// id = the year; notification_open.php opens finance_budget.php?year=). Locking or unlocking the same year again brings
// that notification back as unread with the new text. A missing notifications table never stops the lock or unlock.
// $entity is the notification's entity type: finance_budget (id = year), finance_period (id = YYYYMM of a month, opens
// Month Closing) or finance_opening (opens Beginning Balance).
function finance_budget_notify(PDO $connection, int $year, string $category, string $title, string $message, string $role = 'treasurer', string $entity = 'finance_budget'): void
{
    try {
        $connection->prepare("INSERT INTO user_notifications (recipient_user_id, category, entity_type, entity_id, title, message)
                SELECT id, :category, :entity, :year, :title, :message FROM users WHERE role = :role AND status = 'active'
                ON DUPLICATE KEY UPDATE title = VALUES(title), message = VALUES(message), created_at = CURRENT_TIMESTAMP, read_at = NULL")
            ->execute(['category' => $category, 'entity' => $entity, 'year' => $year, 'title' => mb_substr($title, 0, 200), 'message' => mb_strimwidth($message, 0, 500, '…'), 'role' => $role]);
    } catch (PDOException) {
    }
}

// Unlock requests of a Locked budget ("Request Unlock" on the Budget page), kept in the audit log like the unlock reason.
// The latest of request / decline / unlock / lock decides: 'request' is the Treasurer's open request (waiting for the
// System Administrator), 'declined' the System Administrator's latest decline while the budget stays Locked. Each is
// ['by', 'at', 'reason'] or null.
function finance_budget_unlock_state(PDO $connection, int $year): array
{
    $state = ['request' => null, 'declined' => null];
    $statement = $connection->prepare("SELECT l.action, l.details, l.created_at, u.name FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity_type = 'finance_budget' AND l.entity_id = :year AND l.action IN ('finance_budget_unlock_requested', 'finance_budget_unlock_declined', 'finance_budget_unlocked', 'finance_budget_locked') ORDER BY l.created_at DESC, l.id DESC LIMIT 1");
    $statement->execute(['year' => $year]);
    $last = $statement->fetch();
    $key = ['finance_budget_unlock_requested' => 'request', 'finance_budget_unlock_declined' => 'declined'][$last['action'] ?? ''] ?? null;
    if ($key !== null) {
        $details = json_decode((string) $last['details'], true) ?: [];
        $state[$key] = ['by' => $last['name'] ?: 'Unavailable account', 'at' => $last['created_at'], 'reason' => (string) ($details['reason'] ?? '')];
    }
    return $state;
}

// Per Expense category for a year: appropriated, released, awaiting (pending approval or approved, not yet released),
// remaining (appropriated − released) and percentage used. Lists active categories and any category with a budget or
// spending that year. $approved = true (reports): the amounts as last approved and locked, so a Draft never counts;
// otherwise the amounts as entered (archived entries count as not set), with approved_amount alongside.
function finance_budget_rows(PDO $connection, int $year, bool $approved = false): array
{
    if (finance_budget_lock_ready($connection)) {
        $amount = $approved ? 'COALESCE(b.approved_amount, 0)' : 'CASE WHEN b.archived_at IS NULL THEN b.appropriated ELSE 0 END';
        $budget_id = $approved ? 'CASE WHEN b.approved_amount IS NOT NULL THEN b.id END' : 'CASE WHEN b.archived_at IS NULL THEN b.id END';
        $approved_amount = 'b.approved_amount';
    } else {
        [$amount, $budget_id, $approved_amount] = ['COALESCE(b.appropriated, 0)', 'b.id', 'NULL'];
    }
    $statement = $connection->prepare("SELECT c.id, c.name, c.is_active, COALESCE($amount, 0) AS appropriated, $budget_id AS budget_id, $approved_amount AS approved_amount,
            COALESCE((SELECT SUM(t.amount) FROM finance_transactions t WHERE t.category_id = c.id AND t.status = 'released' AND YEAR(t.transaction_date) = :y1), 0) AS released,
            COALESCE((SELECT SUM(t.amount) FROM finance_transactions t WHERE t.category_id = c.id AND t.status IN ('pending_approval', 'approved') AND YEAR(t.transaction_date) = :y2), 0) AS awaiting
        FROM finance_categories c LEFT JOIN finance_budgets b ON b.category_id = c.id AND b.budget_year = :y3
        WHERE c.type = 'expense' ORDER BY c.sort_order, c.name");
    $statement->execute(['y1' => $year, 'y2' => $year, 'y3' => $year]);
    $rows = [];
    foreach ($statement->fetchAll() as $row) {
        if ((int) $row['is_active'] !== 1 && $row['budget_id'] === null && finance_cents($row['released']) === 0 && finance_cents($row['awaiting']) === 0) continue;
        $appropriated = finance_cents($row['appropriated']);
        $released = finance_cents($row['released']);
        $row['remaining'] = finance_from_cents($appropriated - $released);
        $row['percent'] = $appropriated > 0 ? round($released / $appropriated * 100, 1) : ($released > 0 ? null : 0.0);
        $rows[] = $row;
    }
    return $rows;
}

// Budget warning for a disbursement (not a block): null when it fits. It fits when appropriated − released − other
// disbursements awaiting approval or release (same category and year) still covers the amount. Once the budget lock
// exists, only the approved (locked) budget counts: a Draft amount is not an appropriation yet.
function finance_budget_check(PDO $connection, int $category_id, int $year, string $amount, int $exclude_id = 0): ?array
{
    $position = finance_budget_position($connection, $category_id, $year, $exclude_id);
    if ($position === null) return null;
    $excess = finance_cents($amount) - finance_cents($position['available']);
    if ($excess <= 0) return null;
    return $position + ['excess' => finance_from_cents($excess)];
}

// Budget of one expense category for one year, as the disbursement form shows it while the amount is typed and as
// finance_budget_check() compares it: the approved (locked) amount once budget locking exists, less what was released
// and what other disbursements awaiting approval or release already set aside. $exclude_id leaves out the disbursement
// being edited. Null when the budget table does not exist.
function finance_budget_position(PDO $connection, int $category_id, int $year, int $exclude_id = 0): ?array
{
    if (!finance_budget_ready($connection)) return null;
    [$column, $has] = finance_budget_lock_ready($connection) ? ['approved_amount', 'approved_amount IS NOT NULL'] : ['appropriated', '1 = 1'];
    $statement = $connection->prepare("SELECT COALESCE((SELECT $column FROM finance_budgets WHERE category_id = :c1 AND budget_year = :y1), 0) AS appropriated, (SELECT COUNT(*) FROM finance_budgets WHERE category_id = :c4 AND budget_year = :y4 AND $has) AS has_budget,
            COALESCE((SELECT SUM(amount) FROM finance_transactions WHERE category_id = :c2 AND status = 'released' AND YEAR(transaction_date) = :y2 AND id <> :x1), 0) AS released,
            COALESCE((SELECT SUM(amount) FROM finance_transactions WHERE category_id = :c3 AND status IN ('pending_approval', 'approved') AND YEAR(transaction_date) = :y3 AND id <> :x2), 0) AS awaiting");
    $statement->execute(['c1' => $category_id, 'y1' => $year, 'c2' => $category_id, 'y2' => $year, 'x1' => $exclude_id, 'c3' => $category_id, 'y3' => $year, 'x2' => $exclude_id, 'c4' => $category_id, 'y4' => $year]);
    $row = $statement->fetch();
    $available = finance_cents($row['appropriated']) - finance_cents($row['released']) - finance_cents($row['awaiting']);
    return ['year' => $year, 'has_budget' => (int) $row['has_budget'] > 0, 'appropriated' => $row['appropriated'], 'released' => $row['released'], 'awaiting' => $row['awaiting'], 'remaining' => finance_from_cents(finance_cents($row['appropriated']) - finance_cents($row['released'])), 'available' => finance_from_cents($available)];
}

function finance_budget_message(array $warning, string $category): string
{
    $approved = finance_budget_lock_ready(db()) ? 'approved ' : '';   // only the locked budget counts once the lock exists
    if (!$warning['has_budget']) return 'No ' . $approved . 'budget is set for ' . $category . ' in ' . $warning['year'] . '. This disbursement is not covered by an appropriation.';
    return 'This exceeds the ' . $approved . $warning['year'] . ' budget for ' . $category . ' by ' . finance_peso($warning['excess']) . '. Appropriated ' . finance_peso($warning['appropriated']) . ', released ' . finance_peso($warning['released']) . ', remaining ' . finance_peso($warning['remaining']) . ((float) $warning['awaiting'] > 0 ? ', of which ' . finance_peso($warning['awaiting']) . ' is already set aside for other disbursements awaiting approval or release' : '') . '.';
}

// Summary cards: collections and disbursements this month, current fund balance (all posted collections less all
// released disbursements), and the number of disbursements pending approval.
function finance_summary(PDO $connection): array
{
    $start = date('Y-m-01');
    $end = date('Y-m-t');
    $statement = $connection->prepare("SELECT
            COALESCE(SUM(CASE WHEN type = 'income' AND status = 'posted' AND transaction_date BETWEEN :s1 AND :e1 THEN amount END), 0) AS month_collections,
            COALESCE(SUM(CASE WHEN type = 'expense' AND status = 'released' AND release_date BETWEEN :s2 AND :e2 THEN amount END), 0) AS month_disbursements,
            COALESCE(SUM(CASE WHEN type = 'income' AND status = 'posted' THEN amount END), 0) AS all_collections,
            COALESCE(SUM(CASE WHEN type = 'expense' AND status = 'released' THEN amount END), 0) AS all_disbursements,
            SUM(status = 'pending_approval') AS pending
        FROM finance_transactions");
    $statement->execute(['s1' => $start, 'e1' => $end, 's2' => $start, 'e2' => $end]);
    $row = $statement->fetch();
    $cash = finance_cash_position($connection);
    return ['month_collections' => $row['month_collections'], 'month_disbursements' => $row['month_disbursements'], 'balance' => $cash['balance'], 'available' => $cash['available'], 'committed' => $cash['committed'], 'pending' => (int) $row['pending'], 'cash' => $cash['cash'], 'bank' => $cash['bank']];
}

// Cashbook: posted collections (by transaction date) and released disbursements (by release date) in date order, with
// the balance carried forward from before the period (including the beginning balance) and a running balance.
// With a category, only that category's entries are listed with its cash in, cash out and net; a running balance of
// the whole fund would not add up row by row, so 'by_category' tells the page to hide the Balance column.
function finance_cashbook(PDO $connection, string $from, string $to, ?int $category = null, ?string $account = null): array
{
    $bank = finance_bank_ready($connection);
    if (!$bank || !array_key_exists((string) $account, finance_accounts())) $account = null;
    $balance = finance_balance_before($connection, $from, $to, $account);
    $statement = $connection->prepare("SELECT t.id, t.reference_no, t.type, t.description, t.payor_or_payee, t.amount, c.name AS category_name, CASE WHEN t.type = 'income' THEN t.transaction_date ELSE t.release_date END AS book_date" . ($bank ? ', t.fund_account' : '') . "
        FROM finance_transactions t INNER JOIN finance_categories c ON c.id = t.category_id
        WHERE ((t.type = 'income' AND t.status = 'posted' AND t.transaction_date BETWEEN :f1 AND :t1) OR (t.type = 'expense' AND t.status = 'released' AND t.release_date BETWEEN :f2 AND :t2))" . ($category !== null ? ' AND t.category_id = :category' : '') . ($account !== null ? ' AND t.fund_account = :account' : ''));
    $statement->execute(['f1' => $from, 't1' => $to, 'f2' => $from, 't2' => $to] + ($category !== null ? ['category' => $category] : []) + ($account !== null ? ['account' => $account] : []));
    $entries = [];
    foreach ($statement->fetchAll() as $row) $entries[] = $row + ['flow' => $row['type'] === 'income' ? 'in' : 'out', 'url' => 'finance_view.php?id=' . $row['id']];
    // Deposits and withdrawals: money in or out of one account; in the combined book they are listed without changing it.
    if ($bank && $category === null) {
        $transfers = $connection->prepare("SELECT id, reference_no, kind, transfer_date AS book_date, amount, bank_reference FROM finance_transfers WHERE status = 'posted' AND transfer_date BETWEEN :f AND :t");
        $transfers->execute(['f' => $from, 't' => $to]);
        foreach ($transfers->fetchAll() as $row) {
            $deposit = $row['kind'] === 'deposit';
            $flow = $account === null ? 'none' : (($account === 'bank') === $deposit ? 'in' : 'out');
            $entries[] = ['id' => $row['id'], 'reference_no' => $row['reference_no'], 'type' => 'transfer', 'description' => ($deposit ? 'Deposit: Cash on Hand to Cash in Bank' : 'Withdrawal: Cash in Bank to Cash on Hand') . ($account === null ? ' (' . finance_peso($row['amount']) . ')' : ''), 'payor_or_payee' => $row['bank_reference'] ? 'Ref. ' . $row['bank_reference'] : 'No reference', 'amount' => $row['amount'], 'category_name' => $deposit ? 'Deposit' : 'Withdrawal', 'book_date' => $row['book_date'], 'flow' => $flow, 'url' => 'finance_transfer_view.php?id=' . $row['id']];
        }
    }
    // Date order; on the same day money in comes before money out (the end of the day is its lowest point).
    $order = ['in' => 0, 'none' => 1, 'out' => 2];
    usort($entries, static fn (array $a, array $b): int => [$a['book_date'], $order[$a['flow']], $a['type'] === 'transfer', (int) $a['id']] <=> [$b['book_date'], $order[$b['flow']], $b['type'] === 'transfer', (int) $b['id']]);
    $rows = [];
    $in = 0;
    $out = 0;
    $opening_balance = $balance;
    foreach ($entries as $row) {
        $cents = finance_cents($row['amount']);
        if ($row['flow'] === 'in') { $balance += $cents; $in += $cents; } elseif ($row['flow'] === 'out') { $balance -= $cents; $out += $cents; }
        $row['balance'] = finance_from_cents($balance);
        $rows[] = $row;
    }
    // The combined book also shows how its ending balance is split between the two accounts.
    $split = $bank && $account === null && $category === null ? finance_account_balances($connection, date('Y-m-d', strtotime($to . ' +1 day')), $to) : null;
    return ['opening' => finance_from_cents($opening_balance), 'rows' => $rows, 'total_in' => finance_from_cents($in), 'total_out' => finance_from_cents($out), 'net' => finance_from_cents($in - $out), 'closing' => finance_from_cents($balance), 'by_category' => $category !== null, 'account' => $account,
        'closing_cash' => $split !== null ? finance_from_cents($split['cash']) : null, 'closing_bank' => $split !== null ? finance_from_cents($split['bank']) : null];
}

function finance_summary_cards(array $summary): string
{
    $cards = [
        ['Total Collections (this month)', finance_peso($summary['month_collections']), 'tone-income', 'finance.php?tab=collections&from=' . date('Y-m-01') . '&to=' . date('Y-m-t')],
        ['Total Disbursements (this month)', finance_peso($summary['month_disbursements']), 'tone-expense', 'finance_cashbook.php'],
        ['Current Fund Balance', finance_peso($summary['balance']), 'tone-balance', 'finance_cashbook.php'],
        ['Available for New DVs', finance_peso($summary['available']), 'tone-available', 'finance.php?tab=disbursements'],
        ['Pending Approvals', number_format($summary['pending']), 'tone-pending', 'finance.php?tab=pending'],
    ];
    $html = '<div class="fin-cards fin-cards-5" role="list" aria-label="Financial summary">';
    // After the Cash in Bank migration the fund balance card also shows how it is split between the two accounts.
    $split = finance_bank_ready(db()) && isset($summary['cash']) ? 'Cash on Hand ' . finance_peso($summary['cash']) . ' · Cash in Bank ' . finance_peso($summary['bank']) : null;
    foreach ($cards as [$label, $value, $tone, $href]) $html .= '<a class="fin-card ' . $tone . '" role="listitem" href="' . e($href) . '"><span class="fin-card-value">' . e($value) . '</span><span class="fin-card-label">' . e($label) . '</span>' . ($tone === 'tone-balance' && $split !== null ? '<span class="fin-card-sub">' . e($split) . '</span>' : '') . '</a>';
    return $html . '</div>';
}

// ── Phase 4: beginning balance, monthly report and audit history ───────────────────────────────────────────────

function finance_opening_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_opening_balances'")->fetchColumn() === 1;
    return $ready;
}

// The current beginning balance (not cancelled), or null.
function finance_opening(PDO $connection): ?array
{
    if (!finance_opening_ready($connection)) return null;
    $row = $connection->query('SELECT o.*, u.name AS created_by_name FROM finance_opening_balances o LEFT JOIN users u ON u.id = o.created_by WHERE o.cancelled_at IS NULL LIMIT 1')->fetch();
    return $row ?: null;
}

// Fund balance brought into a period that starts on $from and ends on $to: the beginning balance (when it is dated on
// or before the end of the period; nothing can be recorded before it) plus posted collections less released
// disbursements dated before the period.
function finance_balance_before(PDO $connection, string $from, string $to, ?string $account = null): int
{
    // One account (Cash on Hand or Cash in Bank): its own movements and transfers, from its part of the beginning balance.
    if ($account !== null && finance_bank_ready($connection)) return finance_account_balances($connection, $from, $to)[$account];
    $statement = $connection->prepare("SELECT COALESCE(SUM(CASE WHEN type = 'income' AND status = 'posted' AND transaction_date < :f1 THEN amount END), 0) AS income, COALESCE(SUM(CASE WHEN type = 'expense' AND status = 'released' AND release_date < :f2 THEN amount END), 0) AS expense FROM finance_transactions");
    $statement->execute(['f1' => $from, 'f2' => $from]);
    $row = $statement->fetch();
    $opening = finance_opening($connection);
    $carried = $opening !== null && (string) $opening['as_of_date'] <= $to ? finance_cents($opening['amount']) : 0;
    return $carried + finance_cents($row['income']) - finance_cents($row['expense']);
}

// Earliest date a collection or disbursement may carry: the beginning balance date (or null when none is set).
function finance_earliest_date(PDO $connection): ?string
{
    $opening = finance_opening($connection);
    return $opening !== null ? (string) $opening['as_of_date'] : null;
}

// ── Month Closing (migration 20261209_finance_month_closing) ─────────────────────────────────────────────────────
// Months are closed in order, so every month up to the latest closed one is closed: finance_closed_through() is the last
// day of that month. Nothing dated on or before it may be added, released, cancelled or backdated, and the beginning
// balance cannot change while any month is closed. Only the latest closed month can be reopened (System Administrator).

function finance_closing_ready(PDO $connection): bool
{
    static $ready = null;
    if ($ready === null) $ready = (int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_period_closes'")->fetchColumn() === 1;
    return $ready;
}

// Last day of the latest closed month (Y-m-d), or null when no month is closed (or before the migration).
function finance_closed_through(PDO $connection): ?string
{
    if (!finance_closing_ready($connection)) return null;
    $month = $connection->query('SELECT MAX(period_month) FROM finance_period_closes WHERE reopened_at IS NULL')->fetchColumn();
    return $month ? date('Y-m-t', strtotime((string) $month)) : null;
}

// "November 2026" for any date in that month.
function finance_month_label(string $date): string
{
    return date('F Y', strtotime(substr($date, 0, 7) . '-01'));
}

// Null when $date (Y-m-d) is in an open month, otherwise the message that blocks the change ($what: "added", ...).
function finance_closed_error(PDO $connection, ?string $date, string $what): ?string
{
    $through = finance_closed_through($connection);
    if ($through === null || $date === null || $date === '' || $date > $through) return null;
    return finance_month_label($date) . ' is closed (months up to ' . finance_format_date($through) . ' are closed), so a record dated ' . finance_format_date($date) . ' cannot be ' . $what . '. Ask the System Administrator to reopen the month on the Month Closing page.';
}

// First day of the next month to close: the month after the latest closed one, otherwise the month of the beginning
// balance (or of the first record when none is set). Null when there is nothing on record yet.
function finance_next_close_month(PDO $connection): ?string
{
    $through = finance_closed_through($connection);
    if ($through !== null) return date('Y-m-01', strtotime($through . ' +1 day'));
    $opening = finance_opening($connection);
    if ($opening !== null) return substr((string) $opening['as_of_date'], 0, 7) . '-01';
    $first = $connection->query("SELECT MIN(LEAST(transaction_date, COALESCE(release_date, transaction_date))) FROM finance_transactions WHERE status NOT IN ('cancelled', 'rejected')")->fetchColumn();
    return $first ? substr((string) $first, 0, 7) . '-01' : null;
}

// Figures of one month as the Cashbook shows them: beginning, posted collections, released disbursements, ending.
function finance_month_figures(PDO $connection, string $month): array
{
    $from = substr($month, 0, 7) . '-01';
    $to = date('Y-m-t', strtotime($from));
    $book = finance_cashbook($connection, $from, $to);
    $pending = $connection->prepare("SELECT COUNT(*) FROM finance_transactions WHERE type = 'expense' AND status IN ('pending_approval', 'approved') AND transaction_date BETWEEN :f AND :t");
    $pending->execute(['f' => $from, 't' => $to]);
    // Ending balance split: Cash on Hand and Cash in Bank (all Cash on Hand before the Cash in Bank migration).
    $split = $book['closing_cash'] !== null ? ['cash' => (string) $book['closing_cash'], 'bank' => (string) $book['closing_bank']] : ['cash' => $book['closing'], 'bank' => '0.00'];
    return ['from' => $from, 'to' => $to, 'beginning' => $book['opening'], 'collections' => $book['total_in'], 'disbursements' => $book['total_out'], 'ending' => $book['closing'], 'ending_cash' => $split['cash'], 'ending_bank' => $split['bank'], 'entries' => count($book['rows']), 'unreleased' => (int) $pending->fetchColumn()];
}

// Open request to reopen the latest closed month (Treasurer) or the latest decline, from the audit log (entity
// finance_period, id = YYYYMM), as for the budget's unlock requests.
function finance_period_reopen_state(PDO $connection, int $period): array
{
    $state = ['request' => null, 'declined' => null];
    $statement = $connection->prepare("SELECT l.action, l.details, l.created_at, u.name FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity_type = 'finance_period' AND l.entity_id = :period AND l.action IN ('finance_period_reopen_requested', 'finance_period_reopen_declined', 'finance_period_reopened', 'finance_period_closed') ORDER BY l.created_at DESC, l.id DESC LIMIT 1");
    $statement->execute(['period' => $period]);
    $last = $statement->fetch();
    $key = ['finance_period_reopen_requested' => 'request', 'finance_period_reopen_declined' => 'declined'][$last['action'] ?? ''] ?? null;
    if ($key !== null) {
        $details = json_decode((string) $last['details'], true) ?: [];
        $state[$key] = ['by' => $last['name'] ?: 'Unavailable account', 'at' => $last['created_at'], 'reason' => (string) ($details['reason'] ?? '')];
    }
    return $state;
}

// ── Lowest fund balance (no change may make the cash go below zero on any day) ──────────────────────────────────
// The running balance at the end of each day, as in the Cashbook (collections are counted before disbursements on the
// same day, so the end of the day is that day's lowest point), from the beginning balance on. $exclude leaves one record
// out (an OR being cancelled); $add = [date, signed cents] adds one movement (a disbursement being released). Returns
// ['cents' => lowest balance, 'date' => the first day it is reached (null: the beginning balance itself)].
function finance_lowest_balance(PDO $connection, int $exclude = 0, ?array $add = null, ?string $account = null, int $exclude_transfer = 0): array
{
    $opening = finance_opening($connection);
    // With the Cash in Bank migration each account must stay at or above zero on its own ($account); otherwise the fund.
    if ($account !== null && finance_bank_ready($connection)) {
        $days = finance_account_days($connection, $account, $exclude, $exclude_transfer);
        $balance = finance_opening_split($opening)[$account];
    } else {
        $days = finance_lowest_balance_days($connection, $exclude);
        $balance = $opening !== null ? finance_cents($opening['amount']) : 0;
    }
    if ($add !== null) { $days[(string) $add[0]] = ($days[(string) $add[0]] ?? 0) + (int) $add[1]; ksort($days); }
    $lowest = ['cents' => $balance, 'date' => null];
    foreach ($days as $day => $cents) {
        $balance += $cents;
        if ($balance < $lowest['cents']) $lowest = ['cents' => $balance, 'date' => $day];
    }
    return $lowest;
}

// Net movement of the whole fund per day ('Y-m-d' => signed cents); transfers do not change it. $before keeps only the
// days before that date.
function finance_lowest_balance_days(PDO $connection, int $exclude = 0, ?string $before = null): array
{
    $statement = $connection->prepare("SELECT d, SUM(v) AS v FROM (
            SELECT transaction_date AS d, amount AS v FROM finance_transactions WHERE type = 'income' AND status = 'posted' AND id <> :x1
            UNION ALL SELECT release_date AS d, -amount AS v FROM finance_transactions WHERE type = 'expense' AND status = 'released' AND id <> :x2
        ) m" . ($before !== null ? ' WHERE d < :before' : '') . ' GROUP BY d ORDER BY d');
    $statement->execute(['x1' => $exclude, 'x2' => $exclude] + ($before !== null ? ['before' => $before] : []));
    $days = [];
    foreach ($statement->fetchAll() as $row) $days[(string) $row['d']] = finance_cents($row['v']);
    return $days;
}

// Monthly Financial Report: collections (posted, by transaction date) and disbursements (released, by release date)
// grouped by category, with totals and the beginning and ending balance of the month.
function finance_monthly_report(PDO $connection, int $year, int $month): array
{
    $from = sprintf('%04d-%02d-01', $year, $month);
    return finance_period_report($connection, $from, date('Y-m-t', strtotime($from)), date('F Y', strtotime($from)));
}

// Annual Financial Report: the same for January 1 to December 31 (or to today for the current year's figures, which
// simply contain nothing after today), plus the totals of each month.
function finance_annual_report(PDO $connection, int $year): array
{
    $report = finance_period_report($connection, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year), 'Calendar Year ' . $year);
    $statement = $connection->prepare("SELECT MONTH(CASE WHEN type = 'income' THEN transaction_date ELSE release_date END) AS m,
            COALESCE(SUM(CASE WHEN type = 'income' THEN amount END), 0) AS collections, COALESCE(SUM(CASE WHEN type = 'expense' THEN amount END), 0) AS disbursements
        FROM finance_transactions WHERE (type = 'income' AND status = 'posted' AND YEAR(transaction_date) = :y1) OR (type = 'expense' AND status = 'released' AND YEAR(release_date) = :y2) GROUP BY m");
    $statement->execute(['y1' => $year, 'y2' => $year]);
    $by_month = [];
    foreach ($statement->fetchAll() as $row) $by_month[(int) $row['m']] = $row;
    $running = finance_cents($report['beginning']);
    $months = [];
    for ($m = 1; $m <= 12; $m++) {
        $in = finance_cents($by_month[$m]['collections'] ?? '0');
        $out = finance_cents($by_month[$m]['disbursements'] ?? '0');
        $running += $in - $out;
        $months[] = ['label' => date('F', mktime(0, 0, 0, $m, 1, $year)), 'collections' => finance_from_cents($in), 'disbursements' => finance_from_cents($out), 'ending' => finance_from_cents($running)];
    }
    return $report + ['months' => $months, 'year' => $year];
}

// Collections and disbursements of any period grouped by category, with every entry (OR / NTA / DV numbers), totals,
// the beginning and ending balance, and the cancelled official receipts of the period (listed, never counted).
function finance_period_report(PDO $connection, string $from, string $to, string $label): array
{
    $collections = $connection->prepare("SELECT c.name, COUNT(*) AS entries, SUM(t.amount) AS total FROM finance_transactions t INNER JOIN finance_categories c ON c.id = t.category_id WHERE t.type = 'income' AND t.status = 'posted' AND t.transaction_date BETWEEN :f AND :t GROUP BY c.id, c.name ORDER BY c.sort_order, c.name");
    $collections->execute(['f' => $from, 't' => $to]);
    $disbursements = $connection->prepare("SELECT c.name, COUNT(*) AS entries, SUM(t.amount) AS total FROM finance_transactions t INNER JOIN finance_categories c ON c.id = t.category_id WHERE t.type = 'expense' AND t.status = 'released' AND t.release_date BETWEEN :f AND :t GROUP BY c.id, c.name ORDER BY c.sort_order, c.name");
    $disbursements->execute(['f' => $from, 't' => $to]);
    $in = $connection->prepare("SELECT t.reference_no, t.transaction_date AS book_date, t.description, t.payor_or_payee, t.amount, c.name AS category_name FROM finance_transactions t INNER JOIN finance_categories c ON c.id = t.category_id WHERE t.type = 'income' AND t.status = 'posted' AND t.transaction_date BETWEEN :f AND :t ORDER BY c.sort_order, c.name, t.transaction_date, t.id");
    $in->execute(['f' => $from, 't' => $to]);
    $out = $connection->prepare("SELECT t.reference_no, t.release_date AS book_date, t.description, t.payor_or_payee, t.amount, c.name AS category_name FROM finance_transactions t INNER JOIN finance_categories c ON c.id = t.category_id WHERE t.type = 'expense' AND t.status = 'released' AND t.release_date BETWEEN :f AND :t ORDER BY c.sort_order, c.name, t.release_date, t.id");
    $out->execute(['f' => $from, 't' => $to]);
    $collection_rows = $collections->fetchAll();
    $disbursement_rows = $disbursements->fetchAll();
    $total_in = array_sum(array_map(static fn (array $r): int => finance_cents($r['total']), $collection_rows));
    $total_out = array_sum(array_map(static fn (array $r): int => finance_cents($r['total']), $disbursement_rows));
    $beginning = finance_balance_before($connection, $from, $to);
    $cancelled = $connection->prepare("SELECT t.reference_no, t.transaction_date, t.amount, t.payor_or_payee, t.cancel_reason, t.cancelled_at FROM finance_transactions t WHERE t.type = 'income' AND t.ref_kind = 'or' AND t.status = 'cancelled' AND t.transaction_date BETWEEN :f AND :t ORDER BY t.reference_no");
    $cancelled->execute(['f' => $from, 't' => $to]);
    return [
        'from' => $from, 'to' => $to, 'label' => $label, 'cancelled_ors' => $cancelled->fetchAll(),
        'collections' => $collection_rows, 'disbursements' => $disbursement_rows,
        'collection_entries' => $in->fetchAll(), 'disbursement_entries' => $out->fetchAll(),
        'total_collections' => finance_from_cents($total_in), 'total_disbursements' => finance_from_cents($total_out),
        'beginning' => finance_from_cents($beginning), 'ending' => finance_from_cents($beginning + $total_in - $total_out),
        'opening' => finance_opening($connection),
        // Ending balance split (Cash in Bank migration): null before it.
        'ending_split' => finance_bank_ready($connection) ? array_map('finance_from_cents', finance_account_balances($connection, date('Y-m-d', strtotime($to . ' +1 day')), $to)) : null,
    ];
}

// Printed-report settings from templates/finance/report_settings.php (editable), with safe defaults.
function finance_report_settings(): array
{
    $defaults = ['header_lines' => [], 'barangay_name' => 'BARANGAY SAN JOSE', 'office' => '', 'address' => '', 'logo' => '', 'monthly_title' => 'MONTHLY FINANCIAL REPORT', 'annual_title' => 'ANNUAL FINANCIAL REPORT', 'cashbook_title' => 'CASHBOOK', 'list_title' => 'FINANCIAL TRANSACTIONS', 'show_details' => true, 'signatories' => []];
    $settings = require __DIR__ . '/../templates/finance/report_settings.php';
    $settings = is_array($settings) ? array_merge($defaults, $settings) : $defaults;
    if ($settings['logo'] !== '' && !is_file(__DIR__ . '/../' . $settings['logo'])) $settings['logo'] = '';
    return $settings;
}

// One-line description of the list filters, for exports, printouts and the audit log.
function finance_filter_summary(PDO $connection, array $state): string
{
    $parts = [];
    if ($state['tab'] !== '') $parts[] = finance_tabs()[$state['tab']];
    if ($state['status'] !== '') $parts[] = finance_statuses()[$state['status']];
    if ($state['type'] !== '') $parts[] = finance_types()[$state['type']];
    if ($state['category'] !== null && ($category = finance_category($connection, $state['category']))) $parts[] = $category['name'];
    if ($state['from'] !== '' || $state['to'] !== '') $parts[] = ($state['from'] !== '' ? finance_format_date($state['from']) : 'start') . ' to ' . ($state['to'] !== '' ? finance_format_date($state['to']) : 'today');
    if ($state['q'] !== '') $parts[] = 'Search: ' . $state['q'];
    return $parts === [] ? 'All transactions' : implode(' · ', $parts);
}

// Report period from the request: ?year=2026 (annual) or ?month=2026-12 (monthly, the default). Never in the future.
// Returns [is_annual, year, month_no, 'YYYY' or 'YYYY-MM'].
function finance_report_period(array $input): array
{
    $year = filter_var($input['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => (int) date('Y')]]);
    if ($year) return [true, (int) $year, 0, (string) $year];
    $month = preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', (string) ($input['month'] ?? '')) && (string) $input['month'] <= date('Y-m') && (string) $input['month'] >= '2000-01' ? (string) $input['month'] : date('Y-m');
    [$y, $m] = array_map('intval', explode('-', $month));
    return [false, $y, $m, $month];
}

// Every transaction matching the list filters, in the list's order (for the Excel and PDF exports).
function finance_list_rows(PDO $connection, array $state, int $limit = 5000): array
{
    [$where, $params] = finance_list_where($state);
    $statement = $connection->prepare('SELECT t.*, c.name AS category_name FROM finance_transactions t INNER JOIN finance_categories c ON c.id = t.category_id WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . finance_sort_sql($state['sort'], $state['dir']) . ' LIMIT ' . max(1, $limit));
    $statement->execute($params);
    return $statement->fetchAll();
}

// ── Audit history shown on each transaction's page (Treasurer and Punong Barangay) ──────────────────────────────

function finance_history_labels(): array
{
    return ['finance_created' => 'Recorded', 'finance_updated' => 'Edited', 'finance_approved' => 'Approved', 'finance_rejected' => 'Rejected', 'finance_released' => 'Released', 'finance_cancelled' => 'Cancelled', 'finance_attachment_added' => 'Attachment added', 'finance_attachment_removed' => 'Attachment removed'];
}

function finance_field_labels(): array
{
    return ['transaction_date' => 'Date', 'category_id' => 'Category', 'description' => 'Description', 'amount' => 'Amount', 'payor_or_payee' => 'Payor / payee', 'payee_tin' => 'Payee TIN', 'resident_id' => 'Resident', 'payment_mode' => 'Mode of payment', 'check_no' => 'Check no.', 'remarks' => 'Remarks', 'status' => 'Status', 'release_date' => 'Release date'];
}

// A stored value as people read it (peso amounts, category and status names, dates).
function finance_history_value(PDO $connection, string $field, mixed $value): string
{
    if ($value === null || $value === '') return '—';
    return match ($field) {
        'amount' => finance_peso($value),
        'category_id' => (string) (finance_category($connection, (int) $value)['name'] ?? '#' . $value),
        'status' => finance_statuses()[(string) $value] ?? (string) $value,
        'payment_mode' => finance_payment_modes()[(string) $value] ?? (string) $value,
        'transaction_date', 'release_date' => finance_format_date((string) $value),
        'resident_id' => '#' . $value,
        default => is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE),
    };
}

// Audit entries of one transaction, oldest first, with their changes as [label, old, new] rows.
function finance_history(PDO $connection, int $transaction_id): array
{
    $statement = $connection->prepare("SELECT l.id, l.action, l.details, l.created_at, u.name AS user_name, u.role AS user_role FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity_type = 'finance' AND l.entity_id = :id ORDER BY l.created_at, l.id");
    $statement->execute(['id' => $transaction_id]);
    $history = [];
    foreach ($statement->fetchAll() as $row) {
        $details = json_decode((string) $row['details'], true) ?: [];
        $changes = [];
        foreach ((array) ($details['changes'] ?? []) as $field => $change) {
            $changes[] = [finance_field_labels()[$field] ?? ucfirst(str_replace('_', ' ', (string) $field)), finance_history_value($connection, (string) $field, $change['old'] ?? null), finance_history_value($connection, (string) $field, $change['new'] ?? null)];
        }
        if ($row['action'] === 'finance_created') foreach ((array) ($details['values'] ?? []) as $field => $value) if ($value !== null && $value !== '') $changes[] = [finance_field_labels()[$field] ?? (string) $field, '', finance_history_value($connection, (string) $field, $value)];
        $notes = array_values(array_filter([isset($details['reason']) ? 'Reason: ' . $details['reason'] : null, isset($details['remarks']) && $details['remarks'] !== '' ? 'Remarks: ' . $details['remarks'] : null, isset($details['name']) && str_starts_with($row['action'], 'finance_attachment') ? 'File: ' . $details['name'] : null, isset($details['budget_warning']) ? 'Budget warning: ' . $details['budget_warning'] : null]));
        $history[] = ['label' => finance_history_labels()[$row['action']] ?? ucfirst(str_replace('_', ' ', (string) $row['action'])), 'user' => $row['user_name'] ?: 'Unavailable account', 'role' => finance_role_label($row['user_role']) ?: '', 'at' => $row['created_at'], 'changes' => $changes, 'notes' => $notes];
    }
    return $history;
}

// ── Attachments (private storage/finance/, served only by finance_attachment.php) ──────────────────────────────

function finance_attachment_root(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'finance';
}

function finance_attachment_types(): array
{
    return ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
}

// Validates an upload (size, real type checked on the server; images must decode, PDFs must start with %PDF-) and stores
// it under a random name. Returns [stored_name, mime, size]. Throws RuntimeException with a safe message.
function finance_store_attachment(array $file): array
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose a file to upload.');
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('The file is larger than 10 MB.');
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) throw new RuntimeException('The file could not be uploaded. Please try again.');
    $path = (string) $file['tmp_name'];
    $size = (int) filesize($path);
    if ($size < 1 || $size > FINANCE_ATTACHMENT_MAX_BYTES) throw new RuntimeException('The file is larger than 10 MB.');
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $extension = finance_attachment_types()[$mime] ?? null;
    if ($extension === null) throw new RuntimeException('Upload a JPG, PNG or WebP image, or a PDF file.');
    if ($extension === 'pdf' ? (string) file_get_contents($path, false, null, 0, 5) !== '%PDF-' : @getimagesize($path) === false) throw new RuntimeException('The file could not be read. Upload a JPG, PNG, WebP or PDF file.');
    $directory = finance_attachment_root();
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('The attachment folder could not be prepared.');
    $name = bin2hex(random_bytes(16)) . '.' . $extension;
    if (!move_uploaded_file($path, $directory . DIRECTORY_SEPARATOR . $name)) throw new RuntimeException('The file could not be stored. Please try again.');
    return [$name, $mime, $size];
}

function finance_attachment_path(?string $stored_name): ?string
{
    if ($stored_name === null || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|pdf)$/', $stored_name)) return null;
    $path = finance_attachment_root() . DIRECTORY_SEPARATOR . $stored_name;
    return is_file($path) ? $path : null;
}

// A display-safe original file name (no path, no control characters, at most 150 characters).
function finance_clean_filename(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F<>:"|?*]/u', '', $name) ?? '';
    return mb_substr($name !== '' ? $name : 'attachment', 0, 150);
}

function finance_attachments(PDO $connection, int $transaction_id, bool $archived = false): array
{
    $statement = $connection->prepare('SELECT a.*, u.name AS uploaded_by_name FROM finance_attachments a LEFT JOIN users u ON u.id = a.uploaded_by WHERE a.transaction_id = :id AND a.archived_at IS ' . ($archived ? 'NOT NULL' : 'NULL') . ' ORDER BY a.created_at, a.id');
    $statement->execute(['id' => $transaction_id]);
    return $statement->fetchAll();
}
