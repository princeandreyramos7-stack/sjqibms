<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();
if (!inventory_slips_ready($connection)) { flash('inventory_error', 'The Borrower\'s Slip needs its database update first (20261209_inventory_borrow_slips.sql).'); redirect('inventory_borrowed.php'); }

// New Borrower's Slip: one borrower, one or more items (for example 2 tents and 20 chairs), the purpose, the borrow and
// return dates, and the condition of each item when released. Saving releases the items: every item becomes a borrow
// record on the slip, and its quantity on hand goes down. Each item row is locked and re-checked inside the transaction,
// so two staff members can never lend the same pieces twice. Medical items are never listed.
$items = inventory_slip_items($connection);
$items_by_id = [];
foreach ($items as $item) $items_by_id[(int) $item['id']] = $item;
$default_condition = static fn (array $item): string => array_key_exists((string) $item['item_condition'], inventory_release_conditions()) ? (string) $item['item_condition'] : 'good';

$values = ['resident_id' => null, 'borrower_name' => '', 'borrower_contact' => '', 'borrower_address' => '', 'purpose' => '', 'date_borrowed' => date('Y-m-d'), 'expected_return_date' => date('Y-m-d', strtotime('+1 day')), 'remarks' => ''];
$preselect = filter_var($_GET['item'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$lines = [['item_id' => isset($items_by_id[$preselect]) ? $preselect : null, 'quantity' => '1', 'condition' => isset($items_by_id[$preselect]) ? $default_condition($items_by_id[$preselect]) : 'good', 'error' => null]];
$errors = [];
$form_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $validated = inventory_validate_slip($connection, $_POST);
    $values = $validated['values'];
    $lines = $validated['lines'] !== [] ? $validated['lines'] : $lines;
    $errors = $validated['errors'];
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    if ($form_error === null && $errors === []) {
        $user_id = (int) current_user()['id'];
        $medical = inventory_medical_category_id($connection);
        try {
            $connection->beginTransaction();
            $year = (int) date('Y');
            [$slip_no, $sequence] = inventory_next_slip_no($connection, $year);
            $connection->prepare('INSERT INTO inventory_borrow_slips (slip_no, ref_year, ref_seq, resident_id, borrower_name, borrower_contact, borrower_address, purpose, date_borrowed, expected_return_date, remarks, released_by) VALUES (:no, :year, :seq, :resident, :name, :contact, :address, :purpose, :borrowed, :expected, :remarks, :user)')
                ->execute(['no' => $slip_no, 'year' => $year, 'seq' => $sequence, 'resident' => $values['resident_id'], 'name' => $values['borrower_name'], 'contact' => $values['borrower_contact'], 'address' => $values['borrower_address'], 'purpose' => $values['purpose'], 'borrowed' => $values['date_borrowed'], 'expected' => $values['expected_return_date'], 'remarks' => $values['remarks'], 'user' => $user_id]);
            $slip_id = (int) $connection->lastInsertId();
            $summary = [];
            // Lock the items in a fixed order (by ID) so two slips saved at once cannot deadlock.
            $ordered = $lines;
            usort($ordered, static fn (array $a, array $b): int => $a['item_id'] <=> $b['item_id']);
            foreach ($ordered as $line) {
                $locked = inventory_find($connection, (int) $line['item_id'], true);
                if ($locked === null || !inventory_can_borrow($locked) || ($medical !== null && (int) $locked['category_id'] === $medical)) throw new RuntimeException(($locked['name'] ?? 'An item') . ' can no longer be lent. Reload the page to see what is available.');
                if ($line['quantity'] > (int) $locked['quantity']) throw new RuntimeException('Only ' . number_format((int) $locked['quantity']) . ' ' . $locked['unit'] . ' of ' . $locked['name'] . ' are available now. Adjust the quantity.');
                $code = inventory_next_borrow_code($connection);
                $connection->prepare('INSERT INTO inventory_borrow_records (borrow_code, slip_id, item_id, borrower_name, borrower_contact, borrower_address, quantity, release_condition, purpose, date_borrowed, expected_return_date, remarks, processed_by) VALUES (:code, :slip, :item, :name, :contact, :address, :quantity, :condition, :purpose, :borrowed, :expected, :remarks, :user)')
                    ->execute(['code' => $code, 'slip' => $slip_id, 'item' => $locked['id'], 'name' => $values['borrower_name'], 'contact' => $values['borrower_contact'], 'address' => $values['borrower_address'], 'quantity' => $line['quantity'], 'condition' => $line['condition'], 'purpose' => $values['purpose'], 'borrowed' => $values['date_borrowed'], 'expected' => $values['expected_return_date'], 'remarks' => $values['remarks'], 'user' => $user_id]);
                $borrow_id = (int) $connection->lastInsertId();
                $on_hand = (int) $locked['quantity'] - $line['quantity'];
                $status = inventory_status_after($locked, $on_hand, inventory_borrowed_out($connection, (int) $locked['id']));
                $connection->prepare('UPDATE inventory_items SET quantity = :quantity, status = :status, updated_by = :user WHERE id = :id')->execute(['quantity' => $on_hand, 'status' => $status, 'user' => $user_id, 'id' => $locked['id']]);
                inventory_log_movement($connection, (int) $locked['id'], 'borrowed', -$line['quantity'], $on_hand, $slip_no . ' · ' . $code . ' — ' . $values['purpose'], $status !== $locked['status'] ? (string) $locked['status'] : null, $status !== $locked['status'] ? $status : null, $values['borrower_name'], $borrow_id);
                inventory_audit($connection, (int) $locked['id'], 'inventory_borrowed', ['item_code' => $locked['item_code'], 'reference' => $code, 'slip' => $slip_no, 'quantity' => $line['quantity'], 'condition' => inventory_release_conditions()[$line['condition']]]);
                $summary[] = $line['quantity'] . ' ' . $locked['unit'] . ' ' . $locked['name'];
            }
            inventory_slip_audit($connection, $slip_id, 'inventory_slip_created', ['slip' => $slip_no, 'borrower' => $values['borrower_name'], 'items' => implode(', ', $summary), 'return_by' => $values['expected_return_date']]);
            $connection->commit();
            flash('inventory_success', $slip_no . ' saved: ' . implode(', ', $summary) . ' released to ' . $values['borrower_name'] . '. Print the slip and have the borrower sign it.');
            redirect('inventory_slip.php?id=' . $slip_id);
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = 'The Borrower\'s Slip could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getMessage();
        }
    }
}

$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => (string) ($values[$field] ?? '');
$linked = !empty($values['resident_id']);
// One item row; $index is a number, or __INDEX__ inside the template for rows added on the page.
$item_row = static function (string $index, array $line) use ($items, $default_condition): string {
    $name = static fn (string $field): string => 'items[' . $index . '][' . $field . ']';
    $id = static fn (string $field): string => 'slip-item-' . $index . '-' . $field;
    $invalid = $line['error'] !== null ? ' is-invalid' : '';
    $html = '<div class="case-person-row inventory-slip-line" data-repeat-row><div class="inventory-slip-line-grid">'
        . '<div><label class="form-label" for="' . $id('item') . '">Item</label><select class="form-select' . $invalid . '" id="' . $id('item') . '" name="' . $name('item_id') . '" data-slip-item data-summary-label="Item"><option value="">Select an item</option>';
    foreach ($items as $item) {
        $html .= '<option value="' . e((string) $item['id']) . '" data-available="' . e((string) $item['quantity']) . '" data-unit="' . e((string) $item['unit']) . '" data-condition="' . e($default_condition($item)) . '"' . ((int) ($line['item_id'] ?? 0) === (int) $item['id'] ? ' selected' : '') . '>'
            . e($item['name'] . ' (' . $item['item_code'] . ') — ' . number_format((int) $item['quantity']) . ' ' . $item['unit'] . ' available') . '</option>';
    }
    $html .= '</select></div>'
        . '<div><label class="form-label" for="' . $id('quantity') . '">Quantity</label><input class="form-control' . $invalid . '" type="number" id="' . $id('quantity') . '" name="' . $name('quantity') . '" min="1" step="1" value="' . e((string) $line['quantity']) . '" data-slip-quantity data-summary-label="Quantity"></div>'
        . '<div><label class="form-label" for="' . $id('condition') . '">Condition when released</label><select class="form-select' . $invalid . '" id="' . $id('condition') . '" name="' . $name('condition') . '" data-slip-condition>';
    foreach (inventory_release_conditions() as $value => $label) $html .= '<option value="' . e($value) . '"' . ($line['condition'] === $value ? ' selected' : '') . '>' . e($label) . '</option>';
    $html .= '</select></div></div>';
    if ($line['error'] !== null) $html .= '<div class="invalid-feedback d-block">' . e($line['error']) . '</div>';
    return $html . '<button class="btn btn-sm btn-link case-remove" type="button" data-repeat-remove>Remove this item</button></div>';
};

$page_title = 'New Borrower\'s Slip'; $active_page = 'inventory';
$page_styles = ['assets/css/inventory.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="inventory_borrowed.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this Borrower's Slip? Anything you entered will be lost." data-dialog-confirm="Discard Changes" data-dialog-dismiss="Continue Editing" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back to Borrowed Items</a>
    <div class="page-heading"><div><span class="eyebrow">Borrower's Slip</span><h1>New Borrower's Slip</h1><p>Record who is borrowing, what they are taking and the condition of each item. After saving, print the slip and have the borrower sign it before the items leave.</p></div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <?php if ($items === []): ?>
        <div class="dashboard-empty-state">No equipment can be lent right now. Only available equipment with pieces on hand can go on a Borrower's Slip.</div>
    <?php else: ?>
    <form method="post">
        <?= csrf_field() ?>
        <fieldset class="resident-section" data-person-lookup data-lookup-url="inventory_resident_lookup.php">
            <legend>Borrower</legend>
            <input type="hidden" name="resident_id" value="<?= e((string) ($values['resident_id'] ?? '')) ?>" data-lookup-id>
            <div class="case-lookup">
                <label class="form-label" for="borrower_lookup">Find resident <span class="activity-detail-muted">(optional — leave blank if the borrower is not a registered resident)</span></label>
                <input class="form-control" type="search" id="borrower_lookup" data-input-filter="name" placeholder="Type at least 2 characters of the name" autocomplete="off" maxlength="100" data-lookup-query>
                <div class="case-lookup-results" data-lookup-results role="listbox" aria-label="Matching residents"></div>
                <p class="case-lookup-selected" data-lookup-selected<?= $linked ? '' : ' hidden' ?>>Linked to resident profile #<span data-lookup-selected-id><?= e((string) ($values['resident_id'] ?? '')) ?></span> <button class="btn btn-sm btn-link" type="button" data-lookup-clear>Remove link</button></p>
            </div>
            <div class="resident-grid inventory-slip-borrower">
                <div><label class="form-label" for="borrower_name">Borrower's full name <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('borrower_name') ?>" id="borrower_name" name="borrower_name" data-input-filter="name" maxlength="150" value="<?= e($val('borrower_name')) ?>" required data-lookup-name data-summary-label="Borrower"<?= $linked ? ' readonly' : '' ?>><?= $field_error('borrower_name') ?></div>
                <div><label class="form-label" for="borrower_contact">Contact number</label><input class="form-control<?= $field_class('borrower_contact') ?>" type="tel" id="borrower_contact" name="borrower_contact" data-input-filter="phone" maxlength="11" inputmode="numeric" pattern="09[0-9]{9}" title="11-digit mobile number starting with 09" data-digits-only data-lookup-contact value="<?= e($val('borrower_contact')) ?>" placeholder="09171234567" data-summary-label="Contact"><?= $field_error('borrower_contact') ?></div>
                <div class="resident-grid-full"><label class="form-label" for="borrower_address">Address / Purok <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('borrower_address') ?>" id="borrower_address" name="borrower_address" maxlength="255" value="<?= e($val('borrower_address')) ?>" required placeholder="e.g. Purok 3, San Jose" data-lookup-address><?= $field_error('borrower_address') ?></div>
            </div>
        </fieldset>
        <fieldset class="resident-section">
            <legend>Items</legend>
            <?php if (isset($errors['items'])): ?><div class="alert alert-danger py-2" role="alert"><?= e($errors['items']) ?></div><?php endif; ?>
            <div class="case-person-list" data-repeat-list data-repeat-next="<?= e((string) count($lines)) ?>">
                <?php foreach ($lines as $index => $line): ?><?= $item_row((string) $index, $line) ?><?php endforeach; ?>
                <template data-repeat-template><?= $item_row('__INDEX__', ['item_id' => null, 'quantity' => '1', 'condition' => 'good', 'error' => null]) ?></template>
            </div>
            <button class="btn btn-light btn-sm case-add" type="button" data-repeat-add>+ Add another item</button>
            <p class="form-text">Example: 2 tents and 20 chairs are two items. Each item appears once; Medical items cannot go on a slip.</p>
        </fieldset>
        <fieldset class="resident-section">
            <legend>Borrow Details</legend>
            <div class="resident-grid">
                <div class="resident-grid-full"><label class="form-label" for="purpose">Purpose <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('purpose') ?>" id="purpose" name="purpose" maxlength="255" value="<?= e($val('purpose')) ?>" required placeholder="e.g. Birthday sa Purok 3" data-summary-label="Purpose"><?= $field_error('purpose') ?></div>
                <div><label class="form-label" for="date_borrowed">Date borrowed <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('date_borrowed') ?>" type="date" id="date_borrowed" name="date_borrowed" max="<?= e(date('Y-m-d')) ?>" value="<?= e($val('date_borrowed')) ?>" required data-summary-label="Borrowed"><?= $field_error('date_borrowed') ?></div>
                <div><label class="form-label" for="expected_return_date">Return date <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('expected_return_date') ?>" type="date" id="expected_return_date" name="expected_return_date" value="<?= e($val('expected_return_date')) ?>" required data-summary-label="Return by"><?= $field_error('expected_return_date') ?></div>
                <div class="resident-grid-full"><label class="form-label" for="remarks">Remarks</label><textarea class="form-control<?= $field_class('remarks') ?>" id="remarks" name="remarks" rows="2" maxlength="1000"><?= e($val('remarks')) ?></textarea><?= $field_error('remarks') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="Save this Borrower's Slip?" data-dialog-message="The items are recorded as released and their quantity on hand goes down until they are returned. Print the slip next and have the borrower sign it before taking the items." data-dialog-confirm="Save Slip" data-dialog-dismiss="Continue Editing">Save Slip</button>
            <a class="btn btn-light" href="inventory_borrowed.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this Borrower's Slip? Anything you entered will be lost." data-dialog-confirm="Discard Changes" data-dialog-dismiss="Continue Editing" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/inventory.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/inventory.js')) ?>"></script>
