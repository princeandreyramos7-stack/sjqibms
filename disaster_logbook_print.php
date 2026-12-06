<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_response.php';
disaster_require_view();
$connection = db();

// Printable evacuation logbook (A4) for the evacuation center. ?incident= fills in the incident and lists the families
// already checked in for it (with the members who came, their age and groups) and the non-resident evacuees, followed
// by blank lines for the staff on duty to write new arrivals by hand; ?center= limits it to one center. Names are listed
// only for users who may see vulnerable residents (not the Treasurer). "Print / Save as PDF" uses the print dialog.
$incident_id = filter_var($_GET['incident'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$center_id = filter_var($_GET['center'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$incident = null;
if ($incident_id !== null) {
    $statement = $connection->prepare('SELECT id, reference_no, title FROM drr_records WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $incident_id]);
    $incident = $statement->fetch() ?: null;
}
$centers = disaster_prep_ready($connection) ? disaster_current_centers($connection) : [];
$center = null;
foreach ($centers as $option) if ((int) $option['id'] === $center_id) $center = $option;
$rows = max(10, min(40, (int) ($_GET['rows'] ?? 20)));
$settings = disaster_report_settings();
$entries = [];
$members = [];
$guests = [];
if ($incident !== null && disaster_response_ready($connection) && disaster_can_view_vulnerable()) {
    [$family, $joins] = disaster_family_sql('e');
    $statement = $connection->prepare("SELECT e.id, e.family_members, e.arrived_at, e.departed_at, e.remarks, e.household_id, $family AS family_label, c.name AS center_name, fh.household_no, COALESCE(fh.purok, fr.purok) AS purok, fr.contact_number FROM drr_evacuations e INNER JOIN drr_evacuation_centers c ON c.id = e.center_id$joins WHERE e.incident_id = :incident AND e.archived_at IS NULL" . ($center !== null ? ' AND e.center_id = :center' : '') . ' ORDER BY e.arrived_at, e.id');
    $statement->execute(['incident' => $incident['id']] + ($center !== null ? ['center' => $center['id']] : []));
    $entries = $statement->fetchAll();
    $members = disaster_checkin_members($connection, array_column($entries, 'id'));
    if (disaster_members_ready($connection)) {
        $statement = $connection->prepare('SELECT g.*, c.name AS center_name FROM drr_evacuee_guests g INNER JOIN drr_evacuation_centers c ON c.id = g.center_id WHERE g.incident_id = :incident AND g.archived_at IS NULL' . ($center !== null ? ' AND g.center_id = :center' : '') . ' ORDER BY g.arrived_at, g.id');
        $statement->execute(['incident' => $incident['id']] + ($center !== null ? ['center' => $center['id']] : []));
        $guests = $statement->fetchAll();
    }
    if ($entries !== [] || $guests !== []) residents_audit($connection, 'disaster', (int) $incident['id'], 'disaster_logbook_printed', ['families' => count($entries), 'non_residents' => count($guests)]);
}
$listed = count($entries) + count($guests);
$blank = $listed > 0 ? 10 : $rows;
$time = static fn (?string $value): string => $value && ($date = date_create($value)) ? $date->format('M j g:i A') : '';
// "Juan Dela Cruz (45), Ana Dela Cruz (3 yrs, Under 5) — left: …" for the members of one check-in.
$member_text = static function (array $list) use ($time): string {
    return implode('; ', array_map(static fn (array $member): string => residents_full_name($member) . ' (' . implode(', ', array_filter([disaster_age_label($member['birth_date']), ...array_map('disaster_vulnerable_short_label', $member['groups'])])) . ')' . ($member['member_departed_at'] !== null ? ' — left ' . $time($member['member_departed_at']) : ''), $list));
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Evacuation Logbook | SJQIBMS</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;700&display=swap" rel="stylesheet">
    <link href="assets/css/disaster_print.css?v=<?= e((string) @filemtime(__DIR__ . '/assets/css/disaster_print.css')) ?>" rel="stylesheet">
    <style>
        .drp-blank .drp-blank-row td { height: 30px; }
        .drp-fill { display: inline-block; min-width: 220px; border-bottom: 1px solid #333; }
        .drp-lines p { margin: 6px 0; }
        .drp-members { font-size: 7.5pt; }
    </style>
</head>
<body class="drp-page">
<div class="drp-toolbar">
    <form class="drp-filters" method="get" action="disaster_logbook_print.php">
        <?php if ($incident !== null): ?><input type="hidden" name="incident" value="<?= e((string) $incident['id']) ?>"><?php endif; ?>
        <label>Center<select name="center"><option value="">Write by hand</option><?php foreach ($centers as $option): ?><option value="<?= e((string) $option['id']) ?>" <?= $center_id === (int) $option['id'] ? 'selected' : '' ?>><?= e($option['name']) ?></option><?php endforeach; ?></select></label>
        <label>Rows<select name="rows"><?php foreach ([15, 20, 25, 30] as $count): ?><option value="<?= $count ?>" <?= $rows === $count ? 'selected' : '' ?>><?= $count ?></option><?php endforeach; ?></select></label>
        <button type="submit">Apply</button>
    </form>
    <div class="drp-actions">
        <a href="<?= $incident !== null ? 'disaster_view.php?id=' . e((string) $incident['id']) : 'disaster.php' ?>">&larr; Back</a>
        <button class="is-primary" type="button" data-print>Print / Save as PDF</button>
    </div>
</div>
<main class="drp-stage">
    <article class="drp-sheet">
        <header class="drp-header">
            <?php if ($settings['logo'] !== ''): ?><img class="drp-logo" src="<?= e($settings['logo']) ?>" alt="Logo"><?php else: ?><span class="drp-logo is-placeholder" aria-hidden="true">LOGO</span><?php endif; ?>
            <div class="drp-header-text">
                <?php foreach ($settings['header_lines'] as $line): ?><p><?= e($line) ?></p><?php endforeach; ?>
                <p class="drp-barangay"><?= e($settings['barangay_name']) ?></p>
                <?php if ($settings['office'] !== ''): ?><p class="drp-office"><?= e($settings['office']) ?></p><?php endif; ?>
            </div>
            <span class="drp-logo" aria-hidden="true"></span>
        </header>
        <h1 class="drp-title">EVACUATION LOGBOOK</h1>
        <div class="drp-lines">
            <p>Incident: <span class="drp-fill"><?= $incident !== null ? e($incident['reference_no'] . ' — ' . $incident['title']) : '&nbsp;' ?></span></p>
            <p>Evacuation center: <span class="drp-fill"><?= $center !== null ? e($center['name']) : '&nbsp;' ?></span> &nbsp; Date: <span class="drp-fill" style="min-width: 140px;">&nbsp;</span></p>
            <p>Staff on duty: <span class="drp-fill">&nbsp;</span></p>
        </div>
        <table class="drp-table drp-blank">
            <thead><tr><th>#</th><th>Time in</th><th>Household head / evacuee</th><th>Members who came</th><th>Household / Purok</th><th class="num">Persons</th><th>Contact no.</th><th>Time out</th><th>Remarks</th></tr></thead>
            <tbody>
            <?php $number = 0; foreach ($entries as $entry): $list = $members[(int) $entry['id']] ?? []; ?>
                <tr>
                    <td class="nowrap"><?= e((string) ++$number) ?></td>
                    <td class="nowrap"><?= e($time($entry['arrived_at'])) ?></td>
                    <td><?= e((string) $entry['family_label']) ?><?= $center === null ? '<span class="drp-sub">' . e($entry['center_name']) . '</span>' : '' ?></td>
                    <td class="drp-members"><?= $list !== [] ? e($member_text($list)) : '<span class="drp-sub">Not recorded</span>' ?></td>
                    <td><?= e(implode(' · ', array_filter([(string) $entry['household_no'], $entry['purok'] !== null ? residents_purok_label((string) $entry['purok']) : '']))) ?></td>
                    <td class="num"><?= e((string) $entry['family_members']) ?></td>
                    <td class="nowrap"><?= e((string) $entry['contact_number']) ?></td>
                    <td class="nowrap"><?= e($time($entry['departed_at'])) ?></td>
                    <td><?= e((string) $entry['remarks']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($guests as $guest): ?>
                <tr>
                    <td class="nowrap"><?= e((string) ++$number) ?></td>
                    <td class="nowrap"><?= e($time($guest['arrived_at'])) ?></td>
                    <td><?= e($guest['full_name']) ?><span class="drp-sub">Non-resident<?= $center === null ? ' · ' . e($guest['center_name']) : '' ?></span></td>
                    <td class="drp-members"><?= e(implode(', ', array_filter([$guest['sex'] ? residents_sex_labels()[$guest['sex']] ?? '' : '', $guest['age'] !== null ? $guest['age'] . ' yrs' : '', (int) $guest['companions'] > 0 ? '+' . $guest['companions'] . ' companion' . ((int) $guest['companions'] === 1 ? '' : 's') : '']))) ?></td>
                    <td><?= e($guest['home_address']) ?></td>
                    <td class="num"><?= e((string) (1 + (int) $guest['companions'])) ?></td>
                    <td class="nowrap"><?= e((string) $guest['contact_number']) ?></td>
                    <td class="nowrap"><?= e($time($guest['departed_at'])) ?></td>
                    <td><?= e((string) $guest['remarks']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php for ($i = 1; $i <= $blank; $i++): ?>
                <tr class="drp-blank-row"><td class="nowrap"><?= e((string) ++$number) ?></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            <?php endfor; ?>
            </tbody>
        </table>
        <p class="drp-footnote"><?= $listed > 0 ? 'Families and evacuees already checked in for this incident are listed first (members who came, with age and group). ' : '' ?>Write each new family on a blank line, with the members who came. Afterwards, check them in on SJQIBMS (Disaster Management → Evacuees).</p>
    </article>
</main>
<script>
document.querySelector('[data-print]').addEventListener('click', () => window.print());
</script>
</body>
</html>
