<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/disaster.php';
require_once __DIR__ . '/includes/inventory_xlsx.php';   // shared built-in .xlsx writer (read-only use)
disaster_require_view();
$connection = db();
if (!disaster_ready($connection)) { flash('disaster_error', 'Disaster Management needs its database tables first.'); redirect('disaster.php'); }

// Excel (.xlsx) export of the currently filtered DRR records list (same filters and sort as the list, every page).
$state = disaster_list_state($_GET);
$rows = disaster_records_rows($connection, $state);
$columns = [
    ['label' => 'Reference', 'width' => 13, 'type' => 'text'],
    ['label' => 'Activity / Incident', 'width' => 34, 'type' => 'text'],
    ['label' => 'Type', 'width' => 13, 'type' => 'text'],
    ['label' => 'Hazard Type', 'width' => 20, 'type' => 'text'],
    ['label' => 'Affected Areas', 'width' => 30, 'type' => 'text'],
    ['label' => 'Start', 'width' => 17, 'type' => 'text'],
    ['label' => 'End', 'width' => 17, 'type' => 'text'],
    ['label' => 'Status', 'width' => 12, 'type' => 'text'],
    ['label' => 'Handled By', 'width' => 22, 'type' => 'text'],
    ['label' => 'Warning Level', 'width' => 30, 'type' => 'text'],
    ['label' => 'Barangay Action', 'width' => 20, 'type' => 'text'],
    ['label' => 'Affected Families', 'width' => 15, 'type' => 'number'],
    ['label' => 'Affected Persons', 'width' => 15, 'type' => 'number'],
    ['label' => 'Dead', 'width' => 8, 'type' => 'number'],
    ['label' => 'Injured', 'width' => 8, 'type' => 'number'],
    ['label' => 'Missing', 'width' => 8, 'type' => 'number'],
    ['label' => 'What Happened', 'width' => 40, 'type' => 'text'],
    ['label' => 'Actions Taken', 'width' => 40, 'type' => 'text'],
];
$number = static fn ($value): ?int => $value !== null ? (int) $value : null;
$datetime = static fn (?string $value): ?string => $value ? (str_ends_with($value, '00:00:00') ? substr($value, 0, 10) : substr($value, 0, 16)) : null;
$data = array_map(static fn (array $row): array => [
    $row['reference_no'], $row['title'], disaster_types()[$row['record_type']] ?? '', $row['hazard_type'] ? (disaster_record_hazards()[$row['hazard_type']] ?? '') : null,
    $row['area_names'], $datetime($row['started_at']), $datetime($row['ended_at']),
    $row['archived_at'] !== null ? 'Archived' : (disaster_statuses()[$row['status']] ?? ''), $row['handled_by_name'],
    $row['warning_level'] ? (disaster_warning_levels()[$row['warning_level']] ?? '') : null,
    $row['record_type'] === 'incident' ? (disaster_barangay_actions()[$row['barangay_action']] ?? '') : null,
    $number($row['affected_families']), $number($row['affected_persons']), $number($row['casualties_dead']), $number($row['casualties_injured']), $number($row['casualties_missing']),
    $row['description'], $row['incident_details'],
], $rows);

$content = inventory_xlsx_build('DRR Records', $columns, $data);
disaster_audit($connection, 0, 'disaster_records_exported', ['format' => 'xlsx', 'rows' => count($rows), 'filters' => disaster_filter_summary($connection, $state)]);
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="sjqibms-drr-records-' . date('Ymd-His') . '.xlsx"');
header('Content-Length: ' . strlen($content));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo $content;
