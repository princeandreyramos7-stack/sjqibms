<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();
if (!inventory_counts_ready($connection)) { flash('inventory_error', 'Physical Count needs its database tables first.'); redirect('inventory_counts.php'); }

// One physical count. In progress: enter the counted quantity, condition found and remarks per item; Save Progress keeps
// them, Complete Count sets every item to what was counted (one "adjusted" movement per item that differs), Refresh
// Changed Items re-reads items that were issued, lent or edited during the count, Cancel Count stops it with a reason.
// Completed and cancelled counts are read-only. Medical items are never part of a count.
$id = filter_var($_GET['id'] ?? $_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$count = inventory_count_find($connection, $id);
if ($count === null) { http_response_code(404); exit('Physical count not found.'); }
$back = 'inventory_count.php?id=' . $id;
$lines = inventory_count_lines($connection, $id);
$posted = [];        // values typed in the form, shown again when they could not be saved
$line_errors = [];
$form_error = null;
$entries_saved = false;   // Complete Count: the typed figures were saved before a check stopped it

// Reads the typed values of every line; returns [values per line id, errors per line id].
$read_lines = static function (array $lines, array $input): array {
    $values = [];
    $errors = [];
    foreach ($lines as $line) {
        $key = (string) $line['id'];
        $counted = trim((string) ($input['counted'][$key] ?? ''));
        $condition = (string) ($input['condition'][$key] ?? '');
        $remarks = mb_substr(residents_collapse((string) ($input['remarks'][$key] ?? '')), 0, 300);
        if ($counted !== '' && (!preg_match('/^\d{1,7}$/', $counted) || (int) $counted > 1000000)) $errors[$key] = 'Enter a whole number from 0 to 1,000,000.';
        if ($condition !== '' && !array_key_exists($condition, inventory_conditions())) $errors[$key] = 'Select a condition.';
        if (mb_strlen($remarks) > 255) $errors[$key] = 'Remarks must not exceed 255 characters.';
        $values[$key] = ['counted' => $counted, 'condition' => $condition, 'remarks' => $remarks];
    }
    return [$values, $errors];
};
// Saves the typed values (only lines that changed). Called inside the transaction.
$save_lines = static function (PDO $connection, array $lines, array $values): int {
    $update = $connection->prepare('UPDATE inventory_count_lines SET counted_quantity = :counted, counted_condition = :condition, remarks = :remarks WHERE id = :id');
    $saved = 0;
    foreach ($lines as $line) {
        $value = $values[(string) $line['id']] ?? null;
        if ($value === null) continue;
        $counted = $value['counted'] === '' ? null : (int) $value['counted'];
        $condition = $value['condition'] === '' || $value['condition'] === $line['system_condition'] ? null : $value['condition'];
        $remarks = $value['remarks'] === '' ? null : $value['remarks'];
        if ($counted === ($line['counted_quantity'] === null ? null : (int) $line['counted_quantity']) && $condition === $line['counted_condition'] && $remarks === $line['remarks']) continue;
        $update->execute(['counted' => $counted, 'condition' => $condition, 'remarks' => $remarks, 'id' => $line['id']]);
        $saved++;
    }
    return $saved;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('inventory_error', 'Your session expired. Please try again.'); redirect($back); }
    if ($count['status'] !== 'in_progress') { flash('inventory_error', $count['reference_no'] . ' is ' . strtolower(inventory_count_statuses()[$count['status']] ?? $count['status']) . ' and can no longer be changed.'); redirect($back); }
    if (in_array($action, ['save', 'complete'], true)) {
        [$posted, $line_errors] = $read_lines($lines, $_POST);
        if ((string) ($_POST['form_updated_at'] ?? '') !== (string) $count['updated_at']) {
            $form_error = 'This count was saved or changed by someone else after you opened it. The latest figures are shown below; enter your changes again.';
            $posted = [];   // show the latest saved figures, never the stale ones
            $line_errors = [];
        }
        elseif ($line_errors !== []) $form_error = 'Please correct the highlighted items.';
    }
    if ($form_error === null) {
        try {
            $connection->beginTransaction();
            $locked = inventory_count_find($connection, $id, true);
            if ($locked === null || $locked['status'] !== 'in_progress') throw new RuntimeException('This count can no longer be changed. Reload the page to see its status.');
            $me = current_user()['id'];
            $touch = $connection->prepare('UPDATE inventory_counts SET updated_by = :user, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
            if ($action === 'save') {
                $saved = $save_lines($connection, $lines, $posted);
                $touch->execute(['user' => $me, 'id' => $id]);
                $connection->commit();
                $done = count(array_filter($posted, static fn (array $value): bool => $value['counted'] !== ''));
                flash('inventory_success', ($saved === 0 ? 'No changes to save. ' : 'Progress saved. ') . number_format($done) . ' of ' . number_format(count($lines)) . ' items counted.');
                redirect($back);
            } elseif ($action === 'complete') {
                $save_lines($connection, $lines, $posted);
                $entries_saved = true;
                $lines = inventory_count_lines($connection, $id);
                // Lock every item of the count, then re-read the lines with the locked figures.
                $connection->prepare('SELECT i.id FROM inventory_items i INNER JOIN inventory_count_lines ln ON ln.item_id = i.id WHERE ln.count_id = :count FOR UPDATE')->execute(['count' => $id]);
                $lines = inventory_count_lines($connection, $id);
                $active = array_values(array_filter($lines, static fn (array $line): bool => $line['archived_at'] === null));
                $missing = array_values(array_filter($active, static fn (array $line): bool => $line['counted_quantity'] === null));
                if ($missing !== []) throw new RuntimeException(count($missing) . ' item' . (count($missing) === 1 ? ' is' : 's are') . ' not counted yet (' . implode(', ', array_slice(array_column($missing, 'item_code'), 0, 8)) . (count($missing) > 8 ? ', …' : '') . '). Enter 0 for an item that was not found. Your entries were saved.');
                $changed = array_values(array_filter($active, 'inventory_count_line_changed'));
                if ($changed !== []) throw new RuntimeException(count($changed) . ' item' . (count($changed) === 1 ? ' was' : 's were') . ' issued, lent or edited after the count started (' . implode(', ', array_slice(array_column($changed, 'item_code'), 0, 8)) . (count($changed) > 8 ? ', …' : '') . '). Select Refresh Changed Items, count them again, then complete the count. Your entries were saved.');
                $borrowed_out = static function (int $item_id) use ($connection): int { return inventory_borrowing_ready($connection) ? inventory_borrowed_out($connection, $item_id) : 0; };
                $set_item = $connection->prepare('UPDATE inventory_items SET quantity = :quantity, status = :status, item_condition = :condition, updated_by = :user WHERE id = :id');
                $mark = $connection->prepare('UPDATE inventory_count_lines SET adjusted = 1 WHERE id = :id');
                $adjustments = [];
                foreach ($active as $line) {
                    $counted = (int) $line['counted_quantity'];
                    $difference = $counted - (int) $line['system_quantity'];
                    $condition = $line['counted_condition'] ?? $line['system_condition'];
                    if ($difference === 0 && $condition === $line['system_condition']) continue;
                    $item = inventory_find($connection, (int) $line['item_id']);
                    $status = inventory_status_after($item, $counted, $borrowed_out((int) $line['item_id']));
                    $set_item->execute(['quantity' => $counted, 'status' => $status, 'condition' => $condition, 'user' => $me, 'id' => $line['item_id']]);
                    $note = 'Physical count ' . $locked['reference_no'] . ' (' . inventory_format_date($locked['count_date']) . '): system ' . number_format((int) $line['system_quantity']) . ', counted ' . number_format($counted)
                        . ($condition !== $line['system_condition'] ? '; condition ' . strtolower(inventory_conditions()[$line['system_condition']] ?? '') . ' to ' . strtolower(inventory_conditions()[$condition] ?? '') : '')
                        . ($line['remarks'] ? ' — ' . $line['remarks'] : '');
                    if ($difference !== 0 || $status !== $item['status']) inventory_log_movement($connection, (int) $line['item_id'], 'adjusted', $difference, $counted, mb_strimwidth($note, 0, 255, '…'), $status !== $item['status'] ? (string) $item['status'] : null, $status !== $item['status'] ? $status : null);
                    $mark->execute(['id' => $line['id']]);
                    $adjustments[] = ['item_code' => $line['item_code'], 'system' => (int) $line['system_quantity'], 'counted' => $counted] + ($condition !== $line['system_condition'] ? ['condition_from' => $line['system_condition'], 'condition_to' => $condition] : []);
                }
                $summary = inventory_count_summary($active);
                $connection->prepare("UPDATE inventory_counts SET status = 'completed', completed_by = :user, completed_at = NOW(), updated_by = :updater, updated_at = CURRENT_TIMESTAMP WHERE id = :id")->execute(['user' => $me, 'updater' => $me, 'id' => $id]);
                inventory_count_audit($connection, $id, 'inventory_count_completed', ['reference' => $locked['reference_no'], 'items' => count($active), 'matched' => $summary['matched'], 'short_items' => $summary['short_items'], 'short_value' => round($summary['short_value'], 2), 'over_items' => $summary['over_items'], 'over_value' => round($summary['over_value'], 2), 'adjustments' => array_slice($adjustments, 0, 200)]);
                $result = number_format(count($active)) . ' items counted on ' . inventory_format_date($locked['count_date']) . ': '
                    . ($summary['short_items'] + $summary['over_items'] === 0 ? 'every quantity matched the system' : number_format($summary['short_items']) . ' short' . ($summary['short_value'] > 0 ? ' (' . inventory_money($summary['short_value']) . ')' : '') . ', ' . number_format($summary['over_items']) . ' over')
                    . ($summary['condition_changes'] > 0 ? ', ' . number_format($summary['condition_changes']) . ' condition change' . ($summary['condition_changes'] === 1 ? '' : 's') : '') . '.';
                inventory_count_notify($connection, $id, 'inventory_count_completed', 'Physical count ' . $locked['reference_no'] . ' completed', $result . ' The item records were updated.');
                $connection->commit();
                flash('inventory_success', $locked['reference_no'] . ' completed. ' . $result . ($adjustments === [] ? '' : ' ' . number_format(count($adjustments)) . ' item record' . (count($adjustments) === 1 ? ' was' : 's were') . ' updated.'));
                redirect($back);
            } elseif ($action === 'refresh') {
                $changed = array_values(array_filter($lines, static fn (array $line): bool => $line['archived_at'] === null && inventory_count_line_changed($line)));
                $refresh = $connection->prepare('UPDATE inventory_count_lines SET system_quantity = :quantity, borrowed_out = :borrowed, system_condition = :condition, counted_quantity = NULL, counted_condition = NULL WHERE id = :id');
                foreach ($changed as $line) {
                    $item = inventory_find($connection, (int) $line['item_id'], true);
                    $refresh->execute(['quantity' => $item['quantity'], 'borrowed' => inventory_borrowing_ready($connection) ? inventory_borrowed_out($connection, (int) $item['id']) : 0, 'condition' => $item['item_condition'], 'id' => $line['id']]);
                }
                $touch->execute(['user' => $me, 'id' => $id]);
                if ($changed !== []) inventory_count_audit($connection, $id, 'inventory_count_refreshed', ['reference' => $locked['reference_no'], 'items' => array_column($changed, 'item_code')]);
                $connection->commit();
                flash('inventory_success', $changed === [] ? 'No item changed since the count started.' : number_format(count($changed)) . ' item' . (count($changed) === 1 ? '' : 's') . ' refreshed (' . implode(', ', array_slice(array_column($changed, 'item_code'), 0, 8)) . (count($changed) > 8 ? ', …' : '') . '). Count ' . (count($changed) === 1 ? 'it' : 'them') . ' again.');
                redirect($back);
            } elseif ($action === 'cancel') {
                $reason = mb_substr(residents_collapse((string) ($_POST['reason'] ?? '')), 0, 300);
                if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) throw new RuntimeException('Enter a reason of 5 to 255 characters to cancel the count.');
                $connection->prepare("UPDATE inventory_counts SET status = 'cancelled', cancelled_by = :user, cancelled_at = NOW(), cancel_reason = :reason, updated_by = :updater, updated_at = CURRENT_TIMESTAMP WHERE id = :id")->execute(['user' => $me, 'reason' => $reason, 'updater' => $me, 'id' => $id]);
                inventory_count_audit($connection, $id, 'inventory_count_cancelled', ['reference' => $locked['reference_no'], 'reason' => $reason]);
                $connection->commit();
                flash('inventory_success', $locked['reference_no'] . ' was cancelled. No item was changed; the count stays in the list.');
                redirect('inventory_counts.php');
            } else {
                throw new RuntimeException('This action is not available.');
            }
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = 'The count could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            // Entries typed before Complete Count are kept even when the count cannot be completed yet.
            if ($connection->inTransaction()) {
                if ($entries_saved) {
                    $connection->prepare('UPDATE inventory_counts SET updated_by = :user, updated_at = CURRENT_TIMESTAMP WHERE id = :id')->execute(['user' => current_user()['id'], 'id' => $id]);
                    $connection->commit();
                    flash('inventory_error', $exception->getMessage());
                    redirect($back);
                }
                $connection->rollBack();
            }
            flash('inventory_error', $exception->getMessage());
            redirect($back);
        }
    }
    $count = inventory_count_find($connection, $id);
}

$editable = $count['status'] === 'in_progress';
$summary = inventory_count_summary($lines);
$changed_lines = $editable ? array_values(array_filter($lines, static fn (array $line): bool => $line['archived_at'] === null && inventory_count_line_changed($line))) : [];
$archived_lines = array_values(array_filter($lines, static fn (array $line): bool => $line['archived_at'] !== null && (int) $line['adjusted'] === 0));
$value_of = static function (array $line, string $field) use ($posted): string {
    $key = (string) $line['id'];
    if (isset($posted[$key])) return (string) $posted[$key][$field];
    return match ($field) { 'counted' => $line['counted_quantity'] === null ? '' : (string) $line['counted_quantity'], 'condition' => (string) ($line['counted_condition'] ?? ''), default => (string) ($line['remarks'] ?? '') };
};
$difference_label = static function (?int $difference): string {
    if ($difference === null) return '—';
    return $difference === 0 ? '0' : ($difference > 0 ? '+' : '−') . number_format(abs($difference));
};
$groups = [];
foreach ($lines as $line) $groups[$line['location_name']][] = $line;
$page_title = 'Physical Count ' . $count['reference_no']; $active_page = 'inventory';
$page_styles = ['assets/css/inventory.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<?php if ($success = flash('inventory_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($failure = flash('inventory_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
<article class="dashboard-panel resident-detail">
    <div class="page-heading">
        <div>
            <?php if ($editable): ?>
                <a class="announcement-back" href="inventory_counts.php" data-form-confirm="custom" data-dialog-heading="Leave this count?" data-dialog-message="Figures you typed since the last Save Progress will be lost. Saved progress is kept." data-dialog-confirm="Leave Count" data-dialog-dismiss="Continue Editing" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back to Physical Count</a>
            <?php else: ?>
                <a class="announcement-back" href="inventory_counts.php"><span aria-hidden="true">&larr;</span> Back to Physical Count</a>
            <?php endif; ?>
            <span class="eyebrow"><?= e($count['reference_no']) ?> · Physical Count</span>
            <h1>Count of <?= e(inventory_format_date($count['count_date'])) ?></h1>
            <p><?= inventory_count_badge((string) $count['status']) ?> <span class="resident-detail-meta"><?= e(inventory_count_scope($connection, $count)) ?> · started by <?= e($count['created_by_name'] ?: 'Unavailable account') ?></span></p>
        </div>
        <div class="resident-detail-actions">
            <a class="btn btn-light resident-action-btn" href="inventory_count_print.php?id=<?= e((string) $id) ?>" target="_blank" rel="noopener"><?= $editable ? 'Print Count Sheet' : 'Print Report' ?></a>
            <?php if ($editable): ?>
                <form method="post" action="inventory_count.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $id) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="reason" value="">
                    <button class="btn btn-outline-danger" type="submit" data-form-confirm="custom" data-dialog-heading="Cancel this physical count?" data-dialog-message="No item will be changed. The count stays in the list as Cancelled, with your reason." data-dialog-reason="Reason for cancelling" data-dialog-confirm="Cancel Count" data-dialog-dismiss="Keep Counting" data-dialog-danger="true">Cancel Count</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($count['status'] === 'cancelled'): ?><p class="dashboard-status warning" role="status">Cancelled on <?= e(inventory_format_date($count['cancelled_at'])) ?> by <?= e($count['cancelled_by_name'] ?: 'Unavailable account') ?>: <?= e((string) $count['cancel_reason']) ?>. No item was changed.</p><?php endif; ?>
    <?php if ($count['status'] === 'completed'): ?><p class="dashboard-status inventory-count-done" role="status">Completed on <?= e(inventory_format_date($count['completed_at'])) ?> by <?= e($count['completed_by_name'] ?: 'Unavailable account') ?>. Every item below was set to the quantity and condition counted; each change is in the item's movement history.</p><?php endif; ?>
    <?php if ($count['remarks']): ?><p class="resident-static">Remarks: <?= e($count['remarks']) ?></p><?php endif; ?>

    <div class="inventory-cards inventory-count-cards" role="list">
        <div class="inventory-card tone-total" role="listitem"><span class="inventory-card-count" data-count-progress><?= e(number_format($summary['counted'])) ?> / <?= e(number_format($summary['items'])) ?></span><span class="inventory-card-label">Counted</span></div>
        <div class="inventory-card tone-active" role="listitem"><span class="inventory-card-count"><?= e(number_format($summary['matched'])) ?></span><span class="inventory-card-label">Matched</span></div>
        <div class="inventory-card tone-deceased" role="listitem"><span class="inventory-card-count"><?= e(number_format($summary['short_items'])) ?></span><span class="inventory-card-label">Short<?= $summary['short_value'] > 0 ? ' · ' . e(inventory_money($summary['short_value'])) : '' ?></span></div>
        <div class="inventory-card tone-moved" role="listitem"><span class="inventory-card-count"><?= e(number_format($summary['over_items'])) ?></span><span class="inventory-card-label">Over<?= $summary['over_value'] > 0 ? ' · ' . e(inventory_money($summary['over_value'])) : '' ?></span></div>
        <div class="inventory-card tone-pending" role="listitem"><span class="inventory-card-count"><?= e(number_format($summary['condition_changes'])) ?></span><span class="inventory-card-label">Condition changes</span></div>
    </div>
    <?php if ($editable): ?><p class="resident-static inventory-form-note">Figures above are as last saved.</p><?php endif; ?>

    <?php if ($changed_lines !== []): ?>
        <div class="dashboard-status warning inventory-count-open" role="status">
            <div><strong><?= e((string) count($changed_lines)) ?> item<?= count($changed_lines) === 1 ? ' was' : 's were' ?> issued, lent or edited after the count started</strong> (<?= e(implode(', ', array_slice(array_column($changed_lines, 'item_code'), 0, 8))) ?><?= count($changed_lines) > 8 ? ', …' : '' ?>). Refresh them to use the current system figures, then count them again.</div>
            <form method="post" action="inventory_count.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $id) ?>"><input type="hidden" name="action" value="refresh"><button class="btn btn-sm btn-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Refresh changed items?" data-dialog-message="These items will use their current quantity and condition, and their counted figures are cleared so they can be counted again. Figures you typed but did not save will be lost." data-dialog-confirm="Refresh Items" data-dialog-dismiss="Cancel">Refresh Changed Items</button></form>
        </div>
    <?php endif; ?>
    <?php if ($archived_lines !== []): ?><p class="resident-static inventory-form-note"><?= e((string) count($archived_lines)) ?> item<?= count($archived_lines) === 1 ? ' was' : 's were' ?> archived after the count started (<?= e(implode(', ', array_column($archived_lines, 'item_code'))) ?>) and <?= count($archived_lines) === 1 ? 'is' : 'are' ?> not adjusted.</p><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php endif; ?>

    <?php if ($editable): ?><form method="post" action="inventory_count.php" data-count-form>
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $id) ?>"><input type="hidden" name="form_updated_at" value="<?= e((string) $count['updated_at']) ?>">
        <p class="resident-static inventory-form-note">System = quantity on hand when the count started (pieces lent out are not on the shelf and are shown separately). Enter what you find; enter 0 for an item that is missing. Change the condition only if it differs.</p>
    <?php endif; ?>
    <div class="inventory-count-wrap">
        <table class="resident-table inventory-count-table">
            <thead><tr><th scope="col">Item</th><th scope="col" class="num">System</th><th scope="col" class="num">Counted</th><th scope="col" class="num">Difference</th><?php if (!$editable): ?><th scope="col" class="num">Value</th><?php endif; ?><th scope="col">Condition</th><th scope="col">Remarks</th></tr></thead>
            <?php foreach ($groups as $location => $group): ?>
                <tbody>
                    <tr class="inventory-count-group"><th colspan="<?= $editable ? 6 : 7 ?>" scope="colgroup"><?= e($location) ?> <span>(<?= e((string) count($group)) ?>)</span></th></tr>
                    <?php foreach ($group as $line):
                        $key = (string) $line['id'];
                        $counted_value = $value_of($line, 'counted');
                        $difference = $counted_value === '' ? null : (int) $counted_value - (int) $line['system_quantity'];
                        $error = $line_errors[$key] ?? null;
                        $archived = $line['archived_at'] !== null;
                        $changed = $editable && !$archived && inventory_count_line_changed($line); ?>
                        <tr class="<?= $difference !== null && $difference !== 0 ? 'inventory-row-attention' : '' ?>" data-count-line data-system="<?= e((string) (int) $line['system_quantity']) ?>">
                            <td data-label="Item"><strong><?= e($line['item_code']) ?></strong> <?= e($line['name']) ?><span class="inventory-sub"><?= e($line['category_name']) ?> · <?= e(inventory_types()[$line['item_type']] ?? '') ?><?= $archived ? ' · Archived during the count' : '' ?><?= $changed ? ' · Changed in the system: now ' . e(number_format((int) $line['current_quantity'])) . ' ' . e($line['unit']) : '' ?></span></td>
                            <td data-label="System" class="num"><?= e(number_format((int) $line['system_quantity']) . ' ' . $line['unit']) ?><?php if ((int) $line['borrowed_out'] > 0): ?><span class="inventory-sub">+<?= e(number_format((int) $line['borrowed_out'])) ?> lent out</span><?php endif; ?></td>
                            <td data-label="Counted" class="num">
                                <?php if ($editable && !$archived): ?>
                                    <label class="visually-hidden" for="counted-<?= e($key) ?>">Counted <?= e($line['item_code']) ?></label>
                                    <input class="form-control inventory-count-input<?= $error ? ' is-invalid' : '' ?>" type="number" inputmode="numeric" min="0" max="1000000" step="1" id="counted-<?= e($key) ?>" name="counted[<?= e($key) ?>]" value="<?= e($counted_value) ?>" data-count-input>
                                    <?php if ($error): ?><div class="invalid-feedback"><?= e($error) ?></div><?php endif; ?>
                                <?php else: ?>
                                    <?= $counted_value === '' ? '<span class="activity-detail-muted">Not counted</span>' : e(number_format((int) $counted_value) . ' ' . $line['unit']) ?>
                                <?php endif; ?>
                            </td>
                            <td data-label="Difference" class="num inventory-change <?= $difference !== null && $difference > 0 ? 'is-up' : ($difference !== null && $difference < 0 ? 'is-down' : '') ?>" data-count-diff><?= e($difference_label($difference)) ?></td>
                            <?php if (!$editable): ?><td data-label="Value" class="num"><?= $difference !== null && $difference !== 0 && $line['unit_cost'] !== null ? e(($difference < 0 ? '−' : '+') . inventory_money(abs($difference) * (float) $line['unit_cost'])) : '<span class="activity-detail-muted">—</span>' ?></td><?php endif; ?>
                            <td data-label="Condition">
                                <?php if ($editable && !$archived): ?>
                                    <label class="visually-hidden" for="condition-<?= e($key) ?>">Condition found, <?= e($line['item_code']) ?></label>
                                    <select class="form-select inventory-count-select" id="condition-<?= e($key) ?>" name="condition[<?= e($key) ?>]">
                                        <option value="">Same (<?= e(inventory_conditions()[$line['system_condition']] ?? '') ?>)</option>
                                        <?php foreach (inventory_conditions() as $condition => $label): if ($condition === $line['system_condition']) continue; ?><option value="<?= e($condition) ?>" <?= $value_of($line, 'condition') === $condition ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                                    </select>
                                <?php else:
                                    $found = $line['counted_condition'] ?? null; ?>
                                    <?= e(inventory_conditions()[$line['system_condition']] ?? '') ?><?= $found !== null && $found !== $line['system_condition'] ? ' → <strong>' . e(inventory_conditions()[$found] ?? '') . '</strong>' : '' ?>
                                <?php endif; ?>
                            </td>
                            <td data-label="Remarks">
                                <?php if ($editable && !$archived): ?>
                                    <label class="visually-hidden" for="remarks-<?= e($key) ?>">Remarks, <?= e($line['item_code']) ?></label>
                                    <input class="form-control inventory-count-remarks" id="remarks-<?= e($key) ?>" name="remarks[<?= e($key) ?>]" maxlength="255" value="<?= e($value_of($line, 'remarks')) ?>" placeholder="e.g. 2 broken">
                                <?php else: ?>
                                    <?= $line['remarks'] ? e($line['remarks']) : '<span class="activity-detail-muted">—</span>' ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            <?php endforeach; ?>
        </table>
    </div>
    <?php if ($editable): ?>
        <div class="form-actions">
            <button class="btn btn-light resident-action-btn" type="submit" name="action" value="save">Save Progress</button>
            <button class="btn btn-primary" type="submit" name="action" value="complete" data-form-confirm="custom" data-dialog-heading="Complete this physical count?" data-dialog-message="Every item will be set to the quantity and condition you counted, and each change is recorded in its movement history. The count can no longer be changed afterwards." data-dialog-confirm="Complete Count" data-dialog-dismiss="Continue Editing">Complete Count</button>
        </div>
    </form><?php endif; ?>
</article>
<?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/inventory.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/inventory.js')) ?>"></script>
