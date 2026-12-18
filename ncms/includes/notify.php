<?php
/**
 * Automated notifications (flowchart: "triggers automated notifications").
 * Each message is saved in the `notifications` table. If email is enabled in config.php it is
 * also sent with PHP mail(). Students read their messages inside the system (their inbox).
 */

function send_notification(array $n): int
{
    $email = trim((string)($n['recipient_email'] ?? ''));
    $subject = '[' . cfg('short_name') . '] ' . str_replace(["\r", "\n"], ' ', $n['subject']);
    $body = $n['body'] . "\n\n--\n" . cfg('mail.from_name') . "\nThis is an automated message from the " . cfg('app_name') . '.';
    $status = 'logged';
    $error = null;

    if ($email === '' || !valid_email($email)) {
        $status = 'failed';
        $error = 'No valid email address on file';
    } elseif (cfg('mail.enabled')) {
        $headers = 'From: ' . cfg('mail.from_name') . ' <' . cfg('mail.from') . ">\r\nContent-Type: text/plain; charset=UTF-8";
        if (@mail($email, $subject, $body, $headers)) {
            $status = 'sent';
        } else {
            $status = 'failed';
            $error = 'mail() failed - check the mail settings (see README)';
        }
    }

    return insert('notifications', [
        'incident_id'     => $n['incident_id'] ?? null,
        'student_id'      => $n['student_id'] ?? null,
        'recipient_type'  => $n['recipient_type'],
        'recipient_email' => $email !== '' ? $email : null,
        'type'            => $n['type'],
        'subject'         => mb_substr($subject, 0, 255),
        'body'            => $body,
        'status'          => $status,
        'error'           => $error,
        'is_read'         => 0,
        'created_at'      => now(),
    ]);
}

function notify_student(array $student, ?int $incidentId, string $type, string $subject, string $body): void
{
    send_notification([
        'incident_id' => $incidentId, 'student_id' => (int)$student['id'], 'recipient_type' => 'student',
        'recipient_email' => $student['email'], 'type' => $type, 'subject' => $subject,
        'body' => 'Dear ' . $student['first_name'] . ",\n\n" . $body,
    ]);
}

function notify_parent(array $student, ?int $incidentId, string $type, string $subject, string $body): void
{
    $name = trim((string)($student['parent_name'] ?? '')) ?: 'Parent/Guardian';
    send_notification([
        'incident_id' => $incidentId, 'student_id' => (int)$student['id'], 'recipient_type' => 'parent',
        'recipient_email' => $student['parent_email'] ?? '', 'type' => $type, 'subject' => $subject,
        'body' => 'Dear ' . $name . ",\n\nRegarding your child, " . full_name($student) . ' (' . $student['student_no'] . "):\n\n" . $body,
    ]);
}

function notify_staff(?int $incidentId, ?int $studentId, string $type, string $subject, string $body): void
{
    foreach (fetch_all("SELECT name, email FROM users WHERE is_active = 1 AND role IN ('counselor', 'admin')") as $staff) {
        send_notification([
            'incident_id' => $incidentId, 'student_id' => $studentId, 'recipient_type' => 'staff',
            'recipient_email' => $staff['email'], 'type' => $type, 'subject' => $subject,
            'body' => 'Dear ' . $staff['name'] . ",\n\n" . $body,
        ]);
    }
}

/** Notify the student and, if parent details exist, the parent/guardian. */
function notify_student_and_parent(array $student, ?int $incidentId, string $type, string $subject, string $body): void
{
    notify_student($student, $incidentId, $type, $subject, $body);
    notify_parent($student, $incidentId, $type, $subject, $body);
}
