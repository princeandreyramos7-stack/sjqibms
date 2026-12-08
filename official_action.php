<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/officials.php';
officials_require_manage();
$connection = db();

// Archive / Restore a barangay official, or archive every official whose term has ended. POST + CSRF; each record is
// locked and checked again. Archiving keeps the record (Former officials) and sets the status to Inactive so hearings,
// Disaster and Health no longer offer the person; Restore puts the previous status back. Nothing is deleted.
$return = (string) ($_POST['return'] ?? '');
$back = 'officials.php' . (preg_match('/^[A-Za-z0-9_=&%+.\-]{1,200}$/', $return) ? '?' . $return : '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('officials.php');
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('official_error', 'Your session expired. Please try again.'); redirect($back); }
if (!officials_archive_ready($connection)) { flash('official_error', 'Archiving needs the database update 20261207_officials_archive.sql. No records have been changed.'); redirect($back); }

$action = (string) ($_POST['action'] ?? '');
$user = (int) current_user()['id'];
$archive = static function (array $row, string $reason) use ($connection, $user): void {
    $connection->prepare("UPDATE barangay_personnel SET status_before_archive = status, status = 'inactive', archived_at = NOW(), archived_by = :user, archive_reason = :reason WHERE id = :id AND archived_at IS NULL")->execute(['user' => $user, 'reason' => $reason, 'id' => $row['id']]);
    officials_audit($connection, (int) $row['id'], 'personnel_archived', ['name' => $row['full_name'], 'position' => $row['position'], 'term' => officials_term_label($row), 'reason' => $reason]);
};
try {
    $connection->beginTransaction();
    if ($action === 'archive_ended') {
        $rows = $connection->query('SELECT id, full_name, position, service_type, term_start_year, term_end_year FROM barangay_personnel WHERE archived_at IS NULL AND ' . officials_term_ended_sql() . ' FOR UPDATE')->fetchAll();
        if ($rows === []) throw new RuntimeException('No official has an ended term to archive.');
        foreach ($rows as $row) $archive($row, officials_term_ended_reason($row));
        $message = count($rows) . ' official' . (count($rows) === 1 ? '' : 's') . ' with an ended term ' . (count($rows) === 1 ? 'was' : 'were') . ' archived. See them under Show: Former officials.';
    } else {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        $row = officials_find($connection, $id, true);
        if ($row === null) throw new RuntimeException('The official no longer exists.');
        if ($action === 'archive') {
            if ($row['archived_at'] !== null) throw new RuntimeException(officials_display_name($row) . ' is already archived.');
            // A term that has ended needs no explanation; anyone else (resigned, deceased, replaced) needs a reason.
            $reason = residents_collapse((string) ($_POST['reason'] ?? ''));
            if (officials_term_ended($row) && $reason === '') $reason = officials_term_ended_reason($row);
            if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) throw new RuntimeException('Enter why ' . officials_display_name($row) . ' is archived before the end of the term (5 to 500 characters), for example resigned or replaced.');
            $archive($row, $reason);
            $message = officials_display_name($row) . ' was archived and moved to Former officials.';
        } elseif ($action === 'restore') {
            if ($row['archived_at'] === null) throw new RuntimeException(officials_display_name($row) . ' is not archived.');
            $connection->prepare('UPDATE barangay_personnel SET status = COALESCE(status_before_archive, status), archived_at = NULL, archived_by = NULL, archive_reason = NULL, status_before_archive = NULL WHERE id = :id')->execute(['id' => $id]);
            officials_audit($connection, $id, 'personnel_restored', ['name' => $row['full_name'], 'position' => $row['position'], 'archived_reason' => $row['archive_reason']]);
            $message = officials_display_name($row) . ' was restored to the current officials.' . (officials_term_ended($row) ? ' The term is still recorded as ended; update the term years if they serve again.' : '');
        } else {
            throw new RuntimeException('This action is not available.');
        }
    }
    $connection->commit();
    flash('official_success', $message);
} catch (RuntimeException $exception) {
    if ($connection->inTransaction()) $connection->rollBack();
    flash('official_error', $exception->getMessage());
} catch (PDOException) {
    if ($connection->inTransaction()) $connection->rollBack();
    flash('official_error', 'The change could not be saved. No changes were made.');
}
redirect($back);
