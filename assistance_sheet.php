<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/assistance.php';
assistance_require_view();
$connection = db();
if (!assistance_ready($connection)) { flash('assistance_error', 'Relief & Assistance needs its database update first.'); redirect('assistance.php'); }

// Distribution Sheet (A4): the list that everyone in a payout (?payout=) or in an incident's relief (?incident=) signs or
// thumbmarks when they receive it — the main proof for liquidation. Records that are not Void are listed by Purok and
// name; Given ones show who received it and when. ?waiting=1 lists only those not claimed yet (for the payout day).
// Signed by hand: Prepared by (the user printing it), Released by and Noted by (templates/assistance/print_settings.php).
// The Treasurer's sheet never includes Medical or Medicine Assistance.
$payout = null;
$incident = null;
$payout_id = filter_var($_GET['payout'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$incident_id = filter_var($_GET['incident'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$waiting_only = (string) ($_GET['waiting'] ?? '') === '1';
if ($payout_id !== null && assistance_payouts_ready($connection)) {
    $payout = assistance_payout_find($connection, $payout_id);
    if ($payout !== null && !assistance_payout_visible($payout)) $payout = null;
} elseif ($incident_id !== null) {
    $statement = $connection->prepare("SELECT id, reference_no, title FROM drr_records WHERE id = :id AND record_type = 'incident' LIMIT 1");
    $statement->execute(['id' => $incident_id]);
    $incident = $statement->fetch() ?: null;
}
if ($payout === null && $incident === null) { http_response_code(404); exit('Payout or incident not found.'); }
$where = ($payout !== null ? 'a.payout_id = :parent' : 'a.incident_id = :parent') . ($waiting_only ? " AND a.status = 'scheduled'" : " AND a.status <> 'void'") . assistance_hidden_sql('a');
$statement = $connection->prepare(assistance_select() . ' WHERE ' . $where . ' ORDER BY COALESCE(r.purok, h.purok), COALESCE(r.last_name, hr.last_name, h.household_no), COALESCE(r.first_name, hr.first_name), a.id LIMIT 3000');
$statement->execute(['parent' => $payout !== null ? (int) $payout['id'] : (int) $incident['id']]);
$rows = $statement->fetchAll();
$lines = [];
if ($rows !== []) {
    $ids = implode(',', array_map(static fn (array $r): int => (int) $r['id'], $rows));
    foreach ($connection->query("SELECT x.distribution_id, x.quantity, x.unit, i.name FROM assistance_items x INNER JOIN inventory_items i ON i.id = x.item_id WHERE x.distribution_id IN ($ids) ORDER BY i.name")->fetchAll() as $line) $lines[(int) $line['distribution_id']][] = $line;
}
$cash = array_sum(array_map(static fn (array $r): int => assistance_cents($r['cash_amount']), $rows));
$settings = assistance_print_settings();
$title = $payout !== null ? $payout['payout_no'] . ' — ' . $payout['title'] : $incident['reference_no'] . ' — ' . $incident['title'];
$back = $payout !== null ? 'assistance_payout.php?id=' . $payout['id'] : 'assistance.php?incident=' . $incident['id'];
$toggle = ($payout !== null ? 'assistance_sheet.php?payout=' . $payout['id'] : 'assistance_sheet.php?incident=' . $incident['id']) . ($waiting_only ? '' : '&waiting=1');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Distribution Sheet <?= e($payout['payout_no'] ?? $incident['reference_no']) ?> | SJQIBMS</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;700&display=swap" rel="stylesheet">
    <link href="assets/css/disaster_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/disaster_print.css')) ?>" rel="stylesheet">
    <link href="assets/css/assistance_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/assistance_print.css')) ?>" rel="stylesheet">
</head>
<body class="drp-page">
<div class="drp-toolbar">
    <div class="drp-actions"><span><?= e($title) ?></span></div>
    <div class="drp-actions">
        <a href="<?= e($back) ?>">&larr; Back</a>
        <a href="<?= e($toggle) ?>"><?= $waiting_only ? 'Show everyone' : 'Only those not claimed yet' ?></a>
        <button class="is-primary" type="button" data-print>Print / Save as PDF</button>
    </div>
</div>
<main class="drp-stage">
    <article class="drp-sheet ast-sheet">
        <?php require __DIR__ . '/layout/disaster_print_header.php'; ?>
        <p class="ast-system">SJQIBMS — Barangay Management System</p>
        <h1 class="drp-title"><?= e($settings['sheet_title']) ?></h1>
        <p class="drp-meta"><?= $payout !== null ? 'Payout No. <strong>' . e($payout['payout_no']) . '</strong>' : 'Incident <strong>' . e($incident['reference_no']) . '</strong>' ?> · Printed <?= e(date('F j, Y g:i A')) ?><?= $waiting_only ? ' · Not claimed yet only' : '' ?></p>
        <table class="drp-table drp-details">
            <tbody>
                <?php if ($payout !== null): ?>
                    <tr><th>Purpose</th><td colspan="3"><?= e($payout['title']) ?></td></tr>
                    <tr><th>Recipients</th><td><?= e(assistance_payout_group_label($payout)) ?> · <?= e($payout['purok'] !== null ? residents_purok_label((string) $payout['purok']) : 'All Puroks') ?></td><th>Scheduled date</th><td><?= e(disaster_format_date($payout['scheduled_on'])) ?></td></tr>
                    <tr><th>Assistance</th><td><?= e(assistance_category_label($payout['assistance_type'])) ?><?= $payout['assistance_form'] === 'cash' ? ' · ' . e(assistance_peso($payout['cash_amount'])) . ' each' : ' (inventory items)' ?></td><th>Source</th><td><?= e(assistance_sources()[$payout['source']] ?? $payout['source']) ?></td></tr>
                    <?php if ($payout['incident_id'] !== null): ?><tr><th>Related incident</th><td colspan="3"><?= e($payout['incident_reference'] . ' — ' . $payout['incident_title']) ?></td></tr><?php endif; ?>
                <?php else: ?>
                    <tr><th>Incident</th><td colspan="3"><?= e($incident['reference_no'] . ' — ' . $incident['title']) ?></td></tr>
                    <tr><th>Records</th><td colspan="3">Relief and assistance recorded for this incident (not void)</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        <?php if ($settings['sheet_statement'] !== ''): ?><p class="ast-statement"><?= e($settings['sheet_statement']) ?></p><?php endif; ?>
        <table class="drp-table ast-sheet-table">
            <thead><tr><th class="num">No.</th><th>Beneficiary</th><th>Purok</th><th>Assistance</th><th>Received by / Date</th><th class="drp-write">Signature or thumbmark</th></tr></thead>
            <tbody>
                <?php if ($rows === []): ?><tr><td colspan="6">No records to list.</td></tr><?php endif; ?>
                <?php foreach ($rows as $index => $row): ?>
                    <tr>
                        <td class="num"><?= e((string) ($index + 1)) ?></td>
                        <td><?= e(assistance_beneficiary_label($row)) ?><br><small><?= e($row['reference_no']) ?></small></td>
                        <td class="nowrap"><?= e(assistance_beneficiary_purok($row)) ?></td>
                        <td><?= e(assistance_given_text(['cash_amount' => $row['cash_amount']], $lines[(int) $row['id']] ?? [])) ?></td>
                        <td><?= $row['status'] === 'given' ? e($row['received_by']) . ($row['receiver_relationship'] ? ' (' . e($row['receiver_relationship']) . ')' : '') . '<br><small>' . e(disaster_format_date($row['given_on'])) . '</small>' : '' ?></td>
                        <td class="drp-write"></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <?php if ($rows !== []): ?><tfoot><tr><th colspan="3"><?= e(number_format(count($rows))) ?> beneficiar<?= count($rows) === 1 ? 'y' : 'ies' ?></th><th colspan="3"><?= $cash > 0 ? 'Total cash: ' . e(assistance_peso($cash / 100)) : '' ?></th></tr></tfoot><?php endif; ?>
        </table>
        <div class="drp-signatures ast-signatures">
            <div class="drp-signature">
                <p class="drp-signature-label">Prepared by:</p>
                <p class="drp-signature-line"></p>
                <p class="drp-signature-name"><?= e((string) (current_user()['name'] ?? '')) ?></p>
                <p class="drp-signature-position">Printed from SJQIBMS</p>
            </div>
            <div class="drp-signature">
                <p class="drp-signature-label">Released by:</p>
                <p class="drp-signature-line"></p>
                <p class="drp-signature-name"></p>
                <p class="drp-signature-position">Signature over printed name</p>
            </div>
            <div class="drp-signature">
                <p class="drp-signature-label">Noted by:</p>
                <p class="drp-signature-line"></p>
                <p class="drp-signature-name"><?= e((string) ($settings['noted_by']['name'] ?? '')) ?></p>
                <p class="drp-signature-position"><?= e((string) ($settings['noted_by']['position'] ?? '')) ?></p>
            </div>
        </div>
    </article>
</main>
<script>
document.querySelector('[data-print]').addEventListener('click', () => window.print());
</script>
</body>
</html>
