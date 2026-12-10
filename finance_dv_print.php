<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
finance_require('view');
$connection = db();
if (!finance_ready($connection)) { flash('finance_error', 'Financial Management needs its database tables first.'); redirect('finance.php'); }

// Printable Disbursement Voucher (A4) of one disbursement: DV number, payee and TIN, particulars, amount, payment
// details and the signature lines (prepared, approved, received). Same barangay header as the other finance printouts
// (templates/finance/report_settings.php). A voucher that is rejected or cancelled is marked "not valid for payment".
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$transaction = $id ? finance_find($connection, $id) : null;
if ($transaction === null || $transaction['type'] !== 'expense') { http_response_code(404); exit('Disbursement voucher not found.'); }
$settings = finance_report_settings();
$void = in_array($transaction['status'], ['rejected', 'cancelled'], true);
$resident = $transaction['resident_id'] ? finance_resident($connection, (int) $transaction['resident_id']) : null;
$blank = '<span class="fnp-none">Not recorded</span>';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($transaction['reference_no']) ?> | SJQIBMS</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;700&display=swap" rel="stylesheet">
    <link href="assets/css/finance_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/finance_print.css')) ?>" rel="stylesheet">
</head>
<body class="fnp-page">
<div class="fnp-toolbar">
    <div class="fnp-actions">
        <a href="finance_view.php?id=<?= e((string) $transaction['id']) ?>">&larr; <?= e($transaction['reference_no']) ?></a>
        <button class="is-primary" type="button" data-print>Print / Save as PDF</button>
    </div>
</div>
<main class="fnp-stage">
    <article class="fnp-sheet">
        <?php require __DIR__ . '/layout/finance_print_header.php'; ?>
        <h1 class="fnp-title">DISBURSEMENT VOUCHER</h1>
        <p class="fnp-meta">DV No. <strong><?= e($transaction['reference_no']) ?></strong> · Date <?= e(finance_format_date($transaction['transaction_date'])) ?> · Status: <?= e(finance_statuses()[$transaction['status']] ?? $transaction['status']) ?></p>
        <?php if ($void): ?><p class="fnp-void"><?= $transaction['status'] === 'rejected' ? 'REJECTED' : 'CANCELLED' ?> — NOT VALID FOR PAYMENT</p><?php endif; ?>

        <h2 class="fnp-heading">Payee</h2>
        <table class="fnp-table fnp-details">
            <tbody>
                <tr><th scope="row">Payee (Pay to)</th><td><strong><?= e($transaction['payor_or_payee']) ?></strong></td></tr>
                <?php if (array_key_exists('payee_tin', $transaction)): ?><tr><th scope="row">TIN</th><td><?= $transaction['payee_tin'] ? e($transaction['payee_tin']) : $blank ?></td></tr><?php endif; ?>
                <?php if ($resident !== null): ?><tr><th scope="row">Resident</th><td><?= e(residents_full_name($resident)) ?> · <?= e(residents_purok_label((string) $resident['purok'])) ?></td></tr><?php endif; ?>
            </tbody>
        </table>

        <h2 class="fnp-heading">Particulars</h2>
        <table class="fnp-table">
            <thead><tr><th>Particulars</th><th>Category</th><th class="fnp-num">Amount</th></tr></thead>
            <tbody>
                <tr><td><?= e($transaction['description']) ?><?php if ($transaction['remarks']): ?><span class="fnp-sub"><?= nl2br(e($transaction['remarks'])) ?></span><?php endif; ?></td><td><?= e($transaction['category_name']) ?></td><td class="fnp-num"><?= e(finance_peso($transaction['amount'])) ?></td></tr>
                <tr class="fnp-total"><td colspan="2">Amount to be paid</td><td class="fnp-num"><?= e(finance_peso($transaction['amount'])) ?></td></tr>
            </tbody>
        </table>

        <h2 class="fnp-heading">Payment</h2>
        <table class="fnp-table fnp-details">
            <tbody>
                <tr><th scope="row">Mode of payment</th><td><?= $transaction['payment_mode'] ? e(finance_payment_modes()[$transaction['payment_mode']] ?? '') . ($transaction['check_no'] ? ' · ' . ($transaction['payment_mode'] === 'check' ? 'Check no. ' : 'Ref. ') . e($transaction['check_no']) : '') . (finance_bank_ready($connection) && $transaction['status'] === 'released' ? ' · ' . e(finance_accounts()[$transaction['fund_account']] ?? '') : '') : '<span class="fnp-none">Recorded on release</span>' ?></td></tr>
                <tr><th scope="row">Approved</th><td><?= $transaction['approved_at'] ? e(finance_format_datetime($transaction['approved_at'])) . ($transaction['approved_by_name'] ? ' · ' . e($transaction['approved_by_name']) : '') : '<span class="fnp-none">Not yet approved</span>' ?></td></tr>
                <?php if ($transaction['approved_at'] && !empty($transaction['approval_remarks'])): ?><tr><th scope="row">Approval remarks</th><td><?= e($transaction['approval_remarks']) ?></td></tr><?php endif; ?>
                <tr><th scope="row">Released</th><td><?= $transaction['release_date'] ? e(finance_format_date($transaction['release_date'])) . ($transaction['released_by_name'] ? ' · ' . e($transaction['released_by_name']) : '') : '<span class="fnp-none">Not yet released</span>' ?></td></tr>
            </tbody>
        </table>

        <section class="fnp-signatures fnp-signatures-three">
            <div class="fnp-signature"><p class="fnp-signature-label">Prepared and certified by:</p><div class="fnp-signature-line"></div><p class="fnp-signature-name">&nbsp;</p><p class="fnp-signature-position">Barangay Treasurer</p></div>
            <div class="fnp-signature"><p class="fnp-signature-label">Approved for payment:</p><div class="fnp-signature-line"></div><p class="fnp-signature-name">&nbsp;</p><p class="fnp-signature-position">Punong Barangay</p></div>
            <div class="fnp-signature"><p class="fnp-signature-label">Received payment:</p><div class="fnp-signature-line"></div><p class="fnp-signature-name"><?= e($transaction['payor_or_payee']) ?></p><p class="fnp-signature-position">Payee · Date received</p></div>
        </section>
        <p class="fnp-footnote">Printed <?= e(date('F j, Y g:i A')) ?> from the Barangay Information Management System.</p>
    </article>
</main>
<script>
document.querySelector('[data-print]').addEventListener('click', () => window.print());
window.addEventListener('load', () => window.print());
</script>
</body>
</html>
