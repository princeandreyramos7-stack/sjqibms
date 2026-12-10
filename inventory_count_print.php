<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/inventory.php';
inventory_require_manage();
$connection = db();
if (!inventory_counts_ready($connection)) { flash('inventory_error', 'Physical Count needs its database tables first.'); redirect('inventory_counts.php'); }

// Printable physical count (A4, same header and signatories as the Inventory Report). In progress: a count sheet with
// empty Counted, Condition and Remarks columns to fill in by hand, room by room. Completed: the result, with the
// difference and its value per item and the totals. "Print / Save as PDF" uses the browser's print dialog.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$count = inventory_count_find($connection, $id);
if ($count === null) { http_response_code(404); exit('Physical count not found.'); }
$lines = inventory_count_lines($connection, $id);
$sheet = $count['status'] === 'in_progress';
$settings = inventory_report_settings();
$summary = inventory_count_summary($lines);
$groups = [];
foreach ($lines as $line) $groups[$line['location_name']][] = $line;
$columns = $sheet ? 7 : 8;
$title = $sheet ? 'PHYSICAL COUNT SHEET' : 'REPORT ON THE PHYSICAL COUNT OF PROPERTY AND SUPPLIES';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($count['reference_no']) ?> | SJQIBMS</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;700&display=swap" rel="stylesheet">
    <link href="assets/css/inventory_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/inventory_print.css')) ?>" rel="stylesheet">
</head>
<body class="invp-page">
<div class="invp-toolbar">
    <div class="invp-toolbar-title"><strong><?= e($count['reference_no']) ?></strong> <span><?= e(inventory_count_statuses()[$count['status']] ?? '') ?> · <?= e((string) count($lines)) ?> item<?= count($lines) === 1 ? '' : 's' ?></span></div>
    <div class="invp-actions">
        <a href="inventory_count.php?id=<?= e((string) $id) ?>">&larr; Physical Count</a>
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
        <h1 class="invp-title"><?= e($title) ?></h1>
        <p class="invp-meta"><?= e($count['reference_no']) ?> · Count date <?= e(date('F j, Y', strtotime((string) $count['count_date']))) ?> · <?= e(inventory_count_scope($connection, $count)) ?> · <?= e((string) count($lines)) ?> item<?= count($lines) === 1 ? '' : 's' ?></p>
        <?php if ($count['status'] === 'cancelled'): ?><p class="invp-meta"><strong>CANCELLED</strong> on <?= e(date('F j, Y', strtotime((string) $count['cancelled_at']))) ?>: <?= e((string) $count['cancel_reason']) ?> — no item was changed.</p><?php endif; ?>

        <?php if ($lines === []): ?>
            <p class="invp-empty">This count has no items.</p>
        <?php else: ?>
            <table class="invp-table">
                <thead><tr><th>Code</th><th class="invp-col-item">Item</th><th>Unit</th><th class="num">System</th><th class="num invp-col-count">Counted</th><?php if (!$sheet): ?><th class="num">Difference</th><th class="num">Value</th><?php else: ?><th class="invp-col-count">Condition</th><?php endif; ?><th class="invp-col-remarks">Remarks</th></tr></thead>
                <?php foreach ($groups as $location => $items): ?>
                    <tbody>
                        <tr class="invp-group"><th colspan="<?= e((string) $columns) ?>"><?= e($location) ?> <span>(<?= e((string) count($items)) ?> item<?= count($items) === 1 ? '' : 's' ?>)</span></th></tr>
                        <?php foreach ($items as $line):
                            $difference = $line['counted_quantity'] === null ? null : (int) $line['counted_quantity'] - (int) $line['system_quantity'];
                            $found = $line['counted_condition'] ?? null; ?>
                            <tr>
                                <td class="nowrap"><?= e($line['item_code']) ?></td>
                                <td><?= e($line['name']) ?><span class="invp-sub"><?= e($line['category_name']) ?> · condition <?= e(strtolower(inventory_conditions()[$line['system_condition']] ?? '')) ?><?= (int) $line['borrowed_out'] > 0 ? ' · ' . e(number_format((int) $line['borrowed_out'])) . ' lent out' : '' ?></span></td>
                                <td><?= e($line['unit']) ?></td>
                                <td class="num"><?= e(number_format((int) $line['system_quantity'])) ?></td>
                                <?php if ($sheet): ?>
                                    <td class="invp-write"></td><td class="invp-write"></td><td class="invp-write"></td>
                                <?php else: ?>
                                    <td class="num"><?= $line['counted_quantity'] === null ? '—' : e(number_format((int) $line['counted_quantity'])) ?></td>
                                    <td class="num"><?= $difference === null ? '—' : e($difference === 0 ? '0' : ($difference > 0 ? '+' : '−') . number_format(abs($difference))) ?></td>
                                    <td class="num"><?= $difference !== null && $difference !== 0 && $line['unit_cost'] !== null ? e(($difference < 0 ? '−' : '+') . number_format(abs($difference) * (float) $line['unit_cost'], 2)) : '—' ?></td>
                                    <td><?= $found !== null && $found !== $line['system_condition'] ? 'Condition: ' . e(strtolower(inventory_conditions()[$found] ?? '')) . ($line['remarks'] ? '. ' : '') : '' ?><?= e((string) ($line['remarks'] ?? '')) ?></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
                <?php if (!$sheet): ?>
                    <tbody class="invp-grand">
                        <tr><td colspan="6">Items short: <?= e(number_format($summary['short_items'])) ?> (<?= e(number_format($summary['short_pieces'])) ?> piece<?= $summary['short_pieces'] === 1 ? '' : 's' ?>)</td><td class="num">−<?= e(number_format($summary['short_value'], 2)) ?></td><td></td></tr>
                        <tr><td colspan="6">Items over: <?= e(number_format($summary['over_items'])) ?> (<?= e(number_format($summary['over_pieces'])) ?> piece<?= $summary['over_pieces'] === 1 ? '' : 's' ?>)</td><td class="num">+<?= e(number_format($summary['over_value'], 2)) ?></td><td></td></tr>
                        <tr><td colspan="8">Matched: <?= e(number_format($summary['matched'])) ?> of <?= e(number_format($summary['items'])) ?> items · Condition changes: <?= e(number_format($summary['condition_changes'])) ?></td></tr>
                    </tbody>
                <?php endif; ?>
            </table>
            <p class="invp-footnote"><?= $sheet
                ? 'System = quantity on hand in the system when the count started (pieces lent out are not on the shelf). Write the quantity actually found; write 0 for a missing item. Write the condition only if it differs.'
                : 'System = quantity on hand when the count started. Value = difference × unit cost (items without a unit cost show —). ' . ($count['status'] === 'completed' ? 'Completed on ' . date('F j, Y', strtotime((string) $count['completed_at'])) . ' by ' . ($count['completed_by_name'] ?: 'Unavailable account') . '; the item records were set to the quantities counted.' : '') ?></p>
            <?php if ($count['remarks']): ?><p class="invp-footnote">Remarks: <?= e($count['remarks']) ?></p><?php endif; ?>
        <?php endif; ?>

        <section class="invp-signatures">
            <?php foreach ([['label' => 'Counted by:', 'position' => 'Supplies and Property Officer'], ['label' => 'Witnessed by:', 'position' => 'Signature over printed name'], ['label' => 'Approved by:', 'position' => 'Punong Barangay']] as $signatory): ?>
                <div class="invp-signature">
                    <p class="invp-signature-label"><?= e($signatory['label']) ?></p>
                    <div class="invp-signature-line"></div>
                    <p class="invp-signature-name">&nbsp;</p>
                    <p class="invp-signature-position"><?= e($signatory['position']) ?></p>
                </div>
            <?php endforeach; ?>
        </section>
    </article>
</main>
<script>
document.querySelector('[data-print]').addEventListener('click', () => window.print());
</script>
</body>
</html>
