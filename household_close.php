<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/households.php';
households_require_manage();
$connection = db();

// Close / Reopen a household (archive, never delete). A household is closed once nobody but (at most) its head still
// lives there (for example the head of a one-person household died or moved away): the head's membership ends today
// with the reason, the head designation is cleared, and the household keeps its number, history and every Relief,
// Disaster and document record. Closed households take no new members and are not offered for relief or evacuation.
// Reopen makes it take members again. POST + CSRF; the household is locked and checked again.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('households.php');
$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$back = 'household_view.php?id=' . $id;
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('household_error', 'Your session expired. Please try again.'); redirect($back); }
if (!residents_household_lifecycle_ready($connection)) { flash('household_error', 'Closing households needs the database update 20261208_households_lifecycle_profile.sql. No changes were made.'); redirect($back); }
$action = (string) ($_POST['action'] ?? '');
try {
    $connection->beginTransaction();
    $household = households_find($connection, $id, true);
    if ($household === null) throw new RuntimeException('The household no longer exists.');
    if ($action === 'close') {
        if (households_is_closed($household)) throw new RuntimeException('Household ' . $household['household_no'] . ' is already closed.');
        $reason = residents_collapse((string) ($_POST['reason'] ?? ''));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) throw new RuntimeException('Enter the reason for closing the household (5 to 500 characters).');
        $head = $household['household_head_resident_id'] !== null ? (int) $household['household_head_resident_id'] : null;
        $members = $connection->prepare('SELECT resident_id FROM resident_households WHERE household_id = :id AND is_primary = 1 AND left_at IS NULL FOR UPDATE');
        $members->execute(['id' => $id]);
        $current = array_map('intval', $members->fetchAll(PDO::FETCH_COLUMN));
        $others = array_values(array_filter($current, static fn (int $resident): bool => $resident !== $head));
        if ($others !== []) throw new RuntimeException('Household ' . $household['household_no'] . ' still has ' . count($others) . ' other member' . (count($others) === 1 ? '' : 's') . '. Move them to another household (or transfer the head role) before closing it.');
        $closed_member = null;
        if ($head !== null && in_array($head, $current, true)) { residents_close_membership($connection, $head, date('Y-m-d'), 'Household closed'); $closed_member = $head; }
        $connection->prepare('UPDATE households SET household_head_resident_id = NULL, closed_at = NOW(), closed_by = :user, closed_reason = :reason WHERE id = :id')->execute(['user' => current_user()['id'], 'reason' => $reason, 'id' => $id]);
        residents_audit($connection, 'household', $id, 'household_closed', ['household_no' => $household['household_no'], 'reason' => $reason, 'head_membership_closed' => $closed_member]);
        $message = 'Household ' . $household['household_no'] . ' was closed. Its history and records are kept.';
    } elseif ($action === 'reopen') {
        if (!households_is_closed($household)) throw new RuntimeException('Household ' . $household['household_no'] . ' is not closed.');
        $connection->prepare('UPDATE households SET closed_at = NULL, closed_by = NULL, closed_reason = NULL WHERE id = :id')->execute(['id' => $id]);
        residents_audit($connection, 'household', $id, 'household_reopened', ['household_no' => $household['household_no'], 'closed_reason' => $household['closed_reason']]);
        $message = 'Household ' . $household['household_no'] . ' was reopened. Add members and set the household head.';
    } else {
        throw new RuntimeException('This action is not available.');
    }
    $connection->commit();
    flash('household_success', $message);
} catch (PDOException) { // before RuntimeException: PDOException extends it, and its message must never reach the user
    if ($connection->inTransaction()) $connection->rollBack();
    flash('household_error', 'The household could not be changed. No changes were made.');
} catch (RuntimeException $exception) {
    if ($connection->inTransaction()) $connection->rollBack();
    flash('household_error', $exception->getMessage());
}
redirect($back);
