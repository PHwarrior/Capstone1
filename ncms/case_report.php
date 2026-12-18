<?php
/**
 * Flowchart end step: the compliance report of a case. Closed cases show the frozen archive copy.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
$id = input_int('id');
$case = $id ? case_full($id) : null;
if (!$case || !can_view_case($user, $case)) {
    abort(404, 'Case not found.');
}
$archive = fetch_one('SELECT * FROM case_archives WHERE incident_id = ?', [$id]);
$snap = $archive ? json_decode($archive['summary'], true) : case_snapshot($id);
if (in_array($user['role'], ['counselor', 'admin', 'dean'], true)) {
    audit((int)$user['id'], 'report_viewed', 'incident', $id);
}
$st = $snap['student'];

page_header('Compliance report ' . $snap['case_no'], 'cases');
?>
<div class="page-head no-print"><p class="crumbs"><a href="case.php?id=<?= $id ?>">&larr; Back to case</a></p>
  <button class="btn btn-primary" type="button" data-print>Print / Save as PDF</button></div>

<div class="card report">
  <h1>Case compliance report</h1>
  <p class="muted"><?= h(cfg('app_name')) ?><br>
    <?= $archive ? 'Archived record, generated ' . h(fmt_dt($archive['generated_at'])) : 'Live report (case not archived yet), generated ' . h(fmt_dt($snap['generated_at'])) ?></p>

  <h2>Case <?= h($snap['case_no']) ?> - <?= h($snap['outcome']) ?></h2>
  <dl class="details">
    <dt>Student</dt><dd><?= h($st['name']) ?> (<?= h($st['student_no']) ?>)</dd>
    <dt>Program</dt><dd><?= h($st['program'] ?: '-') ?><?= $st['year_level'] ? ', Year ' . (int)$st['year_level'] : '' ?><?= $st['section'] ? ' - ' . h($st['section']) : '' ?></dd>
    <dt>Violation</dt><dd><?= h($snap['violation']['code'] . ' - ' . $snap['violation']['name']) ?> (<?= h(SEVERITIES[$snap['violation']['severity']] ?? $snap['violation']['severity']) ?>)</dd>
    <dt>Offense no.</dt><dd><?= h(OffensePolicy::ordinal((int)$snap['offense_number'])) ?> offense<?= $snap['is_repeat'] ? ' (repeat)' : '' ?></dd>
    <dt>Occurred</dt><dd><?= h(fmt_dt($snap['occurred_at'])) ?></dd>
    <dt>Reported</dt><dd><?= h(fmt_dt($snap['reported_at'])) ?> by <?= h($snap['reporter']) ?></dd>
    <?php if ($snap['acknowledged_at']): ?><dt>Warning acknowledged</dt><dd><?= h(fmt_dt($snap['acknowledged_at'])) ?></dd><?php endif; ?>
    <?php if ($snap['resolved_at']): ?><dt>Resolved</dt><dd><?= h(fmt_dt($snap['resolved_at'])) ?> (<?= (int)$snap['days_to_resolve'] ?> day<?= (int)$snap['days_to_resolve'] === 1 ? '' : 's' ?> after filing)</dd><?php endif; ?>
  </dl>

  <?php if ($snap['interventions']): ?>
  <h2>Counseling / hearings</h2>
  <div class="table-wrap"><table><thead><tr><th>Type</th><th>Status</th><th>Scheduled</th><th>Conducted</th><th>Reason</th></tr></thead><tbody>
  <?php foreach ($snap['interventions'] as $iv): ?>
    <tr><td><?= h(INTERVENTION_TYPE[$iv['type']] ?? $iv['type']) ?></td><td><?= h(INTERVENTION_STATUS[$iv['status']][0] ?? $iv['status']) ?></td>
      <td><?= h(fmt_dt($iv['scheduled_at'])) ?></td><td><?= h(fmt_dt($iv['conducted_at'])) ?></td><td><?= h($iv['reason'] ?: '-') ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>

  <?php if ($snap['sanctions']): ?>
  <h2>Sanctions &amp; compliance</h2>
  <div class="table-wrap"><table><thead><tr><th>Sanction</th><th>Deadline</th><th>Result</th><th>Completed</th></tr></thead><tbody>
  <?php foreach ($snap['sanctions'] as $sa): ?>
    <tr><td><?= h($sa['description']) ?></td><td><?= h(fmt_date($sa['deadline'])) ?></td>
      <td><?= h(SANCTION_STATUS[$sa['status']][0] ?? $sa['status']) ?><?= $sa['complied_late'] ? ' (late)' : '' ?></td><td><?= h(fmt_dt($sa['complied_at'])) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
  <p class="muted small">Confidential counseling notes are not part of this report.</p>
</div>
<?php page_footer();
