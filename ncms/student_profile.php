<?php
/**
 * Individual student profile (Analytics & Reporting): violation history, compliance record and trend.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('counselor', 'admin', 'dean');
$student = fetch_one('SELECT * FROM students WHERE id = ?', [input_int('id')]);
if (!$student) {
    abort(404, 'Student not found.');
}
audit((int)$user['id'], 'student_profile_viewed', 'student', (int)$student['id']);
$p = student_profile_data((int)$student['id']);
$c = $p['compliance'];

page_header(full_name($student), 'students');
?>
<div class="page-head no-print">
  <div><p class="crumbs"><a href="students.php">&larr; Students</a></p>
    <h1><?= h(full_name($student)) ?> <?= $student['is_flagged'] ? badge('Flagged', 'b-amber') : '' ?> <?= $student['clearance_blocked'] ? badge('Clearance blocked', 'b-red') : '' ?></h1></div>
  <div class="btn-row">
    <?php if (in_array($user['role'], ['counselor', 'admin'], true)): ?><a class="btn btn-primary" href="incident_new.php?student=<?= h(urlencode($student['student_no'])) ?>">Report a violation</a><?php endif; ?>
    <button class="btn btn-ghost" onclick="window.print()" type="button" data-print>Print profile</button>
  </div>
</div>

<div class="grid2">
  <div class="card"><h2>Student</h2>
    <dl class="details">
      <dt>Student no.</dt><dd><?= h($student['student_no']) ?></dd>
      <dt>Program</dt><dd><?= h($student['program'] ?: '-') ?><?= $student['year_level'] ? ', Year ' . (int)$student['year_level'] : '' ?><?= $student['section'] ? ' - ' . h($student['section']) : '' ?></dd>
      <dt>Email</dt><dd><?= h($student['email']) ?></dd>
      <dt>Parent/guardian</dt><dd><?= h($student['parent_name'] ?: '-') ?> · <?= h($student['parent_email'] ?: 'no email') ?> · <?= h($student['parent_phone'] ?: 'no phone') ?></dd>
    </dl>
  </div>
  <div class="card"><h2>Summary</h2>
    <div class="kpis small">
      <div class="kpi"><span><?= $p['total'] ?></span>Total offenses</div>
      <div class="kpi"><span><?= $p['open'] ?></span>Open cases</div>
      <div class="kpi"><span><?= $c['rate'] === null ? '-' : $c['rate'] . '%' ?></span>On-time compliance</div>
    </div>
    <p class="muted small">Compliance: <?= $c['on_time'] ?> on time · <?= $c['late'] ?> late · <?= $c['missed'] ?> missed · <?= $c['pending'] + $c['submitted'] ?> in progress</p>
  </div>
</div>

<div class="grid2">
  <div class="card"><h2>Offenses by severity</h2><?= bar_list($p['by_severity']) ?></div>
  <div class="card"><h2>Behavior trend (last 12 months)</h2><?= column_chart($p['trend']) ?></div>
</div>

<div class="card"><h2>Violation history</h2>
<?php if (!$p['incidents']): ?><p class="muted">No violations on record.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Case</th><th>Violation</th><th>Severity</th><th>Occurred</th><th>Status</th></tr></thead><tbody>
<?php foreach ($p['incidents'] as $i): ?>
  <tr><td><a href="case.php?id=<?= (int)$i['id'] ?>"><?= h($i['case_no']) ?></a></td>
    <td><?= h($i['vt_name']) ?><small class="block muted"><?= h(OffensePolicy::ordinal((int)$i['offense_number'])) ?> offense</small></td>
    <td><?= severity_badge($i['severity']) ?></td><td><?= h(fmt_dt($i['occurred_at'])) ?></td><td><?= status_badge($i['status']) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?></div>
<?php page_footer();
