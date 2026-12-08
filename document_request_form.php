<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/documents.php';
require_once __DIR__ . '/includes/live_search.php';
require_auth();
if (!role_can('documents.request.create')) { http_response_code(403); exit('Access denied.'); }
$connection = db();

$search = residents_collapse((string) ($_GET['q'] ?? ''));
if (mb_strlen($search) > 100) $search = mb_substr($search, 0, 100);
$search_ready = mb_strlen(preg_replace('/\s+/u', '', $search) ?? '') >= 2;
$selected_id = filter_var($_POST['resident_id'] ?? $_GET['resident'] ?? null, FILTER_VALIDATE_INT) ?: null;
// Selected documents with their entries (details + copies). ?type= preselects one (template shortcut, or a document just added).
$preselect = (string) ($_GET['type'] ?? '');
$picker_state = documents_picker_state($preselect);
$values = ['document_type' => $preselect];
$needed_value = trim((string) ($_POST['needed_by'] ?? ''));
$can_add_type = documents_can_manage_types() && documents_fees_ready($connection);
$type_draft = $_SESSION['document_type_draft'] ?? null;
unset($_SESSION['document_type_draft']);
$errors = [];
$form_error = null;
$open_request = null;
// Template shortcut (Frequently Used Templates): only an approved, active, non-sample template is accepted; it preselects its type.
$template_notice = null;
$template_id = filter_var($_POST['template'] ?? $_GET['template'] ?? null, FILTER_VALIDATE_INT) ?: null;
$template = $template_id ? documents_approved_template($connection, $template_id) : null;
if ($template_id && ($template === null || !array_key_exists($template['document_type'], documents_types()))) {
    $template_notice = 'The selected template is not available (it is not approved, not active, or the template library is not installed). Choose the document type below.';
    $template = null;
    $template_id = null;
}
if ($template !== null && $_SERVER['REQUEST_METHOD'] !== 'POST') { $values['document_type'] = $template['document_type']; $picker_state = documents_picker_state($template['document_type']); }

// Selected resident (re-read from the database; only active profiles can be requested for). Loaded before validation:
// civil status / years of residency are asked only when this profile lacks them.
$selected = null;
if ($selected_id) {
    $statement = $connection->prepare('SELECT id, first_name, middle_name, last_name, suffix, birth_date, purok, status, civil_status' . (residents_residency_ready($connection) ? ', residency_start_year' : '') . ' FROM residents WHERE id = :id');
    $statement->execute(['id' => $selected_id]);
    $selected = $statement->fetch() ?: null;
    if ($selected === null) $form_error ??= 'The selected resident profile no longer exists.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $picked = documents_validate_items($connection, $_POST, $selected);
    $items = $picked['items'];
    $picker_state = $picked['state'];
    $errors = $picked['errors'];
    [$needed_by, $needed_error] = documents_validate_needed_by($_POST);
    if ($needed_error !== null) $errors['needed_by'] = $needed_error;
    if ($template !== null && !in_array($template['document_type'], array_column($items, 'type'), true)) $errors['items'] = 'Include ' . $template['document_type'] . ' (the selected template) in the request.';
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    elseif (!$selected_id) $errors['resident'] = 'Select an existing resident.';
    if ($form_error === null && $errors === []) {
        try {
            // Same centralized creation as online requests; staff-created requests start as Pending and are never auto-approved.
            $created = documents_create_batch($connection, $selected_id, $items, 'staff', 10, $needed_by);
            $count = count($created['ids']);
            flash('document_success', $count === 1 ? 'Request ' . $created['references'][0] . ' created for the resident. It is now Pending Review.' : $count . ' document requests created for the resident (' . implode(', ', $created['references']) . '). They are now Pending Review.');
            redirect('document_view.php?id=' . $created['ids'][0]);
        } catch (DocumentOpenRequestException $exception) {
            // The resident already has this document open: link straight to it so staff can release (or reject) it.
            $form_error = $exception->getMessage();
            $open_request = ['id' => $exception->request_id, 'reference' => $exception->reference, 'status' => $exception->status];
        } catch (RuntimeException $exception) {
            $form_error = $exception->getMessage();
        } catch (PDOException) {
            $form_error = 'The request could not be created. No changes were made.';
        }
    }
}


// Resident lookup: minimum identifying fields only.
$results = [];
if ($search_ready) {
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $lookup = $connection->prepare("SELECT id, first_name, middle_name, last_name, suffix, birth_date, purok, status FROM residents WHERE CONCAT_WS(' ', first_name, middle_name, last_name, suffix) LIKE :a OR CONCAT_WS(' ', first_name, last_name) LIKE :b OR CONCAT_WS(', ', last_name, first_name) LIKE :c ORDER BY last_name, first_name, id LIMIT 15");
    $lookup->execute(['a' => $like, 'b' => $like, 'c' => $like]);
    $results = $lookup->fetchAll();
}
$type_param = ($values['document_type'] !== '' && $template_id === null ? '&type=' . rawurlencode($values['document_type']) : '') . ($template_id ? '&template=' . $template_id : '');
$render_results = static function () use ($search, $search_ready, $results, $type_param, $selected_id): void {
    if ($search !== '' && !$search_ready): ?>
        <p class="resident-static">Type at least 2 characters to search.</p>
    <?php elseif ($search_ready && $results === []): ?>
        <p class="resident-pending">No matching records found.</p>
    <?php elseif ($results !== []): ?>
        <ul class="household-member-list">
            <?php foreach ($results as $result): $year = $result['birth_date'] ? substr($result['birth_date'], 0, 4) : null; ?>
                <?php $details = '<div><strong>' . e(residents_full_name($result)) . '</strong><span>#' . e((string) $result['id']) . ' · ' . ($year ? 'Born ' . e($year) : 'Birth year unknown') . ' · ' . e(residents_purok_label($result['purok'])) . ' · ' . residents_status_badge($result['status']) . '</span></div>'; ?>
                <?php if ($result['status'] !== 'active'): ?>
                    <li><?= $details ?><p class="household-result-note">Only active residents can request documents.</p></li>
                <?php elseif ((int) $result['id'] === (int) $selected_id): ?>
                    <li class="is-selected" aria-current="true"><?= $details ?><span class="resident-status resident-status-active">Selected</span></li>
                <?php else: ?>
                    <?php // The whole row selects the resident (no separate button). ?>
                    <li class="is-selectable"><a class="household-member-pick" href="document_request_form.php?resident=<?= e((string) $result['id']) ?><?= e($type_param) ?>" aria-label="Select <?= e(residents_full_name($result)) ?>"><?= $details ?><span class="household-member-pick-cue" aria-hidden="true">&rsaquo;</span></a></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    <?php endif;
};
if (live_search_is_request()) live_search_respond($render_results);

$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$page_title = 'New Document Request'; $active_page = 'documents';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="documents.php" data-form-confirm="custom" data-dialog-heading="Leave this request?" data-dialog-message="The request has not been submitted. Any information you entered will be lost." data-dialog-confirm="Leave Page" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><h1>New Document Request</h1><p>Record a request on behalf of an existing resident. It starts as Pending Review and follows the normal approval process.</p></div></div>
    <?php if ($success = flash('document_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('document_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?><?php if ($open_request !== null): ?> <a class="alert-link" href="document_view.php?id=<?= e((string) $open_request['id']) ?>">Open <?= e($open_request['reference']) ?> to <?= $open_request['status'] === 'approved' ? 'release it' : 'process it' ?> &rarr;</a><?php endif; ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <?php if ($template_notice !== null): ?><div class="dashboard-status warning" role="status"><?= e($template_notice) ?></div><?php elseif ($template !== null): ?><div class="document-selected-resident"><div><strong><?= e($template['document_type']) ?></strong><span>Template: <?= e($template['title']) ?></span></div></div><?php endif; ?>

    <fieldset class="resident-section">
        <legend>1. Select Resident</legend>
        <?php if ($selected): ?>
            <div class="document-selected-resident"><div><strong><?= e(residents_full_name($selected)) ?></strong><span>#<?= e((string) $selected['id']) ?> · <?= e(residents_purok_label($selected['purok'])) ?> ·<?= residents_status_badge($selected['status']) ?></span></div><span class="activity-detail-muted">Search again to choose a different resident.</span></div>
        <?php endif; ?>
        <form class="resident-filters" method="get" action="document_request_form.php" data-live-search data-live-target="#resident-lookup" data-live-min="2" data-live-min-message="Type at least 2 characters to search.">
            <?php if ($selected_id): ?><input type="hidden" name="resident" value="<?= e((string) $selected_id) ?>"><?php endif; ?>
            <?php if ($values['document_type'] !== ''): ?><input type="hidden" name="type" value="<?= e($values['document_type']) ?>"><?php endif; ?>
            <?php if ($template_id): ?><input type="hidden" name="template" value="<?= e((string) $template_id) ?>"><?php endif; ?>
            <div class="resident-filter-group resident-filter-search"><label class="activity-filter-label" for="resident-search">Search resident by name</label><input class="activity-filter-input" type="search" id="resident-search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Type at least 2 characters" autocomplete="off" data-live-query></div>
            <div class="activity-filter-actions"><button class="btn btn-primary btn-sm" type="submit" data-live-submit>Search</button></div>
        </form>
        <div id="resident-lookup" class="live-search-results"><?php $render_results(); ?></div>
        <?php if (isset($errors['resident'])): ?><div class="invalid-feedback d-block"><?= e($errors['resident']) ?></div><?php endif; ?>
    </fieldset>

    <form method="post" action="document_request_form.php">
        <?= csrf_field() ?>
        <input type="hidden" name="resident_id" value="<?= e((string) ($selected['id'] ?? '')) ?>">
        <?php if ($template_id): ?><input type="hidden" name="template" value="<?= e((string) $template_id) ?>"><?php endif; ?>
        <fieldset class="resident-section">
            <legend>2. Documents</legend>
            <div class="document-picker-head">
                <p>Select every document the resident needs and fill in its details. Copies have the same details; use "Add another" for the same document with different details.</p>
                <?php if ($can_add_type): ?><button class="btn btn-light btn-sm" type="button" data-open-dialog="#add-document-dialog">+ Add New Document</button><?php endif; ?>
            </div>
            <?= documents_item_picker($connection, $picker_state, $errors, $selected) ?>
            <?php if (isset($errors['items'])): ?><div class="invalid-feedback d-block"><?= e($errors['items']) ?></div><?php endif; ?>
            <?= documents_needed_field($connection, $needed_value, $errors['needed_by'] ?? null) ?>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" <?= $selected && $selected['status'] === 'active' ? '' : 'disabled' ?> data-form-confirm="custom" data-dialog-heading="Create this document request?" data-dialog-message="<?= e($selected ? 'The request will be recorded for ' . residents_full_name($selected) . ' as Pending Review. It is not approved automatically.' : 'Select a resident first.') ?>" data-dialog-confirm="Create Request">Create Request</button>
            <a class="btn btn-light" href="documents.php" data-form-confirm="custom" data-dialog-heading="Leave this request?" data-dialog-message="The request has not been submitted. Any information you entered will be lost." data-dialog-confirm="Leave Page" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php if ($can_add_type): ?>
        <?php // Outside the request form (forms cannot be nested). Saves through document_types.php, then returns here with the new document selected. ?>
        <dialog class="announcement-confirm-dialog document-add-dialog" id="add-document-dialog" aria-labelledby="add-document-heading"<?= isset($_GET['add_type']) && $type_draft !== null ? ' data-open-on-load' : '' ?>>
            <form method="post" action="document_types.php">
                <?= csrf_field() ?>
                <input type="hidden" name="return" value="form">
                <?php if ($selected_id): ?><input type="hidden" name="resident" value="<?= e((string) $selected_id) ?>"><?php endif; ?>
                <h2 id="add-document-heading">Add New Document</h2>
                <p>The document is added to the list residents and staff can request. Any details already entered in this request are not kept, so add the document first.</p>
                <div><label class="form-label" for="new-type-name">Document name <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control" id="new-type-name" name="name" maxlength="100" required value="<?= e((string) ($type_draft['name'] ?? '')) ?>" placeholder="e.g. Certificate of Low Income"></div>
                <div><label class="form-label" for="new-type-fee">Fee per copy (₱) <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control" id="new-type-fee" name="fee_amount" inputmode="decimal" maxlength="12" required value="<?= e((string) ($type_draft['fee_amount'] ?? '')) ?>" placeholder="0.00"><div class="form-text">0 = free. Fees can be changed later in Document Templates → Add Document.</div></div>
                <?php if (documents_details_ready($connection)): ?><div><label class="form-label" for="new-type-fields">Fields the resident fills in</label><textarea class="form-control" id="new-type-fields" name="request_fields" rows="3" placeholder="One per line, e.g.&#10;Name of beneficiary&#10;Remarks (optional)"><?= e((string) ($type_draft['request_fields'] ?? '')) ?></textarea><div class="form-text">One per line (up to 8). Purpose is always asked. Add "(optional)" if it may be left blank.</div></div><?php endif; ?>
                <div><label class="form-label" for="new-type-description">Description</label><input class="form-control" id="new-type-description" name="description" maxlength="300" value="<?= e((string) ($type_draft['description'] ?? '')) ?>" placeholder="What the document is used for"></div>
                <div class="announcement-confirm-actions"><button class="btn btn-light" type="button" data-close-dialog>Cancel</button><button class="btn announcement-confirm-submit" type="submit">Add Document</button></div>
            </form>
        </dialog>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
