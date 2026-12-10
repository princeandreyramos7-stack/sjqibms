<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();

// Physical Count: the list of counts and Start Physical Count. The Treasurer (Supplies and Property Officer) or the
// System Administrator starts a count for a scope; the items' quantity on hand is copied into the count, then the counted
// figures are entered on inventory_count.php. Medical items are never counted here. One count can be in progress at a time.
$ready = inventory_counts_ready($connection);
$medical = $ready ? inventory_medical_category_id($connection) : null;
$values = ['count_date' => date('Y-m-d'), 'item_type' => '', 'category_id' => '', 'location_id' => '', 'remarks' => ''];
$errors = [];
$form_error = null;

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $values = [
        'count_date' => trim((string) ($_POST['count_date'] ?? '')),
        'item_type' => (string) ($_POST['item_type'] ?? ''),
        'category_id' => (string) ($_POST['category_id'] ?? ''),
        'location_id' => (string) ($_POST['location_id'] ?? ''),
        'remarks' => mb_substr(residents_collapse((string) ($_POST['remarks'] ?? '')), 0, 600),
    ];
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    $date = inventory_valid_date($values['count_date']);
    if ($date === null) $errors['count_date'] = 'Enter the date of the count.';
    elseif ($values['count_date'] > date('Y-m-d')) $errors['count_date'] = 'The count date cannot be in the future.';
    if ($values['item_type'] !== '' && !array_key_exists($values['item_type'], inventory_types())) $errors['item_type'] = 'Select a type.';
    $scope = ['category_id' => null, 'location_id' => null];
    foreach (['category_id' => ['inventory_categories', 'category'], 'location_id' => ['inventory_locations', 'location']] as $field => [$table, $label]) {
        if ($values[$field] === '') continue;
        $id = filter_var($values[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $check = $connection->prepare("SELECT 1 FROM $table WHERE id = :id AND is_active = 1");
        $check->execute(['id' => $id ?: 0]);
        if (!$id || !$check->fetchColumn() || ($field === 'category_id' && $id === $medical)) $errors[$field] = "Select a $label.";
        else $scope[$field] = $id;
    }
    if (mb_strlen($values['remarks']) > 500) $errors['remarks'] = 'Remarks must not exceed 500 characters.';

    if ($form_error === null && $errors === []) {
        // Items in the scope: not archived, never Medical.
        $where = ['i.archived_at IS NULL'];
        $params = [];
        if ($medical !== null) { $where[] = 'i.category_id <> :medical'; $params['medical'] = $medical; }
        if ($values['item_type'] !== '') { $where[] = 'i.item_type = :type'; $params['type'] = $values['item_type']; }
        if ($scope['category_id'] !== null) { $where[] = 'i.category_id = :category'; $params['category'] = $scope['category_id']; }
        if ($scope['location_id'] !== null) { $where[] = 'i.location_id = :location'; $params['location'] = $scope['location_id']; }
        $borrowed = inventory_borrowing_ready($connection) ? '(SELECT COALESCE(SUM(b.quantity), 0) FROM inventory_borrow_records b WHERE b.item_id = i.id AND b.actual_return_date IS NULL)' : '0';
        try {
            $connection->beginTransaction();
            if (inventory_count_open($connection) !== null) throw new RuntimeException('A physical count is already in progress. Complete or cancel it before starting another.');
            $count = $connection->prepare('SELECT COUNT(*) FROM inventory_items i WHERE ' . implode(' AND ', $where));
            $count->execute($params);
            $items = (int) $count->fetchColumn();
            if ($items === 0) throw new RuntimeException('No items match this scope. Choose another type, category or location.');
            if ($items > inventory_count_max_items()) throw new RuntimeException('This scope has ' . number_format($items) . ' items; one count can hold up to ' . number_format(inventory_count_max_items()) . '. Count per category or location instead.');
            $year = (int) substr($values['count_date'], 0, 4);
            [$reference, $sequence] = inventory_next_count_reference($connection, $year);
            $connection->prepare('INSERT INTO inventory_counts (reference_no, ref_year, ref_seq, count_date, item_type, category_id, location_id, remarks, created_by, updated_by) VALUES (:reference, :year, :sequence, :date, :type, :category, :location, :remarks, :user, :updater)')
                ->execute(['reference' => $reference, 'year' => $year, 'sequence' => $sequence, 'date' => $values['count_date'], 'type' => $values['item_type'] !== '' ? $values['item_type'] : null, 'category' => $scope['category_id'], 'location' => $scope['location_id'], 'remarks' => $values['remarks'] !== '' ? $values['remarks'] : null, 'user' => current_user()['id'], 'updater' => current_user()['id']]);
            $count_id = (int) $connection->lastInsertId();
            $connection->prepare("INSERT INTO inventory_count_lines (count_id, item_id, system_quantity, borrowed_out, system_condition) SELECT :count, i.id, i.quantity, $borrowed, i.item_condition FROM inventory_items i WHERE " . implode(' AND ', $where))
                ->execute(['count' => $count_id] + $params);
            inventory_count_audit($connection, $count_id, 'inventory_count_started', ['reference' => $reference, 'count_date' => $values['count_date'], 'items' => $items]);
            $connection->commit();
            flash('inventory_success', $reference . ' started with ' . number_format($items) . ' item' . ($items === 1 ? '' : 's') . '. Enter what you count, select Save Progress as you go, then Complete Count.');
            redirect('inventory_count.php?id=' . $count_id);
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = ($exception->errorInfo[1] ?? 0) === 1062 ? 'A physical count is already in progress. Complete or cancel it before starting another.' : 'The count could not be started. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getMessage();
        }
    }
}

// Counts, newest first, with their progress.
$per_page = 25;
$records = [];
$total = 0;
$page = 1;
$total_pages = 1;
$open = null;
if ($ready) {
    $open = inventory_count_open($connection);
    $total = (int) $connection->query('SELECT COUNT(*) FROM inventory_counts')->fetchColumn();
    $total_pages = max(1, (int) ceil($total / $per_page));
    $page = max(1, min($total_pages, (int) ($_GET['page'] ?? 1)));
    $statement = $connection->prepare('SELECT c.*, u.name AS created_by_name, COUNT(ln.id) AS items, COALESCE(SUM(ln.counted_quantity IS NOT NULL), 0) AS counted, COALESCE(SUM(ln.counted_quantity IS NOT NULL AND ln.counted_quantity <> ln.system_quantity), 0) AS differences FROM inventory_counts c LEFT JOIN inventory_count_lines ln ON ln.count_id = c.id LEFT JOIN users u ON u.id = c.created_by GROUP BY c.id ORDER BY c.id DESC LIMIT :limit OFFSET :offset');
    $statement->bindValue('limit', $per_page, PDO::PARAM_INT);
    $statement->bindValue('offset', ($page - 1) * $per_page, PDO::PARAM_INT);
    $statement->execute();
    $records = $statement->fetchAll();
}
$categories = $ready ? array_values(array_filter(inventory_list($connection, 'categories'), static fn (array $row): bool => (int) $row['id'] !== $medical)) : [];
$locations = $ready ? inventory_list($connection, 'locations') : [];
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback">' . e($errors[$field]) . '</div>' : '';
$select = static function (string $name, array $options, string $selected, string $all, string $label) use ($field_class): string {
    $html = '<select class="form-select' . $field_class($name) . '" id="' . e($name) . '" name="' . e($name) . '" data-summary-label="' . e($label) . '"><option value="">' . e($all) . '</option>';
    foreach ($options as $value => $text) $html .= '<option value="' . e((string) $value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . e((string) $text) . '</option>';
    return $html . '</select>';
};
$page_title = 'Physical Count'; $active_page = 'inventory';
$page_styles = ['assets/css/inventory.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <a class="announcement-back" href="inventory.php"><span aria-hidden="true">&larr;</span> Back to Inventory</a>
    <div class="page-heading"><div><h1>Physical Count</h1><p>Count the barangay's property and supplies and compare them with the system. Completing a count sets each item to what was counted. Medical items are not part of a count.</p></div></div>
    <?php if ($success = flash('inventory_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('inventory_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">Physical Count needs its database tables first (migration 20261209_inventory_physical_count.sql). No records have been changed.</div>
    <?php else: ?>
        <?php if ($open !== null): ?>
            <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php endif; ?>
            <div class="dashboard-status inventory-count-open" role="status">
                <div><strong><?= e($open['reference_no']) ?> is in progress</strong> — counted on <?= e(inventory_format_date($open['count_date'])) ?>, started by <?= e($open['created_by_name'] ?: 'Unavailable account') ?>. Complete or cancel it before starting another count.</div>
                <a class="btn btn-primary btn-sm" href="inventory_count.php?id=<?= e((string) $open['id']) ?>">Continue Count</a>
            </div>
        <?php else: ?>
            <section class="dashboard-panel resident-form-panel">
                <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
                <form method="post" action="inventory_counts.php">
                    <?= csrf_field() ?>
                    <fieldset class="resident-section">
                        <legend>Start Physical Count</legend>
                        <p class="resident-static inventory-form-note">Leave Type, Category and Location as "All" for the year-end count of everything, or choose them to count one room or one kind of item.</p>
                        <div class="resident-grid">
                            <div><label class="form-label" for="count_date">Count date <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('count_date') ?>" type="date" id="count_date" name="count_date" max="<?= e(date('Y-m-d')) ?>" value="<?= e($values['count_date']) ?>" required data-summary-label="Count date"><?= $field_error('count_date') ?></div>
                            <div><label class="form-label" for="item_type">Type</label><?= $select('item_type', inventory_types(), $values['item_type'], 'All types', 'Type') ?><?= $field_error('item_type') ?></div>
                            <div><label class="form-label" for="category_id">Category</label><?= $select('category_id', array_column($categories, 'name', 'id'), $values['category_id'], 'All categories (except Medical)', 'Category') ?><?= $field_error('category_id') ?></div>
                            <div><label class="form-label" for="location_id">Location</label><?= $select('location_id', array_column($locations, 'name', 'id'), $values['location_id'], 'All locations', 'Location') ?><?= $field_error('location_id') ?></div>
                            <div class="resident-grid-full"><label class="form-label" for="remarks">Remarks <span class="activity-detail-muted">(optional)</span></label><input class="form-control<?= $field_class('remarks') ?>" id="remarks" name="remarks" maxlength="500" value="<?= e($values['remarks']) ?>" placeholder="e.g. Year-end physical count, with Kagawad Santos as witness" data-summary-label="Remarks"><?= $field_error('remarks') ?></div>
                        </div>
                    </fieldset>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="Start this physical count?" data-dialog-message="The items in this scope are listed with their quantity on hand now. Nothing changes in the inventory until the count is completed." data-dialog-confirm="Start Count" data-dialog-dismiss="Cancel">Start Physical Count</button>
                    </div>
                </form>
            </section>
        <?php endif; ?>

        <section class="dashboard-panel resident-list-panel">
            <h2 class="inventory-count-heading">Counts</h2>
            <?php if ($records === []): ?>
                <div class="dashboard-empty-state">No physical count has been recorded yet.</div>
            <?php else: ?>
                <p class="activity-history-meta">Showing <?= e((string) (($page - 1) * $per_page + 1)) ?>–<?= e((string) min($total, $page * $per_page)) ?> of <?= e((string) $total) ?> count<?= $total === 1 ? '' : 's' ?></p>
                <div class="resident-table-wrap">
                    <table class="resident-table inventory-table">
                        <thead><tr><th scope="col">Reference</th><th scope="col">Count date</th><th scope="col">Scope</th><th scope="col">Counted</th><th scope="col">Differences</th><th scope="col">Status</th><th scope="col" class="inventory-actions-head">Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($records as $row): ?>
                            <tr>
                                <td class="resident-name"><?= e($row['reference_no']) ?></td>
                                <td><?= e(inventory_format_date($row['count_date'])) ?><span class="inventory-sub"><?= e($row['created_by_name'] ?: 'Unavailable account') ?></span></td>
                                <td><?= e(inventory_count_scope($connection, $row)) ?></td>
                                <td><?= e(number_format((int) $row['counted']) . ' of ' . number_format((int) $row['items'])) ?></td>
                                <td><?= $row['status'] === 'cancelled' ? '<span class="activity-detail-muted">—</span>' : e(number_format((int) $row['differences'])) ?></td>
                                <td><?= inventory_count_badge((string) $row['status']) ?></td>
                                <td><div class="management-actions inventory-actions"><a class="btn btn-sm btn-outline-primary" href="inventory_count.php?id=<?= e((string) $row['id']) ?>"><?= $row['status'] === 'in_progress' ? 'Continue' : 'View' ?></a><a class="btn btn-sm btn-outline-secondary" href="inventory_count_print.php?id=<?= e((string) $row['id']) ?>" target="_blank" rel="noopener">Print</a></div></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <ul class="resident-cards">
                    <?php foreach ($records as $row): ?>
                        <li class="resident-card">
                            <div class="resident-card-top"><strong><?= e($row['reference_no']) ?></strong><?= inventory_count_badge((string) $row['status']) ?></div>
                            <p><?= e(inventory_format_date($row['count_date'])) ?> · <?= e(inventory_count_scope($connection, $row)) ?></p>
                            <p><?= e(number_format((int) $row['counted']) . ' of ' . number_format((int) $row['items'])) ?> counted<?= $row['status'] !== 'cancelled' ? ' · ' . e(number_format((int) $row['differences'])) . ' with differences' : '' ?></p>
                            <div class="management-actions"><a class="btn btn-sm btn-outline-primary" href="inventory_count.php?id=<?= e((string) $row['id']) ?>"><?= $row['status'] === 'in_progress' ? 'Continue' : 'View' ?></a><a class="btn btn-sm btn-outline-secondary" href="inventory_count_print.php?id=<?= e((string) $row['id']) ?>" target="_blank" rel="noopener">Print</a></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($total_pages > 1): ?>
                    <nav class="activity-pagination" aria-label="Physical count pagination">
                        <?php if ($page > 1): ?><a class="activity-page-btn" href="inventory_counts.php?page=<?= e((string) ($page - 1)) ?>">&larr; Previous</a><?php else: ?><span class="activity-page-btn is-disabled" aria-disabled="true">&larr; Previous</span><?php endif; ?>
                        <span class="activity-page-info">Page <?= e((string) $page) ?> of <?= e((string) $total_pages) ?></span>
                        <?php if ($page < $total_pages): ?><a class="activity-page-btn" href="inventory_counts.php?page=<?= e((string) ($page + 1)) ?>">Next &rarr;</a><?php else: ?><span class="activity-page-btn is-disabled" aria-disabled="true">Next &rarr;</span><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
