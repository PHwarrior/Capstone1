<?php
/**
 * Optional: run the deadline check from the command line or Windows Task Scheduler.
 *   C:\xampp\php\php.exe C:\xampp\htdocs\ncms\cron\check_deadlines.php
 * (The system also runs this check by itself every few minutes while staff are using it.)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Command line only.');
}
require dirname(__DIR__) . '/includes/bootstrap.php';
$n = check_deadlines();
echo date('c') . " - $n sanction(s) moved to Unresolved / Hold.\n";
