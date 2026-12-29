<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/residents.php';
require_once __DIR__ . '/includes/accounts.php';
residents_require_manage();
$connection = db();

// Archive / Restore / Delete a resident (POST + CSRF; the record is locked and checked again).
//   Archive : Inactive, Moved, Deceased or Pending only; not while heading an open household. Ends the current household
//             membership and suspends the linked login account, like Moved / Deceased. Nothing is deleted.
//   Restore : back to the Residents list with the same status. Household and login account are not turned back on.
//   Delete  : System Administrator only, archived residents with no records in any module (residents_delete_blockers()).
$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$view = 'resident_view.php?id=' . $id;
// From the Residents list: go back to the same list (its filters and page) instead of the resident's page.
$return = (string) ($_POST['return'] ?? '');
if (isset($_POST['return']) && preg_match('/^[A-Za-z0-9_=&%+.\-]{0,300}$/', $return)) $view = 'residents.php' . ($return !== '' ? '?' . $return : '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('residents.php');
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('resident_error', 'Your session expired. Please try again.'); redirect($view); }
if (!residents_archive_ready($connection)) { flash('resident_error', 'Archiving needs the database update 20261217_residents_archive.sql. No records have been changed.'); redirect($view); }

$action = (string) ($_POST['action'] ?? '');
$user = (int) current_user()['id'];
$target = $view;
try {
    $connection->beginTransaction();
    $resident = residents_find($connection, $id, true);
    if ($resident === null) throw new RuntimeException('The resident no longer exists.');
    $name = residents_full_name($resident);
    $status_label = residents_status_labels()[$resident['status']] ?? ucfirst((string) $resident['status']);

    if ($action === 'archive') {
        if ($resident['archived_at'] !== null) throw new RuntimeException($name . ' is already archived.');
        if (!in_array($resident['status'], residents_archivable_statuses(), true)) throw new RuntimeException('Only a resident who is Inactive, Moved, Deceased or Pending can be archived. Change the status first (Change Status).');
        if (($headed = residents_headed_household($connection, $id)) !== null) throw new RuntimeException($name . ' is the Household Head of ' . $headed['household_no'] . '. Transfer the head role or close the household first (Households → ' . $headed['household_no'] . ').');
        $reason = residents_collapse((string) ($_POST['reason'] ?? ''));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) throw new RuntimeException('Enter why ' . $name . ' is archived (5 to 500 characters).');
        $details = ['name' => $name, 'status' => $status_label, 'reason' => $reason];
        $details += array_filter(residents_close_membership($connection, $id, date('Y-m-d'), 'Archived'));
        if ($resident['user_id'] !== null) {
            $account = $connection->prepare('SELECT id, name, status FROM users WHERE id = :id FOR UPDATE');
            $account->execute(['id' => $resident['user_id']]);
            $account = $account->fetch();
            if ($account && $account['status'] !== 'suspended') {
                $connection->prepare("UPDATE users SET status = 'suspended' WHERE id = :id")->execute(['id' => $account['id']]);
                accounts_audit($connection, (int) $account['id'], 'account_status_changed', ['name' => $account['name'], 'status_from' => $account['status'], 'status_to' => 'suspended', 'reason' => 'Resident archived']);
                $details['login_account'] = 'suspended';
            }
        }
        $connection->prepare('UPDATE residents SET archived_at = NOW(), archived_by = :user, archive_reason = :reason WHERE id = :id AND archived_at IS NULL')->execute(['user' => $user, 'reason' => $reason, 'id' => $id]);
        residents_audit($connection, 'resident', $id, 'resident_archived', $details);
        $message = $name . ' was archived. See it under Residents → Status: Archived.' . (!empty($details['closed_household_id']) ? ' The household membership was ended.' : '') . (isset($details['login_account']) ? ' The login account was suspended.' : '');
    } elseif ($action === 'restore') {
        if ($resident['archived_at'] === null) throw new RuntimeException($name . ' is not archived.');
        $connection->prepare('UPDATE residents SET archived_at = NULL, archived_by = NULL, archive_reason = NULL WHERE id = :id')->execute(['id' => $id]);
        residents_audit($connection, 'resident', $id, 'resident_restored', ['name' => $name, 'status' => $status_label, 'archived_reason' => $resident['archive_reason']]);
        $message = $name . ' was restored to the Residents list (status: ' . $status_label . '). Assign the household and reactivate the login account separately if needed.';
    } elseif ($action === 'delete') {
        if (!residents_can_delete()) throw new RuntimeException('Only the System Administrator can delete a resident.');
        if ($resident['archived_at'] === null) throw new RuntimeException('Archive ' . $name . ' first. Only an archived resident can be deleted.');
        $blockers = residents_delete_blockers($connection, $id);
        if ($blockers !== []) throw new RuntimeException($name . ' cannot be deleted because of records in ' . residents_join_labels($blockers) . '. The resident stays archived.');
        $confirm = residents_collapse((string) ($_POST['reason'] ?? ''));
        if (mb_strtolower($confirm) !== 'delete') throw new RuntimeException('Type DELETE to confirm the permanent deletion.');
        if ((int) $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resident_sector_members'")->fetchColumn() === 1) {
            $connection->prepare('DELETE FROM resident_sector_members WHERE resident_id = :id')->execute(['id' => $id]);
        }
        // Household membership history goes with the resident (ON DELETE CASCADE); registration applications and household
        // member requests keep their own record without the link (ON DELETE SET NULL).
        $connection->prepare('DELETE FROM residents WHERE id = :id AND archived_at IS NOT NULL')->execute(['id' => $id]);
        residents_audit($connection, 'resident', $id, 'resident_deleted', ['name' => $name, 'birth_date' => $resident['birth_date'], 'purok' => residents_purok_label($resident['purok']), 'status' => $status_label, 'archived_reason' => $resident['archive_reason']]);
        $message = $name . ' was permanently deleted. The name is kept in the Audit Logs.';
        $target = str_starts_with($view, 'residents.php') ? $view : 'residents.php?status=archived';
    } else {
        throw new RuntimeException('This action is not available.');
    }
    $connection->commit();
    flash('resident_success', $message);
} catch (RuntimeException $exception) {
    if ($connection->inTransaction()) $connection->rollBack();
    flash('resident_error', $exception->getMessage());
} catch (PDOException) {
    if ($connection->inTransaction()) $connection->rollBack();
    flash('resident_error', 'The change could not be saved. No changes were made.');
}
redirect($target);
