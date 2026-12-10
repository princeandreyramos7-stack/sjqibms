<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
finance_require('reports');
$connection = db();
if (!finance_ready($connection)) { flash('finance_error', 'Financial Management needs its database tables first.'); redirect('finance.php'); }

// Printable Monthly (?month=YYYY-MM) or Annual (?year=YYYY) Financial Report (A4): barangay header, period, collections
// and disbursements grouped by category with every OR / NTA / DV number, totals, beginning and ending balance, the
// cancelled official receipts (listed, not counted), and signature lines; the annual report adds a month-by-month table.
// Only posted collections and released disbursements count. "Print / Save as PDF" uses the browser's print dialog;
// ?print=1 opens it automatically (Export PDF). For the Barangay Council, COA and the bulletin board.
[$annual, $year, $month_no, $period] = finance_report_period($_GET);
$month = $annual ? date('Y-m') : $period;
$report = $annual ? finance_annual_report($connection, $year) : finance_monthly_report($connection, $year, $month_no);
$settings = finance_report_settings();
$title = $annual ? $settings['annual_title'] : $settings['monthly_title'];
$period_query = $annual ? 'year=' . $year : 'month=' . $period;
$entries_in = [];
foreach ($report['collection_entries'] as $entry) $entries_in[$entry['category_name']][] = $entry;
$entries_out = [];
foreach ($report['disbursement_entries'] as $entry) $entries_out[$entry['category_name']][] = $entry;
finance_audit($connection, 0, 'finance_report_generated', ['name' => ($annual ? 'Annual' : 'Monthly') . ' Financial Report ' . $report['label']]);
$auto_print = ($_GET['print'] ?? '') === '1';
$section = static function (string $title, array $groups, array $entries, string $total, bool $details): void { ?>
    <h2 class="fnp-heading"><?= e($title) ?></h2>
    <?php if ($groups === []): ?><p class="fnp-none">None in this period.</p><?php else: ?>
        <table class="fnp-table">
            <thead><tr><th>Category / particulars</th><th><?= $title === 'Collections' ? 'OR / NTA no.' : 'DV no.' ?></th><th>Date</th><th class="fnp-num">Amount</th></tr></thead>
            <?php foreach ($groups as $group): ?>
                <tbody>
                    <tr class="fnp-group"><th colspan="3"><?= e($group['name']) ?> <span>(<?= e((string) $group['entries']) ?> entr<?= (int) $group['entries'] === 1 ? 'y' : 'ies' ?>)</span></th><th class="fnp-num"><?= e(finance_peso($group['total'])) ?></th></tr>
                    <?php if ($details): foreach ($entries[$group['name']] ?? [] as $entry): ?>
                        <tr class="fnp-detail"><td><?= e($entry['description']) ?> — <?= e($entry['payor_or_payee']) ?></td><td class="nowrap"><?= e($entry['reference_no']) ?></td><td class="nowrap"><?= e(finance_format_date($entry['book_date'])) ?></td><td class="fnp-num"><?= e(finance_peso($entry['amount'])) ?></td></tr>
                    <?php endforeach; endif; ?>
                </tbody>
            <?php endforeach; ?>
            <tbody><tr class="fnp-total"><td colspan="3">Total</td><td class="fnp-num"><?= e(finance_peso($total)) ?></td></tr></tbody>
        </table>
    <?php endif;
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $annual ? 'Annual' : 'Monthly' ?> Financial Report <?= e($report['label']) ?> | SJQIBMS</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;700&display=swap" rel="stylesheet">
    <link href="assets/css/finance_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/finance_print.css')) ?>" rel="stylesheet">
</head>
<body class="fnp-page">
<div class="fnp-toolbar">
    <form class="fnp-filters" method="get" action="finance_report.php">
        <?php if ($annual): ?>
            <label>Year<input type="number" name="year" value="<?= e((string) $year) ?>" min="2000" max="<?= e(date('Y')) ?>"></label>
        <?php else: ?>
            <label>Month<input type="month" name="month" value="<?= e($month) ?>" max="<?= e(date('Y-m')) ?>"></label>
        <?php endif; ?>
        <button type="submit">Show</button>
    </form>
    <div class="fnp-actions">
        <a href="finance_reports.php">&larr; Reports</a>
        <a href="finance_report_export.php?<?= e($period_query) ?>">Export Excel</a>
        <button class="is-primary" type="button" data-print>Print / Save as PDF</button>
    </div>
</div>
<main class="fnp-stage">
    <article class="fnp-sheet">
        <?php require __DIR__ . '/layout/finance_print_header.php'; ?>
        <h1 class="fnp-title"><?= e($title) ?></h1>
        <p class="fnp-meta"><?= $annual ? 'For the' : 'For the month of' ?> <?= e($report['label']) ?> (<?= e(finance_format_date($report['from'])) ?> – <?= e(finance_format_date($report['to'])) ?>) · Prepared <?= e(date('F j, Y g:i A')) ?></p>

        <table class="fnp-table fnp-summary-table">
            <tbody>
                <tr class="fnp-balance"><td>Beginning balance (<?= e(finance_format_date($report['from'])) ?>)</td><td class="fnp-num"><?= e(finance_peso($report['beginning'])) ?></td></tr>
                <tr><td>Add: Total collections</td><td class="fnp-num"><?= e(finance_peso($report['total_collections'])) ?></td></tr>
                <tr><td>Less: Total disbursements</td><td class="fnp-num">(<?= e(finance_peso($report['total_disbursements'])) ?>)</td></tr>
                <tr class="fnp-balance"><td>Ending balance (<?= e(finance_format_date($report['to'])) ?>)</td><td class="fnp-num"><?= e(finance_peso($report['ending'])) ?></td></tr>
                <?php if ($report['ending_split'] !== null): ?><tr><td>&nbsp;&nbsp;Cash on Hand</td><td class="fnp-num"><?= e(finance_peso($report['ending_split']['cash'])) ?></td></tr><tr><td>&nbsp;&nbsp;Cash in Bank</td><td class="fnp-num"><?= e(finance_peso($report['ending_split']['bank'])) ?></td></tr><?php endif; ?>
            </tbody>
        </table>
        <?php if ($report['opening'] === null): ?><p class="fnp-footnote">No beginning balance has been recorded in the system; balances start from ₱0.00.</p><?php else: ?><p class="fnp-footnote">Includes the beginning balance of <?= e(finance_peso($report['opening']['amount'])) ?> as of <?= e(finance_format_date($report['opening']['as_of_date'])) ?>.</p><?php endif; ?>

        <?php if ($annual): ?>
            <h2 class="fnp-heading">Month by Month</h2>
            <table class="fnp-table">
                <thead><tr><th>Month</th><th class="fnp-num">Collections</th><th class="fnp-num">Disbursements</th><th class="fnp-num">Ending balance</th></tr></thead>
                <tbody><?php foreach ($report['months'] as $row): ?><tr><td><?= e($row['label']) ?></td><td class="fnp-num"><?= e(finance_peso($row['collections'])) ?></td><td class="fnp-num"><?= e(finance_peso($row['disbursements'])) ?></td><td class="fnp-num"><?= e(finance_peso($row['ending'])) ?></td></tr><?php endforeach; ?></tbody>
                <tbody><tr class="fnp-total"><td>Total</td><td class="fnp-num"><?= e(finance_peso($report['total_collections'])) ?></td><td class="fnp-num"><?= e(finance_peso($report['total_disbursements'])) ?></td><td class="fnp-num"><?= e(finance_peso($report['ending'])) ?></td></tr></tbody>
            </table>
        <?php endif; ?>
        <?php $section('Collections', $report['collections'], $entries_in, $report['total_collections'], (bool) $settings['show_details']); ?>
        <?php $section('Disbursements', $report['disbursements'], $entries_out, $report['total_disbursements'], (bool) $settings['show_details']); ?>
        <?php if ($report['cancelled_ors'] !== []): ?>
            <h2 class="fnp-heading">Cancelled Official Receipts (not counted)</h2>
            <table class="fnp-table">
                <thead><tr><th>OR no.</th><th>Date</th><th>Payor</th><th>Reason</th><th class="fnp-num">Amount</th></tr></thead>
                <tbody><?php foreach ($report['cancelled_ors'] as $or): ?><tr><td class="nowrap"><?= e($or['reference_no']) ?></td><td class="nowrap"><?= e(finance_format_date($or['transaction_date'])) ?></td><td><?= e($or['payor_or_payee']) ?></td><td><?= e((string) $or['cancel_reason']) ?></td><td class="fnp-num"><?= e(finance_peso($or['amount'])) ?></td></tr><?php endforeach; ?></tbody>
            </table>
        <?php endif; ?>
        <p class="fnp-footnote">Collections are posted official receipts and allotments dated in the <?= $annual ? 'year' : 'month' ?>; disbursements are vouchers released (paid) in the <?= $annual ? 'year' : 'month' ?>. Cancelled, rejected and unreleased records are excluded from the totals.</p>

        <section class="fnp-signatures">
            <?php foreach ($settings['signatories'] as $signatory): ?>
                <div class="fnp-signature">
                    <p class="fnp-signature-label"><?= e((string) ($signatory['label'] ?? '')) ?></p>
                    <div class="fnp-signature-line"></div>
                    <p class="fnp-signature-name"><?= e((string) ($signatory['name'] ?? '')) ?: '&nbsp;' ?></p>
                    <p class="fnp-signature-position"><?= e((string) ($signatory['position'] ?? '')) ?: 'Signature over printed name' ?></p>
                </div>
            <?php endforeach; ?>
        </section>
    </article>
</main>
<script>
document.querySelector('[data-print]').addEventListener('click', () => window.print());
<?php if ($auto_print): ?>window.addEventListener('load', () => window.print());<?php endif; ?>
</script>
</body>
</html>
