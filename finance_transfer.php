<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
finance_require('create');
$connection = db();

// Record a Deposit (Cash on Hand to Cash in Bank) or a Withdrawal (Cash in Bank to Cash on Hand). Treasurer only. The
// total fund does not change; only the two accounts do. The source account must hold the amount on the transfer date and
// every day after it, and the date cannot be in a closed month. A transfer is never edited or deleted: a wrong one is
// cancelled with a reason (finance_transfer_view.php). Migration 20261209_finance_bank_accounts.
if (!finance_ready($connection) || !finance_bank_ready($connection)) { flash('finance_error', 'Deposits and withdrawals need the Cash in Bank database update first (migration 20261209_finance_bank_accounts.sql).'); redirect('finance_cashbook.php'); }
$kinds = finance_transfer_kinds();
$accounts = finance_accounts();
$kind = (string) ($_POST['kind'] ?? $_GET['kind'] ?? 'deposit');
if (!array_key_exists($kind, $kinds)) $kind = 'deposit';
$values = ['kind' => $kind, 'transfer_date' => date('Y-m-d'), 'amount' => '', 'bank_reference' => '', 'remarks' => ''];
$errors = [];
$form_error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $values = [
        'kind' => $kind,
        'transfer_date' => trim((string) ($_POST['transfer_date'] ?? '')),
        'amount' => trim((string) ($_POST['amount'] ?? '')),
        'bank_reference' => strtoupper(residents_collapse((string) ($_POST['bank_reference'] ?? ''))),
        'remarks' => residents_collapse((string) ($_POST['remarks'] ?? '')),
    ];
    $date = finance_valid_date($values['transfer_date']);
    if ($date === null) $errors['transfer_date'] = 'Enter a valid date.';
    elseif ($date > new DateTimeImmutable('today')) $errors['transfer_date'] = 'The date cannot be in the future.';
    elseif (($earliest = finance_earliest_date($connection)) !== null && $values['transfer_date'] < $earliest) $errors['transfer_date'] = 'The date cannot be before the beginning balance date (' . finance_format_date($earliest) . ').';
    elseif (($closed = finance_closed_error($connection, $values['transfer_date'], 'added')) !== null) $errors['transfer_date'] = $closed;
    $amount = finance_parse_amount($values['amount']);
    if ($amount === null) $errors['amount'] = 'Enter an amount greater than zero, with up to two decimals (e.g. 50000.00).';
    else $values['amount'] = $amount;
    if ($values['bank_reference'] !== '' && !preg_match('/^[A-Z0-9\-\/ ]{3,60}$/', $values['bank_reference'])) $errors['bank_reference'] = 'Enter the deposit slip or check number (letters, numbers, dashes), or leave it blank.';
    if (mb_strlen($values['remarks']) > 255) $errors['remarks'] = 'Keep the remarks to 255 characters.';
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';

    if ($errors === [] && $form_error === null) {
        $source = $kind === 'deposit' ? 'cash' : 'bank';
        try {
            finance_cash_lock($connection);
            $connection->beginTransaction();
            // The source account must hold the money now, and on the transfer date and every day after it.
            $have = finance_account_balances($connection)[$source];
            if (finance_cents($amount) > $have) { $errors['amount'] = $accounts[$source] . ' has only ' . finance_peso(finance_from_cents($have)) . ', so ' . finance_peso($amount) . ' cannot be ' . ($kind === 'deposit' ? 'deposited' : 'withdrawn') . '.'; throw new DomainException('invalid'); }
            $before = finance_lowest_balance($connection, 0, null, $source);
            $after = finance_lowest_balance($connection, 0, [$values['transfer_date'], -finance_cents($amount)], $source);
            if ($after['cents'] < 0 && $after['cents'] < $before['cents']) { $errors['transfer_date'] = 'On ' . finance_format_date($values['transfer_date']) . ', ' . $accounts[$source] . ' would drop to ' . finance_peso(finance_from_cents($after['cents'])) . ' on ' . finance_format_date($after['date']) . ': the money was not there yet. Use a later date.'; throw new DomainException('invalid'); }
            $year = (int) substr($values['transfer_date'], 0, 4);
            $sequence = $connection->prepare('SELECT COALESCE(MAX(ref_seq), 0) FROM finance_transfers WHERE kind = :kind AND ref_year = :year FOR UPDATE');
            $sequence->execute(['kind' => $kind, 'year' => $year]);
            $seq = (int) $sequence->fetchColumn() + 1;
            $reference = sprintf('%s-%d-%04d', $kind === 'deposit' ? 'DEP' : 'WDL', $year, $seq);
            $connection->prepare('INSERT INTO finance_transfers (reference_no, kind, ref_year, ref_seq, transfer_date, amount, bank_reference, remarks, created_by) VALUES (:reference, :kind, :year, :seq, :date, :amount, :bank_reference, :remarks, :user)')
                ->execute(['reference' => $reference, 'kind' => $kind, 'year' => $year, 'seq' => $seq, 'date' => $values['transfer_date'], 'amount' => $amount, 'bank_reference' => $values['bank_reference'] !== '' ? $values['bank_reference'] : null, 'remarks' => $values['remarks'] !== '' ? $values['remarks'] : null, 'user' => current_user()['id']]);
            $id = (int) $connection->lastInsertId();
            residents_audit($connection, 'finance_transfer', $id, 'finance_transfer_recorded', ['reference' => $reference, 'name' => $reference, 'kind' => $kind, 'amount' => $amount, 'date' => $values['transfer_date']] + ($values['bank_reference'] !== '' ? ['bank_reference' => $values['bank_reference']] : []) + ($values['remarks'] !== '' ? ['remarks' => $values['remarks']] : []));
            // Money taken out of the bank is reported to the System Administrator.
            if ($kind === 'withdrawal') finance_budget_notify($connection, $id, 'finance_transfer_withdrawal', 'Bank withdrawal: ' . $reference, current_user()['name'] . ' recorded a withdrawal of ' . finance_peso($amount) . ' from Cash in Bank to Cash on Hand on ' . finance_format_date($values['transfer_date']) . ($values['bank_reference'] !== '' ? ' (ref. ' . $values['bank_reference'] . ')' : '') . '.', 'super_admin', 'finance_transfer');
            $connection->commit();
            finance_cash_unlock($connection);
            flash('finance_success', $reference . ': ' . finance_peso($amount) . ' was moved from ' . $accounts[$source] . ' to ' . $accounts[$source === 'cash' ? 'bank' : 'cash'] . '.');
            redirect('finance_transfer_view.php?id=' . $id);
        } catch (DomainException) {
            if ($connection->inTransaction()) $connection->rollBack();
            finance_cash_unlock($connection);
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            finance_cash_unlock($connection);
            $form_error = 'The transfer could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            finance_cash_unlock($connection);
            $form_error = $exception->getMessage();
        }
    }
}

$balances = finance_account_balances($connection);
$closed_through = finance_closed_through($connection);
$earliest = finance_earliest_date($connection);
$min_date = $closed_through !== null ? date('Y-m-d', strtotime($closed_through . ' +1 day')) : $earliest;
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$cancel = 'finance_cashbook.php';
$page_title = 'Deposit or Withdrawal'; $active_page = 'finance';
$page_styles = ['assets/css/finance.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="<?= e($cancel) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1>Record Deposit or Withdrawal</h1><p>Moves money between Cash on Hand and Cash in Bank. The total fund balance does not change. The reference number (DEP-YYYY-#### or WDL-YYYY-####) is assigned on save.</p></div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <p class="fin-cash-note"><strong>Cash on Hand: <?= e(finance_peso(finance_from_cents($balances['cash']))) ?> · Cash in Bank: <?= e(finance_peso(finance_from_cents($balances['bank']))) ?></strong> <span>Current balances, before this transfer.</span></p>
    <form method="post">
        <?= csrf_field() ?>
        <fieldset class="resident-section">
            <legend>Transfer</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="kind">Type <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select" id="kind" name="kind" required data-summary-label="Type"><?php foreach ($kinds as $kind_value => $kind_label): ?><option value="<?= e($kind_value) ?>" <?= $values['kind'] === $kind_value ? 'selected' : '' ?>><?= e($kind_label) ?></option><?php endforeach; ?></select></div>
                <div><label class="form-label" for="transfer_date">Date <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('transfer_date') ?>" type="date" id="transfer_date" name="transfer_date" value="<?= e($values['transfer_date']) ?>" max="<?= e(date('Y-m-d')) ?>"<?= $min_date !== null ? ' min="' . e($min_date) . '"' : '' ?> required data-summary-label="Date"><?php if ($closed_through !== null): ?><div class="form-text">Months up to <?= e(finance_format_date($closed_through)) ?> are closed.</div><?php endif; ?><?= $field_error('transfer_date') ?></div>
                <div><label class="form-label" for="amount">Amount (₱) <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control fin-amount-input<?= $field_class('amount') ?>" id="amount" name="amount" inputmode="decimal" data-fin-amount maxlength="17" value="<?= e($values['amount']) ?>" required placeholder="0.00" autocomplete="off" data-summary-label="Amount"><?= $field_error('amount') ?></div>
                <div><label class="form-label" for="bank_reference">Deposit slip or check no. <span class="activity-detail-muted">(optional)</span></label><input class="form-control<?= $field_class('bank_reference') ?>" id="bank_reference" name="bank_reference" maxlength="60" value="<?= e($values['bank_reference']) ?>" autocomplete="off" data-summary-label="Reference"><div class="form-text">The deposit slip number for a deposit, or the check number used to withdraw.</div><?= $field_error('bank_reference') ?></div>
                <div class="resident-grid-full"><label class="form-label" for="remarks">Remarks</label><input class="form-control<?= $field_class('remarks') ?>" id="remarks" name="remarks" maxlength="255" value="<?= e($values['remarks']) ?>" placeholder="e.g. Collections of Dec 1 to 5 deposited"><?= $field_error('remarks') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="Record this transfer?" data-dialog-message="It cannot be edited afterwards; a wrong entry is cancelled with a reason." data-dialog-confirm="Record Transfer" data-dialog-dismiss="Cancel">Record Transfer</button>
            <a class="btn btn-light" href="<?= e($cancel) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/finance.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/finance.js')) ?>"></script>
