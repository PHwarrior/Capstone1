<?php
/**
 * Test helper: converts database/schema_mysql.sql into SQLite syntax so the automated tests can run
 * without a MySQL server.   php tests/sqlite_schema.php /path/to/output.sql
 * (Not needed on XAMPP: the real system uses schema_mysql.sql directly.)
 */
function mysql_to_sqlite(string $sql): string
{
    $sql = preg_replace('/^\s*id INT UNSIGNED NOT NULL AUTO_INCREMENT,/m', '  id INTEGER PRIMARY KEY AUTOINCREMENT,', $sql);
    $sql = preg_replace('/^\s*PRIMARY KEY \(id\),?\s*$/m', '', $sql);
    $sql = preg_replace('/^\s*UNIQUE KEY \w+ \(([^)]+)\)/m', '  UNIQUE ($1)', $sql);
    $sql = preg_replace('/^\s*KEY \w+ \([^)]+\),?\s*$/m', '', $sql);
    $sql = preg_replace('/\)\s*ENGINE=[^;]*;/', ');', $sql);
    $sql = preg_replace('/,\s*\n\s*\)/', "\n)", $sql);          // trailing commas left by removed lines
    $sql = preg_replace('/,(\s*\n)+(\s*,)/', ',', $sql);
    return $sql;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    $out = $argv[1] ?? 'php://stdout';
    file_put_contents($out, mysql_to_sqlite(file_get_contents(__DIR__ . '/../database/schema_mysql.sql')));
}
