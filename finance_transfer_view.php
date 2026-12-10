<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
finance_require('view');
$connection = db();

// One Deposit or Withdrawal: its details, and Cancel (Treasurer, with a reason). A cancelled transfer stays on record and
// no longer moves money. It cannot be cancelled in a closed month, nor when the account it put money into has since paid
// that money out (the account would go below zero). Migration 20261209_finance_bank_accounts.
if (!finance_ready($connection) || !finance_bank_ready($connection)) { flash('finance_error', 'Deposits and withdrawals need the Cash in Bank database update first.'); redirect('finance_cashbook.php'); }
$id = filter_var($_GET['id'] ?? $_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$find = static function (bool $lock = false) use ($connection, $id): ?array {
    $statement = $connection->prepare('SELECT t.*, cu.name AS created_by_name, xu.name AS cancelled_by_name FROM finance_transfers t LEFT JOIN users cu ON cu.id = t.created_by LEFT JOIN users xu ON xu.id = t.cancelled_by WHERE t.id = :id' . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
};
$transfer = $find();
if ($transfer === null) { http_response_code(404); exit('Transfer not found.'); }
$accounts = finance_accounts();
$deposit = $transfer['kind'] === 'deposit';
$from = $deposit ? 'cash' : 'bank';
$to = $deposit ? 'bank' : 'cash';
$errors = [];
$reason = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    finance_require('cancel');
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('finance_error', 'Your session expired. Please try again.'); redirect('finance_transfer_view.php?id=' . $id); }
    $reason = residents_collapse((string) ($_POST['reason'] ?? ''));
    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) $errors['reason'] = 'Give the reason for cancelling (5 to 255 characters).';
    else {
        try {
            finance_cash_lock($connection);
            $connection->beginTransaction();
            $locked = $find(true);
            if ($locked === null || $locked['status'] !== 'posted') throw new RuntimeException($transfer['reference_no'] . ' is already cancelled.');
            if (($closed = finance_closed_error($connection, (string) $locked['transfer_date'], 'cancelled')) !== null) throw new RuntimeException($locked['reference_no'] . ' was not cancelled. ' . $closed);
            // The account that received the money must not go below zero without it.
            $before = finance_lowest_balance($connection, 0, null, $to);
            $after = finance_lowest_balance($connection, 0, null, $to, $id);
            if ($after['cents'] < 0 && $after['cents'] < $before['cents']) throw new RuntimeException($locked['reference_no'] . ' was not cancelled: without its ' . finance_peso($locked['amount']) . ', ' . $accounts[$to] . ' would drop to ' . finance_peso(finance_from_cents($after['cents'])) . ' on ' . finance_format_date($after['date']) . ', because that money was already used. Cancel or correct the later records first.');
            $connection->prepare("UPDATE finance_transfers SET status = 'cancelled', cancelled_by = :user, cancelled_at = NOW(), cancel_reason = :reason WHERE id = :id")->execute(['user' => current_user()['id'], 'reason' => $reason, 'id' => $id]);
            residents_audit($connection, 'finance_transfer', $id, 'finance_transfer_cancelled', ['reference' => $locked['reference_no'], 'name' => $locked['reference_no'], 'reason' => $reason, 'changes' => ['status' => ['old' => 'posted', 'new' => 'cancelled']]]);
            $connection->commit();
            flash('finance_success', $locked['reference_no'] . ' was cancelled. It stays on record and no longer moves money between the accounts.');
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            flash('finance_error', 'The transfer could not be cancelled. No changes were made.');
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            flash('finance_error', $exception->getMessage());
        } finally {
            finance_cash_unlock($connection);
        }
        redirect('finance_transfer_view.php?id=' . $id);
    }
}

$closed_through = finance_closed_through($connection);
$is_closed = $closed_through !== null && (string) $transfer['transfer_date'] <= $closed_through;
$page_title = $transfer['reference_no']; $active_page = 'finance';
$page_styles = ['assets/css/finance.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<?php if ($success = flash('finance_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($failure = flash('finance_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
<article class="dashboard-panel resident-detail">
    <div class="page-heading">
        <div>
            <a class="announcement-back" href="finance_cashbook.php?account=<?= e($to) ?>"><span aria-hidden="true">&larr;</span> Back to Cashbook</a>
            <span class="eyebrow"><?= e($transfer['reference_no']) ?> · <?= $deposit ? 'Deposit' : 'Withdrawal' ?></span>
            <h1><?= e($accounts[$from]) ?> to <?= e($accounts[$to]) ?></h1>
            <p><?= finance_status_badge($transfer['status']) ?> <span class="fin-amount-big<?= $transfer['status'] === 'cancelled' ? ' fin-void' : '' ?>"><?= e(finance_peso($transfer['amount'])) ?></span></p>
        </div>
    </div>
    <?php if ($transfer['status'] === 'cancelled'): ?><p class="dashboard-status warning" role="status">Cancelled on <?= e(finance_format_datetime($transfer['cancelled_at'])) ?><?= $transfer['cancelled_by_name'] ? ' by ' . e($transfer['cancelled_by_name']) : '' ?>: <?= e((string) $transfer['cancel_reason']) ?>. It no longer moves money between the accounts.</p><?php endif; ?>
    <div class="resident-detail-grid">
        <section class="resident-detail-section">
            <h2>Transfer</h2>
            <dl class="activity-detail-list">
                <div><dt>Reference no.</dt><dd><?= e($transfer['reference_no']) ?></dd></div>
                <div><dt>Type</dt><dd><?= e(finance_transfer_kinds()[$transfer['kind']] ?? '') ?></dd></div>
                <div><dt>Date</dt><dd><?= e(finance_format_date($transfer['transfer_date'])) ?></dd></div>
                <div><dt>Amount</dt><dd><?= e(finance_peso($transfer['amount'])) ?></dd></div>
                <div><dt>From</dt><dd><?= e($accounts[$from]) ?></dd></div>
                <div><dt>To</dt><dd><?= e($accounts[$to]) ?></dd></div>
                <div><dt>Deposit slip / check no.</dt><dd><?= $transfer['bank_reference'] ? e($transfer['bank_reference']) : '<span class="activity-detail-muted">Not recorded</span>' ?></dd></div>
                <div><dt>Remarks</dt><dd><?= $transfer['remarks'] ? e($transfer['remarks']) : '<span class="activity-detail-muted">None</span>' ?></dd></div>
                <div><dt>Recorded</dt><dd><?= e(finance_format_datetime($transfer['created_at'])) ?><?= $transfer['created_by_name'] ? ' · ' . e($transfer['created_by_name']) : '' ?></dd></div>
            </dl>
        </section>
        <?php if ($transfer['status'] === 'posted' && finance_can('cancel')): ?>
            <section class="resident-detail-section" id="cancel">
                <h2>Cancel Transfer</h2>
                <?php if ($is_closed): ?>
                    <p class="fin-hint"><?= e(finance_month_label((string) $transfer['transfer_date'])) ?> is closed, so this transfer cannot be cancelled. Ask the System Administrator to reopen the month on the <a class="activity-detail-link" href="finance_closing.php">Month Closing</a> page first.</p>
                <?php else: ?>
                    <p class="fin-hint">Records are never deleted. A cancelled transfer stays on record and no longer moves money between the accounts.</p>
                    <form method="post" action="finance_transfer_view.php?id=<?= e((string) $transfer['id']) ?>">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $transfer['id']) ?>">
                        <label class="form-label" for="cancel_reason">Reason <span class="resident-required" aria-hidden="true">*</span></label>
                        <textarea class="form-control<?= isset($errors['reason']) ? ' is-invalid' : '' ?>" id="cancel_reason" name="reason" rows="2" maxlength="255" required><?= e($reason) ?></textarea><?php if (isset($errors['reason'])): ?><div class="invalid-feedback d-block"><?= e($errors['reason']) ?></div><?php endif; ?>
                        <button class="btn btn-outline-danger fin-section-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Cancel this transfer?" data-dialog-message="This cannot be undone. The record stays with the status Cancelled." data-dialog-confirm="Cancel Transfer" data-dialog-dismiss="Keep" data-dialog-danger="true">Cancel Transfer</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</article>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/finance.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/finance.js')) ?>"></script>
