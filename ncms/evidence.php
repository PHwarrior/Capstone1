<?php
/**
 * Evidence files live outside direct web access (storage/ is blocked). They are served here
 * only to people who are allowed to see the case.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
$case = case_full(input_int('id'));
if (!$case || !can_view_case($user, $case) || !$case['evidence_path']) {
    abort(404, 'File not found.');
}
$file = storage_path('evidence/' . basename($case['evidence_path']));
if (!is_file($file)) {
    abort(404, 'File not found.');
}
$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!isset($types[$ext])) {
    abort(404, 'File not found.');
}
audit((int)$user['id'], 'evidence_viewed', 'incident', (int)$case['id']);
header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . filesize($file));
header('Content-Disposition: inline; filename="evidence-' . $case['case_no'] . '.' . $ext . '"');
header('Cache-Control: private, no-store');
readfile($file);
