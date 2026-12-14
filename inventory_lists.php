<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();
if (!inventory_ready($connection)) { flash('inventory_error', 'Inventory needs its database tables first.'); redirect('inventory.php'); }

// Categories and Locations used by inventory items. Entries are renamed or deactivated, never deleted, so existing
// items always keep their category and location.
$tab = ($_GET['tab'] ?? $_POST['tab'] ?? 'categories') === 'locations' ? 'locations' : 'categories';
$table = $tab === 'locations' ? 'inventory_locations' : 'inventory_categories';
$column = $tab === 'locations' ? 'location_id' : 'category_id';
$singular = $tab === 'locations' ? 'location' : 'category';
$max = $tab === 'locations' ? 120 : 80;
$edit_id = filter_var($_GET['edit'] ?? $_POST['edit_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
// Treasurer: the Medical category is kept by the System Administrator (not listed, renamed or deactivated here).
$hidden_category = $tab === 'categories' && inventory_hide_medical() ? inventory_medical_category_id($connection) : null;
if ($hidden_category !== null && $edit_id === $hidden_category) { http_response_code(404); exit('Category not found.'); }
// Categories also say what kind of items they hold (migration 20261213_inventory_category_type), which the item form's
// Type follows; '' = both kinds (e.g. Medical), so the item form asks.
$kinds_on = $tab === 'categories' && inventory_category_types_ready($connection);
$errors = [];
$form_error = null;
$name_input = '';
$kind_input = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('inventory_error', 'Your session expired. Please try again.'); redirect('inventory_lists.php?tab=' . $tab); }
    try {
        if ($action === 'save') {
            $name_input = residents_collapse((string) ($_POST['name'] ?? ''));
            $kind_input = (string) ($_POST['item_type'] ?? '');
            if ($kinds_on && !array_key_exists($kind_input, inventory_category_kinds())) $errors['item_type'] = 'Choose what kind of items this category holds.';
            $kind = $kinds_on ? ($kind_input === '' ? null : $kind_input) : null;
            if (mb_strlen($name_input) < 2 || mb_strlen($name_input) > $max || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\s&.,\'()\/\-]*$/u', $name_input)) $errors['name'] = "Enter a $singular name of 2 to $max characters.";
            if ($errors === []) {
                if ($edit_id) {
                    if ($kinds_on) $connection->prepare("UPDATE $table SET name = :name, item_type = :kind WHERE id = :id")->execute(['name' => $name_input, 'kind' => $kind, 'id' => $edit_id]);
                    else $connection->prepare("UPDATE $table SET name = :name WHERE id = :id")->execute(['name' => $name_input, 'id' => $edit_id]);
                    residents_audit($connection, 'inventory_list', $edit_id, "inventory_{$singular}_updated", ['name' => $name_input] + ($kinds_on ? ['kind' => inventory_category_kinds()[$kind_input]] : []));
                    flash('inventory_success', $kinds_on ? 'Category saved. Items already in it keep their own type; new items follow the category.' : ucfirst($singular) . ' renamed. Items using it show the new name.');
                } else {
                    if ($kinds_on) $connection->prepare("INSERT INTO $table (name, item_type, created_by) VALUES (:name, :kind, :user)")->execute(['name' => $name_input, 'kind' => $kind, 'user' => current_user()['id']]);
                    else $connection->prepare("INSERT INTO $table (name, created_by) VALUES (:name, :user)")->execute(['name' => $name_input, 'user' => current_user()['id']]);
                    residents_audit($connection, 'inventory_list', (int) $connection->lastInsertId(), "inventory_{$singular}_created", ['name' => $name_input] + ($kinds_on ? ['kind' => inventory_category_kinds()[$kind_input]] : []));
                    flash('inventory_success', ucfirst($singular) . ' added.');
                }
                redirect('inventory_lists.php?tab=' . $tab);
            }
        } elseif ($action === 'toggle' && $edit_id) {
            $connection->prepare("UPDATE $table SET is_active = 1 - is_active WHERE id = :id")->execute(['id' => $edit_id]);
            residents_audit($connection, 'inventory_list', $edit_id, "inventory_{$singular}_status_changed");
            flash('inventory_success', ucfirst($singular) . ' status updated. Items that already use it keep it.');
            redirect('inventory_lists.php?tab=' . $tab);
        }
    } catch (PDOException $exception) {
        $form_error = ($exception->errorInfo[1] ?? 0) === 1062 ? "A $singular with this name already exists." : 'The change could not be saved. No changes were made.';
    }
}

$rows = $connection->query("SELECT t.id, t.name, t.is_active" . ($kinds_on ? ', t.item_type' : '') . ", (SELECT COUNT(*) FROM inventory_items i WHERE i.$column = t.id AND i.archived_at IS NULL) AS items FROM $table t ORDER BY t.is_active DESC, t.name")->fetchAll();
if ($hidden_category !== null) $rows = array_values(array_filter($rows, static fn (array $row): bool => (int) $row['id'] !== $hidden_category));
$editing = null;
foreach ($rows as $row) if ($edit_id && (int) $row['id'] === $edit_id) $editing = $row;
$name_value = $_SERVER['REQUEST_METHOD'] === 'POST' ? $name_input : (string) ($editing['name'] ?? '');
$kind_value = $_SERVER['REQUEST_METHOD'] === 'POST' ? $kind_input : (string) ($editing['item_type'] ?? '');
$page_title = 'Categories & Locations'; $active_page = 'inventory';
$page_styles = ['assets/css/inventory.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <a class="announcement-back" href="inventory.php"><span aria-hidden="true">&larr;</span> Back to Inventory</a>
    <div class="page-heading"><div><h1>Categories &amp; Locations</h1><p>Lists used when recording inventory items. Entries can be renamed or deactivated; they are never deleted.</p></div></div>
    <?php if ($success = flash('inventory_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('inventory_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php endif; ?>
    <section class="dashboard-panel announcements-page">
        <nav class="announcement-tabs page-tabs" aria-label="Inventory lists">
            <a class="announcement-tab <?= $tab === 'categories' ? 'active' : '' ?>" href="inventory_lists.php">Categories</a>
            <a class="announcement-tab <?= $tab === 'locations' ? 'active' : '' ?>" href="inventory_lists.php?tab=locations">Locations</a>
        </nav>
        <form class="case-inline-add case-admin-form" method="post" action="inventory_lists.php">
            <?= csrf_field() ?><input type="hidden" name="tab" value="<?= e($tab) ?>"><input type="hidden" name="action" value="save"><?php if ($editing): ?><input type="hidden" name="edit_id" value="<?= e((string) $editing['id']) ?>"><?php endif; ?>
            <div><label class="form-label" for="list-name"><?= $editing ? ($kinds_on ? 'Edit ' : 'Rename ') . e($singular) : 'New ' . e($singular) ?></label><input class="form-control<?= isset($errors['name']) ? ' is-invalid' : '' ?>" id="list-name" name="name" value="<?= e($name_value) ?>" maxlength="<?= e((string) $max) ?>" required><?php if (isset($errors['name'])): ?><div class="invalid-feedback"><?= e($errors['name']) ?></div><?php endif; ?></div>
            <?php if ($kinds_on): ?><div><label class="form-label" for="list-kind">Kind of items</label><select class="form-select<?= isset($errors['item_type']) ? ' is-invalid' : '' ?>" id="list-kind" name="item_type"><?php foreach (inventory_category_kinds() as $value => $label): ?><option value="<?= e((string) $value) ?>" <?= (string) $value === $kind_value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?php if (isset($errors['item_type'])): ?><div class="invalid-feedback"><?= e($errors['item_type']) ?></div><?php endif; ?></div><?php endif; ?>
            <div class="doc-action-group"><button class="btn doc-action-btn is-primary" type="submit"><?= $editing ? ($kinds_on ? 'Save' : 'Save Name') : 'Add ' . e(ucfirst($singular)) ?></button><?php if ($editing): ?><a class="btn doc-action-btn is-view" href="inventory_lists.php?tab=<?= e($tab) ?>">Cancel</a><?php endif; ?></div>
        </form>
        <?php if ($rows === []): ?><div class="dashboard-empty-state">No entries yet.</div><?php else: ?>
            <ul class="case-link-list inventory-list-entries">
                <?php foreach ($rows as $row): ?>
                    <li>
                        <div><strong><?= e($row['name']) ?></strong> <?= (int) $row['is_active'] === 1 ? '<span class="resident-status resident-status-active">Active</span>' : '<span class="resident-status resident-status-inactive">Inactive</span>' ?><br><span class="activity-detail-muted"><?= $kinds_on ? e(['equipment' => 'Equipment', 'supply' => 'Supply'][(string) $row['item_type']] ?? 'Equipment and supplies') . ' · ' : '' ?><?= e((string) $row['items']) ?> item<?= (int) $row['items'] === 1 ? '' : 's' ?></span></div>
                        <div class="doc-action-group">
                            <a class="btn doc-action-btn is-view" href="inventory_lists.php?tab=<?= e($tab) ?>&amp;edit=<?= e((string) $row['id']) ?>"><?= $kinds_on ? 'Edit' : 'Rename' ?></a>
                            <form method="post" action="inventory_lists.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="tab" value="<?= e($tab) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="edit_id" value="<?= e((string) $row['id']) ?>"><button class="btn doc-action-btn <?= (int) $row['is_active'] === 1 ? 'is-danger' : 'is-primary' ?>" type="submit" data-form-confirm="custom" data-dialog-heading="<?= (int) $row['is_active'] === 1 ? 'Deactivate ' . e($row['name']) . '?' : 'Activate ' . e($row['name']) . '?' ?>" data-dialog-message="<?= (int) $row['is_active'] === 1 ? 'It will no longer be offered for new items. Items that already use it keep it.' : 'It will be offered again when recording items.' ?>" data-dialog-confirm="<?= (int) $row['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>" data-dialog-dismiss="Cancel"<?= (int) $row['is_active'] === 1 ? ' data-dialog-danger="true"' : '' ?>><?= (int) $row['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button></form>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
