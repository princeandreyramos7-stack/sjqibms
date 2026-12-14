<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_prep.php';
disaster_require_manage();
$connection = db();
if (!disaster_prep_ready($connection)) { flash('disaster_error', 'Hazard areas need their database table first.'); redirect('disaster_hazards.php'); }

// Add: choose the hazard, then click the risk level (Low / Medium / High) of each area it affects; one entry is saved
// per area. The Puroks are those of the Purok list in Residents (a Purok added there appears here automatically; its
// DRR area is created when a hazard is first saved for it). A building not in the list can be typed and is added to
// Areas when saved. Edit: one entry, so one area.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$record = $id ? disaster_prep_find($connection, 'hazard', $id) : null;
if ($id && !$record) { http_response_code(404); exit('Hazard area not found.'); }
if ($record && $record['archived_at'] !== null) { flash('disaster_error', 'Restore this entry before editing it.'); redirect('disaster_hazards.php?archived=1'); }
$is_edit = $record !== null;
$fields = disaster_hazard_fields();
$values = $record ? array_intersect_key($record, array_flip($fields)) : ['area_id' => '', 'hazard_type' => '', 'hazard_other' => '', 'risk_level' => '', 'families_at_risk' => '', 'notes' => ''];
// The level clicked per area (area id => level) and the areas typed on the form (name, level).
$chosen = $is_edit ? [(string) $record['area_id'] => (string) $record['risk_level']] : [];
$chosen_puroks = [];   // purok code => level, for a Purok of the Residents list that has no DRR area yet
$typed = [];
$errors = [];
$form_error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $levels_of = static fn (string $key): array => array_filter(is_array($_POST[$key] ?? null) ? array_map(static fn ($level): string => is_string($level) ? $level : '', $_POST[$key]) : [], static fn (string $level): bool => $level !== '');
    $chosen = $levels_of('risk');
    $chosen_puroks = $levels_of('purok_risk');
    if (!$is_edit) {
        $names = is_array($_POST['new_area'] ?? null) ? $_POST['new_area'] : [];
        $levels = is_array($_POST['new_risk'] ?? null) ? $_POST['new_risk'] : [];
        foreach ($names as $n => $name) if (is_string($name) && trim($name) !== '') $typed[] = ['name' => residents_collapse($name), 'risk' => is_string($levels[$n] ?? null) ? $levels[$n] : ''];
    }
    if ($is_edit) {
        // One entry is one area: exactly one level is clicked. A Purok of the Residents list without a DRR area gets one.
        $picked = count($chosen) + count($chosen_puroks);
        $area_id = $picked === 1 && $chosen !== [] ? (string) array_key_first($chosen) : '';
        $level = $area_id !== '' ? $chosen[$area_id] : '';
        if ($picked === 1 && $chosen_puroks !== [] && verify_csrf_token($_POST['csrf_token'] ?? null)) {
            $code = (string) array_key_first($chosen_puroks);
            $level = $chosen_puroks[$code];
            $purok_names = residents_purok_options();
            if (isset($purok_names[$code])) { $area_id = (string) disaster_purok_area_create($connection, $code, $purok_names[$code]); $chosen = [$area_id => $level]; $chosen_puroks = []; }
        }
        $validated = disaster_hazard_validate($connection, ['area_id' => $area_id, 'risk_level' => $level] + $_POST, $record);
        $values = $validated['values'];
        $errors = $validated['errors'];
        if ($picked !== 1) { unset($errors['area_id'], $errors['risk_level']); $errors['areas'] = $picked === 0 ? 'Click the risk level of the area.' : 'This entry is for one area. To record the hazard for more areas, use Add Hazard Area.'; }
        elseif (isset($errors['area_id']) || isset($errors['risk_level'])) { $errors['areas'] = $errors['area_id'] ?? $errors['risk_level']; unset($errors['area_id'], $errors['risk_level']); }
    } else {
        $validated = disaster_hazard_validate_many($connection, $_POST);
        $values = $validated['values'] + ['area_id' => '', 'risk_level' => ''];
        $errors = $validated['errors'];
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    elseif ($is_edit && (string) ($_POST['form_updated_at'] ?? '') !== (string) $record['updated_at']) $form_error = 'This record was changed by another action after you opened it. Reload the page to review the latest information.';
    if ($form_error === null && $errors === []) {
        try {
            if ($is_edit) {
                $label = disaster_area($connection, (int) $values['area_id'])['name'] . ' — ' . disaster_hazard_label($values);
                [, $message] = disaster_prep_save($connection, 'hazard', $fields, $values, $record, $label);
            } else {
                $count = disaster_hazard_create_many($connection, $values, $validated['entries']);
                $message = disaster_hazard_label($values) . ' was added for ' . ($count === 1 ? $validated['entries'][0]['name'] : $count . ' areas') . '.';
            }
            flash('disaster_success', $message);
            redirect('disaster_hazards.php');
        } catch (PDOException) {
            $form_error = 'The entry could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            $form_error = $exception->getMessage();
        }
    }
}

// Rows: "All Puroks", every Purok of the Residents list (by its DRR area when it has one), then the buildings. An edited
// entry keeps its own area even when that is no longer listed (an archived Purok or a deactivated area).
$areas = disaster_areas($connection, $record ? (int) $record['area_id'] : null);
$families_label = static fn (int $count): string => number_format($count) . ' ' . ($count === 1 ? 'family' : 'families');
$area_groups = ['Puroks' => [], 'Buildings' => []];
foreach ($areas as $area) if ($area['area_type'] === 'all_puroks') $area_groups['Puroks'][] = ['key' => (string) $area['id'], 'input' => 'risk[' . $area['id'] . ']', 'name' => (string) $area['name'], 'note' => disaster_area_types()['all_puroks'], 'active' => (int) $area['is_active'] === 1, 'area' => (string) $area['id'], 'kind' => 'all'];
$listed = [];
foreach (disaster_hazard_puroks($connection) as $code => $purok) {
    $note = 'Purok · ' . $families_label($purok['families']);
    if ($purok['area'] !== null) { $listed[(int) $purok['area']['id']] = true; $area_groups['Puroks'][] = ['key' => (string) $purok['area']['id'], 'input' => 'risk[' . $purok['area']['id'] . ']', 'name' => $purok['name'], 'note' => $note, 'active' => true, 'area' => (string) $purok['area']['id'], 'kind' => 'purok']; }
    else $area_groups['Puroks'][] = ['key' => 'p' . $code, 'input' => 'purok_risk[' . $code . ']', 'name' => $purok['name'], 'note' => $note, 'active' => true, 'area' => '', 'code' => (string) $code, 'kind' => 'purok'];
}
foreach ($areas as $area) {
    if ($area['area_type'] === 'place') $area_groups['Buildings'][] = ['key' => (string) $area['id'], 'input' => 'risk[' . $area['id'] . ']', 'name' => (string) $area['name'], 'note' => disaster_area_types()['place'], 'active' => (int) $area['is_active'] === 1, 'area' => (string) $area['id'], 'kind' => 'place'];
    elseif ($area['area_type'] === 'purok' && $record && (int) $record['area_id'] === (int) $area['id'] && !isset($listed[(int) $area['id']])) $area_groups['Puroks'][] = ['key' => (string) $area['id'], 'input' => 'risk[' . $area['id'] . ']', 'name' => (string) $area['name'], 'note' => 'Purok (no longer in the Purok list)', 'active' => (int) $area['is_active'] === 1, 'area' => (string) $area['id'], 'kind' => 'purok'];
}
$area_groups = array_filter($area_groups);
$recorded = disaster_hazard_recorded($connection, $record ? (int) $record['id'] : null);
$current_type = (string) ($values['hazard_type'] ?? '');
$risk_levels = disaster_risk_levels();
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => (string) ($values[$field] ?? '');
// Low / Medium / High buttons of one area (radio inputs; a second click on the chosen level clears it, see disaster.js).
$risk_buttons = static function (string $name, string $label, string $current, bool $taken) use ($risk_levels): string {
    $html = '<div class="drr-risk-pick" role="radiogroup" aria-label="Risk level for ' . e($label) . '">';
    foreach ($risk_levels as $value => $text) $html .= '<label class="drr-risk-option drr-risk-option-' . e($value) . '"><input type="radio" name="' . e($name) . '" value="' . e($value) . '"' . ($current === $value && !$taken ? ' checked' : '') . ($taken ? ' disabled' : '') . '><span>' . e($text) . '</span></label>';
    return $html . '</div>';
};
$page_title = $is_edit ? 'Edit Hazard Area' : 'Add Hazard Area'; $active_page = 'disaster';
$page_styles = ['assets/css/disaster.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="disaster_hazards.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1><?= e($page_title) ?></h1><p><?= $is_edit ? 'Each hazard is recorded once per area.' : 'Choose the hazard, then click the risk level of each area it affects. Each area is saved as its own entry.' ?></p></div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post" data-drr-hazard-form>
        <?= csrf_field() ?>
        <?php if ($is_edit): ?><input type="hidden" name="form_updated_at" value="<?= e($record['updated_at']) ?>"><?php endif; ?>
        <fieldset class="resident-section">
            <legend>Hazard</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="hazard_type">Hazard type <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('hazard_type') ?>" id="hazard_type" name="hazard_type" required data-drr-hazard-type data-summary-label="Hazard"><option value="">Select hazard</option><?php foreach (disaster_hazard_types() + ($val('hazard_type') === 'storm_surge' ? ['storm_surge' => 'Storm surge (no longer offered)'] : []) as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('hazard_type') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $field_error('hazard_type') ?></div>
                <div data-drr-hazard-other><label class="form-label" for="hazard_other">Describe the hazard <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('hazard_other') ?>" id="hazard_other" name="hazard_other" maxlength="100" value="<?= e($val('hazard_other')) ?>" placeholder="e.g. Tornado, sinkhole" data-summary-label="Other hazard"><?= $field_error('hazard_other') ?></div>
                <div class="resident-grid-full">
                    <span class="form-label d-block" id="drr-area-heading"><?= $is_edit ? 'Area and risk level' : 'Areas and risk level' ?> <span class="resident-required" aria-hidden="true">*</span></span>
                    <p class="drr-area-hint"><?= $is_edit ? 'Click the risk level of the area; choosing another area moves this entry to it.' : 'Click a risk level to include an area; click it again to remove it. A level on All Puroks applies to every Purok; change a Purok only if its level is different. Greyed-out areas already have this hazard (edit those in the list).' ?></p>
                    <div class="drr-area-pick<?= isset($errors['areas']) ? ' is-invalid' : '' ?>" role="group" aria-labelledby="drr-area-heading" data-drr-area-pick data-single="<?= $is_edit ? '1' : '0' ?>" data-recorded="<?= e(json_encode($recorded, JSON_THROW_ON_ERROR)) ?>">
                        <?php foreach ($area_groups as $group => $rows): ?>
                            <p class="drr-area-group"><?= e($group) ?></p>
                            <?php foreach ($rows as $row): $taken = $current_type !== '' && $row['area'] !== '' && isset($recorded[$current_type][$row['area']]); $current = $row['area'] !== '' ? ($chosen[$row['area']] ?? '') : ($chosen_puroks[$row['code']] ?? ''); ?>
                                <div class="drr-area-row" data-drr-area-row data-area="<?= e($row['area']) ?>" data-name="<?= e($row['name']) ?>"<?= $row['kind'] === 'all' ? ' data-all' : ($row['kind'] === 'purok' ? ' data-purok' : '') ?>>
                                    <div class="drr-area-name"><strong title="<?= e($row['name']) ?>"><?= e($row['name']) ?><?= $row['active'] ? '' : ' (inactive)' ?></strong><small data-drr-area-note data-kind="<?= e($row['note']) ?>"><?= $taken ? 'Recorded: ' . e($risk_levels[$recorded[$current_type][$row['area']]] ?? '') : e($row['note']) ?></small></div>
                                    <?= $risk_buttons($row['input'], $row['name'], $current, $taken) ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                        <div data-drr-area-new-rows>
                            <?php foreach ($typed as $n => $row): ?>
                                <div class="drr-area-row" data-drr-area-row data-new data-name="<?= e($row['name']) ?>">
                                    <div class="drr-area-name"><strong><?= e($row['name']) ?></strong><small>New building</small><input type="hidden" name="new_area[<?= e((string) $n) ?>]" value="<?= e($row['name']) ?>"></div>
                                    <div class="drr-area-new-actions"><?= $risk_buttons('new_risk[' . $n . ']', $row['name'], $row['risk'], false) ?><button class="btn doc-action-btn is-view drr-area-remove" type="button" data-drr-area-remove aria-label="Remove <?= e($row['name']) ?>">&times;</button></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <input type="hidden" data-summary-label="<?= $is_edit ? 'Area' : 'Areas' ?>" data-drr-area-summary>
                    <?= $field_error('areas') ?>
                    <?php if (!$is_edit): ?>
                        <div class="drr-area-add">
                            <input class="form-control" type="text" maxlength="120" placeholder="Building not in the list? e.g. Covered Court" aria-label="New area name" autocomplete="off" data-drr-area-new data-summary-skip>
                            <button class="btn doc-action-btn is-primary" type="button" data-drr-area-add>+ Add area</button>
                        </div>
                        <div class="form-text drr-area-add-help" data-drr-area-add-help>Buildings only, added when you save. Puroks come from Residents (<?php if (residents_can_manage() && residents_groups_ready($connection)): ?><a href="resident_groups.php?type=purok">Manage Puroks</a><?php else: ?>Manage Puroks<?php endif; ?>).</div>
                    <?php endif; ?>
                </div>
                <?php // Families are counted automatically from Households (shown on each Purok above); an older typed value is kept as it is. ?>
                <input type="hidden" name="families_at_risk" value="<?= e($val('families_at_risk')) ?>">
                <div class="resident-grid-full"><label class="form-label" for="notes">Notes</label><textarea class="form-control<?= $field_class('notes') ?>" id="notes" name="notes" rows="3" maxlength="1000" placeholder="Exact location, warning signs, safe routes" data-summary-label="Notes"><?= e($val('notes')) ?></textarea><?php if (!$is_edit): ?><div class="form-text">Saved on each area's entry.</div><?php endif; ?><?= $field_error('notes') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="<?= $is_edit ? 'Save changes to this entry?' : 'Add this hazard?' ?>" data-dialog-message="<?= $is_edit ? 'The change will be recorded in the Audit Logs.' : 'One entry is saved for each area. The change will be recorded in the Audit Logs.' ?>" data-dialog-confirm="<?= $is_edit ? 'Save Changes' : 'Add Hazard Area' ?>" data-dialog-dismiss="Cancel"><?= $is_edit ? 'Save Changes' : 'Add Hazard Area' ?></button>
            <a class="btn btn-light" href="disaster_hazards.php" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/disaster.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/disaster.js')) ?>"></script>
