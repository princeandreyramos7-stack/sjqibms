<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_response.php';
require_once __DIR__ . '/includes/live_search.php';
disaster_require_view();
$can_manage = disaster_can_manage();   // Secretary views only (Health Workers, the Treasurer and residents use Disaster Info)
$connection = db();
$ready = disaster_response_ready($connection);
$track_members = $ready && disaster_members_ready($connection);
$can_view_names = disaster_can_view_vulnerable();

// Evacuation tracking: evacuees per center against capacity, and the check-in list (current by default) with search,
// incident, center and status filters. Each family row opens to show who came; members can leave before the rest.
// Non-resident evacuees are listed below the families. Only with an ongoing incident chosen in the filter, "Not yet
// evacuated" lists the residents of its affected Puroks who are not in a center (vulnerable residents first) for the
// rescue team, set apart below the evacuees; otherwise the section is not shown at all.
// Check-out and removal of a mistaken entry are POST actions (disaster_evac_action.php).
$per_page = 15;
$state = [
    'q' => mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100),
    'incident' => filter_var($_GET['incident'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
    'center' => filter_var($_GET['center'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
    // Show: in centers now (default), Departed (checked out) or Removed entries (archived mistakes). An old link with
    // status=all ("All check-ins", no longer offered) opens the default list.
    'status' => in_array($_GET['status'] ?? '', ['departed', 'archived'], true) ? (string) $_GET['status'] : '',
    'page' => max(1, (int) ($_GET['page'] ?? 1)),
];
$rows = [];
$members = [];
$guests = [];
$not_evacuated = null;
$centers = [];
$occupancy = [];
$total = 0;
$page = 1;
$total_pages = 1;
$status_where = static fn (string $alias): string => match ($state['status']) { 'departed' => "$alias.departed_at IS NOT NULL AND $alias.archived_at IS NULL", 'archived' => "$alias.archived_at IS NOT NULL", default => "$alias.departed_at IS NULL AND $alias.archived_at IS NULL" };
if ($ready) {
    [$family, $joins] = disaster_family_sql('e');
    $where = [$status_where('e')];
    $params = [];
    if ($state['q'] !== '') {
        $like = '%' . addcslashes($state['q'], '%_\\') . '%';
        $member_search = $track_members ? " OR EXISTS (SELECT 1 FROM drr_evacuee_members sm INNER JOIN residents sr ON sr.id = sm.resident_id WHERE sm.evacuation_id = e.id AND CONCAT_WS(' ', sr.first_name, sr.middle_name, sr.last_name, sr.suffix) LIKE :q4)" : '';
        $where[] = "($family LIKE :q1 OR fh.household_no LIKE :q2 OR e.remarks LIKE :q3$member_search)";
        $params += ['q1' => $like, 'q2' => $like, 'q3' => $like] + ($track_members ? ['q4' => $like] : []);
    }
    if ($state['incident'] !== null) { $where[] = 'e.incident_id = :incident'; $params['incident'] = $state['incident']; }
    if ($state['center'] !== null) { $where[] = 'e.center_id = :center'; $params['center'] = $state['center']; }
    $from = " FROM drr_evacuations e INNER JOIN drr_evacuation_centers c ON c.id = e.center_id INNER JOIN drr_records d ON d.id = e.incident_id$joins WHERE " . implode(' AND ', $where);
    $count = $connection->prepare('SELECT COUNT(*)' . $from);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $total_pages = max(1, (int) ceil($total / $per_page));
    $page = max(1, min($total_pages, $state['page']));
    $statement = $connection->prepare("SELECT e.id, e.family_members, " . disaster_evac_persons_sql($connection, 'e') . " AS persons_now, e.arrived_at, e.departed_at, e.archived_at, e.remarks, e.household_id, $family AS family_label, c.name AS center_name, d.reference_no" . $from . ' ORDER BY e.departed_at IS NULL DESC, e.arrived_at DESC, e.id DESC LIMIT :limit OFFSET :offset');
    foreach ($params as $key => $value) $statement->bindValue($key, $value);
    $statement->bindValue('limit', $per_page, PDO::PARAM_INT);
    $statement->bindValue('offset', ($page - 1) * $per_page, PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll();
    $members = $can_view_names ? disaster_checkin_members($connection, array_column($rows, 'id')) : [];
    if ($track_members) {
        $guest_where = [$status_where('g')];
        $guest_params = [];
        if ($state['q'] !== '') { $guest_where[] = '(g.full_name LIKE :gq1 OR g.home_address LIKE :gq2 OR g.remarks LIKE :gq3)'; $guest_params += ['gq1' => $like, 'gq2' => $like, 'gq3' => $like]; }
        if ($state['incident'] !== null) { $guest_where[] = 'g.incident_id = :incident'; $guest_params['incident'] = $state['incident']; }
        if ($state['center'] !== null) { $guest_where[] = 'g.center_id = :center'; $guest_params['center'] = $state['center']; }
        $statement = $connection->prepare('SELECT g.*, c.name AS center_name, d.reference_no FROM drr_evacuee_guests g INNER JOIN drr_evacuation_centers c ON c.id = g.center_id INNER JOIN drr_records d ON d.id = g.incident_id WHERE ' . implode(' AND ', $guest_where) . ' ORDER BY g.departed_at IS NULL DESC, g.arrived_at DESC, g.id DESC LIMIT 200');
        $statement->execute($guest_params);
        $guests = $statement->fetchAll();
    }
    if ($state['incident'] !== null && $can_view_names) {
        foreach (disaster_open_incidents($connection) as $open_incident) {
            if ((int) $open_incident['id'] !== $state['incident']) continue;
            $not_evacuated = disaster_not_evacuated($connection, $state['incident']) + ['incident' => disaster_incident_label($open_incident)];
        }
    }
    $centers = $connection->query("SELECT id, name, capacity, status FROM drr_evacuation_centers WHERE archived_at IS NULL ORDER BY FIELD(status, 'open', 'full', 'standby', 'closed'), name")->fetchAll();
    $occupancy = disaster_center_occupancy($connection);
}
$query = static function (array $changes = []) use ($state, $page): string {
    $values = array_merge($state, ['page' => $page], $changes);
    if ((int) $values['page'] <= 1) $values['page'] = '';
    return http_build_query(array_filter($values, static fn ($v): bool => $v !== null && $v !== ''));
};
$url = static fn (array $changes = []): string => 'disaster_evacuation.php' . (($q = $query($changes)) !== '' ? '?' . $q : '');
$return = $query();
$filtered = $state['q'] !== '' || $state['incident'] !== null || $state['center'] !== null || $state['status'] !== '';
$first = $total === 0 ? 0 : ($page - 1) * $per_page + 1;
$last = min($total, $page * $per_page);

// Check-out / removal button for a family (kind '') or a non-resident evacuee (kind 'guest').
$action_form = static function (array $row, string $action, string $kind = '') use ($return): string {
    $checkout = $action === 'checkout';
    $name = $kind === 'guest' ? (string) $row['full_name'] : (string) $row['family_label'];
    $who = $kind === 'guest' ? 'this evacuee' : 'this family';
    return '<form method="post" action="disaster_evac_action.php" class="doc-action-form">' . csrf_field()
        . '<input type="hidden" name="id" value="' . e((string) $row['id']) . '"><input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="return" value="' . e($return) . '">' . ($kind === 'guest' ? '<input type="hidden" name="kind" value="guest">' : '')
        . '<button class="btn btn-sm ' . ($checkout ? 'btn-outline-primary' : 'btn-outline-danger') . '" type="submit" data-form-confirm="custom" data-dialog-heading="' . ($checkout ? 'Check out ' . $who . '?' : 'Remove this check-in?') . '" data-dialog-message="' . e($checkout ? $name . ($kind === 'guest' ? '' : ' (everyone still in the center)') . ' will be recorded as leaving ' . $row['center_name'] . ' now.' : 'Use this only for an entry made by mistake. ' . $name . ' will be removed from ' . $row['center_name'] . '. The entry is kept in the archive.') . '" data-dialog-confirm="' . ($checkout ? 'Check Out' : 'Remove') . '" data-dialog-dismiss="Cancel"' . ($checkout ? '' : ' data-dialog-danger="true"') . '>' . ($checkout ? ($kind === 'guest' ? 'Check Out' : 'Check Out All') : 'Remove') . '</button></form>';
};
$status_cell = static fn (array $row): string => $row['archived_at'] !== null ? '<span class="resident-status resident-status-inactive">Removed</span>' : ($row['departed_at'] === null ? '<span class="resident-status resident-status-moved">In center</span>' : '<span class="resident-status resident-status-active">Departed</span><span class="drr-sub drr-muted">' . e(disaster_format_datetime($row['departed_at'])) . '</span>');
$actions = static fn (array $row): string => $can_manage && $row['archived_at'] === null ? '<div class="management-actions drr-actions">' . ($row['departed_at'] === null ? $action_form($row, 'checkout') : '') . $action_form($row, 'archive') . '</div>' : '';
$guest_actions = static fn (array $row): string => $can_manage && $row['archived_at'] === null ? '<div class="management-actions drr-actions">' . ($row['departed_at'] === null ? $action_form($row, 'checkout', 'guest') : '') . $action_form($row, 'archive', 'guest') . '</div>' : '';
// "3" persons, or "2 of 3" while some members have already left.
$persons_cell = static fn (array $row): string => $row['departed_at'] === null && (int) $row['persons_now'] < (int) $row['family_members'] ? e($row['persons_now'] . ' of ' . $row['family_members']) . '<span class="drr-sub drr-muted">still in center</span>' : e((string) $row['family_members']);
// The family's members (who came, age, groups, who already left), with "Check Out Selected" while 2+ are inside.
$members_block = static function (array $row) use ($members, $can_manage, $return, $track_members): string {
    $list = $members[(int) $row['id']] ?? [];
    if ($list === []) return $track_members && $row['household_id'] ? '<span class="drr-sub drr-muted">Members not recorded (checked in before members were listed)</span>' : '';
    $inside = array_values(array_filter($list, static fn (array $member): bool => $member['member_departed_at'] === null));
    $html = '<details class="drr-members"><summary>' . e(count($list) . ' member' . (count($list) === 1 ? '' : 's')) . '</summary><ul>';
    foreach ($list as $member) $html .= '<li><span><strong>' . e(residents_full_name($member)) . '</strong> <span class="drr-muted">' . e(disaster_age_label($member['birth_date'])) . '</span> ' . disaster_group_badges($member['groups']) . '</span>' . ($member['member_departed_at'] !== null ? '<span class="drr-muted">Left ' . e(disaster_format_datetime($member['member_departed_at'])) . '</span>' : '') . '</li>';
    $html .= '</ul>';
    if ($can_manage && $row['archived_at'] === null && $row['departed_at'] === null && count($inside) > 1) {
        $html .= '<form method="post" action="disaster_evac_action.php" class="drr-member-checkout">' . csrf_field() . '<input type="hidden" name="id" value="' . e((string) $row['id']) . '"><input type="hidden" name="action" value="checkout_members"><input type="hidden" name="return" value="' . e($return) . '">'
            . '<span class="drr-muted">Leaving now:</span>';
        foreach ($inside as $member) $html .= '<label class="form-check"><input class="form-check-input" type="checkbox" name="member_ids[]" value="' . e((string) $member['id']) . '"> ' . e(residents_full_name($member)) . '</label>';
        $html .= '<button class="btn btn-sm btn-outline-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Check out the ticked members?" data-dialog-message="' . e('Only the ticked members of ' . $row['family_label'] . ' will be recorded as leaving ' . $row['center_name'] . ' now. The others stay checked in.') . '" data-dialog-confirm="Check Out Selected" data-dialog-dismiss="Cancel">Check Out Selected</button></form>';
    }
    return $html . '</details>';
};

$render_results = static function () use ($rows, $guests, $not_evacuated, $centers, $occupancy, $total, $first, $last, $page, $total_pages, $url, $filtered, $status_cell, $actions, $guest_actions, $persons_cell, $members_block, $state, $track_members, $can_view_names): void {
    $in_centers = array_sum(array_column($occupancy, 'persons')); ?>
    <div class="drr-occupancy" role="list" aria-label="Evacuees per center">
        <?php foreach ($centers as $center):
            $persons = $occupancy[(int) $center['id']]['persons'] ?? 0;
            $families = $occupancy[(int) $center['id']]['families'] ?? 0;
            $guest_count = $occupancy[(int) $center['id']]['guests'] ?? 0;
            $percent = min(100, (int) round($persons / max(1, (int) $center['capacity']) * 100)); ?>
            <?php // Each center card shows the evacuees there (the Center filter); the chosen one again shows every center.
            $chosen = $state['center'] === (int) $center['id']; ?>
            <div class="drr-occupancy-item" role="listitem"><a class="drr-occupancy-card<?= $chosen ? ' is-active' : '' ?>" href="<?= e($url(['center' => $chosen ? null : (int) $center['id'], 'page' => 1])) ?>" data-drr-center-filter="<?= $chosen ? '' : e((string) $center['id']) ?>" aria-label="<?= e(($chosen ? 'Show the evacuees of every center' : 'Show the evacuees at ' . $center['name'])) ?>"<?= $chosen ? ' aria-current="true"' : '' ?>>
                <div class="drr-occupancy-top"><strong><?= e($center['name']) ?></strong><?= disaster_center_status_badge(disaster_center_effective_status($center, $persons)) ?></div>
                <div class="drr-occupancy-bar<?= $percent >= 100 ? ' is-full' : ($percent >= 80 ? ' is-high' : '') ?>" role="progressbar" aria-valuemin="0" aria-valuemax="<?= e((string) $center['capacity']) ?>" aria-valuenow="<?= e((string) $persons) ?>"><span style="width: <?= e((string) $percent) ?>%"></span></div>
                <p><strong><?= e(number_format($persons)) ?></strong> of <?= e(number_format((int) $center['capacity'])) ?> persons · <?= e((string) $families) ?> famil<?= $families === 1 ? 'y' : 'ies' ?><?= $guest_count > 0 ? ' · ' . e((string) $guest_count) . ' non-resident' . ($guest_count === 1 ? '' : 's') : '' ?></p>
                <span class="drr-occupancy-link" aria-hidden="true"><?= $chosen ? 'Showing this center · click to show all' : 'See who is here' ?></span>
            </a></div>
        <?php endforeach; ?>
        <?php if ($centers === []): ?><div class="dashboard-empty-state">No evacuation centers yet. Add them in the Evacuation Centers tab.</div><?php endif; ?>
    </div>
    <p class="activity-history-meta"><strong><?= e(number_format($in_centers)) ?></strong> evacuee<?= $in_centers === 1 ? '' : 's' ?> in centers now.<?= $total > 0 ? ' Showing ' . e((string) $first) . '–' . e((string) $last) . ' of ' . e((string) $total) . ' family check-in' . ($total === 1 ? '' : 's') . '.' : '' ?></p>
    <?php if ($rows === []): ?>
        <div class="dashboard-empty-state"><?= $filtered ? 'No matching check-ins found.' : 'No families are checked in. Select Check In Family when evacuees arrive.' ?></div>
    <?php else: ?>
        <div class="resident-table-wrap">
            <table class="resident-table drr-table">
                <thead><tr><th scope="col">Family</th><th scope="col">Persons</th><th scope="col">Center</th><th scope="col">Incident</th><th scope="col">Arrived</th><th scope="col">Status</th><th scope="col" class="drr-actions-head">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td class="resident-name"><?= e((string) $row['family_label']) ?><span class="drr-sub drr-muted"><?= $row['household_id'] ? 'Household' : 'Individual' ?><?= $row['remarks'] ? ' · ' . e($row['remarks']) : '' ?></span><?= $members_block($row) ?></td>
                        <td><?= $persons_cell($row) ?></td>
                        <td><?= e($row['center_name']) ?></td>
                        <td class="drr-nowrap"><?= e($row['reference_no']) ?></td>
                        <td class="drr-nowrap"><?= e(disaster_format_datetime($row['arrived_at'])) ?></td>
                        <td><?= $status_cell($row) ?></td>
                        <td><?= $actions($row) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <ul class="resident-cards">
            <?php foreach ($rows as $row): ?>
                <li class="resident-card">
                    <div class="resident-card-top"><strong><?= e((string) $row['family_label']) ?></strong><?= $status_cell($row) ?></div>
                    <p><?= $persons_cell($row) ?> person<?= (int) $row['family_members'] === 1 ? '' : 's' ?> · <?= e($row['center_name']) ?> · <?= e($row['reference_no']) ?></p>
                    <p>Arrived <?= e(disaster_format_datetime($row['arrived_at'])) ?></p>
                    <?= $members_block($row) ?>
                    <?= $actions($row) ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($total_pages > 1): ?>
            <nav class="activity-pagination" aria-label="Check-ins pagination">
                <?php if ($page > 1): ?><a class="activity-page-btn" href="<?= e($url(['page' => $page - 1])) ?>" data-live-page>&larr; Previous</a><?php else: ?><span class="activity-page-btn is-disabled" aria-disabled="true">&larr; Previous</span><?php endif; ?>
                <span class="activity-page-info">Page <?= e((string) $page) ?> of <?= e((string) $total_pages) ?></span>
                <?php if ($page < $total_pages): ?><a class="activity-page-btn" href="<?= e($url(['page' => $page + 1])) ?>" data-live-page>Next &rarr;</a><?php else: ?><span class="activity-page-btn is-disabled" aria-disabled="true">Next &rarr;</span><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($track_members && $guests !== []): ?>
        <h2 class="drr-section-title">Non-resident evacuees</h2>
        <div class="resident-table-wrap">
            <table class="resident-table drr-table">
                <thead><tr><th scope="col">Evacuee</th><th scope="col">From</th><th scope="col">Persons</th><th scope="col">Center</th><th scope="col">Arrived</th><th scope="col">Status</th><th scope="col" class="drr-actions-head">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($guests as $guest): ?>
                    <tr>
                        <td class="resident-name"><?= e($guest['full_name']) ?><span class="drr-sub drr-muted"><?= e(implode(' · ', array_filter([$guest['sex'] ? residents_sex_labels()[$guest['sex']] ?? '' : '', $guest['age'] !== null ? $guest['age'] . ' yrs' : '', $guest['reference_no']]))) ?><?= $guest['remarks'] ? ' · ' . e($guest['remarks']) : '' ?></span><?= $guest['contact_number'] ? '<span class="drr-sub">' . disaster_mobile_link($guest['contact_number']) . '</span>' : '' ?></td>
                        <td><?= e($guest['home_address']) ?></td>
                        <td><?= e((string) (1 + (int) $guest['companions'])) ?><?= (int) $guest['companions'] > 0 ? '<span class="drr-sub drr-muted">with ' . e((string) $guest['companions']) . ' companion' . ((int) $guest['companions'] === 1 ? '' : 's') . '</span>' : '' ?></td>
                        <td><?= e($guest['center_name']) ?></td>
                        <td class="drr-nowrap"><?= e(disaster_format_datetime($guest['arrived_at'])) ?></td>
                        <td><?= $status_cell($guest) ?></td>
                        <td><?= $guest_actions($guest) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <ul class="resident-cards">
            <?php foreach ($guests as $guest): ?>
                <li class="resident-card">
                    <div class="resident-card-top"><strong><?= e($guest['full_name']) ?></strong><?= $status_cell($guest) ?></div>
                    <p><?= e($guest['home_address']) ?> · <?= e((string) (1 + (int) $guest['companions'])) ?> person<?= (int) $guest['companions'] === 0 ? '' : 's' ?> · <?= e($guest['center_name']) ?></p>
                    <p>Arrived <?= e(disaster_format_datetime($guest['arrived_at'])) ?><?= $guest['contact_number'] ? ' · ' . disaster_mobile_link($guest['contact_number']) : '' ?></p>
                    <?= $guest_actions($guest) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($can_view_names && $not_evacuated !== null): ?>
        <section class="drr-not-evacuated" aria-labelledby="drr-not-evacuated-title">
        <h2 class="drr-section-title" id="drr-not-evacuated-title">Not yet evacuated <span class="drr-section-sub"><?= e($not_evacuated['incident']) ?></span></h2>
        <?php if ($not_evacuated['puroks'] === []): ?>
            <p class="activity-history-meta">This incident has no Purok among its affected areas<?= $not_evacuated['places'] !== [] ? ' (only ' . e(implode(', ', $not_evacuated['places'])) . ')' : '' ?>, so no residents can be listed.</p>
        <?php else: ?>
            <p class="activity-history-meta"><strong><?= e(number_format($not_evacuated['total'])) ?></strong> resident<?= $not_evacuated['total'] === 1 ? '' : 's' ?> of <?= e(implode(', ', $not_evacuated['puroks'])) ?> not checked in for this incident. Vulnerable residents first: this is the list for the rescue team.<?= $not_evacuated['places'] !== [] ? ' Places (' . e(implode(', ', $not_evacuated['places'])) . ') have no residents of their own.' : '' ?></p>
            <?php if ($not_evacuated['rows'] === []): ?>
                <div class="dashboard-empty-state">Everyone in the affected Puroks has been checked in.</div>
            <?php else: ?>
                <div class="resident-table-wrap">
                    <table class="resident-table drr-table">
                        <thead><tr><th scope="col">Resident</th><th scope="col">Age</th><th scope="col">Group</th><th scope="col">Purok</th><th scope="col">Household / Address</th><th scope="col">Contact</th></tr></thead>
                        <tbody>
                        <?php foreach ($not_evacuated['rows'] as $resident): ?>
                            <tr>
                                <td class="resident-name"><?= e(residents_full_name($resident)) ?></td>
                                <td class="drr-nowrap"><?= e(disaster_age_label($resident['birth_date'])) ?></td>
                                <td><span class="drr-group-cell"><?= disaster_group_badges($resident['groups']) ?></span></td>
                                <td class="drr-nowrap"><?= e(residents_purok_label((string) $resident['purok'])) ?></td>
                                <td><?= e($resident['household_no'] ?: 'No household') ?><span class="drr-sub drr-muted"><?= e(residents_collapse((string) $resident['address'])) ?></span></td>
                                <td><?= $resident['contact_number'] ? disaster_mobile_link($resident['contact_number']) : '<span class="activity-detail-muted">—</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <ul class="resident-cards">
                    <?php foreach ($not_evacuated['rows'] as $resident): ?>
                        <li class="resident-card">
                            <div class="resident-card-top"><strong><?= e(residents_full_name($resident)) ?></strong><span class="drr-group-cell"><?= disaster_group_badges($resident['groups']) ?></span></div>
                            <p><?= e(disaster_age_label($resident['birth_date'])) ?> · <?= e(residents_purok_label((string) $resident['purok'])) ?> · <?= e($resident['household_no'] ?: 'No household') ?></p>
                            <?php if ($resident['contact_number']): ?><p><?= disaster_mobile_link($resident['contact_number']) ?></p><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($not_evacuated['total'] > count($not_evacuated['rows'])): ?><p class="activity-history-meta">Showing the first <?= e((string) count($not_evacuated['rows'])) ?>.</p><?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
        </section>
    <?php endif;
};
if ($ready && live_search_is_request()) live_search_respond($render_results);

$incidents = $ready ? disaster_all_incidents($connection) : [];
$all_centers = $ready ? $connection->query('SELECT id, name, archived_at FROM drr_evacuation_centers ORDER BY name')->fetchAll() : [];
$incident_query = $state['incident'] !== null ? '?incident=' . $state['incident'] : '';
$page_title = 'Evacuation'; $active_page = 'disaster';
$page_styles = ['assets/css/disaster.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading">
        <div><h1>Disaster Management</h1><p>Families in evacuation centers, against each center's capacity.</p></div>
        <?php if ($ready): ?><div class="resident-detail-actions"><?php if ($can_manage): ?><a class="btn btn-primary announcements-new-btn" href="disaster_checkin.php<?= e($incident_query) ?>">Check In Family</a><?php if ($track_members): ?><a class="btn btn-light resident-action-btn" href="disaster_guest_form.php<?= e($incident_query) ?>">Add Non-resident</a><?php endif; ?><?php endif; ?><a class="btn btn-light resident-action-btn" href="disaster_logbook_print.php<?= e($incident_query) ?>" target="_blank" rel="noopener">Print Logbook</a></div><?php endif; ?>
    </div>
    <?= disaster_tabs('evacuation') ?>
    <?php if ($success = flash('disaster_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('disaster_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">Evacuation tracking needs its database tables before families can be checked in. No records have been changed.</div>
    <?php else: ?>
        <section class="dashboard-panel resident-list-panel">
            <form class="resident-filters drr-filters" method="get" action="disaster_evacuation.php" data-live-search data-live-target="#drr-evac-results">
                <div class="resident-filter-group resident-filter-search"><label class="activity-filter-label" for="evac-search">Search</label><input class="activity-filter-input" type="search" id="evac-search" name="q" value="<?= e($state['q']) ?>" maxlength="100" placeholder="Family, member, household no. or remarks" autocomplete="off" data-live-query></div>
                <div class="resident-filter-group"><label class="activity-filter-label" for="evac-incident">Incident</label><select class="activity-filter-select" id="evac-incident" name="incident"><option value="">All</option><?php foreach ($incidents as $incident): ?><option value="<?= e((string) $incident['id']) ?>" <?= $state['incident'] === (int) $incident['id'] ? 'selected' : '' ?>><?= e(disaster_incident_label($incident)) ?></option><?php endforeach; ?></select></div>
                <div class="resident-filter-group"><label class="activity-filter-label" for="evac-center">Center</label><select class="activity-filter-select" id="evac-center" name="center"><option value="">All</option><?php foreach ($all_centers as $center): ?><option value="<?= e((string) $center['id']) ?>" <?= $state['center'] === (int) $center['id'] ? 'selected' : '' ?>><?= e($center['name']) ?><?= $center['archived_at'] !== null ? ' (archived)' : '' ?></option><?php endforeach; ?></select></div>
                <div class="resident-filter-group"><label class="activity-filter-label" for="evac-status">Show</label><select class="activity-filter-select" id="evac-status" name="status"><option value="">In centers now</option><option value="departed" <?= $state['status'] === 'departed' ? 'selected' : '' ?>>Departed</option><option value="archived" <?= $state['status'] === 'archived' ? 'selected' : '' ?>>Removed entries</option></select></div>
                <div class="activity-filter-actions"><button class="btn btn-primary btn-sm" type="submit" data-live-submit>Apply</button><a class="btn btn-outline-secondary btn-sm" href="disaster_evacuation.php" data-live-reset>Reset</a></div>
            </form>
            <div id="drr-evac-results" class="live-search-results"><?php $render_results(); ?></div>
        </section>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
