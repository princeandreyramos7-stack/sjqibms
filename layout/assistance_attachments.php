<?php
// Proof files of Relief & Assistance (a payout or one record): the list, Upload (managers and the Treasurer) and Remove
// (managers; the file is archived, not deleted). Expects: $attachments (assistance_attachments()), $attach_parent
// ('payout' | 'record'), $attach_id, $attach_return (this page), $attach_can_upload, $attach_can_remove.
?>
<section class="resident-detail-section ast-proof">
    <h2>Proof Files</h2>
    <p class="drr-hint">Photos or scans of the signed distribution sheet, signed acknowledgments and photos of the distribution, for liquidation and audit.</p>
    <?php if ($attachments === []): ?>
        <p class="drr-hint">No files uploaded yet.</p>
    <?php else: ?>
        <ul class="resident-history ast-proof-list">
            <?php foreach ($attachments as $file): ?>
                <li>
                    <strong><a class="activity-detail-link" href="assistance_file.php?id=<?= e((string) $file['id']) ?>" target="_blank" rel="noopener"><?= e($file['file_name']) ?></a></strong>
                    <span><?= e(assistance_attachment_kinds()[$file['kind']] ?? 'Proof') ?><?= $file['description'] ? ' · ' . e($file['description']) : '' ?> · <?= e(number_format((int) $file['file_size'] / 1024, 0)) ?> KB · <?= e(disaster_format_datetime($file['uploaded_at'])) ?><?= $file['uploaded_by_name'] ? ' · ' . e($file['uploaded_by_name']) : '' ?></span>
                    <?php if ($attach_can_remove): ?>
                        <form method="post" action="assistance_action.php" class="ast-proof-remove">
                            <?= csrf_field() ?><input type="hidden" name="action" value="archive_file"><input type="hidden" name="id" value="<?= e((string) $file['id']) ?>"><input type="hidden" name="return" value="<?= e($attach_return) ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit" data-form-confirm="custom" data-dialog-heading="Remove this file?" data-dialog-message="<?= e($file['file_name']) ?> will be removed from the list. It is kept in the archive and the removal is recorded in the audit log." data-dialog-confirm="Remove File" data-dialog-dismiss="Keep" data-dialog-danger="true">Remove</button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($attach_can_upload): ?>
        <form method="post" action="assistance_action.php" enctype="multipart/form-data" class="ast-action-form ast-proof-upload">
            <?= csrf_field() ?><input type="hidden" name="action" value="upload_file"><input type="hidden" name="parent" value="<?= e($attach_parent) ?>"><input type="hidden" name="id" value="<?= e((string) $attach_id) ?>"><input type="hidden" name="return" value="<?= e($attach_return) ?>">
            <label class="form-label" for="proof-kind">What is it? <span class="resident-required" aria-hidden="true">*</span></label>
            <select class="form-select" id="proof-kind" name="kind" required><?php foreach (assistance_attachment_kinds() as $value => $label): ?><option value="<?= e($value) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
            <label class="form-label" for="proof-description">Description</label>
            <input class="form-control" id="proof-description" name="description" maxlength="150" placeholder="e.g. Page 1 of 2, signed on Dec 20">
            <label class="form-label" for="proof-file">Photo or PDF scan <span class="resident-required" aria-hidden="true">*</span></label>
            <input class="form-control" type="file" id="proof-file" name="proof" accept="image/jpeg,image/png,image/webp,application/pdf" required>
            <div class="form-text">JPG, PNG, WebP or PDF, up to 10 MB.</div>
            <button class="btn btn-outline-primary drr-cancel-btn" type="submit">Upload File</button>
        </form>
    <?php endif; ?>
</section>
