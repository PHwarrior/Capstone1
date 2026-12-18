<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('admin');

if (is_post()) {
    csrf_verify();
    $action = input('action');
    if ($action === 'save') {
        $id = input_int('id') ?: null;
        $code = strtoupper(input('code'));
        $name = input('name');
        $sev = input('severity');
        $days = input_int('sanction_days', 7);
        $e = [];
        if ($code === '' || mb_strlen($code) > 20) $e[] = 'Enter a code of up to 20 characters.';
        if ($name === '' || mb_strlen($name) > 150) $e[] = 'Enter the violation name.';
        if (!isset(SEVERITIES[$sev])) $e[] = 'Choose a severity.';
        if ($days < 1 || $days > 90) $e[] = 'Days to comply must be between 1 and 90.';
        if ($code !== '' && fetch_val('SELECT id FROM violation_types WHERE code = ? AND id <> ?', [$code, $id ?? 0])) $e[] = 'That code already exists.';
        if ($e) {
            flash('error', implode(' ', $e));
            redirect('violation_types.php' . ($id ? '?edit=' . $id : '?new=1'));
        }
        $data = ['code' => $code, 'name' => $name, 'description' => input('description') ?: null, 'severity' => $sev,
                 'sanction_days' => $days, 'default_sanction' => mb_substr(input('default_sanction'), 0, 255) ?: null];
        if ($id) {
            update('violation_types', $data, 'id = ?', [$id]);
        } else {
            insert('violation_types', $data + ['is_active' => 1]);
        }
        audit((int)$user['id'], 'violation_type_saved', 'violation_type', $id, $code);
        flash('success', 'Violation type saved.');
    } elseif ($action === 'toggle') {
        q('UPDATE violation_types SET is_active = 1 - is_active WHERE id = ?', [input_int('id')]);
        flash('success', 'Violation type updated.');
    }
    redirect('violation_types.php');
}

$types = fetch_all("SELECT vt.*, (SELECT COUNT(*) FROM incidents i WHERE i.violation_type_id = vt.id) AS uses FROM violation_types vt ORDER BY CASE severity WHEN 'minor' THEN 1 WHEN 'intermediate' THEN 2 ELSE 3 END, code");
$editing = input_int('edit') ? fetch_one('SELECT * FROM violation_types WHERE id = ?', [input_int('edit')]) : null;
$f = $editing ?: ['id' => '', 'code' => '', 'name' => '', 'description' => '', 'severity' => 'minor', 'sanction_days' => 7, 'default_sanction' => ''];

page_header('Violation types', 'types');
?>
<div class="page-head"><h1>Violation types</h1><a class="btn btn-primary" href="violation_types.php?new=1">Add violation type</a></div>
<div class="alert alert-info">The sample list below is only a starting point. Replace it with the offenses and categories from the Golden Link College student handbook. The <strong>severity</strong> decides how the system routes each case (Minor / Intermediate / Major).</div>

<?php if ($editing || input('new')): ?>
<div class="card"><h2><?= $editing ? 'Edit' : 'Add' ?> violation type</h2>
  <form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= h($f['id']) ?>">
    <label>Code <input name="code" value="<?= h($f['code']) ?>" maxlength="20" required></label>
    <label>Severity <select name="severity"><?php foreach (SEVERITIES as $k => $label): ?><option value="<?= h($k) ?>" <?= $f['severity'] === $k ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
    <label class="span2">Name <input name="name" value="<?= h($f['name']) ?>" maxlength="150" required></label>
    <label class="span2">Description (handbook reference) <textarea name="description" rows="2"><?= h($f['description']) ?></textarea></label>
    <label>Default days to comply <input type="number" name="sanction_days" min="1" max="90" value="<?= (int)$f['sanction_days'] ?>" required></label>
    <label>Default sanction <input name="default_sanction" value="<?= h($f['default_sanction']) ?>" maxlength="255"></label>
    <div class="span2"><button class="btn btn-primary" type="submit" data-once>Save</button> <a class="btn btn-ghost" href="violation_types.php">Cancel</a></div>
  </form></div>
<?php endif; ?>

<div class="card"><div class="table-wrap"><table><thead><tr><th>Code</th><th>Name</th><th>Severity</th><th>Days</th><th>Default sanction</th><th>Used</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($types as $t): ?>
  <tr class="<?= $t['is_active'] ? '' : 'muted-row' ?>"><td><?= h($t['code']) ?></td><td><?= h($t['name']) ?></td><td><?= severity_badge($t['severity']) ?></td><td><?= (int)$t['sanction_days'] ?></td>
    <td><?= h($t['default_sanction'] ?: '-') ?></td><td><?= (int)$t['uses'] ?></td><td><?= $t['is_active'] ? badge('Active', 'b-green') : badge('Hidden', 'b-gray') ?></td>
    <td class="actions"><a class="btn btn-sm" href="violation_types.php?edit=<?= (int)$t['id'] ?>">Edit</a>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn btn-sm" type="submit"><?= $t['is_active'] ? 'Hide' : 'Show' ?></button></form></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php page_footer();
