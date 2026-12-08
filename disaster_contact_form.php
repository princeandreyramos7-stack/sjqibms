<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_prep.php';
disaster_require_manage();
$connection = db();
if (!disaster_prep_ready($connection)) { flash('disaster_error', 'Members and hotlines need their database table first.'); redirect('disaster_contacts.php'); }

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$record = $id ? disaster_prep_find($connection, 'contact', $id) : null;
if ($id && !$record) { http_response_code(404); exit('Contact not found.'); }
if ($record && $record['archived_at'] !== null) { flash('disaster_error', 'Restore this contact before editing it.'); redirect('disaster_contacts.php?archived=1'); }
$is_edit = $record !== null;
$v2 = disaster_bdrrmc_ready($connection);   // position, thematic area, trainings and the Residents / Officials picker
$fields = disaster_contact_fields($connection);
$values = $record ? array_intersect_key($record, array_flip($fields)) : array_fill_keys($fields, '');
if (!$record) $values['contact_type'] = ($_GET['type'] ?? '') === 'hotline' ? 'hotline' : 'member';
$errors = [];
$form_error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $validated = disaster_contact_validate($_POST, $connection, $record);
    $values = $validated['values'];
    $errors = $validated['errors'];
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    elseif ($is_edit && (string) ($_POST['form_updated_at'] ?? '') !== (string) $record['updated_at']) $form_error = 'This record was changed by another action after you opened it. Reload the page to review the latest information.';
    if ($form_error === null && $errors === []) {
        try {
            [, $message] = disaster_prep_save($connection, 'contact', $fields, $values, $record, $values['name']);
            flash('disaster_success', $message);
            redirect('disaster_contacts.php');
        } catch (PDOException) {
            $form_error = 'The contact could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            $form_error = $exception->getMessage();
        }
    }
}

$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => (string) ($values[$field] ?? '');
// The person the member is linked to (picked from Residents / Officials), shown above the name.
$linked = null;
if ($v2 && $val('resident_id') !== '') $linked = disaster_contact_person($connection, 'resident', (int) $val('resident_id'), $record);
elseif ($v2 && $val('personnel_id') !== '') $linked = disaster_contact_person($connection, 'personnel', (int) $val('personnel_id'), $record);
$linked_detail = $linked === null ? '' : ($linked['resident_id'] !== null ? 'Linked to Residents' : 'Linked to Officials');
$page_title = $is_edit ? 'Edit Contact' : 'Add Contact'; $active_page = 'disaster';
$page_styles = ['assets/css/disaster.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="disaster_contacts.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1><?= e($page_title) ?></h1><p>A BDRRMC member with a committee role, or an emergency hotline.</p></div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post" data-drr-contact-form>
        <?= csrf_field() ?>
        <?php if ($is_edit): ?><input type="hidden" name="form_updated_at" value="<?= e($record['updated_at']) ?>"><?php endif; ?>
        <fieldset class="resident-section">
            <legend>Contact</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="contact_type">Type <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('contact_type') ?>" id="contact_type" name="contact_type" required data-drr-contact-type data-summary-label="Type"><option value="member" <?= $val('contact_type') === 'member' ? 'selected' : '' ?>>BDRRMC Member</option><option value="hotline" <?= $val('contact_type') === 'hotline' ? 'selected' : '' ?>>Emergency Hotline</option></select><?= $field_error('contact_type') ?></div>
                <?php if ($v2): ?>
                    <div class="resident-grid-full drr-member-picker" data-drr-member-only data-drr-member-picker>
                        <input type="hidden" name="resident_id" value="<?= e($val('resident_id')) ?>" data-drr-pick-resident>
                        <input type="hidden" name="personnel_id" value="<?= e($val('personnel_id')) ?>" data-drr-pick-personnel>
                        <div class="drr-search-box" data-drr-pick-search <?= $linked ? 'hidden' : '' ?>>
                            <label class="form-label" for="drr-member-query">Find in Residents / Officials</label>
                            <input class="form-control" type="search" id="drr-member-query" placeholder="Type at least 2 letters of the name" autocomplete="off" maxlength="100" data-drr-pick-query data-summary-skip aria-controls="drr-member-list" aria-expanded="false">
                            <div class="case-lookup-results drr-dropdown" id="drr-member-list" role="listbox" aria-label="Matching residents and officials" data-drr-pick-results hidden></div>
                            <p class="drr-hint drr-hint-below">Pick the member from the list. For a member who is not a resident, just type the name below.</p>
                        </div>
                        <div class="drr-selected<?= $linked ? '' : ' is-empty' ?>" data-drr-pick-selected <?= $linked ? '' : 'hidden' ?>>
                            <div><strong data-drr-pick-name><?= $linked ? e($linked['name']) : '' ?></strong><span data-drr-pick-meta><?= e($linked_detail) ?></span></div>
                            <button class="btn btn-sm btn-outline-secondary" type="button" data-drr-pick-clear>Unlink</button>
                        </div>
                    </div>
                <?php endif; ?>
                <div><label class="form-label" for="name"><span data-drr-member-only>Member's name</span><span data-drr-hotline-only>Office / hotline name</span> <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('name') ?>" id="name" name="name" maxlength="150" value="<?= e($val('name')) ?>" required <?= $linked ? 'readonly' : '' ?> data-drr-contact-name data-summary-label="Name"><?= $field_error('name') ?></div>
                <?php if ($v2): ?>
                    <div data-drr-member-only><label class="form-label" for="bdrrmc_position">Position <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('bdrrmc_position') ?>" id="bdrrmc_position" name="bdrrmc_position" data-summary-label="Position"><option value="">Select position</option><?php foreach (disaster_bdrrmc_positions() as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('bdrrmc_position') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $field_error('bdrrmc_position') ?></div>
                    <div data-drr-member-only><label class="form-label" for="thematic_area">Thematic area <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('thematic_area') ?>" id="thematic_area" name="thematic_area" data-summary-label="Thematic area"><option value="">Select thematic area</option><?php foreach (disaster_thematic_areas() as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('thematic_area') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $field_error('thematic_area') ?></div>
                <?php endif; ?>
                <div data-drr-member-only><label class="form-label" for="member_role"><?= $v2 ? 'Role / team' : 'Role' ?> <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('member_role') ?>" id="member_role" name="member_role" data-summary-label="Role"><option value="">Select role</option><?php foreach (disaster_member_roles() as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('member_role') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $field_error('member_role') ?></div>
                <div data-drr-member-only><label class="form-label" for="position"><?= $v2 ? 'Designation' : 'Position' ?></label><input class="form-control<?= $field_class('position') ?>" id="position" name="position" maxlength="100" value="<?= e($val('position')) ?>" placeholder="<?= $v2 ? 'e.g. Kagawad, Chief Tanod' : 'e.g. Team Leader, Kagawad' ?>" data-summary-label="<?= $v2 ? 'Designation' : 'Position' ?>"><?= $field_error('position') ?></div>
                <?php if ($v2): ?>
                    <div class="resident-grid-full" data-drr-member-only><label class="form-label" for="trainings">Trainings completed</label><input class="form-control<?= $field_class('trainings') ?>" id="trainings" name="trainings" maxlength="255" value="<?= e($val('trainings')) ?>" placeholder="e.g. BLS, WASAR 2025" data-summary-label="Trainings"><?= $field_error('trainings') ?></div>
                <?php endif; ?>
                <div data-drr-hotline-only><label class="form-label" for="hotline_category">Category <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('hotline_category') ?>" id="hotline_category" name="hotline_category" data-summary-label="Category"><option value="">Select category</option><?php foreach (disaster_hotline_categories() as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('hotline_category') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $field_error('hotline_category') ?></div>
                <div><label class="form-label" for="contact_number">Contact number <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('contact_number') ?>" type="tel" id="contact_number" name="contact_number" maxlength="11" inputmode="numeric" pattern="[0-9]{3,11}" title="Numbers only, 3 to 11 digits" data-digits-only value="<?= e($val('contact_number')) ?>" required placeholder="e.g. 09171234567 or 911" data-summary-label="Contact number"><?= $field_error('contact_number') ?></div>
                <div><label class="form-label" for="alternate_number">Alternate number</label><input class="form-control<?= $field_class('alternate_number') ?>" type="tel" id="alternate_number" name="alternate_number" maxlength="11" inputmode="numeric" pattern="[0-9]{3,11}" title="Numbers only, 3 to 11 digits" data-digits-only value="<?= e($val('alternate_number')) ?>" data-summary-label="Alternate number"><?= $field_error('alternate_number') ?></div>
                <div class="resident-grid-full"><label class="form-label" for="notes">Notes</label><input class="form-control<?= $field_class('notes') ?>" id="notes" name="notes" maxlength="255" value="<?= e($val('notes')) ?>" placeholder="e.g. Available 24/7, radio channel"><?= $field_error('notes') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="<?= $is_edit ? 'Save changes to this contact?' : 'Add this contact?' ?>" data-dialog-message="The change will be recorded in the Audit Logs." data-dialog-confirm="<?= $is_edit ? 'Save Changes' : 'Add Contact' ?>" data-dialog-dismiss="Cancel"><?= $is_edit ? 'Save Changes' : 'Add Contact' ?></button>
            <a class="btn btn-light" href="disaster_contacts.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/disaster.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/disaster.js')) ?>"></script>
