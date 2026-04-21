<?php
/**
 * ═══════════════════════════════════════════════════════════════
 *  Mahadev Clinic — notify.php
 *  Dual-Channel Notification System: SMS + WhatsApp
 *  Cron-based | Runs every 1 minute | Works without browser
 * ═══════════════════════════════════════════════════════════════
 *
 *  WHAT THIS DOES:
 *  ───────────────
 *  Every minute the cron runs this file. It queries MySQL for
 *  appointments exactly 30 minutes away, then sends:
 *    • SMS        → via Twilio Programmable SMS
 *    • WhatsApp   → via Twilio WhatsApp Business API
 *  to both the patient AND the doctor, based on each patient's
 *  notification preferences (notify_sms / notify_whatsapp).
 *
 *  CRON JOB (add to crontab -e):
 *  ──────────────────────────────
 *  * * * * * /usr/bin/php /var/www/html/mahadev/notify.php >> /var/log/mahadev_notify.log 2>&1
 *
 *  CLI USAGE:
 *  ──────────
 *  php notify.php                  → live run
 *  php notify.php --dry-run        → simulate, no messages sent
 *  php notify.php --status         → list pending reminders
 *  php notify.php --test=9876543210 → send test SMS+WhatsApp to a number
 *
 *  WEB TRIGGER (shared hosting):
 *  ──────────────────────────────
 *  https://yourdomain.com/mahadev/notify.php?token=YOUR_CRON_TOKEN
 *
 * ═══════════════════════════════════════════════════════════════
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

// ── SECURITY ──────────────────────────────────────────────────
$isCli = (PHP_SAPI === 'cli');
$isWeb = !$isCli;

if ($isWeb) {
    header('Content-Type: application/json');
    $token = trim($_GET['token'] ?? '');
    if ($token !== CRON_SECRET_TOKEN) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden. Invalid token.']);
        exit(1);
    }
}

// ── CLI FLAGS ─────────────────────────────────────────────────
$args    = $argv ?? [];
$dryRun  = in_array('--dry-run', $args, true);
$doStatus = in_array('--status', $args, true);
$testNum = '';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--test=')) {
        $testNum = preg_replace('/\D/', '', substr($arg, 7));
    }
}

// ── LOGGING ───────────────────────────────────────────────────
$logLines = [];
function logLine(string $msg, string $level = 'INFO'): void {
    global $logLines;
    $line = sprintf('[%s] [%s] %s', date('Y-m-d H:i:s'), $level, $msg);
    $logLines[] = $line;
    echo $line . PHP_EOL;
}

logLine('══════════════════════════════════════════════');
logLine('Mahadev Clinic — Dual Notification (SMS+WA)');
logLine('Server time : ' . date('Y-m-d H:i:s'));
logLine('Timezone    : ' . date_default_timezone_get());
logLine('Mode        : ' . ($dryRun ? 'DRY RUN' : ($testNum ? "TEST ({$testNum})" : 'LIVE')));
logLine('══════════════════════════════════════════════');

// ── DATABASE CONNECTION ───────────────────────────────────────
try {
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    // Sync MySQL timezone with PHP — critical for correct timing
    $pdo->exec("SET time_zone = '" . MYSQL_TIMEZONE . "'");
    logLine('DB connected. MySQL timezone: ' . MYSQL_TIMEZONE);
} catch (PDOException $e) {
    logLine('FATAL: DB failed — ' . $e->getMessage(), 'ERROR');
    finish(false, 'DB connection failed');
    exit(1);
}

// ── TEST MODE ─────────────────────────────────────────────────
if ($testNum) {
    logLine("TEST MODE: sending to +91{$testNum}");
    $smsMsg = 'Test SMS from ' . CLINIC_NAME . '. Your notification system is working!';
    $waMsg  = "Hello! This is a *WhatsApp test* from *" . CLINIC_NAME . "*.\nYour notification system is working correctly. ✅";

    $smsRes = sendSms(formatPhone($testNum), $smsMsg);
    $waRes  = sendWhatsApp(formatPhone($testNum), $waMsg);

    logLine('SMS result    : ' . ($smsRes['success'] ? '✓ SID=' . $smsRes['sid'] : '✗ ' . $smsRes['error']));
    logLine('WhatsApp result: ' . ($waRes['success']  ? '✓ SID=' . $waRes['sid']  : '✗ ' . $waRes['error']));
    finish(true, 'Test complete');
    exit(0);
}

// ── STATUS MODE ───────────────────────────────────────────────
if ($doStatus) {
    $rows = $pdo->query("
        SELECT id, phone_number, patient_name, appt_date, appt_slot,
               notify_sms, notify_whatsapp,
               TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date,' ',appt_time)) AS min_away
        FROM   appointments
        WHERE  status = 'Pending' AND reminder_sent = 0
          AND  CONCAT(appt_date,' ',appt_time) > NOW()
        ORDER  BY appt_date, appt_time
        LIMIT  50
    ")->fetchAll();

    logLine('Pending reminders: ' . count($rows));
    foreach ($rows as $r) {
        $channels = [];
        if ($r['notify_sms'])       $channels[] = 'SMS';
        if ($r['notify_whatsapp'])  $channels[] = 'WhatsApp';
        logLine(sprintf('  #%d | %-20s | %s | %s | %d min | [%s]',
            $r['id'], $r['patient_name'], $r['phone_number'],
            $r['appt_slot'], $r['min_away'], implode('+', $channels) ?: 'none'
        ));
    }
    finish(true, 'Status OK', ['pending' => $rows]);
    exit(0);
}

// ═══════════════════════════════════════════════════════════════
//  CORE QUERY
//  Find appointments in the 29–31 minute window.
//  Uses TIMESTAMPDIFF inside MySQL so timezone is always correct.
// ═══════════════════════════════════════════════════════════════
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
        notify_sms,
        notify_whatsapp,
        TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date,' ',appt_time)) AS min_away
    FROM appointments
    WHERE
        status        = 'Pending'
        AND reminder_sent = 0
        AND TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date,' ',appt_time))
            BETWEEN :min_before AND :max_before
    ORDER BY appt_date ASC, appt_time ASC
";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':min_before' => REMINDER_MINUTES_BEFORE - 1,   // 29
        ':max_before' => REMINDER_MINUTES_BEFORE + 1,   // 31
    ]);
    $appointments = $stmt->fetchAll();
} catch (PDOException $e) {
    logLine('FATAL: Query failed — ' . $e->getMessage(), 'ERROR');
    finish(false, 'Query failed');
    exit(1);
}

logLine(sprintf('Found %d appointment(s) in %d–%d min window.',
    count($appointments), REMINDER_MINUTES_BEFORE - 1, REMINDER_MINUTES_BEFORE + 1));

if (empty($appointments)) {
    logLine('No reminders due. Exiting.');
    finish(true, 'No reminders due');
    exit(0);
}

// ── PROCESS EACH APPOINTMENT ──────────────────────────────────
$totalSent = 0; $totalFailed = 0; $results = [];

foreach ($appointments as $appt) {
    $apptId    = (int)$appt['id'];
    $patPhone  = formatPhone($appt['phone_number']);
    $docPhone  = formatPhone(DOCTOR_PHONE);
    $slot      = $appt['appt_slot'];
    $name      = $appt['patient_name'];
    $dateFmt   = date('d M Y', strtotime($appt['appt_date']));
    $minAway   = (int)$appt['min_away'];
    $doSms     = (bool)$appt['notify_sms'];
    $doWa      = (bool)$appt['notify_whatsapp'];

    logLine('──────────────────────────────────────────────');
    logLine("Appt #{$apptId} | {$name} | {$slot} | {$minAway} min away");
    logLine("Channels: SMS=" . ($doSms ? 'YES' : 'NO') . " | WhatsApp=" . ($doWa ? 'YES' : 'NO'));

    // ── MESSAGE CONTENT ───────────────────────────────────────

    // Patient SMS (plain text, concise)
    $patSmsMsg = sprintf(
        'Reminder: Your appointment at %s with Dr. Sandeep is at %s today (%s). Please arrive 5 min early.',
        CLINIC_NAME, $slot, $dateFmt
    );

    // Patient WhatsApp (supports basic markdown: *bold*, _italic_)
    $patWaMsg = sprintf(
        "Hello *%s*! 👋\n\n" .
        "This is a reminder from *%s*.\n\n" .
        "📅 *Date:* %s\n" .
        "⏰ *Time:* %s\n" .
        "🩺 *Doctor:* Dr. Sandeep (Physiotherapist)\n\n" .
        "Please arrive *5 minutes early*. See you soon! 🏥",
        $name, CLINIC_NAME, $dateFmt, $slot
    );

    // Doctor SMS
    $docSmsMsg = sprintf(
        'Reminder: Appointment with %s at %s today (%s). — %s',
        $name, $slot, $dateFmt, CLINIC_NAME
    );

    // Doctor WhatsApp
    $docWaMsg = sprintf(
        "📋 *Upcoming Appointment*\n\n" .
        "Patient: *%s*\n" .
        "Time: *%s* (%s)\n\n" .
        "— %s",
        $name, $slot, $dateFmt, CLINIC_NAME
    );

    if ($dryRun) {
        logLine("[DRY RUN] Patient SMS  : {$patSmsMsg}");
        logLine("[DRY RUN] Patient WA   : {$patWaMsg}");
        logLine("[DRY RUN] Doctor  SMS  : {$docSmsMsg}");
        logLine("[DRY RUN] Doctor  WA   : {$docWaMsg}");
        $results[] = ['appt_id' => $apptId, 'dry_run' => true];
        $totalSent++;
        continue;
    }

    // ── SEND NOTIFICATIONS ────────────────────────────────────
    $anySent = false;
    $row = ['appt_id' => $apptId];

    // Patient SMS
    if ($doSms) {
        $r = sendSms($patPhone, $patSmsMsg);
        insertLog($pdo, $apptId, 'sms', $patPhone, $patSmsMsg, $r);
        $row['pat_sms'] = $r['success'];
        if ($r['success']) { logLine("✓ Patient SMS sent. SID: {$r['sid']}"); $anySent = true; }
        else                { logLine("✗ Patient SMS FAILED: {$r['error']}", 'ERROR'); }
    }

    // Patient WhatsApp
    if ($doWa) {
        $r = sendWhatsApp($patPhone, $patWaMsg);
        insertLog($pdo, $apptId, 'whatsapp', $patPhone, $patWaMsg, $r);
        $row['pat_wa'] = $r['success'];
        if ($r['success']) { logLine("✓ Patient WhatsApp sent. SID: {$r['sid']}"); $anySent = true; }
        else                { logLine("✗ Patient WhatsApp FAILED: {$r['error']}", 'ERROR'); }
    }

    // Doctor SMS (always send to doctor regardless of patient preference)
    $r = sendSms($docPhone, $docSmsMsg);
    insertLog($pdo, $apptId, 'sms', $docPhone, $docSmsMsg, $r);
    $row['doc_sms'] = $r['success'];
    if ($r['success']) { logLine("✓ Doctor SMS sent. SID: {$r['sid']}"); $anySent = true; }
    else                { logLine("✗ Doctor SMS FAILED: {$r['error']}", 'ERROR'); }

    // Doctor WhatsApp
    if (WA_NOTIFY_DOCTOR) {
        $r = sendWhatsApp($docPhone, $docWaMsg);
        insertLog($pdo, $apptId, 'whatsapp', $docPhone, $docWaMsg, $r);
        $row['doc_wa'] = $r['success'];
        if ($r['success']) { logLine("✓ Doctor WhatsApp sent. SID: {$r['sid']}"); $anySent = true; }
        else                { logLine("✗ Doctor WhatsApp FAILED: {$r['error']}", 'ERROR'); }
    }

    // ── MARK REMINDER SENT ────────────────────────────────────
    if ($anySent) {
        try {
            $pdo->prepare(
                'UPDATE appointments SET reminder_sent = 1, reminder_sent_at = NOW() WHERE id = :id'
            )->execute([':id' => $apptId]);
            logLine("✓ DB updated: reminder_sent=1");
        } catch (PDOException $e) {
            logLine('DB update failed: ' . $e->getMessage(), 'ERROR');
        }
        $totalSent++;
    } else {
        logLine('All channels failed. Will retry next cron run.', 'WARN');
        $totalFailed++;
    }

    $results[] = $row;
}

logLine('══════════════════════════════════════════════');
logLine("DONE. Processed=" . count($appointments) . " | Sent={$totalSent} | Failed={$totalFailed}");
finish($totalFailed === 0, "Sent:{$totalSent} Failed:{$totalFailed}", ['results' => $results]);
exit($totalFailed > 0 ? 1 : 0);


// ═══════════════════════════════════════════════════════════════
//  sendSms()
//  Sends a plain SMS via Twilio Programmable SMS API.
//  From: TWILIO_FROM_NUMBER (regular phone number)
// ═══════════════════════════════════════════════════════════════
function sendSms(string $to, string $body): array
{
    if (!credentialsConfigured()) {
        return ['success' => false, 'sid' => null,
                'error' => 'Twilio credentials not set in config.php'];
    }

    return twilioRequest(TWILIO_FROM_NUMBER, $to, $body);
}


// ═══════════════════════════════════════════════════════════════
//  sendWhatsApp()
//  Sends a WhatsApp message via Twilio WhatsApp Business API.
//
//  HOW TWILIO WHATSAPP WORKS:
//  ──────────────────────────
//  • "From" must be prefixed with "whatsapp:"
//    e.g.  whatsapp:+14155238886  (Twilio sandbox number)
//    or    whatsapp:+1XXXXXXXXXX  (your approved WA Business number)
//
//  • "To" must also be prefixed with "whatsapp:"
//    e.g.  whatsapp:+919876543210
//
//  • For SANDBOX testing: recipient must first send
//    "join <sandbox-keyword>" to the sandbox number.
//    See: https://console.twilio.com/us1/develop/sms/try-it-out/whatsapp-learn
//
//  • For PRODUCTION: apply for WhatsApp Business API approval
//    at: https://www.twilio.com/whatsapp
// ═══════════════════════════════════════════════════════════════
function sendWhatsApp(string $to, string $body): array
{
    if (!credentialsConfigured()) {
        return ['success' => false, 'sid' => null,
                'error' => 'Twilio credentials not set in config.php'];
    }

    // Prefix both numbers with "whatsapp:"
    $waFrom = 'whatsapp:' . TWILIO_WHATSAPP_FROM;
    $waTo   = 'whatsapp:' . $to;

    return twilioRequest($waFrom, $waTo, $body);
}


// ═══════════════════════════════════════════════════════════════
//  twilioRequest()
//  Core HTTP POST to Twilio Messages API using cURL (no SDK).
//  Works for both SMS and WhatsApp — only From/To format differs.
// ═══════════════════════════════════════════════════════════════
function twilioRequest(string $from, string $to, string $body): array
{
    $url      = 'https://api.twilio.com/2010-04-01/Accounts/'
              . TWILIO_ACCOUNT_SID . '/Messages.json';
    $postData = http_build_query(['From' => $from, 'To' => $to, 'Body' => $body]);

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

    if ($curlErr) {
        error_log("[Mahadev Notify] cURL error → {$to}: {$curlErr}");
        return ['success' => false, 'sid' => null, 'error' => 'cURL: ' . $curlErr];
    }

    $json = json_decode($response, true) ?? [];

    if ($httpCode >= 400) {
        $errMsg  = $json['message']  ?? "HTTP {$httpCode}";
        $errCode = $json['code']     ?? 0;
        error_log("[Mahadev Notify] Twilio {$httpCode} (code:{$errCode}) → {$to}: {$errMsg}");
        return [
            'success'      => false,
            'sid'          => null,
            'error'        => $errMsg,
            'http_code'    => $httpCode,
            'twilio_code'  => $errCode,
        ];
    }

    error_log("[Mahadev Notify] Sent → {$to} | SID: " . ($json['sid'] ?? '?'));
    return [
        'success' => true,
        'sid'     => $json['sid']    ?? null,
        'status'  => $json['status'] ?? 'queued',
        'error'   => null,
    ];
}


// ═══════════════════════════════════════════════════════════════
//  insertLog()
//  Writes every notification attempt to notify_log table.
// ═══════════════════════════════════════════════════════════════
function insertLog(
    PDO    $pdo,
    int    $apptId,
    string $channel,    // 'sms' or 'whatsapp'
    string $recipient,
    string $message,
    array  $result
): void {
    try {
        $pdo->prepare("
            INSERT INTO notify_log
                (appt_id, channel, recipient, message, twilio_sid, status, error_message)
            VALUES
                (:appt_id, :channel, :recipient, :message, :sid, :status, :error)
        ")->execute([
            ':appt_id'   => $apptId,
            ':channel'   => $channel,
            ':recipient' => $recipient,
            ':message'   => $message,
            ':sid'       => $result['sid'],
            ':status'    => $result['success'] ? 'sent' : 'failed',
            ':error'     => $result['error'],
        ]);
    } catch (PDOException $e) {
        error_log('[Mahadev Notify] Log insert failed: ' . $e->getMessage());
    }
}


// ── HELPERS ───────────────────────────────────────────────────

/**
 * Format a 10-digit Indian number to E.164: +91XXXXXXXXXX
 */
function formatPhone(string $phone): string
{
    $d = preg_replace('/\D/', '', $phone);
    if (strlen($d) === 10)                              return COUNTRY_CODE . $d;
    if (strlen($d) === 12 && str_starts_with($d, '91')) return '+' . $d;
    if (str_starts_with($phone, '+'))                   return $phone;
    return COUNTRY_CODE . $d;
}

/**
 * Check that Twilio credentials have been replaced from placeholders.
 */
function credentialsConfigured(): bool
{
    return TWILIO_ACCOUNT_SID !== 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'
        && TWILIO_AUTH_TOKEN  !== 'your_auth_token_here';
}

/**
 * Output final result as JSON (web) or just exit (CLI).
 */
function finish(bool $success, string $message, array $extra = []): void
{
    global $logLines, $isWeb;
    if ($isWeb) {
        echo json_encode(array_merge(
            ['success' => $success, 'message' => $message, 'log' => $logLines],
            $extra
        ));
    }
}
