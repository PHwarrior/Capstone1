<?php
/**
 * End-to-end check through real HTTP requests: logs in as every role, opens every page, submits forms
 * with CSRF tokens and a file upload, and verifies role restrictions.
 *
 *   php tests/http_smoke.php
 *
 * Starts PHP's built-in web server on a free port with a throw-away SQLite database in a temp folder.
 */
if (PHP_SAPI !== 'cli') {
    exit('Command line only.');
}
require __DIR__ . '/sqlite_schema.php';

$root = realpath(__DIR__ . '/..');
$tmp = sys_get_temp_dir() . '/ncms_http_' . getmypid();
mkdir($tmp . '/storage', 0775, true);
file_put_contents($tmp . '/schema.sql', mysql_to_sqlite(file_get_contents($root . '/database/schema_mysql.sql')));
$env = ['NCMS_DSN' => 'sqlite:' . $tmp . '/test.db', 'NCMS_STORAGE' => $tmp . '/storage', 'NCMS_SCHEMA' => $tmp . '/schema.sql'];
foreach ($env as $k => $v) {
    putenv("$k=$v");
}

// Install (with demo data) in-process, then start the web server on the same database.
require $root . '/includes/bootstrap.php';
$r = ncms_install(['admin_name' => 'Test Admin', 'admin_email' => 'admin@test.local', 'admin_password' => 'Secret#123', 'demo' => true]);
if (!$r['ok']) {
    exit("Install failed: {$r['msg']}\n");
}
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
$port = (int)explode(':', stream_socket_get_name($sock, false))[1];
fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']], $pipes, $root, array_merge(getenv(), $env));
$base = "http://127.0.0.1:$port/";
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $port)) { break; }
    usleep(100000);
}

$pass = $fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($detail ? "  -> $detail" : '') . "\n"; }
}

class Browser
{
    public string $jar;
    public function __construct(public string $base) { $this->jar = tempnam(sys_get_temp_dir(), 'jar'); }

    /** @return array{status:int, headers:string, body:string, location:?string} */
    public function req(string $method, string $path, $fields = null): array
    {
        $ch = curl_init($this->base . ltrim($path, '/'));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields ?? []);
        }
        $raw = curl_exec($ch);
        $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $headers = substr((string)$raw, 0, $size);
        return ['status' => $status, 'headers' => $headers, 'body' => substr((string)$raw, $size),
            'location' => preg_match('/^Location:\s*(\S+)/mi', $headers, $m) ? $m[1] : null];
    }
    public function get(string $p): array { return $this->req('GET', $p); }
    public function post(string $p, array $f): array { return $this->req('POST', $p, $f); }
    /** Fetch a page and read its CSRF token. */
    public function token(string $page): string
    {
        $b = $this->get($page)['body'];
        return preg_match('/name="_csrf" value="([a-f0-9]+)"/', $b, $m) ? $m[1] : '';
    }
    /** POST with a fresh token taken from $tokenPage, follow one redirect, return the final page. */
    public function submit(string $tokenPage, string $path, array $fields): array
    {
        $r = $this->post($path, $fields + ['_csrf' => $this->token($tokenPage)]);
        return $r['location'] ? $this->get($r['location']) : $r;
    }
    public function login(string $email, string $pw): array
    {
        $r = $this->post('login.php', ['_csrf' => $this->token('login.php'), 'email' => $email, 'password' => $pw]);
        return $r;
    }
}
function clean(array $r): bool
{
    return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error|Stack trace):/i', $r['body']) && !str_contains($r['body'], 'Something went wrong');
}
function dbq(string $sql, array $p = []) { return fetch_val($sql, $p); }

try {
    // ========================================================================================
    echo "\nPublic pages and basic security\n";
    $anon = new Browser($base);
    $r = $anon->get('dashboard.php');
    ok('logged-out visitor is sent to login', $r['status'] === 302 && str_contains((string)$r['location'], 'login.php'));
    $r = $anon->get('login.php');
    ok('login page renders', $r['status'] === 200 && str_contains($r['body'], 'Log in') && clean($r));
    ok('security headers present', str_contains($r['headers'], 'X-Frame-Options: DENY') && str_contains($r['headers'], 'Content-Security-Policy'));
    $fresh = (new Browser($base))->get('login.php');    // a brand-new client receives the session cookie
    ok('session cookie is HttpOnly + SameSite', (bool)preg_match('/Set-Cookie:[^\r\n]*HttpOnly[^\r\n]*SameSite=Lax/i', $fresh['headers']));
    ok('POST without CSRF token is refused', $anon->post('login.php', ['email' => 'admin@test.local', 'password' => 'Secret#123'])['status'] === 419);
    $r = $anon->login('admin@test.local', 'wrong');
    ok('wrong password stays on login with a message', $r['status'] === 200 && str_contains($r['body'], 'Invalid email or password'));
    ok('evidence is not served to logged-out visitors', $anon->get('evidence.php?id=1')['status'] === 302);

    // ========================================================================================
    echo "\nEvery role: login + every page it can open\n";
    $accounts = [
        'admin'     => ['admin@test.local', 'Secret#123'],
        'counselor' => ['counselor@demo.test', 'Demo@12345'],
        'dean'      => ['dean@demo.test', 'Demo@12345'],
        'reporter'  => ['faculty@demo.test', 'Demo@12345'],
        'student'   => ['mariasantos@student.demo.test', 'Demo@12345'],
    ];
    $anyCase = (int)dbq("SELECT id FROM incidents WHERE status = 'pending_counseling' ORDER BY id LIMIT 1");
    $archived = (int)dbq("SELECT incident_id FROM case_archives ORDER BY incident_id LIMIT 1");
    $stuId = (int)dbq("SELECT id FROM students WHERE student_no = '2024-0002'");
    $mariaCase = (int)dbq("SELECT id FROM incidents WHERE student_id = ? AND status = 'pending_counseling'", [$stuId]);
    $pages = [
        'admin'     => ['dashboard.php', 'incidents.php', 'incidents.php?status=open&q=Maria&severity=minor', "case.php?id=$anyCase", "case_report.php?id=$archived", "student_profile.php?id=$stuId",
                        'students.php', 'students.php?new=1', "students.php?edit=$stuId", 'users.php', 'violation_types.php', 'violation_types.php?new=1', 'analytics.php', 'analytics.php?from=2026-01-01&to=2026-12-31',
                        'audit.php', 'notifications.php', 'incident_new.php', 'account.php'],
        'counselor' => ['dashboard.php', 'incidents.php', "case.php?id=$anyCase", "student_profile.php?id=$stuId", 'students.php', 'notifications.php', 'incident_new.php', "case_report.php?id=$archived"],
        'dean'      => ['dashboard.php', 'analytics.php', 'incidents.php', "case.php?id=$anyCase", "student_profile.php?id=$stuId", 'students.php', "case_report.php?id=$archived"],
        'reporter'  => ['dashboard.php', 'incident_new.php', 'incidents.php', 'account.php'],
        'student'   => ['dashboard.php', 'notifications.php', "case.php?id=$mariaCase", 'account.php'],
    ];
    $B = [];
    foreach ($accounts as $role => [$email, $pw]) {
        $B[$role] = new Browser($base);
        $r = $B[$role]->login($email, $pw);
        ok("$role: login succeeds", $r['status'] === 302 && str_contains((string)$r['location'], 'dashboard.php'), (string)$r['status']);
        foreach ($pages[$role] as $page) {
            $r = $B[$role]->get($page);
            ok("$role: GET $page", $r['status'] === 200 && clean($r), "status {$r['status']}");
        }
    }
    $r = $B['admin']->get('analytics.php');
    ok('analytics shows KPIs and charts', str_contains($r['body'], 'Incidents by severity') && str_contains($r['body'], 'bar-fill') && str_contains($r['body'], 'Monthly trend'));
    $r = $B['counselor']->get('dashboard.php');
    ok('counselor dashboard shows the action queues', str_contains($r['body'], 'Counseling / hearings / summons') && str_contains($r['body'], 'Unresolved / on hold'));
    ok('the missed-deadline case appears on the hold list', str_contains($r['body'], 'Dela') || str_contains($r['body'], 'Lim'));
    $r = $B['student']->get('dashboard.php');
    ok('student dashboard shows flagged status', str_contains($r['body'], 'flagged') || str_contains($r['body'], 'Clearance'));
    $r = $B['admin']->get("case.php?id=$anyCase");
    ok('case page shows the flowchart steps', str_contains($r['body'], 'Decision 1') && str_contains($r['body'], 'class="steps"'));

    // ========================================================================================
    echo "\nRole restrictions\n";
    ok('reporter cannot open analytics', $B['reporter']->get('analytics.php')['status'] === 403);
    ok('reporter cannot open users', $B['reporter']->get('users.php')['status'] === 403);
    ok('reporter cannot open the student list', $B['reporter']->get('students.php')['status'] === 403);
    ok('student cannot open users', $B['student']->get('users.php')['status'] === 403);
    ok('student cannot open the case list', $B['student']->get('incidents.php')['status'] === 403);
    ok('student cannot open a student profile', $B['student']->get("student_profile.php?id=$stuId")['status'] === 403);
    ok('dean cannot open users or the audit log', $B['dean']->get('users.php')['status'] === 403 && $B['dean']->get('audit.php')['status'] === 403);
    ok('counselor cannot open analytics or users', $B['counselor']->get('analytics.php')['status'] === 403 && $B['counselor']->get('users.php')['status'] === 403);
    $otherCase = (int)dbq("SELECT id FROM incidents WHERE student_id <> ? ORDER BY id LIMIT 1", [$stuId]);
    ok('student cannot open another student\'s case', $B['student']->get("case.php?id=$otherCase")['status'] === 404);
    $notMine = (int)dbq("SELECT id FROM incidents WHERE reporter_id <> ? LIMIT 1", [(int)dbq("SELECT id FROM users WHERE email = 'faculty@demo.test'")]);
    $other = new Browser($base);
    $reporter2 = create_user('Second Reporter', 'faculty2@demo.test', 'reporter', 'Demo@12345', false);
    $other->login('faculty2@demo.test', 'Demo@12345');
    ok('a reporter cannot open cases reported by someone else', $other->get("case.php?id=$anyCase")['status'] === 404);
    $before = dbq('SELECT status FROM incidents WHERE id = ?', [$anyCase]);
    $r = $B['dean']->post("case.php?id=$anyCase", ['_csrf' => $B['dean']->token("case.php?id=$anyCase"), 'action' => 'dismiss', 'reason' => 'hack']);
    ok('dean cannot change a case (read-only role)', dbq('SELECT status FROM incidents WHERE id = ?', [$anyCase]) === $before);
    $r = $B['student']->post("case.php?id=$anyCase", ['_csrf' => $B['student']->token('dashboard.php'), 'action' => 'dismiss', 'reason' => 'x']);
    ok('student cannot dismiss a case', dbq('SELECT status FROM incidents WHERE id = ?', [$anyCase]) === $before);

    // ========================================================================================
    echo "\nAdmin: add a student with a login, violation type, user, CSV import\n";
    $r = $B['admin']->submit('students.php?new=1', 'students.php', ['action' => 'save', 'student_no' => 'H-100', 'first_name' => 'Hana', 'last_name' => 'Http', 'email' => 'hana@student.test',
        'program' => 'BSIT', 'year_level' => '1', 'section' => 'A', 'parent_name' => 'Mama Http', 'parent_email' => 'mama@test.local', 'parent_phone' => '09170000000', 'create_account' => '1']);
    ok('student saved and temporary password shown once', str_contains($r['body'], 'temporary password') && preg_match('/temporary password: ([A-Za-z0-9]+)/', $r['body'], $m) === 1);
    $hanaPw = $m[1] ?? '';
    $r = $B['admin']->submit('students.php?new=1', 'students.php', ['action' => 'save', 'student_no' => 'H-100', 'first_name' => 'Dup', 'last_name' => 'Dup', 'email' => 'dup@student.test']);
    ok('duplicate student number rejected', str_contains($r['body'], 'already exists'));
    $r = $B['admin']->submit('violation_types.php?new=1', 'violation_types.php', ['action' => 'save', 'code' => 'tst-01', 'name' => 'Test violation', 'severity' => 'minor', 'sanction_days' => '4', 'default_sanction' => 'Apology']);
    ok('violation type added (code upper-cased)', str_contains($r['body'], 'TST-01'));
    $r = $B['admin']->submit('users.php', 'users.php', ['action' => 'create', 'name' => 'New Faculty', 'email' => 'newfac@test.local', 'role' => 'reporter', 'password' => '']);
    ok('staff account created with a generated password', str_contains($r['body'], 'temporary password'));
    $csv = $tmp . '/import.csv';
    file_put_contents($csv, "student_no,first_name,last_name,email,program\nC-1,Cora,Csv,cora@student.test,BSN\nC-2,Bad,Row,not-an-email,BSN\n");
    $r = $B['admin']->post('students.php', ['_csrf' => $B['admin']->token('students.php'), 'action' => 'import', 'csv' => new CURLFile($csv, 'text/csv', 'import.csv')]);
    $r = $B['admin']->get($r['location'] ?? 'students.php');
    ok('CSV import: 1 imported, 1 skipped with a reason', str_contains($r['body'], '1 student(s) imported') && str_contains($r['body'], 'Skipped 1'));

    // ========================================================================================
    echo "\nReporter: file a violation with evidence (+ XSS and bad-upload checks)\n";
    $png = $tmp . '/evidence.png';
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $fake = $tmp . '/fake.png';
    file_put_contents($fake, '<?php echo "pwned"; ?>');
    $minor = (int)dbq("SELECT id FROM violation_types WHERE code = 'MIN-02'");
    $tok = $B['reporter']->token('incident_new.php');
    $r = $B['reporter']->post('incident_new.php', ['_csrf' => $tok, 'student' => 'H-100 — Http, Hana', 'violation_type_id' => $minor, 'occurred_at' => date('Y-m-d\TH:i'), 'notes' => 'x', 'evidence' => new CURLFile($fake, 'image/png', 'fake.png')]);
    ok('non-image disguised as .png is rejected', $r['status'] === 200 && str_contains($r['body'], 'must be a JPG, PNG or PDF') && (int)dbq("SELECT COUNT(*) FROM incidents i JOIN students s ON s.id = i.student_id WHERE s.student_no = 'H-100'") === 0);
    $r = $B['reporter']->post('incident_new.php', ['_csrf' => $B['reporter']->token('incident_new.php'), 'student' => 'H-100 — Http, Hana', 'violation_type_id' => $minor, 'occurred_at' => date('Y-m-d\TH:i'),
        'notes' => 'Wore a hoodie <script>alert(1)</script> in class', 'evidence' => new CURLFile($png, 'image/png', 'photo "1".png')]);
    ok('valid report redirects to the new case', $r['status'] === 302 && str_contains((string)$r['location'], 'case.php?id='), (string)$r['status']);
    $page = $B['reporter']->get($r['location']);
    ok('success message explains the automated warning', str_contains($page['body'], 'automated warning'));
    ok('notes are HTML-escaped (no stored XSS)', str_contains($page['body'], '&lt;script&gt;alert(1)') && !str_contains($page['body'], '<script>alert(1)'));
    $caseId = (int)preg_replace('/\D/', '', (string)parse_url($r['location'], PHP_URL_QUERY));
    $ev = $B['reporter']->get("evidence.php?id=$caseId");
    ok('reporter can open the evidence image', $ev['status'] === 200 && str_contains($ev['headers'], 'image/png') && str_starts_with($ev['body'], "\x89PNG"));
    ok('another reporter cannot open it', $other->get("evidence.php?id=$caseId")['status'] === 404);
    ok('another student cannot open it', $B['student']->get("evidence.php?id=$caseId")['status'] === 404);
    $stored = glob($tmp . '/storage/evidence/*');
    ok('evidence stored under a random name, outside the web folder', count($stored) === 1 && !str_contains(basename($stored[0]), 'photo'));

    // ========================================================================================
    echo "\nStudent: forced password change, then acknowledge the warning\n";
    $hana = new Browser($base);
    $r = $hana->login('hana@student.test', $hanaPw);
    ok('new student login works', $r['status'] === 302);
    $r = $hana->get('dashboard.php');
    ok('first login is forced to the change-password page', $r['status'] === 302 && str_contains((string)$r['location'], 'account.php'));
    $r = $hana->post('account.php', ['_csrf' => $hana->token('account.php'), 'current_password' => $hanaPw, 'new_password' => 'short', 'confirm_password' => 'short']);
    $r = $hana->get('account.php');
    ok('weak new password refused', str_contains($r['body'], 'at least 8 characters'));
    $r = $hana->post('account.php', ['_csrf' => $hana->token('account.php'), 'current_password' => $hanaPw, 'new_password' => 'Brand#New99', 'confirm_password' => 'Brand#New99']);
    ok('password changed', $r['status'] === 302 && str_contains((string)$r['location'], 'dashboard.php'));
    $r = $hana->get('dashboard.php');
    ok('dashboard shows the warning to acknowledge', $r['status'] === 200 && str_contains($r['body'], 'Warnings to acknowledge') && clean($r));
    $r = $hana->get('notifications.php');
    ok('the warning notification is in the student inbox', str_contains($r['body'], 'Warning notice') && str_contains($r['body'], 'New'));
    $r = $hana->submit('dashboard.php', "case.php?id=$caseId", ['action' => 'acknowledge']);
    ok('student acknowledges the warning', str_contains($r['body'], 'Warning acknowledged') && dbq('SELECT archived_at FROM incidents WHERE id = ?', [$caseId]) !== null);
    ok('compliance report now available for the archived case', $hana->get("case_report.php?id=$caseId")['status'] === 200);

    // ========================================================================================
    echo "\nFull escalation cycle over HTTP (major offense -> hearing -> sanction -> compliance -> resolved)\n";
    $major = (int)dbq("SELECT id FROM violation_types WHERE code = 'MAJ-02'");
    $r = $B['reporter']->post('incident_new.php', ['_csrf' => $B['reporter']->token('incident_new.php'), 'student' => 'H-100', 'violation_type_id' => $major, 'occurred_at' => date('Y-m-d\TH:i'), 'notes' => 'Fight in the hallway.']);
    $case2 = (int)preg_replace('/\D/', '', (string)parse_url((string)$r['location'], PHP_URL_QUERY));
    ok('major offense: case created in pending_counseling and account flagged', dbq('SELECT status FROM incidents WHERE id = ?', [$case2]) === 'pending_counseling' && (int)dbq("SELECT is_flagged FROM students WHERE student_no = 'H-100'") === 1);
    $iv = (int)dbq('SELECT id FROM interventions WHERE incident_id = ?', [$case2]);
    $cp = "case.php?id=$case2";
    $B['counselor']->submit($cp, $cp, ['action' => 'schedule', 'intervention_id' => $iv, 'scheduled_at' => date('Y-m-d\TH:i', strtotime('+2 days 09:00'))]);
    ok('counselor schedules the hearing over HTTP', dbq('SELECT status FROM interventions WHERE id = ?', [$iv]) === 'scheduled');
    $B['counselor']->submit($cp, $cp, ['action' => 'complete_session', 'intervention_id' => $iv, 'outcome' => 'Hearing held, student apologised.', 'sanction' => '10 hours community service', 'deadline' => date('Y-m-d', strtotime('+5 days'))]);
    ok('counselor records the session and assigns a sanction', dbq('SELECT status FROM incidents WHERE id = ?', [$case2]) === 'awaiting_compliance');
    $sa = (int)dbq('SELECT id FROM sanctions WHERE incident_id = ?', [$case2]);
    $hana->submit('dashboard.php', $cp, ['action' => 'submit_compliance', 'sanction_id' => $sa, 'note' => 'Done: 10 hours at the library.']);
    ok('student submits compliance', dbq('SELECT status FROM sanctions WHERE id = ?', [$sa]) === 'submitted');
    $r = $B['counselor']->get('dashboard.php');
    ok('submission appears in the counselor verification queue', str_contains($r['body'], 'Done') === false && str_contains($r['body'], 'Compliance waiting for your verification') && str_contains($r['body'], '10 hours community service'));
    $B['counselor']->submit($cp, $cp, ['action' => 'verify', 'sanction_id' => $sa, 'decision' => 'accept', 'remarks' => 'Verified.']);
    ok('counselor accepts: case Resolved / Cleared and archived', dbq('SELECT status FROM incidents WHERE id = ?', [$case2]) === 'resolved' && (int)dbq('SELECT COUNT(*) FROM case_archives WHERE incident_id = ?', [$case2]) === 1);
    ok('student flag cleared', (int)dbq("SELECT is_flagged FROM students WHERE student_no = 'H-100'") === 0);
    $r = $B['admin']->get("case_report.php?id=$case2");
    ok('compliance report page renders the resolved case', $r['status'] === 200 && str_contains($r['body'], 'Resolved') && clean($r));

    // ========================================================================================
    echo "\nExports, audit trail, logout\n";
    $r = $B['admin']->get('export.php?type=incidents&from=2026-01-01&to=2026-12-31');
    ok('cases CSV export downloads with a header row', $r['status'] === 200 && str_contains($r['headers'], 'text/csv') && str_contains($r['body'], '"Case no","Student no"') && str_contains($r['body'], 'GLC-'));
    $r = $B['dean']->get('export.php?type=students&from=2026-01-01&to=2026-12-31');
    ok('dean can export the student summary', $r['status'] === 200 && str_contains($r['body'], 'Student no'));
    ok('reporter cannot export', $B['reporter']->get('export.php?type=incidents')['status'] === 403);
    $r = $B['admin']->get('audit.php');
    ok('audit log records case views, logins and reports', str_contains($r['body'], 'case_viewed') && str_contains($r['body'], 'login') && str_contains($r['body'], 'incident_reported'));
    ok('student viewing own case is not noise in the audit log', (int)dbq("SELECT COUNT(*) FROM audit_logs WHERE action = 'case_viewed' AND user_id = (SELECT id FROM users WHERE email = 'hana@student.test')") === 0);
    $r = $B['reporter']->post('logout.php', ['_csrf' => $B['reporter']->token('dashboard.php')]);
    ok('logout ends the session', $r['status'] === 302 && $B['reporter']->get('dashboard.php')['status'] === 302);
    ok('GET logout does not log out (CSRF-safe)', $B['admin']->get('logout.php')['status'] === 302 && $B['admin']->get('dashboard.php')['status'] === 200);

    echo "\nServer error log\n";
    $log = is_file($tmp . '/storage/error.log') ? file_get_contents($tmp . '/storage/error.log') : '';
    ok('no PHP warnings, notices or exceptions were logged', trim($log) === '', substr($log, 0, 600));
} finally {
    proc_terminate($proc);
    proc_close($proc);
    echo "\n" . str_repeat('-', 50) . "\n$pass passed, $fail failed\n";
    exec('rm -rf ' . escapeshellarg($tmp));
}
exit($fail ? 1 : 0);
