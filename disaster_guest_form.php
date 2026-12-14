<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_response.php';
disaster_require_manage();
$connection = db();
if (!disaster_response_ready($connection)) { flash('disaster_error', 'Evacuation tracking needs its database tables first.'); redirect('disaster_evacuation.php'); }
if (!disaster_members_ready($connection)) { flash('disaster_error', 'Non-resident evacuees can be added after the database update 20261206_drr_evacuee_members.sql is imported. No records have been changed.'); redirect('disaster_evacuation.php'); }

// Add a non-resident evacuee (not in the barangay's resident records) and the companions with them. They count in the
// center's occupancy and in the evacuee reports. Capacity and Standby/Closed/Full centers are enforced on the server.
$values = ['incident_id' => (string) ($_GET['incident'] ?? ''), 'center_id' => (string) ($_GET['center'] ?? ''), 'full_name' => '', 'sex' => '', 'age' => '', 'home_address' => '', 'contact_number' => '', 'companions' => '0', 'arrived_at' => date('Y-m-d\TH:i'), 'remarks' => ''];
$errors = [];
$form_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $form_error = 'Your session expired. Please review the form and submit again.';
        $values = array_merge($values, array_intersect_key(array_map(static fn ($v): string => is_string($v) ? $v : '', $_POST), $values));
    } else {
        try {
            $result = disaster_guest_checkin($connection, $_POST);
            if (isset($result['id'])) { flash('disaster_success', $result['message']); redirect('disaster_evacuation.php'); }
            $errors = $result['errors'];
            $values = $result['values'];
        } catch (PDOException) {
            $form_error = 'The check-in could not be saved. No changes were made.';
        }
    }
}

$incidents = disaster_open_incidents($connection);
$centers = $connection->query("SELECT id, name, capacity, status FROM drr_evacuation_centers WHERE archived_at IS NULL AND status IN ('open', 'full') ORDER BY name")->fetchAll();
$occupancy = disaster_center_occupancy($connection);
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => (string) ($values[$field] ?? '');
$page_title = 'Add Non-resident Evacuee'; $active_page = 'disaster';
$page_styles = ['assets/css/disaster.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="disaster_evacuation.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1>Add Non-resident Evacuee</h1><p>For evacuees who are not in the barangay's resident records, such as travellers or relatives from another barangay. Residents are checked in with Check In Family.</p></div></div>
    <?php if ($incidents === []): ?><div class="dashboard-status warning" role="status">There is no ongoing incident. Record the incident first in the Incidents tab (Type: Incident).</div><?php endif; ?>
    <?php if ($centers === []): ?><div class="dashboard-status warning" role="status">No evacuation center is open. Open a center first in the Evacuation Centers tab.</div><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post">
        <?= csrf_field() ?>
        <fieldset class="resident-section">
            <legend>Incident &amp; Center</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="incident_id">Incident <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('incident_id') ?>" id="incident_id" name="incident_id" required data-summary-label="Incident"><option value="">Select incident</option><?php foreach ($incidents as $incident): ?><option value="<?= e((string) $incident['id']) ?>" <?= $val('incident_id') === (string) $incident['id'] ? 'selected' : '' ?>><?= e(disaster_incident_label($incident)) ?></option><?php endforeach; ?></select><?= $field_error('incident_id') ?></div>
                <div><label class="form-label" for="center_id">Evacuation center <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('center_id') ?>" id="center_id" name="center_id" required data-summary-label="Center"><option value="">Select center</option><?php foreach ($centers as $center): $persons = $occupancy[(int) $center['id']]['persons'] ?? 0; $space = (int) $center['capacity'] - $persons; $full = disaster_center_effective_status($center, $persons) === 'full'; ?><option value="<?= e((string) $center['id']) ?>" <?= $val('center_id') === (string) $center['id'] && !$full ? 'selected' : '' ?> <?= $full ? 'disabled' : '' ?>><?= e($center['name']) ?> — <?= $full ? '(Full)' : e((string) $space) . ' of ' . e((string) $center['capacity']) . ' spaces left' ?></option><?php endforeach; ?></select><?= $field_error('center_id') ?></div>
            </div>
        </fieldset>
        <fieldset class="resident-section">
            <legend>Evacuee</legend>
            <div class="resident-grid">
                <div class="resident-grid-full"><label class="form-label" for="full_name">Full name <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('full_name') ?>" id="full_name" name="full_name" data-input-filter="name" maxlength="150" value="<?= e($val('full_name')) ?>" required placeholder="e.g. Maria Santos" data-summary-label="Name"><?= $field_error('full_name') ?></div>
                <div><label class="form-label" for="sex">Sex</label><select class="form-select<?= $field_class('sex') ?>" id="sex" name="sex" data-summary-label="Sex"><option value="">Not given</option><option value="male" <?= $val('sex') === 'male' ? 'selected' : '' ?>>Male</option><option value="female" <?= $val('sex') === 'female' ? 'selected' : '' ?>>Female</option></select><?= $field_error('sex') ?></div>
                <div><label class="form-label" for="age">Age</label><input class="form-control<?= $field_class('age') ?>" type="number" id="age" name="age" min="0" max="120" step="1" inputmode="numeric" value="<?= e($val('age')) ?>" data-summary-label="Age"><?= $field_error('age') ?></div>
                <div class="resident-grid-full"><label class="form-label" for="home_address">Home barangay / town <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('home_address') ?>" id="home_address" name="home_address" maxlength="150" value="<?= e($val('home_address')) ?>" required placeholder="e.g. Brgy. Rang-ayan, Roxas, Isabela" data-summary-label="From"><?= $field_error('home_address') ?></div>
                <div><label class="form-label" for="contact_number">Contact number</label><input class="form-control<?= $field_class('contact_number') ?>" type="tel" id="contact_number" name="contact_number" data-input-filter="phone" maxlength="16" inputmode="numeric" value="<?= e($val('contact_number')) ?>" placeholder="e.g. 0917 123 4567" data-summary-label="Contact"><div class="form-text">PH mobile number (09XXXXXXXXX).</div><?= $field_error('contact_number') ?></div>
                <div><label class="form-label" for="companions">Companions</label><input class="form-control<?= $field_class('companions') ?>" type="number" id="companions" name="companions" min="0" max="30" step="1" inputmode="numeric" value="<?= e($val('companions')) ?>" data-summary-label="Companions"><div class="form-text">Persons with them, not counting the evacuee.</div><?= $field_error('companions') ?></div>
                <div><label class="form-label" for="arrived_at">Arrival date and time <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('arrived_at') ?>" type="datetime-local" id="arrived_at" name="arrived_at" value="<?= e($val('arrived_at')) ?>" max="<?= e(date('Y-m-d\TH:i')) ?>" required data-summary-label="Arrived"><?= $field_error('arrived_at') ?></div>
                <div class="resident-grid-full"><label class="form-label" for="remarks">Remarks</label><input class="form-control<?= $field_class('remarks') ?>" id="remarks" name="remarks" maxlength="500" value="<?= e($val('remarks')) ?>" placeholder="e.g. Stranded traveller, with an infant"><?= $field_error('remarks') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="Check in this evacuee?" data-dialog-message="The evacuee and companions count in the center's occupancy." data-dialog-confirm="Check In" data-dialog-dismiss="Cancel">Check In</button>
            <a class="btn btn-light" href="disaster_evacuation.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
