<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();
if (!inventory_slips_ready($connection)) { flash('inventory_error', 'The Borrower\'s Slip needs its database update first (20261209_inventory_borrow_slips.sql).'); redirect('inventory_borrowed.php'); }

// One Borrower's Slip: the borrower, the items with their condition when released and when returned, who released them
// and who received them back, and the photo or scan of the slip signed at release and at return. Uploading again
// replaces the file shown here; the earlier file stays in storage and the change is in the audit log.
$slip_id = filter_var($_GET['id'] ?? $_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$slip = inventory_slip_find($connection, $slip_id);
if ($slip === null) { http_response_code(404); exit('Borrower\'s Slip not found.'); }
$lines = inventory_slip_lines($connection, $slip_id);
$any_returned = array_filter($lines, static fn (array $line): bool => $line['actual_return_date'] !== null) !== [];
$back = 'inventory_slip.php?id=' . $slip_id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A file larger than post_max_size arrives with an empty $_POST (no CSRF token): report the size, not an expired session.
    if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { flash('inventory_error', 'The file is larger than 10 MB.'); redirect($back); }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('inventory_error', 'Your session expired. Please try again.'); redirect($back); }
    $kind = (string) ($_POST['kind'] ?? '');
    if (($_POST['action'] ?? '') !== 'upload' || !in_array($kind, ['release', 'return'], true)) { flash('inventory_error', 'Unknown action.'); redirect($back); }
    if ($kind === 'return' && !$any_returned) { flash('inventory_error', 'Record the return first, then upload the slip the borrower signed on return.'); redirect($back); }
    $stored = null;
    try {
        $stored = inventory_store_slip_file($_FILES['slip_file'] ?? []);
        $original = inventory_clean_filename((string) ($_FILES['slip_file']['name'] ?? ''));
        $connection->beginTransaction();
        $locked = inventory_slip_find($connection, $slip_id, true);
        if ($locked === null) throw new RuntimeException('The slip could not be found.');
        $connection->prepare("UPDATE inventory_borrow_slips SET {$kind}_file = :file, {$kind}_file_name = :name, {$kind}_file_by = :user, {$kind}_file_at = NOW() WHERE id = :id")
            ->execute(['file' => $stored, 'name' => $original, 'user' => current_user()['id'], 'id' => $slip_id]);
        inventory_slip_audit($connection, $slip_id, 'inventory_slip_file_uploaded', ['slip' => $locked['slip_no'], 'signed_slip' => $kind === 'release' ? 'At release' : 'At return', 'file' => $original] + ($locked[$kind . '_file_name'] ? ['replaced' => $locked[$kind . '_file_name']] : []));
        $connection->commit();
        flash('inventory_success', ($kind === 'release' ? 'Signed slip (release)' : 'Signed slip (return)') . ' uploaded for ' . $locked['slip_no'] . '.');
    } catch (PDOException) {
        if ($connection->inTransaction()) $connection->rollBack();
        // The new file was never linked to the slip, so it is removed again; nothing else changed.
        if ($stored !== null && ($path = inventory_slip_file_path($stored)) !== null) @unlink($path);
        flash('inventory_error', 'The file could not be saved. No changes were made.');
    } catch (RuntimeException $exception) {
        if ($connection->inTransaction()) $connection->rollBack();
        if ($stored !== null && ($path = inventory_slip_file_path($stored)) !== null) @unlink($path);
        flash('inventory_error', $exception->getMessage());
    }
    redirect($back);
}

$status = inventory_slip_status($slip, $lines);
$open = $status !== 'returned';
$muted = '<span class="activity-detail-muted">—</span>';
$conditions = inventory_release_conditions();
$return_conditions = inventory_return_conditions();
$resident_link = $slip['resident_id'] !== null && can_access_navigation('residents');
$datetime = static fn (?string $value): string => $value ? date('M j, Y g:i A', strtotime($value)) : '';
// The signed-slip panel for one moment (release or return).
$file_panel = static function (string $kind, string $title, string $help, bool $allowed, string $blocked) use ($slip, $slip_id, $datetime): void {
    $stored = $slip[$kind . '_file'];
    $exists = inventory_slip_file_path($stored) !== null;
    $is_pdf = $stored !== null && str_ends_with((string) $stored, '.pdf');
    $url = 'inventory_slip_file.php?id=' . $slip_id . '&kind=' . $kind; ?>
    <div class="inventory-slip-file">
        <h3><?= e($title) ?></h3>
        <?php if ($stored !== null): ?>
            <?php if (!$exists): ?><p class="dashboard-status warning">The uploaded file could not be found in storage. Upload it again.</p>
            <?php elseif ($is_pdf): ?><a class="btn btn-sm btn-outline-primary" href="<?= e($url) ?>" target="_blank" rel="noopener">Download PDF</a>
            <?php else: ?><a href="<?= e($url) ?>" target="_blank" rel="noopener"><img class="inventory-slip-thumb" src="<?= e($url) ?>" alt="<?= e($title) ?>"></a><?php endif; ?>
            <p class="inventory-sub"><?= e((string) $slip[$kind . '_file_name']) ?> · Uploaded <?= e($datetime($slip[$kind . '_file_at'])) ?><?= $slip[$kind . '_file_by_name'] ? ' by ' . e($slip[$kind . '_file_by_name']) : '' ?></p>
        <?php else: ?>
            <p class="resident-static"><?= e($help) ?></p>
        <?php endif; ?>
        <?php if ($allowed): ?>
            <form method="post" enctype="multipart/form-data" class="inventory-slip-upload">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $slip_id) ?>"><input type="hidden" name="action" value="upload"><input type="hidden" name="kind" value="<?= e($kind) ?>">
                <label class="form-label" for="slip-file-<?= e($kind) ?>"><?= $stored !== null ? 'Replace with a new photo or scan' : 'Photo or scan of the signed slip' ?></label>
                <input class="form-control" type="file" id="slip-file-<?= e($kind) ?>" name="slip_file" accept="image/jpeg,image/png,image/webp,application/pdf" required>
                <div class="form-text">JPG, PNG, WebP or PDF, up to 10 MB.</div>
                <button class="btn btn-sm btn-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Upload this signed slip?" data-dialog-message="<?= e($stored !== null ? 'The new file will be shown on this slip. The earlier file is kept and the change is recorded in the audit log.' : 'The file will be attached to this Borrower\'s Slip as proof of the borrower\'s signature.') ?>" data-dialog-confirm="Upload" data-dialog-dismiss="Cancel">Upload</button>
            </form>
        <?php else: ?>
            <p class="activity-detail-muted"><?= e($blocked) ?></p>
        <?php endif; ?>
    </div>
<?php };

$page_title = 'Borrower\'s Slip ' . $slip['slip_no']; $active_page = 'inventory';
$page_styles = ['assets/css/inventory.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<?php if ($success = flash('inventory_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($failure = flash('inventory_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
<article class="dashboard-panel resident-detail">
    <div class="page-heading">
        <div>
            <a class="announcement-back" href="inventory_borrowed.php"><span aria-hidden="true">&larr;</span> Back to Borrowed Items</a>
            <span class="eyebrow">Borrower's Slip</span>
            <h1><?= e($slip['slip_no']) ?></h1>
            <p><?= inventory_slip_badge($status) ?> <span class="resident-detail-meta"><?= e($slip['borrower_name']) ?> · <?= e(count($lines) . ' item' . (count($lines) === 1 ? '' : 's')) ?> · Return by <?= e(inventory_format_date($slip['expected_return_date'])) ?></span></p>
        </div>
        <div class="resident-detail-actions">
            <a class="btn btn-light resident-action-btn" href="inventory_slip_print.php?id=<?= e((string) $slip_id) ?>" target="_blank" rel="noopener">Print Slip</a>
            <?php if ($open): ?><a class="btn announcement-edit-btn" href="inventory_slip_return.php?id=<?= e((string) $slip_id) ?>">Record Return</a><?php endif; ?>
        </div>
    </div>
    <?php if ($open && $slip['release_file'] === null): ?><p class="dashboard-status warning" role="status">No signed slip uploaded yet. Print the slip, have the borrower sign it before taking the items, then upload a photo or scan below.</p><?php endif; ?>

    <div class="resident-detail-grid">
        <section class="resident-detail-section">
            <h2>Borrower</h2>
            <dl class="activity-detail-list">
                <div><dt>Name</dt><dd><?= e($slip['borrower_name']) ?><?php if ($slip['resident_id'] !== null): ?> <span class="resident-status resident-status-active">Resident</span><?php endif; ?></dd></div>
                <?php if ($resident_link): ?><div><dt>Resident profile</dt><dd><a class="activity-detail-link" href="resident_view.php?id=<?= e((string) $slip['resident_id']) ?>">View profile</a></dd></div><?php endif; ?>
                <div><dt>Contact number</dt><dd><?= $slip['borrower_contact'] ? e($slip['borrower_contact']) : $muted ?></dd></div>
                <div><dt>Address / Purok</dt><dd class="resident-wrap"><?= e($slip['borrower_address']) ?></dd></div>
            </dl>
        </section>
        <section class="resident-detail-section">
            <h2>Borrow Details</h2>
            <dl class="activity-detail-list">
                <div><dt>Purpose</dt><dd class="resident-wrap"><?= e($slip['purpose']) ?></dd></div>
                <div><dt>Date borrowed</dt><dd><?= e(inventory_format_date($slip['date_borrowed'])) ?></dd></div>
                <div><dt>Return by</dt><dd><?= e(inventory_format_date($slip['expected_return_date'])) ?><?= $status === 'overdue' ? ' ' . inventory_slip_badge('overdue') : '' ?></dd></div>
                <div><dt>Remarks</dt><dd class="resident-wrap"><?= $slip['remarks'] ? nl2br(e($slip['remarks'])) : $muted ?></dd></div>
            </dl>
        </section>
        <section class="resident-detail-section">
            <h2>Released and Received</h2>
            <dl class="activity-detail-list">
                <div><dt>Released by</dt><dd><?= $slip['released_by_name'] ? e($slip['released_by_name']) : $muted ?><span class="inventory-sub"><?= e($datetime($slip['created_at'])) ?></span></dd></div>
                <div><dt>Received back by</dt><dd><?php if ($slip['returned_at'] !== null): ?><?= $slip['received_by_name'] ? e($slip['received_by_name']) : $muted ?><span class="inventory-sub">All items back on <?= e(inventory_format_date($slip['returned_at'])) ?></span><?php elseif ($any_returned): ?>Partly returned — see each item below<?php else: ?><?= $muted ?><?php endif; ?></dd></div>
            </dl>
        </section>
    </div>

    <section class="resident-detail-section inventory-history">
        <div class="inventory-history-head"><h2>Items</h2><span class="activity-detail-muted">Condition when released and when returned</span></div>
        <div class="resident-table-wrap inventory-history-table"><table class="resident-table inventory-slip-table"><thead><tr><th scope="col">Item</th><th scope="col">Quantity</th><th scope="col">Released</th><th scope="col">Returned</th><th scope="col">Received by</th></tr></thead><tbody>
            <?php foreach ($lines as $line): ?>
                <tr class="<?= $line['actual_return_date'] === null && $status === 'overdue' ? 'inventory-row-attention' : '' ?>">
                    <td class="resident-name"><a class="activity-detail-link" href="inventory_view.php?id=<?= e((string) $line['item_id']) ?>"><?= e($line['item_code']) ?></a> <?= e($line['item_name']) ?><span class="inventory-sub"><?= e($line['borrow_code']) ?></span></td>
                    <td><?= e(number_format((int) $line['quantity']) . ' ' . $line['unit']) ?></td>
                    <td><?= $line['release_condition'] !== null ? e($conditions[$line['release_condition']] ?? $line['release_condition']) : $muted ?><span class="inventory-sub">by <?= e((string) ($line['processed_by_name'] ?? '—')) ?></span></td>
                    <td><?php if ($line['actual_return_date'] === null): ?><span class="resident-status resident-status-moved">Still out</span><?php else: ?><?= e(inventory_format_date($line['actual_return_date'])) ?> · <?= e($return_conditions[$line['return_condition']] ?? (string) $line['return_condition']) ?><span class="inventory-sub"><?= e(number_format((int) $line['returned_quantity'])) ?> back<?= (int) $line['damaged_quantity'] > 0 ? ' · ' . e((string) $line['damaged_quantity']) . ' damaged' : '' ?><?= (int) $line['missing_quantity'] > 0 ? ' · ' . e((string) $line['missing_quantity']) . ' missing' : '' ?></span><?php if ($line['return_remarks']): ?><span class="inventory-sub resident-wrap"><?= e($line['return_remarks']) ?></span><?php endif; ?><?php endif; ?></td>
                    <td><?= $line['returned_to_name'] ? e($line['returned_to_name']) : $muted ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <ul class="resident-cards">
            <?php foreach ($lines as $line): ?>
                <li class="resident-card">
                    <div class="resident-card-top"><strong><?= e(number_format((int) $line['quantity']) . ' ' . $line['unit'] . ' · ' . $line['item_name']) ?></strong><?= $line['actual_return_date'] === null ? '<span class="resident-status resident-status-moved">Still out</span>' : '<span class="resident-status resident-status-active">Returned</span>' ?></div>
                    <p>Released: <?= e($line['release_condition'] !== null ? ($conditions[$line['release_condition']] ?? '') : '—') ?> · by <?= e((string) ($line['processed_by_name'] ?? '—')) ?></p>
                    <?php if ($line['actual_return_date'] !== null): ?><p>Returned <?= e(inventory_format_date($line['actual_return_date'])) ?>: <?= e($return_conditions[$line['return_condition']] ?? '') ?> · <?= e(number_format((int) $line['returned_quantity'])) ?> back<?= (int) $line['damaged_quantity'] > 0 ? ' · ' . e((string) $line['damaged_quantity']) . ' damaged' : '' ?><?= (int) $line['missing_quantity'] > 0 ? ' · ' . e((string) $line['missing_quantity']) . ' missing' : '' ?> · received by <?= e((string) ($line['returned_to_name'] ?? '—')) ?></p><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="resident-detail-section inventory-history">
        <div class="inventory-history-head"><h2>Signed Slip</h2><span class="activity-detail-muted">Proof of the borrower's signature</span></div>
        <div class="inventory-slip-files">
            <?php $file_panel('release', 'Signed at release', 'Print the slip, have the borrower sign it before taking the items, then upload a photo or scan here.', true, ''); ?>
            <?php $file_panel('return', 'Signed at return', 'When the items come back, record the return, have the borrower sign the return part of the slip, then upload it here.', $any_returned, 'Available after the return is recorded.'); ?>
        </div>
    </section>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</article>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
