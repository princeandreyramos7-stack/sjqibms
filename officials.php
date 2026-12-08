<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/officials.php';
require_once __DIR__ . '/includes/live_search.php';
officials_require_manage();
$connection = db();
$ready = officials_ready($connection);
$archive_ready = $ready && officials_archive_ready($connection);

// Barangay Officials and staff (barangay_personnel), listed by position rank. Search, status and Show (Current /
// Former officials) run in SQL. Former officials are archived records: kept with the date and reason, never deleted.
$search = mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100);
$status_filter = (string) ($_GET['status'] ?? '');
if (!array_key_exists($status_filter, officials_status_labels())) $status_filter = '';
$show_former = $archive_ready && (string) ($_GET['show'] ?? '') === 'former';
$records = [];
$ended_total = 0;
if ($ready) {
    $where = [];
    $params = [];
    if ($archive_ready) $where[] = $show_former ? 'archived_at IS NOT NULL' : 'archived_at IS NULL';
    if ($search !== '') {
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $where[] = '(full_name LIKE :search_name OR position LIKE :search_position OR committee LIKE :search_committee)';
        $params += ['search_name' => $like, 'search_position' => $like, 'search_committee' => $like];
    }
    if ($status_filter !== '' && !$show_former) { $where[] = 'status = :status'; $params['status'] = $status_filter; }
    $archive_columns = $archive_ready ? ', archived_at, archive_reason, (SELECT au.name FROM users au WHERE au.id = archived_by) AS archived_by_name' : '';
    // Former officials: most recent term first.
    $order = $show_former ? 'term_end_year DESC, archived_at DESC, ' . officials_order_sql($connection) : officials_order_sql($connection);
    $statement = $connection->prepare('SELECT id, full_name, position, committee, service_type, term_start_year, term_end_year, contact_number, status' . $archive_columns . ' FROM barangay_personnel' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY ' . $order . ' LIMIT 300');
    $statement->execute($params);
    $records = $statement->fetchAll();
    if ($archive_ready) $ended_total = (int) $connection->query('SELECT COUNT(*) FROM barangay_personnel WHERE archived_at IS NULL AND ' . officials_term_ended_sql())->fetchColumn();
}
$filtered = $search !== '' || $status_filter !== '';
$muted = static fn (string $text): string => '<span class="activity-detail-muted">' . e($text) . '</span>';
$return = http_build_query(array_filter(['q' => $search, 'status' => $status_filter, 'show' => $show_former ? 'former' : ''], static fn ($v): bool => $v !== ''));

// Term cell: the years, plus "Term ended" for a current official whose term is over.
$term_cell = static function (array $row) use ($muted, $show_former): string {
    $term = officials_term_label($row);
    $html = $term !== '' ? e($term) : $muted('Not recorded');
    if (!$show_former && officials_term_ended($row)) $html .= ' <span class="resident-status resident-status-pending">Term ended</span>';
    return $html;
};
// Archive (gray, with confirmation; a reason is asked when the term has not ended) or Restore.
$actions = static function (array $row) use ($archive_ready, $return): string {
    $html = '<div class="management-actions">';
    if (($row['archived_at'] ?? null) === null) $html .= '<a class="btn btn-sm btn-outline-primary" href="official_form.php?id=' . e((string) $row['id']) . '" aria-label="Edit ' . e($row['full_name']) . '">Edit</a>';
    if ($archive_ready) {
        $archived = ($row['archived_at'] ?? null) !== null;
        $name = officials_display_name($row);
        $ended = officials_term_ended($row);
        $message = $archived
            ? $name . ' will be listed with the current officials again, with the status they had before.'
            : $name . ' will move to Former officials and be set to Inactive, so they are no longer offered for hearings, Disaster or Health. The record is kept and can be restored.' . ($ended ? ' Their term (' . officials_term_label($row) . ') has ended.' : '');
        $html .= '<form method="post" action="official_action.php" class="doc-action-form">' . csrf_field()
            . '<input type="hidden" name="id" value="' . e((string) $row['id']) . '"><input type="hidden" name="action" value="' . ($archived ? 'restore' : 'archive') . '"><input type="hidden" name="return" value="' . e($return) . '">' . ($archived ? '' : '<input type="hidden" name="reason" value="">')
            . '<button class="btn btn-sm btn-outline-secondary" type="submit" data-form-confirm="custom" data-dialog-heading="' . e(($archived ? 'Restore ' : 'Archive ') . $name . '?') . '" data-dialog-message="' . e($message) . '" data-dialog-confirm="' . ($archived ? 'Restore' : 'Archive') . '" data-dialog-dismiss="Cancel"' . (!$archived && !$ended ? ' data-dialog-reason="Reason (the term has not ended: resigned, replaced, deceased…)"' : '') . '>' . ($archived ? 'Restore' : 'Archive') . '</button></form>';
    }
    return $html . '</div>';
};

$render_results = static function () use ($records, $filtered, $muted, $show_former, $term_cell, $actions): void {
    if ($records === []): ?>
        <div class="dashboard-empty-state"><?= $filtered ? 'No matching records found.' : ($show_former ? 'No former officials yet. Officials are listed here once archived (for example when their term ends).' : 'No barangay officials are recorded yet. Select Add Official to add the first one.') ?></div>
    <?php else: ?>
        <p class="activity-history-meta"><?= e((string) count($records)) ?> <?= $show_former ? 'former official' . (count($records) === 1 ? '' : 's') : 'official' . (count($records) === 1 ? '' : 's') . ' and staff' ?></p>
        <div class="resident-table-wrap">
            <table class="resident-table">
                <thead><tr><th scope="col">Name</th><th scope="col">Position</th><th scope="col">Committee</th><th scope="col">Term</th><?php if ($show_former): ?><th scope="col">Archived</th><?php else: ?><th scope="col">Contact</th><th scope="col">Status</th><?php endif; ?><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ($records as $row): ?>
                    <tr>
                        <td class="resident-name"><?= e(officials_display_name($row)) ?></td>
                        <td><?= e($row['position']) ?></td>
                        <td><?= $row['committee'] ? e($row['committee']) : $muted('—') ?></td>
                        <td><?= $term_cell($row) ?></td>
                        <?php if ($show_former): ?>
                            <td><?= e(residents_format_date($row['archived_at'])) ?><?= $row['archived_by_name'] ? '<span class="activity-detail-muted"> · ' . e($row['archived_by_name']) . '</span>' : '' ?><?php if ($row['archive_reason']): ?><br><span class="activity-detail-muted"><?= e($row['archive_reason']) ?></span><?php endif; ?></td>
                        <?php else: ?>
                            <td><?= $row['contact_number'] ? e($row['contact_number']) : $muted('Not recorded') ?></td>
                            <td><?= officials_status_badge($row['status']) ?></td>
                        <?php endif; ?>
                        <td><?= $actions($row) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <ul class="resident-cards">
            <?php foreach ($records as $row): $term = officials_term_label($row); ?>
                <li class="resident-card">
                    <div class="resident-card-top"><strong><?= e(officials_display_name($row)) ?></strong><?= $show_former ? '<span class="resident-status resident-status-inactive">Former</span>' : officials_status_badge($row['status']) ?></div>
                    <p><?= e($row['position']) ?><?= $row['committee'] ? ' · ' . e($row['committee']) : '' ?></p>
                    <p><?= $term_cell($row) ?><?= $show_former ? '' : ' · ' . ($row['contact_number'] ? e($row['contact_number']) : 'No contact recorded') ?></p>
                    <?php if ($show_former): ?><p class="activity-detail-muted">Archived <?= e(residents_format_date($row['archived_at'])) ?><?= $row['archive_reason'] ? ' · ' . e($row['archive_reason']) : '' ?></p><?php endif; ?>
                    <?= $actions($row) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif;
};
if ($ready && live_search_is_request()) live_search_respond($render_results);

$page_title = 'Barangay Officials'; $active_page = 'officials';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading">
        <div><h1>Barangay Officials</h1><p><?= $show_former ? 'Former officials: archived when their term ended or they left office. Kept for the records.' : 'Elected barangay officials and appointed staff.' ?></p></div>
        <?php if ($ready && !$show_former): ?><a class="btn btn-primary announcements-new-btn" href="official_form.php">Add Official</a><?php endif; ?>
    </div>
    <?php if ($success = flash('official_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('official_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">Barangay Officials needs a database update (committee, term, contact and On Leave status) before records can be listed and edited. No records have been changed.</div>
    <?php else: ?>
        <?php if (!$show_former && $ended_total > 0): ?>
            <div class="dashboard-status warning officials-ended" role="status">
                <span><?= e((string) $ended_total) ?> official<?= $ended_total === 1 ? '’s term has' : 's’ terms have' ?> ended. Archive <?= $ended_total === 1 ? 'that record' : 'those records' ?> to move <?= $ended_total === 1 ? 'it' : 'them' ?> to Former officials.</span>
                <form method="post" action="official_action.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="action" value="archive_ended"><input type="hidden" name="return" value="<?= e($return) ?>"><button class="btn btn-sm btn-outline-secondary" type="submit" data-form-confirm="custom" data-dialog-heading="Archive every official with an ended term?" data-dialog-message="<?= e($ended_total . ' official' . ($ended_total === 1 ? '' : 's') . ' whose term end year has passed will move to Former officials and be set to Inactive. The records are kept and can be restored one by one.') ?>" data-dialog-confirm="Archive <?= e((string) $ended_total) ?>" data-dialog-dismiss="Cancel">Archive all ended terms</button></form>
            </div>
        <?php endif; ?>
        <section class="dashboard-panel resident-list-panel">
            <form class="resident-filters" method="get" action="officials.php" data-live-search data-live-target="#official-results">
                <div class="resident-filter-group resident-filter-search"><label class="activity-filter-label" for="official-search">Search</label><input class="activity-filter-input" type="search" id="official-search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Name, position or committee" autocomplete="off" data-live-query></div>
                <?php if ($archive_ready): ?><div class="resident-filter-group"><label class="activity-filter-label" for="official-show">Show</label><select class="activity-filter-select" id="official-show" name="show"><option value="">Current officials</option><option value="former" <?= $show_former ? 'selected' : '' ?>>Former officials (archived)</option></select></div><?php endif; ?>
                <div class="resident-filter-group"><label class="activity-filter-label" for="official-status">Status</label><select class="activity-filter-select" id="official-status" name="status"><option value="">All</option><?php foreach (officials_status_labels() as $value => $label): ?><option value="<?= e($value) ?>" <?= $status_filter === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="activity-filter-actions"><button class="btn btn-primary btn-sm" type="submit" data-live-submit>Apply</button><a class="btn btn-outline-secondary btn-sm" href="officials.php" data-live-reset>Reset</a></div>
            </form>
            <div id="official-results" class="live-search-results"><?php $render_results(); ?></div>
        </section>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
