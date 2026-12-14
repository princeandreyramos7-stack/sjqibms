<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
$connection = db();

// Record a collection (Income, posted at once) or a disbursement (Expense, sent to the System Administrator for approval),
// or edit a disbursement while it is still Pending Approval. Treasurer only; posted and approved records are never
// edited — they are cancelled with a reason instead.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
finance_require($id ? 'edit' : 'create');
if (!finance_ready($connection)) { flash('finance_error', 'Financial Management needs its database tables first.'); redirect('finance.php'); }
$record = $id ? finance_find($connection, $id) : null;
if ($id && !$record) { http_response_code(404); exit('Transaction not found.'); }
if ($record && !finance_allowed_actions($record)['edit']) { flash('finance_error', 'Only disbursements that are still Pending Approval can be edited. Other records are cancelled with a reason instead.'); redirect('finance_view.php?id=' . $id); }
$is_edit = $record !== null;
$type = $record['type'] ?? ((string) ($_POST['type'] ?? $_GET['type'] ?? '') === 'expense' ? 'expense' : 'income');
$income = $type === 'income';
$fields = finance_fields();
$values = $record ? array_intersect_key($record, array_flip($fields)) + ['type' => $record['type'], 'or_number' => ''] : ['type' => $type, 'or_number' => '', 'transaction_date' => date('Y-m-d'), 'category_id' => '', 'description' => '', 'amount' => '', 'payor_or_payee' => '', 'payee_tin' => '', 'resident_id' => '', 'payment_mode' => $income ? 'cash' : '', 'check_no' => '', 'remarks' => '', 'fund_account' => 'cash'];
$errors = [];
$form_error = null;
$budget_warning = null;
$budget_confirmed = false;
$me = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $validated = finance_validate($connection, ['type' => $type] + $_POST, $record);
    $values = $validated['values'];
    $errors = $validated['errors'];
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    elseif ($is_edit && (string) ($_POST['form_updated_at'] ?? '') !== (string) $record['updated_at']) $form_error = 'This transaction was changed by another action after you opened it. Reload the page to review the latest information.';
    // Budget warning (not a block): a disbursement that does not fit the remaining budget needs a confirmation tick.
    $budget_confirmed = (string) ($_POST['confirm_budget'] ?? '') === '1';
    // Cash (a block, unlike the budget): the disbursement must fit "Available for new DVs" — the current balance less the
    // disbursements already pending approval or approved but not yet released. Checked again under a lock when saving.
    if (!$income && $form_error === null && $errors === [] && ($cash_error = finance_cash_error($connection, (string) $values['amount'], (int) ($id ?? 0))) !== null) $errors['amount'] = $cash_error;
    if (!$income && $form_error === null && $errors === []) {
        $budget_warning = finance_budget_check($connection, (int) $values['category_id'], (int) substr((string) $values['transaction_date'], 0, 4), (string) $values['amount'], (int) ($id ?? 0));
        if ($budget_warning !== null && !$budget_confirmed) $form_error = 'Please review the budget warning below.';
    }
    if ($form_error === null && $errors === []) {
        $params = array_intersect_key($values, array_flip($fields));
        try {
            if (!$income) finance_cash_lock($connection);
            $connection->beginTransaction();
            if (!$income && ($cash_error = finance_cash_error($connection, (string) $values['amount'], (int) ($id ?? 0))) !== null) throw new RuntimeException($cash_error);
            if ($is_edit) {
                $locked = finance_find($connection, $id, true);
                if (!$locked || $locked['updated_at'] !== $record['updated_at'] || $locked['status'] !== 'pending_approval') throw new RuntimeException('This disbursement was changed (or approved) after you opened it. Reload the page to review the latest information.');
                $changes = finance_changes($locked, $params, $fields);
                if ($changes !== []) {
                    $set = implode(', ', array_map(static fn (string $f): string => "$f = :$f", $fields));
                    $connection->prepare("UPDATE finance_transactions SET $set, updated_by = :user WHERE id = :id")->execute($params + ['user' => $me['id'], 'id' => $id]);
                    finance_audit($connection, $id, 'finance_updated', ['reference' => $locked['reference_no'], 'changed_fields' => array_keys($changes), 'changes' => $changes]);
                }
                $saved_id = $id;
                $message = $changes === [] ? 'No changes were made.' : $locked['reference_no'] . ' was updated. It is still waiting for approval.';
            } else {
                $year = (int) substr((string) $values['transaction_date'], 0, 4);
                $reference = $income && !$values['is_allotment'] ? ['reference_no' => $values['or_number'], 'ref_kind' => 'or', 'ref_year' => null, 'ref_seq' => null] : finance_next_reference($connection, $income ? 'nta' : 'dv', $year, (int) substr((string) $values['transaction_date'], 5, 2));
                $status = $income ? 'posted' : 'pending_approval';
                $columns = implode(', ', $fields);
                $placeholders = implode(', ', array_map(static fn (string $f): string => ":$f", $fields));
                $connection->prepare("INSERT INTO finance_transactions (reference_no, ref_kind, ref_year, ref_seq, type, status, $columns, created_by, updated_by) VALUES (:reference_no, :ref_kind, :ref_year, :ref_seq, :type, :status, $placeholders, :user, :updater)")
                    ->execute($params + $reference + ['type' => $type, 'status' => $status, 'user' => $me['id'], 'updater' => $me['id']]);
                $saved_id = (int) $connection->lastInsertId();
                finance_audit($connection, $saved_id, 'finance_created', ['reference' => $reference['reference_no'], 'type' => $type, 'status' => $status, 'values' => $params] + ($budget_warning !== null ? ['budget_warning' => $budget_warning['has_budget'] ? 'exceeds budget by ' . $budget_warning['excess'] : 'no budget set'] : []));
                if (!$income) finance_notify($connection, $saved_id, 'super_admin', 'finance_approval_needed', 'Disbursement for approval: ' . $reference['reference_no'], finance_peso($values['amount']) . ' to ' . $values['payor_or_payee'] . ' — ' . $values['description']);
                $message = $income ? $reference['reference_no'] . ' (' . finance_peso($values['amount']) . ') was posted.' : $reference['reference_no'] . ' (' . finance_peso($values['amount']) . ') was sent to the System Administrator for approval.';
            }
            $connection->commit();
            if (!$income) finance_cash_unlock($connection);
            flash('finance_success', $message);
            // A posted OR that leaves (or sits beside) a gap in that year's OR numbers: warn, do not block.
            if (!$is_edit && ($reference['ref_kind'] ?? '') === 'or' && ($gap = finance_or_gap_message(finance_or_gaps($connection, $year))) !== null) flash('finance_warning', $gap);
            redirect('finance_view.php?id=' . $saved_id);
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            if (!$income) finance_cash_unlock($connection);
            $form_error = ($exception->errorInfo[1] ?? 0) === 1062 ? ($income ? 'This OR number was recorded by another entry at the same moment. Check the number and submit again.' : 'Another record was saved at the same moment. Please submit again.') : 'The transaction could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            if (!$income) finance_cash_unlock($connection);
            $form_error = $exception->getMessage();
        }
    }
}

$categories = finance_categories($connection, $type, $record ? (int) $record['category_id'] : null);
$resident = ctype_digit((string) ($values['resident_id'] ?? '')) ? finance_resident($connection, (int) $values['resident_id']) : null;
$cash = $income ? null : finance_cash_position($connection, (int) ($id ?? 0));
// Allotments and donations need no amount confirmation (finance_collection_unlimited()); the tick box follows the category.
$selected_category = ctype_digit($val_category = (string) ($values['category_id'] ?? '')) ? finance_category($connection, (int) $val_category) : null;
$unlimited = $income && finance_collection_unlimited($selected_category);
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => (string) ($values[$field] ?? '');
$cancel = $is_edit ? 'finance_view.php?id=' . $record['id'] : 'finance.php';
// A new record cannot be dated in a closed month (Month Closing); the server checks it again.
$closed_through = !$is_edit ? finance_closed_through($connection) : null;
$min_date = $closed_through !== null ? date('Y-m-d', strtotime($closed_through . ' +1 day')) : null;
$page_title = $is_edit ? 'Edit Disbursement' : ($income ? 'Record Collection' : 'Record Disbursement'); $active_page = 'finance';
$page_styles = ['assets/css/finance.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="<?= e($cancel) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1><?= e($page_title) ?></h1><p><?= $is_edit ? e($record['reference_no']) . ' can be edited until the System Administrator approves or rejects it.' : ($income ? 'A collection is posted as soon as it is saved. Enter the official receipt (OR) number; allotments get an NTA number automatically.' : 'The disbursement voucher number (DV-YYYY-MM-####) is assigned automatically. The disbursement waits for the System Administrator\'s approval before it can be released.') ?></p></div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post" data-fin-record-form>
        <?= csrf_field() ?>
        <input type="hidden" name="type" value="<?= e($type) ?>">
        <?php if ($is_edit): ?><input type="hidden" name="form_updated_at" value="<?= e($record['updated_at']) ?>"><?php endif; ?>
        <fieldset class="resident-section">
            <legend><?= $income ? 'Collection' : 'Disbursement' ?></legend>
            <div class="resident-grid">
                <div><label class="form-label" for="category_id">Category <span class="resident-required" aria-hidden="true">*</span></label><div class="fin-combo" data-fin-category-combo data-type="<?= e($type) ?>" data-can-add="<?= finance_can('categories') ? '1' : '0' ?>" data-add-endpoint="finance_category_add.php"><select class="form-select<?= $field_class('category_id') ?>" id="category_id" name="category_id" required data-fin-category data-summary-label="Category"><option value="">Select category</option><?php foreach ($categories as $category): ?><option value="<?= e((string) $category['id']) ?>" data-allotment="<?= (int) $category['is_allotment'] ?>" data-unlimited="<?= finance_collection_unlimited($category) ? '1' : '0' ?>" <?= $val('category_id') === (string) $category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?><?= (int) $category['is_active'] === 1 ? '' : ' (inactive)' ?></option><?php endforeach; ?></select></div><?= $field_error('category_id') ?></div>
                <?php if ($income && !$is_edit): ?>
                    <div data-fin-or><label class="form-label" for="or_number">OR number <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('or_number') ?>" id="or_number" name="or_number" maxlength="30" value="<?= e($val('or_number')) ?>" placeholder="OR-<?= e(date('Y')) ?>-0001" autocomplete="off" data-summary-label="OR number"><div class="form-text">The number printed on the official receipt. Each OR number can be used only once.</div><?= $field_error('or_number') ?></div>
                    <div data-fin-nta hidden><span class="form-label d-block">Reference</span><p class="resident-static">NTA-<?= e(date('Y')) ?>-## is assigned automatically for allotments.</p></div>
                <?php else: ?>
                    <div><span class="form-label d-block">Reference</span><p class="resident-static"><?= $is_edit ? e($record['reference_no']) : 'DV-' . e(date('Y-m')) . '-#### (assigned on save)' ?></p></div>
                <?php endif; ?>
                <div><label class="form-label" for="transaction_date">Date <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('transaction_date') ?>" type="date" id="transaction_date" name="transaction_date" value="<?= e($val('transaction_date')) ?>" <?= $income ? 'max="' . e(date('Y-m-d')) . '"' : '' ?><?= $min_date !== null ? ' min="' . e($min_date) . '"' : '' ?> required data-summary-label="Date"><?php if ($closed_through !== null): ?><div class="form-text">Months up to <?= e(finance_format_date($closed_through)) ?> are closed.</div><?php endif; ?><?= $field_error('transaction_date') ?></div>
                <div><label class="form-label" for="amount">Amount (₱) <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control fin-amount-input<?= $field_class('amount') ?>" id="amount" name="amount" inputmode="decimal" data-fin-amount maxlength="17" value="<?= e($val('amount')) ?>" required placeholder="0.00" autocomplete="off" data-summary-label="Amount"<?= $income ? ' data-fin-confirm-from="' . e(finance_collection_confirm_from()) . '"' : '' ?>><?php if ($income): ?><div class="form-text">Amounts of <?= e(finance_peso(finance_collection_confirm_from())) ?> or more ask you to confirm the amount. Allotments and donations do not.</div><?php endif; ?><?= $field_error('amount') ?><?php if ($income): $show_confirm = $_SERVER['REQUEST_METHOD'] === 'POST' && (isset($errors['confirm_amount']) || (string) ($_POST['confirm_amount'] ?? '') === '1') && !$unlimited; ?><div class="fin-live-budget is-over fin-amount-confirm" data-fin-amount-confirm <?= $show_confirm ? '' : 'hidden' ?>><label class="form-check"><input class="form-check-input<?= $field_class('confirm_amount') ?>" type="checkbox" name="confirm_amount" value="1" <?= (string) ($_POST['confirm_amount'] ?? '') === '1' && !isset($errors['amount']) ? 'checked' : '' ?><?= $show_confirm ? ' required' : '' ?> data-summary-skip> <span class="form-check-label">I checked it: <strong data-fin-amount-confirm-value><?= e(finance_parse_amount($val('amount')) !== null ? finance_peso((string) finance_parse_amount($val('amount'))) : '') ?></strong> is the correct amount.</span></label><?= $field_error('confirm_amount') ?></div><?php endif; ?><?php if (!$income): ?><div class="fin-live-budget" data-fin-live-budget data-endpoint="finance_budget_available.php" data-exclude="<?= e((string) ($id ?? 0)) ?>" data-cash="<?= e($cash['available']) ?>" aria-live="polite" hidden></div><?php endif; ?></div>
                <div class="resident-grid-full"><label class="form-label" for="description">Description <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('description') ?>" id="description" name="description" maxlength="255" value="<?= e($val('description')) ?>" required placeholder="<?= $income ? 'e.g. Barangay clearance fees (weekly)' : 'e.g. Streetlight repair materials' ?>" data-summary-label="Description"><?= $field_error('description') ?></div>
            </div>
        </fieldset>
        <fieldset class="resident-section">
            <legend><?= $income ? 'Source' : 'Payee' ?></legend>
            <div class="resident-grid">
                <div><label class="form-label" for="payor_or_payee"><?= $income ? 'Received from (source)' : 'Payee (Pay to)' ?> <span class="resident-required" aria-hidden="true">*</span></label><div class="fin-combo" data-fin-payor-combo data-type="<?= e($type) ?>" data-endpoint="finance_name_lookup.php"><input class="form-control<?= $field_class('payor_or_payee') ?>" id="payor_or_payee" name="payor_or_payee" maxlength="150" value="<?= e($val('payor_or_payee')) ?>" required autocomplete="off" data-fin-payor data-summary-label="<?= $income ? 'Received from' : 'Payee' ?>"><div class="case-lookup-results fin-dropdown fin-combo-list" id="payor_suggestions" role="listbox" aria-label="Suggestions" data-fin-payor-results hidden></div></div><div class="form-text"><?= $income ? 'Person, office, or agency the money came from, for example Juan Dela Cruz, JMR Rice Mill, or Municipal Treasurer&rsquo;s Office (NTA share).' : 'Name of the person, supplier, company, or agency that will receive the payment.' ?></div><?= $field_error('payor_or_payee') ?></div>
                <?php if (!$income && finance_payee_tin_ready($connection)): ?>
                    <div><label class="form-label" for="payee_tin">TIN <span class="activity-detail-muted">(optional)</span></label><input class="form-control<?= $field_class('payee_tin') ?>" id="payee_tin" name="payee_tin" maxlength="15" inputmode="numeric" autocomplete="off" placeholder="000-000-000-000" pattern="\d{3}-\d{3}-\d{3}(-\d{1,3})?" value="<?= e($val('payee_tin')) ?>" data-fin-tin data-summary-label="TIN"><div class="form-text">Payee's Tax Identification Number, 9 to 12 digits. Dashes are added automatically.</div><?= $field_error('payee_tin') ?></div>
                <?php endif; ?>
                <div class="fin-resident-box" data-fin-resident>
                    <label class="form-label" for="fin-resident-search">Link to a resident <span class="activity-detail-muted">(optional)</span></label>
                    <input type="hidden" name="resident_id" value="<?= e($resident ? (string) $resident['id'] : '') ?>" data-fin-resident-id>
                    <div class="fin-resident-selected" data-fin-resident-selected <?= $resident ? '' : 'hidden' ?>><span data-fin-resident-name><?= $resident ? e(residents_full_name($resident) . ' · ' . residents_purok_label((string) $resident['purok'])) : '' ?></span><button class="btn btn-sm btn-outline-secondary" type="button" data-fin-resident-clear>Remove</button></div>
                    <div data-fin-resident-search <?= $resident ? 'hidden' : '' ?>><input class="form-control<?= $field_class('resident_id') ?>" type="search" id="fin-resident-search" data-input-filter="name" placeholder="Type 2 or more letters of the name" autocomplete="off" maxlength="100" data-fin-resident-query data-summary-skip><div class="case-lookup-results fin-dropdown" role="listbox" aria-label="Matching residents" data-fin-resident-results hidden></div></div>
                    <?php if (!$income): ?><div class="form-text">Choosing a resident fills in the payee name (you can still edit it). Leave blank for suppliers, companies, and agencies.</div><?php endif; ?>
                    <?= $field_error('resident_id') ?>
                </div>
                <?php if ($income && finance_bank_ready($connection)): ?>
                    <div><label class="form-label" for="payment_mode">Received as <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('payment_mode') ?>" id="payment_mode" name="payment_mode" required data-fin-mode<?= $_SERVER['REQUEST_METHOD'] === 'POST' ? ' data-fin-mode-chosen="1"' : '' ?> data-summary-label="Received as"><?php foreach (finance_payment_mode_options('collection') as $mode_value => $mode_label): ?><option value="<?= e($mode_value) ?>" <?= $val('payment_mode') === $mode_value ? 'selected' : '' ?>><?= e($mode_label) ?></option><?php endforeach; ?></select><div class="form-text">Cash received at the office goes to Cash on Hand. Money credited straight to the barangay&rsquo;s bank account (such as the NTA share) goes to Cash in Bank.</div><?= $field_error('payment_mode') ?></div>
                    <div data-fin-check data-fin-check-modes="bank_transfer"><label class="form-label" for="check_no">Deposit or transfer reference <span class="activity-detail-muted">(optional)</span></label><input class="form-control<?= $field_class('check_no') ?>" id="check_no" name="check_no" maxlength="40" value="<?= e($val('check_no')) ?>" autocomplete="off" data-summary-label="Bank reference"><?= $field_error('check_no') ?></div>
                <?php elseif ($income): ?>
                    <div><label class="form-label" for="payment_mode_display">Mode of payment</label><input class="form-control fin-fixed-field" id="payment_mode_display" value="Cash" readonly tabindex="-1" data-summary-label="Payment"><input type="hidden" name="payment_mode" value="cash"><div class="form-text">Collections are received in cash only.</div><?= $field_error('payment_mode') ?></div>
                <?php endif; ?>
                <div class="resident-grid-full"><label class="form-label" for="remarks">Remarks</label><textarea class="form-control<?= $field_class('remarks') ?>" id="remarks" name="remarks" rows="2" maxlength="1000"><?= e($val('remarks')) ?></textarea><?= $field_error('remarks') ?></div>
            </div>
        </fieldset>
        <?php if (!$income): ?>
            <p class="fin-hint">The mode of payment and check number are recorded when the approved disbursement is released.</p>
            <p class="fin-cash-note" data-fin-available="<?= e($cash['available']) ?>"><strong>Available for new disbursements: <?= e(finance_peso($cash['available'])) ?></strong> <span>Current balance <?= e(finance_peso($cash['balance'])) ?> less <?= e(finance_peso($cash['committed'])) ?> for <?= $is_edit ? 'other ' : '' ?>disbursements pending approval or approved but not yet released. A disbursement larger than this cannot be saved.<?= finance_bank_ready($connection) ? ' Now: Cash on Hand ' . e(finance_peso($cash['cash'])) . ' · Cash in Bank ' . e(finance_peso($cash['bank'])) . ' (it is paid from one of them when released).' : '' ?></span></p>
        <?php endif; ?>
        <?php if ($budget_warning !== null): $category_name = (string) (finance_category($connection, (int) $values['category_id'])['name'] ?? ''); ?>
            <?php // role="status", not "alert": app.js turns alerts into toasts, which would take this checkbox off the form. ?>
            <div class="dashboard-status warning fin-budget-warning" role="status">
                <p><strong>Budget warning.</strong> <?= e(finance_budget_message($budget_warning, $category_name)) ?></p>
                <label class="form-check"><input class="form-check-input" type="checkbox" name="confirm_budget" value="1" <?= $budget_confirmed ? 'checked' : '' ?>> <span class="form-check-label">I understand; submit it anyway. The System Administrator will see this warning when approving.</span></label>
            </div>
        <?php endif; ?>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="<?= $is_edit ? 'Save changes to this disbursement?' : ($income ? 'Post this collection?' : 'Submit this disbursement for approval?') ?>" data-dialog-message="<?= $income ? 'A posted collection cannot be edited afterwards; it can only be cancelled with a reason.' : 'The System Administrator will be notified to approve or reject it.' ?>" data-dialog-confirm="<?= $is_edit ? 'Save Changes' : ($income ? 'Post Collection' : 'Submit for Approval') ?>" data-dialog-dismiss="Cancel"><?= $is_edit ? 'Save Changes' : ($income ? 'Post Collection' : 'Submit for Approval') ?></button>
            <a class="btn btn-light" href="<?= e($cancel) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/finance.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/finance.js')) ?>"></script>
