<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/documents.php';
require_auth();
if (!documents_can_process()) { http_response_code(403); exit('Access denied.'); }
$connection = db();
$installed = documents_templates_installed($connection);
// Fee per copy of each document; the System Administrator edits it from the card ("Edit Fee").
$can_edit_fees = documents_can_manage_types() && documents_fees_ready($connection);
$type_rows = [];
foreach (documents_type_rows($connection) as $row) $type_rows[$row['name']] = $row;
$without_format = array_values(array_filter(array_keys(documents_types()), static fn (string $type): bool => documents_official_format_template($type) === null));
$fee_row = static function (string $type) use ($type_rows): string {
    return isset($type_rows[$type]) ? '<div><dt>Fee</dt><dd><strong>' . e(documents_fee_label($type_rows[$type]['fee_amount'])) . '</strong></dd></div>' : '';
};
// Fee history (who changed the fee, when, from what, and why), for answering residents who ask why the fee differs.
$history_block = static function (string $type) use ($connection, $type_rows): string {
    if (!isset($type_rows[$type])) return '';
    $history = documents_fee_history($connection, (int) $type_rows[$type]['id']);
    if ($history === []) return '';
    $html = '<details class="document-fee-history"><summary>Fee history (' . count($history) . ')</summary><ol>';
    foreach ($history as $change) {
        $html .= '<li><strong>' . e(date('M j, Y', strtotime((string) $change['changed_at']))) . '</strong> · ' . e(documents_fee_label($change['old_fee'])) . ' → ' . e(documents_fee_label($change['new_fee']))
            . '<span>' . e($change['reason']) . '</span><span class="activity-detail-muted">by ' . e($change['changed_by_name'] ?: 'Unavailable account') . '</span></li>';
    }
    return $html . '</ol></details>';
};
$edit_button = static function (string $type) use ($type_rows, $can_edit_fees): string {
    return $can_edit_fees && isset($type_rows[$type]) ? '<a class="btn btn-light resident-action-btn" href="document_types.php?edit=' . e((string) $type_rows[$type]['id']) . '&amp;return=templates#type-form">Edit Fee</a>' : '';
};
$page_title = 'Document Templates'; $active_page = 'documents';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading">
        <div><a class="announcement-back" href="documents.php"><span aria-hidden="true">&larr;</span> Back</a><h1>Document Templates</h1><p>Approved templates available for official document requests.</p></div>
        <?php if (documents_can_manage_types()): ?><a class="btn btn-primary announcements-new-btn" href="document_types.php">Add Document</a><?php endif; ?>
    </div>

    <?php if ($success = flash('document_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('document_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <section class="documents-section" aria-labelledby="approved-heading">
        <div class="section-heading"><div><h2 id="approved-heading">Official Templates</h2><p>The barangay's official formats. Each request is printed with the format of its document type, filled in from the resident's record.</p></div></div>
        <div class="document-template-grid">
            <?php foreach (array_keys(documents_types()) as $type): $format = documents_official_format_template($type); if ($format === null) continue; ?>
                <article class="document-template-card">
                    <span class="resident-status resident-status-active">Official format</span>
                    <h3><?= e($type) ?></h3>
                    <dl>
                        <div><dt>Used for</dt><dd><?= e($type) ?> requests</dd></div>
                        <div><dt>Format</dt><dd>A4 portrait</dd></div>
                        <?= $fee_row($type) ?>
                    </dl>
                    <?= $history_block($type) ?>
                    <div class="document-template-actions"><a class="btn btn-light resident-action-btn" href="document_preview.php?format=<?= e(rawurlencode($type)) ?>" target="_blank" rel="noopener">Preview (A4)</a><?= $edit_button($type) ?></div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php if ($without_format !== []): ?>
    <section class="documents-section" aria-labelledby="other-heading">
        <div class="section-heading"><div><h2 id="other-heading">Other Documents</h2><p>Documents added by the System Administrator. They can be requested, approved, released and paid; they have no official print format yet.</p></div></div>
        <div class="document-template-grid">
            <?php foreach ($without_format as $type): ?>
                <article class="document-template-card">
                    <span class="resident-status resident-status-inactive">No print format yet</span>
                    <h3><?= e($type) ?></h3>
                    <dl>
                        <div><dt>Used for</dt><dd><?= e($type) ?> requests</dd></div>
                        <?= $fee_row($type) ?>
                    </dl>
                    <?= $history_block($type) ?>
                    <div class="document-template-actions"><?= $edit_button($type) ?></div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
