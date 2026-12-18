<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();

if (is_post()) {
    csrf_verify();
    $row = fetch_one('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);
    $new = (string)($_POST['new_password'] ?? '');
    if (!password_verify((string)($_POST['current_password'] ?? ''), $row['password_hash'])) {
        flash('error', 'Your current password is not correct.');
    } elseif (strlen($new) < 8) {
        flash('error', 'The new password must be at least 8 characters.');
    } elseif ($new !== (string)($_POST['confirm_password'] ?? '')) {
        flash('error', 'The new password and its confirmation do not match.');
    } elseif (password_verify($new, $row['password_hash'])) {
        flash('error', 'Choose a password different from the current one.');
    } else {
        update('users', ['password_hash' => password_hash($new, PASSWORD_DEFAULT), 'must_change_password' => 0], 'id = ?', [$user['id']]);
        audit((int)$user['id'], 'password_changed');
        session_regenerate_id(true);
        flash('success', 'Password changed.');
        redirect('dashboard.php');
    }
    redirect('account.php');
}

page_header('My account', 'account');
?>
<div class="card narrow">
  <h1>My account</h1>
  <p><strong><?= h($user['name']) ?></strong><br><span class="muted"><?= h($user['email']) ?> · <?= h(ROLES[$user['role']]) ?></span></p>
  <h2>Change password</h2>
  <form method="post">
    <?= csrf_field() ?>
    <label>Current password <input type="password" name="current_password" required autocomplete="current-password"></label>
    <label>New password <input type="password" name="new_password" minlength="8" required autocomplete="new-password"></label>
    <label>Confirm new password <input type="password" name="confirm_password" minlength="8" required autocomplete="new-password"></label>
    <button class="btn btn-primary" type="submit">Change password</button>
  </form>
</div>
<?php page_footer();
