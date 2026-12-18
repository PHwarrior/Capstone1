<?php
/**
 * Small shared helpers: escaping, flash messages, CSRF, labels, formatting, paging, CSV.
 */

const SEVERITIES = ['minor' => 'Minor', 'intermediate' => 'Intermediate', 'major' => 'Major'];
const SEVERITY_CLASS = ['minor' => 'b-blue', 'intermediate' => 'b-amber', 'major' => 'b-red'];

const INCIDENT_STATUS = [
    'warning_issued'      => ['Warning issued', 'b-blue'],
    'pending_counseling'  => ['Pending counseling / hearing', 'b-amber'],
    'awaiting_compliance' => ['Awaiting compliance', 'b-indigo'],
    'unresolved_hold'     => ['Unresolved / Hold', 'b-red'],
    'resolved'            => ['Resolved / Cleared', 'b-green'],
    'dismissed'           => ['Dismissed', 'b-gray'],
];
const OPEN_STATUSES = ['pending_counseling', 'awaiting_compliance', 'unresolved_hold'];

const SANCTION_STATUS = [
    'pending'   => ['Pending', 'b-amber'],
    'submitted' => ['Submitted - awaiting verification', 'b-indigo'],
    'complied'  => ['Complied', 'b-green'],
    'overdue'   => ['Overdue (not complied)', 'b-red'],
    'cancelled' => ['Cancelled', 'b-gray'],
];

const INTERVENTION_STATUS = [
    'queued'    => ['Queued - needs a schedule', 'b-amber'],
    'scheduled' => ['Scheduled', 'b-indigo'],
    'completed' => ['Completed', 'b-green'],
    'cancelled' => ['Cancelled', 'b-gray'],
];
const INTERVENTION_TYPE = ['counseling' => 'Counseling session', 'hearing' => 'Disciplinary hearing', 'summons' => 'Follow-up summons'];

const ROLES = [
    'reporter'  => 'Reporter (Faculty / Rules Committee)',
    'counselor' => 'Guidance Counselor / Prefect of Discipline',
    'admin'     => 'Administrator',
    'dean'      => 'Dean (analytics, read-only)',
    'student'   => 'Student',
];

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function today(): string
{
    return date('Y-m-d');
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function abort(int $code, string $message): void
{
    http_response_code($code);
    page_header('Error ' . $code);
    echo '<div class="card"><h1>' . h($message) . '</h1><p><a href="dashboard.php">Back to the dashboard</a></p></div>';
    page_footer();
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** Trimmed string from POST, then GET. */
function input(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function input_int(string $key, int $default = 0): int
{
    return (int)input($key, (string)$default);
}

// ---- flash messages ---------------------------------------------------------------------

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = [$type, $message];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

// ---- CSRF -------------------------------------------------------------------------------

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function csrf_verify(): void
{
    $sent = $_POST['_csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        exit('Your session expired or the form was invalid. Go back, refresh the page and try again.');
    }
}

// ---- formatting -------------------------------------------------------------------------

function fmt_dt(?string $value): string
{
    return $value ? date('M j, Y g:i A', strtotime($value)) : '-';
}

function fmt_date(?string $value): string
{
    return $value ? date('M j, Y', strtotime($value)) : '-';
}

function badge(string $label, string $class): string
{
    return '<span class="badge ' . h($class) . '">' . h($label) . '</span>';
}

function status_badge(string $status): string
{
    [$label, $class] = INCIDENT_STATUS[$status] ?? [$status, 'b-gray'];
    return badge($label, $class);
}

function severity_badge(string $severity): string
{
    return badge(SEVERITIES[$severity] ?? $severity, SEVERITY_CLASS[$severity] ?? 'b-gray');
}

function sanction_badge(string $status): string
{
    [$label, $class] = SANCTION_STATUS[$status] ?? [$status, 'b-gray'];
    return badge($label, $class);
}

function intervention_badge(string $status): string
{
    [$label, $class] = INTERVENTION_STATUS[$status] ?? [$status, 'b-gray'];
    return badge($label, $class);
}

function student_label(array $s): string
{
    return $s['student_no'] . ' — ' . $s['last_name'] . ', ' . $s['first_name'];
}

function full_name(array $s): string
{
    return $s['first_name'] . ' ' . $s['last_name'];
}

// ---- pagination -------------------------------------------------------------------------

function paginate(int $total, int $page, ?int $perPage = null): array
{
    $perPage = $perPage ?: (int)cfg('per_page', 15);
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min(max(1, $page), $pages);
    return ['total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $perPage, 'offset' => ($page - 1) * $perPage];
}

function pager_html(array $p, array $query): string
{
    if ($p['pages'] <= 1) {
        return '';
    }
    $out = '<div class="pager">';
    for ($i = 1; $i <= $p['pages']; $i++) {
        $q = http_build_query(array_merge($query, ['page' => $i]));
        $out .= $i === $p['page']
            ? '<span class="current">' . $i . '</span>'
            : '<a href="?' . h($q) . '">' . $i . '</a>';
    }
    return $out . '</div>';
}

// ---- CSV --------------------------------------------------------------------------------

/** Neutralise spreadsheet formula injection (cells starting with = + - @). */
function csv_cell($value): string
{
    $s = (string)$value;
    if ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) {
        $s = "'" . $s;
    }
    return $s;
}

function random_password(int $length = 10): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $out;
}

function valid_email(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 190;
}
