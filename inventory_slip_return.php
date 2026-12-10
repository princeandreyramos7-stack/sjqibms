<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();
if (!inventory_slips_ready($connection)) { flash('inventory_error', 'The Borrower\'s Slip needs its database update first (20261209_inventory_borrow_slips.sql).'); redirect('inventory_borrowed.php'); }

// Record the return of the items on a Borrower's Slip: the date, and for each item that came back its condition and how
// many pieces are damaged or missing. Items may come back on different days; the slip is closed (received by, date) when
// the last item is back. Returned pieces, damaged ones included, go back on hand; missing pieces do not.
$slip_id = filter_var($_GET['id'] ?? $_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$slip = inventory_slip_find($connection, $slip_id);
if ($slip === null) { http_response_code(404); exit('Borrower\'s Slip not found.'); }
$back = 'inventory_slip.php?id=' . $slip_id;
$open_lines = array_values(array_filter(inventory_slip_lines($connection, $slip_id), static fn (array $line): bool => $line['actual_return_date'] === null));
if ($open_lines === []) { flash('inventory_error', $slip['slip_no'] . ' was already returned.'); redirect($back); }

$return_date = date('Y-m-d');
$values = [];
foreach ($open_lines as $line) $values[(int) $line['id']] = ['selected' => true, 'return_condition' => (string) ($line['release_condition'] ?? 'good'), 'missing_quantity' => '0', 'damaged_quantity' => '0', 'return_remarks' => ''];
$errors = [];
$form_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $return_date = trim((string) ($_POST['actual_return_date'] ?? ''));
    $posted = is_array($_POST['lines'] ?? null) ? $_POST['lines'] : [];
    $selected = [];
    foreach ($open_lines as $line) {
        $id = (int) $line['id'];
        $row = is_array($posted[$id] ?? null) ? $posted[$id] : [];
        $values[$id] = ['selected' => ($row['selected'] ?? '') === '1', 'return_condition' => (string) ($row['return_condition'] ?? ''), 'missing_quantity' => (string) ($row['missing_quantity'] ?? '0'), 'damaged_quantity' => (string) ($row['damaged_quantity'] ?? '0'), 'return_remarks' => (string) ($row['return_remarks'] ?? '')];
        if (!$values[$id]['selected']) continue;
        // The same checks as the one-item return, with the slip's date for every item.
        $validated = inventory_validate_return(['actual_return_date' => $return_date] + $values[$id], $line);
        $values[$id] = ['selected' => true] + $validated['values'];
        if (isset($validated['errors']['actual_return_date'])) $errors['actual_return_date'] = $validated['errors']['actual_return_date'];
        $line_errors = array_diff_key($validated['errors'], ['actual_return_date' => true]);
        if ($line_errors !== []) $errors['lines'][$id] = $line_errors;
        $selected[$id] = $line;
    }
    if ($selected === []) $errors['selected'] = 'Tick at least one item that came back.';
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    if ($form_error === null && $errors === []) {
        $user_id = (int) current_user()['id'];
        try {
            $connection->beginTransaction();
            $locked_slip = inventory_slip_find($connection, $slip_id, true);
            $locked_lines = [];
            foreach (inventory_slip_lines($connection, $slip_id, true) as $line) $locked_lines[(int) $line['id']] = $line;
            $summary = [];
            ksort($selected);
            foreach (array_keys($selected) as $borrow_id) {
                $line = $locked_lines[$borrow_id] ?? null;
                if ($line === null || $line['actual_return_date'] !== null) throw new RuntimeException('An item on this slip was already returned by another action. Reload the page and try again.');
                $value = $values[$borrow_id];
                $stock = inventory_find($connection, (int) $line['item_id'], true);
                $returned = (int) $line['quantity'] - $value['missing_quantity'];
                $connection->prepare('UPDATE inventory_borrow_records SET actual_return_date = :date, returned_quantity = :returned, damaged_quantity = :damaged, missing_quantity = :missing, return_condition = :condition, return_remarks = :remarks, returned_to = :user WHERE id = :id')
                    ->execute(['date' => $return_date, 'returned' => $returned, 'damaged' => $value['damaged_quantity'], 'missing' => $value['missing_quantity'], 'condition' => $value['return_condition'], 'remarks' => $value['return_remarks'], 'user' => $user_id, 'id' => $borrow_id]);
                $on_hand = (int) $stock['quantity'] + $returned;
                $status = inventory_status_after($stock, $on_hand, inventory_borrowed_out($connection, (int) $stock['id']));
                $connection->prepare('UPDATE inventory_items SET quantity = :quantity, status = :status, updated_by = :user WHERE id = :id')->execute(['quantity' => $on_hand, 'status' => $status, 'user' => $user_id, 'id' => $stock['id']]);
                $note = $locked_slip['slip_no'] . ' · ' . $line['borrow_code'] . ' returned' . ($value['damaged_quantity'] > 0 ? ' · ' . $value['damaged_quantity'] . ' damaged' : '') . ($value['missing_quantity'] > 0 ? ' · ' . $value['missing_quantity'] . ' missing' : '');
                inventory_log_movement($connection, (int) $stock['id'], 'returned', $returned, $on_hand, $note, $status !== $stock['status'] ? (string) $stock['status'] : null, $status !== $stock['status'] ? $status : null, $line['borrower_name'], $borrow_id);
                inventory_audit($connection, (int) $stock['id'], 'inventory_returned', ['item_code' => $stock['item_code'], 'reference' => $line['borrow_code'], 'slip' => $locked_slip['slip_no'], 'returned' => $returned, 'damaged' => $value['damaged_quantity'], 'missing' => $value['missing_quantity'], 'condition' => inventory_return_conditions()[$value['return_condition']]]);
                $summary[] = $returned . ' ' . $stock['unit'] . ' ' . $stock['name'] . ($value['damaged_quantity'] > 0 ? ' (' . $value['damaged_quantity'] . ' damaged)' : '') . ($value['missing_quantity'] > 0 ? ' (' . $value['missing_quantity'] . ' missing)' : '');
                $locked_lines[$borrow_id]['actual_return_date'] = $return_date;
            }
            $complete = array_filter($locked_lines, static fn (array $line): bool => $line['actual_return_date'] === null) === [];
            if ($complete) $connection->prepare('UPDATE inventory_borrow_slips SET received_by = :user, returned_at = :date WHERE id = :id')->execute(['user' => $user_id, 'date' => $return_date, 'id' => $slip_id]);
            inventory_slip_audit($connection, $slip_id, 'inventory_slip_returned', ['slip' => $locked_slip['slip_no'], 'borrower' => $locked_slip['borrower_name'], 'returned' => implode(', ', $summary), 'date' => $return_date, 'slip_status' => $complete ? 'All items returned' : 'Partly returned']);
            $connection->commit();
            flash('inventory_success', $locked_slip['slip_no'] . ': return recorded (' . implode(', ', $summary) . ').' . ($complete ? ' All items are back.' : ' Some items are still out.') . ' Have the borrower sign the return part of the slip, then upload it.');
            redirect($back);
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = 'The return could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getMessage();
        }
    }
}
$overdue = (string) $slip['expected_return_date'] < date('Y-m-d');
$line_error = static fn (int $id, string $field): ?string => $errors['lines'][$id][$field] ?? null;
$page_title = 'Record Return ' . $slip['slip_no']; $active_page = 'inventory';
$page_styles = ['assets/css/inventory.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="<?= e($back) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave? The return will not be recorded." data-dialog-confirm="Discard Changes" data-dialog-dismiss="Continue Editing" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back to <?= e($slip['slip_no']) ?></a>
    <div class="page-heading"><div><span class="eyebrow">Borrower's Slip · <?= e($slip['slip_no']) ?></span><h1>Record Return</h1><p><?= e($slip['borrower_name']) ?> borrowed these on <?= e(inventory_format_date($slip['date_borrowed'])) ?> for “<?= e($slip['purpose']) ?>” (return by <?= e(inventory_format_date($slip['expected_return_date'])) ?>)<?= $overdue ? ' — <strong>overdue</strong>' : '' ?>. Tick each item that came back and check its condition.</p></div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert"><?= e($errors['selected'] ?? 'Please correct the highlighted fields.') ?></div><?php endif; ?>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $slip_id) ?>">
        <fieldset class="resident-section">
            <legend>Return Date</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="actual_return_date">Date returned <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= isset($errors['actual_return_date']) ? ' is-invalid' : '' ?>" type="date" id="actual_return_date" name="actual_return_date" min="<?= e($slip['date_borrowed']) ?>" max="<?= e(date('Y-m-d')) ?>" value="<?= e($return_date) ?>" required data-summary-label="Date returned"><?php if (isset($errors['actual_return_date'])): ?><div class="invalid-feedback"><?= e($errors['actual_return_date']) ?></div><?php endif; ?></div>
            </div>
        </fieldset>
        <fieldset class="resident-section">
            <legend>Items</legend>
            <div class="case-person-list">
                <?php foreach ($open_lines as $line): $id = (int) $line['id']; $value = $values[$id]; $field = static fn (string $name): string => 'lines[' . $id . '][' . $name . ']'; $html_id = static fn (string $name): string => 'line-' . $id . '-' . $name; $invalid = static fn (string $name): string => $line_error($id, $name) !== null ? ' is-invalid' : ''; ?>
                    <div class="case-person-row inventory-slip-line">
                        <div class="form-check inventory-slip-check">
                            <input class="form-check-input" type="checkbox" id="<?= e($html_id('selected')) ?>" name="<?= e($field('selected')) ?>" value="1"<?= $value['selected'] ? ' checked' : '' ?>>
                            <label class="form-check-label" for="<?= e($html_id('selected')) ?>"><strong><?= e(number_format((int) $line['quantity']) . ' ' . $line['unit'] . ' · ' . $line['item_name']) ?></strong> <span class="activity-detail-muted"><?= e($line['item_code'] . ' · ' . $line['borrow_code']) ?> · released in <?= e(strtolower(inventory_release_conditions()[$line['release_condition']] ?? 'good')) ?> condition</span></label>
                        </div>
                        <div class="inventory-slip-line-grid inventory-slip-return-grid">
                            <div><label class="form-label" for="<?= e($html_id('condition')) ?>">Condition</label><select class="form-select<?= $invalid('return_condition') ?>" id="<?= e($html_id('condition')) ?>" name="<?= e($field('return_condition')) ?>"><?php foreach (inventory_return_conditions() as $option => $label): ?><option value="<?= e($option) ?>"<?= (string) $value['return_condition'] === $option ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?php if ($message = $line_error($id, 'return_condition')): ?><div class="invalid-feedback"><?= e($message) ?></div><?php endif; ?></div>
                            <div><label class="form-label" for="<?= e($html_id('missing')) ?>">Missing (kulang)</label><input class="form-control<?= $invalid('missing_quantity') ?>" type="number" id="<?= e($html_id('missing')) ?>" name="<?= e($field('missing_quantity')) ?>" min="0" max="<?= e((string) $line['quantity']) ?>" step="1" value="<?= e((string) $value['missing_quantity']) ?>"><?php if ($message = $line_error($id, 'missing_quantity')): ?><div class="invalid-feedback"><?= e($message) ?></div><?php endif; ?></div>
                            <div><label class="form-label" for="<?= e($html_id('damaged')) ?>">Damaged (sira)</label><input class="form-control<?= $invalid('damaged_quantity') ?>" type="number" id="<?= e($html_id('damaged')) ?>" name="<?= e($field('damaged_quantity')) ?>" min="0" max="<?= e((string) $line['quantity']) ?>" step="1" value="<?= e((string) $value['damaged_quantity']) ?>"><?php if ($message = $line_error($id, 'damaged_quantity')): ?><div class="invalid-feedback"><?= e($message) ?></div><?php endif; ?></div>
                            <div class="resident-grid-full"><label class="form-label" for="<?= e($html_id('remarks')) ?>">Remarks <span class="activity-detail-muted">(required when pieces are damaged or missing)</span></label><input class="form-control<?= $invalid('return_remarks') ?>" id="<?= e($html_id('remarks')) ?>" name="<?= e($field('return_remarks')) ?>" maxlength="1000" value="<?= e((string) ($value['return_remarks'] ?? '')) ?>"><?php if ($message = $line_error($id, 'return_remarks')): ?><div class="invalid-feedback"><?= e($message) ?></div><?php endif; ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="form-text">Missing pieces are not added back to the quantity on hand. Damaged pieces are counted as returned; update the item's condition or status if repairs are needed. Leave an item unticked if it has not come back yet.</p>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="Record this return?" data-dialog-message="Returned pieces go back on hand and the ticked items are closed. Have the borrower sign the return part of the slip." data-dialog-confirm="Record Return" data-dialog-dismiss="Continue Editing">Record Return</button>
            <a class="btn btn-light" href="<?= e($back) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave? The return will not be recorded." data-dialog-confirm="Discard Changes" data-dialog-dismiss="Continue Editing" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
