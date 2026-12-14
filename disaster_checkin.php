<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_response.php';
disaster_require_manage();
$connection = db();
if (!disaster_response_ready($connection)) { flash('disaster_error', 'Evacuation tracking needs its database tables first.'); redirect('disaster_evacuation.php'); }

// Check in one or more families at an evacuation center for an incident, all at once (same arrival time). Each family
// comes from the resident chosen (their household, or the resident alone) with the members who came. Capacity,
// Closed/Full centers and double check-ins are enforced on the server (disaster_checkin_families: all or nothing).
$values = ['incident_id' => (string) ($_GET['incident'] ?? ''), 'center_id' => (string) ($_GET['center'] ?? ''), 'arrived_at' => date('Y-m-d\TH:i'), 'families' => []];
$track_members = disaster_members_ready($connection);   // members are ticked one by one (migration 20261206_drr_evacuee_members)
$errors = [];
$family_errors = [];
$form_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        // Nothing is saved: the form is shown again as it was sent.
        $form_error = 'Your session expired. Please review the form and submit again.';
        $values = disaster_checkin_values($_POST);
    } else {
        try {
            $result = disaster_checkin_families($connection, $_POST);
            if (isset($result['ids'])) { flash('disaster_success', $result['message']); redirect('disaster_evacuation.php'); }
            $errors = $result['errors'];
            $values = $result['values'];
            $family_errors = $result['family_errors'];
        } catch (PDOException) {
            $form_error = 'The check-in could not be saved. No changes were made.';
            $values = disaster_checkin_values($_POST);
        }
    }
}

$incidents = disaster_open_incidents($connection);
// Only Open centers (Standby and Closed must be opened first); a center whose evacuees reach its capacity is listed as Full
// and cannot be chosen.
$centers = $connection->query("SELECT id, name, capacity, status FROM drr_evacuation_centers WHERE archived_at IS NULL AND status IN ('open', 'full') ORDER BY name")->fetchAll();
$occupancy = disaster_center_occupancy($connection);
// The families already on the form (shown again after an error), for assets/js/disaster.js to draw as cards: the
// resident chosen, the family, its members (ticked as sent), the remarks and the problem found, if any.
$family_cards = [];
foreach ($values['families'] as $entry) {
    $family = disaster_family_for_resident($connection, (int) $entry['resident_id']);
    if ($family === null) continue;
    $open = disaster_open_checkin($connection, $family['key']);
    $family_cards[] = [
        'id' => (int) $entry['resident_id'],
        'family' => $family['key'],
        'name' => residents_full_name($family['resident']),
        'meta' => $family['household_id'] ? 'Family: ' . $family['label'] . ' · ' . $family['members'] . ' member' . ($family['members'] === 1 ? '' : 's') : 'No household · checked in alone',
        'members' => $family['members'],
        'checked_in' => $open ? 'Already checked in at ' . $open['center_name'] : null,
        'list' => $track_members ? array_map(static fn (array $member): array => [
            'id' => (int) $member['id'],
            'name' => residents_full_name($member),
            'age' => disaster_age_label($member['birth_date']),
            'groups' => array_map(static fn (string $group): array => ['key' => $group, 'label' => disaster_vulnerable_short_label($group)], $member['groups']),
            'checked' => in_array((int) $member['id'], $entry['member_ids'], true),
        ], disaster_family_member_rows($connection, $family)) : null,
        'count' => $entry['family_members'],
        'remarks' => $entry['remarks'],
        'error' => $family_errors[(int) $entry['resident_id']] ?? null,
    ];
}
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => (string) ($values[$field] ?? '');
$page_title = 'Check In Families'; $active_page = 'disaster';
$page_styles = ['assets/css/disaster.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="disaster_evacuation.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1>Check In Families</h1><p>Add one or more families and check them in together. Choose any member of a family: the household is added with all its members. A resident without a household is added alone.</p></div></div>
    <?php if ($incidents === []): ?><div class="dashboard-status warning" role="status">There is no ongoing incident. Record the incident first in the Records tab (Type: Incident).</div><?php endif; ?>
    <?php if ($centers === []): ?><div class="dashboard-status warning" role="status">No evacuation center is open. Open a center first in the Evacuation Centers tab.</div><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post" data-drr-family-form>
        <?= csrf_field() ?>
        <fieldset class="resident-section">
            <legend>Incident &amp; Center</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="incident_id">Incident <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('incident_id') ?>" id="incident_id" name="incident_id" required data-summary-label="Incident"><option value="">Select incident</option><?php foreach ($incidents as $incident): ?><option value="<?= e((string) $incident['id']) ?>" <?= $val('incident_id') === (string) $incident['id'] ? 'selected' : '' ?>><?= e(disaster_incident_label($incident)) ?></option><?php endforeach; ?></select><?= $field_error('incident_id') ?></div>
                <div><label class="form-label" for="center_id">Evacuation center <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('center_id') ?>" id="center_id" name="center_id" required data-summary-label="Center" data-drr-checkin-center><option value="">Select center</option><?php foreach ($centers as $center): $persons = $occupancy[(int) $center['id']]['persons'] ?? 0; $space = (int) $center['capacity'] - $persons; $full = disaster_center_effective_status($center, $persons) === 'full'; ?><option value="<?= e((string) $center['id']) ?>" data-space="<?= e((string) max(0, $space)) ?>" data-name="<?= e($center['name']) ?>" <?= $val('center_id') === (string) $center['id'] && !$full ? 'selected' : '' ?> <?= $full ? 'disabled' : '' ?>><?= e($center['name']) ?> — <?= $full ? '(Full)' : e((string) $space) . ' of ' . e((string) $center['capacity']) . ' spaces left' ?></option><?php endforeach; ?></select><?= $field_error('center_id') ?></div>
            </div>
        </fieldset>
        <fieldset class="resident-section">
            <legend>Families</legend>
            <?php $picker_selected = null; $picker_multiple = true; require __DIR__ . '/layout/disaster_family_picker.php'; ?>
            <div class="drr-family-list-head">
                <span class="form-label" id="families-label">Families to check in <span class="resident-required" aria-hidden="true">*</span></span>
                <span class="drr-muted" data-drr-family-count>None yet</span>
            </div>
            <?= $field_error('families') ?>
            <div class="drr-family-list" role="group" aria-labelledby="families-label" data-drr-family-list data-track-members="<?= $track_members ? '1' : '0' ?>" data-families="<?= e(json_encode($family_cards, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>"></div>
            <p class="drr-hint drr-hint-below" data-drr-family-empty>No family added yet. Pick a resident above: their family is added here with all members ticked. Untick anyone who did not come.</p>
            <input type="hidden" value="" data-drr-family-summary data-summary-label="Families">
            <div class="resident-grid drr-family-extra">
                <div><label class="form-label" for="persons_total">Persons checked in</label><input class="form-control" type="number" id="persons_total" value="" readonly tabindex="-1" data-drr-family-total data-summary-label="Persons"><div class="form-text" data-drr-space-hint>Counted from the ticked members of all the families.</div></div>
                <div><label class="form-label" for="arrived_at">Arrival date and time <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('arrived_at') ?>" type="datetime-local" id="arrived_at" name="arrived_at" value="<?= e($val('arrived_at')) ?>" max="<?= e(date('Y-m-d\TH:i')) ?>" required data-summary-label="Arrived"><div class="form-text">The same for every family on the list.</div><?= $field_error('arrived_at') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="Check in these families?" data-dialog-message="The center is marked Full automatically when it reaches its capacity." data-dialog-confirm="Check In" data-dialog-dismiss="Cancel">Check In</button>
            <a class="btn btn-light" href="disaster_evacuation.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/disaster.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/disaster.js')) ?>"></script>
