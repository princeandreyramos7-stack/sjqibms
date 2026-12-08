<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster_prep.php';
disaster_require_manage();
$connection = db();

// Saves the BDRRMC settings box on BDRRMC & Hotlines: the EO / Resolution number and date that created the BDRRMC,
// and the Chairperson (Punong Barangay). All three are optional; an empty field clears the value. POST only, with CSRF.
$return = (string) ($_POST['return'] ?? '');
$back = 'disaster_contacts.php' . (preg_match('/^[A-Za-z0-9_=&%+.\-]{1,300}$/', $return) ? '?' . $return : '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('disaster_contacts.php');
if (!disaster_bdrrmc_ready($connection)) { flash('disaster_error', 'BDRRMC settings can be saved after the database update 20261206_drr_bdrrmc.sql is imported. No records have been changed.'); redirect($back); }
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) { flash('disaster_error', 'Your session expired. Please try again.'); redirect($back); }

$values = [
    'bdrrmc_order_no' => residents_collapse((string) ($_POST['bdrrmc_order_no'] ?? '')),
    'bdrrmc_order_date' => trim((string) ($_POST['bdrrmc_order_date'] ?? '')),
    'bdrrmc_chairperson' => residents_collapse((string) ($_POST['bdrrmc_chairperson'] ?? '')),
];
$errors = [];
if (mb_strlen($values['bdrrmc_order_no']) > 100) $errors[] = 'Keep the EO / Resolution number to 100 characters.';
if ($values['bdrrmc_order_date'] !== '') {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $values['bdrrmc_order_date']);
    if (!$date || $date->format('Y-m-d') !== $values['bdrrmc_order_date'] || $values['bdrrmc_order_date'] > date('Y-m-d')) $errors[] = 'Enter a valid date issued, not later than today.';
}
if ($error = disaster_person_name_error($values['bdrrmc_chairperson'], false, 'Chairperson\'s name')) $errors[] = $error;
if ($errors !== []) { flash('disaster_error', 'The BDRRMC settings were not saved. ' . implode(' ', $errors)); redirect($back); }

try {
    $connection->beginTransaction();
    $current = disaster_bdrrmc_settings($connection);
    $changed = array_values(array_filter(array_keys($values), static fn (string $key): bool => $values[$key] !== $current[$key]));
    if ($changed !== []) {
        $save = $connection->prepare('INSERT INTO drr_settings (setting_key, setting_value, updated_by) VALUES (:setting_key, :setting_value, :user) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)');
        foreach ($changed as $key) $save->execute(['setting_key' => $key, 'setting_value' => $values[$key] !== '' ? $values[$key] : null, 'user' => current_user()['id']]);
        residents_audit($connection, 'disaster', 0, 'disaster_bdrrmc_settings_updated', ['changed_fields' => $changed, 'order_no' => $values['bdrrmc_order_no'], 'order_date' => $values['bdrrmc_order_date'], 'chairperson' => $values['bdrrmc_chairperson']]);
    }
    $connection->commit();
    flash('disaster_success', $changed === [] ? 'No changes were made to the BDRRMC settings.' : 'The BDRRMC settings were saved.');
} catch (PDOException) {
    if ($connection->inTransaction()) $connection->rollBack();
    flash('disaster_error', 'The BDRRMC settings could not be saved. No changes were made.');
}
redirect($back);
