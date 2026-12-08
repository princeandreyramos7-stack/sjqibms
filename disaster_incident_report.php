<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_recovery.php';
disaster_require_view();
$connection = db();
if (!disaster_ready($connection)) { flash('disaster_error', 'Disaster Management needs its database tables first.'); redirect('disaster.php'); }

// Printable Incident Report (A4): barangay header, incident details, affected families and persons, evacuees per center,
// relief distributed, damage summary and signature lines. Everything is read from the module's records; sections
// without data say so. The header, title and signatories are edited in templates/disaster/report_settings.php.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$incident = $id ? disaster_find($connection, $id) : null;
if ($incident === null || $incident['record_type'] !== 'incident') { http_response_code(404); exit('Incident not found.'); }
$settings = disaster_report_settings();
$data = disaster_recovery_ready($connection) ? disaster_incident_report_data($connection, (int) $incident['id']) : ['evacuees' => [], 'relief' => [], 'relief_cash' => ['entries' => 0, 'total' => 0], 'families_served' => 0, 'damage' => []];
$evac_families = array_sum(array_map(static fn (array $r): int => (int) $r['families'], $data['evacuees']));
$evac_persons = array_sum(array_map(static fn (array $r): int => (int) $r['persons'], $data['evacuees']));
$houses_partial = array_sum(array_map(static fn (array $r): int => (int) $r['houses_partial'], $data['damage']));
$houses_total = array_sum(array_map(static fn (array $r): int => (int) $r['houses_total'], $data['damage']));
$damage_v2 = disaster_recovery_ready($connection) && disaster_damage_v2_ready($connection);
$damage_value = $damage_v2 ? array_sum(array_map('disaster_damage_value', $data['damage'])) : 0.0;
$damage_hectares = $damage_v2 ? array_sum(array_map('disaster_damage_hectares', $data['damage'])) : 0.0;
$damage_families = $damage_v2 ? array_sum(array_map(static fn (array $r): int => (int) $r['families_affected'], $data['damage'])) : 0;
$count = static fn ($value): string => $value === null ? 'Not recorded' : number_format((int) $value);
$groups = disaster_recovery_ready($connection) ? disaster_evacuee_group_counts($connection, (int) $incident['id']) : ['tracked' => 0, 'untracked' => 0, 'groups' => []];
$damage_types = $damage_v2 && $data['damage'] !== [] ? disaster_damage_by_type($data['damage']) : [];
// Signature blocks: a name typed in templates/disaster/report_settings.php is kept; blank names are filled in.
$signers = disaster_report_signers($connection);
$signatories = [];
foreach ($settings['signatories'] as $index => $signatory) {
    $label = (string) ($signatory['label'] ?? '');
    $lines = [['name' => (string) ($signatory['name'] ?? ''), 'position' => (string) ($signatory['position'] ?? '')]];
    $is_prepared = stripos($label, 'prepared') !== false || ($index === 0 && stripos($label, 'noted') === false);
    $is_noted = stripos($label, 'noted') !== false;
    if ($is_prepared) {
        if ($lines[0]['name'] === '') $lines[0] = ['name' => $signers['prepared']['name'], 'position' => $signers['prepared']['position']];
        if ($signers['chair'] !== '' && mb_strtolower($signers['chair']) !== mb_strtolower($lines[0]['name'])) $lines[] = ['name' => $signers['chair'], 'position' => 'BDRRMC Chairperson'];
    } elseif ($is_noted && $lines[0]['name'] === '') {
        $lines[0]['name'] = $signers['noted'];
        if ($lines[0]['position'] === '') $lines[0]['position'] = 'Punong Barangay';
    }
    $signatories[] = ['label' => $label, 'lines' => $lines];
}
disaster_audit($connection, (int) $incident['id'], 'disaster_incident_report_printed', ['reference' => $incident['reference_no']]);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Incident Report <?= e($incident['reference_no']) ?> | SJQIBMS</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;700&display=swap" rel="stylesheet">
    <link href="assets/css/disaster_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/disaster_print.css')) ?>" rel="stylesheet">
    <style>
        .drp-signature-extra { margin-top: 12mm; }
        .drp-casualties td, .drp-casualties th { width: 33.3%; text-align: center; }
        .drp-casualties td { font-size: 12pt; font-weight: 700; }
        .drp-note { margin: 1mm 0 0; color: #555; font-size: 8pt; }
        .drp-heading, .drp-signatures { page-break-inside: avoid; break-inside: avoid; }
        @media print { .drp-sheet h2 + * { page-break-before: avoid; break-before: avoid; } }
    </style>
</head>
<body class="drp-page">
<div class="drp-toolbar">
    <div class="drp-actions"><span><?= e($incident['reference_no'] . ' — ' . $incident['title']) ?></span></div>
    <div class="drp-actions">
        <a href="disaster_view.php?id=<?= e((string) $incident['id']) ?>">&larr; Record</a>
        <button class="is-primary" type="button" data-print>Print / Save as PDF</button>
    </div>
</div>
<main class="drp-stage">
    <article class="drp-sheet">
        <?php require __DIR__ . '/layout/disaster_print_header.php'; ?>
        <h1 class="drp-title"><?= e($settings['incident_title']) ?></h1>
        <p class="drp-meta"><?= e($incident['reference_no']) ?> · Prepared <?= e(date('F j, Y g:i A')) ?></p>
        <?php if ($settings['incident_intro'] !== ''): ?><p class="drp-intro"><?= e($settings['incident_intro']) ?></p><?php endif; ?>

        <h2 class="drp-heading">1. Incident Details</h2>
        <table class="drp-table drp-details">
            <tbody>
                <tr><th>Incident</th><td><?= e($incident['title']) ?></td><th>Reference No.</th><td><?= e($incident['reference_no']) ?></td></tr>
                <tr><th>Hazard Type</th><td><?= e($incident['hazard_type'] ? (disaster_record_hazards()[$incident['hazard_type']] ?? '') : 'Not recorded') ?></td><th>Affected Areas</th><td><?= e($incident['area_names']) ?></td></tr>
                <tr><th>Start</th><td><?= e(disaster_record_datetime($incident['started_at'])) ?></td><th>End</th><td><?= e($incident['ended_at'] ? disaster_record_datetime($incident['ended_at']) : 'Not ended yet') ?></td></tr>
                <tr><th>Status</th><td><?= e($incident['archived_at'] !== null ? 'Archived' : (disaster_statuses()[$incident['status']] ?? '')) ?></td><th>Warning Level</th><td><?= e($incident['warning_level'] ? (disaster_warning_levels()[$incident['warning_level']] ?? '') : 'None') ?></td></tr>
                <tr><th>Barangay Action</th><td><?= e(disaster_barangay_actions()[$incident['barangay_action']] ?? 'None') ?></td><th>Handled By</th><td><?= e($incident['handled_by_name'] ?: 'Not assigned') ?></td></tr>
                <tr><th>What Happened</th><td colspan="3"><?= $incident['description'] ? nl2br(e($incident['description'])) : 'None recorded' ?></td></tr>
                <tr><th>Actions Taken</th><td colspan="3"><?= $incident['incident_details'] ? nl2br(e($incident['incident_details'])) : 'None recorded' ?></td></tr>
            </tbody>
        </table>

        <h2 class="drp-heading">2. Casualties</h2>
        <table class="drp-table drp-casualties">
            <thead><tr><th>Dead</th><th>Injured</th><th>Missing</th></tr></thead>
            <tbody><tr><td><?= e($count($incident['casualties_dead'])) ?></td><td><?= e($count($incident['casualties_injured'])) ?></td><td><?= e($count($incident['casualties_missing'])) ?></td></tr></tbody>
        </table>

        <h2 class="drp-heading">3. Affected Population</h2>
        <p class="drp-summary drp-summary-left"><span>Affected families: <strong><?= e($count($incident['affected_families'])) ?></strong></span><span>Affected persons: <strong><?= e($count($incident['affected_persons'])) ?></strong></span><span>Evacuated: <strong><?= e(number_format($evac_families)) ?></strong> families / <strong><?= e(number_format($evac_persons)) ?></strong> persons</span><span>Families given relief: <strong><?= e(number_format($data['families_served'])) ?></strong></span></p>
        <?php if ($groups['groups'] !== [] && ($groups['tracked'] > 0 || $groups['untracked'] > 0)): ?>
            <table class="drp-table">
                <thead><tr><th>Evacuees by vulnerable group</th><?php foreach (array_keys($groups['groups']) as $group): ?><th class="num"><?= e(disaster_vulnerable_short_label($group)) ?></th><?php endforeach; ?></tr></thead>
                <tbody><tr><td>Residents checked in (<?= e(number_format($groups['tracked'])) ?> recorded by name)</td><?php foreach ($groups['groups'] as $total): ?><td class="num"><?= e(number_format($total)) ?></td><?php endforeach; ?></tr></tbody>
            </table>
            <p class="drp-note">Counted from the members ticked at check-in; a resident in two groups is counted in both. Non-resident evacuees are not included.<?= $groups['untracked'] > 0 ? ' ' . e(number_format($groups['untracked'])) . ' older check-in' . ($groups['untracked'] === 1 ? '' : 's') . ' recorded only as a number of persons cannot be grouped.' : '' ?></p>
        <?php endif; ?>

        <h2 class="drp-heading">4. Evacuees per Evacuation Center</h2>
        <?php if ($data['evacuees'] === []): ?><p class="drp-none">No families were checked in at an evacuation center for this incident.</p><?php else: ?>
            <table class="drp-table">
                <thead><tr><th>Evacuation Center</th><th class="num">Capacity</th><th class="num">Families (total)</th><th class="num">Persons (total)</th><th class="num">Still in center</th></tr></thead>
                <tbody>
                    <?php foreach ($data['evacuees'] as $row): ?><tr><td><?= e($row['name']) ?></td><td class="num"><?= e(number_format((int) $row['capacity'])) ?></td><td class="num"><?= e(number_format((int) $row['families'])) ?></td><td class="num"><?= e(number_format((int) $row['persons'])) ?></td><td class="num"><?= e(number_format((int) $row['families_now'])) ?> fam. / <?= e(number_format((int) $row['persons_now'])) ?> pers.</td></tr><?php endforeach; ?>
                    <tr class="drp-total"><td>Total</td><td></td><td class="num"><?= e(number_format($evac_families)) ?></td><td class="num"><?= e(number_format($evac_persons)) ?></td><td></td></tr>
                </tbody>
            </table>
        <?php endif; ?>

        <h2 class="drp-heading">5. Relief Distributed</h2>
        <?php if ($data['relief'] === [] && (int) $data['relief_cash']['entries'] === 0): ?><p class="drp-none">No relief was recorded for this incident.</p><?php else: ?>
            <?php if ((int) $data['relief_cash']['entries'] > 0): ?><p class="drp-summary drp-summary-left"><span>Cash assistance: <strong><?= e(disaster_peso($data['relief_cash']['total'])) ?></strong> (<?= e(number_format((int) $data['relief_cash']['entries'])) ?> record<?= (int) $data['relief_cash']['entries'] === 1 ? '' : 's' ?>)</span></p><?php endif; ?>
            <?php if ($data['relief'] !== []): ?>
            <table class="drp-table">
                <thead><tr><th>Item</th><th class="num">Quantity</th><th>Unit</th><th class="num">Distributions</th></tr></thead>
                <tbody><?php foreach ($data['relief'] as $row): ?><tr><td><?= e($row['name']) ?></td><td class="num"><?= e(number_format((int) $row['quantity'])) ?></td><td><?= e($row['unit']) ?></td><td class="num"><?= e(number_format((int) $row['distributions'])) ?></td></tr><?php endforeach; ?></tbody>
            </table>
            <?php endif; ?>
        <?php endif; ?>

        <h2 class="drp-heading">6. Damage Summary</h2>
        <?php if ($data['damage'] === []): ?><p class="drp-none">No damage assessment was recorded for this incident.</p><?php else: ?>
            <table class="drp-table">
                <thead><tr><th>Area</th><?php if ($damage_v2): ?><th class="num">Families affected</th><?php endif; ?><th class="num">Houses partially damaged</th><th class="num">Houses totally damaged</th><th>Other damage</th><?php if ($damage_v2): ?><th class="num">Estimated damage</th><?php endif; ?></tr></thead>
                <tbody>
                    <?php foreach ($data['damage'] as $row): $other = disaster_damage_lines($row); ?>
                        <tr><td><?= e($row['area_name']) ?><span class="drp-sub"><?= e(disaster_format_date($row['assessed_on'])) ?></span></td><?php if ($damage_v2): ?><td class="num"><?= e(number_format((int) $row['families_affected'])) ?></td><?php endif; ?><td class="num"><?= e(number_format((int) $row['houses_partial'])) ?></td><td class="num"><?= e(number_format((int) $row['houses_total'])) ?></td><td><?= e($other === [] ? '—' : implode('; ', $other)) ?><?= $row['notes'] ? '<span class="drp-sub">' . e($row['notes']) . '</span>' : '' ?></td><?php if ($damage_v2): ?><td class="num"><?= e(disaster_peso(disaster_damage_value($row))) ?></td><?php endif; ?></tr>
                    <?php endforeach; ?>
                    <tr class="drp-total"><td>Total</td><?php if ($damage_v2): ?><td class="num"><?= e(number_format($damage_families)) ?></td><?php endif; ?><td class="num"><?= e(number_format($houses_partial)) ?></td><td class="num"><?= e(number_format($houses_total)) ?></td><td><?= $damage_v2 && $damage_hectares > 0 ? e(disaster_hectares($damage_hectares)) . ' of crops affected' : '' ?></td><?php if ($damage_v2): ?><td class="num"><?= e(disaster_peso($damage_value)) ?></td><?php endif; ?></tr>
                </tbody>
            </table>
            <?php if ($damage_types !== []): ?>
                <table class="drp-table">
                    <thead><tr><th>Damage by type</th><th>Extent</th><th class="num">Estimated value / cost</th></tr></thead>
                    <tbody>
                        <?php foreach ($damage_types as $type): ?><tr><td><?= e($type['label']) ?></td><td><?= e($type['detail'] !== '' ? $type['detail'] : '—') ?></td><td class="num"><?= e(disaster_peso($type['value'])) ?></td></tr><?php endforeach; ?>
                        <tr class="drp-total"><td colspan="2">Grand total (estimated damage)</td><td class="num"><?= e(disaster_peso($damage_value)) ?></td></tr>
                    </tbody>
                </table>
            <?php endif; ?>
        <?php endif; ?>

        <section class="drp-signatures">
            <?php foreach ($signatories as $signatory): ?>
                <div class="drp-signature">
                    <p class="drp-signature-label"><?= e($signatory['label']) ?></p>
                    <?php foreach ($signatory['lines'] as $line_index => $line): ?>
                        <div class="drp-signature-line<?= $line_index > 0 ? ' drp-signature-extra' : '' ?>"></div>
                        <p class="drp-signature-name"><?= $line['name'] !== '' ? e($line['name']) : '&nbsp;' ?></p>
                        <p class="drp-signature-position"><?= $line['position'] !== '' ? e($line['position']) : 'Signature over printed name' ?></p>
                    <?php endforeach; ?>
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
