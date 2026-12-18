<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('counselor', 'admin', 'dean');
$isAdmin = $user['role'] === 'admin';

// ------------------------------------------------------------------ admin actions
if ($isAdmin && is_post()) {
    csrf_verify();
    $action = input('action');

    if ($action === 'save') {
        $editId = input_int('id') ?: null;
        [$errors, $clean] = validate_student($_POST, $editId);
        if ($editId && !fetch_val('SELECT id FROM students WHERE id = ?', [$editId])) {
            $errors[] = 'Student not found.';
        }
        if ($errors) {
            flash('error', implode(' ', $errors));
            redirect('students.php?' . ($editId ? 'edit=' . $editId : 'new=1'));
        }
        if ($editId) {
            update('students', $clean + ['updated_at' => now()], 'id = ?', [$editId]);
            // Keep the login email in step with the student email.
            $uid = fetch_val('SELECT user_id FROM students WHERE id = ?', [$editId]);
            if ($uid && !fetch_val('SELECT id FROM users WHERE email = ? AND id <> ?', [$clean['email'], $uid])) {
                update('users', ['name' => $clean['first_name'] . ' ' . $clean['last_name'], 'email' => $clean['email']], 'id = ?', [$uid]);
            }
            audit((int)$user['id'], 'student_updated', 'student', $editId);
            flash('success', 'Student updated.');
        } else {
            $newId = create_student($clean);
            audit((int)$user['id'], 'student_created', 'student', $newId);
            $msg = 'Student added.';
            if (!empty($_POST['create_account'])) {
                $pw = ensure_student_account($newId);
                $msg .= $pw ? " Login created: {$clean['email']} / temporary password: {$pw} (the student must change it at first login)." : ' (A login could not be created.)';
            }
            flash('success', $msg);
        }
        redirect('students.php');
    }

    if ($action === 'account') {
        $sid = input_int('id');
        $pw = ensure_student_account($sid);
        if ($pw) {
            $s = fetch_one('SELECT email FROM students WHERE id = ?', [$sid]);
            audit((int)$user['id'], 'student_account_created', 'student', $sid);
            flash('success', "Login created: {$s['email']} / temporary password: {$pw} (the student must change it at first login).");
        } else {
            flash('error', 'A login already exists for this student, or the email belongs to another account.');
        }
        redirect('students.php');
    }

    if ($action === 'bulk_accounts') {
        $rows = [['student_no', 'name', 'login_email', 'temporary_password']];
        foreach (fetch_all('SELECT id FROM students WHERE user_id IS NULL ORDER BY student_no') as $r) {
            $pw = ensure_student_account((int)$r['id']);
            if ($pw) {
                $s = fetch_one('SELECT student_no, first_name, last_name, email FROM students WHERE id = ?', [$r['id']]);
                $rows[] = [$s['student_no'], full_name($s), $s['email'], $pw];
            }
        }
        audit((int)$user['id'], 'student_accounts_bulk_created', null, null, (count($rows) - 1) . ' accounts');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="student-logins-' . date('Ymd-His') . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        foreach ($rows as $row) {
            fputcsv($out, array_map('csv_cell', $row));
        }
        exit;
    }

    if ($action === 'import') {
        $f = $_FILES['csv'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] > 2 * 1048576) {
            flash('error', 'Choose a CSV file (up to 2 MB).');
            redirect('students.php');
        }
        $h = fopen($f['tmp_name'], 'r');
        $head = fgetcsv($h);
        if ($head) {
            $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$head[0]);   // Excel's BOM
        }
        $cols = array_map(fn($c) => strtolower(trim((string)$c)), $head ?: []);
        $need = ['student_no', 'first_name', 'last_name', 'email'];
        if (array_diff($need, $cols)) {
            flash('error', 'The first row must contain these column names: student_no, first_name, last_name, email (optional: program, year_level, section, parent_name, parent_email, parent_phone).');
            redirect('students.php');
        }
        $added = 0;
        $bad = [];
        $line = 1;
        while (($row = fgetcsv($h)) !== false && $line < 5001) {
            $line++;
            if (count($row) === 1 && trim((string)$row[0]) === '') {
                continue;
            }
            $data = array_combine($cols, array_pad(array_slice($row, 0, count($cols)), count($cols), ''));
            [$errors, $clean] = validate_student($data);
            if ($errors) {
                $bad[] = "line $line: " . $errors[0];
                continue;
            }
            create_student($clean);
            $added++;
        }
        fclose($h);
        audit((int)$user['id'], 'students_imported', null, null, "$added added, " . count($bad) . ' skipped');
        flash($added ? 'success' : 'warn', "$added student(s) imported." . ($bad ? ' Skipped ' . count($bad) . ': ' . implode('; ', array_slice($bad, 0, 5)) . (count($bad) > 5 ? '; ...' : '') : ''));
        redirect('students.php');
    }
    redirect('students.php');
}

// ------------------------------------------------------------------ list
$search = input('q');
$where = '1=1';
$params = [];
if ($search !== '') {
    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    $where = "(student_no LIKE ? ESCAPE '!' OR first_name LIKE ? ESCAPE '!' OR last_name LIKE ? ESCAPE '!' OR program LIKE ? ESCAPE '!')";
    $params = [$like, $like, $like, $like];
}
$flagFilter = input('flag');
if ($flagFilter === 'flagged') {
    $where .= ' AND is_flagged = 1';
} elseif ($flagFilter === 'blocked') {
    $where .= ' AND clearance_blocked = 1';
}
$total = (int)fetch_val('SELECT COUNT(*) FROM students WHERE ' . $where, $params);
$pg = paginate($total, input_int('page', 1));
$list = fetch_all('SELECT * FROM students WHERE ' . $where . ' ORDER BY last_name, first_name LIMIT ' . (int)$pg['per'] . ' OFFSET ' . (int)$pg['offset'], $params);

$editing = null;
if ($isAdmin && input_int('edit')) {
    $editing = fetch_one('SELECT * FROM students WHERE id = ?', [input_int('edit')]);
}
$showForm = $isAdmin && ($editing || input('new'));
$f = $editing ?: ['id' => '', 'student_no' => '', 'first_name' => '', 'last_name' => '', 'program' => '', 'year_level' => '', 'section' => '', 'email' => '', 'parent_name' => '', 'parent_email' => '', 'parent_phone' => ''];

page_header('Students', 'students');
?>
<div class="page-head"><h1>Students</h1>
  <?php if ($isAdmin): ?><a class="btn btn-primary" href="students.php?new=1">Add student</a><?php endif; ?></div>

<?php if ($showForm): ?>
<div class="card"><h2><?= $editing ? 'Edit student' : 'Add student' ?></h2>
  <form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= h($f['id']) ?>">
    <label>Student number <input name="student_no" value="<?= h($f['student_no']) ?>" maxlength="30" required></label>
    <label>Student email (login &amp; notifications) <input type="email" name="email" value="<?= h($f['email']) ?>" required></label>
    <label>First name <input name="first_name" value="<?= h($f['first_name']) ?>" maxlength="80" required></label>
    <label>Last name <input name="last_name" value="<?= h($f['last_name']) ?>" maxlength="80" required></label>
    <label>Program / course <input name="program" value="<?= h($f['program']) ?>" maxlength="120"></label>
    <label>Year level <input type="number" name="year_level" min="1" max="12" value="<?= h($f['year_level']) ?>"></label>
    <label>Section <input name="section" value="<?= h($f['section']) ?>" maxlength="30"></label>
    <span></span>
    <label>Parent / guardian name <input name="parent_name" value="<?= h($f['parent_name']) ?>" maxlength="120"></label>
    <label>Parent email <input type="email" name="parent_email" value="<?= h($f['parent_email']) ?>"></label>
    <label>Parent phone <input name="parent_phone" value="<?= h($f['parent_phone']) ?>" maxlength="30"></label>
    <?php if (!$editing): ?><label class="check span2"><input type="checkbox" name="create_account" value="1" checked> Also create the student's login (a temporary password is shown once)</label><?php endif; ?>
    <div class="span2"><button class="btn btn-primary" type="submit" data-once>Save</button> <a class="btn btn-ghost" href="students.php">Cancel</a></div>
  </form>
</div>
<?php endif; ?>

<form method="get" class="card filters">
  <label>Search <input name="q" value="<?= h($search) ?>" placeholder="Name, number or program"></label>
  <label>Show <select name="flag"><option value="">All students</option><option value="flagged" <?= $flagFilter === 'flagged' ? 'selected' : '' ?>>Flagged</option><option value="blocked" <?= $flagFilter === 'blocked' ? 'selected' : '' ?>>Clearance blocked</option></select></label>
  <div class="filter-actions"><button class="btn btn-primary" type="submit">Filter</button> <a class="btn btn-ghost" href="students.php">Reset</a></div>
</form>

<div class="card">
  <p class="muted"><?= $total ?> student<?= $total === 1 ? '' : 's' ?></p>
  <div class="table-wrap"><table><thead><tr><th>Student</th><th>Program</th><th>Email</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($list as $s): ?>
    <tr><td><a href="student_profile.php?id=<?= (int)$s['id'] ?>"><?= h($s['last_name'] . ', ' . $s['first_name']) ?></a><small class="block muted"><?= h($s['student_no']) ?></small></td>
      <td><?= h($s['program'] ?: '-') ?><?= $s['year_level'] ? '<small class="block muted">Year ' . (int)$s['year_level'] . ($s['section'] ? ' - ' . h($s['section']) : '') . '</small>' : '' ?></td>
      <td><?= h($s['email']) ?><small class="block muted"><?= $s['user_id'] ? 'Has login' : 'No login yet' ?></small></td>
      <td><?= $s['is_flagged'] ? badge('Flagged', 'b-amber') : '' ?> <?= $s['clearance_blocked'] ? badge('Clearance blocked', 'b-red') : '' ?><?= (!$s['is_flagged'] && !$s['clearance_blocked']) ? '<span class="muted">Clear</span>' : '' ?></td>
      <td class="actions"><?php if ($isAdmin): ?><a class="btn btn-sm" href="students.php?edit=<?= (int)$s['id'] ?>">Edit</a>
        <?php if (!$s['user_id']): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="account"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><button class="btn btn-sm" type="submit">Create login</button></form><?php endif; ?>
        <?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$list): ?><tr><td colspan="5" class="muted">No students found.</td></tr><?php endif; ?>
  </tbody></table></div>
  <?= pager_html($pg, ['q' => $search, 'flag' => $flagFilter]) ?>
</div>

<?php if ($isAdmin): ?>
<div class="grid2">
  <div class="card"><h2>Import students from CSV</h2>
    <p class="muted small">First row = column names: <code>student_no, first_name, last_name, email</code> and optionally <code>program, year_level, section, parent_name, parent_email, parent_phone</code>. In Excel use <em>Save as &rarr; CSV UTF-8</em>.</p>
    <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="import">
      <input type="file" name="csv" accept=".csv,text/csv" required> <button class="btn btn-primary" type="submit" data-once>Import</button></form></div>
  <div class="card"><h2>Student logins</h2>
    <p class="muted small">Creates a login for every student who does not have one and downloads a CSV with their temporary passwords. Hand these out privately; students must change them at first login.</p>
    <form method="post" data-confirm="Create logins for all students that do not have one yet?"><?= csrf_field() ?><input type="hidden" name="action" value="bulk_accounts"><button class="btn" type="submit">Create all missing logins (CSV download)</button></form></div>
</div>
<?php endif; ?>
<?php page_footer();
