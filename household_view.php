<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/households.php';
households_require_view();
$connection = db();
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$household = $id ? households_find($connection, $id) : null;
if (!$household || !residents_in_scope($connection, $household['purok'])) { http_response_code(404); exit('Household not found.'); }   // safeguard for Health Workers (assigned Puroks only)
$members = residents_household_members($connection, $id);
$timeline = households_membership_timeline($connection, $id);
$head_id = $household['household_head_resident_id'] ? (int) $household['household_head_resident_id'] : null;
$active_members = (int) $household['active_members'];
$can_manage = households_can_manage();
// Resident Details links follow the Residents module permission, which is checked again on that page.
$can_view_residents = residents_can_view();
$resident_link = static fn (array $row, int $resident_id): string => $can_view_residents ? '<a class="activity-detail-link" href="resident_view.php?id=' . e((string) $resident_id) . '">' . e(residents_full_name($row)) . '</a>' : e(residents_full_name($row));
$not_recorded = '<span class="activity-detail-muted">Not recorded</span>';
$lifecycle = residents_household_lifecycle_ready($connection);
$closed = households_is_closed($household);
$same_address = households_same_address($connection, $household);
// Close Household: only once nobody but (at most) the head still lives there; the head must first be transferred or
// moved out when others remain.
// Membership history tabs: Current (still living here) and Historical (left, with the reason).
$history_tab = ($_GET['history'] ?? '') === 'past' ? 'past' : 'current';
$history_current = array_values(array_filter($timeline, static fn (array $entry): bool => $entry['left_at'] === null));
usort($history_current, static fn (array $a, array $b): int => ((int) $b['resident_id'] === $head_id) <=> ((int) $a['resident_id'] === $head_id));   // head first
$history_past = array_reverse(array_values(array_filter($timeline, static fn (array $entry): bool => $entry['left_at'] !== null)));   // most recent first
$others = $head_id === null ? $active_members : count(array_filter($members, static fn (array $m): bool => (int) $m['id'] !== $head_id));
$page_title = 'Household Details'; $active_page = 'households';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<?php if ($success = flash('household_success')): ?><div class="announcement-flash" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($failure = flash('household_error')): ?><div class="dashboard-status warning" role="alert"><?= e($failure) ?></div><?php endif; ?>
<article class="dashboard-panel resident-detail">
    <div class="page-heading">
        <div>
            <a class="announcement-back" href="households.php"><span aria-hidden="true">&larr;</span> Back</a>
            <span class="eyebrow">Household</span>
            <h1><?= e($household['household_no']) ?></h1>
            <p><?= $closed ? households_closed_badge() : households_occupancy_badge($active_members) ?> <span class="resident-detail-meta">Registered <?= e(residents_format_date($household['created_at'])) ?></span></p>
        </div>
        <?php if ($can_manage && $closed): ?>
            <div class="resident-detail-actions">
                <form method="post" action="household_close.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $household['id']) ?>"><input type="hidden" name="action" value="reopen"><button class="btn btn-light resident-action-btn" type="submit" data-form-confirm="custom" data-dialog-heading="Reopen this household?" data-dialog-message="<?= e('Household ' . $household['household_no'] . ' will take members again. Its history is unchanged.') ?>" data-dialog-confirm="Reopen" data-dialog-dismiss="Cancel">Reopen Household</button></form>
            </div>
        <?php elseif ($can_manage): ?>
            <div class="resident-detail-actions">
                <a class="btn btn-light resident-action-btn" href="household_manage.php?id=<?= e((string) $household['id']) ?>#set-head">Transfer Head Role</a>
                <a class="btn btn-light resident-action-btn" href="household_form.php?id=<?= e((string) $household['id']) ?>">Edit Household</a>
                <?php if ($lifecycle): ?><form method="post" action="household_close.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $household['id']) ?>"><input type="hidden" name="action" value="close"><input type="hidden" name="reason" value=""><button class="btn btn-outline-secondary" type="submit" data-form-confirm="custom" data-dialog-heading="Close this household?" data-dialog-message="<?= e($others > 0 ? 'Household ' . $household['household_no'] . ' still has ' . $others . ' other member' . ($others === 1 ? '' : 's') . '. Move them to another household (or transfer the head role) first.' : 'Household ' . $household['household_no'] . ' will be closed: kept with its history and records, but no longer offered for new members, relief or evacuation.' . ($head_id ? ' The head\'s membership ends today.' : '')) ?>" data-dialog-confirm="Close Household" data-dialog-dismiss="Cancel" data-dialog-reason="Reason (for example: head deceased, family moved away)"<?= $others > 0 ? ' data-dialog-blocked="Move the other members out first."' : '' ?>>Close Household</button></form><?php endif; ?>
                <form method="post" action="household_delete.php" class="doc-action-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e((string) $household['id']) ?>"><input type="hidden" name="return" value="view">
                    <?php if (($delete_reason = households_delete_block_reason($connection, $household)) === null): ?>
                        <button class="btn btn-outline-danger" type="submit" data-form-confirm="custom" data-dialog-heading="Delete this household?" data-dialog-message="<?= e('Household ' . $household['household_no'] . ' has no members or records. It will be removed; the deletion is kept in the audit log.') ?>" data-dialog-confirm="Delete Household" data-dialog-dismiss="Cancel" data-dialog-danger="true">Delete</button>
                    <?php else: ?>
                        <?= households_delete_blocked_button($household, $delete_reason, 'btn btn-outline-danger') ?>
                    <?php endif; ?>
                </form>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($closed): ?><div class="dashboard-status warning" role="status">Closed on <?= e(residents_format_date($household['closed_at'])) ?><?= !empty($household['closed_by_name']) ? ' by ' . e($household['closed_by_name']) : '' ?><?= $household['closed_reason'] ? ': ' . e($household['closed_reason']) : '' ?>. It is kept with its history and records, and is no longer offered for new members, relief or evacuation.</div>
    <?php elseif (!$head_id): ?><div class="dashboard-status warning" role="status">This household has no household head yet.<?= $can_manage ? ($members === [] ? ' Add members first, then set the household head.' : ' Use Transfer Head Role to choose one of its members.') : '' ?></div><?php endif; ?>

    <div class="resident-detail-grid">
        <section class="resident-detail-section">
            <h2>Household Information</h2>
            <?php $detail = static fn (string $key): string => isset($household[$key]) && $household[$key] !== null && $household[$key] !== '' ? e((string) $household[$key]) : $not_recorded; ?>
            <dl class="activity-detail-list">
                <div><dt>Household number</dt><dd><?= e($household['household_no']) ?></dd></div>
                <div><dt>Purok</dt><dd><?= e(residents_purok_label($household['purok'])) ?></dd></div>
                <div><dt>Address</dt><dd class="resident-wrap"><?= nl2br(e($household['address'])) ?></dd></div>
                <?php if (array_key_exists('house_no', $household)): ?>
                    <div><dt>House number</dt><dd><?= $detail('house_no') ?></dd></div>
                <?php endif; ?>
                <div><dt>Housing type</dt><dd><?= $household['housing_type'] ? e($household['housing_type']) : $not_recorded ?></dd></div>
                <?php if (array_key_exists('house_ownership', $household)): ?>
                    <div><dt>House ownership</dt><dd><?= $detail('house_ownership') ?></dd></div>
                <?php endif; ?>
            </dl>
        </section>
        <section class="resident-detail-section">
            <h2>Occupancy</h2>
            <dl class="activity-detail-list">
                <div><dt>Household head</dt><dd><?= $head_id ? $resident_link($household, $head_id) : '<span class="activity-detail-muted">No designated Household Head.</span>' ?></dd></div>
                <div><dt>Household size</dt><dd><?= e((string) $active_members) ?> <span class="activity-detail-muted">active member<?= $active_members === 1 ? '' : 's' ?>, counted live</span></dd></div>
                <div><dt>Occupancy status</dt><dd><?= $closed ? households_closed_badge() : households_occupancy_badge($active_members) ?></dd></div>
            </dl>
            <?php if ($same_address !== []): ?>
                <h3 class="resident-subheading">Other households at this address</h3>
                <ul class="resident-history"><?php foreach ($same_address as $other): ?><li><strong><a class="activity-detail-link" href="household_view.php?id=<?= e((string) $other['id']) ?>"><?= e($other['household_no']) ?></a></strong><span><?= $other['first_name'] ? 'Head: ' . e(residents_full_name($other)) : 'No head yet' ?> · <?= e((string) $other['active_members']) ?> member<?= (int) $other['active_members'] === 1 ? '' : 's' ?><?= $other['closed_at'] !== null ? ' · Closed' : '' ?></span></li><?php endforeach; ?></ul>
            <?php endif; ?>
        </section>
    </div>

    <section class="resident-detail-section household-members">
        <h2>Current Members</h2>
        <?php if ($members === []): ?>
            <p class="resident-pending">This household has no current members.</p>
        <?php else: ?>
            <div class="resident-table-wrap">
                <table class="resident-table">
                    <thead><tr><th scope="col">Full Name</th><th scope="col">Age</th><th scope="col">Sex</th><th scope="col">Relationship to Head</th><th scope="col">Status</th><th scope="col">Member Since</th></tr></thead>
                    <tbody>
                    <?php foreach ($members as $member): $age = residents_age($member['birth_date']); $is_head = (int) $member['id'] === $head_id; ?>
                        <tr>
                            <td class="resident-name"><?= $resident_link($member, (int) $member['id']) ?></td>
                            <td><?= $age === null ? '<span class="activity-detail-muted">Unknown</span>' : e((string) $age) ?></td>
                            <td><?= e(residents_sex_labels()[$member['sex']] ?? 'Unspecified') ?></td>
                            <td><?= $is_head ? '<strong>Household Head</strong>' : ($member['relationship_to_head'] ? e($member['relationship_to_head']) : $not_recorded) ?></td>
                            <td><?= residents_status_badge($member['status']) ?></td>
                            <td><?= $member['joined_at'] ? e(residents_format_date($member['joined_at'])) : $not_recorded ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <ul class="resident-cards">
                <?php foreach ($members as $member): $age = residents_age($member['birth_date']); $is_head = (int) $member['id'] === $head_id; ?>
                    <li class="resident-card">
                        <div class="resident-card-top"><strong><?= $resident_link($member, (int) $member['id']) ?></strong><?= residents_status_badge($member['status']) ?></div>
                        <p><?= $is_head ? 'Household Head' : e($member['relationship_to_head'] ?? 'Relationship not recorded') ?> · <?= e(residents_sex_labels()[$member['sex']] ?? 'Sex unspecified') ?> · <?= $age === null ? 'Age unknown' : e((string) $age) . ' yrs' ?></p>
                        <p>Member since <?= e($member['joined_at'] ? residents_format_date($member['joined_at']) : 'not recorded') ?></p>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="resident-detail-section">
        <h2 id="membership-history">Household Membership History</h2>
        <p class="resident-static">Relationships are shown as recorded. Every change of Household Head is recorded in the Activity History.</p>
        <?php if ($timeline === []): ?>
            <p class="resident-pending">No membership records exist for this household.</p>
        <?php else: ?>
            <nav class="announcement-tabs page-tabs" aria-label="Membership history" data-tab-switch="history">
                <a class="announcement-tab <?= $history_tab === 'current' ? 'active' : '' ?>" href="household_view.php?id=<?= e((string) $id) ?>#membership-history" data-tab="current" aria-current="<?= $history_tab === 'current' ? 'true' : 'false' ?>">Current (<?= count($history_current) ?>)</a>
                <a class="announcement-tab <?= $history_tab === 'past' ? 'active' : '' ?>" href="household_view.php?id=<?= e((string) $id) ?>&amp;history=past#membership-history" data-tab="past" aria-current="<?= $history_tab === 'past' ? 'true' : 'false' ?>">Historical (<?= count($history_past) ?>)</a>
            </nav>
            <div data-tab-panel="current" <?= $history_tab === 'current' ? '' : 'hidden' ?>>
                <?php if ($history_current === []): ?>
                    <p class="resident-pending">Nobody currently lives in this household.</p>
                <?php else: ?>
                <ol class="household-timeline">
                    <?php foreach ($history_current as $entry): $is_head = (int) $entry['resident_id'] === $head_id; $is_primary = (int) $entry['is_primary'] === 1; ?>
                        <li class="<?= $is_primary ? 'is-current' : '' ?>">
                            <div class="household-timeline-top">
                                <strong><?= $resident_link($entry, (int) $entry['resident_id']) ?></strong>
                                <span class="resident-status <?= $is_primary ? 'resident-status-active' : 'resident-status-inactive' ?>"><?= $is_head ? 'Household Head' : ($is_primary ? 'Current' : 'Secondary') ?></span>
                            </div>
                            <span>Relationship: <?= $is_head ? 'Household Head' : ($entry['relationship_to_head'] ? e($entry['relationship_to_head']) : 'not recorded') ?></span>
                            <span>Joined <?= $entry['joined_at'] ? e(residents_format_date($entry['joined_at'])) : 'date not recorded' ?> · Present</span>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php endif; ?>
            </div>
            <div data-tab-panel="past" <?= $history_tab === 'past' ? '' : 'hidden' ?>>
                <?php if ($history_past === []): ?>
                    <p class="resident-pending">No former members. Members who leave are listed here with the reason.</p>
                <?php else: ?>
                <ol class="household-timeline">
                    <?php foreach ($history_past as $entry): [$reason, $how] = households_leave_reason($entry['left_reason'] ?? null); ?>
                        <li class="is-past">
                            <div class="household-timeline-top">
                                <strong><?= $resident_link($entry, (int) $entry['resident_id']) ?></strong>
                                <span class="resident-status resident-status-inactive"><?= (int) $entry['is_primary'] === 1 ? 'Historical' : 'Historical (secondary)' ?></span>
                            </div>
                            <p class="household-leave-reason"><b>Reason:</b> <?= $reason !== null ? e($reason) : '<span class="activity-detail-muted">Not recorded</span>' ?><?= $how !== null ? ' <small>· ' . e($how) . '</small>' : '' ?></p>
                            <span>Relationship: <?= $entry['relationship_to_head'] ? e($entry['relationship_to_head']) : 'not recorded' ?></span>
                            <span>Joined <?= $entry['joined_at'] ? e(residents_format_date($entry['joined_at'])) : 'date not recorded' ?> · Left <?= e(residents_format_date($entry['left_at'])) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
</article>
<?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
