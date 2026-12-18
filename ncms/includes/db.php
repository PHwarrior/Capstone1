<?php
/**
 * Database access (PDO). All queries use prepared statements.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    try {
        $override = getenv('NCMS_DSN');   // tests only, e.g. sqlite:/tmp/test.db
        if ($override) {
            $pdo = new PDO($override);
        } else {
            $c = cfg('db');
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset']);
            $pdo = new PDO($dsn, $c['user'], $c['pass']);
        }
    } catch (PDOException $e) {
        db_unreachable($e);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }
    return $pdo;
}

function db_driver(): string
{
    return db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function db_unreachable(PDOException $e): void
{
    error_log('DB connection failed: ' . $e->getMessage());
    $msg = 'Cannot connect to the database. In the XAMPP Control Panel make sure MySQL is started, '
         . 'then check the settings in includes/config.php.';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $msg . "\n");
        exit(1);
    }
    http_response_code(503);
    echo '<!doctype html><meta charset="utf-8"><title>Database unavailable</title><link rel="stylesheet" href="assets/style.css">'
       . '<div class="auth-wrap"><div class="card"><h1>Database unavailable</h1><p>' . htmlspecialchars($msg, ENT_QUOTES) . '</p></div></div>';
    exit;
}

function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function fetch_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function fetch_one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function fetch_val(string $sql, array $params = [])
{
    $row = q($sql, $params)->fetch(PDO::FETCH_NUM);
    return $row === false ? null : $row[0];
}

/** Table and column names come from code, never from user input. */
function insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES ('
         . implode(', ', array_fill(0, count($cols), '?')) . ')';
    q($sql, array_values($data));
    return (int)db()->lastInsertId();
}

function update(string $table, array $data, string $where, array $params = []): int
{
    $set = implode(', ', array_map(fn($c) => $c . ' = ?', array_keys($data)));
    return q('UPDATE ' . $table . ' SET ' . $set . ' WHERE ' . $where, array_merge(array_values($data), $params))->rowCount();
}

function placeholders(array $values): string
{
    return implode(', ', array_fill(0, count($values), '?'));
}

function in_transaction(callable $fn)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $fn();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function audit(?int $userId, string $action, ?string $subjectType = null, ?int $subjectId = null, ?string $details = null): void
{
    try {
        insert('audit_logs', [
            'user_id'      => $userId,
            'action'       => $action,
            'subject_type' => $subjectType,
            'subject_id'   => $subjectId,
            'details'      => $details !== null ? mb_substr($details, 0, 500) : null,
            'ip_address'   => $_SERVER['REMOTE_ADDR'] ?? 'cli',
            'created_at'   => now(),
        ]);
    } catch (Throwable $e) {
        error_log('audit failed: ' . $e->getMessage());   // never break the main workflow
    }
}
