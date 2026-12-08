<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/residents.php';
residents_require_manage();
$connection = db();

// Manage Puroks (?type=purok) and Sectors (?type=sector) used by the resident profile and every module's Purok list.
// Add; Archive (hidden from new entries, kept on every record, can be Restored); Delete only when nothing ever used it.
// PWD and Solo Parent are built-in (other modules read them) and cannot be changed here. Every action is POST + CSRF,
// re-checked under a row lock, and recorded in the Audit Logs.
$type = (string) ($_GET['type'] ?? $_POST['type'] ?? 'sector') === 'purok' ? 'purok' : 'sector';
$self = 'resident_groups.php?type=' . $type;
if (!residents_groups_ready($connection)) { flash('resident_error', 'Puroks and Sectors can be managed once the database update 20261207_resident_puroks_sectors.sql is imported. No records have been changed.'); redirect('residents.php'); }
$is_purok = $type === 'purok';
$noun = $is_purok ? 'Purok' : 'Sector';
$table = $is_purok ? 'puroks' : 'resident_sectors';

// Records that use a Purok (its code) or a Sector (its id). Tables not present yet count as 0.
$usage = static function (array $row) use ($connection, $is_purok): int {
    if (!$is_purok) {
        $statement = $connection->prepare('SELECT COUNT(*) FROM resident_sector_members WHERE sector_id = :id');
        $statement->execute(['id' => $row['id']]);
        return (int) $statement->fetchColumn();
    }
    $columns = ['residents' => 'purok', 'households' => 'purok', 'announcements' => 'target_purok', 'health_worker_puroks' => 'purok', 'registration_applications' => 'purok', 'sms_subscribers' => 'purok', 'drr_areas' => 'purok'];
    $present = $connection->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME, COLUMN_NAME) IN (('residents','purok'), ('households','purok'), ('announcements','target_purok'), ('health_worker_puroks','purok'), ('registration_applications','purok'), ('sms_subscribers','purok'), ('drr_areas','purok')))")->fetchAll(PDO::FETCH_COLUMN);
    $total = 0;
    foreach ($columns as $name => $column) {
        if (!in_array($name, $present, true)) continue;
        $statement = $connection->prepare("SELECT COUNT(*) FROM `$name` WHERE `$column` = :code");
        $statement->execute(['code' => $row['code']]);
        $total += (int) $statement->fetchColumn();
    }
    return $total;
};
$find = static function (int $id, bool $lock = false) use ($connection, $table): ?array {
    $statement = $connection->prepare("SELECT * FROM $table WHERE id = :id" . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id]);
    return $statement->fetch() ?: null;
};

$form = ['number' => '', 'name' => ''];
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('resident_error', 'Your session expired. Please try again.'); redirect($self); }
    $user = (int) current_user()['id'];
    try {
        if ($action === 'add') {
            $form = ['number' => trim((string) ($_POST['number'] ?? '')), 'name' => residents_collapse((string) ($_POST['name'] ?? ''))];
            $name_ok = static fn (string $name): bool => mb_strlen($name) >= 2 && mb_strlen($name) <= 80 && preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\s&.,\'()\/\-]*$/u', $name) === 1;
            if ($is_purok) {
                // A Purok is numbered (the number is what records store, like Purok 1-4); the name defaults to "Purok N".
                if (!preg_match('/^\d{1,2}$/', $form['number']) || (int) $form['number'] < 1) $errors['number'] = 'Enter the Purok number (1 to 99).';
                $code = (string) (int) $form['number'];
                $name = $form['name'] !== '' ? $form['name'] : 'Purok ' . $code;
                if ($form['name'] !== '' && !$name_ok($form['name'])) $errors['name'] = 'Use 2 to 80 letters, numbers and . , \' ( ) / & -';
                if (!isset($errors['number'])) {
                    $statement = $connection->prepare('SELECT name, archived_at FROM puroks WHERE code = :code');
                    $statement->execute(['code' => $code]);
                    if ($existing = $statement->fetch()) $errors['number'] = 'Purok number ' . $code . ' is already used by ' . $existing['name'] . ($existing['archived_at'] !== null ? ' (archived: restore it below)' : '') . '.';
                }
            } else {
                $name = $form['name'];
                if (!$name_ok($name)) $errors['name'] = 'Enter a sector name of 2 to 80 letters, numbers and . , \' ( ) / & -';
            }
            if (!isset($errors['name'])) {
                $statement = $connection->prepare("SELECT archived_at FROM $table WHERE LOWER(name) = LOWER(:name)");
                $statement->execute(['name' => $name]);
                $same = $statement->fetch();
                if ($same) $errors['name'] = 'A ' . strtolower($noun) . ' with this name already exists' . ($same['archived_at'] !== null ? ' (archived: restore it below)' : '') . '.';
            }
            if ($errors === []) {
                $connection->beginTransaction();
                if ($is_purok) $connection->prepare('INSERT INTO puroks (code, name, sort_order, created_by) VALUES (:code, :name, :sort, :user)')->execute(['code' => $code, 'name' => $name, 'sort' => min(999, (int) $code), 'user' => $user]);
                else $connection->prepare('INSERT INTO resident_sectors (name, is_builtin, sort_order, created_by) VALUES (:name, 0, 100, :user)')->execute(['name' => $name, 'user' => $user]);
                $new_id = (int) $connection->lastInsertId();
                residents_audit($connection, 'resident_' . $type, $new_id, 'resident_group_created', ['type' => $noun, 'name' => $name] + ($is_purok ? ['code' => $code] : []));
                $connection->commit();
                flash('resident_success', $noun . ' "' . $name . '" was added' . ($is_purok ? '. It is now offered in every Purok list (Residents, Households, Health, Disaster, Documents and others).' : '. Tick it on a resident\'s profile under Sector.'));
                redirect($self);
            }
        } elseif (in_array($action, ['archive', 'restore', 'delete'], true)) {
            $connection->beginTransaction();
            $row = $find((int) ($_POST['id'] ?? 0), true);
            if ($row === null) throw new RuntimeException('That ' . strtolower($noun) . ' no longer exists.');
            if (!$is_purok && (int) $row['is_builtin'] === 1) throw new RuntimeException($row['name'] . ' is built in (Disaster, Relief & Assistance and Reports use it), so it cannot be changed.');
            if ($action === 'archive') {
                if ($row['archived_at'] !== null) throw new RuntimeException($row['name'] . ' is already archived.');
                $connection->prepare("UPDATE $table SET archived_at = NOW(), archived_by = :user WHERE id = :id")->execute(['user' => $user, 'id' => $row['id']]);
                $message = $row['name'] . ' was archived. It is no longer offered for new entries; records that use it keep it.';
            } elseif ($action === 'restore') {
                if ($row['archived_at'] === null) throw new RuntimeException($row['name'] . ' is not archived.');
                $connection->prepare("UPDATE $table SET archived_at = NULL, archived_by = NULL WHERE id = :id")->execute(['id' => $row['id']]);
                $message = $row['name'] . ' was restored and is offered again.';
            } else {
                $used = $usage($row);
                if ($used > 0) throw new RuntimeException($row['name'] . ' cannot be deleted: ' . $used . ' record' . ($used === 1 ? ' uses' : 's use') . ' it. Archive it instead.');
                $connection->prepare("DELETE FROM $table WHERE id = :id")->execute(['id' => $row['id']]);
                $message = $row['name'] . ' was deleted (it was never used).';
            }
            residents_audit($connection, 'resident_' . $type, (int) $row['id'], 'resident_group_' . ($action === 'delete' ? 'deleted' : $action . 'd'), ['type' => $noun, 'name' => $row['name']] + ($is_purok ? ['code' => $row['code']] : []));
            $connection->commit();
            flash('resident_success', $message);
            redirect($self);
        }
    } catch (RuntimeException $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        flash('resident_error', $exception->getMessage());
        redirect($self);
    } catch (PDOException) {
        if ($connection->inTransaction()) $connection->rollBack();
        flash('resident_error', 'The change could not be saved (the name or number may have just been added by someone else). No changes were made.');
        redirect($self);
    }
}

$rows = $connection->query("SELECT * FROM $table" . ($is_purok ? '' : ' ORDER BY is_builtin DESC, archived_at IS NOT NULL, sort_order, name') . ($is_purok ? ' ORDER BY archived_at IS NOT NULL, sort_order, CAST(code AS UNSIGNED), name' : ''))->fetchAll();
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$page_title = 'Manage ' . $noun . 's'; $active_page = 'residents';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <a class="announcement-back" href="residents.php?view=<?= e($type) ?>"><span aria-hidden="true">&larr;</span> Back to Residents</a>
    <div class="page-heading"><div><h1>Manage <?= e($noun) ?>s</h1><p><?= $is_purok ? 'The Puroks offered in every Purok list of the system. Records store the Purok number.' : 'Sectors a resident can belong to, ticked on the resident profile. PWD and Solo Parent are built in.' ?> Archive hides one from new entries and keeps it on every record; Delete is only for one that was never used.</p></div>
        <div class="resident-detail-actions"><a class="btn btn-light resident-action-btn" href="<?= e($is_purok ? 'resident_groups.php?type=sector' : 'resident_groups.php?type=purok') ?>">Manage <?= $is_purok ? 'Sectors' : 'Puroks' ?></a></div>
    </div>
    <?php if ($success = flash('resident_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('resident_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <section class="dashboard-panel announcements-page">
        <form class="case-inline-add case-admin-form" method="post" action="<?= e($self) ?>" id="add">
            <?= csrf_field() ?><input type="hidden" name="action" value="add"><input type="hidden" name="type" value="<?= e($type) ?>">
            <?php if ($is_purok): ?>
                <div><label class="form-label" for="group-number">Purok number <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('number') ?>" id="group-number" name="number" inputmode="numeric" maxlength="2" value="<?= e($form['number']) ?>" required placeholder="e.g. 5"><?= $field_error('number') ?></div>
                <div><label class="form-label" for="group-name">Name (optional)</label><input class="form-control<?= $field_class('name') ?>" id="group-name" name="name" maxlength="80" value="<?= e($form['name']) ?>" placeholder="Purok 5"><?= $field_error('name') ?></div>
            <?php else: ?>
                <div><label class="form-label" for="group-name">New sector <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('name') ?>" id="group-name" name="name" maxlength="80" value="<?= e($form['name']) ?>" required placeholder="e.g. 4Ps, OFW, Indigenous People"><?= $field_error('name') ?></div>
            <?php endif; ?>
            <div class="doc-action-group"><button class="btn doc-action-btn is-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Add this <?= e(strtolower($noun)) ?>?" data-dialog-message="<?= e($is_purok ? 'It will be offered in every Purok list of the system.' : 'It will be offered under Sector on every resident profile.') ?>" data-dialog-confirm="Add <?= e($noun) ?>" data-dialog-dismiss="Cancel">Add <?= e($noun) ?></button></div>
        </form>
        <ul class="case-link-list drr-area-list">
            <?php foreach ($rows as $row): $archived = $row['archived_at'] !== null; $builtin = !$is_purok && (int) $row['is_builtin'] === 1; $used = $usage($row); ?>
                <li>
                    <div><strong><?= e($row['name']) ?></strong> <?= $builtin ? '<span class="resident-status resident-status-active">Built-in</span>' : ($archived ? '<span class="resident-status resident-status-inactive">Archived</span>' : '<span class="resident-status resident-status-active">Active</span>') ?><br><span class="activity-detail-muted"><?= $is_purok ? 'Stored as ' . e((string) $row['code']) . ' · ' : '' ?><?= e(number_format($used)) ?> <?= $is_purok ? 'record' . ($used === 1 ? '' : 's') : 'resident' . ($used === 1 ? '' : 's') ?></span></div>
                    <?php if ($builtin): ?>
                        <span class="activity-detail-muted drr-fixed">Fixed</span>
                    <?php else: ?>
                        <div class="doc-action-group">
                            <form method="post" action="<?= e($self) ?>" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="type" value="<?= e($type) ?>"><input type="hidden" name="id" value="<?= e((string) $row['id']) ?>"><input type="hidden" name="action" value="<?= $archived ? 'restore' : 'archive' ?>"><button class="btn doc-action-btn <?= $archived ? 'is-primary' : 'is-view' ?>" type="submit" data-form-confirm="custom" data-dialog-heading="<?= e(($archived ? 'Restore ' : 'Archive ') . $row['name'] . '?') ?>" data-dialog-message="<?= e($archived ? 'It will be offered again for new entries.' : 'It will no longer be offered for new entries. The ' . number_format($used) . ' record' . ($used === 1 ? '' : 's') . ' that use it keep it, and it can be restored.') ?>" data-dialog-confirm="<?= $archived ? 'Restore' : 'Archive' ?>" data-dialog-dismiss="Cancel"><?= $archived ? 'Restore' : 'Archive' ?></button></form>
                            <?php if ($used === 0): ?><form method="post" action="<?= e($self) ?>" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="type" value="<?= e($type) ?>"><input type="hidden" name="id" value="<?= e((string) $row['id']) ?>"><input type="hidden" name="action" value="delete"><button class="btn doc-action-btn is-danger" type="submit" data-form-confirm="custom" data-dialog-heading="<?= e('Delete ' . $row['name'] . '?') ?>" data-dialog-message="It was never used, so it can be removed for good. This cannot be undone." data-dialog-confirm="Delete" data-dialog-dismiss="Cancel" data-dialog-danger="true">Delete</button></form><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
