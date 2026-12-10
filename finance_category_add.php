<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
// "Add a new category" on the Record Collection / Record Disbursement form (Treasurer only): adds an Income or Expense
// category without leaving the form, and returns it so the form can select it. Same rules as the Categories page:
// 2 to 80 characters, one name per category across Income and Expense, never deleted. If the name is already an active
// category of the same type, that one is returned instead of a duplicate.
finance_require('categories');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
};
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf_token($_POST['csrf_token'] ?? null)) $respond(400, ['error' => 'Your session expired. Reload the page and try again.']);
$connection = db();
if (!finance_ready($connection)) $respond(503, ['error' => 'Financial Management needs its database tables first.']);
$type = (string) ($_POST['type'] ?? '');
if (!array_key_exists($type, finance_types())) $respond(422, ['error' => 'Select Income or Expense.']);
$name = residents_collapse((string) ($_POST['name'] ?? ''));
if (($error = finance_category_name_error($name)) !== null) $respond(422, ['error' => $error]);

$existing = $connection->prepare('SELECT id, name, type, is_active, is_allotment FROM finance_categories WHERE name = :name LIMIT 1');
$existing->execute(['name' => $name]);
$found = $existing->fetch();
if ($found) {
    $label = finance_types()[$found['type']] ?? $found['type'];
    if ($found['type'] !== $type) $respond(409, ['error' => '"' . $found['name'] . '" is already an ' . $label . ' category. Use a different name.']);
    if ((int) $found['is_active'] !== 1) $respond(409, ['error' => '"' . $found['name'] . '" already exists but is inactive. Reactivate it on the Categories page.']);
    $respond(200, ['id' => (int) $found['id'], 'name' => $found['name'], 'allotment' => (int) $found['is_allotment'], 'existing' => true]);
}
try {
    $id = finance_category_create($connection, $name, $type);
} catch (PDOException $exception) {
    $respond(($exception->errorInfo[1] ?? 0) === 1062 ? 409 : 500, ['error' => ($exception->errorInfo[1] ?? 0) === 1062 ? 'A category with this name already exists.' : 'The category could not be added. No changes were made.']);
}
$respond(201, ['id' => $id, 'name' => $name, 'allotment' => 0, 'existing' => false]);
