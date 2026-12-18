<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
$id = input_int('id');
$case = $id ? case_full($id) : null;
if (!$case || !can_view_case($user, $case)) {
    abort(404, 'Case not found.');
}
$isStaff = can_manage_cases($user);                       // counselor / admin: run the workflow
$seesInternal = in_array($user['role'], ['counselor', 'admin', 'dean'], true);   // counseling notes, email log

// ----------------------------------------------------------------- actions (POST)
if (is_post()) {
    csrf_verify();
    $action = input('action');
    $ownsIv = fn(int $ivId) => (int)fetch_val('SELECT incident_id FROM interventions WHERE id = ?', [$ivId]) === $id;
    $ownsSa = fn(int $saId) => (int)fetch_val('SELECT incident_id FROM sanctions WHERE id = ?', [$saId]) === $id;
    $res = result(false, 'Action not allowed.');

    if ($user['role'] === 'student') {
        if ($action === 'acknowledge') {
            $res = acknowledge_warning($user, $id);
        } elseif ($action === 'submit_compliance' && $ownsSa(input_int('sanction_id'))) {
            $res = submit_compliance($user, input_int('sanction_id'), input('note'));
        }
    } elseif ($isStaff) {
        if ($action === 'schedule' && $ownsIv(input_int('intervention_id'))) {
            $res = schedule_intervention($user, input_int('intervention_id'), input('scheduled_at'));
        } elseif ($action === 'complete_session' && $ownsIv(input_int('intervention_id'))) {
            $res = complete_session($user, input_int('intervention_id'), input('outcome'), input('sanction'), input('deadline'), !empty($_POST['no_sanction']));
        } elseif ($action === 'verify' && $ownsSa(input_int('sanction_id'))) {
            $res = verify_compliance($user, input_int('sanction_id'), input('decision'), input('remarks'), input('new_deadline'));
        } elseif ($action === 'dismiss') {
            $res = dismiss_incident($user, $id, input('reason'));
        }
    }
    flash($res['ok'] ? 'success' : 'error', $res['msg']);
    redirect('case.php?id=' . $id);
}

// ----------------------------------------------------------------- data
if ($seesInternal) {
    audit((int)$user['id'], 'case_viewed', 'incident', $id, $case['case_no']);
}
$interventions = fetch_all('SELECT iv.*, u.name AS counselor_name FROM interventions iv LEFT JOIN users u ON u.id = iv.counselor_id WHERE iv.incident_id = ? ORDER BY iv.id', [$id]);
$sanctions = fetch_all('SELECT * FROM sanctions WHERE incident_id = ? ORDER BY id', [$id]);
$notes = $seesInternal ? fetch_all('SELECT * FROM notifications WHERE incident_id = ? ORDER BY id DESC', [$id]) : [];
$closed = in_array($case['status'], ['resolved', 'dismissed'], true);
$openIv = array_values(array_filter($interventions, fn($iv) => in_array($iv['status'], ['queued', 'scheduled'], true)));
$openSa = array_values(array_filter($sanctions, fn($sa) => in_array($sa['status'], ['pending', 'submitted', 'overdue'], true)));

// Flowchart progress
$isWarning = $case['status'] === 'warning_issued' || (!$case['is_repeat'] && $case['severity'] === 'minor' && $case['offense_number'] == 1 && !$interventions);
$sessionDone = (bool)array_filter($interventions, fn($iv) => $iv['status'] === 'completed');
$steps = [
    ['Reported & saved', true],
    ['Decision 1: ' . ($isWarning ? 'first minor offense, warning sent' : 'repeated / serious, flagged & queued'), true],
];
if ($isWarning) {
    $steps[] = ['Student acknowledges warning', (bool)$case['acknowledged_at']];
} else {
    $steps[] = ['Counseling / hearing held', $sessionDone];
    $steps[] = ['Sanction assigned', (bool)$sanctions];
    $steps[] = ['Decision 2: complied by the deadline?', $case['status'] === 'resolved'];
}
$steps[] = ['Compliance report generated & archived', (bool)$case['archived_at']];

$evidenceAllowed = $case['evidence_path'] && ($seesInternal || $user['role'] === 'reporter' || $user['role'] === 'student');
page_header($case['case_no'], 'cases');
?>
<div class="page-head">
  <div>
    <p class="crumbs"><a href="<?= $user['role'] === 'student' ? 'dashboard.php' : 'incidents.php' ?>">&larr; Back</a></p>
    <h1><?= h($case['case_no']) ?> <?= status_badge($case['status']) ?> <?= severity_badge($case['severity']) ?></h1>
  </div>
  <?php if ($case['archived_at']): ?><a class="btn btn-ghost" href="case_report.php?id=<?= $id ?>">Compliance report</a><?php endif; ?>
</div>

<?php if ($case['status'] === 'unresolved_hold'): ?>
  <div class="alert alert-error"><strong>Unresolved / Hold.</strong> The compliance deadline was missed. The student's clearance is blocked until this case is resolved.</div>
<?php endif; ?>

<ol class="steps">
<?php $currentSet = false; foreach ($steps as [$label, $done]):
    $cls = $done ? 'done' : (!$currentSet && !$closed ? 'current' : '');
    if (!$done) $currentSet = true; ?>
  <li class="<?= $cls ?>"><?= h($label) ?></li>
<?php endforeach; ?>
</ol>

<div class="grid2">
  <div class="card">
    <h2>Incident</h2>
    <dl class="details">
      <dt>Student</dt><dd><?php if (in_array($user['role'], ['counselor', 'admin', 'dean'], true)): ?><a href="student_profile.php?id=<?= (int)$case['student_id'] ?>"><?= h(full_name($case)) ?></a><?php else: ?><?= h(full_name($case)) ?><?php endif; ?> <span class="muted">(<?= h($case['student_no']) ?>)</span></dd>
      <dt>Program</dt><dd><?= h($case['program'] ?: '-') ?><?= $case['year_level'] ? ', Year ' . (int)$case['year_level'] : '' ?><?= $case['section'] ? ' - ' . h($case['section']) : '' ?></dd>
      <dt>Violation</dt><dd><?= h($case['vt_code'] . ' - ' . $case['vt_name']) ?></dd>
      <dt>Occurred</dt><dd><?= h(fmt_dt($case['occurred_at'])) ?></dd>
      <dt>Offense no.</dt><dd><?= h(OffensePolicy::ordinal((int)$case['offense_number'])) ?> offense <?= $case['is_repeat'] ? '(repeat)' : '' ?></dd>
      <dt>Reported by</dt><dd><?= h($case['reporter_name']) ?> on <?= h(fmt_dt($case['created_at'])) ?></dd>
      <dt>Notes</dt><dd><?= $case['notes'] ? nl2br(h($case['notes'])) : '<span class="muted">None</span>' ?></dd>
      <dt>Evidence</dt><dd><?= $evidenceAllowed ? '<a href="evidence.php?id=' . $id . '" target="_blank" rel="noopener">' . h($case['evidence_name']) . '</a>' : '<span class="muted">None</span>' ?></dd>
    </dl>
  </div>
  <?php if ($seesInternal): ?>
  <div class="card">
    <h2>Student &amp; contacts</h2>
    <dl class="details">
      <dt>Student email</dt><dd><?= h($case['student_email']) ?></dd>
      <dt>Parent/guardian</dt><dd><?= h($case['parent_name'] ?: '-') ?></dd>
      <dt>Parent email</dt><dd><?= h($case['parent_email'] ?: '-') ?></dd>
      <dt>Parent phone</dt><dd><?= h($case['parent_phone'] ?: '-') ?></dd>
      <dt>Account</dt><dd><?= $case['is_flagged'] ? badge('Flagged', 'b-amber') : badge('Not flagged', 'b-gray') ?> <?= $case['clearance_blocked'] ? badge('Clearance blocked', 'b-red') : '' ?></dd>
    </dl>
  </div>
  <?php endif; ?>
</div>

<?php // ---- student: acknowledge warning ?>
<?php if ($user['role'] === 'student' && $case['status'] === 'warning_issued' && !$case['acknowledged_at']): ?>
<div class="card"><h2>Acknowledge this warning</h2>
  <p>This is an automated warning for a first minor offense. Please confirm that you have read it.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="acknowledge"><button class="btn btn-primary" type="submit" data-once>I acknowledge this warning</button></form>
</div>
<?php elseif ($case['status'] === 'warning_issued'): ?>
<div class="card"><h2>Warning</h2><p><?= $case['acknowledged_at'] ? 'Acknowledged by the student on ' . h(fmt_dt($case['acknowledged_at'])) . '.' : 'Waiting for the student to acknowledge.' ?></p></div>
<?php endif; ?>

<?php // ---- interventions ?>
<?php if ($interventions): ?>
<div class="card"><h2>Counseling / hearing / summons</h2>
<?php foreach ($interventions as $iv):
    $open = in_array($iv['status'], ['queued', 'scheduled'], true); ?>
  <div class="sub-card">
    <p><strong><?= h(INTERVENTION_TYPE[$iv['type']] ?? $iv['type']) ?></strong> <?= intervention_badge($iv['status']) ?></p>
    <dl class="details compact">
      <dt>Reason</dt><dd><?= h($iv['reason'] ?: '-') ?></dd>
      <dt>Scheduled</dt><dd><?= h(fmt_dt($iv['scheduled_at'])) ?></dd>
      <?php if ($iv['conducted_at']): ?><dt>Conducted</dt><dd><?= h(fmt_dt($iv['conducted_at'])) ?> <?= $iv['counselor_name'] ? 'by ' . h($iv['counselor_name']) : '' ?></dd><?php endif; ?>
      <?php if ($seesInternal && $iv['outcome_notes']): ?><dt>Confidential notes</dt><dd><?= nl2br(h($iv['outcome_notes'])) ?></dd><?php endif; ?>
    </dl>
    <?php if ($open && $isStaff && !$closed): ?>
      <details><summary class="btn btn-sm">Schedule</summary>
        <form method="post" class="form-grid mt"><?= csrf_field() ?><input type="hidden" name="action" value="schedule"><input type="hidden" name="intervention_id" value="<?= (int)$iv['id'] ?>">
          <label>Date and time <input type="datetime-local" name="scheduled_at" min="<?= h(date('Y-m-d\TH:i')) ?>" value="<?= h($iv['scheduled_at'] ? date('Y-m-d\TH:i', strtotime($iv['scheduled_at'])) : '') ?>" required></label>
          <div><button class="btn btn-primary" type="submit" data-once>Save schedule &amp; notify student and parent</button></div>
        </form></details>
      <details open><summary class="btn btn-sm btn-primary">Record the session &amp; assign a sanction</summary>
        <form method="post" class="form-grid mt"><?= csrf_field() ?><input type="hidden" name="action" value="complete_session"><input type="hidden" name="intervention_id" value="<?= (int)$iv['id'] ?>">
          <label class="span2">Session outcome / notes (confidential)<textarea name="outcome" rows="3" required></textarea></label>
          <label class="check span2"><input type="checkbox" name="no_sanction" value="1" data-toggle-sanction> No sanction required (resolve the case now)</label>
          <div class="span2 form-grid" data-sanction-fields>
            <label class="span2">Corrective action / sanction<textarea name="sanction" rows="2" maxlength="500"><?= h($case['default_sanction']) ?></textarea></label>
            <label>Compliance deadline <input type="date" name="deadline" min="<?= h(today()) ?>" value="<?= h(date('Y-m-d', strtotime('+' . max(1, (int)$case['sanction_days']) . ' days'))) ?>"></label>
          </div>
          <div class="span2"><button class="btn btn-primary" type="submit" data-once>Save session</button></div>
        </form></details>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?php // ---- sanctions / Decision 2 ?>
<?php if ($sanctions): ?>
<div class="card"><h2>Sanctions &amp; compliance</h2>
<?php foreach ($sanctions as $sa):
    $needs = in_array($sa['status'], ['pending', 'submitted', 'overdue'], true); ?>
  <div class="sub-card">
    <p><?= sanction_badge($sa['status']) ?> <?= $sa['complied_late'] ? badge('Complied late', 'b-amber') : '' ?></p>
    <p><?= h($sa['description']) ?></p>
    <dl class="details compact">
      <dt>Deadline</dt><dd><?= h(fmt_date($sa['deadline'])) ?></dd>
      <?php if ($sa['student_note']): ?><dt>Student's note</dt><dd><?= nl2br(h($sa['student_note'])) ?> <span class="muted">(<?= h(fmt_dt($sa['submitted_at'])) ?>)</span></dd><?php endif; ?>
      <?php if ($sa['counselor_remarks']): ?><dt>Counselor remarks</dt><dd><?= nl2br(h($sa['counselor_remarks'])) ?></dd><?php endif; ?>
      <?php if ($sa['complied_at']): ?><dt>Completed</dt><dd><?= h(fmt_dt($sa['complied_at'])) ?></dd><?php endif; ?>
    </dl>

    <?php if ($user['role'] === 'student' && in_array($sa['status'], ['pending', 'overdue'], true)): ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="submit_compliance"><input type="hidden" name="sanction_id" value="<?= (int)$sa['id'] ?>">
        <label>What did you complete? <textarea name="note" rows="2" maxlength="1000" required></textarea></label>
        <button class="btn btn-primary" type="submit" data-once>Submit compliance</button></form>
    <?php endif; ?>

    <?php if ($isStaff && $needs && !$closed): ?>
      <details <?= $sa['status'] === 'submitted' ? 'open' : '' ?>><summary class="btn btn-sm btn-primary">Verify compliance (Decision 2)</summary>
        <form method="post" class="form-grid mt"><?= csrf_field() ?><input type="hidden" name="action" value="verify"><input type="hidden" name="sanction_id" value="<?= (int)$sa['id'] ?>">
          <label class="span2">Remarks<textarea name="remarks" rows="2"></textarea></label>
          <label>If returning: new deadline <input type="date" name="new_deadline" min="<?= h(today()) ?>" value="<?= h(date('Y-m-d', strtotime('+3 days'))) ?>"></label>
          <div class="span2 btn-row">
            <button class="btn btn-success" type="submit" name="decision" value="accept" data-once>Complied: mark Resolved / Cleared</button>
            <button class="btn btn-warn" type="submit" name="decision" value="return">Not accepted: return with new deadline</button>
          </div>
        </form></details>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($isStaff && !$closed): ?>
<div class="card"><h2>Dismiss case</h2>
  <p class="muted">Use only for mistakes (wrong student, report withdrawn). A dismissed case no longer counts toward the student's history.</p>
  <details><summary class="btn btn-sm btn-danger">Dismiss this case...</summary>
    <form method="post" class="mt" data-confirm="Dismiss this case? This cancels open sessions and sanctions."><?= csrf_field() ?><input type="hidden" name="action" value="dismiss">
      <label>Reason (required) <input name="reason" maxlength="400" required></label>
      <button class="btn btn-danger" type="submit">Dismiss case</button></form></details>
</div>
<?php endif; ?>

<?php if ($seesInternal && $notes): ?>
<div class="card"><h2>Notifications sent for this case</h2>
  <div class="table-wrap"><table><thead><tr><th>When</th><th>To</th><th>Subject</th><th>Status</th></tr></thead><tbody>
  <?php foreach ($notes as $n): ?>
    <tr><td><?= h(fmt_dt($n['created_at'])) ?></td><td><?= h(ucfirst($n['recipient_type'])) ?><small class="block muted"><?= h($n['recipient_email'] ?: 'no email') ?></small></td>
      <td><?= h($n['subject']) ?></td><td><?= badge($n['status'], $n['status'] === 'failed' ? 'b-red' : ($n['status'] === 'sent' ? 'b-green' : 'b-gray')) ?><?= $n['error'] ? '<small class="block muted">' . h($n['error']) . '</small>' : '' ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
<?php endif; ?>
<?php page_footer();
