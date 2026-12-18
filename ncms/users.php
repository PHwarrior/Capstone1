<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('admin');

if (is_post()) {
    csrf_verify();
    $action = input('action');

    if ($action === 'create') {
        $role = input('role');
        $pw = input('password') !== '' ? (string)$_POST['password'] : random_password(10);
        if ($role === 'student') {
            flash('error', 'Student logins are created from the Students page so they are linked to a student record.');
        } else {
            $r = create_user(input('name'), input('email'), $role, $pw, true);
            if ($r['ok']) {
                audit((int)$user['id'], 'user_created', 'user', (int)$r['id'], $role);
                flash('success', 'Account created: ' . strtolower(input('email')) . ' / temporary password: ' . $pw . ' (must be changed at first login).');
            } else {
                flash('error', $r['msg']);
            }
        }
    } elseif ($action === 'reset') {
        $id = input_int('id');
        $pw = random_password(10);
        if ($id && fetch_val('SELECT id FROM users WHERE id = ?', [$id])) {
            update('users', ['password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'must_change_password' => 1], 'id = ?', [$id]);
            q('DELETE FROM login_attempts WHERE email = (SELECT email FROM users WHERE id = ?)', [$id]);
            audit((int)$user['id'], 'password_reset', 'user', $id);
            flash('success', 'New temporary password: ' . $pw . ' (give it to the user privately; it must be changed at next login).');
        }
    } elseif ($action === 'toggle') {
        $id = input_int('id');
        if ($id === (int)$user['id']) {
            flash('error', 'You cannot deactivate your own account.');
        } elseif ($id) {
            q('UPDATE users SET is_active = 1 - is_active WHERE id = ?', [$id]);
            audit((int)$user['id'], 'user_toggled', 'user', $id);
            flash('success', 'Account updated.');
        }
    }
    redirect('users.php');
}

$users = fetch_all('SELECT * FROM users ORDER BY is_active DESC, role, name');
page_header('Users', 'users');
?>
<div class="page-head"><h1>Users</h1></div>
<div class="card"><h2>Add a staff account</h2>
  <form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="create">
    <label>Full name <input name="name" required maxlength="120"></label>
    <label>Email <input type="email" name="email" required></label>
    <label>Role <select name="role" required>
      <?php foreach (ROLES as $k => $label): if ($k === 'student') continue; ?><option value="<?= h($k) ?>"><?= h($label) ?></option><?php endforeach; ?></select></label>
    <label>Temporary password <input name="password" placeholder="Leave empty to generate one" minlength="8"></label>
    <div class="span2"><button class="btn btn-primary" type="submit" data-once>Create account</button></div>
  </form>
</div>
<div class="card"><h2>All accounts</h2>
  <div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Last login</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($users as $u): ?>
    <tr><td><?= h($u['name']) ?></td><td><?= h($u['email']) ?></td><td><?= h(ROLES[$u['role']] ?? $u['role']) ?></td><td><?= h(fmt_dt($u['last_login_at'])) ?></td>
      <td><?= $u['is_active'] ? badge('Active', 'b-green') : badge('Disabled', 'b-gray') ?></td>
      <td class="actions">
        <form method="post" class="inline" data-confirm="Reset this user's password?"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><button class="btn btn-sm" type="submit">Reset password</button></form>
        <?php if ((int)$u['id'] !== (int)$user['id']): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><button class="btn btn-sm" type="submit"><?= $u['is_active'] ? 'Disable' : 'Enable' ?></button></form>
        <?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
<?php page_footer();
