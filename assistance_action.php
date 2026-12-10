<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/assistance.php';
assistance_require_release();
$connection = db();

// Actions (POST only, with CSRF):
//   * void          — a record is kept as Void with a reason (items of a Given record return to stock). Managers.
//   * mark_given    — Scheduled → Given (items are deducted from stock now; the user is kept as "Released by"). Managers
//                     and the Treasurer (never for Medical or Medicine Assistance).
//   * close_payout  — the payout is closed and its records not claimed become Void with the reason. Managers.
//   * upload_file   — a proof file (signed distribution sheet, signed acknowledgment, photo) for a payout or a record.
//                     Managers and the Treasurer.
//   * archive_file  — a proof file is removed from the list (kept in the archive). Managers.
$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$action = (string) ($_POST['action'] ?? 'void');
// Back to the page the action came from: the Claim List, a payout or a record (only these pages are accepted).
$return = (string) ($_POST['return'] ?? '');
$back = preg_match('/^(assistance_claims\.php(\?[A-Za-z0-9_=&%+.\-]*)?|assistance_payout\.php\?id=\d+|assistance_view\.php\?id=\d+)$/', $return) ? $return : (in_array($action, ['close_payout'], true) && $id ? 'assistance_payout.php?id=' . $id : ($id && in_array($action, ['void', 'mark_given'], true) ? 'assistance_view.php?id=' . $id : 'assistance.php'));
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('assistance.php');
if (!assistance_ready($connection)) { flash('assistance_error', 'Relief & Assistance needs its database update first.'); redirect('assistance.php'); }
// A file larger than the server allows empties the whole form (including the CSRF token).
if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { flash('assistance_error', 'The file is larger than the server allows (10 MB). Upload a smaller photo or scan.'); redirect('assistance.php'); }
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('assistance_error', 'Your session expired. Please try again.'); redirect($back); }
$needs_manage = in_array($action, ['void', 'close_payout', 'archive_file'], true);
$needs_payouts = in_array($action, ['close_payout', 'upload_file', 'archive_file'], true);
if ($needs_manage && !assistance_can_manage()) { http_response_code(403); exit('Access denied.'); }
if ($needs_payouts && !assistance_payouts_ready($connection)) { flash('assistance_error', 'This needs the Relief & Assistance database update (payouts) first.'); redirect($back); }
try {
    $message = match ($action) {
        'void' => assistance_void($connection, $id, (string) ($_POST['reason'] ?? '')),
        'mark_given' => assistance_mark_given($connection, $id, $_POST),
        'close_payout' => assistance_close_payout($connection, $id, (string) ($_POST['reason'] ?? '')),
        'upload_file' => (static function () use ($connection, $id): string {
            $parent = (string) ($_POST['parent'] ?? '') === 'payout' ? 'payout' : 'record';
            if ($parent === 'payout') {
                $payout = assistance_payout_find($connection, $id);
                if ($payout === null || !assistance_payout_visible($payout)) throw new RuntimeException('The payout no longer exists.');
            } else {
                $entry = assistance_find($connection, $id);
                if ($entry === null || !assistance_record_visible($connection, $entry)) throw new RuntimeException('The record no longer exists.');
            }
            return assistance_attach_file($connection, $parent, $id, (array) ($_FILES['proof'] ?? []), (string) ($_POST['kind'] ?? ''), (string) ($_POST['description'] ?? ''));
        })(),
        'archive_file' => (static function () use ($connection, $id): string {
            return assistance_archive_file($connection, $id)['message'];
        })(),
        default => throw new RuntimeException('This action is not available.'),
    };
    flash('assistance_success', $message);
} catch (PDOException) {
    flash('assistance_error', 'The record could not be updated. No changes were made.');
} catch (RuntimeException $exception) {
    flash('assistance_error', $exception->getMessage());
}
redirect($back);
