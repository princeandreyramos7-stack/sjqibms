<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_prep.php';
require_once __DIR__ . '/includes/live_search.php';
disaster_require_view();
$can_manage = disaster_can_manage();   // Secretary views only (Health Workers, the Treasurer and residents use Disaster Info)
$connection = db();
$ready = disaster_prep_ready($connection);
$v2 = $ready && disaster_bdrrmc_ready($connection);   // thematic areas, positions, trainings and BDRRMC settings

// BDRRMC members and emergency hotlines, on one page. Members are grouped: Chairperson and Vice Chairperson first,
// then by thematic area (members saved before the thematic area existed are listed last, under "Thematic area not
// set"). Search, thematic area, role and Archived filters.
$state = ['q' => mb_substr(residents_collapse((string) ($_GET['q'] ?? '')), 0, 100), 'area' => (string) ($_GET['area'] ?? ''), 'role' => (string) ($_GET['role'] ?? ''), 'archived' => (string) ($_GET['archived'] ?? '') === '1'];
if (!array_key_exists($state['role'], disaster_member_roles())) $state['role'] = '';
if (!$v2 || ($state['area'] !== 'not_set' && !array_key_exists($state['area'], disaster_thematic_areas()))) $state['area'] = '';
$members_only = $state['role'] !== '' || $state['area'] !== '';   // a member filter hides the hotlines
$members = [];
$hotlines = [];
if ($ready) {
    $where = [$state['archived'] ? 'archived_at IS NOT NULL' : 'archived_at IS NULL'];
    $params = [];
    if ($state['q'] !== '') {
        $like = '%' . addcslashes($state['q'], '%_\\') . '%';
        $where[] = '(name LIKE :q1 OR position LIKE :q2 OR contact_number LIKE :q3 OR notes LIKE :q4' . ($v2 ? ' OR trainings LIKE :q5' : '') . ')';
        $params += ['q1' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like] + ($v2 ? ['q5' => $like] : []);
    }
    $member_where = $where;
    $member_params = $params;
    if ($state['role'] !== '') { $member_where[] = 'member_role = :role'; $member_params['role'] = $state['role']; }
    if ($state['area'] === 'not_set') $member_where[] = 'thematic_area IS NULL';
    elseif ($state['area'] !== '') { $member_where[] = 'thematic_area = :area'; $member_params['area'] = $state['area']; }
    $order = $v2 ? disaster_field_order('bdrrmc_position', disaster_bdrrmc_positions()) . ', ' . disaster_field_order('member_role', disaster_member_roles()) . ', name' : disaster_field_order('member_role', disaster_member_roles()) . ', name';
    $statement = $connection->prepare("SELECT * FROM drr_contacts WHERE contact_type = 'member' AND " . implode(' AND ', $member_where) . ' ORDER BY ' . $order);
    $statement->execute($member_params);
    $members = $statement->fetchAll();
    if (!$members_only) {
        $statement = $connection->prepare("SELECT * FROM drr_contacts WHERE contact_type = 'hotline' AND " . implode(' AND ', $where) . ' ORDER BY ' . disaster_field_order('hotline_category', disaster_hotline_categories()) . ', name');
        $statement->execute($params);
        $hotlines = $statement->fetchAll();
    }
}
// Member groups, in list order: Chairperson & Vice Chairperson, then each thematic area, then "not set".
$groups = [];
if ($v2) {
    foreach ($members as $member) {
        $key = in_array($member['bdrrmc_position'], ['chairperson', 'vice_chairperson'], true) ? 'leaders' : ($member['thematic_area'] ?? 'not_set');
        $groups[$key][] = $member;
    }
    $group_labels = ['leaders' => 'Chairperson & Vice Chairperson'] + disaster_thematic_areas() + ['not_set' => 'Thematic area not set'];
    $groups = array_filter(array_replace(array_fill_keys(array_keys($group_labels), []), $groups));
}
$settings = $v2 ? disaster_bdrrmc_settings($connection) : null;
$suggested_chair = $v2 && $settings['bdrrmc_chairperson'] === '' ? disaster_punong_barangay($connection) : '';
$return = http_build_query(array_filter(['q' => $state['q'], 'area' => $state['area'], 'role' => $state['role'], 'archived' => $state['archived'] ? '1' : ''], static fn ($v): bool => $v !== ''));
$filtered = $state['q'] !== '' || $state['role'] !== '' || $state['area'] !== '' || $state['archived'];

$archive_button = static function (array $row) use ($return): string {
    $archived = $row['archived_at'] !== null;
    return '<form method="post" action="disaster_prep_action.php" class="doc-action-form">' . csrf_field()
        . '<input type="hidden" name="kind" value="contact"><input type="hidden" name="id" value="' . e((string) $row['id']) . '"><input type="hidden" name="action" value="' . ($archived ? 'restore' : 'archive') . '"><input type="hidden" name="return" value="' . e($return) . '">'
        . '<button class="btn btn-sm ' . ($archived ? 'btn-outline-primary' : 'btn-outline-danger') . '" type="submit" data-form-confirm="custom" data-dialog-heading="' . ($archived ? 'Restore this contact?' : 'Archive this contact?') . '" data-dialog-message="' . e($archived ? $row['name'] . ' will appear in the list again.' : $row['name'] . ' will be hidden from the list. The record is kept and can be restored.') . '" data-dialog-confirm="' . ($archived ? 'Restore' : 'Archive') . '" data-dialog-dismiss="Cancel"' . ($archived ? '' : ' data-dialog-danger="true"') . '>' . ($archived ? 'Restore' : 'Archive') . '</button></form>';
};
$actions = static fn (array $row): string => '<div class="management-actions drr-actions">' . (!$can_manage ? '' : ($row['archived_at'] === null ? '<a class="btn btn-sm btn-outline-primary" href="disaster_contact_form.php?id=' . e((string) $row['id']) . '">Edit</a>' : '') . $archive_button($row)) . '</div>';
$numbers = static fn (array $row): string => '<a class="activity-detail-link drr-nowrap" href="tel:' . e(preg_replace('/[^0-9+]/', '', $row['contact_number']) ?? '') . '">' . e($row['contact_number']) . '</a>' . ($row['alternate_number'] ? '<span class="drr-sub drr-muted">Alt: ' . e($row['alternate_number']) . '</span>' : '');

// Member columns (v2): Name (designation, link, trainings) | Position (and thematic area in the leaders group) | Role / Team.
$member_name = static function (array $row) use ($v2): string {
    $html = e($row['name']);
    if ($row['archived_at'] !== null) $html .= '<span class="drr-sub"><span class="resident-status resident-status-inactive">Archived</span></span>';
    if ($row['position']) $html .= '<span class="drr-sub drr-muted">' . e($row['position']) . '</span>';
    if ($v2 && $row['trainings']) $html .= '<span class="drr-sub drr-muted">Trainings: ' . e($row['trainings']) . '</span>';
    if ($row['notes']) $html .= '<span class="drr-sub drr-muted">' . e($row['notes']) . '</span>';
    return $html;
};
$member_position = static fn (array $row, bool $with_area): string => '<strong>' . e(disaster_bdrrmc_positions()[$row['bdrrmc_position'] ?? ''] ?? 'Member') . '</strong>'
    . ($with_area ? '<span class="drr-sub drr-muted">' . e(disaster_thematic_areas()[$row['thematic_area'] ?? ''] ?? 'Thematic area not set') . '</span>' : '');

$render_table = static function (array $rows, string $kind, bool $with_area = false) use ($actions, $numbers, $v2, $member_name, $member_position): void {
    $member = $kind === 'member';
    $roles = disaster_member_roles();
    $categories = disaster_hotline_categories(); ?>
    <div class="resident-table-wrap">
        <table class="resident-table drr-table">
            <?php if ($member && $v2): ?>
                <thead><tr><th scope="col">Name</th><th scope="col">Position</th><th scope="col">Role / Team</th><th scope="col">Contact Number</th><th scope="col" class="drr-actions-head">Actions</th></tr></thead>
            <?php else: ?>
                <thead><tr><th scope="col"><?= $member ? 'Name' : 'Office / Hotline' ?></th><th scope="col"><?= $member ? 'Role' : 'Category' ?></th><th scope="col"><?= $member ? 'Position' : 'Notes' ?></th><th scope="col">Contact Number</th><th scope="col" class="drr-actions-head">Actions</th></tr></thead>
            <?php endif; ?>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <?php if ($member && $v2): ?>
                        <td class="resident-name"><?= $member_name($row) ?></td>
                        <td><?= $member_position($row, $with_area) ?></td>
                        <td><?= e($roles[$row['member_role']] ?? '') ?></td>
                    <?php else: ?>
                        <td class="resident-name"><?= e($row['name']) ?><?= $row['archived_at'] !== null ? '<span class="drr-sub"><span class="resident-status resident-status-inactive">Archived</span></span>' : '' ?></td>
                        <td><?= e($member ? ($roles[$row['member_role']] ?? '') : ($categories[$row['hotline_category']] ?? '')) ?></td>
                        <td><?= e((string) ($member ? $row['position'] : $row['notes'])) ?><?= $member && $row['notes'] ? '<span class="drr-sub drr-muted">' . e($row['notes']) . '</span>' : '' ?></td>
                    <?php endif; ?>
                    <td><?= $numbers($row) ?></td>
                    <td><?= $actions($row) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <ul class="resident-cards">
        <?php foreach ($rows as $row): ?>
            <li class="resident-card">
                <?php if ($member && $v2): ?>
                    <div class="resident-card-top"><strong><?= e($row['name']) ?></strong><span class="drr-muted"><?= e(disaster_bdrrmc_positions()[$row['bdrrmc_position'] ?? ''] ?? 'Member') ?></span></div>
                    <p><?= e($roles[$row['member_role']] ?? '') ?><?= $with_area ? ' · ' . e(disaster_thematic_areas()[$row['thematic_area'] ?? ''] ?? 'Thematic area not set') : '' ?><?= $row['position'] ? ' · ' . e($row['position']) : '' ?></p>
                    <?php if ($row['trainings']): ?><p class="drr-muted">Trainings: <?= e($row['trainings']) ?></p><?php endif; ?>
                <?php else: ?>
                    <div class="resident-card-top"><strong><?= e($row['name']) ?></strong><span class="drr-muted"><?= e($member ? ($roles[$row['member_role']] ?? '') : ($categories[$row['hotline_category']] ?? '')) ?></span></div>
                    <?php if ($member ? $row['position'] : $row['notes']): ?><p><?= e((string) ($member ? $row['position'] : $row['notes'])) ?></p><?php endif; ?>
                <?php endif; ?>
                <p><?= $numbers($row) ?></p>
                <?= $actions($row) ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php };

// BDRRMC Settings box: the EO / Resolution that created the BDRRMC and its Chairperson, with a small edit form.
$render_settings = static function () use ($settings, $suggested_chair, $can_manage, $return): void {
    if ($settings === null) return;
    $labels = disaster_bdrrmc_setting_labels();
    $date = $settings['bdrrmc_order_date'] !== '' && ($parsed = date_create($settings['bdrrmc_order_date'])) ? $parsed->format('F j, Y') : '';
 ?>
    <div class="drr-bdrrmc-box">
        <dl class="drr-bdrrmc-facts">
            <div><dt>Organized by</dt><dd><?= $settings['bdrrmc_order_no'] !== '' ? e($settings['bdrrmc_order_no']) . ($date !== '' ? ', ' . e($date) : '') : '<span class="drr-muted">EO / Resolution not recorded yet</span>' ?></dd></div>
            <div><dt>Chairperson</dt><dd><?= $settings['bdrrmc_chairperson'] !== '' ? e($settings['bdrrmc_chairperson']) . ' <span class="drr-muted">(Punong Barangay)</span>' : '<span class="drr-muted">Not recorded yet</span>' ?></dd></div>
        </dl>
        <?php if ($can_manage): ?>
            <details class="drr-bdrrmc-edit">
                <summary class="btn btn-sm btn-outline-primary">BDRRMC Settings</summary>
                <form method="post" action="disaster_bdrrmc_settings.php" class="drr-bdrrmc-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="return" value="<?= e($return) ?>">
                    <div class="resident-grid">
                        <div><label class="form-label" for="bdrrmc_order_no"><?= e($labels['bdrrmc_order_no']) ?></label><input class="form-control" id="bdrrmc_order_no" name="bdrrmc_order_no" maxlength="100" value="<?= e($settings['bdrrmc_order_no']) ?>" placeholder="e.g. EO No. 05, s. 2025" data-summary-label="EO / Resolution No."></div>
                        <div><label class="form-label" for="bdrrmc_order_date"><?= e($labels['bdrrmc_order_date']) ?></label><input class="form-control" type="date" id="bdrrmc_order_date" name="bdrrmc_order_date" value="<?= e($settings['bdrrmc_order_date']) ?>" max="<?= e(date('Y-m-d')) ?>" data-summary-label="Date issued"></div>
                        <div class="resident-grid-full"><label class="form-label" for="bdrrmc_chairperson"><?= e($labels['bdrrmc_chairperson']) ?></label><input class="form-control" id="bdrrmc_chairperson" name="bdrrmc_chairperson" maxlength="150" value="<?= e($settings['bdrrmc_chairperson'] !== '' ? $settings['bdrrmc_chairperson'] : $suggested_chair) ?>" placeholder="e.g. Juan D. Dela Cruz" data-summary-label="Chairperson"><?php if ($suggested_chair !== '' && $settings['bdrrmc_chairperson'] === ''): ?><div class="form-text">Filled in from Officials. Check it, then save.</div><?php endif; ?></div>
                    </div>
                    <div class="form-actions"><button class="btn btn-primary btn-sm" type="submit" data-form-confirm="custom" data-dialog-summary="form" data-dialog-heading="Save the BDRRMC settings?" data-dialog-message="The change will be recorded in the Audit Logs." data-dialog-confirm="Save Settings" data-dialog-dismiss="Cancel">Save Settings</button></div>
                </form>
            </details>
        <?php endif; ?>
    </div>
<?php };

$render_results = static function () use ($members, $hotlines, $filtered, $state, $render_table, $v2, $groups, $render_settings, $members_only): void {
    $group_labels = ['leaders' => 'Chairperson & Vice Chairperson'] + disaster_thematic_areas() + ['not_set' => 'Thematic area not set']; ?>
    <section class="drr-section">
        <h2 class="drr-section-title">BDRRMC Members <span class="drr-count"><?= e((string) count($members)) ?></span></h2>
        <?php $render_settings(); ?>
        <?php if ($members === []): ?>
            <div class="dashboard-empty-state"><?= $filtered ? 'No matching members found.' : 'No BDRRMC members yet. The BDRRMC is required by RA 10121. Add the Chairperson first.' ?></div>
        <?php elseif ($v2): foreach ($groups as $key => $rows): ?>
            <h3 class="drr-member-group"><?= e($group_labels[$key]) ?> <span class="drr-count"><?= e((string) count($rows)) ?></span></h3>
            <?php $render_table($rows, 'member', $key === 'leaders'); ?>
        <?php endforeach; else: $render_table($members, 'member'); endif; ?>
    </section>
    <?php if (!$members_only): ?>
        <section class="drr-section">
            <h2 class="drr-section-title">Emergency Hotlines <span class="drr-count"><?= e((string) count($hotlines)) ?></span></h2>
            <?php if ($hotlines === []): ?><div class="dashboard-empty-state"><?= $filtered ? 'No matching hotlines found.' : 'No hotlines yet. Add MDRRMO, BFP, PNP, hospitals and other emergency numbers.' ?></div><?php else: $render_table($hotlines, 'hotline'); endif; ?>
        </section>
    <?php endif;
};
if ($ready && live_search_is_request()) live_search_respond($render_results);

$page_title = 'Members & Hotlines'; $active_page = 'disaster';
$page_styles = ['assets/css/disaster.css'];
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
    <div class="page-heading">
        <div><h1>Disaster Management</h1><p>BDRRMC members and emergency contact numbers.</p></div>
        <?php if ($ready): ?><div class="resident-detail-actions"><?php if ($can_manage): ?><a class="btn btn-primary announcements-new-btn" href="disaster_contact_form.php">Add Contact</a><?php endif; ?><a class="btn btn-light resident-action-btn" href="disaster_hotlines_print.php" target="_blank" rel="noopener">Print Hotlines Poster</a></div><?php endif; ?>
    </div>
    <?= disaster_tabs('contacts') ?>
    <?php if ($success = flash('disaster_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($failure = flash('disaster_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status">Members and hotlines need their database table before they can be recorded. No records have been changed.</div>
    <?php else: ?>
        <section class="dashboard-panel resident-list-panel">
            <form class="resident-filters drr-filters" method="get" action="disaster_contacts.php" data-live-search data-live-target="#drr-contact-results">
                <div class="resident-filter-group resident-filter-search"><label class="activity-filter-label" for="contact-search">Search</label><input class="activity-filter-input" type="search" id="contact-search" name="q" value="<?= e($state['q']) ?>" maxlength="100" placeholder="Name, position or number" autocomplete="off" data-live-query></div>
                <?php if ($v2): ?><div class="resident-filter-group"><label class="activity-filter-label" for="contact-area">Thematic Area</label><select class="activity-filter-select" id="contact-area" name="area"><option value="">All (members and hotlines)</option><?php foreach (disaster_thematic_areas() + ['not_set' => 'Not set'] as $value => $label): ?><option value="<?= e($value) ?>" <?= $state['area'] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div><?php endif; ?>
                <div class="resident-filter-group"><label class="activity-filter-label" for="contact-role">Member Role</label><select class="activity-filter-select" id="contact-role" name="role"><option value="">All (members and hotlines)</option><?php foreach (disaster_member_roles() as $value => $label): ?><option value="<?= e($value) ?>" <?= $state['role'] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="resident-filter-group"><label class="activity-filter-label" for="contact-archived">Show</label><select class="activity-filter-select" id="contact-archived" name="archived"><option value="">Current</option><option value="1" <?= $state['archived'] ? 'selected' : '' ?>>Archived</option></select></div>
                <div class="activity-filter-actions"><button class="btn btn-primary btn-sm" type="submit" data-live-submit>Apply</button><a class="btn btn-outline-secondary btn-sm" href="disaster_contacts.php" data-live-reset>Reset</a></div>
            </form>
            <div id="drr-contact-results" class="live-search-results"><?php $render_results(); ?></div>
        </section>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
