<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/residents.php';
require_once __DIR__ . '/includes/accounts.php';
residents_require_manage();
$connection = db();

// Create Login Account: gives a resident who was registered without one (a child who has grown up, someone who now has
// an email) a Resident Portal account, exactly as Add Resident does when "Create a login account" is ticked. Only for an
// Active or Pending resident with no linked account. POST + CSRF; the resident is locked and checked again before saving.
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$resident = $id ? residents_find($connection, (int) $id) : null;
if (!$resident) { http_response_code(404); exit('Resident not found.'); }
$view_url = 'resident_view.php?id=' . $resident['id'];
$blocked = $resident['user_id'] !== null
    ? 'This resident already has a login account. Manage it in User Management.'
    : (!in_array($resident['status'], ['active', 'pending'], true) ? 'A login account can be created only for an Active or Pending resident. This resident is ' . strtolower(residents_status_labels()[$resident['status']] ?? $resident['status']) . '.' : null);
if ($blocked !== null) { flash('resident_error', $blocked); redirect($view_url); }

$values = ['email' => '', 'new_password' => '', 'confirm_password' => ''];
$errors = [];
$form_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $values = ['email' => trim((string) ($_POST['email'] ?? '')), 'new_password' => (string) ($_POST['new_password'] ?? ''), 'confirm_password' => (string) ($_POST['confirm_password'] ?? '')];
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please review the form and submit again.';
    $errors = residents_account_errors($connection, $values, [$resident['first_name'], $resident['last_name']]);
    if ($form_error === null && $errors === []) {
        try {
            $connection->beginTransaction();
            $locked = residents_find($connection, (int) $id, true);
            if (!$locked || $locked['user_id'] !== null || !in_array($locked['status'], ['active', 'pending'], true)) throw new RuntimeException('This resident was changed after you opened the form (an account was linked or the status changed). No account was created.');
            residents_create_account($connection, (int) $id, residents_full_name($locked), $values['email'], $values['new_password']);
            $connection->commit();
            flash('resident_success', 'A login account was created for ' . residents_full_name($locked) . '. They choose a new password at first sign-in.');
            redirect($view_url);
        } catch (RuntimeException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = $exception->getCode() === '23000' ? 'This email address was used by another account at the same moment. Enter another email.' : 'The account could not be created. No changes were made.';
        }
    }
}
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback d-block">' . e($errors[$field]) . '</div>' : '';
$page_title = 'Create Login Account'; $active_page = 'residents';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="<?= e($view_url) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true"><span aria-hidden="true">&larr;</span> Back</a>
    <div class="page-heading"><div><span class="eyebrow">Resident #<?= e((string) $resident['id']) ?></span><h1>Create Login Account</h1><p><?= e(residents_full_name($resident)) ?> · <?= residents_status_badge($resident['status']) ?></p></div></div>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post">
        <?= csrf_field() ?>
        <fieldset class="resident-section">
            <legend>Login Account</legend>
            <p class="resident-static">The email and password are used to sign in to the Resident Portal. The resident is asked to choose a new password at first sign-in.</p>
            <div class="resident-grid">
                <div class="resident-grid-full"><label class="form-label" for="email">Email address <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('email') ?>" type="email" id="email" name="email" maxlength="190" value="<?= e($values['email']) ?>" required autocomplete="off"><div class="form-text">Used to sign in. Must be unique across all accounts.</div><?= $field_error('email') ?></div>
                <div><label class="form-label" for="new_password">Password <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('new_password') ?>" type="password" id="new_password" name="new_password" minlength="<?= ACCOUNTS_PASSWORD_MIN ?>" maxlength="72" required autocomplete="new-password"><div class="form-text"><?= e(accounts_password_rules_text()) ?></div><?= $field_error('new_password') ?></div>
                <div><label class="form-label" for="confirm_password">Confirm password <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('confirm_password') ?>" type="password" id="confirm_password" name="confirm_password" minlength="<?= ACCOUNTS_PASSWORD_MIN ?>" maxlength="72" required autocomplete="new-password"><?= $field_error('confirm_password') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Create login account?" data-dialog-message="<?= e(residents_full_name($resident)) ?> will be able to sign in to the Resident Portal with this email. The creation is recorded in the Audit Logs." data-dialog-confirm="Create Account">Create Account</button>
            <a class="btn btn-light" href="<?= e($view_url) ?>" data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave this form? Any unsaved changes will be lost." data-dialog-confirm="Discard Changes" data-dialog-danger="true">Cancel</a>
        </div>
    </form>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
