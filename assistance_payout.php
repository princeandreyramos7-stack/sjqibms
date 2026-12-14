<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/assistance.php';
assistance_require_view();
$connection = db();
if (!assistance_ready($connection) || !assistance_payouts_ready($connection)) { flash('assistance_error', 'Payouts need the Relief & Assistance database update first.'); redirect('assistance.php'); }

// One payout: its details, progress (claimed, waiting, not claimed), every recipient's record, the Distribution Sheet,
// proof files and Close Payout. Closing voids the records not claimed yet with the reason (kept on record); a closed
// payout cannot be opened again — anyone who still claims later gets a new record.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$payout = $id ? assistance_payout_find($connection, $id) : null;
if ($payout === null || !assistance_payout_visible($payout)) { http_response_code(404); exit('Payout not found.'); }
$can_manage = assistance_can_manage();
$can_release = assistance_can_release();
$progress = assistance_payout_progress($connection, [(int) $payout['id']])[(int) $payout['id']] ?? ['records' => 0, 'given' => 0, 'waiting' => 0, 'void' => 0, 'cash_given' => 0, 'cash_planned' => 0];
$recipients = (int) $progress['records'] - (int) $progress['void'];

// Recipients (50 a page): every record of the payout, Void ones included.
$per_page = 50;
$filter = in_array((string) ($_GET['status'] ?? ''), ['scheduled', 'given', 'void'], true) ? (string) $_GET['status'] : '';
$where = 'a.payout_id = :payout' . ($filter !== '' ? ' AND a.status = :status' : '') . assistance_hidden_sql('a');
$params = ['payout' => (int) $payout['id']] + ($filter !== '' ? ['status' => $filter] : []);
$count = $connection->prepare('SELECT COUNT(*) FROM assistance_distributions a WHERE ' . $where);
$count->execute($params);
$total = (int) $count->fetchColumn();
$total_pages = max(1, (int) ceil($total / $per_page));
$page = min($total_pages, max(1, (int) ($_GET['page'] ?? 1)));
$statement = $connection->prepare(assistance_select() . ' WHERE ' . $where . ' ORDER BY COALESCE(r.purok, h.purok), COALESCE(r.last_name, hr.last_name, h.household_no), COALESCE(r.first_name, hr.first_name), a.id LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $statement->bindValue($key, $value);
$statement->bindValue('limit', $per_page, PDO::PARAM_INT);
$statement->bindValue('offset', ($page - 1) * $per_page, PDO::PARAM_INT);
$statement->execute();
$rows = $statement->fetchAll();
$lines = [];
if ($rows !== []) {
    $ids = implode(',', array_map(static fn (array $r): int => (int) $r['id'], $rows));
    foreach ($connection->query("SELECT x.distribution_id, x.quantity, x.unit, i.name FROM assistance_items x INNER JOIN inventory_items i ON i.id = x.item_id WHERE x.distribution_id IN ($ids) ORDER BY i.name")->fetchAll() as $line) $lines[(int) $line['distribution_id']][] = $line;
}
$self = 'assistance_payout.php?id=' . $payout['id'];
$page_url = static fn (array $changes): string => $self . (($q = http_build_query(array_filter(array_merge(['status' => $filter, 'page' => ''], $changes), static fn ($v): bool => $v !== '' && $v !== 1))) !== '' ? '&' . $q : '');
$attachments = assistance_attachments($connection, 'payout', (int) $payout['id']);
$attach_parent = 'payout'; $attach_id = (int) $payout['id']; $attach_return = $self; $attach_can_upload = $can_release; $attach_can_remove = $can_manage;
$open = $payout['status'] === 'open';
$muted = static fn (string $text = 'None'): string => '<span class="activity-detail-muted">' . e($text) . '</span>';
$page_title = 'Payout ' . $payout['payout_no']; $active_page = 'assistance';
$page_styles = ['assets/css/disaster.css', 'assets/css/assistance.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<?php if ($success = flash('assistance_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($failure = flash('assistance_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
<article class="dashboard-panel resident-detail">
    <div class="page-heading">
        <div>
            <a class="announcement-back" href="assistance_payouts.php"><span aria-hidden="true">&larr;</span> Back to Payouts</a>
            <span class="eyebrow"><?= e($payout['payout_no']) ?></span>
            <h1><?= e($payout['title']) ?></h1>
            <p><?= assistance_payout_status_badge($payout['status']) ?> <span class="resident-detail-meta"><?= e(assistance_payout_group_label($payout)) ?> · <?= e($payout['purok'] !== null ? residents_purok_label((string) $payout['purok']) : 'All Puroks') ?> · Scheduled <?= e(disaster_format_date($payout['scheduled_on'])) ?></span></p>
        </div>
        <div class="resident-detail-actions ast-view-actions">
            <a class="btn btn-outline-primary" href="assistance_sheet.php?payout=<?= e((string) $payout['id']) ?>" target="_blank" rel="noopener">Print Distribution Sheet</a>
            <?php if ($can_release && $open && (int) $progress['waiting'] > 0): ?><a class="btn btn-primary" href="assistance_claims.php?payout=<?= e((string) $payout['id']) ?>">Open Claim List</a><?php endif; ?>
        </div>
    </div>
    <?php if (!$open): ?><p class="dashboard-status warning" role="status">Closed on <?= e(disaster_format_datetime($payout['closed_at'])) ?><?= $payout['closed_by_name'] ? ' by ' . e($payout['closed_by_name']) : '' ?>: <?= e((string) $payout['close_reason']) ?>. Records not claimed were voided and are kept on record.</p><?php endif; ?>
    <div class="ast-summary" role="list" aria-label="Payout progress">
        <div class="ast-summary-card" role="listitem"><span class="ast-summary-value"><?= e(number_format($recipients)) ?></span><span class="ast-summary-label">Recipients</span></div>
        <div class="ast-summary-card" role="listitem"><span class="ast-summary-value"><?= e(number_format((int) $progress['given'])) ?></span><span class="ast-summary-label">Claimed (Given)</span></div>
        <div class="ast-summary-card" role="listitem"><span class="ast-summary-value"><?= e(number_format((int) $progress['waiting'])) ?></span><span class="ast-summary-label">Waiting to Claim</span></div>
        <div class="ast-summary-card" role="listitem"><span class="ast-summary-value"><?= $payout['assistance_form'] === 'cash' ? e(assistance_peso($progress['cash_given'])) : e(number_format((int) $progress['void'])) ?></span><span class="ast-summary-label"><?= $payout['assistance_form'] === 'cash' ? 'Cash Released of ' . e(assistance_peso($progress['cash_planned'])) : 'Not Claimed / Void' ?></span></div>
    </div>
    <p><?= assistance_payout_meter((int) $progress['given'], $recipients) ?></p>
    <div class="resident-detail-grid">
        <section class="resident-detail-section">
            <h2>Payout</h2>
            <dl class="activity-detail-list">
                <div><dt>Payout No.</dt><dd><?= e($payout['payout_no']) ?></dd></div>
                <div><dt>Recipients</dt><dd><?= e(assistance_payout_group_label($payout)) ?> · <?= e($payout['purok'] !== null ? residents_purok_label((string) $payout['purok']) : 'All Puroks') ?></dd></div>
                <div><dt>Category</dt><dd><?= e(assistance_category_label($payout['assistance_type'])) ?></dd></div>
                <div><dt>Each receives</dt><dd><?= $payout['assistance_form'] === 'cash' ? e(assistance_peso($payout['cash_amount'])) . ' cash' : 'Inventory items (see each record)' ?></dd></div>
                <div><dt>Source</dt><dd><?= e(assistance_sources()[$payout['source']] ?? $payout['source']) ?></dd></div>
                <div><dt>Related incident</dt><dd><?= $payout['incident_id'] !== null ? e($payout['incident_reference'] . ' — ' . $payout['incident_title']) : $muted('None (not disaster relief)') ?></dd></div>
                <div><dt>Scheduled date</dt><dd><?= e(disaster_format_date($payout['scheduled_on'])) ?></dd></div>
                <div><dt>Scheduled by</dt><dd><?= $payout['created_by_name'] ? e($payout['created_by_name']) : $muted('Unknown') ?> · <?= e(disaster_format_datetime($payout['created_at'])) ?></dd></div>
            </dl>
        </section>
        <?php require __DIR__ . '/layout/assistance_attachments.php'; ?>
        <?php if ($can_manage && $open): ?>
            <section class="resident-detail-section">
                <h2>Close Payout</h2>
                <p class="drr-hint">When the payout period is over. <?= (int) $progress['waiting'] > 0 ? e(number_format((int) $progress['waiting'])) . ' record' . ((int) $progress['waiting'] === 1 ? '' : 's') . ' not claimed yet will become Void with this reason (kept on record; nothing is deducted from stock).' : 'Everyone has claimed it.' ?></p>
                <form method="post" action="assistance_action.php" class="ast-action-form">
                    <?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $payout['id']) ?>"><input type="hidden" name="action" value="close_payout"><input type="hidden" name="return" value="<?= e($self) ?>">
                    <label class="form-label" for="close-reason">Reason <span class="resident-required" aria-hidden="true">*</span></label>
                    <input class="form-control" id="close-reason" name="reason" minlength="5" maxlength="200" required placeholder="e.g. Payout period ended on Dec 23, 2026">
                    <button class="btn btn-outline-danger drr-cancel-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Close <?= e($payout['payout_no']) ?>?" data-dialog-message="<?= (int) $progress['waiting'] > 0 ? e(number_format((int) $progress['waiting'])) . ' record(s) not claimed yet will become Void. ' : '' ?>A closed payout cannot be opened again." data-dialog-confirm="Close Payout" data-dialog-dismiss="Cancel" data-dialog-danger="true">Close Payout</button>
                </form>
            </section>
        <?php endif; ?>
    </div>

    <section class="ast-payout-records">
        <h2 class="drr-section-title">Recipients <span class="drr-count"><?= e(number_format($total)) ?></span></h2>
        <nav class="announcement-tabs page-tabs" aria-label="Filter recipients">
            <?php foreach (['' => 'All', 'scheduled' => 'Waiting', 'given' => 'Claimed', 'void' => 'Not claimed / Void'] as $value => $label): ?>
                <a class="announcement-tab<?= $filter === $value ? ' active' : '' ?>" href="<?= e($page_url(['status' => $value, 'page' => ''])) ?>"<?= $filter === $value ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($rows === []): ?>
            <div class="dashboard-empty-state">No records here.</div>
        <?php else: ?>
            <div class="resident-table-wrap ast-table-wrap">
                <table class="resident-table drr-table ast-table">
                    <thead><tr><th scope="col">Reference No.</th><th scope="col">Beneficiary</th><th scope="col">Amount / Quantity</th><th scope="col">Received By</th><th scope="col">Released By</th><th scope="col">Status</th><th scope="col" class="drr-actions-head">Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td class="resident-name drr-nowrap"><?= e($row['reference_no']) ?></td>
                            <td class="ast-beneficiary"><?= e(assistance_beneficiary_label($row)) ?><span class="drr-sub drr-muted"><?= e(assistance_beneficiary_purok($row)) ?></span></td>
                            <td><?= e(assistance_given_text(['cash_amount' => $row['cash_amount']], $lines[(int) $row['id']] ?? [])) ?></td>
                            <td><?= $row['received_by'] !== '' ? e($row['received_by']) . ($row['status'] === 'given' ? '<span class="drr-sub drr-muted">' . e(disaster_format_date($row['given_on'])) . '</span>' : '') : $muted('—') ?></td>
                            <td><?= $row['given_by_name'] ? e($row['given_by_name']) : $muted('—') ?></td>
                            <td><?= assistance_status_badge($row['status']) ?></td>
                            <td><div class="management-actions drr-actions ast-actions"><a class="btn btn-sm btn-outline-primary" href="assistance_view.php?id=<?= e((string) $row['id']) ?>">View</a></div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <ul class="resident-cards">
                <?php foreach ($rows as $row): ?>
                    <li class="resident-card">
                        <div class="resident-card-top"><strong><?= e($row['reference_no']) ?> · <?= e(assistance_beneficiary_label($row)) ?></strong><?= assistance_status_badge($row['status']) ?></div>
                        <p><?= e(assistance_beneficiary_purok($row)) ?> · <?= e(assistance_given_text(['cash_amount' => $row['cash_amount']], $lines[(int) $row['id']] ?? [])) ?><?= $row['received_by'] !== '' ? ' · Received by ' . e($row['received_by']) : '' ?></p>
                        <div class="management-actions drr-actions ast-actions"><a class="btn btn-sm btn-outline-primary" href="assistance_view.php?id=<?= e((string) $row['id']) ?>">View</a></div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($total_pages > 1): ?>
                <nav class="activity-pagination" aria-label="Recipients pagination">
                    <?php if ($page > 1): ?><a class="activity-page-btn" href="<?= e($page_url(['page' => $page - 1])) ?>">&larr; Previous</a><?php else: ?><span class="activity-page-btn is-disabled" aria-disabled="true">&larr; Previous</span><?php endif; ?>
                    <span class="activity-page-info">Page <?= e((string) $page) ?> of <?= e((string) $total_pages) ?></span>
                    <?php if ($page < $total_pages): ?><a class="activity-page-btn" href="<?= e($page_url(['page' => $page + 1])) ?>">Next &rarr;</a><?php else: ?><span class="activity-page-btn is-disabled" aria-disabled="true">Next &rarr;</span><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</article>
<?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
