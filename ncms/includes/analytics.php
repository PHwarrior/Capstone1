<?php
/**
 * Analytics & Reporting module (Admin / Dean): institutional summary and per-student profile stats.
 * Totals are computed in PHP so the same code works on any SQL engine; fine for school-sized data.
 */

function month_buckets(string $from, string $to): array
{
    $buckets = [];
    $d = new DateTime(substr($from, 0, 7) . '-01');
    $end = new DateTime(substr($to, 0, 7) . '-01');
    while ($d <= $end && count($buckets) < 60) {
        $buckets[$d->format('Y-m')] = ['label' => $d->format('M Y'), 'count' => 0];
        $d->modify('+1 month');
    }
    return $buckets;
}

function sanction_compliance_stats(array $sanctions): array
{
    $s = ['on_time' => 0, 'late' => 0, 'missed' => 0, 'pending' => 0, 'submitted' => 0];
    foreach ($sanctions as $x) {
        if ($x['status'] === 'complied') {
            $s[$x['complied_late'] ? 'late' : 'on_time']++;
        } elseif ($x['status'] === 'overdue') {
            $s['missed']++;
        } elseif ($x['status'] === 'pending') {
            $s['pending']++;
        } elseif ($x['status'] === 'submitted') {
            $s['submitted']++;
        }
    }
    $decided = $s['on_time'] + $s['late'] + $s['missed'];
    $s['rate'] = $decided > 0 ? round($s['on_time'] / $decided * 100) : null;   // % of decided sanctions completed on time
    return $s;
}

function analytics_summary(string $from, string $to): array
{
    $incidents = fetch_all(
        "SELECT i.id, i.student_id, i.severity, i.status, i.occurred_at, i.created_at, i.resolved_at, i.is_repeat,
                vt.name AS vt_name, s.program, s.student_no, s.first_name, s.last_name
           FROM incidents i
           JOIN violation_types vt ON vt.id = i.violation_type_id
           JOIN students s ON s.id = i.student_id
          WHERE i.occurred_at >= ? AND i.occurred_at <= ? AND i.status <> 'dismissed'",
        [$from . ' 00:00:00', $to . ' 23:59:59']
    );
    $total = count($incidents);

    $bySeverity = array_fill_keys(array_values(SEVERITIES), 0);
    $byStatus = [];
    foreach (INCIDENT_STATUS as $key => [$label]) {
        if ($key !== 'dismissed') {
            $byStatus[$label] = 0;
        }
    }
    $monthly = month_buckets($from, $to);
    $byType = $byProgram = $perStudent = [];
    $repeat = 0;
    $days = [];

    foreach ($incidents as $i) {
        $bySeverity[SEVERITIES[$i['severity']]]++;
        $byStatus[INCIDENT_STATUS[$i['status']][0]]++;
        $m = substr($i['occurred_at'], 0, 7);
        if (isset($monthly[$m])) {
            $monthly[$m]['count']++;
        }
        $byType[$i['vt_name']] = ($byType[$i['vt_name']] ?? 0) + 1;
        $prog = $i['program'] ?: 'Not specified';
        $byProgram[$prog] = ($byProgram[$prog] ?? 0) + 1;
        $sid = (int)$i['student_id'];
        $perStudent[$sid] ??= ['name' => $i['last_name'] . ', ' . $i['first_name'], 'no' => $i['student_no'], 'program' => $prog, 'count' => 0, 'major' => 0, 'id' => $sid];
        $perStudent[$sid]['count']++;
        if ($i['severity'] === 'major') {
            $perStudent[$sid]['major']++;
        }
        if ($i['is_repeat']) {
            $repeat++;
        }
        if ($i['resolved_at']) {
            $days[] = (strtotime($i['resolved_at']) - strtotime($i['created_at'])) / 86400;
        }
    }
    arsort($byType);
    arsort($byProgram);
    $repeatStudents = array_filter($perStudent, fn($p) => $p['count'] >= 2);
    usort($repeatStudents, fn($a, $b) => [$b['count'], $b['major']] <=> [$a['count'], $a['major']]);

    $sanctions = fetch_all(
        "SELECT sa.status, sa.complied_late FROM sanctions sa JOIN incidents i ON i.id = sa.incident_id
          WHERE i.occurred_at >= ? AND i.occurred_at <= ? AND i.status <> 'dismissed' AND sa.status <> 'cancelled'",
        [$from . ' 00:00:00', $to . ' 23:59:59']
    );

    return [
        'from' => $from, 'to' => $to,
        'total' => $total,
        'students' => count($perStudent),
        'by_severity' => $bySeverity,
        'by_status' => $byStatus,
        'monthly' => $monthly,
        'by_type' => array_slice($byType, 0, 10, true),
        'by_program' => array_slice($byProgram, 0, 10, true),
        'repeat_students' => array_slice($repeatStudents, 0, 10),
        'repeat_rate' => $total ? round($repeat / $total * 100) : 0,
        'avg_days_to_resolve' => $days ? round(array_sum($days) / count($days), 1) : null,
        'compliance' => sanction_compliance_stats($sanctions),
        'open_cases' => (int)fetch_val("SELECT COUNT(*) FROM incidents WHERE status IN ('pending_counseling', 'awaiting_compliance', 'unresolved_hold')"),
        'flagged_now' => (int)fetch_val('SELECT COUNT(*) FROM students WHERE is_flagged = 1'),
        'blocked_now' => (int)fetch_val('SELECT COUNT(*) FROM students WHERE clearance_blocked = 1'),
    ];
}

/** Individual student profile: history, compliance record, behavioural trend (last 12 months). */
function student_profile_data(int $studentId): array
{
    $incidents = fetch_all(
        "SELECT i.*, vt.name AS vt_name, vt.code AS vt_code
           FROM incidents i JOIN violation_types vt ON vt.id = i.violation_type_id
          WHERE i.student_id = ? ORDER BY i.occurred_at DESC",
        [$studentId]
    );
    $counted = array_values(array_filter($incidents, fn($i) => $i['status'] !== 'dismissed'));

    $bySeverity = array_fill_keys(array_values(SEVERITIES), 0);
    $trend = month_buckets(date('Y-m-d', strtotime('-11 months')), today());
    foreach ($counted as $i) {
        $bySeverity[SEVERITIES[$i['severity']]]++;
        $m = substr($i['occurred_at'], 0, 7);
        if (isset($trend[$m])) {
            $trend[$m]['count']++;
        }
    }
    $sanctions = fetch_all(
        "SELECT sa.status, sa.complied_late FROM sanctions sa JOIN incidents i ON i.id = sa.incident_id
          WHERE i.student_id = ? AND i.status <> 'dismissed' AND sa.status <> 'cancelled'",
        [$studentId]
    );
    return [
        'incidents' => $incidents,
        'total' => count($counted),
        'open' => count(array_filter($counted, fn($i) => in_array($i['status'], OPEN_STATUSES, true))),
        'by_severity' => $bySeverity,
        'trend' => $trend,
        'compliance' => sanction_compliance_stats($sanctions),
    ];
}

/** A horizontal CSS bar list: $data = [label => count]. */
function bar_list(array $data, string $class = ''): string
{
    if (!$data || max($data) === 0) {
        return '<p class="muted">No data for this period.</p>';
    }
    $max = max($data);
    $out = '<ul class="bars ' . h($class) . '">';
    foreach ($data as $label => $value) {
        $pct = $max > 0 ? round($value / $max * 100) : 0;
        $out .= '<li><span class="bar-label">' . h($label) . '</span><span class="bar-track"><span class="bar-fill" style="width:' . $pct . '%"></span></span><span class="bar-value">' . (int)$value . '</span></li>';
    }
    return $out . '</ul>';
}

/** Vertical column chart for monthly buckets. */
function column_chart(array $buckets): string
{
    $max = max(array_map(fn($b) => $b['count'], $buckets) ?: [0]);
    if ($max === 0) {
        return '<p class="muted">No incidents in this period.</p>';
    }
    $out = '<div class="cols">';
    foreach ($buckets as $b) {
        $pct = round($b['count'] / $max * 100);
        $out .= '<div class="col"><span class="col-value">' . (int)$b['count'] . '</span><span class="col-bar" style="height:' . max($pct, 2) . '%"></span><span class="col-label">' . h($b['label']) . '</span></div>';
    }
    return $out . '</div>';
}
