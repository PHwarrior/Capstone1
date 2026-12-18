<?php
/**
 * CSV exports for the Admin / Dean (opens in Excel).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('admin', 'dean');

$type = input('type');
$to = parse_date(input('to')) ?: today();
$from = parse_date(input('from')) ?: date('Y-m-d', strtotime('-180 days'));

if ($type === 'incidents') {
    $rows = fetch_all(
        "SELECT i.case_no, s.student_no, s.first_name, s.last_name, s.program, s.year_level, vt.code, vt.name AS vt_name, i.severity,
                i.occurred_at, i.offense_number, i.status, u.name AS reporter, i.resolved_at
           FROM incidents i JOIN students s ON s.id = i.student_id JOIN violation_types vt ON vt.id = i.violation_type_id JOIN users u ON u.id = i.reporter_id
          WHERE i.occurred_at >= ? AND i.occurred_at <= ? ORDER BY i.occurred_at",
        [$from . ' 00:00:00', $to . ' 23:59:59']
    );
    $head = ['Case no', 'Student no', 'Student name', 'Program', 'Year', 'Violation code', 'Violation', 'Severity', 'Occurred', 'Offense no', 'Status', 'Reported by', 'Resolved at'];
    $lines = array_map(fn($r) => [$r['case_no'], $r['student_no'], $r['last_name'] . ', ' . $r['first_name'], $r['program'], $r['year_level'], $r['code'], $r['vt_name'],
        SEVERITIES[$r['severity']] ?? $r['severity'], $r['occurred_at'], $r['offense_number'], INCIDENT_STATUS[$r['status']][0] ?? $r['status'], $r['reporter'], $r['resolved_at']], $rows);
    $name = "cases-$from-to-$to";
} elseif ($type === 'students') {
    $rows = fetch_all(
        "SELECT s.student_no, s.first_name, s.last_name, s.program, s.year_level, s.is_flagged, s.clearance_blocked,
                COUNT(i.id) AS total,
                SUM(CASE WHEN i.severity = 'major' THEN 1 ELSE 0 END) AS majors,
                MAX(i.occurred_at) AS last_incident
           FROM students s JOIN incidents i ON i.student_id = s.id AND i.status <> 'dismissed' AND i.occurred_at >= ? AND i.occurred_at <= ?
          GROUP BY s.id, s.student_no, s.first_name, s.last_name, s.program, s.year_level, s.is_flagged, s.clearance_blocked
          ORDER BY total DESC, s.last_name",
        [$from . ' 00:00:00', $to . ' 23:59:59']
    );
    $head = ['Student no', 'Student name', 'Program', 'Year', 'Offenses', 'Major offenses', 'Last incident', 'Flagged', 'Clearance blocked'];
    $lines = array_map(fn($r) => [$r['student_no'], $r['last_name'] . ', ' . $r['first_name'], $r['program'], $r['year_level'], $r['total'], $r['majors'], $r['last_incident'],
        $r['is_flagged'] ? 'Yes' : 'No', $r['clearance_blocked'] ? 'Yes' : 'No'], $rows);
    $name = "student-summary-$from-to-$to";
} else {
    abort(404, 'Unknown export.');
}

audit((int)$user['id'], 'export_' . $type, null, null, "$from to $to, " . count($lines) . ' rows');
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");      // so Excel reads UTF-8 correctly
fputcsv($out, $head);
foreach ($lines as $line) {
    fputcsv($out, array_map('csv_cell', $line));
}
