<?php
/**
 * Page chrome: header, role-based navigation, flash messages, footer.
 */

function nav_items(?array $u): array
{
    if (!$u) {
        return [];
    }
    $dash = ['dashboard.php', 'Dashboard', 'dashboard'];
    $account = ['account.php', 'My account', 'account'];
    switch ($u['role']) {
        case 'reporter':
            return [$dash, ['incident_new.php', 'Report a violation', 'new'], ['incidents.php', 'My reports', 'cases'], $account];
        case 'counselor':
            return [$dash, ['incident_new.php', 'Report a violation', 'new'], ['incidents.php', 'Cases', 'cases'], ['students.php', 'Students', 'students'], ['notifications.php', 'Email log', 'notifications'], $account];
        case 'admin':
            return [$dash, ['incident_new.php', 'Report a violation', 'new'], ['incidents.php', 'Cases', 'cases'], ['students.php', 'Students', 'students'],
                    ['analytics.php', 'Analytics', 'analytics'], ['users.php', 'Users', 'users'], ['violation_types.php', 'Violation types', 'types'],
                    ['notifications.php', 'Email log', 'notifications'], ['audit.php', 'Audit log', 'audit'], $account];
        case 'dean':
            return [$dash, ['analytics.php', 'Analytics', 'analytics'], ['incidents.php', 'Cases', 'cases'], ['students.php', 'Students', 'students'], $account];
        case 'student':
            return [['dashboard.php', 'My record', 'dashboard'], ['notifications.php', 'Notifications', 'notifications'], $account];
    }
    return [$dash, $account];
}

function page_header(string $title, string $active = ''): void
{
    $u = current_user();
    $unread = 0;
    if ($u && $u['role'] === 'student') {
        $s = student_of_user((int)$u['id']);
        $unread = $s ? (int)fetch_val("SELECT COUNT(*) FROM notifications WHERE student_id = ? AND recipient_type = 'student' AND is_read = 0", [$s['id']]) : 0;
    }
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> · <?= h(cfg('short_name')) ?></title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="topbar">
  <div class="topbar-inner">
    <a class="brand" href="dashboard.php"><span class="brand-mark">GL</span><span class="brand-text"><?= h(cfg('short_name')) ?><small>Golden Link College</small></span></a>
    <?php if ($u): ?>
    <nav class="nav">
      <?php foreach (nav_items($u) as [$href, $label, $key]): ?>
        <a href="<?= h($href) ?>" class="<?= $key === $active ? 'active' : '' ?>"><?= h($label) ?><?php if ($key === 'notifications' && $unread): ?> <span class="count"><?= $unread ?></span><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="userbox">
      <span><?= h($u['name']) ?><small><?= h(ROLES[$u['role']] ?? $u['role']) ?></small></span>
      <form method="post" action="logout.php"><?= csrf_field() ?><button class="btn btn-sm btn-ghost" type="submit">Log out</button></form>
    </div>
    <?php endif; ?>
  </div>
</header>
<main class="container">
<?php foreach (take_flashes() as [$type, $msg]): ?>
  <div class="alert alert-<?= h($type) ?>" role="status"><?= h($msg) ?></div>
<?php endforeach; ?>
<?php
}

/** Rows for case tables: see render_cases_table(). $where/$params are code-built, never user text. */
function case_rows(string $where = '1=1', array $params = [], int $limit = 0, int $offset = 0): array
{
    $sql = 'SELECT i.id, i.case_no, i.severity, i.status, i.occurred_at, i.offense_number, i.student_id,
                   s.student_no, s.first_name, s.last_name, vt.name AS vt_name
              FROM incidents i
              JOIN students s ON s.id = i.student_id
              JOIN violation_types vt ON vt.id = i.violation_type_id
             WHERE ' . $where . ' ORDER BY i.occurred_at DESC, i.id DESC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
    }
    return fetch_all($sql, $params);
}

function render_cases_table(array $rows, bool $showStudent = true): void
{
    if (!$rows) {
        echo '<p class="muted">No cases to show.</p>';
        return;
    }
    echo '<div class="table-wrap"><table><thead><tr><th>Case</th>' . ($showStudent ? '<th>Student</th>' : '') . '<th>Violation</th><th>Severity</th><th>Occurred</th><th>Status</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td><a href="case.php?id=' . (int)$r['id'] . '">' . h($r['case_no']) . '</a></td>';
        if ($showStudent) {
            echo '<td>' . h($r['last_name'] . ', ' . $r['first_name']) . '<small class="block muted">' . h($r['student_no']) . '</small></td>';
        }
        echo '<td>' . h($r['vt_name']) . '<small class="block muted">' . h(OffensePolicy::ordinal((int)$r['offense_number'])) . ' offense</small></td>'
           . '<td>' . severity_badge($r['severity']) . '</td><td>' . h(fmt_dt($r['occurred_at'])) . '</td><td>' . status_badge($r['status']) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function page_footer(): void
{
    ?>
</main>
<footer class="footer">
  <?= h(cfg('app_name')) ?> · Records are confidential under the Data Privacy Act of 2012 (RA 10173). Access is logged.
</footer>
<script src="assets/app.js"></script>
</body>
</html>
<?php
}
