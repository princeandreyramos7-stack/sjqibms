<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/assistance.php';
assistance_require_view();
$connection = db();
if (!assistance_ready($connection)) { flash('assistance_error', 'Relief & Assistance needs its database update first.'); redirect('assistance.php'); }

// Payouts: the Scheduled records made at once for All residents, All households, PWD, Solo Parent or Senior Citizens,
// kept together with their progress (how many claimed it, are still waiting, or did not claim it). Open a payout for its
// Claim List, Distribution Sheet, proof files and Close Payout. Filters: search (payout no. or purpose) and status.
// The Treasurer does not see payouts for Medical or Medicine Assistance.
$ready = assistance_payouts_ready($connection);
$per_page = 15;
$state = [
    'q' => mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100),
    'status' => array_key_exists((string) ($_GET['status'] ?? ''), assistance_payout_statuses()) ? (string) $_GET['status'] : '',
    'page' => max(1, (int) ($_GET['page'] ?? 1)),
];
$rows = [];
$progress = [];
$total = 0;
$page = 1;
$total_pages = 1;
if ($ready) {
    $where = ['1 = 1'];
    $params = [];
    if ($state['q'] !== '') { $like = '%' . addcslashes($state['q'], '%_\\') . '%'; $where[] = '(p.payout_no LIKE :q1 OR p.title LIKE :q2)'; $params += ['q1' => $like, 'q2' => $like]; }
    if ($state['status'] !== '') { $where[] = 'p.status = :status'; $params['status'] = $state['status']; }
    $sql_where = implode(' AND ', $where) . assistance_payout_hidden_sql('p');
    $count = $connection->prepare("SELECT COUNT(*) FROM assistance_payouts p WHERE $sql_where");
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $total_pages = max(1, (int) ceil($total / $per_page));
    $page = min($total_pages, $state['page']);
    $statement = $connection->prepare(assistance_payout_select() . " WHERE $sql_where ORDER BY p.status = 'open' DESC, p.scheduled_on DESC, p.id DESC LIMIT :limit OFFSET :offset");
    foreach ($params as $key => $value) $statement->bindValue($key, $value);
    $statement->bindValue('limit', $per_page, PDO::PARAM_INT);
    $statement->bindValue('offset', ($page - 1) * $per_page, PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll();
    $progress = assistance_payout_progress($connection, array_column($rows, 'id'));
}
$url = static fn (array $changes = []): string => 'assistance_payouts.php' . (($q = http_build_query(array_filter(array_merge($state, ['page' => ''], $changes), static fn ($v): bool => $v !== '' && $v !== 1))) !== '' ? '?' . $q : '');
$filtered = $state['q'] !== '' || $state['status'] !== '';
$page_title = 'Payouts'; $active_page = 'assistance';
$page_styles = ['assets/css/disaster.css', 'assets/css/assistance.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading">
        <div><a class="announcement-back" href="assistance.php"><span aria-hidden="true">&larr;</span> Back to Relief &amp; Assistance</a><h1>Payouts</h1><p>Assistance scheduled for a whole group at once. See how many have claimed it, print the Distribution Sheet, upload proof and close the payout.</p></div>
    </div>
    <?php if ($success = flash('assistance_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('assistance_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">Payouts need the Relief &amp; Assistance database update (20261210_relief_assistance_payouts.sql). No records have been changed.</div>
    <?php else: ?>
    <section class="dashboard-panel resident-list-panel">
        <form class="resident-filters drr-filters" method="get" action="assistance_payouts.php">
            <div class="resident-filter-group resident-filter-search"><label class="activity-filter-label" for="payout-search">Search</label><input class="activity-filter-input" type="search" id="payout-search" name="q" value="<?= e($state['q']) ?>" maxlength="100" placeholder="Payout no. or purpose" autocomplete="off"></div>
            <div class="resident-filter-group"><label class="activity-filter-label" for="payout-status">Status</label><select class="activity-filter-select" id="payout-status" name="status"><option value="">All</option><?php foreach (assistance_payout_statuses() as $value => $label): ?><option value="<?= e($value) ?>" <?= $state['status'] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
            <div class="activity-filter-actions"><button class="btn btn-primary btn-sm" type="submit">Apply</button><a class="btn btn-outline-secondary btn-sm" href="assistance_payouts.php">Reset</a></div>
        </form>
        <p class="activity-history-meta"><?= e(number_format($total)) ?> payout<?= $total === 1 ? '' : 's' ?><?= $filtered ? ' matching the filters' : '' ?>.</p>
        <?php if ($rows === []): ?>
            <div class="dashboard-empty-state"><?= $filtered ? 'No matching payouts.' : 'No payouts yet. Choose All residents, All households, PWD, Solo Parent or Senior Citizens on Give Assistance to schedule one.' ?></div>
        <?php else: ?>
            <div class="resident-table-wrap ast-table-wrap">
                <table class="resident-table drr-table ast-table">
                    <thead><tr><th scope="col">Payout No.</th><th scope="col">Purpose</th><th scope="col">Assistance</th><th scope="col">Scheduled</th><th scope="col">Claimed</th><th scope="col">Status</th><th scope="col" class="drr-actions-head">Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): $p = $progress[(int) $row['id']] ?? ['records' => 0, 'given' => 0, 'waiting' => 0, 'void' => 0, 'cash_given' => 0, 'cash_planned' => 0]; $live = (int) $p['records'] - (int) $p['void']; ?>
                        <tr>
                            <td class="resident-name drr-nowrap"><?= e($row['payout_no']) ?></td>
                            <td><?= e(mb_strimwidth($row['title'], 0, 80, '…')) ?><span class="drr-sub drr-muted"><?= e(assistance_payout_group_label($row)) ?> · <?= e($row['purok'] !== null ? residents_purok_label((string) $row['purok']) : 'All Puroks') ?><?= $row['incident_reference'] ? ' · ' . e($row['incident_reference']) : '' ?></span></td>
                            <td><?= e(assistance_category_label($row['assistance_type'])) ?><span class="drr-sub drr-muted"><?= $row['assistance_form'] === 'cash' ? e(assistance_peso($row['cash_amount'])) . ' each' : 'Inventory items' ?></span></td>
                            <td class="drr-nowrap"><?= e(disaster_format_date($row['scheduled_on'])) ?></td>
                            <td><?= assistance_payout_meter((int) $p['given'], $live) ?><span class="drr-sub drr-muted"><?= e(number_format((int) $p['waiting'])) ?> waiting<?= (int) $p['void'] > 0 ? ' · ' . e(number_format((int) $p['void'])) . ' not claimed / void' : '' ?></span></td>
                            <td><?= assistance_payout_status_badge($row['status']) ?></td>
                            <td><div class="management-actions drr-actions ast-actions"><a class="btn btn-sm btn-outline-primary" href="assistance_payout.php?id=<?= e((string) $row['id']) ?>">View</a></div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <ul class="resident-cards">
                <?php foreach ($rows as $row): $p = $progress[(int) $row['id']] ?? ['records' => 0, 'given' => 0, 'waiting' => 0, 'void' => 0]; $live = (int) $p['records'] - (int) $p['void']; ?>
                    <li class="resident-card">
                        <div class="resident-card-top"><strong><?= e($row['payout_no']) ?> · <?= e(mb_strimwidth($row['title'], 0, 60, '…')) ?></strong><?= assistance_payout_status_badge($row['status']) ?></div>
                        <p><?= e(assistance_payout_group_label($row)) ?> · <?= e($row['purok'] !== null ? residents_purok_label((string) $row['purok']) : 'All Puroks') ?> · <?= e(disaster_format_date($row['scheduled_on'])) ?></p>
                        <?= assistance_payout_meter((int) $p['given'], $live) ?>
                        <div class="management-actions drr-actions ast-actions"><a class="btn btn-sm btn-outline-primary" href="assistance_payout.php?id=<?= e((string) $row['id']) ?>">View</a></div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($total_pages > 1): ?>
                <nav class="activity-pagination" aria-label="Payouts pagination">
                    <?php if ($page > 1): ?><a class="activity-page-btn" href="<?= e($url(['page' => $page - 1])) ?>">&larr; Previous</a><?php else: ?><span class="activity-page-btn is-disabled" aria-disabled="true">&larr; Previous</span><?php endif; ?>
                    <span class="activity-page-info">Page <?= e((string) $page) ?> of <?= e((string) $total_pages) ?></span>
                    <?php if ($page < $total_pages): ?><a class="activity-page-btn" href="<?= e($url(['page' => $page + 1])) ?>">Next &rarr;</a><?php else: ?><span class="activity-page-btn is-disabled" aria-disabled="true">Next &rarr;</span><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
