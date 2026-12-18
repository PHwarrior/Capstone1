<?php
/**
 * Analytics & Reporting module: institutional compliance report for the Admin / Dean.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('admin', 'dean');
maybe_check_deadlines();

$to = parse_date(input('to')) ?: today();
$from = parse_date(input('from')) ?: date('Y-m-d', strtotime('-180 days'));
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
audit((int)$user['id'], 'analytics_viewed', null, null, "$from to $to");
$s = analytics_summary($from, $to);
$c = $s['compliance'];

page_header('Analytics & reports', 'analytics');
?>
<div class="page-head no-print"><h1>Analytics &amp; reports</h1>
  <div class="btn-row">
    <a class="btn" href="export.php?type=incidents&from=<?= h($from) ?>&to=<?= h($to) ?>">Export cases (CSV)</a>
    <a class="btn" href="export.php?type=students&from=<?= h($from) ?>&to=<?= h($to) ?>">Export student summary (CSV)</a>
    <button class="btn btn-primary" type="button" data-print>Print report</button></div></div>

<form method="get" class="card filters no-print">
  <label>From <input type="date" name="from" value="<?= h($from) ?>"></label>
  <label>To <input type="date" name="to" value="<?= h($to) ?>"></label>
  <div class="filter-actions"><button class="btn btn-primary" type="submit">Update</button></div>
</form>

<div class="print-title"><h2><?= h(cfg('app_name')) ?></h2><p>Compliance report: <?= h(fmt_date($from)) ?> to <?= h(fmt_date($to)) ?></p></div>

<div class="kpis">
  <div class="kpi"><span><?= $s['total'] ?></span>Incidents</div>
  <div class="kpi"><span><?= $s['students'] ?></span>Students involved</div>
  <div class="kpi"><span><?= $s['repeat_rate'] ?>%</span>Repeat offenses</div>
  <div class="kpi"><span><?= $c['rate'] === null ? '-' : $c['rate'] . '%' ?></span>On-time compliance</div>
  <div class="kpi"><span><?= $s['avg_days_to_resolve'] ?? '-' ?></span>Avg. days to resolve</div>
  <div class="kpi warn"><span><?= $s['blocked_now'] ?></span>Clearances on hold now</div>
</div>

<div class="grid2">
  <div class="card"><h2>Incidents by severity</h2><?= bar_list($s['by_severity']) ?></div>
  <div class="card"><h2>Case status</h2><?= bar_list($s['by_status']) ?></div>
</div>
<div class="card"><h2>Monthly trend</h2><?= column_chart($s['monthly']) ?></div>
<div class="grid2">
  <div class="card"><h2>Most common violations</h2><?= bar_list($s['by_type']) ?></div>
  <div class="card"><h2>By program</h2><?= bar_list($s['by_program']) ?></div>
</div>

<div class="grid2">
  <div class="card"><h2>Sanction compliance</h2>
    <?= bar_list(['Complied on time' => $c['on_time'], 'Complied late' => $c['late'], 'Missed deadline' => $c['missed'], 'Awaiting verification' => $c['submitted'], 'Still pending' => $c['pending']]) ?>
    <p class="muted small">On-time compliance = sanctions completed on time ÷ sanctions that were completed or missed.</p></div>
  <div class="card"><h2>Students with repeated offenses</h2>
  <?php if (!$s['repeat_students']): ?><p class="muted">No student has 2 or more offenses in this period.</p><?php else: ?>
    <div class="table-wrap"><table><thead><tr><th>Student</th><th>Program</th><th>Offenses</th><th>Major</th></tr></thead><tbody>
    <?php foreach ($s['repeat_students'] as $r): ?>
      <tr><td><a href="student_profile.php?id=<?= (int)$r['id'] ?>"><?= h($r['name']) ?></a><small class="block muted"><?= h($r['no']) ?></small></td><td><?= h($r['program']) ?></td><td><?= (int)$r['count'] ?></td><td><?= (int)$r['major'] ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
  <?php endif; ?></div>
</div>
<?php page_footer();
