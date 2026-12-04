<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/documents.php';
require_auth();
if (!documents_can_manage_types()) { http_response_code(403); exit('Access denied.'); }
$connection = db();
$ready = documents_fees_ready($connection);

// Requestable documents and their fee per copy (System Administrator). Documents are edited or deactivated, never
// deleted, so existing requests keep their document name. A fee change applies to requests approved afterwards; requests
// already approved keep the amount fixed at approval. "Add New Document" on the New Document Request form posts here
// with return=form and goes back to that form.
$edit_id = filter_var($_GET['edit'] ?? $_POST['edit_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$return_resident = filter_var($_POST['resident'] ?? null, FILTER_VALIDATE_INT) ?: null;
$to_form = ($_POST['return'] ?? '') === 'form';
// "Edit fee" on a Document Templates card opens this page with return=templates and goes back there after saving.
$to_templates = ($_GET['return'] ?? $_POST['return'] ?? '') === 'templates';
$list_url = $to_templates ? 'document_templates.php' : 'document_types.php';
$form_url = 'document_request_form.php' . ($return_resident ? '?resident=' . $return_resident : '');
$errors = [];
$form_error = null;
$values = ['name' => '', 'description' => '', 'fee_amount' => '', 'is_active' => 1, 'request_fields' => ''];
$fields_ready = documents_details_ready($connection);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = $to_form ? $form_url : $list_url;
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('document_error', 'Your session expired. Please try again.'); redirect($back); }
    if (!$ready) { flash('document_error', 'Document types need the database update first (database/migrations/20261204_document_types_fees.sql).'); redirect($back); }
    $input = $_POST;
    if ($edit_id) {
        // Editing changes the fee only: every other value is kept from the saved document, whatever the form sends.
        $current = null;
        foreach (documents_type_rows($connection, true) as $row) if ((int) $row['id'] === $edit_id) $current = $row;
        if ($current === null) { flash('document_error', 'This document no longer exists.'); redirect($back); }
        $input = ['name' => $current['name'], 'description' => (string) $current['description'], 'request_fields' => (string) $current['request_fields'], 'is_active' => (int) $current['is_active'], 'fee_amount' => (string) ($_POST['fee_amount'] ?? '')];
    }
    $validated = documents_validate_type($connection, $input, $edit_id);
    $values = $validated['values'];
    $errors = $validated['errors'];
    // A fee change needs a reason: it is kept in the fee history and sent with the notification to every account.
    $reason = residents_collapse((string) ($_POST['reason'] ?? ''));
    $fee_changed = $edit_id && !isset($errors['fee_amount']) && (string) $current['fee_amount'] !== $values['fee_amount'];
    if ($edit_id && !isset($errors['fee_amount']) && !$fee_changed) { flash('document_success', 'The fee for ' . $values['name'] . ' was not changed.'); redirect($list_url); }
    if ($fee_changed && documents_fee_history_ready($connection) && (mb_strlen($reason) < 5 || mb_strlen($reason) > 255)) $errors['reason'] = 'Give the reason for the new fee (5 to 255 characters), for example the ordinance or resolution number.';
    if ($errors !== [] && $to_form) {
        // The form's dialog shows the first problem; the details it entered are kept for a second try.
        $_SESSION['document_type_draft'] = $values;
        flash('document_error', 'The document was not added: ' . reset($errors));
        redirect($form_url . ($return_resident ? '&' : '?') . 'add_type=1');
    }
    if ($errors === []) {
        try {
            $connection->beginTransaction();
            $id = documents_save_type($connection, $values, $edit_id);
            if ($fee_changed && documents_fee_history_ready($connection)) documents_record_fee_change($connection, $id, $values['name'], (string) $current['fee_amount'], $values['fee_amount'], $reason);
            $connection->commit();
            unset($_SESSION['document_type_draft']);
            flash('document_success', $edit_id ? 'The fee for ' . $values['name'] . ' is now ' . documents_fee_label($values['fee_amount']) . (documents_fee_history_ready($connection) ? '. All users were notified of the change.' : '.') : $values['name'] . ' was added (' . documents_fee_label($values['fee_amount']) . '). Residents can now request it.');
            redirect($to_form ? $form_url . ($return_resident ? '&' : '?') . 'type=' . rawurlencode($values['name']) : $list_url);
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = ($exception->errorInfo[1] ?? 0) === 1062 ? 'A document with this name already exists.' : 'The change could not be saved. No changes were made.';
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getMessage();
        }
        if ($to_form) { flash('document_error', (string) $form_error); redirect($form_url); }
    }
}

$rows = documents_type_rows($connection, true);
$editing = null;
foreach ($rows as $row) if ($edit_id && (int) $row['id'] === $edit_id) $editing = $row;
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $editing) $values = ['name' => $editing['name'], 'description' => (string) $editing['description'], 'fee_amount' => $editing['fee_amount'], 'is_active' => (int) $editing['is_active'], 'request_fields' => (string) $editing['request_fields']];
$counts = [];
if ($ready) foreach ($connection->query('SELECT document_type, COUNT(*) n FROM document_requests GROUP BY document_type') as $row) $counts[mb_strtolower($row['document_type'])] = (int) $row['n'];
$invalid = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$error_of = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback">' . e($errors[$field]) . '</div>' : '';
$page_title = $editing ? 'Edit Fee' : 'Add Document'; $active_page = 'documents';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <a class="announcement-back" href="document_templates.php"><span aria-hidden="true">&larr;</span> Back to Templates</a>
    <div class="page-heading"><div><h1><?= $editing ? 'Edit Fee' : 'Add Document' ?></h1><p><?= $editing ? 'Change the fee per copy of ' . e($editing['name']) . '.' : 'Add the documents residents can request, the fields they fill in and the fee per copy. Existing documents and their fees are listed below.' ?></p></div></div>
    <?php if ($success = flash('document_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('document_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">Document types and fees need the database update first: import <strong>database/migrations/20261204_document_types_fees.sql</strong>.</div>
    <?php else: ?>
    <section class="dashboard-panel announcements-page">
        <form class="document-type-admin-form" method="post" action="document_types.php" id="type-form">
            <?= csrf_field() ?><?php if ($editing): ?><input type="hidden" name="edit_id" value="<?= e((string) $editing['id']) ?>"><?php endif; ?><?php if ($to_templates): ?><input type="hidden" name="return" value="templates"><?php endif; ?>
            <?php if ($editing): ?>
            <h2 class="resident-portal-title"><?= e($editing['name']) ?></h2>
            <div class="document-type-admin-fields">
                <div><label class="form-label" for="type-fee">Fee per copy (₱) <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $invalid('fee_amount') ?>" id="type-fee" name="fee_amount" value="<?= e((string) $values['fee_amount']) ?>" inputmode="decimal" maxlength="12" required placeholder="0.00" autofocus><div class="form-text">0 = free. The new fee applies to requests approved from now on; requests already approved keep their amount.</div><?= $error_of('fee_amount') ?></div>
                <?php if (documents_fee_history_ready($connection)): ?><div class="document-type-admin-wide"><label class="form-label" for="fee-reason">Reason for the change <span class="resident-required" aria-hidden="true">*</span></label><textarea class="form-control<?= $invalid('reason') ?>" id="fee-reason" name="reason" rows="2" maxlength="255" required placeholder="e.g. Per Barangay Ordinance No. 5, s. 2026"><?= e((string) ($_POST['reason'] ?? '')) ?></textarea><div class="form-text">Shown in the fee history and sent with a notification to every user, so residents know why the fee changed.</div><?= $error_of('reason') ?></div><?php endif; ?>
            </div>
            <?php else: ?>
            <h2 class="resident-portal-title">Add New Document</h2>
            <div class="document-type-admin-fields">
                <div><label class="form-label" for="type-name">Document name <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $invalid('name') ?>" id="type-name" name="name" value="<?= e($values['name']) ?>" maxlength="100" required placeholder="e.g. Certificate of Low Income"><?= $error_of('name') ?></div>
                <div><label class="form-label" for="type-fee">Fee per copy (₱) <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $invalid('fee_amount') ?>" id="type-fee" name="fee_amount" value="<?= e((string) $values['fee_amount']) ?>" inputmode="decimal" maxlength="12" required placeholder="0.00"><div class="form-text">0 = free.</div><?= $error_of('fee_amount') ?></div>
                <div class="document-type-admin-wide"><label class="form-label" for="type-description">Description</label><input class="form-control<?= $invalid('description') ?>" id="type-description" name="description" value="<?= e($values['description']) ?>" maxlength="300" placeholder="What the document is used for"><?= $error_of('description') ?></div>
                <?php if ($fields_ready): ?><div class="document-type-admin-wide"><label class="form-label" for="type-fields">Fields the resident fills in</label><textarea class="form-control<?= $invalid('request_fields') ?>" id="type-fields" name="request_fields" rows="3" placeholder="One per line, e.g.&#10;Name of beneficiary&#10;Relationship to beneficiary&#10;Remarks (optional)"><?= e($values['request_fields']) ?></textarea><div class="form-text">One field per line (up to 8). Add "(optional)" at the end if it may be left blank. Purpose is always asked<?= isset(documents_builtin_fields()[$values['name']]) ? '; this document also asks for ' . e(implode(' and ', array_column(documents_builtin_fields()[$values['name']], 'label'))) : '' ?>.</div><?= $error_of('request_fields') ?></div><?php endif; ?>
                <?php if ($editing): ?><div class="document-type-admin-wide"><label class="form-check-label"><input class="form-check-input" type="checkbox" name="is_active" value="1" <?= (int) $values['is_active'] === 1 ? 'checked' : '' ?>> Offered for new requests (uncheck to stop offering it; existing requests are kept)</label></div><?php endif; ?>
            </div>
            <?php endif; ?>
            <div class="doc-action-group"><button class="btn doc-action-btn is-primary" type="submit"><?= $editing ? 'Save Fee' : 'Add Document' ?></button><?php if ($editing): ?><a class="btn doc-action-btn is-view" href="<?= e($list_url) ?>">Cancel</a><?php endif; ?></div>
        </form>

        <?php if (!$editing): // Edit Fee shows only the fee being changed. ?>
        <div class="resident-table-wrap">
            <table class="resident-table">
                <thead><tr><th scope="col">Document</th><th scope="col">Fields to fill in</th><th scope="col">Fee per copy</th><th scope="col">Requests</th><th scope="col">Status</th><th scope="col" class="document-actions-cell">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><strong><?= e($row['name']) ?></strong><?php if ($row['description']): ?><br><span class="activity-detail-muted"><?= e($row['description']) ?></span><?php endif; ?></td>
                        <td><?php $listed = array_merge(['Purpose' . (documents_purpose_optional($row['name']) ? ' (optional)' : '')], array_column(documents_builtin_fields()[$row['name']] ?? [], 'label'), array_values(array_filter(array_map('trim', explode("
", (string) $row['request_fields']))))); ?><?= e(implode(', ', $listed)) ?></td>
                        <td><?= e(documents_fee_label($row['fee_amount'])) ?></td>
                        <td><?= e((string) ($counts[mb_strtolower($row['name'])] ?? 0)) ?></td>
                        <td><?= (int) $row['is_active'] === 1 ? '<span class="resident-status resident-status-active">Offered</span>' : '<span class="resident-status resident-status-inactive">Not offered</span>' ?></td>
                        <td class="document-actions-cell"><div class="doc-action-group"><a class="btn doc-action-btn is-view" href="document_types.php?edit=<?= e((string) $row['id']) ?>#type-form">Edit Fee</a></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
