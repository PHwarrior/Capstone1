<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('reporter', 'counselor', 'admin', 'dean');
maybe_check_deadlines();

$status = input('status');
$severity = input('severity');
$search = input('q');
$from = parse_date(input('from'));
$to = parse_date(input('to'));

$where = ['1=1'];
$params = [];
if ($user['role'] === 'reporter') {
    $where[] = 'i.reporter_id = ?';
    $params[] = $user['id'];
}
if ($status === 'open') {
    $where[] = "i.status IN ('pending_counseling', 'awaiting_compliance', 'unresolved_hold')";
} elseif (isset(INCIDENT_STATUS[$status])) {
    $where[] = 'i.status = ?';
    $params[] = $status;
}
if (isset(SEVERITIES[$severity])) {
    $where[] = 'i.severity = ?';
    $params[] = $severity;
}
if ($search !== '') {
    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    $where[] = "(i.case_no LIKE ? ESCAPE '!' OR s.student_no LIKE ? ESCAPE '!' OR s.first_name LIKE ? ESCAPE '!' OR s.last_name LIKE ? ESCAPE '!')";
    array_push($params, $like, $like, $like, $like);
}
if ($from) {
    $where[] = 'i.occurred_at >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to) {
    $where[] = 'i.occurred_at <= ?';
    $params[] = $to . ' 23:59:59';
}
$whereSql = implode(' AND ', $where);

$total = (int)fetch_val('SELECT COUNT(*) FROM incidents i JOIN students s ON s.id = i.student_id WHERE ' . $whereSql, $params);
$pg = paginate($total, input_int('page', 1));
$rows = case_rows($whereSql, $params, $pg['per'], $pg['offset']);

page_header($user['role'] === 'reporter' ? 'My reports' : 'Cases', 'cases');
?>
<div class="page-head"><h1><?= $user['role'] === 'reporter' ? 'My reports' : 'Cases' ?></h1>
  <?php if ($user['role'] !== 'dean'): ?><a class="btn btn-primary" href="incident_new.php">Report a violation</a><?php endif; ?></div>

<form method="get" class="card filters">
  <label>Search <input name="q" value="<?= h($search) ?>" placeholder="Case no, student name or number"></label>
  <label>Status
    <select name="status"><option value="">All</option><option value="open" <?= $status === 'open' ? 'selected' : '' ?>>All open cases</option>
      <?php foreach (INCIDENT_STATUS as $k => [$label]): ?><option value="<?= h($k) ?>" <?= $status === $k ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
    </select></label>
  <label>Severity
    <select name="severity"><option value="">All</option>
      <?php foreach (SEVERITIES as $k => $label): ?><option value="<?= h($k) ?>" <?= $severity === $k ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
    </select></label>
  <label>From <input type="date" name="from" value="<?= h($from) ?>"></label>
  <label>To <input type="date" name="to" value="<?= h($to) ?>"></label>
  <div class="filter-actions"><button class="btn btn-primary" type="submit">Filter</button> <a class="btn btn-ghost" href="incidents.php">Reset</a></div>
</form>

<div class="card">
  <p class="muted"><?= $total ?> case<?= $total === 1 ? '' : 's' ?> found</p>
  <?php render_cases_table($rows); ?>
  <?= pager_html($pg, ['q' => $search, 'status' => $status, 'severity' => $severity, 'from' => $from, 'to' => $to]) ?>
</div>
<?php page_footer();
