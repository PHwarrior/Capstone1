<?php
require __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    redirect('dashboard.php');
}
$error = '';
if (is_post()) {
    csrf_verify();
    [$ok, $error] = attempt_login(input('email'), (string)($_POST['password'] ?? ''));
    if ($ok) {
        redirect('dashboard.php');
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Log in · <?= h(cfg('short_name')) ?></title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="auth-body">
<div class="auth-wrap">
  <div class="card auth-card">
    <div class="auth-brand"><span class="brand-mark big">GL</span>
      <h1>Golden Link College</h1>
      <p class="muted">Non-Compliance Monitoring System</p>
    </div>
    <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>
    <form method="post" autocomplete="on">
      <?= csrf_field() ?>
      <label>Email
        <input type="email" name="email" value="<?= h(input('email')) ?>" required autofocus autocomplete="username">
      </label>
      <label>Password
        <input type="password" name="password" required autocomplete="current-password">
      </label>
      <button class="btn btn-primary btn-block" type="submit">Log in</button>
    </form>
    <p class="muted small center">Students log in with their school email address. Forgot your password? Ask the Guidance Office to reset it.</p>
  </div>
</div>
</body>
</html>
