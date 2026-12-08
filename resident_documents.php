<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/documents.php';
require_auth();
if (!can_access_navigation('my_documents')) { http_response_code(403); exit('Access denied.'); }
$connection = db();
$profile = documents_resident_profile($connection);
$picker_state = documents_picker_state((string) ($_GET['type'] ?? ''));
$needed_value = trim((string) ($_POST['needed_by'] ?? ''));
$errors = [];
$form_error = null;
$max_open = 10;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $picked = documents_validate_items($connection, $_POST, $profile);
    $items = $picked['items'];
    $picker_state = $picked['state'];
    $errors = $picked['errors'];
    [$needed_by, $needed_error] = documents_validate_needed_by($_POST);
    if ($needed_error !== null) $errors['needed_by'] = $needed_error;
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    elseif ($profile === null) $form_error = 'Your account is not linked to a resident profile yet. Please visit the Barangay Hall.';
    elseif ($profile['status'] !== 'active') $form_error = 'Only active resident profiles can request documents. Please visit the Barangay Hall.';
    if ($form_error === null && $errors === []) {
        try {
            // Centralized creation; the resident ID comes only from the signed-in account's linked profile, never from the form.
            $created = documents_create_batch($connection, (int) $profile['id'], $items, 'online', $max_open, $needed_by);
            flash('document_success', (count($created['ids']) === 1 ? 'Request ' . $created['references'][0] . ' submitted.' : count($created['ids']) . ' documents requested (' . implode(', ', $created['references']) . ').') . ' You will see the amount to pay here once the Barangay Secretary approves it.');
            redirect('resident_documents.php');
        } catch (RuntimeException $exception) {
            $form_error = str_replace(['for this resident', 'A resident can have'], ['for you', 'You can have'], $exception->getMessage());
        } catch (PDOException) {
            $form_error = 'Your request could not be submitted. Please try again.';
        }
    }
}
$requests = $profile ? documents_for_resident($connection, (int) $profile['id']) : [];
// Requests submitted together (same batch code) are shown as one group with the total to pay; older requests stand alone.
$groups = [];
foreach ($requests as $request) {
    $key = !empty($request['batch_code']) ? 'b:' . $request['batch_code'] : 'r:' . $request['id'];
    $groups[$key] ??= ['batch' => $request['batch_code'] ?? null, 'requested_at' => $request['requested_at'], 'items' => []];
    $groups[$key]['items'][] = $request;
}
$fees_ready = documents_fees_ready($connection);
$can_request = $profile !== null && $profile['status'] === 'active';
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback">' . e($errors[$field]) . '</div>' : '';
$page_title = 'Document Requests'; $active_page = 'my_documents';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading"><div><h1>Document Requests</h1><p>Request barangay documents and follow their status online.</p></div></div>
    <?php if ($success = flash('document_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>

    <div class="resident-portal-grid">
        <section class="dashboard-panel resident-form-panel" aria-labelledby="request-heading">
            <h2 class="resident-portal-title" id="request-heading">New Request</h2>
            <?php if (!$can_request): ?>
                <p class="resident-pending"><?= $profile === null ? 'Your account is not linked to a resident profile yet. Please visit the Barangay Hall to link your account before requesting documents.' : 'Only active resident profiles can request documents. Please visit the Barangay Hall.' ?></p>
            <?php else: ?>
                <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php endif; ?>
                <form method="post" action="resident_documents.php">
                    <?= csrf_field() ?>
                    <fieldset class="resident-section">
                        <legend class="gate-visually-hidden">Document</legend>
                        <p class="resident-static">Select every document you need and fill in its details. All copies of an entry have the same details; for the same document with different details (for example two businesses or two purposes), use "Add another".</p>
                        <?= documents_item_picker($connection, $picker_state, $errors, $profile) ?>
                        <?php if (isset($errors['items'])): ?><div class="invalid-feedback d-block"><?= e($errors['items']) ?></div><?php endif; ?>
                    </fieldset>
                    <?= documents_needed_field($connection, $needed_value, $errors['needed_by'] ?? null) ?>
                    <p class="resident-static">Requested for: <strong><?= e(residents_full_name($profile)) ?></strong> · <?= e($profile['purok']) ?>. Bring a valid ID when claiming your document at the Barangay Hall. Fees are paid when you claim the documents.</p>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Submit document request?" data-dialog-message="Your request will be sent to the Barangay Secretary for review. You can follow its status on this page." data-dialog-confirm="Submit Request">Submit Request</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <section class="dashboard-panel resident-form-panel" aria-labelledby="history-heading">
            <h2 class="resident-portal-title" id="history-heading">My Requests</h2>
            <?php if ($requests === []): ?>
                <div class="dashboard-empty-state">You have not requested any documents yet.</div>
            <?php else: ?>
                <div class="document-request-list">
                    <?php foreach ($groups as $group): $group_total = 0.0; $group_due = 0.0; $group_has_amount = false; ?>
                        <div class="document-batch">
                            <div class="document-batch-head"><strong><?= count($group['items']) === 1 ? 'Request' : count($group['items']) . ' documents' ?><?= $group['batch'] ? ' · ' . e($group['batch']) : '' ?></strong><span>Requested <?= e(documents_format_datetime($group['requested_at'])) ?></span></div>
                            <ul class="document-request-list is-compact">
                            <?php foreach ($group['items'] as $request): ?>
                                <?php
                                $copies = (int) ($request['copies'] ?? 1);
                                $has_amount = $fees_ready && $request['amount_due'] !== null && $request['status'] !== 'rejected';
                                if ($has_amount) { $group_has_amount = true; $group_total += (float) $request['amount_due']; if ($request['status'] === 'approved') $group_due += (float) $request['amount_due']; }
                                ?>
                                <li>
                                    <div class="document-request-top"><strong><?= e($request['document_type']) ?><?= $fees_ready ? ' <span class="activity-detail-muted">× ' . e((string) $copies) . ' cop' . ($copies === 1 ? 'y' : 'ies') . '</span>' : '' ?></strong><?= documents_status_badge($request['status']) ?></div>
                                    <span class="document-request-ref"><a class="activity-detail-link" href="document_view.php?id=<?= e((string) $request['id']) ?>"><?= e($request['reference_code']) ?></a></span>
                                    <p><?= e($request['purpose']) ?></p>
                                    <?php foreach (documents_details_list($request) as [$label, $text]): ?><p class="document-detail-line"><span><?= e($label) ?>:</span> <?= e($text) ?></p><?php endforeach; ?>
                                    <?php if (!empty($request['needed_by']) && in_array($request['status'], ['pending', 'approved'], true)): ?><span class="document-request-ref"><?= documents_needed_badge($request['needed_by'], $request['status']) ?></span><?php endif; ?>
                                    <?php if ($has_amount): ?>
                                        <span class="document-amount<?= $request['status'] === 'released' ? ' is-paid' : '' ?>"><?= (float) $request['amount_due'] > 0 ? ($request['status'] === 'released' ? 'Paid: ' : 'To pay: ') . e(documents_peso($request['amount_due'])) . ' (' . e(documents_peso($request['unit_fee'])) . ' × ' . e((string) $copies) . ')' : 'Free — no payment needed' ?></span>
                                    <?php elseif ($fees_ready && $request['status'] === 'pending'): ?>
                                        <span class="document-request-ref">The amount to pay is shown here once the request is approved.</span>
                                    <?php endif; ?>
                                    <?php if ($request['status'] === 'rejected' && ($reason = documents_rejection_reason(documents_history($connection, (int) $request['id']))) !== null): ?><p class="document-reject-reason"><strong>Reason:</strong> <?= e($reason) ?></p><?php endif; ?>
                                    <ol class="document-steps" aria-label="Request progress">
                                        <li class="is-done">Submitted</li>
                                        <?php if ($request['status'] === 'rejected'): ?>
                                            <li class="is-rejected">Rejected — see the reason above or visit the Barangay Hall</li>
                                        <?php else: ?>
                                            <li class="<?= in_array($request['status'], ['approved', 'released'], true) ? 'is-done' : 'is-current' ?>">Approved<?= $request['approved_at'] ? ' · ' . e(documents_format_datetime($request['approved_at'])) : '' ?></li>
                                            <li class="<?= $request['status'] === 'released' ? 'is-done' : ($request['status'] === 'approved' ? 'is-current' : '') ?>"><?= $request['status'] === 'approved' ? 'Being prepared by the barangay — pay and claim it at the Barangay Hall when you are informed it is ready' : 'Released' ?><?= $request['released_at'] ? ' · ' . e(documents_format_datetime($request['released_at'])) : '' ?></li>
                                        <?php endif; ?>
                                    </ol>
                                </li>
                            <?php endforeach; ?>
                            </ul>
                            <?php if ($group_has_amount && count($group['items']) > 1): ?>
                                <div class="document-batch-total"><span><?= $group_due > 0 ? 'Total to pay when you claim' : 'Total' ?></span><strong><?= e(documents_peso($group_due > 0 ? $group_due : $group_total)) ?></strong></div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
