<?php
/**
 * First-run setup: create the database + tables, default violation types, the administrator
 * account and (optionally) demo data. Used by install.php.
 */

function is_installed(): bool
{
    return is_file(storage_path('installed.lock'));
}

function default_violation_types(): array
{
    // SAMPLE entries - replace them with the offenses in the Golden Link College student handbook
    // (Admin > Violation types). code, name, severity, days to comply, default sanction.
    return [
        ['MIN-01', 'Not wearing the school ID', 'minor', 3, 'Written reflection and a replacement ID'],
        ['MIN-02', 'Improper uniform', 'minor', 3, 'Written reflection; wear the proper uniform the next school day'],
        ['MIN-03', 'Littering / failure to keep the campus clean', 'minor', 5, '3 hours of campus cleanup'],
        ['MIN-04', 'Tardiness (habitual)', 'minor', 5, 'Written explanation and parent acknowledgement'],
        ['INT-01', 'Cutting classes', 'intermediate', 7, 'Counseling and make-up of missed requirements'],
        ['INT-02', 'Disrespect toward faculty or staff', 'intermediate', 7, 'Written apology and 8 hours of community service'],
        ['INT-03', 'Use of mobile phone / gadgets during class', 'intermediate', 7, 'Gadget surrendered to Guidance and reflection paper'],
        ['INT-04', 'Disruptive behavior in class', 'intermediate', 7, 'Counseling and behavior contract'],
        ['MAJ-01', 'Cheating / academic dishonesty', 'major', 14, 'Zero in the work, counseling and 16 hours of community service'],
        ['MAJ-02', 'Fighting / physical harm', 'major', 14, 'Disciplinary hearing outcome; 24 hours of community service'],
        ['MAJ-03', 'Vandalism or damage to school property', 'major', 14, 'Restitution and 16 hours of community service'],
        ['MAJ-04', 'Bullying / harassment', 'major', 14, 'Disciplinary hearing outcome and mandatory counseling program'],
        ['MAJ-05', 'Possession of prohibited items', 'major', 14, 'Disciplinary hearing outcome'],
    ];
}

function split_sql(string $sql): array
{
    $lines = array_filter(explode("\n", $sql), fn($l) => !preg_match('/^\s*--/', $l));
    return array_values(array_filter(array_map('trim', explode(';', implode("\n", $lines)))));
}

/**
 * @param array $opts admin_name, admin_email, admin_password, demo (bool)
 */
function ncms_install(array $opts): array
{
    if (is_installed()) {
        return result(false, 'The system is already installed.');
    }
    $name = trim((string)($opts['admin_name'] ?? ''));
    $email = strtolower(trim((string)($opts['admin_email'] ?? '')));
    $password = (string)($opts['admin_password'] ?? '');
    if ($name === '' || !valid_email($email) || strlen($password) < 8) {
        return result(false, 'Enter the administrator name, a valid email and a password of at least 8 characters.');
    }

    // 1. Database
    if (!getenv('NCMS_DSN')) {
        $c = cfg('db');
        try {
            $root = new PDO(sprintf('mysql:host=%s;port=%d;charset=%s', $c['host'], $c['port'], $c['charset']), $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $dbName = preg_replace('/[^A-Za-z0-9_]/', '', $c['name']);
            $root->exec('CREATE DATABASE IF NOT EXISTS `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (PDOException $e) {
            error_log('Installer DB error: ' . $e->getMessage());
            return result(false, 'Could not connect to MySQL. Start MySQL in the XAMPP Control Panel and check the database settings in includes/config.php. '
                . 'Tried ' . $c['host'] . ':' . $c['port'] . ' as user "' . $c['user'] . '" (password ' . ($c['pass'] === '' ? 'empty' : 'set') . '). '
                . 'Technical detail: ' . $e->getMessage());
        }
    }

    // 2. Tables
    $schemaFile = getenv('NCMS_SCHEMA') ?: NCMS_ROOT . '/database/schema_mysql.sql';
    foreach (split_sql((string)file_get_contents($schemaFile)) as $statement) {
        db()->exec($statement);
    }
    if ((int)fetch_val('SELECT COUNT(*) FROM users') > 0) {
        return result(false, 'This database already contains users. Use a new, empty database name in includes/config.php (or drop the old one in phpMyAdmin).');
    }

    // 3. Default data
    foreach (default_violation_types() as [$code, $vname, $sev, $days, $sanction]) {
        if (!fetch_val('SELECT id FROM violation_types WHERE code = ?', [$code])) {
            insert('violation_types', ['code' => $code, 'name' => $vname, 'description' => null, 'severity' => $sev, 'sanction_days' => $days, 'default_sanction' => $sanction, 'is_active' => 1]);
        }
    }
    $admin = create_user($name, $email, 'admin', $password, false);
    if (!$admin['ok']) {
        return $admin;
    }
    $demoAccounts = [];
    if (!empty($opts['demo'])) {
        $demoAccounts = seed_demo_data((int)$admin['id']);
    }

    // 4. Lock the installer
    if (!is_dir(storage_path())) {
        mkdir(storage_path(), 0775, true);
    }
    file_put_contents(storage_path('installed.lock'), 'Installed ' . now() . "\n");
    return result(true, 'Installation complete.', ['demo_accounts' => $demoAccounts]);
}

/**
 * Demo data that exercises every branch of the flowchart. Goes through the real workflow
 * functions, so notifications, flags and archives are created exactly as in normal use.
 * @return array list of [role, email, password]
 */
function seed_demo_data(int $adminId): array
{
    $pw = 'Demo@12345';
    $acct = [];
    $mk = function (string $name, string $email, string $role) use ($pw, &$acct) {
        $r = create_user($name, $email, $role, $pw, false);
        $acct[] = [ROLES[$role], $email, $pw];
        return fetch_one('SELECT * FROM users WHERE id = ?', [$r['id']]);
    };
    $counselor = $mk('Rosa Mendoza', 'counselor@demo.test', 'counselor');
    $reporter = $mk('Ben Reyes', 'faculty@demo.test', 'reporter');
    $mk('Elena Cruz', 'dean@demo.test', 'dean');

    $people = [
        // no, first, last, program, year, section, hasAccount
        ['2024-0001', 'Juan', 'Dela Cruz', 'BS Information Technology', 2, 'A', true],
        ['2024-0002', 'Maria', 'Santos', 'BS Business Administration', 3, 'B', true],
        ['2024-0003', 'Pedro', 'Reyes', 'BS Information Technology', 1, 'C', true],
        ['2024-0004', 'Ana', 'Lim', 'BS Education', 2, 'A', true],
        ['2024-0005', 'Carlo', 'Garcia', 'BS Information Technology', 4, 'A', true],
        ['2024-0006', 'Liza', 'Navarro', 'BS Nursing', 1, 'B', false],
        ['2024-0007', 'Mark', 'Villanueva', 'BS Business Administration', 3, 'A', true],
        ['2024-0008', 'Grace', 'Tan', 'BS Education', 2, 'B', true],
        ['2024-0009', 'Joel', 'Ramos', 'BS Nursing', 1, 'A', false],
        ['2024-0010', 'Hannah', 'Bautista', 'BS Information Technology', 3, 'B', false],
    ];
    $S = [];
    foreach ($people as [$no, $first, $last, $program, $year, $section, $account]) {
        $slug = strtolower(preg_replace('/\W+/', '', $first . $last));
        $id = create_student([
            'student_no' => $no, 'first_name' => $first, 'last_name' => $last, 'program' => $program, 'year_level' => $year, 'section' => $section,
            'email' => $slug . '@student.demo.test', 'parent_name' => 'Parent of ' . $first,
            'parent_email' => 'parent.' . $slug . '@demo.test', 'parent_phone' => '0917' . substr($no, -4) . '000',
        ]);
        if ($account) {
            ensure_student_account($id, $pw, false);
            $acct[] = ['Student', $slug . '@student.demo.test', $pw];
        }
        $S[$no] = $id;
    }
    $type = fn(string $code) => (int)fetch_val('SELECT id FROM violation_types WHERE code = ?', [$code]);
    $ago = fn(int $days, string $time = '09:30') => date('Y-m-d', strtotime("-$days days")) . ' ' . $time;
    $file = function (string $no, string $code, int $daysAgo, string $notes) use ($reporter, $type, $ago) {
        $r = report_incident($reporter, ['student' => $no, 'violation_type_id' => $type($code), 'occurred_at' => $ago($daysAgo), 'notes' => $notes]);
        return $r['incident_id'];
    };
    $userOf = fn(string $no) => fetch_one('SELECT u.* FROM users u JOIN students s ON s.user_id = u.id WHERE s.student_no = ?', [$no]);
    $ivOf = fn(int $incident) => (int)fetch_val("SELECT id FROM interventions WHERE incident_id = ? AND status IN ('queued','scheduled') ORDER BY id DESC LIMIT 1", [$incident]);
    $sanctionOf = fn(int $incident) => (int)fetch_val('SELECT id FROM sanctions WHERE incident_id = ? ORDER BY id DESC LIMIT 1', [$incident]);
    $inDays = fn(int $d) => date('Y-m-d', strtotime(sprintf('%+d days', $d)));   // 3 -> "+3 days", -6 -> "-6 days"

    // Older history, for the monthly trend and repeat-offender reports
    $file('2024-0006', 'MIN-02', 150, 'Came to school without the prescribed uniform.');   // no student account: stays unacknowledged
    $file('2024-0009', 'MIN-01', 120, 'No ID inside the campus.');
    $file('2024-0010', 'MIN-03', 95, 'Left trash in the classroom after class.');
    $b = $file('2024-0010', 'INT-03', 70, 'Using a phone during a quiz.');
    complete_session($counselor, $ivOf($b), 'Student understood the gadget policy.', 'Reflection paper on responsible gadget use', $inDays(2));
    $sb = $sanctionOf($b);
    q('UPDATE sanctions SET submitted_at = ?, status = ?, student_note = ? WHERE id = ?', [$ago(60), 'submitted', 'Reflection paper handed to the Guidance Office.', $sb]);
    verify_compliance($counselor, $sb, 'accept', 'Paper received.');

    // 1. First minor offense -> automated warning (waiting for acknowledgement)
    $file('2024-0001', 'MIN-01', 1, 'Entered the gate without the school ID.');

    // 2. Minor offense, warned and acknowledged; then a 2nd minor -> escalated (queued counseling)
    $w = $file('2024-0002', 'MIN-02', 21, 'Wearing non-uniform shirt.');
    acknowledge_warning($userOf('2024-0002'), $w);
    $file('2024-0002', 'MIN-04', 2, 'Late for the third time this week.');

    // 3. Major offense -> hearing, already scheduled
    $m = $file('2024-0003', 'MAJ-02', 3, 'Involved in a fight at the covered court.');
    schedule_intervention($counselor, $ivOf($m), date('Y-m-d\TH:i', strtotime('+3 days 09:00')));

    // 4. Missed deadline -> Unresolved / Hold + follow-up summons
    $c = $file('2024-0004', 'INT-01', 20, 'Absent in the 2nd and 3rd period without permission.');
    complete_session($counselor, $ivOf($c), 'Student promised to attend all classes.', 'Make-up activities for missed subjects', $inDays(3));
    q('UPDATE sanctions SET deadline = ? WHERE id = ?', [$inDays(-6), $sanctionOf($c)]);   // pretend the deadline already passed
    check_deadlines();

    // 5. Full cycle -> student complied -> Resolved / Cleared + archived
    $d = $file('2024-0005', 'INT-02', 40, 'Argued loudly with a faculty member.');
    complete_session($counselor, $ivOf($d), 'Apology accepted by the faculty member.', 'Written apology and 8 hours of community service', $inDays(1));
    $sd = $sanctionOf($d);
    submit_compliance($userOf('2024-0005'), $sd, 'Apology letter submitted and community service completed (certificate attached to the Guidance file).');
    verify_compliance($counselor, $sd, 'accept', 'Certificate verified.');

    // 6. Compliance submitted, waiting for the counselor to verify
    $e = $file('2024-0007', 'MAJ-01', 12, 'Copied answers during the midterm exam.');
    complete_session($counselor, $ivOf($e), 'Hearing held; student admitted the violation.', 'Counseling program and 16 hours of community service', $inDays(4));
    submit_compliance($userOf('2024-0007'), $sanctionOf($e), 'Completed 16 hours of community service at the library.');

    // 7. Sanction assigned, student still working on it
    $f = $file('2024-0008', 'INT-04', 9, 'Disrupted class repeatedly.');
    complete_session($counselor, $ivOf($f), 'Behavior contract signed.', 'Behavior contract and weekly check-in', $inDays(5));

    return $acct;
}
