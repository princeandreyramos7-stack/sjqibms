<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/accounts.php';
require_once __DIR__ . '/includes/admin_gate.php';
accounts_require_admin();
$connection = db();

// Officials Portal access code (the 6-digit code on admin_gate.php): only the System Administrator changes it, with their
// own password. Only a bcrypt hash is saved (system_settings); the code itself is never stored, shown or logged.
$ready = admin_gate_settings_ready($connection);
$errors = [];
$form_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    $code = trim((string) ($_POST['new_code'] ?? ''));
    $errors = admin_gate_code_errors($code, trim((string) ($_POST['confirm_code'] ?? '')));
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $form_error = 'Your session expired. Please try again.';
    elseif (!accounts_verify_admin_password($connection, (string) ($_POST['current_password'] ?? ''))) $errors['current_password'] = 'Your current password is incorrect.';
    if ($form_error === null && $errors === []) {
        try {
            $connection->beginTransaction();
            $self_id = (int) current_user()['id'];
            admin_gate_save_code($connection, $code, $self_id);
            accounts_audit($connection, $self_id, 'admin_gate_code_changed');
            $connection->commit();
            flash('profile_success', 'The Officials Portal access code was changed. Give the new code to the barangay staff privately; the old code no longer works.');
            redirect('profile.php');
        } catch (PDOException) {
            if ($connection->inTransaction()) $connection->rollBack();
            $form_error = 'The access code could not be changed. No changes were made.';
        }
    }
}
$saved = $ready ? admin_gate_saved_code($connection) : null;
$field_class = static fn (string $field): string => isset($errors[$field]) ? ' is-invalid' : '';
$field_error = static fn (string $field): string => isset($errors[$field]) ? '<div class="invalid-feedback">' . e($errors[$field]) . '</div>' : '';
$code_input = static fn (string $name, string $id, string $extra = ''): string => '<input class="form-control' . (isset($errors[$name]) ? ' is-invalid' : '') . '" type="password" id="' . $id . '" name="' . $name . '" inputmode="numeric" pattern="\d{6}" minlength="6" maxlength="6" required autocomplete="off"' . $extra . '>';
$discard = 'data-form-confirm="custom" data-dialog-heading="Discard changes?" data-dialog-message="Are you sure you want to leave? The access code will not be changed." data-dialog-confirm="Discard Changes" data-dialog-dismiss="Continue Editing" data-dialog-danger="true"';
$page_title = 'Change Access Code'; $active_page = '';
require __DIR__ . '/layout/header.php';
?>
<div class="app-shell"><?php require __DIR__ . '/layout/sidebar.php'; ?><div class="app-main"><?php require __DIR__ . '/layout/topbar.php'; ?>
<main class="content">
<section class="dashboard-panel resident-form-panel">
    <a class="announcement-back" href="profile.php" <?= $discard ?>><span aria-hidden="true">&larr;</span> Back to Profile</a>
    <div class="page-heading"><div><h1>Change Access Code</h1><p>The 6-digit code asked on the Officials Portal before the barangay staff login.</p></div></div>
    <?php if (!$ready): ?>
        <div class="dashboard-status warning" role="status"><strong>Not available yet.</strong> Run the database update <code>20261217_system_settings.sql</code> first. Until then, the access code set during the system setup is used.</div>
    <?php else: ?>
    <p class="resident-static">Current code: <?= $saved !== null ? 'changed on ' . e(date('M j, Y g:i A', strtotime((string) $saved['updated_at']))) . ($saved['updated_by_name'] ? ' by ' . e($saved['updated_by_name']) : '') : 'the code set during the system setup' ?>. Every staff member uses the same code, so give the new one to them privately.</p>
    <?php if ($form_error !== null): ?><div class="alert alert-danger" role="alert"><?= e($form_error) ?></div><?php elseif ($errors !== []): ?><div class="alert alert-danger" role="alert">Please correct the highlighted fields.</div><?php endif; ?>
    <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <fieldset class="resident-section">
            <legend>New Access Code</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="new_code">New 6-digit code <span class="resident-required" aria-hidden="true">*</span></label><?= $code_input('new_code', 'new_code', ' aria-describedby="code_rules"') ?><div class="form-text" id="code_rules">Numbers only. Avoid easy codes like 111111 or 123456.</div><?= $field_error('new_code') ?></div>
                <div><label class="form-label" for="confirm_code">Type the new code again <span class="resident-required" aria-hidden="true">*</span></label><?= $code_input('confirm_code', 'confirm_code') ?><?= $field_error('confirm_code') ?></div>
            </div>
            <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="show_code" data-show-code><label class="form-check-label" for="show_code">Show code</label></div>
        </fieldset>
        <fieldset class="resident-section">
            <legend>Confirm Your Identity</legend>
            <div class="resident-grid">
                <div><label class="form-label" for="current_password">Your current password (System Administrator) <span class="resident-required" aria-hidden="true">*</span></label><input class="form-control<?= $field_class('current_password') ?>" type="password" id="current_password" name="current_password" required autocomplete="current-password"><?= $field_error('current_password') ?></div>
            </div>
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" data-form-confirm="custom" data-dialog-heading="Change the access code?" data-dialog-message="The old code stops working right away. Every barangay staff member will need the new code to reach the staff login." data-dialog-confirm="Change Access Code" data-dialog-dismiss="Cancel">Change Access Code</button>
            <a class="btn btn-light" href="profile.php" <?= $discard ?>>Cancel</a>
        </div>
    </form>
    <?php endif; ?>
    <?php require __DIR__ . '/layout/form_confirm_dialog.php'; ?>
</section>
</main>
<script>
(() => {
    // Digits only in the code boxes; "Show code" switches both boxes between hidden and visible.
    document.querySelectorAll('#new_code, #confirm_code').forEach((input) => input.addEventListener('input', () => { const digits = input.value.replace(/\D/g, '').slice(0, 6); if (digits !== input.value) input.value = digits; }));
    const toggle = document.querySelector('[data-show-code]');
    if (toggle) toggle.addEventListener('change', () => document.querySelectorAll('#new_code, #confirm_code').forEach((input) => { input.type = toggle.checked ? 'text' : 'password'; }));
})();
</script>
<?php require __DIR__ . '/layout/footer.php'; ?></div></div>
