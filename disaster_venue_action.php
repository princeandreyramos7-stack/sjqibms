<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster.php';
// Removes a building from the Venue suggestions of the DRR record form (Disaster Management managers only). Nothing is
// deleted: the building is deactivated, exactly like Deactivate on Manage Areas, so records that use it keep it and it
// can be turned back on there (or by typing its name again as a Venue). POST + CSRF; answers in JSON so the form the
// user is filling in stays open.
require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$reply = static function (int $status, array $body): never { http_response_code($status); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; };
if (!disaster_can_manage()) $reply(403, ['error' => 'Access denied.']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $reply(405, ['error' => 'Use POST.']);
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) $reply(400, ['error' => 'Your session expired. Reload the page and try again.']);
$connection = db();
if (!disaster_ready($connection)) $reply(409, ['error' => 'Disaster Management needs its database tables first.']);

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$area = $id ? disaster_area($connection, (int) $id) : null;
if ($area === null || $area['area_type'] !== 'place') $reply(404, ['error' => 'That venue was not found. Reload the page.']);
if ((int) $area['is_active'] !== 1) $reply(200, ['ok' => true, 'message' => $area['name'] . ' was already removed from the suggestions.']);

try {
    $connection->beginTransaction();
    $connection->prepare('UPDATE drr_areas SET is_active = 0 WHERE id = :id AND is_active = 1')->execute(['id' => $id]);
    residents_audit($connection, 'disaster_area', (int) $id, 'disaster_area_status_changed', ['name' => $area['name'], 'active' => 'no', 'source' => 'Venue suggestions on a DRR record']);
    $connection->commit();
} catch (PDOException) {
    if ($connection->inTransaction()) $connection->rollBack();
    $reply(500, ['error' => 'The venue could not be removed. No changes were made.']);
}
$reply(200, ['ok' => true, 'message' => $area['name'] . ' was removed from the suggestions. Records that use it keep it.']);
