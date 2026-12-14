<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster.php';
disaster_require_manage();
$connection = db();
if (!disaster_ready($connection)) { flash('disaster_error', 'Disaster Management needs its database tables first.'); redirect('disaster.php'); }
if (!disaster_details_ready($connection)) { flash('disaster_error', 'Records cannot be added or edited until the database update 20261205_drr_record_details.sql is imported. No records have been changed.'); redirect('disaster.php'); }
if (!disaster_form_ready($connection)) { flash('disaster_error', 'Records cannot be added or edited until the database update 20261207_drr_record_form.sql is imported. No records have been changed.'); redirect('disaster.php'); }

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$record = $id ? disaster_find($connection, $id) : null;
if ($id && !$record) { http_response_code(404); exit('DRR record not found.'); }
if ($record && $record['archived_at'] !== null) { flash('disaster_error', 'Restore this record before editing it.'); redirect('disaster_view.php?id=' . $id); }
$is_edit = $record !== null;
// Two kinds of record, each with its own button and form: an Incident (a disaster that happened) or an Activity (a drill,
// preparedness or mitigation activity). A saved record keeps its kind; only the type of activity can change.
$kind = $record ? ($record['record_type'] === 'incident' ? 'incident' : 'activity') : (($_GET['kind'] ?? '') === 'activity' ? 'activity' : 'incident');
$kind_label = $kind === 'incident' ? 'Incident' : 'Activity';
$fields = disaster_fields();
$me = current_user();
$id_list = static fn (?string $list): array => array_map('intval', array_filter(explode(',', (string) $list)));
$all_areas = disaster_areas($connection, null, true);
$area_by_id = [];
foreach ($all_areas as $area) $area_by_id[(int) $area['id']] = $area;
$whole_ids = array_keys(array_filter($area_by_id, static fn (array $area): bool => $area['area_type'] === 'all_puroks'));
$purok_ids_of = static fn (array $ids): array => array_values(array_filter($ids, static fn (int $area_id): bool => ($area_by_id[$area_id]['area_type'] ?? '') === 'purok'));

// A stored record → the form: Whole barangay when its area is All Puroks (the ticked Puroks are then its Most affected
// puroks), otherwise its Puroks. A building saved as an affected area by an older version is shown as a note.
$legacy_places = [];
if ($record) {
    $stored_areas = $id_list($record['area_ids']);
    $whole = array_intersect($stored_areas, $whole_ids) !== [];
    $values = array_intersect_key($record, array_flip($fields)) + [
        'venue_name' => (string) ($record['venue_name'] ?? ''),
        'whole_barangay' => $whole,
        'area_ids' => $whole ? $purok_ids_of($id_list($record['priority_area_ids'])) : $purok_ids_of($stored_areas),
    ];
    foreach ($stored_areas as $area_id) if (($area_by_id[$area_id]['area_type'] ?? '') === 'place') $legacy_places[] = $area_by_id[$area_id]['name'];
} else {
    $values = ['title' => '', 'record_type' => $kind === 'incident' ? 'incident' : '', 'hazard_type' => '', 'whole_barangay' => false, 'area_ids' => [], 'venue_area_id' => '', 'venue_name' => '', 'started_at' => date('Y-m-d H:i'), 'ended_at' => '', 'status' => disaster_default_status($kind === 'incident' ? 'incident' : ''), 'description' => '', 'incident_details' => '', 'affected_families' => '', 'affected_persons' => '', 'casualties_dead' => '', 'casualties_injured' => '', 'casualties_missing' => '', 'warning_level' => '', 'barangay_action' => 'none', 'handled_by' => ''];
}
$errors = [];
$form_error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = $_POST;
    if ($kind === 'incident') $input['record_type'] = 'incident';
    // An activity's puroks are optional: none ticked = the whole barangay; ticked ones = only those puroks.
    if ($kind === 'activity') $input['whole_barangay'] = array_filter((array) ($input['area_ids'] ?? [])) === [] ? '1' : '';
    $validated = disaster_validate($connection, $input, $record);
    $values = $validated['values'];
    $errors = $validated['errors'];
    if ($kind === 'activity' && $values['record_type'] === 'incident') $errors['record_type'] = 'Select the type of activity. An incident is added with Add Incident.';
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    elseif ($is_edit && (string) ($_POST['form_updated_at'] ?? '') !== (string) $record['updated_at']) $form_error = 'This record was changed by another action after you opened it. Reload the page to review the latest information.';
    if ($form_error === null && $errors === []) {
        $params = array_intersect_key($values, array_flip($fields)) + ['user' => $me['id']];
        // The record's affected areas and Most affected puroks are link rows: replaced as a set (the record itself is
        // never deleted).
        $save_links = static function (string $table, int $record_id, array $area_ids) use ($connection): void {
            $connection->prepare("DELETE FROM $table WHERE record_id = :id")->execute(['id' => $record_id]);
            $insert = $connection->prepare("INSERT INTO $table (record_id, area_id) VALUES (:record, :area)");
            foreach ($area_ids as $area_id) $insert->execute(['record' => $record_id, 'area' => $area_id]);
        };
        $sorted = static function (array $ids): array { sort($ids); return $ids; };
        try {
            $connection->beginTransaction();
            // A typed venue that is not in Manage Areas yet is added there as a Building; a deactivated one is turned
            // back on. Both are part of this save (rolled back with it).
            if ($values['venue_new'] !== null) {
                $connection->prepare("INSERT INTO drr_areas (name, area_type, created_by) VALUES (:name, 'place', :user)")->execute(['name' => $values['venue_new'], 'user' => $me['id']]);
                $values['venue_area_id'] = (int) $connection->lastInsertId();
                residents_audit($connection, 'disaster_area', $values['venue_area_id'], 'disaster_area_created', ['name' => $values['venue_new'], 'type' => 'Building', 'source' => 'Venue on a DRR record']);
            } elseif ($values['venue_reactivate'] !== null) {
                $connection->prepare('UPDATE drr_areas SET is_active = 1 WHERE id = :id')->execute(['id' => $values['venue_reactivate']]);
                residents_audit($connection, 'disaster_area', $values['venue_reactivate'], 'disaster_area_status_changed', ['name' => $values['venue_name'], 'active' => 'yes', 'source' => 'Venue on a DRR record']);
            }
            if (array_key_exists('venue_area_id', $params)) $params['venue_area_id'] = $values['venue_area_id'];
            if ($is_edit) {
                $locked = disaster_find($connection, $id, true);
                if (!$locked || $locked['updated_at'] !== $record['updated_at'] || $locked['archived_at'] !== null) throw new RuntimeException('This record was changed by another action after you opened it. Reload the page to review the latest information.');
                $changed = array_values(array_filter($fields, static fn (string $f): bool => $f !== 'area_id' && $f !== 'record_date' && (string) ($values[$f] ?? '') !== (string) ($locked[$f] ?? '')));
                $areas_changed = $sorted($id_list($locked['area_ids'])) !== $sorted($values['area_ids']);
                $priority_changed = $sorted($id_list($locked['priority_area_ids'])) !== $sorted($values['priority_area_ids']);
                if ($areas_changed) $changed[] = 'areas';
                if ($priority_changed) $changed[] = 'most_affected_puroks';
                if ($changed !== []) {
                    $set = implode(', ', array_map(static fn (string $f): string => "$f = :$f", $fields));
                    $connection->prepare("UPDATE drr_records SET $set, updated_by = :user WHERE id = :id")->execute($params + ['id' => $id]);
                    if ($areas_changed) $save_links('drr_record_areas', $id, $values['area_ids']);
                    if ($priority_changed) $save_links('drr_record_priority_areas', $id, $values['priority_area_ids']);
                    disaster_audit($connection, $id, 'disaster_record_updated', ['reference' => $locked['reference_no'], 'changed_fields' => $changed] + (in_array('status', $changed, true) ? ['status_from' => $locked['status'], 'status_to' => $values['status']] : []));
                }
                $saved_id = $id;
                $message = $changed === [] ? 'No changes were made to this record.' : $locked['reference_no'] . ' was updated.';
            } else {
                $reference = disaster_next_reference($connection);
                $columns = implode(', ', $fields);
                $placeholders = implode(', ', array_map(static fn (string $f): string => ":$f", $fields));
                $connection->prepare("INSERT INTO drr_records (reference_no, ref_year, ref_seq, $columns, created_by, updated_by) VALUES (:reference_no, :ref_year, :ref_seq, $placeholders, :user, :updater)")->execute($params + $reference + ['updater' => $me['id']]);
                $saved_id = (int) $connection->lastInsertId();
                $save_links('drr_record_areas', $saved_id, $values['area_ids']);
                $save_links('drr_record_priority_areas', $saved_id, $values['priority_area_ids']);
                disaster_audit($connection, $saved_id, 'disaster_record_created', ['reference' => $reference['reference_no'], 'record_type' => $values['record_type'], 'status' => $values['status']]);
                $message = $reference['reference_no'] . ' was added.';
            }
            $connection->commit();
            flash('disaster_success', $message);
            redirect('disaster_view.php?id=' . $saved_id);
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = ($exception->errorInfo[1] ?? 0) === 1062 ? 'Another record was saved at the same moment. Please submit again.' : 'The record could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getMessage();
        }
        // Shown again on the form: the ticked Puroks (Most affected ones when Whole barangay is ticked).
        $values['area_ids'] = $values['whole_barangay'] ? $values['priority_area_ids'] : $values['area_ids'];
    } else {
        $values['area_ids'] = $values['whole_barangay'] ? $values['priority_area_ids'] : $values['area_ids'];
    }
}

// Puroks: active ones, plus any inactive one already on the record. (Venue suggestions: disaster_venue_suggestions().)
$kept_ids = $record ? array_merge($id_list($record['area_ids']), $id_list($record['priority_area_ids']), [(int) ($record['venue_area_id'] ?? 0)]) : [];
$offered = static fn (array $area): bool => (int) $area['is_active'] === 1 || in_array((int) $area['id'], $kept_ids, true);
$puroks = array_values(array_filter($all_areas, static fn (array $area): bool => $area['area_type'] === 'purok' && $offered($area)));
$members = disaster_members($connection, $record && $record['handled_by'] ? (int) $record['handled_by'] : null);
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => (string) ($values[$field] ?? '');
// Stored "2026-12-05 08:30:00" → "2026-12-05T08:30" for the date & time field (anything else is shown as typed).
$datetime_val = static fn (string $field): string => preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $val($field), $m) ? $m[1] . 'T' . $m[2] : $val($field);
$selected_puroks = array_map('intval', (array) ($values['area_ids'] ?? []));
$whole_checked = !empty($values['whole_barangay']);

// Options of each list; a value stored by an older version that is no longer offered stays listed on its record so it is
// not lost (checked again on save).
$types = array_filter(disaster_form_types(), static fn (string $label, string $value): bool => ($value === 'incident') === ($kind === 'incident'), ARRAY_FILTER_USE_BOTH);
if ($val('record_type') !== '' && $val('record_type') !== 'incident' && !isset($types[$val('record_type')])) $types[$val('record_type')] = disaster_types()[$val('record_type')] ?? $val('record_type');
$hazards = disaster_form_hazards();
if ($val('hazard_type') !== '' && !isset($hazards[$val('hazard_type')])) $hazards[$val('hazard_type')] = disaster_record_hazards()[$val('hazard_type')] ?? $val('hazard_type');
$alert_levels = disaster_form_alert_levels();
if ($val('warning_level') !== '' && !isset($alert_levels[$val('warning_level')])) $alert_levels[$val('warning_level')] = disaster_warning_levels()[$val('warning_level')] ?? $val('warning_level');
$status_sets = ['incident' => disaster_type_statuses('incident'), '' => disaster_type_statuses('')];
$status_options = $status_sets[$val('record_type') === 'incident' ? 'incident' : ''];
$status_defaults = ['incident' => disaster_default_status('incident'), '' => disaster_default_status('')];

// Text fields follow the type and status: incidents have "What happened" and "Actions taken"; activities have
// "Description / Purpose", and "Actions taken / Results" only once Ongoing or Completed (hidden while Planned or
// Cancelled; a text already written stays on the record). assets/js/disaster.js switches them as the choices change.
$is_incident_form = $val('record_type') === 'incident';
$show_actions = $is_incident_form || in_array($val('status'), ['ongoing', 'completed'], true);
$cancel = $is_edit ? 'disaster_view.php?id=' . $record['id'] : 'disaster.php';
$page_title = ($is_edit ? 'Edit ' : 'Add ') . $kind_label; $active_page = 'disaster';
$page_styles = ['assets/css/disaster.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="<?= e($cancel) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1><?= e($page_title) ?></h1><p><?= $is_edit ? 'Record ' . e($record['reference_no']) . '. The reference number never changes.' : 'The reference number (DRR-' . e(date('Y')) . '-NN) is assigned automatically when the record is saved.' . ($kind === 'incident' ? ' Affected families, casualties and the barangay action are added later with Edit, once they are known.' : '') ?></p></div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post" data-drr-record-form>
        <?= csrf_field() ?>
        <?php if ($is_edit): ?><input type="hidden" name="form_updated_at" value="<?= e($record['updated_at']) ?>"><?php endif; ?>

        <fieldset class="resident-section">
            <legend><?= e($kind_label) ?></legend>
            <div class="resident-grid">
                <div class="resident-grid-full"><label class="form-label" for="title">Title <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('title') ?>" id="title" name="title" maxlength="150" value="<?= e($val('title')) ?>" required placeholder="<?= $kind === 'incident' ? 'e.g. Flooding along the river in Purok 3' : 'e.g. Typhoon preparedness briefing' ?>" data-summary-label="Title"><?= $field_error('title') ?></div>
                <?php // Where it is: right after the title, so the form starts with the affected areas. ?>
                <div class="resident-grid-full" data-drr-areas<?= $kind === 'activity' ? ' data-empty-summary="Whole barangay"' : '' ?>>
                    <?php if ($kind === 'incident'): ?>
                    <span class="form-label" id="areas-label">Affected areas <span class="resident-required" aria-hidden="true">*</span></span>
                    <div class="drr-checks<?= $field_class('area_ids') ?>" role="group" aria-labelledby="areas-label">
                        <label class="form-check"><input class="form-check-input" type="checkbox" name="whole_barangay" value="1" <?= $whole_checked ? 'checked' : '' ?> data-drr-whole> <strong>Whole barangay</strong></label>
                    </div>
                    <span class="form-label drr-purok-label" id="puroks-label" data-drr-purok-label data-label-whole="Most affected puroks (need evacuation or rescue)" data-label-puroks="Affected puroks"><?= $whole_checked ? 'Most affected puroks (need evacuation or rescue)' : 'Affected puroks' ?></span>
                    <?php else: ?>
                    <span class="form-label" id="puroks-label">Puroks covered <span class="form-text d-inline">(optional)</span></span>
                    <?php endif; ?>
                    <div class="drr-checks<?= $field_class('area_ids') ?>" role="group" aria-labelledby="puroks-label">
                        <?php foreach ($puroks as $purok): ?>
                            <label class="form-check"><input class="form-check-input" type="checkbox" name="area_ids[]" value="<?= e((string) $purok['id']) ?>" <?= in_array((int) $purok['id'], $selected_puroks, true) ? 'checked' : '' ?> data-area-label="<?= e($purok['name']) ?>"> <?= e($purok['name']) ?><?= (int) $purok['is_active'] === 1 ? '' : ' (inactive)' ?></label>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" value="" data-drr-areas-summary data-summary-label="Affected areas">
                    <div class="form-text" data-drr-areas-help><?= $kind === 'incident' ? 'Tick Whole barangay, the affected puroks, or both (then the puroks are the most affected ones). At least one is required.' : 'Only if the activity is for certain puroks. Leave blank if it is for the whole barangay.' ?></div>
                    <?php if ($legacy_places !== []): ?><div class="form-text">Saved before as the area: <?= e(implode(', ', $legacy_places)) ?> (a building). <?= $kind === 'incident' ? 'Tick the affected puroks or Whole barangay' : 'Tick the puroks covered, or leave them blank for the whole barangay' ?><?= in_array($val('record_type'), disaster_venue_record_types(), true) ? ', and choose it as the Venue' : '' ?>.</div><?php endif; ?>
                    <?= $field_error('area_ids') ?>
                </div>
                <?php if ($kind === 'incident'): ?>
                <input type="hidden" name="record_type" value="incident" data-drr-type>
                <?php else: ?>
                <div><label class="form-label" for="record_type">Type of activity <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('record_type') ?>" id="record_type" name="record_type" required data-drr-type data-summary-label="Type"><option value="">Select type</option><?php foreach ($types as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('record_type') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $field_error('record_type') ?></div>
                <?php endif; ?>
                <div data-drr-hazard-block data-types="<?= e(implode(',', disaster_hazard_record_types())) ?>"><label class="form-label" for="hazard_type">Hazard <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('hazard_type') ?>" id="hazard_type" name="hazard_type" required data-summary-label="Hazard"><option value="">Select hazard</option><?php foreach ($hazards as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('hazard_type') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><div class="form-text">For incidents and drills.</div><?= $field_error('hazard_type') ?></div>
                <div data-drr-venue-block data-types="<?= e(implode(',', disaster_venue_record_types())) ?>"><label class="form-label" for="venue_name">Venue</label><div class="drr-search-box drr-venue-box" data-drr-venue data-action="disaster_venue_action.php" data-venues="<?= e(json_encode(array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => $row['name']], disaster_venue_suggestions($connection)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>"><input class="form-control<?= $field_class('venue_name') ?>" id="venue_name" name="venue_name" maxlength="120" value="<?= e($val('venue_name')) ?>" placeholder="Type or choose a building" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="venue-list" data-drr-venue-input data-summary-label="Venue"><div class="case-lookup-results drr-dropdown" id="venue-list" role="listbox" aria-label="Venues" data-drr-venue-list hidden></div></div><div class="form-text" data-drr-venue-help>Building where it is held. Choose one, or type a new name to add it. Remove an old one with ×.</div><?= $field_error('venue_name') ?></div>
                <div><label class="form-label" for="started_at">Start date &amp; time <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('started_at') ?>" type="datetime-local" id="started_at" name="started_at" value="<?= e($datetime_val('started_at')) ?>" required data-drr-start data-summary-label="Start"><?= $field_error('started_at') ?></div>
                <div><label class="form-label" for="ended_at">End date &amp; time</label><input class="form-control<?= $field_class('ended_at') ?>" type="datetime-local" id="ended_at" name="ended_at" value="<?= e($datetime_val('ended_at')) ?>" data-drr-end data-summary-label="End"><div class="form-text">Leave blank while it is still going on. It cannot be earlier than the start.</div><?= $field_error('ended_at') ?></div>
                <div><label class="form-label" for="status">Status <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('status') ?>" id="status" name="status" required data-drr-status data-statuses="<?= e(json_encode($status_sets, JSON_THROW_ON_ERROR)) ?>" data-defaults="<?= e(json_encode($status_defaults, JSON_THROW_ON_ERROR)) ?>" data-summary-label="Status"><?php foreach ($status_options as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('status') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><div class="form-text" data-drr-status-help><?= $val('record_type') === 'incident' ? 'Incident: Monitoring → Ongoing → Recovery → Closed.' : 'Activity: Planned → Ongoing → Completed or Cancelled.' ?></div><?= $field_error('status') ?></div>
                <div><label class="form-label" for="handled_by">Handled by</label><select class="form-select<?= $field_class('handled_by') ?>" id="handled_by" name="handled_by" data-summary-label="Handled by"><option value="">Not assigned</option><?php foreach ($members as $member): ?><option value="<?= e((string) $member['id']) ?>" <?= $val('handled_by') === (string) $member['id'] ? 'selected' : '' ?>><?= e($member['name']) ?><?= $member['position'] ? ' — ' . e($member['position']) : '' ?><?= $member['archived_at'] !== null ? ' (archived)' : '' ?></option><?php endforeach; ?></select><div class="form-text"><?= $members === [] ? 'No BDRRMC members yet. Add them on ' : 'BDRRMC members from ' ?><a href="disaster_contacts.php">BDRRMC &amp; Hotlines</a>.</div><?= $field_error('handled_by') ?></div>
                <div data-drr-alert-block data-types="<?= e(implode(',', disaster_hazard_record_types())) ?>"><label class="form-label" for="warning_level">Alert level</label><select class="form-select<?= $field_class('warning_level') ?>" id="warning_level" name="warning_level" data-summary-label="Alert level"><option value="">None</option><?php foreach ($alert_levels as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('warning_level') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><div class="form-text">PAGASA wind signal or rainfall warning. For incidents and drills.</div><?= $field_error('warning_level') ?></div>
                <div class="resident-grid-full" data-drr-description><label class="form-label" for="description" data-label-incident="What happened" data-label-activity="Description / Purpose"><?= $is_incident_form ? 'What happened' : 'Description / Purpose' ?></label><textarea class="form-control<?= $field_class('description') ?>" id="description" name="description" rows="3" maxlength="2000" placeholder="<?= $is_incident_form ? 'What happened' : 'What will be done and why' ?>" data-placeholder-incident="What happened" data-placeholder-activity="What will be done and why"><?= e($val('description')) ?></textarea><?= $field_error('description') ?></div>
                <div class="resident-grid-full" data-drr-actions-field<?= $show_actions ? '' : ' hidden' ?>><label class="form-label" for="incident_details" data-label-incident="Actions taken" data-label-activity="Actions taken / Results"><?= $is_incident_form ? 'Actions taken' : 'Actions taken / Results' ?></label><textarea class="form-control<?= $field_class('incident_details') ?>" id="incident_details" name="incident_details" rows="3" maxlength="2000" placeholder="<?= $is_incident_form ? 'What the barangay did: rescue, evacuation, relief, clearing' : 'What was done and the results' ?>" data-placeholder-incident="What the barangay did: rescue, evacuation, relief, clearing" data-placeholder-activity="What was done and the results"><?= e($val('incident_details')) ?></textarea><?= $field_error('incident_details') ?></div>
            </div>
        </fieldset>

        <?php // Incident Details (barangay action, affected and casualty counts) are rarely known when an incident is first
        // recorded, so they are filled in later with Edit Incident (left blank / None when it is added). ?>
        <?php if ($kind === 'incident' && $is_edit): ?>
        <fieldset class="resident-section" data-drr-incident>
            <legend>Incident Details</legend>
            <p class="drr-hint">Leave a count blank if it is not known yet.</p>
            <div class="resident-grid">
                <div><label class="form-label" for="barangay_action">Barangay action</label><select class="form-select<?= $field_class('barangay_action') ?>" id="barangay_action" name="barangay_action" data-summary-label="Barangay action"><?php foreach (disaster_barangay_actions() as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('barangay_action') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><div class="form-text">What the barangay ordered, separate from the PAGASA alert level.</div><?= $field_error('barangay_action') ?></div>
                <div><label class="form-label" for="affected_families">Affected families</label><input class="form-control<?= $field_class('affected_families') ?>" type="number" id="affected_families" name="affected_families" min="0" max="10000" step="1" inputmode="numeric" value="<?= e($val('affected_families')) ?>" data-summary-label="Affected families"><?= $field_error('affected_families') ?></div>
                <div><label class="form-label" for="affected_persons">Affected persons</label><input class="form-control<?= $field_class('affected_persons') ?>" type="number" id="affected_persons" name="affected_persons" min="0" max="100000" step="1" inputmode="numeric" value="<?= e($val('affected_persons')) ?>" data-summary-label="Affected persons"><?= $field_error('affected_persons') ?></div>
                <div><label class="form-label" for="casualties_dead">Dead</label><input class="form-control<?= $field_class('casualties_dead') ?>" type="number" id="casualties_dead" name="casualties_dead" min="0" max="10000" step="1" inputmode="numeric" value="<?= e($val('casualties_dead')) ?>" data-summary-label="Dead"><?= $field_error('casualties_dead') ?></div>
                <div><label class="form-label" for="casualties_injured">Injured</label><input class="form-control<?= $field_class('casualties_injured') ?>" type="number" id="casualties_injured" name="casualties_injured" min="0" max="10000" step="1" inputmode="numeric" value="<?= e($val('casualties_injured')) ?>" data-summary-label="Injured"><?= $field_error('casualties_injured') ?></div>
                <div><label class="form-label" for="casualties_missing">Missing</label><input class="form-control<?= $field_class('casualties_missing') ?>" type="number" id="casualties_missing" name="casualties_missing" min="0" max="10000" step="1" inputmode="numeric" value="<?= e($val('casualties_missing')) ?>" data-summary-label="Missing"><?= $field_error('casualties_missing') ?></div>
            </div>
        </fieldset>
        <?php endif; ?>

        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="<?= e($is_edit ? 'Save changes to this ' . strtolower($kind_label) . '?' : 'Add this ' . strtolower($kind_label) . '?') ?>" data-dialog-message="<?= $is_edit ? 'The changes will be recorded in the Audit Logs.' : 'A reference number will be assigned automatically.' ?>" data-dialog-confirm="<?= e($is_edit ? 'Save Changes' : 'Add ' . $kind_label) ?>" data-dialog-dismiss="Cancel"><?= e($is_edit ? 'Save Changes' : 'Add ' . $kind_label) ?></button>
            <a class="btn btn-light" href="<?= e($cancel) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/disaster.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/disaster.js')) ?>"></script>
