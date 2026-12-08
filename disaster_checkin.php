<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_response.php';
disaster_require_manage();
$connection = db();
if (!disaster_response_ready($connection)) { flash('disaster_error', 'Evacuation tracking needs its database tables first.'); redirect('disaster_evacuation.php'); }

// Check in a family at an evacuation center for an incident. The family comes from the resident chosen (their household,
// or the resident alone). Capacity, Closed/Full centers and double check-ins are enforced on the server.
$values = ['incident_id' => (string) ($_GET['incident'] ?? ''), 'center_id' => (string) ($_GET['center'] ?? ''), 'resident_id' => '', 'family_members' => '', 'member_ids' => [], 'arrived_at' => date('Y-m-d\TH:i'), 'remarks' => ''];
$track_members = disaster_members_ready($connection);   // members are ticked one by one (migration 20261206_drr_evacuee_members)
$errors = [];
$form_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $form_error = 'Your session expired. Please review the form and submit again.';
        $values = array_merge($values, array_intersect_key(array_map(static fn ($v): string => is_string($v) ? $v : '', $_POST), $values));
        $values['member_ids'] = array_map('intval', is_array($_POST['member_ids'] ?? null) ? $_POST['member_ids'] : []);
    } else {
        try {
            $result = disaster_checkin($connection, $_POST);
            if (isset($result['id'])) { flash('disaster_success', $result['message']); redirect('disaster_evacuation.php'); }
            $errors = $result['errors'];
            $values = $result['values'];
        } catch (PDOException) {
            $form_error = 'The check-in could not be saved. No changes were made.';
        }
    }
}

$incidents = disaster_open_incidents($connection);
// Only Open centers (Standby and Closed must be opened first); a center whose evacuees reach its capacity is listed as Full
// and cannot be chosen.
$centers = $connection->query("SELECT id, name, capacity, status FROM drr_evacuation_centers WHERE archived_at IS NULL AND status IN ('open', 'full') ORDER BY name")->fetchAll();
$occupancy = disaster_center_occupancy($connection);
$family = ctype_digit((string) $values['resident_id']) ? disaster_family_for_resident($connection, (int) $values['resident_id']) : null;
$family_rows = $track_members && $family !== null ? disaster_family_member_rows($connection, $family) : [];
$ticked = array_map('intval', (array) ($values['member_ids'] ?? []));
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => (string) ($values[$field] ?? '');
$page_title = 'Check In Family'; $active_page = 'disaster';
$page_styles = ['assets/css/disaster.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="disaster_evacuation.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1>Check In Family</h1><p>Choose any member of the family: the whole household is checked in together. A resident without a household is checked in alone.</p></div></div>
    <?php if ($incidents === []): ?><div class="dashboard-status warning" role="status">There is no ongoing incident. Record the incident first in the Records tab (Type: Incident).</div><?php endif; ?>
    <?php if ($centers === []): ?><div class="dashboard-status warning" role="status">No evacuation center is open. Open a center first in the Evacuation Centers tab.</div><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post" data-drr-family-form>
        <?= csrf_field() ?>
        <fieldset class="resident-section">
            <legend>Incident &amp; Center</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="incident_id">Incident <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('incident_id') ?>" id="incident_id" name="incident_id" required data-summary-label="Incident"><option value="">Select incident</option><?php foreach ($incidents as $incident): ?><option value="<?= e((string) $incident['id']) ?>" <?= $val('incident_id') === (string) $incident['id'] ? 'selected' : '' ?>><?= e(disaster_incident_label($incident)) ?></option><?php endforeach; ?></select><?= $field_error('incident_id') ?></div>
                <div><label class="form-label" for="center_id">Evacuation center <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('center_id') ?>" id="center_id" name="center_id" required data-summary-label="Center"><option value="">Select center</option><?php foreach ($centers as $center): $persons = $occupancy[(int) $center['id']]['persons'] ?? 0; $space = (int) $center['capacity'] - $persons; $full = disaster_center_effective_status($center, $persons) === 'full'; ?><option value="<?= e((string) $center['id']) ?>" <?= $val('center_id') === (string) $center['id'] && !$full ? 'selected' : '' ?> <?= $full ? 'disabled' : '' ?>><?= e($center['name']) ?> — <?= $full ? '(Full)' : e((string) $space) . ' of ' . e((string) $center['capacity']) . ' spaces left' ?></option><?php endforeach; ?></select><?= $field_error('center_id') ?></div>
            </div>
        </fieldset>
        <fieldset class="resident-section">
            <legend>Family</legend>
            <?php $picker_selected = $family ? ['name' => residents_full_name($family['resident']), 'meta' => $family['household_id'] ? 'Family: ' . $family['label'] . ' · ' . $family['members'] . ' members' : 'No household · checked in alone'] : null; require __DIR__ . '/layout/disaster_family_picker.php'; ?>
            <div class="resident-grid drr-family-extra">
                <?php if ($track_members): ?>
                    <div class="resident-grid-full" data-drr-member-list>
                        <span class="form-label d-block" id="members-label">Family members who came <span class="resident-required" aria-hidden="true">*</span></span>
                        <div class="drr-member-checks" role="group" aria-labelledby="members-label" data-drr-member-checks>
                            <?php foreach ($family_rows as $member): ?>
                                <label class="form-check drr-member-check"><input class="form-check-input" type="checkbox" name="member_ids[]" value="<?= e((string) $member['id']) ?>" <?= in_array((int) $member['id'], $ticked, true) ? 'checked' : '' ?> data-member-name="<?= e(residents_full_name($member)) ?>"> <span><strong><?= e(residents_full_name($member)) ?></strong> <span class="drr-muted"><?= e(disaster_age_label($member['birth_date'])) ?></span> <?= disaster_group_badges($member['groups']) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <p class="drr-hint drr-hint-below" data-drr-member-hint><?= $family_rows === [] ? 'Choose a family above: its members are listed here, all ticked. Untick anyone who did not come.' : 'Untick anyone who did not come.' ?></p>
                        <input type="hidden" value="" data-drr-member-summary data-summary-label="Members">
                    </div>
                    <div><label class="form-label" for="family_members">Persons checked in</label><input class="form-control<?= $field_class('family_members') ?>" type="number" id="family_members" name="family_members" value="<?= e($val('family_members')) ?>" readonly tabindex="-1" data-drr-family-members data-summary-label="Persons"><div class="form-text">Counted from the ticked members.</div><?= $field_error('family_members') ?></div>
                <?php else: ?>
                    <div><label class="form-label" for="family_members">Family members checked in <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('family_members') ?>" type="number" id="family_members" name="family_members" min="1" max="50" step="1" inputmode="numeric" value="<?= e($val('family_members')) ?>" required data-drr-family-members data-summary-label="Persons"><div class="form-text">Filled in from the household's members; change it if not everyone came.</div><?= $field_error('family_members') ?></div>
                <?php endif; ?>
                <div><label class="form-label" for="arrived_at">Arrival date and time <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('arrived_at') ?>" type="datetime-local" id="arrived_at" name="arrived_at" value="<?= e($val('arrived_at')) ?>" max="<?= e(date('Y-m-d\TH:i')) ?>" required data-summary-label="Arrived"><?= $field_error('arrived_at') ?></div>
                <div class="resident-grid-full"><label class="form-label" for="remarks">Remarks</label><input class="form-control<?= $field_class('remarks') ?>" id="remarks" name="remarks" maxlength="500" value="<?= e($val('remarks')) ?>" placeholder="e.g. With a senior citizen needing a wheelchair"><?= $field_error('remarks') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="Check in this family?" data-dialog-message="The center is marked Full automatically when it reaches its capacity." data-dialog-confirm="Check In" data-dialog-dismiss="Cancel">Check In</button>
            <a class="btn btn-light" href="disaster_evacuation.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/disaster.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/disaster.js')) ?>"></script>
