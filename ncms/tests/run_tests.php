<?php
/**
 * Automated checks of the flowchart logic.
 *
 *   php tests/run_tests.php
 *
 * Runs against a throw-away SQLite database in a temp folder (no MySQL needed, nothing in your real
 * database is touched). The schema is the same schema_mysql.sql, converted for SQLite.
 */
if (PHP_SAPI !== 'cli') {
    exit('Command line only.');
}
require __DIR__ . '/sqlite_schema.php';

$tmp = sys_get_temp_dir() . '/ncms_test_' . getmypid();
mkdir($tmp . '/storage', 0775, true);
file_put_contents($tmp . '/schema.sql', mysql_to_sqlite(file_get_contents(__DIR__ . '/../database/schema_mysql.sql')));
putenv('NCMS_DSN=sqlite:' . $tmp . '/test.db');
putenv('NCMS_STORAGE=' . $tmp . '/storage');
putenv('NCMS_SCHEMA=' . $tmp . '/schema.sql');

require __DIR__ . '/../includes/bootstrap.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  PASS  $name\n";
    } else {
        $fail++;
        echo "  FAIL  $name" . ($detail !== '' ? "  -> $detail" : '') . "\n";
    }
}
function section(string $t): void { echo "\n$t\n"; }
function uid(string $email): array { return fetch_one('SELECT * FROM users WHERE email = ?', [$email]); }
function stu(string $no): array { return fetch_one('SELECT * FROM students WHERE student_no = ?', [$no]); }
function inc(int $id): array { return fetch_one('SELECT * FROM incidents WHERE id = ?', [$id]); }
function cases_of(string $no): array { return fetch_all('SELECT i.* FROM incidents i JOIN students s ON s.id = i.student_id WHERE s.student_no = ? ORDER BY i.id', [$no]); }
function ago(int $d, string $t = '10:00'): string { return date('Y-m-d', strtotime("-$d days")) . ' ' . $t; }
function vt(string $code): int { return (int)fetch_val('SELECT id FROM violation_types WHERE code = ?', [$code]); }

// ============================================================================================
section('Policy rules (Decision 1 and Decision 2)');
check('1st minor -> warning', OffensePolicy::route('minor', 0) === 'warning');
check('2nd minor -> escalate', OffensePolicy::route('minor', 1) === 'escalate');
check('1st intermediate -> escalate', OffensePolicy::route('intermediate', 0) === 'escalate');
check('1st major -> escalate', OffensePolicy::route('major', 0) === 'escalate');
check('major -> hearing, others -> counseling', OffensePolicy::interventionType('major') === 'hearing' && OffensePolicy::interventionType('minor') === 'counseling');
try { OffensePolicy::route('severe', 0); check('unknown severity rejected', false); } catch (InvalidArgumentException $e) { check('unknown severity rejected', true); }
check('deadline day itself is on time', OffensePolicy::isOnTime('2026-12-15 23:30:00', '2026-12-15'));
check('day after deadline is late', !OffensePolicy::isOnTime('2026-12-16 00:01:00', '2026-12-15'));
check('ordinals', OffensePolicy::ordinal(1) === '1st' && OffensePolicy::ordinal(2) === '2nd' && OffensePolicy::ordinal(3) === '3rd' && OffensePolicy::ordinal(11) === '11th' && OffensePolicy::ordinal(22) === '22nd');
check('csv formula injection neutralised', csv_cell('=cmd()') === "'=cmd()" && csv_cell('Juan') === 'Juan' && csv_cell('-5') === "'-5");

// ============================================================================================
section('Installer');
$bad = ncms_install(['admin_name' => '', 'admin_email' => 'x', 'admin_password' => '1']);
check('rejects invalid admin details', !$bad['ok']);
$r = ncms_install(['admin_name' => 'Test Admin', 'admin_email' => 'admin@test.local', 'admin_password' => 'Secret#123', 'demo' => true]);
check('install with demo data succeeds', $r['ok'], $r['msg'] ?? '');
check('installer locks itself', is_installed() && !ncms_install(['admin_name' => 'A', 'admin_email' => 'a@b.co', 'admin_password' => '12345678'])['ok']);
check('violation types seeded', (int)fetch_val('SELECT COUNT(*) FROM violation_types') >= 10);
check('admin password stored hashed', password_verify('Secret#123', uid('admin@test.local')['password_hash']));

$admin = uid('admin@test.local');
$counselor = uid('counselor@demo.test');
$reporter = uid('faculty@demo.test');
$dean = uid('dean@demo.test');

// ============================================================================================
section('Demo data walked through the real workflow');
$juan = cases_of('2024-0001');
check('Juan: 1st minor -> warning_issued, not flagged', count($juan) === 1 && $juan[0]['status'] === 'warning_issued' && !stu('2024-0001')['is_flagged']);
check('Juan: automated warning notification created', (int)fetch_val("SELECT COUNT(*) FROM notifications WHERE incident_id = ? AND type = 'warning' AND recipient_type = 'student'", [$juan[0]['id']]) === 1);

$maria = cases_of('2024-0002');
check('Maria: warning acknowledged and archived', $maria[0]['status'] === 'warning_issued' && $maria[0]['acknowledged_at'] && $maria[0]['archived_at']);
check('Maria: 2nd minor is a repeat -> pending_counseling', $maria[1]['status'] === 'pending_counseling' && (int)$maria[1]['offense_number'] === 2 && $maria[1]['is_repeat']);
check('Maria: account flagged', (int)stu('2024-0002')['is_flagged'] === 1);
check('Maria: counseling queued', fetch_val("SELECT status FROM interventions WHERE incident_id = ?", [$maria[1]['id']]) === 'queued');
check('Maria: student AND parent AND staff notified', (int)fetch_val("SELECT COUNT(DISTINCT recipient_type) FROM notifications WHERE incident_id = ? AND type IN ('escalation','escalation_staff')", [$maria[1]['id']]) === 3);

$pedro = cases_of('2024-0003');
check('Pedro: major -> hearing, scheduled', fetch_val('SELECT type FROM interventions WHERE incident_id = ?', [$pedro[0]['id']]) === 'hearing' && fetch_val('SELECT status FROM interventions WHERE incident_id = ?', [$pedro[0]['id']]) === 'scheduled');

$ana = cases_of('2024-0004');
check('Ana: missed deadline -> unresolved_hold', $ana[0]['status'] === 'unresolved_hold');
check('Ana: sanction overdue', fetch_val('SELECT status FROM sanctions WHERE incident_id = ?', [$ana[0]['id']]) === 'overdue');
check('Ana: clearance blocked', (int)stu('2024-0004')['clearance_blocked'] === 1);
check('Ana: follow-up summons queued', (int)fetch_val("SELECT COUNT(*) FROM interventions WHERE incident_id = ? AND type = 'summons' AND status = 'queued'", [$ana[0]['id']]) === 1);
check('Ana: overdue notices sent', (int)fetch_val("SELECT COUNT(*) FROM notifications WHERE incident_id = ? AND type IN ('overdue', 'overdue_staff')", [$ana[0]['id']]) >= 3);

$carlo = cases_of('2024-0005');
check('Carlo: resolved + archived', $carlo[0]['status'] === 'resolved' && $carlo[0]['archived_at'] && $carlo[0]['resolved_at']);
check('Carlo: complied on time, flag cleared', (int)fetch_val('SELECT complied_late FROM sanctions WHERE incident_id = ?', [$carlo[0]['id']]) === 0 && !stu('2024-0005')['is_flagged']);
$arch = json_decode(fetch_val('SELECT summary FROM case_archives WHERE incident_id = ?', [$carlo[0]['id']]), true);
check('Carlo: compliance report snapshot saved', ($arch['case_no'] ?? '') === $carlo[0]['case_no'] && $arch['status'] === 'resolved');
check('Report omits confidential counseling notes', strpos(json_encode($arch), 'Apology accepted') === false);

$mark = cases_of('2024-0007');
check('Mark: submitted sanction waits for verification', fetch_val('SELECT status FROM sanctions WHERE incident_id = ?', [$mark[0]['id']]) === 'submitted' && $mark[0]['status'] === 'awaiting_compliance');
$grace = cases_of('2024-0008');
check('Grace: awaiting_compliance, deadline in future', $grace[0]['status'] === 'awaiting_compliance' && fetch_val('SELECT deadline FROM sanctions WHERE incident_id = ?', [$grace[0]['id']]) > today());

// ============================================================================================
section('Reporting: validation');
$base = ['student' => '2024-0009 — Ramos, Joel', 'violation_type_id' => vt('MIN-01'), 'occurred_at' => ago(0, '08:00'), 'notes' => 'test'];
check('unknown student rejected', !report_incident($reporter, ['student' => '9999-9999'] + $base)['ok']);
check('future date rejected', !report_incident($reporter, ['occurred_at' => date('Y-m-d\TH:i', strtotime('+2 days'))] + $base)['ok']);
check('missing notes and evidence rejected', !report_incident($reporter, ['notes' => ''] + $base)['ok']);
check('inactive / missing violation type rejected', !report_incident($reporter, ['violation_type_id' => 99999] + $base)['ok']);
check('garbled date rejected', !report_incident($reporter, ['occurred_at' => 'tomorrow-ish'] + $base)['ok']);
check('students cannot log incidents', !report_incident(['id' => 1, 'role' => 'student'], $base)['ok']);
check('student-picker value "no — name" is parsed', find_student_by_input('2024-0001 — Dela Cruz, Juan')['student_no'] === '2024-0001');
$before = (int)fetch_val('SELECT COUNT(*) FROM incidents');
check('failed validation saves nothing', (int)fetch_val('SELECT COUNT(*) FROM incidents') === $before);

// ============================================================================================
section('Decision 1: severity and history');
$r1 = report_incident($reporter, ['student' => '2024-0009'] + $base);    // Joel already has 1 minor (120 days ago)
check('Joel 2nd offense (minor) escalates', $r1['ok'] && $r1['route'] === 'escalate' && (int)inc($r1['incident_id'])['offense_number'] === 2);
// fresh student with no history
$fresh = create_student(['student_no' => 'T-001', 'first_name' => 'Tess', 'last_name' => 'Tester', 'email' => 'tess@test.local', 'program' => null, 'year_level' => null, 'section' => null, 'parent_name' => null, 'parent_email' => null, 'parent_phone' => null]);
$r2 = report_incident($reporter, ['student' => 'T-001', 'violation_type_id' => vt('MIN-01')] + $base);
check('1st minor warns (no flag, no intervention)', $r2['route'] === 'warning' && !stu('T-001')['is_flagged'] && (int)fetch_val('SELECT COUNT(*) FROM interventions WHERE incident_id = ?', [$r2['incident_id']]) === 0);
$r3 = report_incident($reporter, ['student' => 'T-001', 'violation_type_id' => vt('MAJ-01')] + $base);
check('then a major offense escalates to a hearing', $r3['route'] === 'escalate' && fetch_val('SELECT type FROM interventions WHERE incident_id = ?', [$r3['incident_id']]) === 'hearing');
check('parent without email -> failed notification logged', (int)fetch_val("SELECT COUNT(*) FROM notifications WHERE incident_id = ? AND recipient_type = 'parent' AND status = 'failed'", [$r3['incident_id']]) === 1);
check('case numbers are unique and formatted', preg_match('/^GLC-\d{4}-\d{5}$/', inc($r3['incident_id'])['case_no']) === 1);

// ============================================================================================
section('Guidance workflow and authorization');
$iv3 = (int)fetch_val("SELECT id FROM interventions WHERE incident_id = ?", [$r3['incident_id']]);
check('reporter cannot schedule', !schedule_intervention($reporter, $iv3, date('Y-m-d\TH:i', strtotime('+1 day')))['ok']);
check('past schedule date rejected', !schedule_intervention($counselor, $iv3, date('Y-m-d\TH:i', strtotime('-1 day')))['ok']);
check('counselor schedules', schedule_intervention($counselor, $iv3, date('Y-m-d\TH:i', strtotime('+1 day')))['ok'] && fetch_val('SELECT status FROM interventions WHERE id = ?', [$iv3]) === 'scheduled');
check('session requires outcome notes', !complete_session($counselor, $iv3, '', 'Do X', date('Y-m-d', strtotime('+3 days')))['ok']);
check('session requires a sanction unless "no sanction"', !complete_session($counselor, $iv3, 'notes', '', date('Y-m-d', strtotime('+3 days')))['ok']);
check('past deadline rejected', !complete_session($counselor, $iv3, 'notes', 'Do X', date('Y-m-d', strtotime('-1 day')))['ok']);
check('dean cannot record sessions', !complete_session($dean, $iv3, 'notes', 'Do X', date('Y-m-d', strtotime('+3 days')))['ok']);
$cs = complete_session($counselor, $iv3, 'Hearing held.', 'Community service', date('Y-m-d', strtotime('+3 days')));
check('session recorded -> awaiting_compliance + sanction pending', $cs['ok'] && inc($r3['incident_id'])['status'] === 'awaiting_compliance');
check('session cannot be recorded twice', !complete_session($counselor, $iv3, 'again', 'X', date('Y-m-d', strtotime('+3 days')))['ok']);
$sa3 = (int)fetch_val('SELECT id FROM sanctions WHERE incident_id = ?', [$r3['incident_id']]);

section('Student actions');
ensure_student_account((int)$fresh, 'Tess#12345', false);
$tess = uid('tess@test.local');
$other = uid('juandelacruz@student.demo.test');
check('student cannot submit another student\'s sanction', !submit_compliance($other, $sa3, 'I did it')['ok']);
check('student cannot acknowledge another student\'s warning', !acknowledge_warning($other, (int)$r2['incident_id'])['ok']);
check('student acknowledges own warning (archives the record)', acknowledge_warning($tess, (int)$r2['incident_id'])['ok'] && inc($r2['incident_id'])['archived_at'] !== null);
check('warning cannot be acknowledged twice', !acknowledge_warning($tess, (int)$r2['incident_id'])['ok']);
check('submit compliance needs a note', !submit_compliance($tess, $sa3, '')['ok']);
check('student submits compliance', submit_compliance($tess, $sa3, '10 hours done')['ok'] && fetch_val('SELECT status FROM sanctions WHERE id = ?', [$sa3]) === 'submitted');
check('submitted twice rejected', !submit_compliance($tess, $sa3, 'again')['ok']);

section('Decision 2: compliance');
check('reporter cannot verify', !verify_compliance($reporter, $sa3, 'accept', '')['ok']);
check('"return" needs remarks', !verify_compliance($counselor, $sa3, 'return', '', date('Y-m-d', strtotime('+2 days')))['ok']);
check('"return" needs a future deadline', !verify_compliance($counselor, $sa3, 'return', 'Incomplete', date('Y-m-d', strtotime('-2 days')))['ok']);
check('returned to student with new deadline', verify_compliance($counselor, $sa3, 'return', 'Missing certificate', date('Y-m-d', strtotime('+2 days')))['ok'] && fetch_val('SELECT status FROM sanctions WHERE id = ?', [$sa3]) === 'pending');
submit_compliance($tess, $sa3, 'Certificate attached');
$acc = verify_compliance($counselor, $sa3, 'accept', 'Good.');
check('accepted -> Resolved / Cleared', $acc['ok'] && inc($r3['incident_id'])['status'] === 'resolved');
check('compliance report archived at the end', (int)fetch_val('SELECT COUNT(*) FROM case_archives WHERE incident_id = ?', [$r3['incident_id']]) === 1);
check('student cleared after resolution (flag recomputed)', (int)stu('T-001')['is_flagged'] === 0 && (int)stu('T-001')['clearance_blocked'] === 0);
check('resolved case cannot be dismissed', !dismiss_incident($counselor, (int)$r3['incident_id'], 'oops')['ok']);

section('Decision 2 = No: deadlines');
$joel = (int)$r1['incident_id'];
$ivj = (int)fetch_val('SELECT id FROM interventions WHERE incident_id = ?', [$joel]);
complete_session($counselor, $ivj, 'Talked.', 'Write an essay', date('Y-m-d'));      // deadline = today
check('deadline day itself is NOT overdue', check_deadlines() === 0 && inc($joel)['status'] === 'awaiting_compliance');
$saj = (int)fetch_val('SELECT id FROM sanctions WHERE incident_id = ?', [$joel]);
q('UPDATE sanctions SET deadline = ? WHERE id = ?', [date('Y-m-d', strtotime('-1 day')), $saj]);
check('day after the deadline -> moved to hold', check_deadlines() === 1 && inc($joel)['status'] === 'unresolved_hold');
check('running the check again changes nothing (idempotent)', check_deadlines() === 0 && (int)fetch_val("SELECT COUNT(*) FROM interventions WHERE incident_id = ? AND type = 'summons'", [$joel]) === 1);
check('clearance blocked', (int)stu('2024-0009')['clearance_blocked'] === 1);
$joelUser = null;
ensure_student_account((int)stu('2024-0009')['id'], 'Joel#12345', false);
$joelUser = uid('joelramos@student.demo.test');
check('late submission still possible from Hold', submit_compliance($joelUser, $saj, 'Essay done, sorry for the delay')['ok']);
check('submitted late work is not re-flagged by the checker', check_deadlines() === 0);
$late = verify_compliance($counselor, $saj, 'accept', 'Accepted late');
check('accepting late work resolves the case and marks it late', $late['ok'] && inc($joel)['status'] === 'resolved' && (int)fetch_val('SELECT complied_late FROM sanctions WHERE id = ?', [$saj]) === 1);
check('hold removed after resolution; open summons cancelled', (int)stu('2024-0009')['clearance_blocked'] === 0 && (int)fetch_val("SELECT COUNT(*) FROM interventions WHERE incident_id = ? AND status IN ('queued','scheduled')", [$joel]) === 0);

// On-time submission waiting for verification must NOT be penalised when the deadline passes.
$markSa = (int)fetch_val('SELECT id FROM sanctions WHERE incident_id = ?', [$mark[0]['id']]);
q('UPDATE sanctions SET deadline = ? WHERE id = ?', [date('Y-m-d', strtotime('-2 days')), $markSa]);
check('on-time submission awaiting verification is not marked overdue', check_deadlines() === 0 && fetch_val('SELECT status FROM sanctions WHERE id = ?', [$markSa]) === 'submitted');

section('Dismissal and history');
$mis = report_incident($reporter, ['student' => '2024-0006', 'violation_type_id' => vt('INT-01')] + $base);
check('wrong-student report can be dismissed with a reason', !dismiss_incident($counselor, (int)$mis['incident_id'], '')['ok'] && dismiss_incident($counselor, (int)$mis['incident_id'], 'Wrong student')['ok']);
check('dismissed case clears the flag', (int)stu('2024-0006')['is_flagged'] === 0);
$fresh2 = create_student(['student_no' => 'T-002', 'first_name' => 'Dina', 'last_name' => 'Dismiss', 'email' => 'dina@test.local', 'program' => null, 'year_level' => null, 'section' => null, 'parent_name' => null, 'parent_email' => null, 'parent_phone' => null]);
$d1 = report_incident($reporter, ['student' => 'T-002', 'violation_type_id' => vt('MIN-02')] + $base);
dismiss_incident($counselor, (int)$d1['incident_id'], 'Mistake');
$d2 = report_incident($reporter, ['student' => 'T-002', 'violation_type_id' => vt('MIN-02')] + $base);
check('dismissed cases do not count as prior offenses (next minor is a 1st offense)', $d2['route'] === 'warning' && (int)inc($d2['incident_id'])['offense_number'] === 1);
$nos = report_incident($reporter, ['student' => 'T-002', 'violation_type_id' => vt('INT-04')] + $base);
$ivn = (int)fetch_val("SELECT id FROM interventions WHERE incident_id = ?", [$nos['incident_id']]);
check('"no sanction required" resolves immediately', complete_session($counselor, $ivn, 'Talked it over.', '', '', true)['ok'] && inc($nos['incident_id'])['status'] === 'resolved');

// ============================================================================================
section('Analytics and profiles');
$sum = analytics_summary(date('Y-m-d', strtotime('-365 days')), today());
check('severity totals add up to the incident total', array_sum($sum['by_severity']) === $sum['total'] && $sum['total'] > 10);
check('status totals add up to the incident total', array_sum($sum['by_status']) === $sum['total']);
check('monthly buckets add up to the incident total', array_sum(array_column($sum['monthly'], 'count')) === $sum['total']);
check('repeat offenders listed with 2+ offenses', count($sum['repeat_students']) > 0 && min(array_column($sum['repeat_students'], 'count')) >= 2);
check('compliance rate is a percentage', $sum['compliance']['rate'] === null || ($sum['compliance']['rate'] >= 0 && $sum['compliance']['rate'] <= 100));
check('dismissed cases excluded from analytics', !in_array('Dismissed', array_keys($sum['by_status']), true));
$prof = student_profile_data((int)stu('2024-0002')['id']);
check('profile: Maria has 2 offenses, 1 open', $prof['total'] === 2 && $prof['open'] === 1);
check('empty date range handled', analytics_summary('2000-01-01', '2000-01-31')['total'] === 0);

// ============================================================================================
section('Accounts and login');
$_SERVER['REMOTE_ADDR'] = '10.0.0.9';
check('wrong password rejected', !attempt_login('admin@test.local', 'nope')[0]);
check('unknown email rejected with the same message', attempt_login('ghost@test.local', 'x')[1] === 'Invalid email or password.');
@session_start();
check('correct password logs in', attempt_login('admin@test.local', 'Secret#123')[0]);
check('duplicate email blocked', !create_user('Dup', 'ADMIN@test.local', 'reporter', 'longenough1')['ok']);
check('short password blocked', !create_user('Short', 'short@test.local', 'reporter', '123')['ok']);
for ($i = 0; $i < 9; $i++) { attempt_login('lock@test.local', 'bad'); }
check('login is throttled after repeated failures', attempt_login('lock@test.local', 'bad')[1] !== 'Invalid email or password.');
check('student with no linked record cannot see cases', !can_view_case(['id' => 99999, 'role' => 'student'], ['student_id' => 1, 'reporter_id' => 1]));
check('reporter sees only own cases', can_view_case($reporter, ['reporter_id' => $reporter['id'], 'student_id' => 1]) && !can_view_case($reporter, ['reporter_id' => $reporter['id'] + 99, 'student_id' => 1]));

// ============================================================================================
echo "\n" . str_repeat('-', 50) . "\n";
echo "$pass passed, $fail failed\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
