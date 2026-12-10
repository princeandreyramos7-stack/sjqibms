<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();
if (!inventory_slips_ready($connection)) { flash('inventory_error', 'The Borrower\'s Slip needs its database update first (20261209_inventory_borrow_slips.sql).'); redirect('inventory_borrowed.php'); }

// Printable Borrower's Slip (A4, same header as the Inventory Report): the slip number, borrower, purpose, dates and the
// items with their condition when released, the borrower's pledge and signature lines. The borrower signs the release
// part before taking the items and the return part when they come back. Returns already recorded are filled in; until
// then the return columns are left blank to fill in by hand. "Print / Save as PDF" uses the browser's print dialog.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$slip = inventory_slip_find($connection, $id);
if ($slip === null) { http_response_code(404); exit('Borrower\'s Slip not found.'); }
$lines = inventory_slip_lines($connection, $id);
$settings = inventory_report_settings();
$any_back = array_filter($lines, static fn (array $line): bool => $line['actual_return_date'] !== null) !== [];
$conditions = inventory_release_conditions();
$return_conditions = inventory_return_conditions();
$long_date = static fn (?string $value): string => $value ? date('F j, Y', strtotime($value)) : '';
$signature = static function (string $label, string $name, string $position): void { ?>
    <div class="invp-signature">
        <p class="invp-signature-label"><?= e($label) ?></p>
        <div class="invp-signature-line"></div>
        <p class="invp-signature-name"><?= $name !== '' ? e($name) : '&nbsp;' ?></p>
        <p class="invp-signature-position"><?= e($position) ?></p>
    </div>
<?php };
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($slip['slip_no']) ?> | SJQIBMS</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;700&display=swap" rel="stylesheet">
    <link href="assets/css/inventory_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/inventory_print.css')) ?>" rel="stylesheet">
</head>
<body class="invp-page">
<div class="invp-toolbar">
    <div class="invp-toolbar-title"><strong><?= e($slip['slip_no']) ?></strong> <span>Borrower's Slip · <?= e($slip['borrower_name']) ?> · <?= e((string) count($lines)) ?> item<?= count($lines) === 1 ? '' : 's' ?></span></div>
    <div class="invp-actions">
        <a href="inventory_slip.php?id=<?= e((string) $id) ?>">&larr; Borrower's Slip</a>
        <button class="is-primary" type="button" data-print>Print / Save as PDF</button>
    </div>
</div>

<main class="invp-stage">
    <article class="invp-sheet">
        <header class="invp-header">
            <?php if ($settings['logo'] !== ''): ?><img class="invp-logo" src="<?= e($settings['logo']) ?>" alt="Logo"><?php else: ?><span class="invp-logo is-placeholder" aria-hidden="true">LOGO</span><?php endif; ?>
            <div class="invp-header-text">
                <?php foreach ($settings['header_lines'] as $line): ?><p><?= e($line) ?></p><?php endforeach; ?>
                <p class="invp-barangay"><?= e($settings['barangay_name']) ?></p>
                <?php if ($settings['address'] !== ''): ?><p><?= e($settings['address']) ?></p><?php endif; ?>
            </div>
            <span class="invp-logo is-spacer" aria-hidden="true"></span>
        </header>
        <h1 class="invp-title">BORROWER'S SLIP</h1>
        <p class="invp-meta">Slip No. <strong><?= e($slip['slip_no']) ?></strong> · Prepared <?= e($long_date($slip['created_at'])) ?></p>

        <table class="invp-slip-details">
            <tr><th>Borrower</th><td><?= e($slip['borrower_name']) ?></td><th>Contact no.</th><td><?= e((string) ($slip['borrower_contact'] ?? '')) ?: '—' ?></td></tr>
            <tr><th>Address / Purok</th><td colspan="3"><?= e($slip['borrower_address']) ?></td></tr>
            <tr><th>Purpose</th><td colspan="3"><?= e($slip['purpose']) ?></td></tr>
            <tr><th>Date borrowed</th><td><?= e($long_date($slip['date_borrowed'])) ?></td><th>Return on or before</th><td><strong><?= e($long_date($slip['expected_return_date'])) ?></strong></td></tr>
            <?php if ($slip['remarks']): ?><tr><th>Remarks</th><td colspan="3"><?= e($slip['remarks']) ?></td></tr><?php endif; ?>
        </table>

        <table class="invp-table invp-slip-items">
            <thead><tr><th class="num">No.</th><th class="invp-col-item">Item</th><th class="num">Quantity</th><th>Condition when released</th><th>Date returned</th><th>Condition when returned</th><th class="invp-col-remarks">Remarks</th></tr></thead>
            <tbody>
                <?php foreach ($lines as $index => $line): $back = $line['actual_return_date'] !== null; ?>
                    <tr>
                        <td class="num"><?= e((string) ($index + 1)) ?></td>
                        <td><?= e($line['item_name']) ?><span class="invp-sub"><?= e($line['item_code'] . ' · ' . $line['borrow_code']) ?></span></td>
                        <td class="num"><?= e(number_format((int) $line['quantity']) . ' ' . $line['unit']) ?></td>
                        <td><?= e($line['release_condition'] !== null ? ($conditions[$line['release_condition']] ?? '') : '') ?></td>
                        <?php if ($back): ?>
                            <td class="nowrap"><?= e(date('M j, Y', strtotime((string) $line['actual_return_date']))) ?></td>
                            <td><?= e($return_conditions[$line['return_condition']] ?? '') ?><span class="invp-sub"><?= e(number_format((int) $line['returned_quantity'])) ?> back<?= (int) $line['damaged_quantity'] > 0 ? ' · ' . e((string) $line['damaged_quantity']) . ' damaged (sira)' : '' ?><?= (int) $line['missing_quantity'] > 0 ? ' · ' . e((string) $line['missing_quantity']) . ' missing (kulang)' : '' ?></span></td>
                            <td><?= e((string) ($line['return_remarks'] ?? '')) ?></td>
                        <?php else: ?>
                            <td class="invp-write"></td><td class="invp-write"></td><td class="invp-write"></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="invp-footnote">Condition when returned: Good / Fair / Poor / Damaged. Write how many pieces are damaged (sira) or missing (kulang).</p>

        <section class="invp-slip-part">
            <h2>Paglabas ng Gamit (Release)</h2>
            <p class="invp-pledge"><?= e(inventory_slip_pledge()) ?></p>
            <div class="invp-signatures invp-signatures-two">
                <?php $signature('Hiniram ni (Borrower):', $slip['borrower_name'], 'Lagda sa ibabaw ng pangalan · Petsa: ' . date('M j, Y', strtotime((string) $slip['date_borrowed']))); ?>
                <?php $signature('Inilabas ni (Released by):', (string) ($slip['released_by_name'] ?? ''), 'Supplies and Property Officer'); ?>
            </div>
        </section>

        <section class="invp-slip-part">
            <h2>Pagbabalik ng Gamit (Return)</h2>
            <p class="invp-pledge">Ibinalik ko ang mga gamit na nakalista sa itaas sa kondisyong nakatala.<?= $slip['returned_at'] !== null ? ' Petsa ng pagbalik: ' . e($long_date($slip['returned_at'])) . '.' : ($any_back ? ' (Bahagi pa lamang ang naibalik.)' : ' Petsa ng pagbalik: ____________________') ?></p>
            <div class="invp-signatures invp-signatures-two">
                <?php $signature('Ibinalik ni (Returned by):', $slip['returned_at'] !== null ? $slip['borrower_name'] : '', 'Lagda sa ibabaw ng pangalan'); ?>
                <?php $signature('Tinanggap ni (Received by):', (string) ($slip['returned_at'] !== null ? ($slip['received_by_name'] ?? '') : ''), 'Supplies and Property Officer'); ?>
            </div>
        </section>
    </article>
</main>
<script>
document.querySelector('[data-print]').addEventListener('click', () => window.print());
</script>
</body>
</html>
