<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/assistance.php';
assistance_require_manage();
$connection = db();
if (!assistance_ready($connection)) { flash('assistance_error', 'Relief & Assistance needs its database update first.'); redirect('assistance.php'); }

// Give Assistance (new record) or Edit (?id=). A new record is Given now (stock deducted) or Scheduled (nothing deducted
// until it is marked as Given). A Scheduled record can be edited fully; a Given record only its details (purpose,
// receiver, relationship, document no., remarks, source details, incident and disbursement link) — a different item,
// quantity, amount or beneficiary needs Void and a new record. Void records cannot be edited.
$id = filter_var($_GET['id'] ?? $_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$entry = $id ? assistance_find($connection, $id) : null;
if ($id && ($entry === null || $entry['status'] === 'void' || !assistance_record_visible($connection, $entry))) { http_response_code(404); exit('Record not found or cannot be edited.'); }
$is_edit = $entry !== null;
$limited = $is_edit && $entry['status'] === 'given';
$values = $is_edit ? assistance_values_from($entry, assistance_items($connection, (int) $entry['id'])) : assistance_input([
    // New form: Household by default (a group is chosen on purpose); a link for one family (evacuation) opens it for
    // that household or resident.
    'beneficiary_type' => ctype_digit((string) ($_GET['resident'] ?? '')) && !ctype_digit((string) ($_GET['household'] ?? '')) ? 'resident' : 'household',
    'resident_id' => (string) ($_GET['resident'] ?? ''), 'household_id' => (string) ($_GET['household'] ?? ''),
    'incident_id' => (string) ($_GET['incident'] ?? ''), 'given_on' => date('Y-m-d'),
]);
$errors = [];
$form_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string) ($_POST['form_token'] ?? '');
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $form_error = 'Your session expired. Please review the form and submit again.';
        $values = assistance_input($_POST);
    } elseif (!$is_edit && !assistance_form_token_valid($token)) {
        $form_error = 'This form was already submitted. Check the Relief & Assistance list before recording it again.';
        $values = assistance_input($_POST);
    } else {
        try {
            $result = $is_edit ? assistance_update($connection, (int) $entry['id'], $_POST, (string) ($_POST['form_updated_at'] ?? '')) : assistance_create($connection, $_POST);
            if (isset($result['redirect'])) {
                assistance_form_token_used($token);
                flash('assistance_success', $result['message']);
                redirect($result['redirect']);
            }
            if (isset($result['id'])) {
                if (!$is_edit) assistance_form_token_used($token);
                flash('assistance_success', $result['message']);
                redirect('assistance_view.php?id=' . $result['id']);
            }
            $errors = $result['errors'];
            $values = $result['values'];
            if (isset($errors['form'])) { $form_error = $errors['form']; unset($errors['form']); }
        } catch (PDOException) {
            $form_error = 'The record could not be saved. No changes were made to the records or to Inventory stock.';
            $values = assistance_input($_POST);
        }
    }
}

// Beneficiary shown in the picker.
$selected = null;
$household_members = null;   // current members, for the household "Received by" list
if ($values['beneficiary_type'] === 'household' && ctype_digit($values['household_id'])) {
    $household = assistance_household($connection, (int) $values['household_id']);
    if ($household) $household_members = assistance_household_members($connection, (int) $household['id']);
    if ($household) $selected = ['name' => assistance_household_label($household), 'meta' => residents_purok_label((string) $household['purok']) . ' · ' . (int) $household['members'] . ' member' . ((int) $household['members'] === 1 ? '' : 's'), 'groups' => assistance_beneficiary_groups('household', $household), 'receiver' => trim(residents_full_name($household))];
} elseif ($values['beneficiary_type'] === 'resident' && ctype_digit($values['resident_id'])) {
    $resident = assistance_resident($connection, (int) $values['resident_id']);
    if ($resident && ($resident['status'] === 'active' || $limited)) $selected = ['name' => residents_full_name($resident), 'meta' => residents_purok_label((string) $resident['purok']), 'groups' => assistance_beneficiary_groups('resident', $resident), 'receiver' => residents_full_name($resident)];
}
if ($limited) $selected['groups'] = assistance_group_list((string) $entry['priority_groups']);
if (!$is_edit && $_SERVER['REQUEST_METHOD'] !== 'POST' && $selected && $values['received_by'] === '') $values['received_by'] = $selected['receiver'];

$incidents = disaster_recovery_incidents($connection, $entry['incident_id'] ?? null);
$items = assistance_plannable_items($connection);
$finance_options = assistance_finance_options($connection, $entry ? (int) $entry['id'] : null, $entry && $entry['finance_transaction_id'] !== null ? (int) $entry['finance_transaction_id'] : null);
// In-kind items ticked on the form (item id => quantity as typed), kept when the form is shown again.
$chosen = [];
foreach ($values['lines'] as $line) if (ctype_digit((string) $line['item_id'])) $chosen[(int) $line['item_id']] = (string) $line['quantity'];
$stored_lines = $limited ? assistance_items($connection, (int) $entry['id']) : [];
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$val = static fn (string $field): string => is_scalar($values[$field] ?? null) ? (string) $values[$field] : '';
$form_token = $is_edit ? '' : assistance_form_token();
$page_title = $is_edit ? 'Edit ' . $entry['reference_no'] : 'Give Assistance'; $active_page = 'assistance';
$page_styles = ['assets/css/disaster.css', 'assets/css/assistance.css'];
$back = $is_edit ? 'assistance_view.php?id=' . $entry['id'] : 'assistance.php';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="<?= e($back) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div>
        <h1><?= $is_edit ? 'Edit ' . e($entry['reference_no']) : 'Give Assistance' ?></h1>
        <p><?php if ($limited): ?>This record is Given. Only its details can be changed; to change the beneficiary, item, quantity or amount, void it and record it again.<?php elseif ($is_edit): ?>This record is Scheduled. Everything can still be changed; nothing is deducted from Inventory until it is marked as Given.<?php else: ?>Record relief or assistance for one or more households, or for one or more residents (Individual). Two or more are recorded as one payout to claim. The reference number (AST-<?= e(date('Y')) ?>-####) is assigned on save.<?php endif; ?></p>
    </div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert"><?= array_diff_key($errors, ['confirm_duplicate' => true, 'confirm_minors' => true]) === [] ? 'Please confirm below before saving.' : 'Please correct the highlighted fields.' ?></div><?php endif; ?>
    <form method="post" data-ast-form data-ast-limited="<?= $limited ? '1' : '0' ?>">
        <?= csrf_field() ?>
        <?php if ($is_edit): ?><input type="hidden" name="id" value="<?= e((string) $entry['id']) ?>"><input type="hidden" name="form_updated_at" value="<?= e($entry['updated_at']) ?>"><?php else: ?><input type="hidden" name="form_token" value="<?= e($form_token) ?>"><?php endif; ?>

        <?php if (!$is_edit): ?>
        <fieldset class="resident-section">
            <legend>Record As</legend>
            <div class="ast-choice-row" role="radiogroup" aria-label="Record as">
                <label class="ast-choice"><input type="radio" name="record_as" value="given" <?= $values['record_as'] === 'given' ? 'checked' : '' ?> data-ast-record-as> <span><strong>Given now</strong><small>Items are deducted from Inventory today.</small></span></label>
                <label class="ast-choice"><input type="radio" name="record_as" value="scheduled" <?= $values['record_as'] === 'scheduled' ? 'checked' : '' ?> data-ast-record-as> <span><strong>Scheduled</strong><small>Planned; nothing is deducted until it is marked as Given.</small></span></label>
            </div>
            <p class="drr-hint" data-ast-group-note hidden>Two or more are recorded as Scheduled: one payout with a record for each. Mark each one as Given on the Claim List when they claim it.</p>
        </fieldset>
        <?php endif; ?>

        <fieldset class="resident-section">
            <legend>Beneficiary</legend>
            <?php
            // Related incident (optional: financial, educational and other assistance has none). Chosen first: the
            // Purok of the beneficiary list follows its affected area, and can still be changed.
            $incident_puroks = assistance_incident_puroks($connection, array_column($incidents, 'id'));
            ?>
            <div class="resident-grid ast-incident-row">
                <div><label class="form-label" for="incident_id">Related incident</label><select class="form-select<?= $field_class('incident_id') ?>" id="incident_id" name="incident_id" data-summary-label="Incident" data-ast-incident><option value="">None (not disaster relief)</option><?php foreach ($incidents as $incident): ?><option value="<?= e((string) $incident['id']) ?>" <?= $val('incident_id') === (string) $incident['id'] ? 'selected' : '' ?> data-ast-puroks="<?= e(implode(',', $incident_puroks[(int) $incident['id']] ?? [])) ?>"><?= e(disaster_incident_label($incident)) ?></option><?php endforeach; ?></select><div class="form-text">Optional. For relief after a typhoon, flood, fire or other incident recorded in Disaster Management; leave it as None for financial, educational and other assistance.</div><div class="form-text ast-incident-area" data-ast-incident-area aria-live="polite" hidden></div><?= $field_error('incident_id') ?></div>
            </div>
            <?php if ($limited): ?>
                <input type="hidden" name="beneficiary_type" value="<?= e($values['beneficiary_type']) ?>">
                <p class="resident-static"><strong><?= e((string) ($selected['name'] ?? assistance_beneficiary_label($entry))) ?></strong> · <?= e(assistance_beneficiary_purok($entry)) ?> <?= assistance_group_badges((string) $entry['priority_groups']) ?></p>
            <?php else: ?>
                <span class="form-label d-block">Beneficiary <span class="resident-required" aria-hidden="true">*</span></span>
                <?php
                // Household (families) or Individual (residents): tick one or more from the list; the Sector beside the
                // Purok narrows it, and "Select all" ticks everyone in the list (PWD, Solo Parents, a sector...). The
                // former Group choice is no longer offered; its payouts keep working, and the server still accepts it.
                $group_choices = assistance_payout_groups();
                $by_group = false;
                $current_mode = $values['beneficiary_choice'] === 'resident' ? 'resident' : 'household';
                $modes = ['household' => ['Household', $is_edit ? 'One family; pick it from the list.' : 'Tick one or more families from the list.']]
                    + (!$is_edit || $current_mode === 'resident' ? ['resident' => ['Individual', $is_edit ? 'One resident; pick the name from the list.' : 'Tick one or more residents from the list.']] : []);
                ?>
                <div class="ast-choice-row" role="radiogroup" aria-label="Beneficiary">
                    <?php foreach ($modes as $mode => [$mode_label, $mode_note]): ?>
                        <label class="ast-choice"><input type="radio" name="beneficiary_type" value="<?= e($mode) ?>" <?= $current_mode === $mode ? 'checked' : '' ?> data-ast-type> <span><strong><?= e($mode_label) ?></strong><small><?= e($mode_note) ?></small></span></label>
                    <?php endforeach; ?>
                </div>
                <?php
                // New record: several households or residents can be ticked (two or more become one Scheduled payout).
                // The one already chosen (a link, or the form shown again) is passed with its members for "Received by".
                $household_multi = !$is_edit;
                $initial_household = null;
                if ($household_multi && $selected && $values['beneficiary_type'] === 'household') $initial_household = ['id' => (string) $values['household_id'], 'purok' => (string) ($household['purok'] ?? ''), 'name' => $selected['name'], 'members' => $household_members ?? [], 'receiver' => $selected['receiver']];
                if ($household_multi && $selected && $values['beneficiary_type'] === 'resident') $initial_household = ['id' => (string) $values['resident_id'], 'purok' => (string) ($resident['purok'] ?? ''), 'name' => $selected['name'], 'receiver' => $selected['receiver']];
                ?>
                <div class="health-resident-picker" data-ast-picker data-ast-multi="<?= $household_multi ? '1' : '0' ?>" <?= $initial_household ? 'data-ast-initial="' . e((string) json_encode($initial_household)) . '"' : '' ?>>
                    <input type="hidden" name="resident_id" value="<?= e($values['beneficiary_type'] === 'resident' && $selected ? $values['resident_id'] : '') ?>" data-ast-id="resident">
                    <input type="hidden" name="household_id" value="<?= e($values['beneficiary_type'] === 'household' && $selected ? $values['household_id'] : '') ?>" data-ast-id="household">
                    <div class="drr-selected<?= $selected ? '' : ' is-empty' ?>" data-ast-selected>
                        <div><strong data-ast-name><?= $selected ? e($selected['name']) : 'No beneficiary selected' ?></strong><span data-ast-meta><?= $selected ? e($selected['meta']) : 'Type a name, or click the box to see the list.' ?></span><span class="ast-selected-tags" data-ast-tags><?= $selected ? assistance_group_badges($selected['groups']) : '' ?></span></div>
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-ast-change <?= $selected ? '' : 'hidden' ?>>Change</button>
                    </div>
                    <div data-ast-search <?= $selected ? 'hidden' : '' ?>>
                        <div class="drr-search-grid ast-filter-grid">
                            <?php if (!$is_edit): ?><div data-ast-group-field <?= $by_group ? '' : 'hidden' ?>><label class="form-label" for="ast-group">Group <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('beneficiary') ?>" id="ast-group" name="beneficiary_group" data-ast-group-select data-summary-skip><option value="">Select group</option><?php foreach ($group_choices as $group_value => $group_label): ?><option value="<?= e($group_value) ?>" <?= $values['beneficiary_choice'] === $group_value ? 'selected' : '' ?>><?= e($group_label) ?></option><?php endforeach; ?></select></div><?php endif; ?>
                            <?php // Search first (wide), then the Purok and Sector filters; the list is under them, across the full width. ?>
                            <div class="drr-search-box" data-ast-search-box>
                                <label class="form-label" for="ast-query" data-ast-query-label><?= ['household' => 'Household', 'households' => 'Household', 'pwd' => 'PWD', 'solo_parent' => 'Solo Parent', 'senior' => 'Senior Citizen'][$values['beneficiary_choice']] ?? assistance_sector_groups()[$values['beneficiary_choice']] ?? 'Resident' ?> <span class="resident-required" aria-hidden="true">*</span></label>
                                <input class="form-control<?= $field_class('beneficiary') ?>" type="search" id="ast-query" placeholder="Search a name" autocomplete="off" maxlength="100" data-ast-query data-summary-skip aria-controls="ast-list">
                            </div>
                            <div><label class="form-label" for="ast-purok">Purok <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('beneficiary') ?>" id="ast-purok" name="group_purok" data-ast-purok data-summary-skip><option value="">Select Purok</option><option value="all" <?= $values['group_purok'] === 'all' || $values['group_purok'] === '' ? 'selected' : '' ?> data-ast-all-puroks>All Puroks</option><?php foreach (disaster_vulnerable_puroks($connection) as $purok_value): ?><option value="<?= e($purok_value) ?>" <?= $values['group_purok'] === (string) $purok_value ? 'selected' : '' ?>><?= e(residents_purok_label($purok_value)) ?></option><?php endforeach; ?></select></div>
                            <?php // Household / Individual: narrow the list to a sector (for a household, one with a member in it). A list filter only, not saved. ?>
                            <div data-ast-sector-field <?= $by_group ? 'hidden' : '' ?>><label class="form-label" for="ast-sector">Sector</label><select class="form-select" id="ast-sector" data-ast-sector data-summary-skip><option value="">All sectors</option><?php foreach (assistance_priority_groups() + assistance_sector_groups() as $sector_value => $sector_label): ?><option value="<?= e($sector_value) ?>"><?= e($sector_label) ?></option><?php endforeach; ?></select></div>
                        </div>
                        <?php // The households (or residents) of the Purok, listed open under the filters across the full width; tick (or click) one. ?>
                        <div class="case-lookup-results ast-pick-list" id="ast-list" role="listbox" aria-label="Beneficiaries" data-ast-results hidden></div>
                        <p class="drr-hint drr-hint-below" data-ast-hint <?= $by_group ? 'hidden' : '' ?>><?= $by_group ? '' : ($household_multi ? 'Choose a Purok: its ' . ($current_mode === 'resident' ? 'residents' : 'households') . ' are listed below. Tick each one that receives it, or search.' : 'Choose a Purok: its ' . ($current_mode === 'resident' ? 'residents' : 'households') . ' are listed below. Click one to choose it, or search.') ?></p>
                        <?php if ($household_multi): ?>
                            <?php // Household: the households ticked (from any Purok); two or more are recorded as one payout. ?>
                            <div class="ast-bulk-tools" data-ast-hh-tools hidden>
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-ast-hh-all>Select all</button>
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-ast-hh-clear>Clear selection</button>
                            </div>
                            <div class="ast-picked" data-ast-hh-picked hidden>
                                <p class="ast-picked-title"><span data-ast-hh-title>Selected households</span> (<span data-ast-hh-count>0</span>)</p>
                                <ul class="ast-picked-list" data-ast-hh-list></ul>
                                <p class="drr-hint" data-ast-hh-note aria-live="polite"></p>
                            </div>
                        <?php endif; ?>
                        <div class="ast-bulk" data-ast-bulk hidden>
                            <?php // Everyone in the group, or only the names ticked (educational assistance and other assistance for some of the group). ?>
                            <div class="ast-choice-row ast-pick-row" role="radiogroup" aria-label="Who receives it">
                                <label class="ast-choice is-compact"><input type="radio" name="group_pick" value="everyone" <?= ($values['group_pick'] ?? 'everyone') === 'everyone' ? 'checked' : '' ?> data-ast-pick> <span><strong>Everyone in the group</strong></span></label>
                                <label class="ast-choice is-compact"><input type="radio" name="group_pick" value="selected" <?= ($values['group_pick'] ?? 'everyone') === 'selected' ? 'checked' : '' ?> data-ast-pick> <span><strong>Only the names I select</strong></span></label>
                            </div>
                            <p class="ast-bulk-count" data-ast-bulk-count aria-live="polite"></p>
                            <p class="ast-bulk-check" data-ast-bulk-check hidden></p>
                            <div class="ast-bulk-tools" data-ast-bulk-tools hidden>
                                <button class="btn btn-sm btn-outline-secondary" type="button" aria-expanded="false" aria-controls="ast-bulk-list" data-ast-bulk-toggle>Show the list</button>
                                <input class="form-control form-control-sm ast-bulk-search" type="search" placeholder="Search a name in the list" data-input-filter="name" maxlength="100" autocomplete="off" aria-label="Search a name in the list" data-ast-bulk-search data-summary-skip hidden>
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-ast-pick-all hidden>Select all shown</button>
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-ast-pick-clear hidden>Clear selection</button>
                            </div>
                            <?php $picked_names = !$is_edit && (in_array($values['beneficiary_choice'], ['household', 'resident'], true) || ($values['group_pick'] ?? '') === 'selected') ? assistance_pick_names($connection, in_array($values['beneficiary_choice'], ['household', 'households'], true), $values['selected_ids']) : []; ?>
                            <div class="ast-picked" data-ast-picked-view hidden>
                                <p class="ast-picked-title">Selected (<span data-ast-picked-count>0</span>)</p>
                                <ul class="ast-picked-list" data-ast-picked-list></ul>
                                <div data-ast-picked-inputs><?php foreach ($picked_names as $picked_id => $picked_name): ?><input type="hidden" name="selected_ids[]" value="<?= e((string) $picked_id) ?>" data-name="<?= e($picked_name) ?>"><?php endforeach; ?></div>
                            </div>
                            <div id="ast-bulk-list" data-ast-bulk-list hidden><ul class="ast-bulk-names" data-ast-bulk-names></ul></div>
                        </div>
                        <noscript><p class="resident-static">Choosing a beneficiary needs JavaScript. Please enable JavaScript.</p></noscript>
                    </div>
                </div>
            <?php endif; ?>
            <?= $field_error('beneficiary') ?>
        </fieldset>

        <fieldset class="resident-section">
            <legend>Assistance</legend>
            <?php if ($limited): ?>
                <dl class="activity-detail-list ast-static-list">
                    <div><dt>Category</dt><dd><?= e(assistance_category_label($entry['assistance_type'])) ?></dd></div>
                    <div><dt>Form</dt><dd><?= e(assistance_forms()[assistance_form_of($entry)] ?? '') ?></dd></div>
                    <div><dt>Given</dt><dd><?= e(assistance_given_text($entry, $stored_lines)) ?></dd></div>
                    <div><dt>Source</dt><dd><?= e(assistance_sources()[(string) $entry['source']] ?? 'Not recorded') ?></dd></div>
                </dl>
                <input type="hidden" name="assistance_form" value="<?= e(assistance_form_of($entry)) ?>" data-ast-form-fixed>
                <input type="hidden" name="source" value="<?= e((string) $entry['source']) ?>" data-ast-source-fixed>
            <?php else: ?>
                <div class="resident-grid">
                    <div><label class="form-label" for="assistance_type">Assistance category <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('assistance_type') ?>" id="assistance_type" name="assistance_type" required data-ast-category data-summary-label="Category" data-ast-keep="<?= $is_edit ? e((string) $entry['assistance_type'] . '|' . assistance_form_of($entry)) : '' ?>"><option value="">Select category</option><?php foreach (assistance_category_options($is_edit ? (string) $entry['assistance_type'] : null) as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('assistance_type') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><div class="form-text" data-ast-category-guide><?= assistance_hide_health() ? 'Cash: Financial, Educational or Other. Inventory items: Food, Educational, Hygiene or Other.' : 'Cash: Financial, Medical, Educational or Other. Inventory items: Food, Educational, Medical, Hygiene or Other.' ?></div><div class="form-text ast-mismatch" data-ast-category-hint hidden></div><?= $field_error('assistance_type') ?></div>
                    <div><span class="form-label d-block">Form of assistance <span class="resident-required" aria-hidden="true">*</span></span>
                        <div class="ast-choice-row" role="radiogroup" aria-label="Form of assistance">
                            <?php foreach (assistance_forms() as $value => $label): ?><label class="ast-choice is-compact"><input type="radio" name="assistance_form" value="<?= e($value) ?>" <?= $val('assistance_form') === $value ? 'checked' : '' ?> required data-ast-form-choice> <span><strong><?= e($label) ?></strong></span></label><?php endforeach; ?>
                        </div><?= $field_error('assistance_form') ?></div>
                    <?php // Cash: where the cash came from (grouped). In-kind: always Barangay Inventory (sent only while In-kind is chosen). ?>
                    <div data-ast-source-cash><label class="form-label" for="source">Source of the cash <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class('source') ?>" id="source" name="source" required data-ast-source data-summary-label="Source"><option value="">Select source</option><?php foreach (assistance_source_groups($is_edit ? (string) $entry['source'] : null) as $group_label => $group_options): ?><optgroup label="<?= e($group_label) ?>"><?php foreach ($group_options as $value => $label): ?><option value="<?= e($value) ?>" <?= $val('source') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select><?= $field_error('source') ?></div>
                    <div data-ast-source-inkind hidden><span class="form-label d-block">Source</span><p class="resident-static ast-source-static">Barangay Inventory</p><input type="hidden" name="source" value="barangay_inventory" disabled><div class="form-text">Inventory items are deducted from stock. Where each item came from is its Source of funds in Inventory.</div></div>
                </div>
            <?php endif; ?>
            <div class="resident-grid">
                <div data-ast-source-details><label class="form-label" for="source_details">Source details<span class="resident-required" aria-hidden="true" data-ast-details-required> *</span></label><input class="form-control<?= $field_class('source_details') ?>" id="source_details" name="source_details" maxlength="150" value="<?= e($val('source_details')) ?>" placeholder="Name of the donor, NGO, agency or program" data-summary-label="Source details"><?= $field_error('source_details') ?></div>
            </div>

            <?php if (!$limited): ?>
            <div class="ast-block" data-ast-cash-block>
                <div class="resident-grid">
                    <div><label class="form-label" for="cash_amount">Amount (₱) <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control ast-amount<?= $field_class('cash_amount') ?>" id="cash_amount" name="cash_amount" inputmode="decimal" maxlength="16" value="<?= e($val('cash_amount')) ?>" placeholder="0.00" autocomplete="off" data-ast-amount data-summary-label="Amount"><?= $field_error('cash_amount') ?></div>
                </div>
            </div>
            <div class="ast-block" data-ast-items-block data-ast-uses="<?= inventory_assistance_use_ready($connection) ? '1' : '0' ?>">
                <p class="drr-hint">Items come from Inventory supplies. <span data-ast-stock-note>When Given, the quantity cannot be more than the stock on hand.</span></p>
                <p class="drr-hint ast-use-note" data-ast-use-note hidden></p>
                <?php if ($items !== []): ?>
                    <?php // Tick every item given and enter its quantity (several items at once). Only ticked items are sent. ?>
                    <input class="form-control form-control-sm ast-item-search" type="search" placeholder="Search an item" maxlength="100" autocomplete="off" aria-label="Search an item" data-ast-item-search data-summary-skip>
                    <ul class="ast-item-list" aria-label="Inventory items" data-ast-item-list>
                        <?php foreach ($items as $item): $on = array_key_exists((int) $item['id'], $chosen); ?>
                            <li class="ast-item-row" data-ast-item-row data-use="<?= e((string) ($item['assistance_use'] ?? '')) ?>" data-name="<?= e(mb_strtolower($item['name'])) ?>">
                                <label class="ast-item-check"><input class="form-check-input" type="checkbox" name="item_id[]" value="<?= e((string) $item['id']) ?>" <?= $on ? 'checked' : '' ?> data-ast-item data-stock="<?= e((string) (int) $item['quantity']) ?>" data-summary-skip> <span><strong><?= e($item['name']) ?></strong><small><?= e(number_format((int) $item['quantity']) . ' ' . $item['unit']) ?> on hand</small></span></label>
                                <input class="form-control form-control-sm ast-item-qty<?= $field_class('items') ?>" type="number" name="quantity[]" min="1" step="1" inputmode="numeric" value="<?= e($on ? $chosen[(int) $item['id']] : '') ?>" placeholder="Qty (<?= e($item['unit']) ?>)" aria-label="Quantity of <?= e($item['name']) ?>" data-ast-qty <?= $on ? 'required' : 'disabled' ?>>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="drr-hint" data-ast-item-empty hidden></p>
                    <p class="drr-hint ast-item-count" data-ast-item-count aria-live="polite"></p>
                <?php else: ?><p class="drr-hint">There are no supplies in Inventory yet. Add them in Inventory first.</p><?php endif; ?>
                <?= $field_error('items') ?>
            </div>
            <?php endif; ?>

            <div class="ast-block" data-ast-finance-block>
                <div class="resident-grid">
                    <div><label class="form-label" for="finance_transaction_id">Financial record (disbursement)</label><select class="form-select<?= $field_class('finance_transaction_id') ?>" id="finance_transaction_id" name="finance_transaction_id" data-summary-label="Disbursement"><option value="">Not linked yet</option><?php foreach ($finance_options as $option): ?><option value="<?= e((string) $option['id']) ?>" <?= $val('finance_transaction_id') === (string) $option['id'] ? 'selected' : '' ?>><?= e($option['reference_no']) ?> · <?= e($option['release_date'] ? disaster_format_date($option['release_date']) : '') ?> · <?= e(assistance_peso($option['amount'])) ?> (<?= e(assistance_peso($option['remaining'])) ?> not yet linked)</option><?php endforeach; ?></select><div class="form-text">For cash from the Barangay Fund: the released disbursement (DV) in Financial Management that paid it. It can be linked later.</div><div class="form-text ast-mismatch" data-ast-dv-hint hidden>Reminder: every cash release from the Barangay Fund should have its DV. Without it, this record is listed under "No DV linked" until it is linked.</div><?= $field_error('finance_transaction_id') ?></div>
                </div>
            </div>
            <div class="resident-grid">
                <div class="resident-grid-full"><label class="form-label" for="purpose">Purpose / reason <span class="resident-required" aria-hidden="true">*</span></label><textarea class="form-control<?= $field_class('purpose') ?>" id="purpose" name="purpose" rows="2" minlength="<?= e((string) ASSISTANCE_PURPOSE_MIN) ?>" maxlength="255" required placeholder="e.g. Ayuda para sa PWD – September 2026; Relief after Typhoon Kristine" data-summary-label="Purpose"><?= e($val('purpose')) ?></textarea><div class="form-text">At least <?= e((string) ASSISTANCE_PURPOSE_MIN) ?> characters. It is printed on the acknowledgment and names the payout list on the Claim List.</div><?= $field_error('purpose') ?></div>
            </div>
        </fieldset>

        <fieldset class="resident-section">
            <legend>Receiving</legend>
            <div class="resident-grid">
                <?php if ($limited): ?>
                    <div><span class="form-label d-block">Date given</span><p class="resident-static"><?= e(disaster_format_date($entry['given_on'])) ?></p></div>
                <?php else: ?>
                    <div><label class="form-label" for="given_on" data-ast-date-label><?= $values['record_as'] === 'scheduled' ? 'Scheduled date' : 'Date given' ?> <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('given_on') ?>" type="date" id="given_on" name="given_on" value="<?= e($val('given_on')) ?>" <?= $values['record_as'] === 'given' ? 'max="' . e(date('Y-m-d')) . '"' : '' ?> required data-ast-date data-today="<?= e(date('Y-m-d')) ?>" data-summary-label="Date"><?= $field_error('given_on') ?></div>
                <?php endif; ?>
                <p class="drr-hint resident-grid-full" data-ast-bulk-receiver hidden>Each one in the list gets their own record and acknowledgment; who received it is entered on the Claim List.</p>
                <div data-ast-receiver-field><label class="form-label" for="received_by">Received by<span class="resident-required" aria-hidden="true" data-ast-received-required> *</span></label><select class="form-select ast-receiver-pick" aria-label="Household member who received it" data-ast-receiver-pick <?= $household_members === null ? 'hidden' : '' ?>><?php if ($household_members !== null): ?><?php foreach ($household_members as $member): ?><option value="<?= e($member) ?>" <?= mb_strtolower($member) === mb_strtolower($val('received_by')) ? 'selected' : '' ?>><?= e($member) ?></option><?php endforeach; ?><option value="" <?= $val('received_by') !== '' && !in_array(mb_strtolower($val('received_by')), array_map('mb_strtolower', $household_members), true) ? 'selected' : '' ?>>Other (representative)</option><?php endif; ?></select><input class="form-control<?= $field_class('received_by') ?>" id="received_by" name="received_by" data-input-filter="name" maxlength="150" value="<?= e($val('received_by')) ?>" placeholder="Name of the person who received it" data-ast-received data-beneficiary="<?= e((string) ($selected['receiver'] ?? '')) ?>" data-summary-label="Received by"><div class="form-text" data-ast-received-help>Filled with the beneficiary's name; change it if a representative received it.</div><?= $field_error('received_by') ?></div>
                <div data-ast-relationship><label class="form-label" for="receiver_relationship">Relationship to beneficiary</label><input class="form-control<?= $field_class('receiver_relationship') ?>" id="receiver_relationship" name="receiver_relationship" maxlength="60" value="<?= e($val('receiver_relationship')) ?>" placeholder="e.g. Daughter" data-summary-label="Relationship"><?= $field_error('receiver_relationship') ?></div>
                <div><label class="form-label" for="document_no">Slip / voucher no.</label><input class="form-control<?= $field_class('document_no') ?>" id="document_no" name="document_no" maxlength="60" value="<?= e($val('document_no')) ?>" placeholder="e.g. AICS-2026-0123, GL-0456" data-summary-label="Slip / voucher no."><div class="form-text">Optional. The number on the paper that came with it: acknowledgment slip, voucher, guarantee letter or program referral (such as DSWD AICS). Not the AST number, which is assigned on save.</div><?= $field_error('document_no') ?></div>
                <div class="resident-grid-full"><label class="form-label" for="remarks">Remarks</label><input class="form-control<?= $field_class('remarks') ?>" id="remarks" name="remarks" maxlength="500" value="<?= e($val('remarks')) ?>"><?= $field_error('remarks') ?></div>
            </div>
        </fieldset>

        <?php if (isset($errors['confirm_minors']) || $values['confirm_minors']): ?>
            <div class="dashboard-status warning drr-duplicate" role="alert">
                <?php if (isset($errors['confirm_minors'])): ?><p><?= e($errors['confirm_minors']) ?></p><?php endif; ?>
                <label class="form-check"><input class="form-check-input" type="checkbox" name="confirm_minors" value="1" <?= $values['confirm_minors'] ? 'checked' : '' ?>> <span class="form-check-label">Include the residents below 18 years old</span></label>
            </div>
        <?php endif; ?>
        <?php if (isset($errors['confirm_duplicate']) || $values['confirm_duplicate']): ?>
            <div class="dashboard-status warning drr-duplicate" role="alert">
                <?php if (isset($errors['confirm_duplicate'])): ?><p><?= e($errors['confirm_duplicate']) ?></p><?php endif; ?>
                <label class="form-check"><input class="form-check-input" type="checkbox" name="confirm_duplicate" value="1" <?= $values['confirm_duplicate'] ? 'checked' : '' ?>> <span class="form-check-label">Record it again for this beneficiary</span></label>
            </div>
        <?php endif; ?>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-ast-submit data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="<?= $is_edit ? 'Save changes to this record?' : 'Record this assistance?' ?>" data-dialog-message="<?= $is_edit ? 'The changes are recorded in the audit log.' : 'Inventory items recorded as Given are deducted from stock. Records are never deleted; a mistake is voided with a reason.' ?>" data-dialog-confirm="<?= $is_edit ? 'Save Changes' : 'Record Assistance' ?>" data-dialog-dismiss="Cancel"><?= $is_edit ? 'Save Changes' : 'Record Assistance' ?></button>
            <a class="btn btn-light" href="<?= e($back) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
<script src="assets/js/assistance.js?v=<?= e((string) @filemtime(__DIR__ . '/assets/js/assistance.js')) ?>"></script>
