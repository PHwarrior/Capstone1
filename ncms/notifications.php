<?php
/**
 * Students: their notification inbox.  Counselor / Admin: the email log of every message the system sent.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('student', 'counselor', 'admin');

if ($user['role'] === 'student') {
    $student = student_of_user((int)$user['id']);
    $rows = $student ? fetch_all("SELECT * FROM notifications WHERE student_id = ? AND recipient_type = 'student' ORDER BY id DESC LIMIT 100", [$student['id']]) : [];
    if ($student) {
        // Mark as read after loading, so this page still shows which ones were new.
        $newIds = array_column(array_filter($rows, fn($n) => !$n['is_read']), 'id');
        if ($newIds) {
            q('UPDATE notifications SET is_read = 1 WHERE id IN (' . placeholders($newIds) . ')', $newIds);
        }
    }
    page_header('Notifications', 'notifications');
    ?>
    <div class="page-head"><h1>Notifications</h1></div>
    <?php if (!$rows): ?><div class="card"><p class="muted">You have no notifications.</p></div><?php endif; ?>
    <?php foreach ($rows as $n): ?>
      <div class="card notif <?= in_array($n['id'], $newIds ?? [], true) ? 'unread' : '' ?>">
        <p class="muted small"><?= h(fmt_dt($n['created_at'])) ?> <?= in_array($n['id'], $newIds ?? [], true) ? badge('New', 'b-blue') : '' ?></p>
        <h2><?= h($n['subject']) ?></h2>
        <p><?= nl2br(h($n['body'])) ?></p>
        <?php if ($n['incident_id']): ?><p><a href="case.php?id=<?= (int)$n['incident_id'] ?>">Open the case</a></p><?php endif; ?>
      </div>
    <?php endforeach;
    page_footer();
    exit;
}

// Staff: email log
$status = input('status');
$where = '1=1';
$params = [];
if (in_array($status, ['sent', 'logged', 'failed'], true)) {
    $where = 'n.status = ?';
    $params[] = $status;
}
$total = (int)fetch_val('SELECT COUNT(*) FROM notifications n WHERE ' . $where, $params);
$pg = paginate($total, input_int('page', 1), 30);
$rows = fetch_all('SELECT n.*, i.case_no FROM notifications n LEFT JOIN incidents i ON i.id = n.incident_id WHERE ' . $where . ' ORDER BY n.id DESC LIMIT ' . (int)$pg['per'] . ' OFFSET ' . (int)$pg['offset'], $params);
$failed = (int)fetch_val("SELECT COUNT(*) FROM notifications WHERE status = 'failed'");

page_header('Email log', 'notifications');
?>
<div class="page-head"><h1>Email log</h1></div>
<?php if (!cfg('mail.enabled')): ?>
  <div class="alert alert-info">Real email sending is <strong>off</strong> (see <code>includes/config.php</code> and the README). Messages are still saved here, and students read theirs inside the system. Status <em>logged</em> means "saved, not emailed".</div>
<?php endif; ?>
<?php if ($failed): ?><div class="alert alert-warn"><?= $failed ?> message(s) could not be delivered (for example, a parent email is missing). Follow up with those families directly.</div><?php endif; ?>
<form method="get" class="card filters">
  <label>Status <select name="status"><option value="">All</option>
    <?php foreach (['logged', 'sent', 'failed'] as $st): ?><option value="<?= $st ?>" <?= $status === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option><?php endforeach; ?></select></label>
  <div class="filter-actions"><button class="btn btn-primary" type="submit">Filter</button></div>
</form>
<div class="card"><p class="muted"><?= $total ?> messages</p>
  <div class="table-wrap"><table><thead><tr><th>When</th><th>To</th><th>Subject</th><th>Case</th><th>Status</th></tr></thead><tbody>
  <?php foreach ($rows as $n): ?>
    <tr><td><?= h(fmt_dt($n['created_at'])) ?></td>
      <td><?= h(ucfirst($n['recipient_type'])) ?><small class="block muted"><?= h($n['recipient_email'] ?: 'no email on file') ?></small></td>
      <td><details><summary><?= h($n['subject']) ?></summary><p class="small"><?= nl2br(h($n['body'])) ?></p></details></td>
      <td><?= $n['incident_id'] ? '<a href="case.php?id=' . (int)$n['incident_id'] . '">' . h($n['case_no']) . '</a>' : '-' ?></td>
      <td><?= badge($n['status'], $n['status'] === 'failed' ? 'b-red' : ($n['status'] === 'sent' ? 'b-green' : 'b-gray')) ?><?= $n['error'] ? '<small class="block muted">' . h($n['error']) . '</small>' : '' ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?= pager_html($pg, ['status' => $status]) ?></div>
<?php page_footer();
