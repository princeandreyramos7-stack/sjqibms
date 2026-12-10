<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
finance_require('view');
$connection = db();
$ready = finance_ready($connection) && finance_closing_ready($connection);

// Month Closing (migration 20261209_finance_month_closing). The Treasurer closes each month after checking the cash, in
// order (the oldest open month first) and only after the month has ended. A closed month is frozen: nothing dated in it
// can be added, released, cancelled or backdated, and the beginning balance cannot change, so the printed Cashbook and
// reports keep matching the system. The figures at closing are kept. The Treasurer can ask to reopen the latest closed
// month with a reason; only the System Administrator reopens it (with a reason) or declines the request. Rows are never
// deleted: a reopened month keeps its row (marked reopened) and a new row is added when it is closed again. Every step is
// recorded in the audit log (entity finance_period, id = YYYYMM) and the other side gets a bell notification.
$errors = [];
$form_error = null;
$reopen_reason = '';
$request_reason = '';
$period_id = static fn (string $month): int => (int) date('Ym', strtotime($month));

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    finance_require(in_array($action, ['reopen', 'decline_reopen'], true) ? 'reopen_month' : 'close_month');
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('finance_error', 'Your session expired. Please try again.'); redirect('finance_closing.php'); }
    $reason = residents_collapse((string) ($_POST['reason'] ?? ''));
    $user = (int) current_user()['id'];
    $locked = false;
    try {
        if ($action === 'close') {
            // Closing waits for any release or cancellation being saved (they check the month too).
            finance_cash_lock($connection);
            $locked = true;
        }
        $connection->beginTransaction();
        $latest = $connection->query('SELECT * FROM finance_period_closes WHERE reopened_at IS NULL ORDER BY period_month DESC LIMIT 1 FOR UPDATE')->fetch() ?: null;
        if ($action === 'close') {
            $month = finance_next_close_month($connection);
            if ($month === null) throw new RuntimeException('There is nothing to close yet: no beginning balance or transaction is recorded.');
            if ((string) ($_POST['month'] ?? '') !== $month) throw new RuntimeException('The page was out of date. Check the month again before closing it.');
            if (date('Y-m-t', strtotime($month)) >= date('Y-m-d')) throw new RuntimeException(finance_month_label($month) . ' has not ended yet. It can be closed from ' . finance_format_date(date('Y-m-d', strtotime($month . ' +1 month'))) . '.');
            if (mb_strlen($reason) > 500) throw new RuntimeException('Remarks must not exceed 500 characters. ' . finance_month_label($month) . ' was not closed.');
            $figures = finance_month_figures($connection, $month);
            $connection->prepare('INSERT INTO finance_period_closes (period_month, beginning_balance, total_collections, total_disbursements, ending_balance, ending_cash, ending_bank, remarks, closed_by) VALUES (:month, :beginning, :collections, :disbursements, :ending, :ending_cash, :ending_bank, :remarks, :user)')
                ->execute(['month' => $month, 'beginning' => $figures['beginning'], 'collections' => $figures['collections'], 'disbursements' => $figures['disbursements'], 'ending' => $figures['ending'], 'ending_cash' => $figures['ending_cash'], 'ending_bank' => $figures['ending_bank'], 'remarks' => $reason !== '' ? $reason : null, 'user' => $user]);
            residents_audit($connection, 'finance_period', $period_id($month), 'finance_period_closed', ['name' => finance_month_label($month), 'beginning' => $figures['beginning'], 'collections' => $figures['collections'], 'disbursements' => $figures['disbursements'], 'ending' => $figures['ending'], 'ending_cash' => $figures['ending_cash'], 'ending_bank' => $figures['ending_bank']] + ($reason !== '' ? ['remarks' => $reason] : []));
            finance_budget_notify($connection, $period_id($month), 'finance_period_closed', finance_month_label($month) . ' closed', current_user()['name'] . ' closed ' . finance_month_label($month) . ' with an ending balance of ' . finance_peso($figures['ending']) . ' (collections ' . finance_peso($figures['collections']) . ', disbursements ' . finance_peso($figures['disbursements']) . '). Nothing dated in it can change unless you reopen it.' . ($reason !== '' ? ' Remarks: ' . $reason : ''), 'super_admin', 'finance_period');
            $message = finance_month_label($month) . ' was closed with an ending balance of ' . finance_peso($figures['ending']) . '. Nothing dated in it can be added, released or cancelled unless the System Administrator reopens it.';
        } else {
            if ($latest === null) throw new RuntimeException('No month is closed.');
            $month = (string) $latest['period_month'];
            $label = finance_month_label($month);
            $open = finance_period_reopen_state($connection, $period_id($month))['request'];
            if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
                if ($action === 'reopen') $errors['reason'] = 'Give the reason for reopening (5 to 255 characters), for example a collection that was not recorded.';
                if ($action === 'request_reopen') $errors['request_reason'] = 'Give the reason (5 to 255 characters), for example an OR of ' . $label . ' that was not recorded.';
                throw new DomainException($action === 'decline_reopen' ? 'The request was not declined. Please give a reason (5 to 255 characters).' : 'Please give a reason.');
            }
            if ($action === 'reopen') {
                $connection->prepare('UPDATE finance_period_closes SET reopened_at = NOW(), reopened_by = :user, reopen_reason = :reason WHERE id = :id')->execute(['user' => $user, 'reason' => $reason, 'id' => $latest['id']]);
                residents_audit($connection, 'finance_period', $period_id($month), 'finance_period_reopened', ['name' => $label, 'reason' => $reason]);
                finance_budget_notify($connection, $period_id($month), 'finance_period_reopened', $label . ' reopened: you can correct it', current_user()['name'] . ' reopened ' . $label . '. Reason: ' . $reason . ' Close it again once the corrections are recorded.', 'treasurer', 'finance_period');
                $message = $label . ' was reopened. The Treasurer can correct it and close it again.';
            } elseif ($action === 'request_reopen') {
                if ($open !== null) throw new RuntimeException('A request to reopen ' . $label . ' (sent ' . finance_format_datetime($open['at']) . ') is already waiting for the System Administrator.');
                residents_audit($connection, 'finance_period', $period_id($month), 'finance_period_reopen_requested', ['name' => $label, 'reason' => $reason]);
                finance_budget_notify($connection, $period_id($month), 'finance_period_reopen_requested', $label . ': reopen requested', current_user()['name'] . ' asks you to reopen ' . $label . ' so it can be corrected. Reason: ' . $reason, 'super_admin', 'finance_period');
                $message = 'Your request to reopen ' . $label . ' was sent to the System Administrator. You will be notified when it is reopened or declined.';
            } elseif ($action === 'decline_reopen') {
                if ($open === null) throw new RuntimeException('There is no request to reopen ' . $label . '.');
                residents_audit($connection, 'finance_period', $period_id($month), 'finance_period_reopen_declined', ['name' => $label, 'reason' => $reason, 'request' => $open['reason']]);
                finance_budget_notify($connection, $period_id($month), 'finance_period_reopen_declined', $label . ': reopen request declined', current_user()['name'] . ' kept ' . $label . ' closed. Reason: ' . $reason, 'treasurer', 'finance_period');
                $message = 'The request was declined. ' . $label . ' stays closed, and the Treasurer was notified with your reason.';
            } else {
                throw new RuntimeException('This action is not available.');
            }
        }
        $connection->commit();
        flash('finance_success', $message);
        redirect('finance_closing.php');
    } catch (DomainException $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        if ($action === 'decline_reopen') { flash('finance_error', $exception->getMessage()); redirect('finance_closing.php'); }
        if ($action === 'reopen') $reopen_reason = $reason; else $request_reason = $reason;
        $form_error = 'Please correct the highlighted field.';
    } catch (PDOException) {
        if ($connection->inTransaction()) $connection->rollBack();
        $form_error = 'The month could not be updated. No changes were made.';
    } catch (RuntimeException $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        flash('finance_error', $exception->getMessage());
        redirect('finance_closing.php');
    } finally {
        if ($locked) finance_cash_unlock($connection);
    }
}

$closed_through = $ready ? finance_closed_through($connection) : null;
$next = $ready ? finance_next_close_month($connection) : null;
$next_figures = $next !== null ? finance_month_figures($connection, $next) : null;
$next_ended = $next !== null && date('Y-m-t', strtotime($next)) < date('Y-m-d');
$latest = $ready ? ($connection->query('SELECT period_month FROM finance_period_closes WHERE reopened_at IS NULL ORDER BY period_month DESC LIMIT 1')->fetchColumn() ?: null) : null;
$latest_label = $latest !== null ? finance_month_label((string) $latest) : '';
$reopen_state = $latest !== null ? finance_period_reopen_state($connection, $period_id((string) $latest)) : ['request' => null, 'declined' => null];
$open_request = $reopen_state['request'];
// The System Administrator's reason starts from the Treasurer's request.
if ($open_request !== null && $reopen_reason === '' && $_SERVER['REQUEST_METHOD'] !== 'POST') $reopen_reason = $open_request['reason'];
$closes = $ready ? $connection->query('SELECT p.*, cu.name AS closed_by_name, ru.name AS reopened_by_name FROM finance_period_closes p LEFT JOIN users cu ON cu.id = p.closed_by LEFT JOIN users ru ON ru.id = p.reopened_by ORDER BY p.period_month DESC, p.id DESC LIMIT 60')->fetchAll() : [];
$can_close = finance_can('close_month');
$bank = $ready && finance_bank_ready($connection);
$can_reopen = finance_can('reopen_month');
$page_title = 'Month Closing'; $active_page = 'finance';
$page_styles = ['assets/css/finance.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading">
        <div><h1>Financial Management</h1><p>Close each month after checking the cash, so its Cashbook and reports can no longer change.</p></div>
    </div>
    <?= finance_nav('closing') ?>
    <?php if ($success = flash('finance_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('finance_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">Month Closing needs its database table first (migration 20261209_finance_month_closing.sql). No records have been changed.</div>
    <?php else: ?>
        <section class="dashboard-panel resident-form-panel">
            <div class="fin-budget-status is-<?= $closed_through !== null ? 'locked' : 'draft' ?>" role="status">
                <div class="fin-budget-status-head">
                    <span class="resident-status resident-status-<?= $closed_through !== null ? 'active' : 'pending' ?>"><?= $closed_through !== null ? 'Closed' : 'None closed' ?></span>
                    <strong><?= $closed_through !== null ? 'Closed through ' . e($latest_label) : 'No month is closed yet' ?></strong>
                </div>
                <p><?= $closed_through !== null ? 'Nothing dated on or before ' . e(finance_format_date($closed_through)) . ' can be added, released, cancelled or backdated, and the beginning balance cannot change.' : 'Every month can still change. Close each month once its cash has been checked.' ?></p>
                <?php if ($open_request !== null): ?><p class="fin-budget-status-reason"><strong>Reopen requested</strong> by <?= e($open_request['by']) ?> on <?= e(finance_format_datetime($open_request['at'])) ?>. Reason: <?= e($open_request['reason']) ?><?= $can_reopen ? '' : ' Waiting for the System Administrator.' ?></p><?php endif; ?>
                <?php if ($reopen_state['declined'] !== null): ?><p class="fin-budget-status-reason"><strong>Reopen request declined</strong> by <?= e($reopen_state['declined']['by']) ?> on <?= e(finance_format_datetime($reopen_state['declined']['at'])) ?>. Reason: <?= e($reopen_state['declined']['reason']) ?></p><?php endif; ?>
            </div>

            <?php if ($next_figures !== null): ?>
                <h2 class="fin-section-title">Next month to close: <?= e(finance_month_label($next)) ?></h2>
                <dl class="activity-detail-list fin-opening">
                    <div><dt>Beginning balance</dt><dd><?= e(finance_peso($next_figures['beginning'])) ?></dd></div>
                    <div><dt>Collections</dt><dd><?= e(finance_peso($next_figures['collections'])) ?></dd></div>
                    <div><dt>Disbursements</dt><dd><?= e(finance_peso($next_figures['disbursements'])) ?></dd></div>
                    <div><dt>Ending balance</dt><dd class="fin-amount-big<?= finance_cents($next_figures['ending']) < 0 ? ' fin-over' : '' ?>"><?= e(finance_peso($next_figures['ending'])) ?></dd></div>
                    <?php if ($bank): ?><div><dt>Cash on Hand · Cash in Bank</dt><dd><?= e(finance_peso($next_figures['ending_cash'])) ?> · <?= e(finance_peso($next_figures['ending_bank'])) ?></dd></div><?php endif; ?>
                </dl>
                <p class="fin-hint"><?= e((string) $next_figures['entries']) ?> Cashbook entr<?= $next_figures['entries'] === 1 ? 'y' : 'ies' ?>. <a class="activity-detail-link" href="finance_cashbook.php?from=<?= e($next_figures['from']) ?>&amp;to=<?= e($next_figures['to']) ?>">Check them in the Cashbook</a> against the cash count before closing.<?= $next_figures['unreleased'] > 0 ? ' ' . e((string) $next_figures['unreleased']) . ' disbursement' . ($next_figures['unreleased'] === 1 ? ' dated in this month is' : 's dated in this month are') . ' not yet released; they can still be released in a later open month.' : '' ?></p>
                <?php if ($can_close): ?>
                    <?php if (!$next_ended): ?>
                        <p class="fin-hint"><?= e(finance_month_label($next)) ?> has not ended yet. It can be closed from <?= e(finance_format_date(date('Y-m-d', strtotime($next . ' +1 month')))) ?>.</p>
                    <?php else: ?>
                        <form method="post" action="finance_closing.php">
                            <?= csrf_field() ?><input type="hidden" name="action" value="close"><input type="hidden" name="month" value="<?= e($next) ?>"><input type="hidden" name="reason" value="">
                            <button class="btn btn-primary fin-section-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Close <?= e(finance_month_label($next)) ?>?" data-dialog-message="Ending balance: <?= e(finance_peso($next_figures['ending'])) ?><?= $bank ? ' (Cash on Hand ' . e(finance_peso($next_figures['ending_cash'])) . ', Cash in Bank ' . e(finance_peso($next_figures['ending_bank'])) . ')' : '' ?>. Nothing dated in <?= e(finance_month_label($next)) ?> can be added, released or cancelled afterwards; only the System Administrator can reopen it. The System Administrator will be notified." data-dialog-reason="Remarks (for example, per cash count)" data-dialog-reason-optional="true" data-dialog-confirm="Close Month" data-dialog-dismiss="Cancel">Close <?= e(finance_month_label($next)) ?></button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            <?php else: ?>
                <div class="dashboard-empty-state">There is nothing to close yet: no beginning balance or transaction is recorded.</div>
            <?php endif; ?>
        </section>

        <?php if ($latest !== null && $can_close): ?>
            <section class="dashboard-panel resident-form-panel fin-budget-lock" id="request-reopen">
                <h2 class="fin-section-title">Request to Reopen <?= e($latest_label) ?></h2>
                <?php if ($open_request !== null): ?>
                    <p class="fin-hint">Your request was sent on <?= e(finance_format_datetime($open_request['at'])) ?> and is waiting for the System Administrator. You will get a notification when the month is reopened or the request is declined.</p>
                <?php else: ?>
                    <p class="fin-hint">Only the latest closed month can be reopened. The System Administrator gets a notification with your reason.</p>
                    <form method="post" action="finance_closing.php">
                        <?= csrf_field() ?><input type="hidden" name="action" value="request_reopen">
                        <label class="form-label" for="request_reason">Reason <span class="resident-required" aria-hidden="true">*</span></label>
                        <textarea class="form-control<?= isset($errors['request_reason']) ? ' is-invalid' : '' ?>" id="request_reason" name="reason" rows="2" minlength="5" maxlength="255" required placeholder="e.g. OR-2026-0412 of this month was not recorded"><?= e($request_reason) ?></textarea>
                        <?php if (isset($errors['request_reason'])): ?><div class="invalid-feedback d-block"><?= e($errors['request_reason']) ?></div><?php endif; ?>
                        <button class="btn btn-primary fin-section-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Ask to reopen <?= e($latest_label) ?>?" data-dialog-message="The System Administrator will be notified with your reason." data-dialog-confirm="Send Request" data-dialog-dismiss="Cancel">Request Reopen</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($latest !== null && $can_reopen): ?>
            <section class="dashboard-panel resident-form-panel fin-budget-lock" id="reopen">
                <h2 class="fin-section-title">Reopen <?= e($latest_label) ?></h2>
                <?php if ($open_request !== null): ?>
                    <div class="dashboard-status warning fin-budget-warning" role="status"><p><strong>The Treasurer asked to reopen this month</strong> (<?= e($open_request['by']) ?>, <?= e(finance_format_datetime($open_request['at'])) ?>). Reason: <?= e($open_request['reason']) ?></p>
                        <form method="post" action="finance_closing.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="action" value="decline_reopen"><input type="hidden" name="reason" value=""><button class="btn btn-sm btn-outline-secondary" type="submit" data-form-confirm="custom" data-dialog-heading="Decline the reopen request?" data-dialog-message="<?= e($latest_label) ?> stays closed. The Treasurer will be notified with your reason." data-dialog-reason="Reason for declining" data-dialog-confirm="Decline Request" data-dialog-dismiss="Cancel">Decline Request</button></form>
                    </div>
                <?php endif; ?>
                <p class="fin-hint">Only the latest closed month can be reopened. Its figures at closing stay on record below.</p>
                <form method="post" action="finance_closing.php">
                    <?= csrf_field() ?><input type="hidden" name="action" value="reopen">
                    <label class="form-label" for="reopen_reason">Reason for reopening <span class="resident-required" aria-hidden="true">*</span></label>
                    <textarea class="form-control<?= isset($errors['reason']) ? ' is-invalid' : '' ?>" id="reopen_reason" name="reason" rows="2" minlength="5" maxlength="255" required placeholder="e.g. A collection of this month was not recorded"><?= e($reopen_reason) ?></textarea>
                    <?php if (isset($errors['reason'])): ?><div class="invalid-feedback d-block"><?= e($errors['reason']) ?></div><?php endif; ?>
                    <button class="btn btn-outline-danger fin-section-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Reopen <?= e($latest_label) ?>?" data-dialog-message="The Treasurer can then add, release or cancel records dated in <?= e($latest_label) ?>, which changes its balances and every later month. Your reason is recorded in the audit log and the Treasurer is notified." data-dialog-confirm="Reopen" data-dialog-dismiss="Keep Closed" data-dialog-danger="true">Reopen</button>
                </form>
            </section>
        <?php endif; ?>

        <section class="dashboard-panel resident-list-panel">
            <h2 class="fin-section-title">Closed months</h2>
            <?php if ($closes === []): ?>
                <div class="dashboard-empty-state">No month has been closed yet.</div>
            <?php else: ?>
                <div class="resident-table-wrap">
                    <table class="resident-table fin-table">
                        <thead><tr><th scope="col">Month</th><th scope="col" class="fin-num">Beginning</th><th scope="col" class="fin-num">Collections</th><th scope="col" class="fin-num">Disbursements</th><th scope="col" class="fin-num">Ending</th><th scope="col">Closed</th><th scope="col">Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($closes as $close): ?>
                                <tr>
                                    <td class="resident-name fin-nowrap"><?= e(finance_month_label((string) $close['period_month'])) ?></td>
                                    <td class="fin-num"><?= e(finance_peso($close['beginning_balance'])) ?></td>
                                    <td class="fin-num"><?= e(finance_peso($close['total_collections'])) ?></td>
                                    <td class="fin-num"><?= e(finance_peso($close['total_disbursements'])) ?></td>
                                    <td class="fin-num"><?= e(finance_peso($close['ending_balance'])) ?><?php if ($bank): ?><span class="fin-sub">Cash <?= e(finance_peso($close['ending_cash'])) ?> · Bank <?= e(finance_peso($close['ending_bank'])) ?></span><?php endif; ?></td>
                                    <td><?= e(finance_format_datetime($close['closed_at'])) ?><span class="fin-sub"><?= e($close['closed_by_name'] ?: 'Unavailable account') ?><?= $close['remarks'] ? ' · ' . e($close['remarks']) : '' ?></span></td>
                                    <td><?php if ($close['reopened_at'] === null): ?><span class="resident-status resident-status-active">Closed</span><?php else: ?><span class="resident-status resident-status-inactive">Reopened</span><span class="fin-sub"><?= e(finance_format_datetime($close['reopened_at'])) ?> · <?= e($close['reopened_by_name'] ?: 'Unavailable account') ?>: <?= e((string) $close['reopen_reason']) ?></span><?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <ul class="resident-cards">
                    <?php foreach ($closes as $close): ?>
                        <li class="resident-card">
                            <div class="resident-card-top"><strong><?= e(finance_month_label((string) $close['period_month'])) ?></strong><?= $close['reopened_at'] === null ? '<span class="resident-status resident-status-active">Closed</span>' : '<span class="resident-status resident-status-inactive">Reopened</span>' ?></div>
                            <p>Ending <?= e(finance_peso($close['ending_balance'])) ?><?= $bank ? ' (Cash ' . e(finance_peso($close['ending_cash'])) . ' · Bank ' . e(finance_peso($close['ending_bank'])) . ')' : '' ?> · In <?= e(finance_peso($close['total_collections'])) ?> · Out <?= e(finance_peso($close['total_disbursements'])) ?></p>
                            <p>Closed <?= e(finance_format_datetime($close['closed_at'])) ?> · <?= e($close['closed_by_name'] ?: 'Unavailable account') ?><?= $close['remarks'] ? ' · ' . e($close['remarks']) : '' ?></p>
                            <?php if ($close['reopened_at'] !== null): ?><p>Reopened <?= e(finance_format_datetime($close['reopened_at'])) ?> · <?= e($close['reopened_by_name'] ?: 'Unavailable account') ?>: <?= e((string) $close['reopen_reason']) ?></p><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/finance.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/finance.js')) ?>"></script>
