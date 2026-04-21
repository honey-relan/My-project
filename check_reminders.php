<?php
/**
 * ═══════════════════════════════════════════════════════════
 *  Mahadev Clinic — check_reminders.php
 *  Automated SMS Reminder System (Cron-Based)
 * ═══════════════════════════════════════════════════════════
 *
 *  HOW IT WORKS:
 *  ─────────────
 *  This script runs every 1 minute via a cron job.
 *  Each run it asks MySQL: "Which appointments are exactly
 *  30 minutes away right now?" — using MySQL's own NOW()
 *  so timezone is always consistent with the stored data.
 *
 *  For every matching appointment it:
 *    1. Sends SMS to the patient via Twilio
 *    2. Sends SMS to the doctor via Twilio
 *    3. Marks reminder_sent = 1  (prevents duplicate sends)
 *    4. Logs every SMS attempt to the sms_log table
 *
 *  CRON SETUP (run every minute):
 *  ────────────────────────────────
 *  Open crontab:
 *    crontab -e
 *
 *  Add this line (adjust path to match your server):
 *    * * * * * /usr/bin/php /var/www/html/mahadev/check_reminders.php >> /var/log/mahadev_reminders.log 2>&1
 *
 *  Verify cron is running:
 *    tail -f /var/log/mahadev_reminders.log
 *
 *  MANUAL TEST:
 *  ─────────────
 *    php check_reminders.php              # live run
 *    php check_reminders.php --dry-run    # simulate without sending SMS
 *    php check_reminders.php --status     # show pending reminders only
 *
 *  WEB TRIGGER (shared hosting without cron):
 *  ────────────────────────────────────────────
 *    https://yourdomain.com/mahadev/check_reminders.php?token=YOUR_CRON_TOKEN
 *    (token is defined in config.php as CRON_SECRET_TOKEN)
 *
 * ═══════════════════════════════════════════════════════════
 */

declare(strict_types=1);

// ── LOAD CONFIG ───────────────────────────────────────────
require_once __DIR__ . '/config.php';

// ── SECURITY: block direct browser access ────────────────
$isCli = (PHP_SAPI === 'cli');
$isWeb = !$isCli;

if ($isWeb) {
    header('Content-Type: application/json');
    $token = trim($_GET['token'] ?? '');
    if ($token !== CRON_SECRET_TOKEN) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden. Invalid or missing token.']);
        exit(1);
    }
}

// ── PARSE CLI FLAGS ───────────────────────────────────────
$args   = $argv ?? [];
$dryRun = in_array('--dry-run', $args, true);
$status = in_array('--status',  $args, true);

// ── LOGGING SETUP ─────────────────────────────────────────
$logLines = [];

function log_msg(string $msg, string $level = 'INFO'): void
{
    global $logLines;
    $line = sprintf('[%s] [%s] %s', date('Y-m-d H:i:s'), $level, $msg);
    $logLines[] = $line;
    echo $line . PHP_EOL;
}

// ── HEADER ────────────────────────────────────────────────
log_msg('════════════════════════════════════════');
log_msg('Mahadev Clinic — SMS Reminder Check');
log_msg('Server time : ' . date('Y-m-d H:i:s'));
log_msg('Timezone    : ' . date_default_timezone_get());
log_msg('Mode        : ' . ($dryRun ? 'DRY RUN (no SMS sent)' : 'LIVE'));
log_msg('════════════════════════════════════════');

// ── CONNECT TO MYSQL ──────────────────────────────────────
try {
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        DB_HOST, DB_NAME, DB_CHARSET
    );
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // ── CRITICAL: sync PHP timezone with MySQL ────────────
    // This ensures NOW() in MySQL matches PHP's date() calls.
    $pdo->exec("SET time_zone = '" . MYSQL_TIMEZONE . "'");

    log_msg('DB connected. MySQL timezone set to: ' . MYSQL_TIMEZONE);

} catch (PDOException $e) {
    log_msg('FATAL: DB connection failed — ' . $e->getMessage(), 'ERROR');
    outputResult(false, 'DB connection failed', $logLines, $isWeb);
    exit(1);
}

// ── STATUS MODE: just show pending reminders ──────────────
if ($status) {
    $stmt = $pdo->query("
        SELECT id, phone_number, patient_name, appt_date, appt_slot,
               CONCAT(appt_date, ' ', appt_time) AS appt_datetime,
               TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date, ' ', appt_time)) AS minutes_away
        FROM   appointments
        WHERE  status        = 'Pending'
        AND    reminder_sent = 0
        AND    CONCAT(appt_date, ' ', appt_time) > NOW()
        ORDER  BY appt_date ASC, appt_time ASC
        LIMIT  50
    ");
    $rows = $stmt->fetchAll();
    log_msg('Pending reminders: ' . count($rows));
    foreach ($rows as $r) {
        log_msg(sprintf(
            '  #%d | %s | %s | %s | %d min away',
            $r['id'], $r['patient_name'], $r['phone_number'],
            $r['appt_slot'], $r['minutes_away']
        ));
    }
    outputResult(true, 'Status check complete', $logLines, $isWeb, ['pending' => $rows]);
    exit(0);
}

// ═══════════════════════════════════════════════════════════
//  CORE QUERY — Find appointments due for reminder
//
//  Logic:
//    TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date,' ',appt_time))
//    returns the number of whole minutes until the appointment.
//
//  We use a ±1 minute window (29–31 min) to absorb cron drift.
//  reminder_sent = 0 guarantees no duplicate SMS.
//
//  Example: cron runs at 20:59:45
//    Appointment at 21:30:00
//    TIMESTAMPDIFF = 30 minutes → MATCH ✓
//
//  Example: cron runs at 21:00:15
//    Appointment at 21:30:00
//    TIMESTAMPDIFF = 29 minutes → MATCH ✓ (within window)
// ═══════════════════════════════════════════════════════════
$sql = "
    SELECT
        id,
        phone_number,
        patient_name,
        appt_date,
        appt_time,
        appt_slot,
        doctor,
        notes,
        CONCAT(appt_date, ' ', appt_time)                          AS appt_datetime,
        TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date, ' ', appt_time)) AS minutes_away
    FROM
        appointments
    WHERE
        status        = 'Pending'
        AND reminder_sent = 0
        AND TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date, ' ', appt_time))
            BETWEEN :min_before AND :max_before
    ORDER BY
        appt_date ASC, appt_time ASC
";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':min_before' => REMINDER_MINUTES_BEFORE - 1,   // 29
        ':max_before' => REMINDER_MINUTES_BEFORE + 1,   // 31
    ]);
    $appointments = $stmt->fetchAll();
} catch (PDOException $e) {
    log_msg('FATAL: Query failed — ' . $e->getMessage(), 'ERROR');
    outputResult(false, 'Query failed', $logLines, $isWeb);
    exit(1);
}

log_msg(sprintf(
    'Found %d appointment(s) in the %d–%d minute window.',
    count($appointments),
    REMINDER_MINUTES_BEFORE - 1,
    REMINDER_MINUTES_BEFORE + 1
));

if (empty($appointments)) {
    log_msg('Nothing to do. Exiting.');
    outputResult(true, 'No reminders due', $logLines, $isWeb);
    exit(0);
}

// ── PROCESS EACH APPOINTMENT ──────────────────────────────
$totalSent   = 0;
$totalFailed = 0;
$results     = [];

foreach ($appointments as $appt) {
    $apptId       = (int)$appt['id'];
    $patientPhone = formatPhone($appt['phone_number']);
    $doctorPhone  = formatPhone(DOCTOR_PHONE);
    $slot         = $appt['appt_slot'];
    $name         = $appt['patient_name'];
    $dateFormatted = date('d M Y', strtotime($appt['appt_date']));
    $minAway      = (int)$appt['minutes_away'];

    log_msg("─────────────────────────────────────");
    log_msg("Appt #{$apptId} | {$name} | {$slot} | {$minAway} min away");

    // ── BUILD SMS MESSAGES ────────────────────────────────
    $patientMsg = sprintf(
        'Reminder: Your appointment at %s with Dr. Sandeep is at %s today (%s). Please arrive 5 minutes early.',
        CLINIC_NAME, $slot, $dateFormatted
    );
    $doctorMsg = sprintf(
        'Reminder: Appointment with %s at %s today (%s). — %s',
        $name, $slot, $dateFormatted, CLINIC_NAME
    );

    log_msg("Patient SMS → {$patientPhone}: {$patientMsg}");
    log_msg("Doctor  SMS → {$doctorPhone}: {$doctorMsg}");

    if ($dryRun) {
        log_msg('[DRY RUN] SMS not sent.', 'WARN');
        $results[] = ['appt_id' => $apptId, 'dry_run' => true];
        $totalSent++;
        continue;
    }

    // ── SEND PATIENT SMS ──────────────────────────────────
    $patResult = sendTwilioSms($patientPhone, $patientMsg);
    insertSmsLog($pdo, $apptId, $patientPhone, $patientMsg, $patResult);

    if ($patResult['success']) {
        log_msg("✓ Patient SMS sent. SID: {$patResult['sid']}");
    } else {
        log_msg("✗ Patient SMS FAILED: {$patResult['error']}", 'ERROR');
    }

    // ── SEND DOCTOR SMS ───────────────────────────────────
    $docResult = sendTwilioSms($doctorPhone, $doctorMsg);
    insertSmsLog($pdo, $apptId, $doctorPhone, $doctorMsg, $docResult);

    if ($docResult['success']) {
        log_msg("✓ Doctor  SMS sent. SID: {$docResult['sid']}");
    } else {
        log_msg("✗ Doctor  SMS FAILED: {$docResult['error']}", 'ERROR');
    }

    // ── MARK REMINDER SENT ────────────────────────────────
    // Mark as sent if at least one SMS succeeded.
    // If BOTH failed, leave reminder_sent = 0 so next cron run retries.
    if ($patResult['success'] || $docResult['success']) {
        try {
            $pdo->prepare(
                'UPDATE appointments SET reminder_sent = 1, reminder_sent_at = NOW() WHERE id = :id'
            )->execute([':id' => $apptId]);
            log_msg("✓ reminder_sent = 1, reminder_sent_at = NOW() saved to DB.");
        } catch (PDOException $e) {
            log_msg('DB update failed: ' . $e->getMessage(), 'ERROR');
        }
        $totalSent++;
    } else {
        log_msg("Both SMS failed. Will retry on next cron run.", 'WARN');
        $totalFailed++;
    }

    $results[] = [
        'appt_id'        => $apptId,
        'patient_sms'    => $patResult['success'],
        'doctor_sms'     => $docResult['success'],
        'patient_sid'    => $patResult['sid']   ?? null,
        'doctor_sid'     => $docResult['sid']   ?? null,
        'patient_error'  => $patResult['error'] ?? null,
        'doctor_error'   => $docResult['error'] ?? null,
    ];
}

// ── SUMMARY ───────────────────────────────────────────────
log_msg("─────────────────────────────────────");
log_msg("SUMMARY: Processed=" . count($appointments)
      . " | Sent={$totalSent} | Failed={$totalFailed}");

outputResult(
    $totalFailed === 0,
    "Done. Sent: {$totalSent}, Failed: {$totalFailed}",
    $logLines,
    $isWeb,
    ['results' => $results]
);

exit($totalFailed > 0 ? 1 : 0);


// ═══════════════════════════════════════════════════════════
//  FUNCTION: sendTwilioSms
//  Sends one SMS via Twilio REST API using cURL (no SDK).
// ═══════════════════════════════════════════════════════════
function sendTwilioSms(string $to, string $body): array
{
    // Validate credentials are configured
    if (
        TWILIO_ACCOUNT_SID === 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx' ||
        TWILIO_AUTH_TOKEN  === 'your_auth_token_here'
    ) {
        return [
            'success' => false,
            'sid'     => null,
            'error'   => 'Twilio credentials not configured in config.php',
        ];
    }

    $url      = 'https://api.twilio.com/2010-04-01/Accounts/'
              . TWILIO_ACCOUNT_SID . '/Messages.json';
    $postData = http_build_query([
        'From' => TWILIO_FROM_NUMBER,
        'To'   => $to,
        'Body' => $body,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $postData,
        CURLOPT_USERPWD        => TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    // Transport-level failure
    if ($curlErr) {
        error_log("[Mahadev Twilio] cURL error → {$to}: {$curlErr}");
        return ['success' => false, 'sid' => null, 'error' => 'cURL: ' . $curlErr];
    }

    $json = json_decode($response, true) ?? [];

    // Twilio API error (4xx / 5xx)
    if ($httpCode >= 400) {
        $errMsg = $json['message'] ?? "Twilio HTTP {$httpCode}";
        $errCode = $json['code']   ?? 0;
        error_log("[Mahadev Twilio] Error {$httpCode} (code {$errCode}) → {$to}: {$errMsg}");
        return [
            'success'   => false,
            'sid'       => null,
            'error'     => $errMsg,
            'http_code' => $httpCode,
            'twilio_code' => $errCode,
        ];
    }

    // Success
    error_log("[Mahadev Twilio] Sent → {$to} | SID: " . ($json['sid'] ?? '?'));
    return [
        'success' => true,
        'sid'     => $json['sid']    ?? null,
        'status'  => $json['status'] ?? 'queued',
        'error'   => null,
    ];
}

// ═══════════════════════════════════════════════════════════
//  FUNCTION: insertSmsLog
//  Records every SMS attempt in the sms_log table.
// ═══════════════════════════════════════════════════════════
function insertSmsLog(
    PDO    $pdo,
    int    $apptId,
    string $recipient,
    string $message,
    array  $result
): void {
    try {
        $pdo->prepare("
            INSERT INTO sms_log
                (appt_id, recipient, message, twilio_sid, status, error_message)
            VALUES
                (:appt_id, :recipient, :message, :sid, :status, :error)
        ")->execute([
            ':appt_id'   => $apptId,
            ':recipient' => $recipient,
            ':message'   => $message,
            ':sid'       => $result['sid'],
            ':status'    => $result['success'] ? 'sent' : 'failed',
            ':error'     => $result['error'],
        ]);
    } catch (PDOException $e) {
        error_log('[Mahadev SMS Log] DB insert failed: ' . $e->getMessage());
    }
}

// ═══════════════════════════════════════════════════════════
//  FUNCTION: formatPhone
//  Converts 10-digit Indian number to E.164 (+91XXXXXXXXXX)
// ═══════════════════════════════════════════════════════════
function formatPhone(string $phone): string
{
    $digits = preg_replace('/\D/', '', $phone);

    if (strlen($digits) === 10) {
        return COUNTRY_CODE . $digits;          // +91XXXXXXXXXX
    }
    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        return '+' . $digits;                   // already has 91 prefix
    }
    if (str_starts_with($digits, '+')) {
        return $digits;                         // already E.164
    }
    return COUNTRY_CODE . $digits;              // fallback
}

// ═══════════════════════════════════════════════════════════
//  FUNCTION: outputResult
//  Outputs JSON for web requests; plain text for CLI.
// ═══════════════════════════════════════════════════════════
function outputResult(
    bool   $success,
    string $message,
    array  $logLines,
    bool   $isWeb,
    array  $extra = []
): void {
    if ($isWeb) {
        echo json_encode(array_merge([
            'success' => $success,
            'message' => $message,
            'log'     => $logLines,
        ], $extra));
    }
    // CLI output is already printed line-by-line via log_msg()
}
