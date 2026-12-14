<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/households.php';
households_require_manage();
$connection = db();
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$record = $id ? households_find($connection, $id) : null;
if ($id && !$record) { http_response_code(404); exit('Household not found.'); }
$is_edit = $record !== null;
if ($record && households_is_closed($record)) { flash('household_error', 'Household ' . $record['household_no'] . ' is closed. Reopen it before editing.'); redirect('household_view.php?id=' . $record['id']); }
$ready = households_details_ready($connection);
$lifecycle = residents_household_lifecycle_ready($connection);
// Database columns saved by this form (address is composed from the parts in households_validate()). Electricity
$columns = ['household_no', 'purok', 'address', 'house_no', 'street', 'zone', 'housing_type', 'house_ownership', 'water_source', 'toilet_facility', 'has_electricity', 'notes'];
$form = households_form_values($record);
// "Add household at this address" (?same_as=ID): a second family at the same house gets the same address and Purok
// and the next lettered number (P1-0001 -> P1-0001B).
$same_as = !$is_edit ? (filter_var($_GET['same_as'] ?? null, FILTER_VALIDATE_INT) ?: null) : null;
$same_as_record = $same_as ? households_find($connection, $same_as) : null;
if ($same_as_record && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    foreach (['purok', 'house_no'] as $field) $form[$field] = (string) ($same_as_record[$field] ?? '');
    $form['household_no'] = households_next_letter_number($connection, $same_as_record['household_no']);
}
// A household recorded before the address was split into parts: its old address is shown as a guide while editing.
// (Street / sitio is always filled in on the new form; the house number may be blank, so it cannot tell.)
$legacy_address = null;   // Street / sitio and zone are no longer asked; the address on record is kept unless the house number or Purok changes
$errors = [];
$form_error = $ready ? null : 'The household form needs the database update 20261014_household_details. Please contact the System Administrator.';
$duplicate_number = false;
// Add Household only: residents chosen as head and members (households_validate_new_members()); shown again after an error.
$new_members = ['members' => [], 'head' => null, 'error' => null];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session token expired. Please review the form and submit again.';
    elseif ($is_edit && (string) ($_POST['form_updated_at'] ?? '') !== (string) $record['updated_at']) $form_error = 'This household was changed by another action after you opened it. Reload the page to review the latest information.';
    $validated = households_validate($connection, $_POST, $id, $record['purok'] ?? null, $record);
    $values = $validated['values'];
    $form = $validated['form'];
    $errors = $validated['errors'];
    $duplicate_number = $validated['duplicate'];
    $new_members = households_validate_new_members($connection, $_POST, $is_edit ? $id : null);
    if ($new_members['error'] !== null) $errors['members'] = $new_members['error'];
    // Removing a current member needs a reason (5 to 500 characters), kept in the history and the audit log.
    $remove_reasons = [];
    if ($is_edit && !isset($errors['members'])) {
        $posted_reasons = is_array($_POST['member_remove_reason'] ?? null) ? $_POST['member_remove_reason'] : [];
        foreach (residents_household_members($connection, $id) as $member) {
            if (isset($new_members['members'][(int) $member['id']])) continue;
            $reason = residents_collapse((string) ($posted_reasons[$member['id']] ?? ''));
            if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) { $errors['members'] = 'Enter the reason for removing ' . residents_full_name($member) . ' (5 to 500 characters): press Remove again.'; break; }
            $remove_reasons[(int) $member['id']] = $reason;
        }
    }
    if ($form_error === null && $errors === []) {
        try {
            $connection->beginTransaction();
            if ($is_edit) {
                $locked = households_find($connection, $id, true);
                if (!$locked || $locked['updated_at'] !== $record['updated_at']) throw new RuntimeException('This household was changed by another action after you opened it. Reload the page to review the latest information.');
                // Household columns (members' own addresses and Puroks are never changed by this form).
                $changed = array_values(array_filter($columns, static fn (string $column): bool => (string) $values[$column] !== (string) $locked[$column]));
                if ($changed !== []) {
                    $update = $connection->prepare('UPDATE households SET ' . implode(', ', array_map(static fn (string $c): string => "$c = :$c", $columns)) . ' WHERE id = :id');
                    $update->execute(array_intersect_key($values, array_flip($columns)) + ['id' => $id]);
                    residents_audit($connection, 'household', $id, 'household_updated', ['changed_fields' => $changed]);
                }
                // Members and head, compared with the current memberships (read again under lock). Removed members' memberships
                // end today and stay as history ("Removed from the household"); added ones join; relationships and the head
                // are updated. Every change is in the audit log.
                $current = [];
                foreach (residents_household_members($connection, $id) as $member) $current[(int) $member['id']] = $member;
                $final = $new_members['members'];
                $member_changes = 0;
                foreach (array_diff_key($current, $final) as $member_id => $member) {
                    $reason = $remove_reasons[$member_id] ?? null;
                    if ($reason === null) throw new RuntimeException(residents_full_name($member) . ' was removed without a reason. Press Remove again and enter the reason.');
                    residents_close_membership($connection, $member_id, date('Y-m-d'), 'Removed: ' . $reason);
                    residents_audit($connection, 'resident', $member_id, 'resident_household_removed', ['closed_household_id' => $id, 'household_no' => $locked['household_no'], 'reason' => $reason, 'via' => 'Edit Household']);
                    $member_changes++;
                }
                foreach (array_diff_key($final, $current) as $member_id => $member) {
                    $locked_member = residents_find($connection, $member_id, true);
                    if (!$locked_member || !in_array($locked_member['status'], ['active', 'pending'], true) || residents_current_membership($connection, $member_id, true) !== null) throw new RuntimeException(residents_full_name($member['resident']) . ' was changed by another action (status or household). Review the members and save again.');
                    residents_open_membership($connection, $member_id, ['mode' => 'existing', 'household_id' => $id, 'relationship' => $member['relationship']]);
                    residents_audit($connection, 'resident', $member_id, 'resident_household_assigned', ['household_id' => $id, 'relationship_to_head' => $member['relationship']]);
                    $member_changes++;
                }
                $set_relationship = $connection->prepare('UPDATE resident_households SET relationship_to_head = :relationship WHERE resident_id = :resident AND household_id = :household AND is_primary = 1 AND left_at IS NULL');
                foreach (array_intersect_key($final, $current) as $member_id => $member) {
                    if ((string) $member['relationship'] === (string) $current[$member_id]['relationship_to_head'] || $member_id === $new_members['head']) continue;
                    $set_relationship->execute(['relationship' => $member['relationship'], 'resident' => $member_id, 'household' => $id]);
                    residents_audit($connection, 'resident', $member_id, 'resident_household_updated', ['household_id' => $id, 'relationship_to_head' => $member['relationship']]);
                    $member_changes++;
                }
                $head_now = $connection->prepare('SELECT household_head_resident_id FROM households WHERE id = :id');
                $head_now->execute(['id' => $id]);
                $previous_head = $head_now->fetchColumn();
                $previous_head = $previous_head === null || $previous_head === false ? null : (int) $previous_head;
                if ($previous_head !== $new_members['head']) {
                    $connection->prepare('UPDATE households SET household_head_resident_id = :head WHERE id = :id')->execute(['head' => $new_members['head'], 'id' => $id]);
                    residents_audit($connection, 'household', $id, 'household_head_changed', ['previous_head_resident_id' => $locked['household_head_resident_id'] !== null ? (int) $locked['household_head_resident_id'] : null, 'new_head_resident_id' => $new_members['head'], 'reason' => 'Changed in Edit Household']);
                    $member_changes++;
                }
                $saved_id = $id;
                $message = $changed === [] && $member_changes === 0 ? 'No changes were made to this household.' : 'Household updated successfully.';
            } else {
                // An empty household is created: no members, no Household Head, and therefore Unoccupied.
                $insert = $connection->prepare('INSERT INTO households (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_map(static fn (string $c): string => ":$c", $columns)) . ')');
                $insert->execute(array_intersect_key($values, array_flip($columns)));
                $saved_id = (int) $connection->lastInsertId();
                residents_audit($connection, 'household', $saved_id, 'household_created', ['household_no' => $values['household_no']] + ($same_as_record ? ['same_address_as' => $same_as_record['household_no']] : []) + ($new_members['members'] !== [] ? ['members_added' => count($new_members['members'])] : []));
                // Head and members chosen on the form join right away (each checked again under lock: still without a
                // household and Active / Pending). The head is designated last, once they are a member.
                foreach ($new_members['members'] as $member_id => $member) {
                    $locked_member = residents_find($connection, $member_id, true);
                    if (!$locked_member || !in_array($locked_member['status'], ['active', 'pending'], true) || residents_current_membership($connection, $member_id, true) !== null) throw new RuntimeException(residents_full_name($member['resident']) . ' was changed by another action (status or household). Review the members and save again.');
                    residents_open_membership($connection, $member_id, ['mode' => 'existing', 'household_id' => $saved_id, 'relationship' => $member['relationship']]);
                    residents_audit($connection, 'resident', $member_id, 'resident_household_assigned', ['household_id' => $saved_id, 'relationship_to_head' => $member['relationship']]);
                }
                if ($new_members['head'] !== null) {
                    $connection->prepare('UPDATE households SET household_head_resident_id = :head WHERE id = :id')->execute(['head' => $new_members['head'], 'id' => $saved_id]);
                    residents_audit($connection, 'household', $saved_id, 'household_head_changed', ['previous_head_resident_id' => null, 'new_head_resident_id' => $new_members['head'], 'reason' => 'Set when the household was added']);
                }
                $message = 'Household ' . $values['household_no'] . ' has been created' . ($new_members['members'] === [] ? '. Add members and set the household head.' : ' with ' . count($new_members['members']) . ' member' . (count($new_members['members']) === 1 ? '' : 's') . ' and its household head.');
            }
            $connection->commit();
            flash('household_success', $message);
            redirect('household_view.php?id=' . $saved_id);
        } catch (PDOException $exception) { // before RuntimeException: PDOException extends it, and its message must never reach the user
            if ($connection->inTransaction()) $connection->rollBack();
            // The unique key still catches a number registered by someone else between validation and saving.
            if ($exception->getCode() === '23000') { $errors['household_no'] = 'This household number is already in use.'; $duplicate_number = true; }
            else $form_error = 'The household could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getMessage();
        }
    }
}
// A new household starts with the next number of the chosen Purok (also filled in by the page when the Purok changes).
$auto_number = !$is_edit && !$same_as_record && $form['household_no'] === '' && $form['purok'] !== '' ? households_next_number($connection, $form['purok']) : null;
if ($auto_number !== null) $form['household_no'] = $auto_number;
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => '<div class="invalid-feedback" data-error-for="' . e($field) . '"' . (isset($errors[$field]) ? '' : ' hidden') . '>' . e($errors[$field] ?? '') . '</div>';
$select = static function (string $name, string $label, array $options, string $placeholder, bool $required = false) use ($form, $field_class, $field_error): string {
    $html = '<div><label class="form-label" for="' . e($name) . '">' . e($label) . ($required ? ' <span class="resident-required" aria-hidden="true">*</span>' : '') . '</label><select class="form-select' . $field_class($name) . '" id="' . e($name) . '" name="' . e($name) . '"' . ($required ? ' data-required="' . e($name === 'purok' ? 'Please select a purok.' : 'Please select an option.') . '"' : '') . '><option value="">' . e($placeholder) . '</option>';
    foreach ($options as $value => $text) $html .= '<option value="' . e((string) $value) . '"' . ((string) $form[$name] === (string) $value ? ' selected' : '') . '>' . e($text) . '</option>';
    return $html . '</select>' . $field_error($name) . '</div>';
};
$list = static fn (array $options): array => array_combine($options, $options);
$cancel_url = $is_edit ? 'household_view.php?id=' . $record['id'] : 'households.php';
$page_title = $is_edit ? 'Edit Household' : 'Add Household'; $active_page = 'households';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="<?= e($cancel_url) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1><?= e($page_title) ?></h1><p><?= $is_edit ? 'Update the information, head and members of household ' . e($record['household_no']) . '.' : 'Register a household, with its head and members if they are already recorded.' ?></p></div></div>
    <?php if ($same_as_record): ?><p class="resident-transfer-notice" role="status">Another household at the same address as <strong><?= e($same_as_record['household_no']) ?></strong> (for example a renter or a second family). It gets its own number and head, and receives assistance separately.</p><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <?php if ($ready): ?>
    <form method="post" novalidate data-household-form data-next-url="household_next_no.php" data-exclude="<?= e((string) ($id ?? '')) ?>" data-edit="<?= $is_edit ? '1' : '0' ?>">
        <?= csrf_field() ?>
        <?php if ($is_edit): ?><input type="hidden" name="form_updated_at" value="<?= e($record['updated_at']) ?>"><?php endif; ?>

        <fieldset class="resident-section">
            <legend>Household Information</legend>
            <div class="resident-grid">
                <?= $select('purok', 'Purok', residents_purok_select_options($record['purok'] ?? null), 'Select Purok', true) ?>
                <div><label class="form-label" for="household_no">Household number <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('household_no') ?>" id="household_no" name="household_no" maxlength="50" value="<?= e($form['household_no']) ?>" placeholder="Select a Purok first" autocomplete="off" data-required="Household number is required." data-auto="<?= $auto_number !== null ? '1' : '0' ?>"><?= $field_error('household_no') ?><div class="form-text">Filled in automatically as P[purok]-[number]. You may change it, for example to an old RBI number.</div></div>
            </div>
        </fieldset>

        <fieldset class="resident-section">
            <legend>Address</legend>
            <?php if ($legacy_address !== null): ?><p class="resident-static">Address on record: <strong><?= e($legacy_address) ?></strong>. Enter it in the fields below.</p><?php endif; ?>
            <div class="resident-grid">
                <div><label class="form-label" for="house_no">House number <span class="activity-detail-muted">(optional)</span></label><input class="form-control<?= $field_class('house_no') ?>" id="house_no" name="house_no" maxlength="20" value="<?= e($form['house_no']) ?>" placeholder="e.g. 123 or 12-B" autocomplete="off"><div class="form-text">Leave blank if the house has no number.</div><?= $field_error('house_no') ?></div>
                <div><label class="form-label" for="barangay">Barangay</label><input class="form-control" id="barangay" value="<?= e(households_barangay_label()) ?>" readonly tabindex="-1"></div>
            </div>
            <?php if ($is_edit): ?><p class="resident-static">Editing the household address or Purok does not change the personal address or Purok of its members.</p><?php endif; ?>
        </fieldset>

        <fieldset class="resident-section">
            <legend>Housing</legend>
            <div class="resident-grid">
                <div>
                    <label class="form-label" for="housing_type">Housing type <span class="activity-detail-muted">(optional)</span></label>
                    <select class="form-select<?= $field_class('housing_type') ?>" id="housing_type" name="housing_type" data-other-toggle="housing-type-other"><option value="">Select housing type</option><?php foreach (households_housing_types() as $option): ?><option value="<?= e($option) ?>" <?= $form['housing_type'] === $option ? 'selected' : '' ?>><?= e($option) ?></option><?php endforeach; ?></select><?= $field_error('housing_type') ?>
                    <div id="housing-type-other" class="mt-2"<?= $form['housing_type'] === 'Other' ? '' : ' hidden' ?>><label class="form-label" for="housing_type_other">Please specify <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('housing_type_other') ?>" id="housing_type_other" name="housing_type_other" maxlength="70" value="<?= e($form['housing_type_other']) ?>" autocomplete="off" data-required-when="housing_type=Other" data-required="Please specify the housing type."><?= $field_error('housing_type_other') ?></div>
                </div>
                <?= $select('house_ownership', 'House ownership (optional)', $list(households_ownership_options()), 'Select ownership') ?>
            </div>
        </fieldset>

        <?php
        // Edit: the current members (and head) are shown to start with; after a failed save, what was chosen is shown again.
        if ($is_edit && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            foreach (residents_household_members($connection, $id) as $member) $new_members['members'][(int) $member['id']] = ['resident' => $member, 'relationship' => $member['relationship_to_head']];
            $new_members['head'] = $record['household_head_resident_id'] !== null ? (int) $record['household_head_resident_id'] : null;
        }
        ?>
        <?php $existing_ids = $is_edit ? array_map(static fn (array $row): int => (int) $row['id'], residents_household_members($connection, $id)) : []; ?>
        <?php $chosen = array_map(static fn (array $m, int $mid): array => ['id' => $mid, 'name' => residents_full_name($m['resident']), 'meta' => residents_purok_label((string) ($m['resident']['purok'] ?? '')) . ' · ' . (residents_status_labels()[$m['resident']['status']] ?? ''), 'active' => $m['resident']['status'] === 'active', 'sex' => (string) ($m['resident']['sex'] ?? ''), 'relationship' => (string) $m['relationship'], 'existing' => $is_edit && in_array($mid, $existing_ids, true)], $new_members['members'], array_keys($new_members['members'])); ?>
        <fieldset class="resident-section" data-hh-members data-lookup-url="household_member_lookup.php" data-relationships="<?= e(json_encode(['male' => residents_relationship_options('male'), 'female' => residents_relationship_options('female'), 'other' => residents_relationship_options(null)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>" data-chosen="<?= e(json_encode($chosen, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>" data-head="<?= e((string) ($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['head_id'] ?? '') : ($new_members['head'] ?? ''))) ?>" data-household="<?= e((string) ($id ?? '')) ?>">
            <legend>Household Head and Members <span class="activity-detail-muted">(optional)</span></legend>
            <p class="resident-static"><?= $is_edit ? 'The current members are listed. Add residents, change the head or a relationship, or remove a member (their membership ends today and is kept as history). Changes are saved with Save household.' : 'Search recorded residents and add them now, or later from Manage Household. Choose one Active member as the head.' ?> A resident who already has another household is moved with Transfer in Manage Household Assignment.</p>
            <?php if (isset($errors['members'])): ?><div class="alert alert-danger" role="alert"><?= e($errors['members']) ?></div><?php endif; ?>
            <div class="household-member-search"><label class="form-label" for="hh-member-search">Find resident</label><input class="form-control" type="search" id="hh-member-search" data-input-filter="name" placeholder="Type at least 2 letters of the name" autocomplete="off" data-hh-member-query><div class="case-lookup-results household-member-results" role="listbox" aria-label="Matching residents" data-hh-member-results hidden></div></div>
            <ul class="household-member-list household-new-members" data-hh-member-list></ul>
            <p class="resident-static" data-hh-member-empty>No members added yet.</p>
        </fieldset>

        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Save household</button>
            <a class="btn btn-light" href="<?= e($cancel_url) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<script src="assets/js/household_form.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/household_form.js') ?>"></script>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
