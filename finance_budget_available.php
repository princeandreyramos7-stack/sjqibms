<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/finance.php';
// Available budget of one expense category for one year (Treasurer, on the Record / Edit Disbursement form), so the
// form can show it while the amount is typed. Same figures as the budget warning on save (finance_budget_position()).
// ?category=ID&year=YYYY[&exclude=ID of the disbursement being edited]. Read only.
require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
};
if (!finance_can('create') && !finance_can('edit')) $respond(403, ['error' => 'Access denied.']);
$connection = db();
if (!finance_ready($connection)) $respond(503, ['error' => 'Financial Management needs its database tables first.']);
$category_id = filter_var($_GET['category'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$exclude = filter_var($_GET['exclude'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0;
$category = $category_id ? finance_category($connection, $category_id) : null;
if ($category === null || $category['type'] !== 'expense' || !$year) $respond(422, ['error' => 'Select an expense category and a date.']);
$position = finance_budget_position($connection, (int) $category_id, (int) $year, (int) $exclude);
if ($position === null) $respond(200, ['tracked' => false]);
$respond(200, [
    'tracked' => true,
    'category' => $category['name'],
    'year' => (int) $year,
    'approved_label' => finance_budget_lock_ready($connection) ? 'approved ' : '',
    'has_budget' => $position['has_budget'],
    'appropriated' => $position['appropriated'],
    'released' => $position['released'],
    'awaiting' => $position['awaiting'],
    'available' => $position['available'],
]);
