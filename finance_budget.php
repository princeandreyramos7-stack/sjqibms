<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
finance_require('view');
$connection = db();
$ready = finance_ready($connection) && finance_budget_ready($connection);
$lockable = $ready && finance_budget_lock_ready($connection);

// Annual budget per Expense category: appropriated (set by the Treasurer), released, awaiting approval or release,
// remaining and percentage used. Each year's budget is Draft or Locked (migration 20261208_finance_budget_lock):
//   Draft  : the Treasurer adds, changes or removes amounts (a removed entry is archived, never deleted).
//   Locked : approved by the System Administrator (Punong Barangay) with "Approve & Lock"; nobody can change it. The
//            System Administrator can unlock it only with a reason (e.g. a supplemental budget), which returns it to
//            Draft. Reports and the budget warning on disbursements use the amounts as last approved and locked.
// While it is Locked, the Treasurer can "Request Unlock" with a reason: the System Administrator gets a bell notification
// and either unlocks it (the request's reason is filled in) or declines it with a reason (the Treasurer is notified).
// Every save, lock, unlock, request and decline is recorded in the audit log (entity finance_budget, id = the year).
$current_year = (int) date('Y');
$year = filter_var($_GET['year'] ?? $_POST['year'] ?? $current_year, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => $current_year + 1]]) ?: $current_year;
$errors = [];
$inputs = [];
$form_error = null;
$unlock_reason = '';
$request_reason = '';

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? 'save');
    finance_require(in_array($action, ['lock', 'unlock', 'decline_unlock'], true) ? 'budget_lock' : 'budget');
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('finance_error', 'Your session expired. Please try again.'); redirect('finance_budget.php?year=' . $year); }
    $categories = [];
    foreach (finance_categories($connection, 'expense', null, true) as $category) $categories[(int) $category['id']] = $category;
    $category_name = static fn (int $id): string => (string) ($categories[$id]['name'] ?? 'Category #' . $id);

    if ($action === 'save') {
        $inputs = array_map(static fn ($v): string => trim((string) $v), (array) ($_POST['appropriated'] ?? []));
        $amounts = [];
        // Optional remarks for the System Administrator (sent as "reason" by the Save dialog), up to 500 characters.
        $remarks = residents_collapse((string) ($_POST['reason'] ?? ''));
        if (mb_strlen($remarks) > 500) $form_error = 'Remarks must not exceed 500 characters. The budget was not saved.';
        foreach ($inputs as $category_id => $raw) {
            $category_id = (int) $category_id;
            if (!isset($categories[$category_id])) continue;
            // With the lock: an empty box removes the entry (archived); "0" is a budget of zero. Before it: both are zero.
            if ($raw === '') { $amounts[$category_id] = $lockable ? null : '0.00'; continue; }
            if (preg_match('/^0+(\.0{1,2})?$/', str_replace(',', '', $raw))) { $amounts[$category_id] = '0.00'; continue; }
            $amount = finance_parse_amount($raw);
            if ($amount === null) $errors[$category_id] = 'Enter an amount of zero or more, with up to two decimals.';
            else $amounts[$category_id] = $amount;
        }
        if ($errors === [] && $form_error === null) {
            try {
                $connection->beginTransaction();
                $existing = $connection->prepare('SELECT category_id, appropriated' . ($lockable ? ', status, archived_at' : '') . ' FROM finance_budgets WHERE budget_year = :year FOR UPDATE');
                $existing->execute(['year' => $year]);
                $old = $existing->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
                if ($lockable && array_filter($old, static fn (array $row): bool => $row['status'] === 'locked') !== []) {
                    $connection->rollBack();
                    flash('finance_error', 'The ' . $year . ' budget is Locked and cannot be changed. Use Request Unlock on this page to ask the System Administrator (Punong Barangay) to unlock it. No changes were made.');
                    redirect('finance_budget.php?year=' . $year);
                }
                $changes = [];
                $upsert = $connection->prepare('INSERT INTO finance_budgets (budget_year, category_id, appropriated, created_by, updated_by) VALUES (:year, :category, :amount, :user, :updater) ON DUPLICATE KEY UPDATE appropriated = VALUES(appropriated), updated_by = VALUES(updated_by)' . ($lockable ? ', archived_at = NULL, archived_by = NULL' : ''));
                $archive = $lockable ? $connection->prepare('UPDATE finance_budgets SET archived_at = NOW(), archived_by = :user, updated_by = :updater WHERE budget_year = :year AND category_id = :category AND archived_at IS NULL') : null;
                foreach ($amounts as $category_id => $amount) {
                    $row = $old[$category_id] ?? null;
                    $before = $row !== null && ($row['archived_at'] ?? null) === null ? $row['appropriated'] : null;
                    if ($amount === null) {   // removed while Draft: archived, never deleted
                        if ($before === null) continue;
                        $archive->execute(['user' => current_user()['id'], 'updater' => current_user()['id'], 'year' => $year, 'category' => $category_id]);
                        $changes[$category_name($category_id)] = ['old' => $before, 'new' => null];
                        continue;
                    }
                    if ($before === null && $amount === '0.00' && !$lockable) continue;
                    if ($before !== null && finance_cents($before) === finance_cents($amount)) continue;
                    $upsert->execute(['year' => $year, 'category' => $category_id, 'amount' => $amount, 'user' => current_user()['id'], 'updater' => current_user()['id']]);
                    $changes[$category_name($category_id)] = ['old' => $before, 'new' => $amount];
                }
                if ($changes !== []) residents_audit($connection, 'finance_budget', $year, 'finance_budget_updated', ['name' => 'Budget ' . $year, 'changed_fields' => array_keys($changes), 'changes' => $changes] + ($remarks !== '' ? ['remarks' => $remarks] : []));
                // The System Administrator is told that a Draft is ready to review and Approve & Lock (one notification per
                // year, refreshed and marked unread on every save that changes something).
                if ($changes !== [] && $lockable) {
                    $sum = $connection->prepare('SELECT COALESCE(SUM(appropriated), 0) FROM finance_budgets WHERE budget_year = :year AND archived_at IS NULL');
                    $sum->execute(['year' => $year]);
                    finance_budget_notify($connection, $year, 'finance_budget_draft_saved', 'Budget ' . $year . ' saved: ready for approval', current_user()['name'] . ' saved the ' . $year . ' budget as Draft (' . count($changes) . ' categor' . (count($changes) === 1 ? 'y' : 'ies') . ' changed; total ' . finance_peso((string) $sum->fetchColumn()) . '). Review it and Approve & Lock.' . ($remarks !== '' ? ' Remarks: ' . $remarks : ''), 'super_admin');
                }
                $connection->commit();
                if ($changes === []) {
                    // A warning that stays on the page (finance_notice, role=status: not turned into a toast that disappears).
                    flash('finance_notice', 'Nothing was saved: no amount was changed.' . ($remarks !== '' ? ' Your remarks were not sent.' : '') . ' Change an amount first, then Save Budget.' . ($lockable ? ' If nothing needs to change, use Send to Admin for Approval below to tell the System Administrator that the Draft is ready.' : ''));
                    redirect('finance_budget.php?year=' . $year);
                }
                flash('finance_success', 'The ' . $year . ' budget was saved as Draft (' . count($changes) . ' categor' . (count($changes) === 1 ? 'y' : 'ies') . ' changed).' . ($lockable ? ' The System Administrator was notified. It counts in reports once it is approved and locked.' : ''));
                redirect('finance_budget.php?year=' . $year);
            } catch (PDOException) {
                if ($connection->inTransaction()) $connection->rollBack();
                $form_error = 'The budget could not be saved. No changes were made.';
            }
        }
    } elseif ($lockable && in_array($action, ['lock', 'unlock'], true)) {
        $unlock_reason = residents_collapse((string) ($_POST['reason'] ?? ''));
        try {
            $connection->beginTransaction();
            $statement = $connection->prepare('SELECT category_id, appropriated, status, approved_amount, archived_at FROM finance_budgets WHERE budget_year = :year FOR UPDATE');
            $statement->execute(['year' => $year]);
            $rows = $statement->fetchAll();
            $locked = array_filter($rows, static fn (array $row): bool => $row['status'] === 'locked') !== [];
            if ($action === 'lock') {
                if ($locked) throw new RuntimeException('The ' . $year . ' budget is already Locked.');
                $total = 0;
                $changes = [];
                foreach ($rows as $row) {
                    $new = $row['archived_at'] === null ? (string) $row['appropriated'] : null;
                    if ($new !== null) $total += finance_cents($new);
                    $previous = $row['approved_amount'];
                    if ($previous === null && $new === null) continue;
                    if ($previous !== null && $new !== null && finance_cents($previous) === finance_cents($new)) continue;
                    $changes[$category_name((int) $row['category_id'])] = ['old' => $previous, 'new' => $new];
                }
                if ($total <= 0) throw new RuntimeException('There is nothing to approve for ' . $year . '. The Treasurer must enter at least one budget amount first.');
                $connection->prepare("UPDATE finance_budgets SET status = 'locked', approved_amount = CASE WHEN archived_at IS NULL THEN appropriated ELSE NULL END, locked_by = :user, locked_at = NOW() WHERE budget_year = :year")->execute(['user' => current_user()['id'], 'year' => $year]);
                residents_audit($connection, 'finance_budget', $year, 'finance_budget_locked', ['name' => 'Budget ' . $year, 'status' => 'locked', 'total' => finance_from_cents($total), 'changed_fields' => array_keys($changes), 'changes' => $changes]);
                finance_budget_notify($connection, $year, 'finance_budget_locked', 'Budget ' . $year . ' approved and locked', current_user()['name'] . ' approved and locked the ' . $year . ' budget (' . finance_peso(finance_from_cents($total)) . '). Reports now use it. It can no longer be changed unless it is unlocked with a reason.');
                $message = 'The ' . $year . ' budget (' . finance_peso(finance_from_cents($total)) . ') was approved and locked. Reports now use it, and it cannot be changed unless it is unlocked with a reason.';
            } else {
                if (!$locked) throw new RuntimeException('The ' . $year . ' budget is not Locked.');
                if (mb_strlen($unlock_reason) < 5 || mb_strlen($unlock_reason) > 255) { $errors['reason'] = 'Give the reason for unlocking (5 to 255 characters), for example a supplemental budget.'; throw new DomainException('invalid'); }
                $connection->prepare("UPDATE finance_budgets SET status = 'draft' WHERE budget_year = :year")->execute(['year' => $year]);
                residents_audit($connection, 'finance_budget', $year, 'finance_budget_unlocked', ['name' => 'Budget ' . $year, 'status' => 'draft', 'reason' => $unlock_reason]);
                finance_budget_notify($connection, $year, 'finance_budget_unlocked', 'Budget ' . $year . ' unlocked: you can edit it again', current_user()['name'] . ' returned the ' . $year . ' budget to Draft. Reason: ' . $unlock_reason);
                $message = 'The ' . $year . ' budget was unlocked and is a Draft again, so the Treasurer can change it. Reports keep using the last approved amounts until it is locked again.';
            }
            $connection->commit();
            flash('finance_success', $message);
            redirect('finance_budget.php?year=' . $year);
        } catch (DomainException) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = 'The budget was not unlocked. Please give a reason.';
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = 'The budget status could not be changed. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getMessage() . ' No changes were made.';
        }
    } elseif ($lockable && in_array($action, ['request_unlock', 'decline_unlock'], true)) {
        // Request Unlock (Treasurer) / Decline (System Administrator). Nothing in the budget changes; both are recorded
        // in the audit log and the other side gets a bell notification.
        $reason = residents_collapse((string) ($_POST['reason'] ?? ''));
        if ($action === 'request_unlock') $request_reason = $reason;
        try {
            $connection->beginTransaction();
            $statement = $connection->prepare("SELECT COUNT(*) FROM finance_budgets WHERE budget_year = :year AND status = 'locked' FOR UPDATE");
            $statement->execute(['year' => $year]);
            if ((int) $statement->fetchColumn() === 0) throw new RuntimeException('The ' . $year . ' budget is not Locked, so it can already be changed.');
            $open = finance_budget_unlock_state($connection, $year)['request'];
            if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
                if ($action === 'request_unlock') $errors['request_reason'] = 'Give the reason (5 to 255 characters), for example a supplemental budget for the evacuation center repairs.';
                throw new RuntimeException($action === 'request_unlock' ? 'The request was not sent. Please give a reason.' : 'The request was not declined. Please give a reason (5 to 255 characters).');
            }
            if ($action === 'request_unlock') {
                if ($open !== null) throw new RuntimeException('An unlock request (sent ' . finance_format_datetime($open['at']) . ') is already waiting for the System Administrator.');
                residents_audit($connection, 'finance_budget', $year, 'finance_budget_unlock_requested', ['name' => 'Budget ' . $year, 'reason' => $reason]);
                finance_budget_notify($connection, $year, 'finance_budget_unlock_requested', 'Budget ' . $year . ': unlock requested', current_user()['name'] . ' asks you to unlock the ' . $year . ' budget so it can be changed. Reason: ' . $reason, 'super_admin');
                $message = 'Your request to unlock the ' . $year . ' budget was sent to the System Administrator. You will be notified when it is unlocked or declined.';
            } else {
                if ($open === null) throw new RuntimeException('There is no unlock request waiting for the ' . $year . ' budget.');
                residents_audit($connection, 'finance_budget', $year, 'finance_budget_unlock_declined', ['name' => 'Budget ' . $year, 'reason' => $reason, 'request' => $open['reason']]);
                finance_budget_notify($connection, $year, 'finance_budget_unlock_declined', 'Budget ' . $year . ': unlock request declined', current_user()['name'] . ' kept the ' . $year . ' budget locked. Reason: ' . $reason);
                $message = 'The unlock request was declined. The ' . $year . ' budget stays Locked, and the Treasurer was notified with your reason.';
            }
            $connection->commit();
            flash('finance_success', $message);
            redirect('finance_budget.php?year=' . $year);
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = 'The request could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            if ($action === 'decline_unlock' || !isset($errors['request_reason'])) { flash('finance_error', $exception->getMessage()); redirect('finance_budget.php?year=' . $year); }
            $form_error = $exception->getMessage();
        }
    } elseif ($lockable && $action === 'submit_approval') {
        // Send to Admin for Approval (Treasurer): the Draft is ready and nothing needs to change. No amount changes; it is
        // recorded in the audit log and the System Administrator gets the same "ready for approval" notification as a save.
        $remarks = residents_collapse((string) ($_POST['reason'] ?? ''));
        try {
            if (mb_strlen($remarks) > 500) throw new RuntimeException('Remarks must not exceed 500 characters. The budget was not sent for approval.');
            $connection->beginTransaction();
            $statement = $connection->prepare("SELECT COUNT(*) AS entries, SUM(status = 'locked') AS locked, COALESCE(SUM(CASE WHEN archived_at IS NULL THEN appropriated ELSE 0 END), 0) AS total FROM finance_budgets WHERE budget_year = :year FOR UPDATE");
            $statement->execute(['year' => $year]);
            $row = $statement->fetch();
            if ((int) $row['locked'] > 0) throw new RuntimeException('The ' . $year . ' budget is already Locked. Nothing was sent.');
            if ((int) $row['entries'] === 0 || finance_cents((string) $row['total']) <= 0) throw new RuntimeException('There is nothing to approve for ' . $year . ' yet. Enter at least one amount and Save Budget first.');
            residents_audit($connection, 'finance_budget', $year, 'finance_budget_submitted', ['name' => 'Budget ' . $year, 'draft_total' => (string) $row['total']] + ($remarks !== '' ? ['remarks' => $remarks] : []));
            finance_budget_notify($connection, $year, 'finance_budget_draft_saved', 'Budget ' . $year . ' ready for approval', current_user()['name'] . ' sent the ' . $year . ' Draft budget (total ' . finance_peso((string) $row['total']) . ') for approval. Review it and Approve & Lock.' . ($remarks !== '' ? ' Remarks: ' . $remarks : ''), 'super_admin');
            $connection->commit();
            flash('finance_success', 'The ' . $year . ' budget was sent to the System Administrator for approval.');
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            flash('finance_error', 'The budget could not be sent for approval. No changes were made.');
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            flash('finance_error', $exception->getMessage());
        }
        redirect('finance_budget.php?year=' . $year);
    } else {
        flash('finance_error', 'This action is not available.');
        redirect('finance_budget.php?year=' . $year);
    }
}

$rows = $ready ? finance_budget_rows($connection, $year) : [];
$totals = ['appropriated' => 0, 'released' => 0, 'awaiting' => 0];
foreach ($rows as $row) foreach ($totals as $key => $value) $totals[$key] += finance_cents($row[$key]);
$state = $lockable ? finance_budget_status($connection, $year) : null;
$is_locked = $state !== null && $state['status'] === 'locked';
$editable = $ready && finance_can('budget') && !$is_locked;
// While a Draft follows an earlier approval, show the approved amounts beside the draft ones.
$show_approved = $state !== null && $state['status'] === 'draft' && $state['has_approved'];
$approved_total = 0;
foreach ($rows as $row) $approved_total += finance_cents($row['approved_amount'] ?? 0);
$can_lock = $lockable && finance_can('budget_lock');
$unlock_state = $is_locked ? finance_budget_unlock_state($connection, $year) : ['request' => null, 'declined' => null];
$open_request = $unlock_state['request'];
// The System Administrator's unlock reason starts from the Treasurer's request.
if ($open_request !== null && $unlock_reason === '' && $_SERVER['REQUEST_METHOD'] !== 'POST') $unlock_reason = $open_request['reason'];
$history = $lockable && finance_can('audit') ? finance_budget_history($connection, $year) : [];
$years = range($current_year + 1, min($current_year - 5, $year));
$columns = $show_approved ? 7 : 6;
$page_title = 'Budget ' . $year; $active_page = 'finance';
$page_styles = ['assets/css/finance.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading">
        <div><h1>Financial Management</h1><p>Annual budget per expense category. Released amounts count only disbursements that were paid out.</p></div>
    </div>
    <?= finance_nav('budget') ?>
    <?php if ($success = flash('finance_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('finance_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if ($notice = flash('finance_notice')): ?><div class="dashboard-status warning" role="status"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted amounts.</div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">The budget needs its database table before it can be recorded. No records have been changed.</div>
    <?php else: ?>
        <section class="dashboard-panel resident-list-panel">
            <form class="resident-filters fin-filters" method="get" action="finance_budget.php">
                <div class="resident-filter-group"><label class="activity-filter-label" for="budget-year">Year</label><select class="activity-filter-select" id="budget-year" name="year" data-fin-autosubmit><?php foreach ($years as $option): ?><option value="<?= e((string) $option) ?>" <?= $option === $year ? 'selected' : '' ?>><?= e((string) $option) ?></option><?php endforeach; ?></select></div>
                <div class="activity-filter-actions"><button class="btn btn-primary btn-sm" type="submit" data-fin-autosubmit-button>Show</button></div>
            </form>

            <?php if ($state !== null): ?>
                <div class="fin-budget-status is-<?= e($state['status']) ?>" role="status">
                    <div class="fin-budget-status-head">
                        <span class="resident-status resident-status-<?= $is_locked ? 'active' : ($state['status'] === 'draft' ? 'pending' : 'inactive') ?>"><?= $is_locked ? 'Locked' : ($state['status'] === 'draft' ? 'Draft' : 'Not started') ?></span>
                        <strong><?= e((string) $year) ?> Budget</strong>
                    </div>
                    <?php if ($is_locked): ?>
                        <p>Approved and locked by <?= e($state['locked_by_name'] ?: 'Unavailable account') ?> on <?= e(finance_format_datetime($state['locked_at'])) ?>. Reports use this budget. <?= finance_can('budget') ? 'It cannot be changed. To change it, send a Request Unlock below with the reason (for example, a supplemental budget).' : '' ?></p>
                        <?php if ($open_request !== null): ?><p class="fin-budget-status-reason"><strong>Unlock requested</strong> by <?= e($open_request['by']) ?> on <?= e(finance_format_datetime($open_request['at'])) ?>. Reason: <?= e($open_request['reason']) ?><?= $can_lock ? '' : ' Waiting for the System Administrator.' ?></p><?php endif; ?>
                        <?php if ($unlock_state['declined'] !== null): ?><p class="fin-budget-status-reason"><strong>Unlock request declined</strong> by <?= e($unlock_state['declined']['by']) ?> on <?= e(finance_format_datetime($unlock_state['declined']['at'])) ?>. Reason: <?= e($unlock_state['declined']['reason']) ?></p><?php endif; ?>
                    <?php elseif ($state['status'] === 'draft'): ?>
                        <p>Draft: <?= finance_can('budget') ? 'you can still add, change or remove amounts.' : 'the Treasurer can still change it.' ?> <?= $state['has_approved'] ? 'Reports keep using the budget last approved by ' . e($state['locked_by_name'] ?: 'Unavailable account') . ' on ' . e(finance_format_datetime($state['locked_at'])) . ' until it is locked again.' : 'It is not counted in reports until it is approved and locked.' ?></p>
                        <?php if ($state['unlock'] !== null): ?><p class="fin-budget-status-reason">Unlocked by <?= e($state['unlock']['by']) ?> on <?= e(finance_format_datetime($state['unlock']['at'])) ?>. Reason: <?= e($state['unlock']['reason']) ?></p><?php endif; ?>
                    <?php else: ?>
                        <p><?= finance_can('budget') ? 'No amounts entered yet. Enter the budget below and save it as a Draft; the System Administrator then approves and locks it.' : 'The Treasurer has not entered this budget yet.' ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="post" action="finance_budget.php">
                <?= csrf_field() ?><input type="hidden" name="year" value="<?= e((string) $year) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="reason" value="">
                <div class="resident-table-wrap fin-budget-wrap">
                    <table class="resident-table fin-table fin-budget-table">
                        <thead><tr><th scope="col">Expense Category</th><?php if ($show_approved): ?><th scope="col" class="fin-num">Last Approved</th><?php endif; ?><th scope="col" class="fin-num"><?= $show_approved ? 'Draft' : 'Appropriated' ?></th><th scope="col" class="fin-num">Released</th><th scope="col" class="fin-num">Awaiting Release</th><th scope="col" class="fin-num">Remaining</th><th scope="col">Used</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): $percent = $row['percent']; $over = finance_cents($row['remaining']) < 0; ?>
                            <tr class="<?= $over ? 'fin-row-over' : '' ?>">
                                <td class="resident-name"><?= e($row['name']) ?><?= (int) $row['is_active'] === 1 ? '' : '<span class="fin-sub">Inactive category</span>' ?></td>
                                <?php if ($show_approved): ?><td class="fin-num"><?= $row['approved_amount'] !== null ? e(finance_peso($row['approved_amount'])) : '<span class="activity-detail-muted">Not set</span>' ?></td><?php endif; ?>
                                <td class="fin-num"><?php if ($editable): ?><input class="form-control form-control-sm fin-budget-input<?= isset($errors[(int) $row['id']]) ? ' is-invalid' : '' ?>" name="appropriated[<?= e((string) $row['id']) ?>]" inputmode="decimal" data-fin-amount maxlength="17" value="<?= e($inputs[(string) $row['id']] ?? $inputs[(int) $row['id']] ?? ($row['budget_id'] !== null ? $row['appropriated'] : '')) ?>" placeholder="<?= $lockable ? 'Not set' : '0.00' ?>" aria-label="Appropriated for <?= e($row['name']) ?>"><?php if (isset($errors[(int) $row['id']])): ?><div class="invalid-feedback d-block"><?= e($errors[(int) $row['id']]) ?></div><?php endif; ?><?php else: ?><?= $row['budget_id'] !== null ? e(finance_peso($row['appropriated'])) : '<span class="activity-detail-muted">Not set</span>' ?><?php endif; ?></td>
                                <td class="fin-num"><?= e(finance_peso($row['released'])) ?></td>
                                <td class="fin-num"><?= e(finance_peso($row['awaiting'])) ?></td>
                                <td class="fin-num<?= $over ? ' fin-over' : '' ?>"><?= e(finance_peso($row['remaining'])) ?></td>
                                <td class="fin-used"><?php if ($percent === null): ?><span class="fin-over">No budget</span><?php else: ?><span class="fin-bar<?= $percent >= 100 ? ' is-over' : ($percent >= 80 ? ' is-high' : '') ?>"><span style="width: <?= e((string) min(100, $percent)) ?>%"></span></span><span class="fin-used-label"><?= e(number_format($percent, 1)) ?>%</span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($rows === []): ?><tr><td colspan="<?= $columns ?>" class="fin-empty-row">No expense categories yet.</td></tr><?php endif; ?>
                        </tbody>
                        <tbody class="fin-total-row"><tr><td>Total</td><?php if ($show_approved): ?><td class="fin-num"><?= e(finance_peso(finance_from_cents($approved_total))) ?></td><?php endif; ?><td class="fin-num"><?= e(finance_peso(finance_from_cents($totals['appropriated']))) ?></td><td class="fin-num"><?= e(finance_peso(finance_from_cents($totals['released']))) ?></td><td class="fin-num"><?= e(finance_peso(finance_from_cents($totals['awaiting']))) ?></td><td class="fin-num"><?= e(finance_peso(finance_from_cents($totals['appropriated'] - $totals['released']))) ?></td><td><?= $totals['appropriated'] > 0 ? e(number_format($totals['released'] / $totals['appropriated'] * 100, 1)) . '%' : '' ?></td></tr></tbody>
                    </table>
                </div>
                <p class="fin-hint">Remaining = <?= $show_approved ? 'draft' : 'appropriated' ?> − released. "Awaiting Release" is money in disbursements that are pending approval or approved but not yet paid; a new disbursement gets a warning when it does not fit in what is left of the approved budget after these.<?= $editable && $lockable ? ' Leave a box empty to remove that entry.' : '' ?></p>
                <?php if ($editable): ?><div class="form-actions"><button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Save the <?= e((string) $year) ?> budget<?= $lockable ? ' as Draft' : '' ?>?" data-dialog-message="Changes are recorded in the audit log with the old and new amounts.<?= $lockable ? ' The System Administrator then approves and locks it.' : '' ?>" data-dialog-reason="Remarks for the System Administrator" data-dialog-reason-optional="true" data-dialog-confirm="Save Budget" data-dialog-dismiss="Cancel">Save Budget</button></div><?php endif; ?>
            </form>
        </section>

        <?php if ($lockable && $editable && $state !== null && $state['status'] === 'draft'): ?>
            <section class="dashboard-panel resident-form-panel fin-budget-lock" id="send-approval">
                <h2 class="fin-section-title">Send to Admin for Approval</h2>
                <p class="fin-hint">Use this when the Draft is ready and nothing more needs to change. The System Administrator gets a notification to review it and Approve &amp; Lock. (Saving changed amounts already notifies the System Administrator.)</p>
                <form method="post" action="finance_budget.php">
                    <?= csrf_field() ?><input type="hidden" name="year" value="<?= e((string) $year) ?>"><input type="hidden" name="action" value="submit_approval"><input type="hidden" name="reason" value="">
                    <button class="btn btn-primary fin-section-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Send the <?= e((string) $year) ?> budget for approval?" data-dialog-message="Total: <?= e(finance_peso(finance_from_cents($totals['appropriated']))) ?>. No amount is changed. The System Administrator will be notified." data-dialog-reason="Remarks for the System Administrator" data-dialog-reason-optional="true" data-dialog-confirm="Send for Approval" data-dialog-dismiss="Cancel">Send to Admin for Approval</button>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($is_locked && finance_can('budget')): ?>
            <section class="dashboard-panel resident-form-panel fin-budget-lock" id="request-unlock">
                <h2 class="fin-section-title">Request Unlock</h2>
                <?php if ($open_request !== null): ?>
                    <p class="fin-hint">Your request was sent on <?= e(finance_format_datetime($open_request['at'])) ?> and is waiting for the System Administrator. You will get a notification when the budget is unlocked or the request is declined.</p>
                <?php else: ?>
                    <p class="fin-hint">The System Administrator gets a notification with your reason and can unlock the budget so you can change it.</p>
                    <form method="post" action="finance_budget.php">
                        <?= csrf_field() ?><input type="hidden" name="year" value="<?= e((string) $year) ?>"><input type="hidden" name="action" value="request_unlock">
                        <label class="form-label" for="request_reason">Reason <span class="resident-required" aria-hidden="true">*</span></label>
                        <textarea class="form-control<?= isset($errors['request_reason']) ? ' is-invalid' : '' ?>" id="request_reason" name="reason" rows="2" minlength="5" maxlength="255" required placeholder="e.g. Supplemental budget for the evacuation center repairs"><?= e($request_reason) ?></textarea>
                        <?php if (isset($errors['request_reason'])): ?><div class="invalid-feedback d-block"><?= e($errors['request_reason']) ?></div><?php endif; ?>
                        <button class="btn btn-primary fin-section-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Ask to unlock the <?= e((string) $year) ?> budget?" data-dialog-message="The System Administrator will be notified with your reason." data-dialog-confirm="Send Request" data-dialog-dismiss="Cancel">Request Unlock</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($can_lock && $state !== null && $state['status'] !== 'empty'): ?>
            <section class="dashboard-panel resident-form-panel fin-budget-lock">
                <?php if ($state['status'] === 'draft'): ?>
                    <h2 class="fin-section-title">Approve &amp; Lock</h2>
                    <p class="fin-hint">Check the Draft amounts above. Once locked, the Treasurer can no longer change them, and reports and the budget warning on disbursements use them.</p>
                    <form method="post" action="finance_budget.php">
                        <?= csrf_field() ?><input type="hidden" name="year" value="<?= e((string) $year) ?>"><input type="hidden" name="action" value="lock">
                        <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Approve and lock the <?= e((string) $year) ?> budget?" data-dialog-message="Total: <?= e(finance_peso(finance_from_cents($totals['appropriated']))) ?>. The Treasurer cannot change it unless you unlock it with a reason. This is recorded in the audit log." data-dialog-confirm="Approve &amp; Lock" data-dialog-dismiss="Cancel">Approve &amp; Lock</button>
                    </form>
                <?php else: ?>
                    <h2 class="fin-section-title">Unlock Budget</h2>
                    <?php if ($open_request !== null): ?>
                        <div class="dashboard-status warning fin-budget-warning" role="status"><p><strong>The Treasurer asked to unlock this budget</strong> (<?= e($open_request['by']) ?>, <?= e(finance_format_datetime($open_request['at'])) ?>). Reason: <?= e($open_request['reason']) ?></p>
                            <form method="post" action="finance_budget.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="year" value="<?= e((string) $year) ?>"><input type="hidden" name="action" value="decline_unlock"><input type="hidden" name="reason" value=""><button class="btn btn-sm btn-outline-secondary" type="submit" data-form-confirm="custom" data-dialog-heading="Decline the unlock request?" data-dialog-message="The <?= e((string) $year) ?> budget stays Locked. The Treasurer will be notified with your reason." data-dialog-reason="Reason for declining" data-dialog-confirm="Decline Request" data-dialog-dismiss="Cancel">Decline Request</button></form>
                        </div>
                    <?php endif; ?>
                    <form method="post" action="finance_budget.php">
                        <?= csrf_field() ?><input type="hidden" name="year" value="<?= e((string) $year) ?>"><input type="hidden" name="action" value="unlock">
                        <label class="form-label" for="unlock_reason">Reason for unlocking <span class="resident-required" aria-hidden="true">*</span></label>
                        <textarea class="form-control<?= isset($errors['reason']) ? ' is-invalid' : '' ?>" id="unlock_reason" name="reason" rows="2" minlength="5" maxlength="255" required placeholder="e.g. Supplemental budget for the evacuation center repairs"><?= e($unlock_reason) ?></textarea>
                        <?php if (isset($errors['reason'])): ?><div class="invalid-feedback d-block"><?= e($errors['reason']) ?></div><?php endif; ?>
                        <button class="btn btn-outline-danger fin-section-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Unlock the <?= e((string) $year) ?> budget?" data-dialog-message="It returns to Draft so the Treasurer can change it. Reports keep using the current approved amounts until you lock it again. Your reason is recorded in the audit log." data-dialog-confirm="Unlock" data-dialog-dismiss="Keep Locked" data-dialog-danger="true">Unlock</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($history !== []): ?>
            <section class="dashboard-panel resident-form-panel fin-history">
                <h2 class="fin-section-title"><?= e((string) $year) ?> Budget History</h2>
                <ol class="fin-history-list">
                    <?php foreach ($history as $entry): ?>
                        <li>
                            <div class="fin-history-head"><strong><?= e($entry['label']) ?></strong><span><?= e(finance_format_datetime($entry['at'])) ?> · <?= e($entry['user']) ?><?= $entry['role'] !== '' ? ' (' . e($entry['role']) . ')' : '' ?></span></div>
                            <?php foreach ($entry['notes'] as $note): ?><p class="fin-history-note"><?= e($note) ?></p><?php endforeach; ?>
                            <?php if ($entry['changes'] !== []): ?>
                                <table class="fin-history-table"><thead><tr><th scope="col">Category</th><th scope="col">Old amount</th><th scope="col">New amount</th></tr></thead><tbody>
                                    <?php foreach ($entry['changes'] as [$field, $old, $new]): ?><tr><td><?= e($field) ?></td><td><?= e($old) ?></td><td><?= e($new) ?></td></tr><?php endforeach; ?>
                                </tbody></table>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </section>
        <?php endif; ?>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/finance.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/finance.js')) ?>"></script>
