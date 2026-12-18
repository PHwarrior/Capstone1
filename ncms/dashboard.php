<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
$role = $user['role'];

if ($role !== 'student') {
    maybe_check_deadlines();    // Decision 2 = No: moves overdue sanctions to Unresolved / Hold
}

// =================================== STUDENT ===================================
if ($role === 'student') {
    $student = student_of_user((int)$user['id']);
    page_header('My record', 'dashboard');
    if (!$student) {
        echo '<div class="card"><h1>No student record linked</h1><p>Your login is not linked to a student record yet. Please contact the Guidance Office.</p></div>';
        page_footer();
        exit;
    }
    $cases = case_rows('i.student_id = ?', [$student['id']]);
    $warnings = array_filter($cases, fn($c) => $c['status'] === 'warning_issued');
    $toAck = [];
    foreach ($warnings as $w) {
        if (!fetch_val('SELECT acknowledged_at FROM incidents WHERE id = ?', [$w['id']])) {
            $toAck[] = $w;
        }
    }
    $sanctions = fetch_all(
        "SELECT sa.*, i.case_no, i.id AS incident_id FROM sanctions sa JOIN incidents i ON i.id = sa.incident_id
          WHERE i.student_id = ? AND sa.status IN ('pending', 'overdue', 'submitted') ORDER BY sa.deadline",
        [$student['id']]
    );
    $upcoming = fetch_all(
        "SELECT iv.*, i.case_no, i.id AS incident_id FROM interventions iv JOIN incidents i ON i.id = iv.incident_id
          WHERE i.student_id = ? AND iv.status IN ('queued', 'scheduled') ORDER BY iv.scheduled_at",
        [$student['id']]
    );
    ?>
    <h1>Hello, <?= h($student['first_name']) ?></h1>
    <p class="muted"><?= h($student['student_no']) ?> · <?= h($student['program'] ?: 'Program not set') ?></p>

    <?php if ($student['clearance_blocked']): ?>
      <div class="alert alert-error"><strong>Clearance on hold.</strong> You have an unresolved case. Report to the Guidance Office to resolve it.</div>
    <?php elseif ($student['is_flagged']): ?>
      <div class="alert alert-warn"><strong>Your account is flagged.</strong> You have an open case that needs your attention. Your clearance is not blocked yet.</div>
    <?php else: ?>
      <div class="alert alert-success">Your clearance is clear. No open holds on your record.</div>
    <?php endif; ?>

    <?php if ($toAck): ?>
    <div class="card"><h2>Warnings to acknowledge</h2>
      <?php foreach ($toAck as $w): ?>
        <form method="post" action="case.php?id=<?= (int)$w['id'] ?>" class="inline-form">
          <?= csrf_field() ?><input type="hidden" name="action" value="acknowledge">
          <span><a href="case.php?id=<?= (int)$w['id'] ?>"><?= h($w['case_no']) ?></a> · <?= h($w['vt_name']) ?> · <?= h(fmt_dt($w['occurred_at'])) ?></span>
          <button class="btn btn-primary btn-sm" type="submit">I acknowledge this warning</button>
        </form>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($upcoming): ?>
    <div class="card"><h2>Sessions you must attend</h2>
      <ul class="plain">
      <?php foreach ($upcoming as $iv): ?>
        <li><strong><?= h(INTERVENTION_TYPE[$iv['type']] ?? $iv['type']) ?></strong> · <a href="case.php?id=<?= (int)$iv['incident_id'] ?>"><?= h($iv['case_no']) ?></a> ·
          <?= $iv['scheduled_at'] ? h(fmt_dt($iv['scheduled_at'])) : '<span class="muted">date to be announced</span>' ?></li>
      <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>

    <?php if ($sanctions): ?>
    <div class="card"><h2>Corrective actions</h2>
      <?php foreach ($sanctions as $sa): ?>
        <div class="sanction">
          <div><?= sanction_badge($sa['status']) ?> <strong>Deadline: <?= h(fmt_date($sa['deadline'])) ?></strong> ·
            <a href="case.php?id=<?= (int)$sa['incident_id'] ?>"><?= h($sa['case_no']) ?></a></div>
          <p><?= h($sa['description']) ?></p>
          <?php if ($sa['counselor_remarks']): ?><p class="muted">Counselor: <?= h($sa['counselor_remarks']) ?></p><?php endif; ?>
          <?php if (in_array($sa['status'], ['pending', 'overdue'], true)): ?>
          <form method="post" action="case.php?id=<?= (int)$sa['incident_id'] ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="submit_compliance"><input type="hidden" name="sanction_id" value="<?= (int)$sa['id'] ?>">
            <label>What did you complete? <textarea name="note" rows="2" maxlength="1000" required></textarea></label>
            <button class="btn btn-primary btn-sm" type="submit" data-once>Submit compliance</button>
          </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="card"><h2>My cases</h2><?php render_cases_table($cases, false); ?></div>
    <?php
    page_footer();
    exit;
}

// =================================== REPORTER ===================================
if ($role === 'reporter') {
    page_header('Dashboard', 'dashboard');
    $mine = case_rows('i.reporter_id = ?', [$user['id']], 10);
    ?>
    <h1>Welcome, <?= h($user['name']) ?></h1>
    <div class="card cta"><div><h2>Saw a violation?</h2><p class="muted">Log it now. The system checks the student's history and notifies the right people automatically.</p></div>
      <a class="btn btn-primary" href="incident_new.php">Report a violation</a></div>
    <div class="card"><h2>My recent reports</h2><?php render_cases_table($mine); ?><p><a href="incidents.php">See all my reports</a></p></div>
    <?php
    page_footer();
    exit;
}

// =================================== DEAN ===================================
if ($role === 'dean') {
    page_header('Dashboard', 'dashboard');
    $sum = analytics_summary(date('Y-m-d', strtotime('-90 days')), today());
    ?>
    <h1>Dean's overview <small class="muted">(last 90 days)</small></h1>
    <div class="kpis">
      <div class="kpi"><span><?= $sum['total'] ?></span>Incidents</div>
      <div class="kpi"><span><?= $sum['students'] ?></span>Students involved</div>
      <div class="kpi"><span><?= $sum['open_cases'] ?></span>Open cases now</div>
      <div class="kpi warn"><span><?= $sum['blocked_now'] ?></span>Clearances on hold</div>
      <div class="kpi"><span><?= $sum['compliance']['rate'] === null ? '-' : $sum['compliance']['rate'] . '%' ?></span>On-time compliance</div>
    </div>
    <div class="grid2">
      <div class="card"><h2>By severity</h2><?= bar_list($sum['by_severity']) ?></div>
      <div class="card"><h2>By status</h2><?= bar_list($sum['by_status']) ?></div>
    </div>
    <p><a class="btn btn-primary" href="analytics.php">Open full analytics &amp; reports</a></p>
    <?php
    page_footer();
    exit;
}

// =================================== COUNSELOR / ADMIN ===================================
page_header('Dashboard', 'dashboard');
$kpi = [
    'open'   => (int)fetch_val("SELECT COUNT(*) FROM incidents WHERE status IN ('pending_counseling', 'awaiting_compliance', 'unresolved_hold')"),
    'queued' => (int)fetch_val("SELECT COUNT(*) FROM interventions iv JOIN incidents i ON i.id = iv.incident_id WHERE iv.status IN ('queued', 'scheduled')"),
    'verify' => (int)fetch_val("SELECT COUNT(*) FROM sanctions WHERE status = 'submitted'"),
    'hold'   => (int)fetch_val("SELECT COUNT(*) FROM incidents WHERE status = 'unresolved_hold'"),
    'unack'  => (int)fetch_val("SELECT COUNT(*) FROM incidents WHERE status = 'warning_issued' AND acknowledged_at IS NULL"),
    'flag'   => (int)fetch_val('SELECT COUNT(*) FROM students WHERE is_flagged = 1'),
];
$sessions = fetch_all(
    "SELECT iv.*, i.case_no, i.id AS incident_id, s.first_name, s.last_name, s.student_no
       FROM interventions iv JOIN incidents i ON i.id = iv.incident_id JOIN students s ON s.id = i.student_id
      WHERE iv.status IN ('queued', 'scheduled')
      ORDER BY CASE iv.status WHEN 'queued' THEN 0 ELSE 1 END, iv.scheduled_at, iv.id"
);
$toVerify = fetch_all(
    "SELECT sa.*, i.case_no, i.id AS incident_id, s.first_name, s.last_name, s.student_no
       FROM sanctions sa JOIN incidents i ON i.id = sa.incident_id JOIN students s ON s.id = i.student_id
      WHERE sa.status = 'submitted' ORDER BY sa.submitted_at"
);
$holds = case_rows("i.status = 'unresolved_hold'");
?>
<h1>Guidance dashboard</h1>
<div class="kpis">
  <div class="kpi"><span><?= $kpi['open'] ?></span>Open cases</div>
  <div class="kpi"><span><?= $kpi['queued'] ?></span>Sessions to hold</div>
  <div class="kpi"><span><?= $kpi['verify'] ?></span>To verify</div>
  <div class="kpi warn"><span><?= $kpi['hold'] ?></span>On hold</div>
  <div class="kpi"><span><?= $kpi['unack'] ?></span>Warnings not acknowledged</div>
  <div class="kpi"><span><?= $kpi['flag'] ?></span>Flagged students</div>
</div>

<div class="card"><h2>Counseling / hearings / summons to handle</h2>
<?php if (!$sessions): ?><p class="muted">Nothing waiting.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Case</th><th>Student</th><th>Session</th><th>Why</th><th>When</th></tr></thead><tbody>
<?php foreach ($sessions as $iv): ?>
  <tr><td><a href="case.php?id=<?= (int)$iv['incident_id'] ?>"><?= h($iv['case_no']) ?></a></td>
    <td><?= h($iv['last_name'] . ', ' . $iv['first_name']) ?><small class="block muted"><?= h($iv['student_no']) ?></small></td>
    <td><?= h(INTERVENTION_TYPE[$iv['type']] ?? $iv['type']) ?></td><td><?= h($iv['reason']) ?></td>
    <td><?= $iv['scheduled_at'] ? h(fmt_dt($iv['scheduled_at'])) : intervention_badge('queued') ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?></div>

<div class="card"><h2>Compliance waiting for your verification</h2>
<?php if (!$toVerify): ?><p class="muted">Nothing waiting.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Case</th><th>Student</th><th>Sanction</th><th>Deadline</th><th>Submitted</th></tr></thead><tbody>
<?php foreach ($toVerify as $sa): ?>
  <tr><td><a href="case.php?id=<?= (int)$sa['incident_id'] ?>"><?= h($sa['case_no']) ?></a></td>
    <td><?= h($sa['last_name'] . ', ' . $sa['first_name']) ?><small class="block muted"><?= h($sa['student_no']) ?></small></td>
    <td><?= h($sa['description']) ?></td><td><?= h(fmt_date($sa['deadline'])) ?></td><td><?= h(fmt_dt($sa['submitted_at'])) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?></div>

<div class="card"><h2>Unresolved / on hold (clearance blocked)</h2><?php render_cases_table($holds); ?></div>
<?php page_footer();
