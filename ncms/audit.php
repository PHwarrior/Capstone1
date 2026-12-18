<?php
/**
 * Audit trail (Data Privacy Act): who viewed or changed what, and when.
 */
require __DIR__ . '/includes/bootstrap.php';
require_role('admin');

$action = input('action');
$where = '1=1';
$params = [];
if ($action !== '') {
    $where = 'a.action = ?';
    $params[] = $action;
}
$total = (int)fetch_val('SELECT COUNT(*) FROM audit_logs a WHERE ' . $where, $params);
$pg = paginate($total, input_int('page', 1), 40);
$rows = fetch_all('SELECT a.*, u.name AS user_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE ' . $where . ' ORDER BY a.id DESC LIMIT ' . (int)$pg['per'] . ' OFFSET ' . (int)$pg['offset'], $params);
$actions = array_column(fetch_all('SELECT DISTINCT action FROM audit_logs ORDER BY action'), 'action');

page_header('Audit log', 'audit');
?>
<div class="page-head"><h1>Audit log</h1></div>
<form method="get" class="card filters">
  <label>Action <select name="action"><option value="">All</option>
    <?php foreach ($actions as $a): ?><option value="<?= h($a) ?>" <?= $a === $action ? 'selected' : '' ?>><?= h($a) ?></option><?php endforeach; ?></select></label>
  <div class="filter-actions"><button class="btn btn-primary" type="submit">Filter</button> <a class="btn btn-ghost" href="audit.php">Reset</a></div>
</form>
<div class="card"><p class="muted"><?= $total ?> entries</p>
  <div class="table-wrap"><table><thead><tr><th>When</th><th>User</th><th>Action</th><th>Subject</th><th>Details</th><th>IP</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= h(fmt_dt($r['created_at'])) ?></td><td><?= h($r['user_name'] ?? 'system') ?></td><td><code><?= h($r['action']) ?></code></td>
      <td><?= $r['subject_type'] ? h($r['subject_type'] . ' #' . $r['subject_id']) : '-' ?></td><td><?= h($r['details'] ?: '') ?></td><td><?= h($r['ip_address']) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?= pager_html($pg, ['action' => $action]) ?></div>
<?php page_footer();
