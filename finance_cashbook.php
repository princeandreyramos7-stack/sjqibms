<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
require_once __DIR__ . '/includes/live_search.php';
finance_require('view');
$connection = db();
$ready = finance_ready($connection);

// Cashbook: posted collections and released disbursements in date order with a running balance. The balance carried
// forward is everything posted and released before the period. Pending, approved, rejected and cancelled records are
// never included. Default period: the current month. With a category, only that category's entries are listed with its
// cash in, cash out and net, and the running Balance column is hidden (it would not add up row by row).
$from = finance_valid_date((string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : date('Y-m-01');
$to = finance_valid_date((string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : date('Y-m-t');
if ($from > $to) [$from, $to] = [$to, $from];
$category_id = filter_var($_GET['category'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$category = $ready && $category_id !== null ? finance_category($connection, $category_id) : null;
if ($category === null) $category_id = null;
// Account (after the Cash in Bank migration): both accounts together (default), Cash on Hand, or Cash in Bank. A single
// account's book also lists its Deposits and Withdrawals as money in or out.
$bank = $ready && finance_bank_ready($connection);
$account = $bank && array_key_exists((string) ($_GET['account'] ?? ''), finance_accounts()) ? (string) $_GET['account'] : null;
$book = $ready ? finance_cashbook($connection, $from, $to, $category_id, $account) : null;
$print_query = http_build_query(array_filter(['from' => $from, 'to' => $to, 'category' => $category_id, 'account' => $account]));

$closed_through = $ready ? finance_closed_through($connection) : null;
$render_results = static function () use ($book, $from, $to, $category, $print_query, $closed_through, $account): void {
    if ($book === null) return;
    $by_category = $book['by_category'];
    $columns = $by_category ? 5 : 6; ?>
    <div class="fin-cashbook-meta">
        <p class="activity-history-meta"><?= e(finance_format_date($from)) ?> to <?= e(finance_format_date($to)) ?><?= $account !== null ? ' · ' . e(finance_accounts()[$account]) : '' ?><?= $category !== null ? ' · ' . e($category['name']) : '' ?> · <?= e((string) count($book['rows'])) ?> entr<?= count($book['rows']) === 1 ? 'y' : 'ies' ?><?php if ($closed_through !== null && $from <= $closed_through): ?> · <?= $to <= $closed_through ? 'Closed period' : 'Closed up to ' . e(finance_format_date($closed_through)) ?><?php endif; ?></p>
        <a class="btn btn-outline-secondary btn-sm" href="finance_cashbook_print.php?<?= e($print_query) ?>" target="_blank" rel="noopener">Print</a>
    </div>
    <?php if ($by_category): ?><p class="fin-hint">Showing <?= e($category['name']) ?> only, so the running fund balance is hidden. Clear the category to see the Balance column again.</p><?php endif; ?>
    <div class="resident-table-wrap">
        <table class="resident-table fin-table fin-cashbook">
            <thead><tr><th scope="col">Date</th><th scope="col">OR / DV no.</th><th scope="col">Particulars</th><th scope="col" class="fin-num"><?= $account !== null ? 'Money in' : 'Collections' ?></th><th scope="col" class="fin-num"><?= $account !== null ? 'Money out' : 'Disbursements' ?></th><?php if (!$by_category): ?><th scope="col" class="fin-num">Balance</th><?php endif; ?></tr></thead>
            <tbody>
                <?php if (!$by_category): ?><tr class="fin-carried"><td colspan="5">Balance carried forward (before <?= e(finance_format_date($from)) ?>)</td><td class="fin-num"><?= e(finance_peso($book['opening'])) ?></td></tr><?php endif; ?>
                <?php foreach ($book['rows'] as $row): ?>
                    <tr>
                        <td class="fin-nowrap"><?= e(finance_format_date($row['book_date'])) ?></td>
                        <td class="resident-name fin-nowrap"><a class="activity-detail-link" href="<?= e($row['url']) ?>"><?= e($row['reference_no']) ?></a></td>
                        <td><?= e($row['description']) ?><span class="fin-sub"><?= e($row['category_name']) ?> · <?= e($row['payor_or_payee']) ?><?= $account === null && isset($row['fund_account']) && $row['fund_account'] === 'bank' ? ' · Cash in Bank' : '' ?></span></td>
                        <td class="fin-num"><?= $row['flow'] === 'in' ? e(finance_peso($row['amount'])) : '' ?></td>
                        <td class="fin-num"><?= $row['flow'] === 'out' ? e(finance_peso($row['amount'])) : '' ?></td>
                        <?php if (!$by_category): ?><td class="fin-num<?= finance_cents($row['balance']) < 0 ? ' fin-over' : '' ?>"><?= e(finance_peso($row['balance'])) ?></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if ($book['rows'] === []): ?><tr><td colspan="<?= $columns ?>" class="fin-empty-row">No posted collections or released disbursements in this period.</td></tr><?php endif; ?>
            </tbody>
            <?php if ($by_category): ?>
                <tbody class="fin-total-row">
                    <tr><td colspan="3">Totals for <?= e($category['name']) ?></td><td class="fin-num"><?= e(finance_peso($book['total_in'])) ?></td><td class="fin-num"><?= e(finance_peso($book['total_out'])) ?></td></tr>
                    <tr><td colspan="3">Net (cash in less cash out)</td><td class="fin-num" colspan="2"><?= e(finance_peso($book['net'])) ?></td></tr>
                </tbody>
            <?php else: ?>
                <tbody class="fin-total-row"><tr><td colspan="3">Totals for the period</td><td class="fin-num"><?= e(finance_peso($book['total_in'])) ?></td><td class="fin-num"><?= e(finance_peso($book['total_out'])) ?></td><td class="fin-num"><?= e(finance_peso($book['closing'])) ?></td></tr>
                    <?php if ($book['closing_cash'] !== null): ?><tr><td colspan="5">Ending balance: Cash on Hand <?= e(finance_peso($book['closing_cash'])) ?> · Cash in Bank <?= e(finance_peso($book['closing_bank'])) ?></td><td class="fin-num"><?= e(finance_peso($book['closing'])) ?></td></tr><?php endif; ?>
                </tbody>
            <?php endif; ?>
        </table>
    </div>
    <ul class="resident-cards">
        <?php if (!$by_category): ?><li class="resident-card"><div class="resident-card-top"><strong>Balance carried forward</strong><span><?= e(finance_peso($book['opening'])) ?></span></div></li><?php endif; ?>
        <?php foreach ($book['rows'] as $row): ?>
            <li class="resident-card"><div class="resident-card-top"><strong><a class="activity-detail-link" href="<?= e($row['url']) ?>"><?= e($row['reference_no']) ?></a> · <?= $row['flow'] === 'in' ? '+' : ($row['flow'] === 'out' ? '−' : '') ?><?= e(finance_peso($row['amount'])) ?></strong><?php if (!$by_category): ?><span><?= e(finance_peso($row['balance'])) ?></span><?php endif; ?></div><p><?= e(finance_format_date($row['book_date'])) ?> · <?= e($row['description']) ?></p></li>
        <?php endforeach; ?>
        <?php if ($by_category): ?>
            <li class="resident-card"><div class="resident-card-top"><strong>Cash in · Cash out</strong><span><?= e(finance_peso($book['total_in'])) ?> · <?= e(finance_peso($book['total_out'])) ?></span></div></li>
            <li class="resident-card"><div class="resident-card-top"><strong>Net</strong><span><?= e(finance_peso($book['net'])) ?></span></div></li>
        <?php else: ?>
            <li class="resident-card"><div class="resident-card-top"><strong>Ending balance</strong><span><?= e(finance_peso($book['closing'])) ?></span></div><?php if ($book['closing_cash'] !== null): ?><p>Cash on Hand <?= e(finance_peso($book['closing_cash'])) ?> · Cash in Bank <?= e(finance_peso($book['closing_bank'])) ?></p><?php endif; ?></li>
        <?php endif; ?>
    </ul>
<?php };
if ($ready && live_search_is_request()) live_search_respond($render_results);

$categories = $ready ? finance_categories($connection, null, null, true) : [];
$page_title = 'Cashbook'; $active_page = 'finance';
$page_styles = ['assets/css/finance.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading">
        <div><h1>Financial Management</h1><p>Posted collections and released disbursements in date order, with the running fund balance.</p></div>
        <?php if ($bank && finance_can('create')): ?><div class="resident-detail-actions"><a class="btn btn-primary announcements-new-btn" href="finance_transfer.php?kind=deposit">Record Deposit</a><a class="btn btn-primary announcements-new-btn" href="finance_transfer.php?kind=withdrawal">Record Withdrawal</a></div><?php endif; ?>
    </div>
    <?= finance_nav('cashbook') ?>
    <?php if ($success = flash('finance_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('finance_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">Financial Management needs its database tables first. No records have been changed.</div>
    <?php else: ?>
        <section class="dashboard-panel resident-list-panel">
            <form class="resident-filters fin-filters" method="get" action="finance_cashbook.php" data-live-search data-live-target="#fin-cashbook-results" data-live-range="#cash-from,#cash-to">
                <div class="resident-filter-group"><label class="activity-filter-label" for="cash-from">From</label><input class="activity-filter-input" type="date" id="cash-from" name="from" value="<?= e($from) ?>"></div>
                <div class="resident-filter-group"><label class="activity-filter-label" for="cash-to">To</label><input class="activity-filter-input" type="date" id="cash-to" name="to" value="<?= e($to) ?>"></div>
                <?php if ($bank): ?><div class="resident-filter-group"><label class="activity-filter-label" for="cash-account">Account</label><select class="activity-filter-input" id="cash-account" name="account"><option value="">Both accounts</option><?php foreach (finance_accounts() as $account_value => $account_label): ?><option value="<?= e($account_value) ?>" <?= $account === $account_value ? 'selected' : '' ?>><?= e($account_label) ?></option><?php endforeach; ?></select></div><?php endif; ?>
                <div class="resident-filter-group"><label class="activity-filter-label" for="cash-category">Category</label><select class="activity-filter-input" id="cash-category" name="category"><option value="">All categories</option><?php foreach (['income' => 'Collections', 'expense' => 'Disbursements'] as $kind => $kind_label): ?><optgroup label="<?= e($kind_label) ?>"><?php foreach ($categories as $option): if ($option['type'] !== $kind) continue; ?><option value="<?= e((string) $option['id']) ?>" <?= $category_id === (int) $option['id'] ? 'selected' : '' ?>><?= e($option['name']) ?><?= (int) $option['is_active'] === 1 ? '' : ' (no longer used)' ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></div>
                <div class="activity-filter-actions"><button class="btn btn-primary btn-sm" type="submit" data-live-submit>Apply</button><a class="btn btn-outline-secondary btn-sm" href="finance_cashbook.php" data-live-reset>This Month</a></div>
            </form>
            <div id="fin-cashbook-results" class="live-search-results"><?php $render_results(); ?></div>
        </section>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
