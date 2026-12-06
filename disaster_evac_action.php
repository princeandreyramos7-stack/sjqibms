<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_response.php';
disaster_require_manage();
$connection = db();

// Check-out and removal of a check-in made by mistake (archived, kept). A family can leave all together (checkout) or
// some members first (checkout_members: the ticked members; the check-in ends when the last one leaves). kind=guest
// does the same for a non-resident evacuee. Leaving frees space: a Full center becomes Open again. POST only, with CSRF.
$return = (string) ($_POST['return'] ?? '');
$back = 'disaster_evacuation.php' . (preg_match('/^[A-Za-z0-9_=&%+.\-]{1,300}$/', $return) ? '?' . $return : '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('disaster_evacuation.php');
if (!disaster_response_ready($connection)) { flash('disaster_error', 'Evacuation tracking needs its database tables first.'); redirect('disaster_evacuation.php'); }
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('disaster_error', 'Your session expired. Please try again.'); redirect($back); }

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$action = (string) ($_POST['action'] ?? '');
$is_guest = (string) ($_POST['kind'] ?? '') === 'guest';
$track_members = disaster_members_ready($connection);
try {
    if ($is_guest && !$track_members) throw new RuntimeException('This action is not available.');
    $connection->beginTransaction();
    $user = current_user()['id'];
    if ($is_guest) {
        $entry = disaster_guest_find($connection, $id, true);
        if ($entry === null) throw new RuntimeException('The check-in no longer exists.');
        if ($entry['archived_at'] !== null) throw new RuntimeException('This check-in was already removed.');
        $center = disaster_center_lock($connection, (int) $entry['center_id']);
        $persons = 1 + (int) $entry['companions'];
        if ($action === 'checkout') {
            if ($entry['departed_at'] !== null) throw new RuntimeException($entry['full_name'] . ' was already checked out.');
            $connection->prepare('UPDATE drr_evacuee_guests SET departed_at = GREATEST(NOW(), arrived_at), updated_by = :user WHERE id = :id')->execute(['user' => $user, 'id' => $id]);
            residents_audit($connection, 'disaster_evacuee_guest', $id, 'disaster_guest_checked_out', ['name' => $entry['full_name'], 'center' => $entry['center_name'], 'persons' => $persons]);
            $message = $entry['full_name'] . ' was checked out of ' . $entry['center_name'] . '.';
        } elseif ($action === 'archive') {
            $connection->prepare('UPDATE drr_evacuee_guests SET archived_at = NOW(), archived_by = :user, updated_by = :updater WHERE id = :id')->execute(['user' => $user, 'updater' => $user, 'id' => $id]);
            residents_audit($connection, 'disaster_evacuee_guest', $id, 'disaster_guest_removed', ['name' => $entry['full_name'], 'center' => $entry['center_name']]);
            $message = 'The check-in of ' . $entry['full_name'] . ' was removed. It is kept under "Removed entries".';
        } else {
            throw new RuntimeException('This action is not available.');
        }
    } else {
        $entry = disaster_evacuation_find($connection, $id, true);
        if ($entry === null) throw new RuntimeException('The check-in no longer exists.');
        if ($entry['archived_at'] !== null) throw new RuntimeException('This check-in was already removed.');
        $center = disaster_center_lock($connection, (int) $entry['center_id']);
        if ($action === 'checkout') {
            if ($entry['departed_at'] !== null) throw new RuntimeException('This family was already checked out.');
            $connection->prepare('UPDATE drr_evacuations SET departed_at = GREATEST(NOW(), arrived_at), updated_by = :user WHERE id = :id')->execute(['user' => $user, 'id' => $id]);
            if ($track_members) $connection->prepare('UPDATE drr_evacuee_members SET departed_at = GREATEST(NOW(), :arrived) WHERE evacuation_id = :id AND departed_at IS NULL')->execute(['arrived' => $entry['arrived_at'], 'id' => $id]);
            residents_audit($connection, 'disaster_evacuation', $id, 'disaster_evacuee_checked_out', ['name' => $entry['family_label'], 'center' => $entry['center_name'], 'persons' => (int) $entry['family_members']]);
            $message = $entry['family_label'] . ' was checked out of ' . $entry['center_name'] . '.';
        } elseif ($action === 'checkout_members' && $track_members) {
            // Only members of this check-in who are still in the center can be checked out.
            if ($entry['departed_at'] !== null) throw new RuntimeException('This family was already checked out.');
            $chosen = array_map('intval', is_array($_POST['member_ids'] ?? null) ? $_POST['member_ids'] : []);
            $inside = $connection->prepare('SELECT m.id, m.resident_id, r.first_name, r.middle_name, r.last_name, r.suffix FROM drr_evacuee_members m INNER JOIN residents r ON r.id = m.resident_id WHERE m.evacuation_id = :id AND m.departed_at IS NULL FOR UPDATE');
            $inside->execute(['id' => $id]);
            $inside = $inside->fetchAll();
            $leaving = array_values(array_filter($inside, static fn (array $member): bool => in_array((int) $member['resident_id'], $chosen, true)));
            if ($leaving === []) throw new RuntimeException('Tick the members who are leaving the center.');
            $mark = $connection->prepare('UPDATE drr_evacuee_members SET departed_at = GREATEST(NOW(), :arrived) WHERE id = :id');
            foreach ($leaving as $member) $mark->execute(['arrived' => $entry['arrived_at'], 'id' => $member['id']]);
            $names = implode(', ', array_map('residents_full_name', $leaving));
            $everyone = count($leaving) === count($inside);
            if ($everyone) $connection->prepare('UPDATE drr_evacuations SET departed_at = GREATEST(NOW(), arrived_at), updated_by = :user WHERE id = :id')->execute(['user' => $user, 'id' => $id]);
            else $connection->prepare('UPDATE drr_evacuations SET updated_by = :user WHERE id = :id')->execute(['user' => $user, 'id' => $id]);
            residents_audit($connection, 'disaster_evacuation', $id, $everyone ? 'disaster_evacuee_checked_out' : 'disaster_evacuee_members_checked_out', ['name' => $entry['family_label'], 'center' => $entry['center_name'], 'members' => $names, 'persons' => count($leaving)]);
            $message = $names . ($everyone ? ' checked out. The whole family has now left ' : ' checked out of ') . $entry['center_name'] . '.';
        } elseif ($action === 'archive') {
            $connection->prepare('UPDATE drr_evacuations SET archived_at = NOW(), archived_by = :user, updated_by = :updater WHERE id = :id')->execute(['user' => $user, 'updater' => $user, 'id' => $id]);
            residents_audit($connection, 'disaster_evacuation', $id, 'disaster_evacuee_removed', ['name' => $entry['family_label'], 'center' => $entry['center_name']]);
            $message = 'The check-in of ' . $entry['family_label'] . ' was removed. It is kept under "Removed entries".';
        } else {
            throw new RuntimeException('This action is not available.');
        }
    }
    $status = $center && $center['archived_at'] === null ? disaster_apply_capacity_rule($connection, $center) : null;
    $connection->commit();
    flash('disaster_success', $message . ($status === 'open' ? ' ' . $center['name'] . ' is Open again.' : ''));
} catch (PDOException) {
    if ($connection->inTransaction()) $connection->rollBack();
    flash('disaster_error', 'The check-in could not be updated. No changes were made.');
} catch (RuntimeException $exception) {
    if ($connection->inTransaction()) $connection->rollBack();
    flash('disaster_error', $exception->getMessage());
}
redirect($back);
