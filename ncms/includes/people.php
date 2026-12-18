<?php
/**
 * Creating users and students (used by the admin pages, the CSV import and the installer).
 */

function create_user(string $name, string $email, string $role, string $password, bool $mustChange = true): array
{
    $name = trim($name);
    $email = strtolower(trim($email));
    if ($name === '' || mb_strlen($name) > 120) {
        return result(false, 'Enter the full name.');
    }
    if (!valid_email($email)) {
        return result(false, 'Enter a valid email address.');
    }
    if (!isset(ROLES[$role])) {
        return result(false, 'Choose a valid role.');
    }
    if (strlen($password) < 8) {
        return result(false, 'The password must be at least 8 characters.');
    }
    if (fetch_val('SELECT id FROM users WHERE email = ?', [$email])) {
        return result(false, 'That email address is already used by another account.');
    }
    $id = insert('users', [
        'name' => $name, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'role' => $role, 'is_active' => 1, 'must_change_password' => $mustChange ? 1 : 0, 'created_at' => now(),
    ]);
    return result(true, 'Account created.', ['id' => $id]);
}

/** @return array{0:array,1:array} [errors, cleaned data] */
function validate_student(array $in, ?int $ignoreId = null): array
{
    $e = [];
    $c = [];
    foreach (['student_no' => 30, 'first_name' => 80, 'last_name' => 80, 'program' => 120, 'section' => 30, 'parent_name' => 120] as $f => $max) {
        $c[$f] = trim((string)($in[$f] ?? ''));
        if (mb_strlen($c[$f]) > $max) {
            $e[] = ucfirst(str_replace('_', ' ', $f)) . " is too long (max $max).";
        }
    }
    foreach (['student_no' => 'Student number', 'first_name' => 'First name', 'last_name' => 'Last name'] as $f => $label) {
        if ($c[$f] === '') {
            $e[] = "$label is required.";
        }
    }
    if (str_contains($c['student_no'], ' — ')) {
        $e[] = 'Student number cannot contain " — ".';
    }
    $c['email'] = strtolower(trim((string)($in['email'] ?? '')));
    if (!valid_email($c['email'])) {
        $e[] = 'A valid student email is required (it is the student\'s login and notification address).';
    }
    $c['parent_email'] = strtolower(trim((string)($in['parent_email'] ?? '')));
    if ($c['parent_email'] !== '' && !valid_email($c['parent_email'])) {
        $e[] = 'The parent email address is not valid.';
    }
    $c['parent_phone'] = trim((string)($in['parent_phone'] ?? ''));
    if (mb_strlen($c['parent_phone']) > 30) {
        $e[] = 'Parent phone is too long.';
    }
    $year = trim((string)($in['year_level'] ?? ''));
    $c['year_level'] = $year === '' ? null : (int)$year;
    if ($c['year_level'] !== null && ($c['year_level'] < 1 || $c['year_level'] > 12)) {
        $e[] = 'Year level must be between 1 and 12.';
    }
    $ignore = $ignoreId ?? 0;
    if ($c['student_no'] !== '' && fetch_val('SELECT id FROM students WHERE student_no = ? AND id <> ?', [$c['student_no'], $ignore])) {
        $e[] = 'That student number already exists.';
    }
    if ($c['email'] !== '' && fetch_val('SELECT id FROM students WHERE email = ? AND id <> ?', [$c['email'], $ignore])) {
        $e[] = 'That student email already exists.';
    }
    foreach (['program', 'section', 'parent_name', 'parent_email', 'parent_phone'] as $f) {
        if ($c[$f] === '') {
            $c[$f] = null;
        }
    }
    return [$e, $c];
}

function create_student(array $clean): int
{
    return insert('students', $clean + ['user_id' => null, 'is_flagged' => 0, 'clearance_blocked' => 0, 'created_at' => now(), 'updated_at' => now()]);
}

/**
 * Give a student a login (their school email) if they do not have one.
 * @return string|null the temporary password, or null if an account was not created
 */
function ensure_student_account(int $studentId, ?string $password = null, bool $mustChange = true): ?string
{
    $s = fetch_one('SELECT * FROM students WHERE id = ?', [$studentId]);
    if (!$s || $s['user_id']) {
        return null;
    }
    $existing = fetch_one('SELECT id, role FROM users WHERE email = ?', [$s['email']]);
    if ($existing) {
        return null;      // the email belongs to a non-student account; do not hijack it
    }
    $password ??= random_password(10);
    $r = create_user(full_name($s), $s['email'], 'student', $password, $mustChange);
    if (!$r['ok']) {
        return null;
    }
    update('students', ['user_id' => $r['id'], 'updated_at' => now()], 'id = ?', [$studentId]);
    return $password;
}
