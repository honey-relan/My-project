<?php
/**
 * Mahadev Clinic — cron_reminder.php
 * ─────────────────────────────────────────────
 * Automated SMS reminder scheduler.
 * Run this every minute via cron job:
 *
 *   * * * * * php /var/www/html/mahadev/cron_reminder.php >> /var/log/mahadev_cron.log 2>&1
 *
 * Logic:
 *   1. Query appointments where:
 *      - status = 'Pending'
 *      - reminder_sent = 0
 *      - appointment datetime is between NOW+29min and NOW+31min
 *        (2-minute window to handle cron timing drift)
 *   2. For each match: send SMS to patient + doctor
 *   3. Mark reminder_sent = 1 to prevent duplicates
 *
 * Can also be triggered manually:
 *   php cron_reminder.php
 *   php cron_reminder.php --dry-run   (shows what would be sent, no actual SMS)
 */

require_once __DIR__ . '/config.php';

// ── CLI ONLY (prevent web access) ────────────
if (PHP_SAPI !== 'cli' && !defined('ALLOW_WEB_CRON')) {
    // Allow web trigger with secret token for hosting environments without cron
    $token = $_GET['token'] ?? '';
    if ($token !== 'mahadev_cron_' . date('Ymd')) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden']);
        exit;
    }
    define('ALLOW_WEB_CRON', true);
}

$dryRun = in_array('--dry-run', $argv ?? [], true);
$log    = [];

logMsg("═══ Mahadev Clinic Cron Reminder ═══");
logMsg("Run time: " . date('Y-m-d H:i:s'));
logMsg("Dry run:  " . ($dryRun ? 'YES' : 'NO'));

// ── CONNECT TO DATABASE ───────────────────────
try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    logMsg("ERROR: DB connection failed — " . $e->getMessage());
    outputLog($log);
    exit(1);
}

// ── FIND APPOINTMENTS DUE FOR REMINDER ────────
// Window: appointment time is 29–31 minutes from now
$windowStart = date('Y-m-d H:i:s', strtotime('+' . (REMINDER_MINUTES_BEFORE - 1) . ' minutes'));
$windowEnd   = date('Y-m-d H:i:s', strtotime('+' . (REMINDER_MINUTES_BEFORE + 1) . ' minutes'));

$sql = "
    SELECT id, phone_number, patient_name, appt_date, appt_time, appt_slot, doctor
    FROM   appointments
    WHERE  status        = 'Pending'
    AND    reminder_sent = 0
    AND    CONCAT(appt_date, ' ', appt_time) BETWEEN :window_start AND :window_end
";

$stmt = $pdo->prepare($sql);
$stmt->execute([':window_start' => $windowStart, ':window_end' => $windowEnd]);
$appointments = $stmt->fetchAll();

logMsg("Appointments in window [{$windowStart} → {$windowEnd}]: " . count($appointments));

if (empty($appointments)) {
    logMsg("No reminders to send.");
    outputLog($log);
    exit(0);
}

// ── PROCESS EACH APPOINTMENT ──────────────────
$sent = 0; $failed = 0;

foreach ($appointments as $appt) {
    $patientPhone = COUNTRY_CODE . $appt['phone_number'];
    $doctorPhone  = COUNTRY_CODE . DOCTOR_PHONE;
    $slot         = $appt['appt_slot'];
    $name         = $appt['patient_name'];
    $date         = date('d M Y', strtotime($appt['appt_date']));

    // Build messages
    $patientMsg = "Reminder: Your appointment at " . CLINIC_NAME . " is at {$slot} today ({$date}). Please arrive 5 minutes early.";
    $doctorMsg  = "Reminder: Appointment with {$name} at {$slot} today ({$date}). — " . CLINIC_NAME;

    logMsg("Processing appt #{$appt['id']} — {$name} ({$patientPhone}) at {$slot}");

    if ($dryRun) {
        logMsg("  [DRY RUN] Would send to patient: {$patientMsg}");
        logMsg("  [DRY RUN] Would send to doctor:  {$doctorMsg}");
        $sent++;
        continue;
    }

    // Send to patient
    $patResult = sendSmsViaTwilio($patientPhone, $patientMsg);
    logSms($pdo, $appt['id'], $patientPhone, $patientMsg, $patResult);

    // Send to doctor
    $docResult = sendSmsViaTwilio($doctorPhone, $doctorMsg);
    logSms($pdo, $appt['id'], $doctorPhone, $doctorMsg, $docResult);

    if ($patResult['success'] || $docResult['success']) {
        // Mark reminder as sent regardless of partial failure
        $update = $pdo->prepare('UPDATE appointments SET reminder_sent = 1 WHERE id = :id');
        $update->execute([':id' => $appt['id']]);
        logMsg("  ✓ Reminder sent. DB updated.");
        $sent++;
    } else {
        logMsg("  ✗ Both SMS failed. Will retry next cron run.");
        $failed++;
    }
}

logMsg("Done. Sent: {$sent} | Failed: {$failed}");
outputLog($log);
exit($failed > 0 ? 1 : 0);


// ═══════════════════════════════════════════════
// FUNCTION: sendSmsViaTwilio
// ═══════════════════════════════════════════════
function sendSmsViaTwilio(string $to, string $message): array
{
    $url  = 'https://api.twilio.com/2010-04-01/Accounts/' . TWILIO_ACCOUNT_SID . '/Messages.json';
    $data = http_build_query([
        'From' => TWILIO_FROM_NUMBER,
        'To'   => $to,
        'Body' => $message,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $data,
        CURLOPT_USERPWD        => TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        return ['success' => false, 'error' => $curlErr, 'sid' => null];
    }

    $json = json_decode($response, true);
    if ($httpCode >= 400) {
        return ['success' => false, 'error' => $json['message'] ?? "HTTP {$httpCode}", 'sid' => null];
    }

    return ['success' => true, 'sid' => $json['sid'] ?? null, 'status' => $json['status'] ?? 'queued'];
}

function logSms(PDO $pdo, int $apptId, string $recipient, string $message, array $result): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO sms_log (appt_id, recipient, message, twilio_sid, status, error_message)
             VALUES (:appt_id, :recipient, :message, :sid, :status, :error)'
        );
        $stmt->execute([
            ':appt_id'   => $apptId,
            ':recipient' => $recipient,
            ':message'   => $message,
            ':sid'       => $result['sid'],
            ':status'    => $result['success'] ? 'sent' : 'failed',
            ':error'     => $result['error'] ?? null,
        ]);
    } catch (Exception $e) {
        logMsg("  DB log error: " . $e->getMessage());
    }
}

function logMsg(string $msg): void
{
    global $log;
    $line = '[' . date('H:i:s') . '] ' . $msg;
    $log[] = $line;
    echo $line . PHP_EOL;
}

function outputLog(array $log): void
{
    if (defined('ALLOW_WEB_CRON')) {
        header('Content-Type: application/json');
        echo json_encode(['log' => $log]);
    }
}
