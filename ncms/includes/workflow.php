<?php
/**
 * The system flowchart, step by step. Pages call these functions; nothing else changes a case's status.
 *
 *  report_incident()      Input -> validate -> save -> categorize -> history check -> Decision 1
 *  schedule_intervention() counseling / hearing / summons gets a date
 *  complete_session()     Guidance conducts the session, assigns a sanction + deadline
 *  submit_compliance()    Student says the sanction is done
 *  verify_compliance()    Decision 2 = Yes  -> Resolved / Cleared, report generated, record archived
 *  check_deadlines()      Decision 2 = No   -> Unresolved / Hold, clearance blocked, follow-up summons
 *
 * Every function returns ['ok' => bool, 'msg' => string, ...extra].
 */

function result(bool $ok, string $msg, array $extra = []): array
{
    return array_merge(['ok' => $ok, 'msg' => $msg], $extra);
}

// ---------------------------------------------------------------------------------------------
// Lookups
// ---------------------------------------------------------------------------------------------

function case_full(int $id): ?array
{
    return fetch_one(
        'SELECT i.*, vt.code AS vt_code, vt.name AS vt_name, vt.sanction_days, vt.default_sanction,
                s.student_no, s.first_name, s.last_name, s.program, s.year_level, s.section,
                s.email AS student_email, s.parent_name, s.parent_email, s.parent_phone,
                s.is_flagged, s.clearance_blocked, u.name AS reporter_name
           FROM incidents i
           JOIN students s ON s.id = i.student_id
           JOIN violation_types vt ON vt.id = i.violation_type_id
           JOIN users u ON u.id = i.reporter_id
          WHERE i.id = ?',
        [$id]
    );
}

function case_line(array $i): string
{
    return $i['case_no'] . ' - ' . $i['vt_name'] . ' (' . (SEVERITIES[$i['severity']] ?? $i['severity']) . '), '
         . OffensePolicy::ordinal((int)$i['offense_number']) . ' offense, on ' . fmt_dt($i['occurred_at']);
}

function find_student_by_input(string $value): ?array
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $studentNo = trim(explode(' — ', $value)[0]);     // the picker shows "2023-0001 — Dela Cruz, Juan"
    return fetch_one('SELECT * FROM students WHERE student_no = ?', [$studentNo]);
}

function parse_local_datetime(string $value): ?string
{
    foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
        $d = DateTime::createFromFormat($format, trim($value));
        $e = DateTime::getLastErrors();
        if ($d && (!$e || ($e['warning_count'] === 0 && $e['error_count'] === 0))) {
            return $d->format('Y-m-d H:i:s');
        }
    }
    return null;
}

function parse_date(string $value): ?string
{
    $d = DateTime::createFromFormat('Y-m-d', trim($value));
    $e = DateTime::getLastErrors();
    return ($d && (!$e || ($e['warning_count'] === 0 && $e['error_count'] === 0))) ? $d->format('Y-m-d') : null;
}

// ---------------------------------------------------------------------------------------------
// Evidence upload
// ---------------------------------------------------------------------------------------------

function store_evidence(array $file): array
{
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'error' => 'The evidence file is too large (limit ' . round(cfg('upload_max_bytes') / 1048576) . ' MB).'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'The evidence file could not be uploaded (error ' . (int)$err . ').'];
    }
    if ($file['size'] > cfg('upload_max_bytes')) {
        return ['ok' => false, 'error' => 'The evidence file is too large (limit ' . round(cfg('upload_max_bytes') / 1048576) . ' MB).'];
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'Invalid upload.'];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];
    if (!isset($allowed[$mime])) {
        return ['ok' => false, 'error' => 'Evidence must be a JPG, PNG or PDF file.'];
    }
    $dir = storage_path('evidence');
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        return ['ok' => false, 'error' => 'The evidence folder is not writable.'];
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
        return ['ok' => false, 'error' => 'The evidence file could not be saved.'];
    }
    $orig = mb_substr(preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', basename((string)$file['name'])), 0, 120);
    return ['ok' => true, 'path' => $stored, 'name' => $orig !== '' ? $orig : 'evidence.' . $allowed[$mime]];
}

// ---------------------------------------------------------------------------------------------
// Input -> save -> history check -> Decision 1
// ---------------------------------------------------------------------------------------------

/**
 * @param array $in keys: student, violation_type_id, occurred_at, notes
 */
function report_incident(array $reporter, array $in, ?array $file = null): array
{
    if (!is_role($reporter, 'reporter', 'counselor', 'admin')) {
        return result(false, 'You are not allowed to log incidents.');
    }

    // 1. Validate
    $errors = [];
    $student = find_student_by_input((string)($in['student'] ?? ''));
    if (!$student) {
        $errors[] = 'Choose a student from the list (student number not found).';
    }
    $type = fetch_one('SELECT * FROM violation_types WHERE id = ? AND is_active = 1', [(int)($in['violation_type_id'] ?? 0)]);
    if (!$type) {
        $errors[] = 'Choose a violation type.';
    }
    $occurred = parse_local_datetime((string)($in['occurred_at'] ?? ''));
    if (!$occurred) {
        $errors[] = 'Enter a valid date and time of the incident.';
    } elseif (strtotime($occurred) > time() + 300) {
        $errors[] = 'The incident date/time cannot be in the future.';
    }
    $notes = trim((string)($in['notes'] ?? ''));
    if (mb_strlen($notes) > 2000) {
        $errors[] = 'Notes are limited to 2000 characters.';
    }
    $hasFile = $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($notes === '' && !$hasFile) {
        $errors[] = 'Add notes describing the incident, or attach evidence.';
    }
    $evidence = null;
    if (!$errors && $hasFile) {
        $stored = store_evidence($file);
        if ($stored['ok']) {
            $evidence = $stored;
        } else {
            $errors[] = $stored['error'];
        }
    }
    if ($errors) {
        return result(false, implode(' ', $errors), ['errors' => $errors]);
    }

    // 2-4. Save the record, categorize (severity from the violation type), check history, Decision 1
    try {
        $created = in_transaction(function () use ($reporter, $student, $type, $occurred, $notes, $evidence) {
            $prior = (int)fetch_val("SELECT COUNT(*) FROM incidents WHERE student_id = ? AND status <> 'dismissed'", [$student['id']]);
            $route = OffensePolicy::route($type['severity'], $prior);
            $number = $prior + 1;

            $id = insert('incidents', [
                'case_no' => null,
                'student_id' => (int)$student['id'],
                'violation_type_id' => (int)$type['id'],
                'reporter_id' => (int)$reporter['id'],
                'severity' => $type['severity'],
                'occurred_at' => $occurred,
                'notes' => $notes !== '' ? $notes : null,
                'evidence_path' => $evidence['path'] ?? null,
                'evidence_name' => $evidence['name'] ?? null,
                'offense_number' => $number,
                'is_repeat' => $prior > 0 ? 1 : 0,
                'status' => $route === OffensePolicy::ROUTE_WARNING ? 'warning_issued' : 'pending_counseling',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            update('incidents', ['case_no' => cfg('case_prefix', 'GLC') . '-' . date('Y') . '-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT)], 'id = ?', [$id]);

            if ($route === OffensePolicy::ROUTE_ESCALATE) {
                // Flag the account and queue the mandatory counseling / hearing.
                update('students', ['is_flagged' => 1, 'updated_at' => now()], 'id = ?', [$student['id']]);
                $why = OffensePolicy::ordinal($number) . ' offense (' . $type['severity'] . ') - ' . $type['name'];
                insert('interventions', [
                    'incident_id' => $id,
                    'type' => OffensePolicy::interventionType($type['severity']),
                    'status' => 'queued',
                    'reason' => mb_substr($why, 0, 255),
                    'created_at' => now(),
                ]);
            }
            return [$id, $route];
        });
    } catch (Throwable $e) {
        if ($evidence) {
            @unlink(storage_path('evidence/' . $evidence['path']));
        }
        throw $e;
    }
    [$id, $route] = $created;
    $case = case_full($id);
    audit((int)$reporter['id'], 'incident_reported', 'incident', $id, $case['case_no'] . ' route=' . $route);

    // 5. Automated notifications
    $line = case_line($case);
    if ($route === OffensePolicy::ROUTE_WARNING) {
        notify_student(
            $student, $id, 'warning',
            'Warning notice - ' . $case['case_no'],
            "A violation was recorded under your name:\n\n  {$line}\n\nThis is your first offense, so this is an automated WARNING. "
            . "Please log in to the system and acknowledge it. Repeated or more serious violations lead to mandatory counseling and disciplinary action."
        );
        return result(true, 'Case ' . $case['case_no'] . ' saved. First minor offense: an automated warning was sent to the student.', ['incident_id' => $id, 'route' => $route]);
    }

    $kind = OffensePolicy::interventionType($case['severity']) === 'hearing' ? 'a disciplinary hearing' : 'a mandatory counseling session';
    $text = "A violation was recorded:\n\n  {$line}\n\nThe student's account has been flagged. {$kind} will be scheduled by the Guidance Office; you will be notified of the date.";
    notify_student_and_parent($student, $id, 'escalation', 'Case filed - ' . $case['case_no'], $text);
    notify_staff($id, (int)$student['id'], 'escalation_staff', 'Flagged case needs scheduling - ' . $case['case_no'],
        "A repeated or serious violation was reported by {$reporter['name']}:\n\n  {$line}\n  Student: " . full_name($student) . ' (' . $student['student_no'] . ")\n\nPlease schedule the counseling / hearing in the system.");
    return result(true, 'Case ' . $case['case_no'] . ' saved. Account flagged, student and parent notified, and counseling/hearing queued for Guidance.', ['incident_id' => $id, 'route' => $route]);
}

// ---------------------------------------------------------------------------------------------
// Guidance: schedule, conduct session, assign sanction
// ---------------------------------------------------------------------------------------------

function schedule_intervention(array $user, int $interventionId, string $scheduledAtInput): array
{
    if (!can_manage_cases($user)) {
        return result(false, 'Only Guidance staff can schedule sessions.');
    }
    $iv = fetch_one('SELECT * FROM interventions WHERE id = ?', [$interventionId]);
    if (!$iv || !in_array($iv['status'], ['queued', 'scheduled'], true)) {
        return result(false, 'This session can no longer be scheduled.');
    }
    $when = parse_local_datetime($scheduledAtInput);
    if (!$when || strtotime($when) < time() - 60) {
        return result(false, 'Choose a valid date and time in the future.');
    }
    update('interventions', ['status' => 'scheduled', 'scheduled_at' => $when, 'counselor_id' => (int)$user['id']], 'id = ?', [$interventionId]);

    $case = case_full((int)$iv['incident_id']);
    $student = fetch_one('SELECT * FROM students WHERE id = ?', [$case['student_id']]);
    $label = INTERVENTION_TYPE[$iv['type']] ?? $iv['type'];
    notify_student_and_parent($student, (int)$case['id'], 'schedule', $label . ' scheduled - ' . $case['case_no'],
        "A {$label} has been scheduled for " . fmt_dt($when) . ".\n\nCase: " . case_line($case) . "\n\nAttendance is mandatory. Please report to the Guidance Office on time.");
    audit((int)$user['id'], 'intervention_scheduled', 'incident', (int)$case['id'], $label . ' at ' . $when);
    return result(true, $label . ' scheduled for ' . fmt_dt($when) . '. Student and parent notified.');
}

function complete_session(array $user, int $interventionId, string $outcome, string $sanction, string $deadlineInput, bool $noSanction = false): array
{
    if (!can_manage_cases($user)) {
        return result(false, 'Only Guidance staff can record sessions.');
    }
    $iv = fetch_one('SELECT * FROM interventions WHERE id = ?', [$interventionId]);
    if (!$iv || !in_array($iv['status'], ['queued', 'scheduled'], true)) {
        return result(false, 'This session was already recorded or cancelled.');
    }
    $case = case_full((int)$iv['incident_id']);
    if (!in_array($case['status'], OPEN_STATUSES, true)) {
        return result(false, 'This case is already closed.');
    }
    $outcome = trim($outcome);
    if ($outcome === '') {
        return result(false, 'Write the session outcome / notes.');
    }
    $deadline = null;
    $sanction = trim($sanction);
    if (!$noSanction) {
        if ($sanction === '' || mb_strlen($sanction) > 500) {
            return result(false, 'Describe the corrective action / sanction (up to 500 characters), or tick "No sanction required".');
        }
        $deadline = parse_date($deadlineInput);
        if (!$deadline || $deadline < today()) {
            return result(false, 'Choose a valid compliance deadline (today or later).');
        }
    }

    in_transaction(function () use ($user, $iv, $case, $outcome, $sanction, $deadline, $noSanction) {
        update('interventions', ['status' => 'completed', 'conducted_at' => now(), 'outcome_notes' => $outcome, 'counselor_id' => (int)$user['id']], 'id = ?', [$iv['id']]);
        if (!$noSanction) {
            insert('sanctions', [
                'incident_id' => (int)$case['id'], 'assigned_by' => (int)$user['id'], 'description' => $sanction,
                'deadline' => $deadline, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            // A case already on Hold stays on Hold until the student actually complies.
            if ($case['status'] !== 'unresolved_hold') {
                update('incidents', ['status' => 'awaiting_compliance', 'updated_at' => now()], 'id = ?', [$case['id']]);
            }
        }
    });

    $student = fetch_one('SELECT * FROM students WHERE id = ?', [$case['student_id']]);
    if ($noSanction) {
        resolve_incident($user, (int)$case['id'], 'Session completed, no sanction required.');
        return result(true, 'Session recorded. No sanction required, so the case was resolved and archived.');
    }
    notify_student_and_parent($student, (int)$case['id'], 'sanction', 'Corrective action assigned - ' . $case['case_no'],
        "Following the Guidance session, the following corrective action was assigned:\n\n  {$sanction}\n\nDeadline: " . fmt_date($deadline)
        . "\n\nComplete it on or before the deadline, then log in and press \"Submit compliance\" on the case. Missing the deadline places your case on Hold and blocks your clearance.");
    audit((int)$user['id'], 'session_completed', 'incident', (int)$case['id'], 'sanction deadline ' . $deadline);
    return result(true, 'Session recorded and sanction assigned (deadline ' . fmt_date($deadline) . '). Student and parent notified.');
}

// ---------------------------------------------------------------------------------------------
// Student actions
// ---------------------------------------------------------------------------------------------

function acknowledge_warning(array $user, int $incidentId): array
{
    $student = student_of_user((int)$user['id']);
    $case = case_full($incidentId);
    if (!$student || !$case || (int)$case['student_id'] !== (int)$student['id']) {
        return result(false, 'Case not found.');
    }
    if ($case['status'] !== 'warning_issued' || $case['acknowledged_at']) {
        return result(false, 'This warning was already acknowledged.');
    }
    update('incidents', ['acknowledged_at' => now(), 'updated_at' => now()], 'id = ?', [$incidentId]);
    archive_case($incidentId);      // flowchart: warning path goes straight to reporting + archive
    audit((int)$user['id'], 'warning_acknowledged', 'incident', $incidentId, $case['case_no']);
    return result(true, 'Warning acknowledged. Thank you - please follow the school rules to avoid further action.');
}

function submit_compliance(array $user, int $sanctionId, string $note): array
{
    $student = student_of_user((int)$user['id']);
    $s = fetch_one('SELECT s.*, i.student_id, i.case_no FROM sanctions s JOIN incidents i ON i.id = s.incident_id WHERE s.id = ?', [$sanctionId]);
    if (!$student || !$s || (int)$s['student_id'] !== (int)$student['id']) {
        return result(false, 'Sanction not found.');
    }
    if (!in_array($s['status'], ['pending', 'overdue'], true)) {
        return result(false, 'This sanction is not waiting for your compliance.');
    }
    $note = trim($note);
    if ($note === '' || mb_strlen($note) > 1000) {
        return result(false, 'Describe what you completed (up to 1000 characters).');
    }
    update('sanctions', ['status' => 'submitted', 'student_note' => $note, 'submitted_at' => now(), 'updated_at' => now()], 'id = ?', [$sanctionId]);
    notify_staff((int)$s['incident_id'], (int)$student['id'], 'compliance_submitted', 'Compliance submitted - ' . $s['case_no'],
        full_name($student) . ' (' . $student['student_no'] . ") submitted compliance for case {$s['case_no']}:\n\n  \"{$note}\"\n\nPlease verify it in the system.");
    audit((int)$user['id'], 'compliance_submitted', 'incident', (int)$s['incident_id'], 'sanction ' . $sanctionId);
    return result(true, 'Compliance submitted. The Guidance Office will verify it.');
}

// ---------------------------------------------------------------------------------------------
// Decision 2 - compliance check
// ---------------------------------------------------------------------------------------------

/** $decision: 'accept' (complied) or 'return' (not accepted, new deadline). */
function verify_compliance(array $user, int $sanctionId, string $decision, string $remarks, string $newDeadline = ''): array
{
    if (!can_manage_cases($user)) {
        return result(false, 'Only Guidance staff can verify compliance.');
    }
    $s = fetch_one('SELECT s.*, i.student_id FROM sanctions s JOIN incidents i ON i.id = s.incident_id WHERE s.id = ?', [$sanctionId]);
    if (!$s || !in_array($s['status'], ['pending', 'submitted', 'overdue'], true)) {
        return result(false, 'This sanction is not open for verification.');
    }
    $case = case_full((int)$s['incident_id']);
    $student = fetch_one('SELECT * FROM students WHERE id = ?', [$s['student_id']]);
    $remarks = trim($remarks);

    if ($decision === 'accept') {
        $reference = $s['submitted_at'] ?: now();            // when the student did it (or when staff recorded it)
        $late = !OffensePolicy::isOnTime($reference, $s['deadline']);
        update('sanctions', ['status' => 'complied', 'complied_at' => now(), 'complied_late' => $late ? 1 : 0,
            'counselor_remarks' => $remarks !== '' ? $remarks : null, 'updated_at' => now()], 'id = ?', [$sanctionId]);
        resolve_incident($user, (int)$case['id'], 'Sanction complied' . ($late ? ' (late)' : ' on time'));
        return result(true, 'Compliance accepted' . ($late ? ' (marked as late)' : '') . '. Case resolved/cleared and archived.');
    }

    if ($decision === 'return') {
        $deadline = parse_date($newDeadline);
        if ($remarks === '') {
            return result(false, 'Write remarks explaining what is still missing.');
        }
        if (!$deadline || $deadline < today()) {
            return result(false, 'Choose a new deadline (today or later).');
        }
        update('sanctions', ['status' => 'pending', 'deadline' => $deadline, 'submitted_at' => null, 'counselor_remarks' => $remarks, 'updated_at' => now()], 'id = ?', [$sanctionId]);
        notify_student($student, (int)$case['id'], 'compliance_returned', 'Compliance not accepted - ' . $case['case_no'],
            "Your submission was not accepted.\n\nRemarks: {$remarks}\n\nNew deadline: " . fmt_date($deadline));
        audit((int)$user['id'], 'compliance_returned', 'incident', (int)$case['id'], 'new deadline ' . $deadline);
        return result(true, 'Submission returned to the student with a new deadline of ' . fmt_date($deadline) . '.');
    }
    return result(false, 'Unknown decision.');
}

/**
 * Decision 2 = No. Any pending sanction whose deadline day has passed goes to Unresolved / Hold:
 * clearance is blocked and a follow-up summons is queued. Safe to run repeatedly.
 */
function check_deadlines(): int
{
    $due = fetch_all(
        "SELECT s.id AS sanction_id, s.deadline, s.incident_id
           FROM sanctions s JOIN incidents i ON i.id = s.incident_id
          WHERE s.status = 'pending' AND s.deadline < ? AND i.status IN ('awaiting_compliance', 'unresolved_hold')",
        [today()]
    );
    $count = 0;
    foreach ($due as $row) {
        $incidentId = (int)$row['incident_id'];
        $createdSummons = in_transaction(function () use ($row, $incidentId) {
            update('sanctions', ['status' => 'overdue', 'updated_at' => now()], 'id = ? AND status = ?', [$row['sanction_id'], 'pending']);
            update('incidents', ['status' => 'unresolved_hold', 'updated_at' => now()], 'id = ?', [$incidentId]);
            $studentId = (int)fetch_val('SELECT student_id FROM incidents WHERE id = ?', [$incidentId]);
            recompute_student_flags($studentId);
            $open = (int)fetch_val("SELECT COUNT(*) FROM interventions WHERE incident_id = ? AND status IN ('queued', 'scheduled')", [$incidentId]);
            if ($open === 0) {
                insert('interventions', [
                    'incident_id' => $incidentId, 'type' => 'summons', 'status' => 'queued',
                    'reason' => 'Missed the sanction deadline of ' . fmt_date($row['deadline']), 'created_at' => now(),
                ]);
                return true;
            }
            return false;
        });
        $case = case_full($incidentId);
        $student = fetch_one('SELECT * FROM students WHERE id = ?', [$case['student_id']]);
        $text = "The compliance deadline (" . fmt_date($row['deadline']) . ") for case {$case['case_no']} passed without compliance.\n\n"
              . "Status: UNRESOLVED / HOLD. Your clearance is blocked until the case is resolved. "
              . ($createdSummons ? 'A follow-up summons has been issued; report to the Guidance Office as soon as you receive the schedule.' : 'Please report to the Guidance Office.');
        notify_student_and_parent($student, $incidentId, 'overdue', 'Deadline missed - Unresolved / Hold - ' . $case['case_no'], $text);
        notify_staff($incidentId, (int)$student['id'], 'overdue_staff', 'Deadline missed - ' . $case['case_no'],
            full_name($student) . ' (' . $student['student_no'] . ") missed the sanction deadline for {$case['case_no']}. The case is on Hold and clearance is blocked. A follow-up summons is queued.");
        audit(null, 'deadline_missed', 'incident', $incidentId, 'sanction ' . $row['sanction_id']);
        $count++;
    }
    return $count;
}

/** Run check_deadlines() at most every N minutes while staff are using the system (no cron needed on XAMPP). */
function maybe_check_deadlines(): int
{
    $marker = storage_path('last_deadline_check');
    $every = max(1, (int)cfg('deadline_check_minutes', 5)) * 60;
    if (is_file($marker) && time() - (int)filemtime($marker) < $every) {
        return 0;
    }
    @touch($marker);
    return check_deadlines();
}

// ---------------------------------------------------------------------------------------------
// Closing a case
// ---------------------------------------------------------------------------------------------

function resolve_incident(array $user, int $incidentId, string $why): void
{
    $case = case_full($incidentId);
    in_transaction(function () use ($case, $incidentId) {
        update('incidents', ['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()], 'id = ?', [$incidentId]);
        q("UPDATE sanctions SET status = 'cancelled', updated_at = ? WHERE incident_id = ? AND status IN ('pending', 'submitted')", [now(), $incidentId]);
        q("UPDATE interventions SET status = 'cancelled' WHERE incident_id = ? AND status IN ('queued', 'scheduled')", [$incidentId]);
        recompute_student_flags((int)$case['student_id']);
    });
    archive_case($incidentId);      // End: compliance report generated + record archived

    $student = fetch_one('SELECT * FROM students WHERE id = ?', [$case['student_id']]);
    $blocked = (int)fetch_val('SELECT clearance_blocked FROM students WHERE id = ?', [$student['id']]);
    notify_student_and_parent($student, $incidentId, 'resolved', 'Case resolved / cleared - ' . $case['case_no'],
        "Your case {$case['case_no']} is now RESOLVED / CLEARED.\n\n" . ($blocked
            ? 'Note: you still have another case on Hold that blocks your clearance.'
            : 'You have no remaining holds on your clearance from this case.'));
    audit((int)$user['id'], 'case_resolved', 'incident', $incidentId, $why);
}

function dismiss_incident(array $user, int $incidentId, string $reason): array
{
    if (!can_manage_cases($user)) {
        return result(false, 'Only Guidance staff can dismiss a case.');
    }
    $case = case_full($incidentId);
    if (!$case || in_array($case['status'], ['resolved', 'dismissed'], true)) {
        return result(false, 'This case is already closed.');
    }
    $reason = trim($reason);
    if ($reason === '') {
        return result(false, 'A reason is required to dismiss a case (for example: wrong student, report withdrawn).');
    }
    in_transaction(function () use ($case, $incidentId) {
        update('incidents', ['status' => 'dismissed', 'updated_at' => now()], 'id = ?', [$incidentId]);
        q("UPDATE sanctions SET status = 'cancelled', updated_at = ? WHERE incident_id = ? AND status IN ('pending', 'submitted', 'overdue')", [now(), $incidentId]);
        q("UPDATE interventions SET status = 'cancelled' WHERE incident_id = ? AND status IN ('queued', 'scheduled')", [$incidentId]);
        recompute_student_flags((int)$case['student_id']);
    });
    $student = fetch_one('SELECT * FROM students WHERE id = ?', [$case['student_id']]);
    notify_student($student, $incidentId, 'dismissed', 'Case dismissed - ' . $case['case_no'], "Case {$case['case_no']} was dismissed by the Guidance Office. It no longer counts against your record.\n\nReason: {$reason}");
    audit((int)$user['id'], 'case_dismissed', 'incident', $incidentId, $reason);
    return result(true, 'Case dismissed. It no longer counts toward the student\'s history.');
}

/** Flag / clearance-hold are derived from the student's open cases, so they always clear themselves. */
function recompute_student_flags(int $studentId): void
{
    $flagged = (int)fetch_val("SELECT COUNT(*) FROM incidents WHERE student_id = ? AND status IN ('pending_counseling', 'awaiting_compliance', 'unresolved_hold')", [$studentId]) > 0;
    $blocked = (int)fetch_val("SELECT COUNT(*) FROM incidents WHERE student_id = ? AND status = 'unresolved_hold'", [$studentId]) > 0;
    update('students', ['is_flagged' => $flagged ? 1 : 0, 'clearance_blocked' => $blocked ? 1 : 0, 'updated_at' => now()], 'id = ?', [$studentId]);
}

// ---------------------------------------------------------------------------------------------
// Compliance report + archive
// ---------------------------------------------------------------------------------------------

/** The compliance report of one case. Counseling notes are confidential and are not included. */
function case_snapshot(int $incidentId): array
{
    $c = case_full($incidentId);
    $interventions = fetch_all('SELECT type, status, scheduled_at, conducted_at, reason FROM interventions WHERE incident_id = ? ORDER BY id', [$incidentId]);
    $sanctions = fetch_all('SELECT description, deadline, status, submitted_at, complied_at, complied_late, counselor_remarks FROM sanctions WHERE incident_id = ? ORDER BY id', [$incidentId]);
    $outcome = $c['status'] === 'warning_issued'
        ? ($c['acknowledged_at'] ? 'Warning acknowledged by the student' : 'Warning issued, not yet acknowledged')
        : (INCIDENT_STATUS[$c['status']][0] ?? $c['status']);
    return [
        'generated_at' => now(),
        'case_no' => $c['case_no'],
        'status' => $c['status'],
        'outcome' => $outcome,
        'student' => [
            'student_no' => $c['student_no'], 'name' => $c['first_name'] . ' ' . $c['last_name'],
            'program' => $c['program'], 'year_level' => $c['year_level'], 'section' => $c['section'],
        ],
        'violation' => ['code' => $c['vt_code'], 'name' => $c['vt_name'], 'severity' => $c['severity']],
        'reporter' => $c['reporter_name'],
        'occurred_at' => $c['occurred_at'], 'reported_at' => $c['created_at'],
        'offense_number' => (int)$c['offense_number'], 'is_repeat' => (bool)$c['is_repeat'],
        'notes' => $c['notes'],
        'acknowledged_at' => $c['acknowledged_at'], 'resolved_at' => $c['resolved_at'],
        'days_to_resolve' => $c['resolved_at'] ? max(0, (int)floor((strtotime($c['resolved_at']) - strtotime($c['created_at'])) / 86400)) : null,
        'interventions' => $interventions,
        'sanctions' => $sanctions,
    ];
}

function archive_case(int $incidentId): void
{
    $json = json_encode(case_snapshot($incidentId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $existing = fetch_val('SELECT id FROM case_archives WHERE incident_id = ?', [$incidentId]);
    if ($existing) {
        update('case_archives', ['summary' => $json, 'generated_at' => now()], 'id = ?', [$existing]);
    } else {
        insert('case_archives', ['incident_id' => $incidentId, 'summary' => $json, 'generated_at' => now()]);
    }
    update('incidents', ['archived_at' => now()], 'id = ?', [$incidentId]);
}
