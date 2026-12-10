<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
finance_require('view');
$connection = db();
if (!finance_ready($connection)) { flash('finance_error', 'Financial Management needs its database tables first.'); redirect('finance.php'); }

// Printable Cashbook (A4): the same entries and filters as finance_cashbook.php (date range, optional category), with
// the barangay header and signature lines. Without a category it shows the balance carried forward and the running
// balance; with a category, that category's cash in, cash out and net. Opens the print dialog on load.
$from = finance_valid_date((string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : date('Y-m-01');
$to = finance_valid_date((string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : date('Y-m-t');
if ($from > $to) [$from, $to] = [$to, $from];
$category_id = filter_var($_GET['category'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$category = $category_id !== null ? finance_category($connection, $category_id) : null;
if ($category === null) $category_id = null;
// Account (Cash in Bank migration): both accounts (default), Cash on Hand or Cash in Bank, as on the Cashbook page.
$account = finance_bank_ready($connection) && array_key_exists((string) ($_GET['account'] ?? ''), finance_accounts()) ? (string) $_GET['account'] : null;
$book = finance_cashbook($connection, $from, $to, $category_id, $account);
$by_category = $book['by_category'];
$settings = finance_report_settings();
finance_audit($connection, 0, 'finance_report_generated', ['name' => 'Cashbook ' . $from . ' to ' . $to . ($account !== null ? ' (' . finance_accounts()[$account] . ')' : '') . ($category !== null ? ' (' . $category['name'] . ')' : '')]);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Cashbook <?= e(finance_format_date($from)) ?> to <?= e(finance_format_date($to)) ?> | SJQIBMS</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;700&display=swap" rel="stylesheet">
    <link href="assets/css/finance_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/finance_print.css')) ?>" rel="stylesheet">
</head>
<body class="fnp-page">
<div class="fnp-toolbar">
    <div class="fnp-actions">
        <a href="finance_cashbook.php?<?= e(http_build_query(array_filter(['from' => $from, 'to' => $to, 'category' => $category_id]))) ?>">&larr; Cashbook</a>
        <button class="is-primary" type="button" data-print>Print / Save as PDF</button>
    </div>
</div>
<main class="fnp-stage">
    <article class="fnp-sheet">
        <?php require __DIR__ . '/layout/finance_print_header.php'; ?>
        <h1 class="fnp-title"><?= e($settings['cashbook_title']) ?></h1>
        <p class="fnp-meta"><?= e(finance_format_date($from)) ?> – <?= e(finance_format_date($to)) ?><?= $account !== null ? ' · ' . e(finance_accounts()[$account]) : '' ?><?= $category !== null ? ' · Category: ' . e($category['name']) : '' ?> · Prepared <?= e(date('F j, Y g:i A')) ?><?php $closed_through = finance_closed_through($connection); if ($closed_through !== null && $from <= $closed_through): ?> · <?= $to <= $closed_through ? 'Closed period' : 'Closed up to ' . e(finance_format_date($closed_through)) ?><?php endif; ?></p>
        <table class="fnp-table">
            <thead><tr><th>Date</th><th>OR / DV no.</th><th>Particulars</th><th class="fnp-num"><?= $account !== null ? 'Money in' : 'Collections' ?></th><th class="fnp-num"><?= $account !== null ? 'Money out' : 'Disbursements' ?></th><?php if (!$by_category): ?><th class="fnp-num">Balance</th><?php endif; ?></tr></thead>
            <tbody>
                <?php if (!$by_category): ?><tr class="fnp-balance"><td colspan="5">Balance carried forward (before <?= e(finance_format_date($from)) ?>)</td><td class="fnp-num"><?= e(finance_peso($book['opening'])) ?></td></tr><?php endif; ?>
                <?php foreach ($book['rows'] as $row): ?>
                    <tr>
                        <td class="nowrap"><?= e(finance_format_date($row['book_date'])) ?></td>
                        <td class="nowrap"><?= e($row['reference_no']) ?></td>
                        <td><?= e($row['description']) ?><span class="fnp-sub"><?= e($row['category_name']) ?> · <?= e($row['payor_or_payee']) ?></span></td>
                        <td class="fnp-num"><?= $row['flow'] === 'in' ? e(finance_peso($row['amount'])) : '' ?></td>
                        <td class="fnp-num"><?= $row['flow'] === 'out' ? e(finance_peso($row['amount'])) : '' ?></td>
                        <?php if (!$by_category): ?><td class="fnp-num"><?= e(finance_peso($row['balance'])) ?></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if ($book['rows'] === []): ?><tr><td colspan="<?= $by_category ? 5 : 6 ?>" class="fnp-none">No posted collections or released disbursements in this period.</td></tr><?php endif; ?>
            </tbody>
            <tbody>
                <?php if ($by_category): ?>
                    <tr class="fnp-total"><td colspan="3">Totals</td><td class="fnp-num"><?= e(finance_peso($book['total_in'])) ?></td><td class="fnp-num"><?= e(finance_peso($book['total_out'])) ?></td></tr>
                    <tr class="fnp-balance"><td colspan="3">Net (cash in less cash out)</td><td class="fnp-num" colspan="2"><?= e(finance_peso($book['net'])) ?></td></tr>
                <?php else: ?>
                    <tr class="fnp-total"><td colspan="3">Totals for the period</td><td class="fnp-num"><?= e(finance_peso($book['total_in'])) ?></td><td class="fnp-num"><?= e(finance_peso($book['total_out'])) ?></td><td class="fnp-num"><?= e(finance_peso($book['closing'])) ?></td></tr>
                    <?php if ($book['closing_cash'] !== null): ?><tr class="fnp-balance"><td colspan="5">Ending balance: Cash on Hand <?= e(finance_peso($book['closing_cash'])) ?> · Cash in Bank <?= e(finance_peso($book['closing_bank'])) ?></td><td class="fnp-num"><?= e(finance_peso($book['closing'])) ?></td></tr><?php endif; ?>
                <?php endif; ?>
            </tbody>
        </table>
        <p class="fnp-footnote">Collections are posted official receipts and allotments; disbursements are vouchers released (paid), dated on their release date. Cancelled ORs and pending, approved-but-unreleased, rejected and cancelled disbursements are not included.<?= $book['closing_cash'] !== null || $account !== null ? ' Deposits and withdrawals move money between Cash on Hand and Cash in Bank without changing the total.' : '' ?></p>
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
window.addEventListener('load', () => window.print());
</script>
</body>
</html>
