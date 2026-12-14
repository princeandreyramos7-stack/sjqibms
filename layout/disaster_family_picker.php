<?php
// Disaster Management family picker (check-in and relief forms): optionally a priority group (Senior, Under 5, PWD,
// Solo Parent; then "All Puroks" is allowed), then the Purok, then a resident from a compact dropdown served by
// disaster_family_lookup.php. Expects $connection, $values['resident_id'], $picker_selected (['name', 'meta'] or null),
// $field_class and $field_error. See assets/js/disaster.js.
// $picker_multiple = true (check-in): the search stays open and each family picked is added to the form's family list
// ([data-drr-family-list]) instead of replacing the one chosen; there is no single resident_id field then.
$picker_multiple = !empty($picker_multiple);
$picker_field = $picker_multiple ? 'families' : 'resident_id';
?>
<div class="health-resident-picker" data-drr-family-picker<?= $picker_multiple ? ' data-multiple="1"' : '' ?>>
    <?php if (!$picker_multiple): ?>
    <input type="hidden" name="resident_id" value="<?= e($picker_selected ? (string) $values['resident_id'] : '') ?>" data-drr-family-id>
    <div class="drr-selected<?= $picker_selected ? '' : ' is-empty' ?>" data-drr-family-selected>
        <div><strong data-drr-family-name><?= $picker_selected ? e($picker_selected['name']) : 'No family selected' ?></strong><span data-drr-family-meta><?= $picker_selected ? e($picker_selected['meta']) : 'Select the Purok, then choose any member of the family.' ?></span></div>
        <button class="btn btn-sm btn-outline-secondary" type="button" data-drr-family-change <?= $picker_selected ? '' : 'hidden' ?>>Change</button>
    </div>
    <?php endif; ?>
    <div data-drr-family-search <?= $picker_selected && !$picker_multiple ? 'hidden' : '' ?>>
        <div class="drr-search-grid has-group">
            <div><label class="form-label" for="drr-family-group">Priority group</label><select class="form-select" id="drr-family-group" data-drr-family-group data-summary-skip><option value="">All residents</option><?php foreach (disaster_vulnerable_groups() as $group_value => $group_label): ?><option value="<?= e($group_value) ?>"><?= e($group_label) ?></option><?php endforeach; ?></select></div>
            <div><label class="form-label" for="drr-family-purok">Purok <span class="resident-required" aria-hidden="true">*</span></label><select class="form-select<?= $field_class($picker_field) ?>" id="drr-family-purok" data-drr-family-purok data-summary-skip><option value="">Select Purok</option><option value="all" disabled data-drr-all-puroks>All Puroks (with a priority group)</option><?php foreach (disaster_vulnerable_puroks($connection) as $purok_value): ?><option value="<?= e($purok_value) ?>"><?= e(residents_purok_label($purok_value)) ?></option><?php endforeach; ?></select></div>
            <div class="drr-search-box">
                <label class="form-label" for="drr-family-query">Resident <span class="resident-required" aria-hidden="true">*</span></label>
                <input class="form-control<?= $field_class($picker_field) ?>" type="search" id="drr-family-query" data-input-filter="name" placeholder="Select a Purok first" autocomplete="off" maxlength="100" disabled data-drr-family-query data-summary-skip aria-controls="drr-family-list" aria-expanded="false">
                <div class="case-lookup-results drr-dropdown" id="drr-family-list" role="listbox" aria-label="Residents in the selected Purok" data-drr-family-results hidden></div>
            </div>
        </div>
        <p class="drr-hint drr-hint-below" data-drr-family-hint><?= $picker_multiple ? 'Select the Purok, then pick any member of each family. Each family is added to the list below; keep picking to add more.' : 'Select the Purok, then pick any member of the family from the list.' ?></p>
        <noscript><p class="resident-static">Choosing a family needs JavaScript. Please enable JavaScript.</p></noscript>
    </div>
    <?= $picker_multiple ? '' : $field_error('resident_id') ?>
</div>
