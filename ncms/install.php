<?php
/**
 * One-time setup. Creates the database, tables, the administrator account and (optionally) demo data.
 * Locks itself afterwards (storage/installed.lock). Delete this file before going live.
 */
require __DIR__ . '/includes/bootstrap.php';

$result = null;
$already = is_installed();
if (!$already && is_post()) {
    csrf_verify();
    $result = ncms_install([
        'admin_name' => input('admin_name'),
        'admin_email' => input('admin_email'),
        'admin_password' => (string)($_POST['admin_password'] ?? ''),
        'demo' => !empty($_POST['demo']),
    ]);
    if ($result['ok']) {
        $already = true;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Install · <?= h(cfg('short_name')) ?></title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="auth-body">
<div class="auth-wrap">
  <div class="card auth-card wide">
    <div class="auth-brand"><span class="brand-mark big">GL</span><h1>System setup</h1><p class="muted"><?= h(cfg('app_name')) ?></p></div>

<?php if ($result && $result['ok']): ?>
    <div class="alert alert-success">Installation complete. The database <strong><?= h(cfg('db.name')) ?></strong> is ready.</div>
    <?php if (!empty($result['demo_accounts'])): ?>
      <h2>Demo accounts</h2>
      <div class="table-wrap"><table><thead><tr><th>Role</th><th>Email</th><th>Password</th></tr></thead><tbody>
      <?php foreach ($result['demo_accounts'] as [$role, $email, $pw]): ?>
        <tr><td><?= h($role) ?></td><td><?= h($email) ?></td><td><code><?= h($pw) ?></code></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <p class="muted small">Demo data is for testing only. Do not use it with real student records.</p>
    <?php endif; ?>
    <p><a class="btn btn-primary" href="login.php">Go to the login page</a></p>
    <p class="muted small">For safety, delete <code>install.php</code> after setup.</p>

<?php elseif ($already): ?>
    <div class="alert alert-info">The system is already installed.</div>
    <p><a class="btn btn-primary" href="login.php">Go to the login page</a></p>

<?php else: ?>
    <?php if ($result): ?><div class="alert alert-error"><?= h($result['msg']) ?></div><?php endif; ?>
    <p>This creates the database <code><?= h(cfg('db.name')) ?></code> on MySQL (<?= h(cfg('db.host')) ?>) and the first administrator account.</p>
    <form method="post">
      <?= csrf_field() ?>
      <label>Administrator name <input name="admin_name" value="<?= h(input('admin_name')) ?>" required></label>
      <label>Administrator email <input type="email" name="admin_email" value="<?= h(input('admin_email')) ?>" required></label>
      <label>Administrator password <input type="password" name="admin_password" minlength="8" required autocomplete="new-password"><small class="muted">At least 8 characters.</small></label>
      <label class="check"><input type="checkbox" name="demo" value="1" <?= is_post() && empty($_POST['demo']) ? '' : 'checked' ?>> Also load demo data (sample students, cases and accounts for testing)</label>
      <button class="btn btn-primary btn-block" type="submit" data-once>Install</button>
    </form>
<?php endif; ?>
  </div>
</div>
</body>
</html>
