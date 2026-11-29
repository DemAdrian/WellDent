<?php
// Appointment reminders: scheduling, and delivery by email.

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;

function reminder_message(array $appt): string
{
    return strtr(config('reminders.template'), [
        '{first_name}' => first_name($appt['full_name']),
        '{clinic}'     => config('clinic.name'),
        '{procedure}'  => mb_strtolower($appt['procedure_name']),
        '{date}'       => date('D, M j', strtotime($appt['starts_at'])),
        '{time}'       => date('g:i A', strtotime($appt['starts_at'])),
    ]);
}

/**
 * (Re)schedule the email reminder for an appointment, sent at the configured
 * time the day before. Patients without a valid email get none.
 */
function schedule_appointment_reminders(int $appointmentId): void
{
    // Failed ones go too, so nobody retries a reminder for an old time.
    q("UPDATE reminders SET status = 'cancelled' WHERE appointment_id = ? AND status IN ('scheduled','failed')", [$appointmentId]);

    $appt = q_row('SELECT a.*, p.full_name, p.email, p.status AS patient_status FROM appointments a
        JOIN patients p ON p.id = a.patient_id WHERE a.id = ?', [$appointmentId]);
    if (!$appt || $appt['patient_status'] === 'archived' || in_array($appt['status'], ['cancelled', 'no_show', 'completed'], true)) {
        return;
    }
    $recipient = (string) $appt['email'];
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return;
    }

    $start = strtotime($appt['starts_at']);
    if ($start < time() + 2 * 3600) {
        return; // too late for a reminder to be useful
    }
    $sendAt = strtotime(date('Y-m-d', $start - 86400) . ' ' . config('reminders.send_time'));
    $sendAt = max($sendAt, time());

    $message = reminder_message($appt);
    // The patient already got this exact reminder (e.g. only the status changed afterwards).
    if (q_val("SELECT 1 FROM reminders WHERE appointment_id = ? AND recipient = ? AND message = ? AND status = 'sent'",
        [$appointmentId, $recipient, $message])) {
        return;
    }
    q('INSERT INTO reminders (patient_id, appointment_id, recipient, message, send_at) VALUES (?, ?, ?, ?, ?)',
        [$appt['patient_id'], $appointmentId, $recipient, $message, date('Y-m-d H:i:s', $sendAt)]);
}

/** Re-plans reminders for a patient's upcoming appointments, e.g. after their name or email changed. */
function reschedule_patient_reminders(int $patientId): void
{
    $upcoming = q_all("SELECT id FROM appointments WHERE patient_id = ? AND starts_at > NOW()
        AND status NOT IN ('cancelled','no_show','completed')", [$patientId]);
    foreach ($upcoming as $a) {
        schedule_appointment_reminders((int) $a['id']);
    }
}

/** Error shown on reminders that were dropped because their appointment had already started. */
const REMINDER_TOO_LATE = 'Not sent: the appointment time had already passed.';

/**
 * Sends every scheduled reminder that is due. Returns [sent, failed, skipped]; skipped counts
 * appointment reminders cancelled because the appointment had already started (e.g. the clinic
 * PC was off when they were due), so patients never get a reminder for a visit that is over.
 */
function process_due_reminders(?int $onlyId = null): array
{
    $only = $onlyId !== null ? ' AND r.id = ?' : '';
    $params = $onlyId !== null ? [$onlyId] : [];
    $skipped = q("UPDATE reminders r JOIN appointments a ON a.id = r.appointment_id
        SET r.status = 'cancelled', r.error = ?
        WHERE r.status = 'scheduled' AND r.send_at <= NOW() AND a.starts_at <= NOW()$only",
        [REMINDER_TOO_LATE, ...$params])->rowCount();

    $sql = "SELECT r.* FROM reminders r WHERE r.status = 'scheduled' AND r.send_at <= NOW()$only";
    // Rows are marked sent before sending; don't let a closed tab or the web time limit
    // stop the batch halfway and leave a claimed reminder that never went out.
    ignore_user_abort(true);
    set_time_limit(0);

    $sent = $failed = 0;
    foreach (q_all($sql . ' ORDER BY r.send_at LIMIT 100', $params) as $r) {
        // Claim the row before sending, so a scheduled run and a "Send due now" click can't both send it.
        // The appointment check repeats here in case it started while earlier emails in this batch were going out.
        $claimed = q("UPDATE reminders r LEFT JOIN appointments a ON a.id = r.appointment_id
            SET r.status = 'sent', r.sent_at = NOW(), r.error = NULL
            WHERE r.id = ? AND r.status = 'scheduled' AND (a.id IS NULL OR a.starts_at > NOW())", [$r['id']])->rowCount();
        if ($claimed === 0) {
            continue;
        }
        [$ok, $error] = send_email($r['recipient'], config('clinic.name') . ' appointment reminder', $r['message']);
        if ($ok) {
            $sent++;
        } else {
            q("UPDATE reminders SET status = 'failed', sent_at = NULL, error = ? WHERE id = ?", [mb_substr($error, 0, 255), $r['id']]);
            $failed++;
        }
    }
    return [$sent, $failed, $skipped];
}

/** Test mode: appends the email to storage/outbox.log instead of sending it. */
function write_outbox(string $to, string $subject, string $message): array
{
    $line = sprintf("[%s] EMAIL to %s (%s): %s\n", date('Y-m-d H:i:s'), $to, $subject, $message);
    $ok = file_put_contents(APP_ROOT . '/storage/outbox.log', $line, FILE_APPEND | LOCK_EX) !== false;
    return [$ok, $ok ? '' : 'Could not write storage/outbox.log'];
}

/** True when emails are really sent (the smtp driver), false in test mode. */
function email_enabled(): bool
{
    return config('email.driver') === 'smtp';
}

/** Plain-text email over SMTP (e.g. Gmail) with PHPMailer. Returns [ok, error]. */
function send_email(string $to, string $subject, string $message): array
{
    if (!email_enabled()) {
        return write_outbox($to, $subject, $message);
    }
    require_once APP_ROOT . '/includes/lib/PHPMailer/Exception.php';
    require_once APP_ROOT . '/includes/lib/PHPMailer/PHPMailer.php';
    require_once APP_ROOT . '/includes/lib/PHPMailer/SMTP.php';

    $username = (string) config('email.username');
    $from = (string) config('email.from');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $from = $username; // the sender must be an address; the display name is from_name
    }
    if ($from === '' || (string) config('email.host') === '') {
        return [false, 'Email is not configured: set email.host and email.username in config.local.php'];
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = (string) config('email.host');
        $mail->Port       = (int) config('email.port', 587);
        $mail->SMTPSecure = (string) config('email.encryption', 'tls');
        $mail->SMTPAutoTLS = $mail->SMTPSecure !== '';
        $mail->SMTPAuth   = $username !== '';
        $mail->Username   = $username;
        $mail->Password   = (string) config('email.password');
        $mail->Timeout    = 20;
        $mail->CharSet    = PHPMailer::CHARSET_UTF8;
        $mail->setFrom($from, (string) config('email.from_name', config('clinic.name')));
        $mail->addAddress($to);
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->isHTML(false);
        $mail->send();
        return [true, ''];
    } catch (MailerException $ex) {
        return [false, 'Email failed: ' . ($mail->ErrorInfo ?: $ex->getMessage())];
    }
}
