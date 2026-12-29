<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/residents.php';
require_once __DIR__ . '/includes/documents.php';
require_once __DIR__ . '/includes/health.php';
require_once __DIR__ . '/includes/finance.php';
residents_require_view();
$connection = db();
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$resident = $id ? residents_find($connection, $id) : null;
if (!$resident || !residents_in_scope($connection, $resident['purok'])) { http_response_code(404); exit('Resident not found.'); }   // safeguard for Health Workers (assigned Puroks only)
$membership = residents_current_membership($connection, $id);
$history = residents_membership_history($connection, $id);
$age = residents_age($resident['birth_date']);
$can_manage = residents_can_manage();
$is_head = $membership !== null && (int) $membership['household_head_resident_id'] === $id;
$not_recorded = '<span class="activity-detail-muted">Not recorded</span>';
// Linked login account and its status (Active / Pending / Suspended).
$account_status = null;
if ($resident['user_id'] !== null) {
    $statement = $connection->prepare('SELECT status FROM users WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $resident['user_id']]);
    $account_status = $statement->fetchColumn() ?: null;
}
$can_add_account = $can_manage && $resident['user_id'] === null && in_array($resident['status'], ['active', 'pending'], true);
// Document requests and issued documents of this resident: shown only to offices that process documents.
$can_see_documents = documents_can_process();
$documents = $can_see_documents ? documents_for_resident($connection, $id, 100) : [];
$issued_count = count(array_filter($documents, static fn (array $d): bool => $d['status'] === 'released'));
// Health records of this resident: shown only to the Health module's role (Health Worker; health records are
// confidential). Due today / overdue follows the same rule as the Health list (health_due_sql()).
$can_see_health = health_can_manage() && health_ready($connection);
$health_records = [];
if ($can_see_health) {
    $statement = $connection->prepare('SELECT h.id, h.record_no, h.service, h.service_details, h.health_worker, h.service_date, h.status, h.follow_up_date, h.archived_at, h.resident_id, ' . health_due_sql('h') . ' AS is_due FROM health_records h WHERE h.resident_id = :id AND h.archived_at IS NULL ORDER BY h.service_date DESC, h.id DESC LIMIT 100');
    $statement->execute(['id' => $id]);
    $health_records = $statement->fetchAll();
}
// Disbursements (DVs) paid or to be paid to this resident: shown only to Financial Management (Treasurer and Admin).
$can_see_payments = finance_can('view') && finance_ready($connection);
$payments = $can_see_payments ? finance_resident_payments($connection, $id) : [];
$paid_total = 0;
foreach ($payments as $payment) if ($payment['status'] === 'released') $paid_total += finance_cents($payment['amount']);
$paid_count = count(array_filter($payments, static fn (array $p): bool => $p['status'] === 'released'));
// Archive (Secretary, System Administrator) and Delete (System Administrator, archived residents with no records).
$archive_ready = residents_archive_ready($connection);
$archived = $archive_ready && ($resident['archived_at'] ?? null) !== null;
$archived_by = null;
if ($archived && $resident['archived_by'] !== null) {
    $statement = $connection->prepare('SELECT name FROM users WHERE id = :id');
    $statement->execute(['id' => $resident['archived_by']]);
    $archived_by = $statement->fetchColumn() ?: null;
}
$delete_blockers = $archived && residents_can_delete() ? residents_delete_blockers($connection, $id) : [];
$resident_name = residents_full_name($resident);
$page_title = 'Resident Details'; $active_page = 'residents';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<?php if ($success = flash('resident_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($failure = flash('resident_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
<article class="dashboard-panel resident-detail">
    <div class="page-heading">
        <div>
            <a class="announcement-back" href="residents.php"><span aria-hidden="true">&larr;</span> Back</a>
            <span class="eyebrow">Resident #<?= e((string) $resident['id']) ?></span>
            <h1><?= e(residents_full_name($resident)) ?></h1>
            <p><?= residents_status_badge($resident['status']) ?><?= $archived ? ' <span class="resident-status resident-status-inactive">Archived</span>' : '' ?> <span class="resident-detail-meta">Profile created <?= e(residents_format_date($resident['created_at'])) ?></span></p>
        </div>
        <?php if ($can_manage): $rid = e((string) $resident['id']); ?>
            <div class="resident-detail-actions">
                <?php if (!$archived): ?>
                    <a class="btn announcement-edit-btn" href="resident_form.php?id=<?= $rid ?>">Edit Resident</a>
                    <a class="btn btn-light resident-action-btn" href="resident_status.php?id=<?= $rid ?>">Change Status</a>
                    <a class="btn btn-light resident-action-btn" href="resident_household.php?id=<?= $rid ?>">Manage Household</a>
                    <?php if ($archive_ready): $can_archive = in_array($resident['status'], residents_archivable_statuses(), true); ?>
                        <form method="post" action="resident_action.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $rid ?>"><input type="hidden" name="action" value="archive"><input type="hidden" name="reason" value="">
                            <button class="btn btn-outline-danger" type="submit" data-form-confirm="custom" data-dialog-heading="Archive this resident?" data-dialog-message="<?= e($resident_name . ' will be hidden from the Residents list and kept under Status: Archived. The current household membership is ended and the login account (if any) is suspended. It can be restored.') ?>"<?= $can_archive ? ' data-dialog-reason="Reason (for example moved to another barangay, duplicate profile)"' : ' data-dialog-blocked="Only a resident who is Inactive, Moved, Deceased or Pending can be archived. Use Change Status first." data-dialog-hide-confirm="true"' ?> data-dialog-confirm="Archive" data-dialog-dismiss="Cancel" data-dialog-danger="true">Archive</button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <form method="post" action="resident_action.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $rid ?>"><input type="hidden" name="action" value="restore">
                        <button class="btn btn-outline-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Restore this resident?" data-dialog-message="<?= e($resident_name . ' will appear in the Residents list again with the status ' . (residents_status_labels()[$resident['status']] ?? $resident['status']) . '. The household and the login account are not turned back on automatically.') ?>" data-dialog-confirm="Restore" data-dialog-dismiss="Cancel">Restore</button>
                    </form>
                    <?php if (residents_can_delete()): ?>
                        <form method="post" action="resident_action.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $rid ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="reason" value="">
                            <button class="btn btn-outline-danger" type="submit" data-form-confirm="custom" data-dialog-heading="Delete this resident permanently?" data-dialog-message="<?= e($delete_blockers === [] ? $resident_name . ' will be deleted permanently, with the household membership history. This cannot be undone. The name stays in the Audit Logs.' : $resident_name . ' has records, so the profile must be kept.') ?>"<?= $delete_blockers === [] ? ' data-dialog-reason="Type DELETE to confirm"' : ' data-dialog-blocked="' . e('Cannot be deleted: there are records in ' . residents_join_labels($delete_blockers) . '. The resident stays archived.') . '" data-dialog-hide-confirm="true"' ?> data-dialog-confirm="Delete Permanently" data-dialog-dismiss="Cancel" data-dialog-danger="true">Delete</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($archived): ?>
        <div class="dashboard-status warning" role="status">Archived <?= e(residents_format_date((string) $resident['archived_at'])) ?><?= $archived_by ? ' by ' . e((string) $archived_by) : '' ?>. Reason: <?= e((string) $resident['archive_reason']) ?>. Restore the profile to edit it.</div>
    <?php endif; ?>

    <div class="resident-detail-grid">
        <section class="resident-detail-section">
            <h2>Personal Information</h2>
            <dl class="activity-detail-list">
                <div><dt>Full name</dt><dd><?= e(residents_full_name($resident)) ?></dd></div>
                <div><dt>Birthdate</dt><dd><?= $resident['birth_date'] ? e(residents_format_date($resident['birth_date'])) : $not_recorded ?></dd></div>
                <div><dt>Age</dt><dd><?= $age === null ? '<span class="activity-detail-muted">Unknown</span>' : e((string) $age) . ($age >= 60 ? ' <span class="resident-tag">Senior Citizen</span>' : '') . (residents_birth_date_suspect($resident['birth_date']) ? ' <span class="resident-status resident-status-pending" title="Older than ' . RESIDENTS_MAX_AGE . ' years: the birth year may have been typed wrong.">Check birthdate</span>' : '') ?></dd></div>
                <div><dt>Sex</dt><dd><?= isset(residents_sex_labels()[$resident['sex']]) ? e(residents_sex_labels()[$resident['sex']]) : '<span class="activity-detail-muted">Unspecified</span>' ?></dd></div>
                <div><dt>Civil status</dt><dd><?= isset(residents_civil_status_labels()[$resident['civil_status']]) ? e(residents_civil_status_labels()[$resident['civil_status']]) : $not_recorded ?></dd></div>
                <?php if (residents_sector_ready($connection)): $sector_tags = residents_sector_tags($resident + ['custom_sectors' => implode('|', residents_resident_custom_sectors($connection, (int) $resident['id']))]); ?><div><dt>Sector</dt><dd><?= $sector_tags !== '' ? ltrim($sector_tags) : '<span class="activity-detail-muted">None</span>' ?></dd></div><?php endif; ?>
            </dl>
        </section>

        <section class="resident-detail-section">
            <h2>Contact and Address</h2>
            <dl class="activity-detail-list">
                <div><dt>Contact number</dt><dd><?= $resident['contact_number'] ? e($resident['contact_number']) : $not_recorded ?></dd></div>
                <div><dt>Address</dt><dd class="resident-wrap"><?= nl2br(e($resident['address'])) ?></dd></div>
                <div><dt>Purok</dt><dd><?= e(residents_purok_label($resident['purok'])) ?></dd></div>
                <?php if (array_key_exists('residency_start_year', $resident)): $years = residents_years_of_residency($resident['residency_start_year']); ?>
                    <div><dt>Years of residency</dt><dd><?= $years === null ? $not_recorded : e($years . ' year' . ($years === 1 ? '' : 's') . ' (since ' . $resident['residency_start_year'] . ')') ?></dd></div>
                <?php endif; ?>
            </dl>
        </section>

        <section class="resident-detail-section">
            <h2>Household Information</h2>
            <?php if ($membership === null): ?>
                <p class="resident-pending">Household assignment pending.</p>
            <?php else: ?>
                <dl class="activity-detail-list">
                    <div><dt>Household number</dt><dd><?= e($membership['household_no']) ?></dd></div>
                    <div><dt>Household head</dt><dd><?= $membership['household_head_resident_id'] ? ($is_head ? 'This resident' : '<a class="activity-detail-link" href="resident_view.php?id=' . e((string) $membership['household_head_resident_id']) . '">' . e(residents_full_name($membership)) . '</a>') : '<span class="activity-detail-muted">No designated head</span>' ?></dd></div>
                    <div><dt>Relationship to head</dt><dd><?= $is_head ? 'Household Head' : ($membership['relationship_to_head'] ? e($membership['relationship_to_head']) : $not_recorded) ?></dd></div>
                    <div><dt>Member since</dt><dd><?= $membership['joined_at'] ? e(residents_format_date($membership['joined_at'])) : $not_recorded ?></dd></div>
                </dl>
            <?php endif; ?>
            <?php if ($history !== []): ?>
                <h3 class="resident-subheading">Previous households</h3>
                <ul class="resident-history">
                    <?php foreach ($history as $past): ?><li><strong><?= e($past['household_no']) ?></strong><span><?= $past['is_primary'] ? '' : 'Secondary · ' ?><?= e($past['joined_at'] ? residents_format_date($past['joined_at']) : 'Unknown') ?> – <?= e($past['left_at'] ? residents_format_date($past['left_at']) : 'Open') ?></span></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="resident-detail-section">
            <h2>Resident Status</h2>
            <dl class="activity-detail-list">
                <div><dt>Current status</dt><dd><?= residents_status_badge($resident['status']) ?></dd></div>
                <div><dt>Login account</dt><dd><?php if ($resident['user_id'] !== null): ?><?= $account_status === 'suspended' ? '<span class="resident-status resident-status-inactive">Suspended</span>' : ($account_status === 'pending' ? '<span class="resident-status resident-status-pending">Pending</span>' : '<span class="resident-status resident-status-active">Active</span>') ?><?php else: ?><span class="activity-detail-muted">None</span><?php if ($can_add_account): ?> <a class="activity-detail-link" href="resident_account.php?id=<?= e((string) $resident['id']) ?>">Create Login Account</a><?php endif; ?><?php endif; ?></dd></div>
                <div><dt>Last updated</dt><dd><?= e(residents_format_date($resident['updated_at'])) ?></dd></div>
            </dl>
        </section>
    </div>

    <?php if ($can_see_documents): ?>
        <section class="resident-detail-section resident-documents" aria-labelledby="resident-documents-heading">
            <div class="resident-documents-head">
                <div>
                    <h2 id="resident-documents-heading">Documents</h2>
                    <p class="resident-detail-meta"><?= e((string) count($documents)) ?> request<?= count($documents) === 1 ? '' : 's' ?> · <?= e((string) $issued_count) ?> issued (released)</p>
                </div>
                <?php if ($resident['status'] === 'active' && role_can('documents.request.create')): ?><a class="btn btn-sm btn-outline-primary" href="document_request_form.php?resident=<?= e((string) $resident['id']) ?>">New Request</a><?php endif; ?>
            </div>
            <?php if ($documents === []): ?>
                <p class="resident-static">No documents have been requested or issued for this resident.</p>
            <?php else: ?>
                <div class="resident-table-wrap">
                    <table class="resident-table">
                        <thead><tr><th scope="col">Reference</th><th scope="col">Document</th><th scope="col">Purpose</th><th scope="col">Requested</th><th scope="col">Issued</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($documents as $document): ?>
                            <tr>
                                <td class="resident-id"><?= e($document['reference_code']) ?></td>
                                <td class="resident-name"><?= e($document['document_type']) ?></td>
                                <td class="resident-wrap"><?= e($document['purpose']) ?></td>
                                <td><?= e(documents_format_datetime($document['requested_at'])) ?></td>
                                <td><?= $document['status'] === 'released' && $document['released_at'] ? e(documents_format_datetime($document['released_at'])) : '<span class="activity-detail-muted">—</span>' ?></td>
                                <td><?= documents_status_badge($document['status']) ?></td>
                                <td><a class="btn btn-sm btn-outline-primary" href="document_view.php?id=<?= e((string) $document['id']) ?>">View</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <ul class="resident-cards">
                    <?php foreach ($documents as $document): ?>
                        <li class="resident-card">
                            <div class="resident-card-top"><strong><?= e($document['document_type']) ?></strong><?= documents_status_badge($document['status']) ?></div>
                            <p><?= e($document['reference_code']) ?> · Requested <?= e(documents_format_datetime($document['requested_at'])) ?></p>
                            <?php if ($document['status'] === 'released' && $document['released_at']): ?><p>Issued <?= e(documents_format_datetime($document['released_at'])) ?></p><?php endif; ?>
                            <p><?= e($document['purpose']) ?></p>
                            <div class="management-actions"><a class="btn btn-sm btn-outline-primary" href="document_view.php?id=<?= e((string) $document['id']) ?>">View</a></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($can_see_payments): ?>
        <section class="resident-detail-section resident-documents" id="payments" aria-labelledby="resident-payments-heading">
            <div class="resident-documents-head">
                <div>
                    <h2 id="resident-payments-heading">Payments received</h2>
                    <p class="resident-detail-meta"><?= e((string) count($payments)) ?> disbursement voucher<?= count($payments) === 1 ? '' : 's' ?> · <?= e((string) $paid_count) ?> released, <?= e(finance_peso(finance_from_cents($paid_total))) ?> paid</p>
                </div>
            </div>
            <?php if ($payments === []): ?>
                <p class="resident-static">No disbursements are linked to this resident.</p>
            <?php else: ?>
                <div class="resident-table-wrap">
                    <table class="resident-table">
                        <thead><tr><th scope="col">DV No.</th><th scope="col">Date</th><th scope="col">Particulars</th><th scope="col">Amount</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($payments as $payment): ?>
                            <tr>
                                <td class="resident-id"><?= e($payment['reference_no']) ?></td>
                                <td><?= e(finance_format_date($payment['transaction_date'])) ?><?php if ($payment['status'] === 'released' && $payment['release_date']): ?><br><span class="activity-detail-muted">Released <?= e(finance_format_date($payment['release_date'])) ?></span><?php endif; ?></td>
                                <td class="resident-wrap"><?= e($payment['description']) ?><br><span class="activity-detail-muted"><?= e($payment['category_name']) ?></span></td>
                                <td class="resident-amount"><?= e(finance_peso($payment['amount'])) ?></td>
                                <td><?= finance_status_badge($payment['status']) ?></td>
                                <td class="document-actions-cell"><a class="btn btn-sm btn-outline-primary" href="finance_view.php?id=<?= e((string) $payment['id']) ?>">View</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <ul class="resident-cards">
                    <?php foreach ($payments as $payment): ?>
                        <li class="resident-card">
                            <div class="resident-card-top"><strong><?= e(finance_peso($payment['amount'])) ?></strong><?= finance_status_badge($payment['status']) ?></div>
                            <p><?= e($payment['reference_no']) ?> · <?= e(finance_format_date($payment['transaction_date'])) ?></p>
                            <p><?= e($payment['description']) ?></p>
                            <div class="management-actions"><a class="btn btn-sm btn-outline-primary" href="finance_view.php?id=<?= e((string) $payment['id']) ?>">View</a></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($can_see_health): ?>
        <section class="resident-detail-section resident-documents" aria-labelledby="resident-health-heading">
            <div class="resident-documents-head">
                <div>
                    <h2 id="resident-health-heading">Health Records</h2>
                    <p class="resident-detail-meta"><?= e((string) count($health_records)) ?> record<?= count($health_records) === 1 ? '' : 's' ?><?php $due_here = count(array_filter($health_records, 'health_is_due')); ?><?= $due_here > 0 ? ' · <strong>' . e((string) $due_here) . ' due today or overdue</strong>' : '' ?></p>
                </div>
                <?php if ($resident['status'] === 'active'): ?><a class="btn btn-sm btn-outline-primary" href="health_form.php?resident=<?= e((string) $resident['id']) ?>">Add Health Record</a><?php endif; ?>
            </div>
            <?php if ($health_records === []): ?>
                <p class="resident-static">No health records for this resident yet.</p>
            <?php else: ?>
                <div class="resident-table-wrap">
                    <table class="resident-table">
                        <thead><tr><th scope="col">Record No.</th><th scope="col">Service</th><th scope="col">Health Worker</th><th scope="col">Date</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($health_records as $health): ?>
                            <tr>
                                <td class="resident-id"><?= e($health['record_no']) ?></td>
                                <td class="resident-name"><?= e(health_service_label($health)) ?></td>
                                <td><?= e($health['health_worker']) ?></td>
                                <td><?= e(health_format_date($health['service_date'])) ?></td>
                                <td><?= health_status_badge($health['status']) ?><?php $due_visit = health_is_due($health) && $health['status'] === 'scheduled' && $health['service_date'] <= date('Y-m-d'); ?><?php if ($due_visit): ?> <span class="activity-detail-muted"><strong><?= $health['service_date'] < date('Y-m-d') ? 'Overdue visit' : 'Visit today' ?></strong></span><?php elseif ($health['follow_up_date'] && $health['status'] !== 'cancelled'): ?> <span class="activity-detail-muted"><?= health_is_due($health) ? '<strong>' . ($health['follow_up_date'] < date('Y-m-d') ? 'Overdue' : 'Due today') . '</strong> · ' : 'Follow-up ' ?><?= e(health_format_date($health['follow_up_date'])) ?></span><?php endif; ?></td>
                                <td><a class="btn btn-sm btn-outline-primary" href="health_view.php?id=<?= e((string) $health['id']) ?>">View</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <ul class="resident-cards">
                    <?php foreach ($health_records as $health): ?>
                        <li class="resident-card">
                            <div class="resident-card-top"><strong><?= e(health_service_label($health)) ?></strong><?= health_status_badge($health['status']) ?></div>
                            <p><?= e($health['record_no']) ?> · <?= e(health_format_date($health['service_date'])) ?> · <?= e($health['health_worker']) ?><?= $health['follow_up_date'] && $health['status'] !== 'cancelled' ? ' · ' . (health_is_due($health) ? 'Due ' : 'Follow-up ') . e(health_format_date($health['follow_up_date'])) : '' ?></p>
                            <div class="management-actions"><a class="btn btn-sm btn-outline-primary" href="health_view.php?id=<?= e((string) $health['id']) ?>">View</a></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</article>
<?php if ($can_manage && $archive_ready) require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
