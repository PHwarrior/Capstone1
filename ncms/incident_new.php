<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('reporter', 'counselor', 'admin');

if (is_post()) {
    csrf_verify();
    $res = report_incident($user, $_POST, $_FILES['evidence'] ?? null);
    if ($res['ok']) {
        flash('success', $res['msg']);
        redirect('case.php?id=' . (int)$res['incident_id']);
    }
    flash('error', $res['msg']);
}

$students = fetch_all('SELECT student_no, first_name, last_name FROM students ORDER BY last_name, first_name');
$types = fetch_all("SELECT * FROM violation_types WHERE is_active = 1 ORDER BY CASE severity WHEN 'minor' THEN 1 WHEN 'intermediate' THEN 2 ELSE 3 END, code");
$grouped = [];
foreach ($types as $t) {
    $grouped[$t['severity']][] = $t;
}
$selStudent = input('student');
$selType = input_int('violation_type_id');
$when = input('occurred_at', date('Y-m-d\TH:i'));

page_header('Report a violation', 'new');
?>
<div class="card">
  <h1>Report a violation</h1>
  <p class="muted">Fill in the details below. The system saves the record, classifies the offense, checks the student's history, and sends the right notifications automatically.</p>
  <?php if (!$students): ?>
    <div class="alert alert-warn">There are no students in the system yet. An administrator must add students first.</div>
  <?php endif; ?>
  <form method="post" enctype="multipart/form-data" class="form-grid">
    <?= csrf_field() ?>
    <label class="span2">Student (type the name or student number, then pick from the list)
      <input name="student" list="student-list" value="<?= h($selStudent) ?>" required autocomplete="off" placeholder="e.g. 2024-0001 or Dela Cruz">
      <datalist id="student-list">
        <?php foreach ($students as $s): ?><option value="<?= h(student_label($s)) ?>"></option><?php endforeach; ?>
      </datalist>
    </label>
    <label>Violation type
      <select name="violation_type_id" required>
        <option value="">Choose...</option>
        <?php foreach (['minor', 'intermediate', 'major'] as $sev): if (empty($grouped[$sev])) continue; ?>
          <optgroup label="<?= h(SEVERITIES[$sev]) ?>">
            <?php foreach ($grouped[$sev] as $t): ?>
              <option value="<?= (int)$t['id'] ?>" <?= $selType === (int)$t['id'] ? 'selected' : '' ?>><?= h($t['code'] . ' - ' . $t['name']) ?></option>
            <?php endforeach; ?>
          </optgroup>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Date and time of the incident
      <input type="datetime-local" name="occurred_at" value="<?= h($when) ?>" max="<?= h(date('Y-m-d\TH:i')) ?>" required>
    </label>
    <label class="span2">Notes (what happened, where, who witnessed)
      <textarea name="notes" rows="5" maxlength="2000"><?= h(input('notes')) ?></textarea>
    </label>
    <label class="span2">Evidence (optional: JPG, PNG or PDF, up to <?= (int)round(cfg('upload_max_bytes') / 1048576) ?> MB)
      <input type="file" name="evidence" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf">
    </label>
    <div class="span2"><button class="btn btn-primary" type="submit" data-once>Submit report</button> <a class="btn btn-ghost" href="dashboard.php">Cancel</a></div>
  </form>
</div>
<?php page_footer();
