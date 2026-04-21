<?php
/**
 * Mahadev Clinic — send_sms.php
 * ─────────────────────────────────────────────
 * Sends a single SMS via Twilio REST API.
 * Called by:
 *   - cron_reminder.php  (automated scheduler)
 *   - api_appointments.php (on booking confirmation)
 *   - Frontend JS fetch() for immediate test sends
 *
 * POST body (JSON):
 *   { "to": "9876543210", "message": "Your reminder..." }
 *
 * Response (JSON):
 *   { "success": true,  "sid": "SMxxx", "to": "+91..." }
 *   { "success": false, "error": "reason" }
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

// ── VALIDATE REQUEST ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);

if (empty($body['to']) || empty($body['message'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing required fields: to, message']);
    exit;
}

$rawPhone = preg_replace('/\D/', '', $body['to']); // strip non-digits
$message  = trim($body['message']);

// ── FORMAT PHONE NUMBER ───────────────────────
// Accept 10-digit Indian numbers and prepend +91
if (strlen($rawPhone) === 10) {
    $toNumber = COUNTRY_CODE . $rawPhone;
} elseif (strlen($rawPhone) === 12 && substr($rawPhone, 0, 2) === '91') {
    $toNumber = '+' . $rawPhone;
} elseif (strlen($rawPhone) > 10) {
    $toNumber = '+' . $rawPhone;
} else {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid phone number format.']);
    exit;
}

// ── SEND VIA TWILIO REST API ──────────────────
$result = sendTwilioSms($toNumber, $message);

// ── LOG TO DATABASE (optional, non-fatal) ─────
if (!empty($body['appt_id'])) {
    logSmsToDb(
        (int)$body['appt_id'],
        $toNumber,
        $message,
        $result['sid']   ?? null,
        $result['success'] ? 'sent' : 'failed',
        $result['error'] ?? null
    );
}

echo json_encode($result);
exit;


// ═══════════════════════════════════════════════
// FUNCTION: sendTwilioSms
// ═══════════════════════════════════════════════
/**
 * Makes a direct HTTP POST to the Twilio Messages API
 * using PHP's built-in cURL — no SDK required.
 *
 * @param  string $to      Recipient in E.164 format (+91XXXXXXXXXX)
 * @param  string $message SMS body text
 * @return array           ['success'=>bool, 'sid'=>string|null, 'error'=>string|null]
 */
function sendTwilioSms(string $to, string $message): array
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

    // cURL transport error
    if ($curlErr) {
        error_log("[Mahadev SMS] cURL error for {$to}: {$curlErr}");
        return ['success' => false, 'error' => 'Network error: ' . $curlErr];
    }

    $json = json_decode($response, true);

    // Twilio returned an error status
    if ($httpCode >= 400) {
        $errMsg = $json['message'] ?? 'Twilio API error (HTTP ' . $httpCode . ')';
        error_log("[Mahadev SMS] Twilio error for {$to}: {$errMsg}");
        return ['success' => false, 'error' => $errMsg, 'http_code' => $httpCode];
    }

    // Success
    error_log("[Mahadev SMS] Sent to {$to} | SID: " . ($json['sid'] ?? 'unknown'));
    return [
        'success' => true,
        'sid'     => $json['sid'] ?? null,
        'to'      => $to,
        'status'  => $json['status'] ?? 'queued',
    ];
}


// ═══════════════════════════════════════════════
// FUNCTION: logSmsToDb
// ═══════════════════════════════════════════════
/**
 * Writes SMS send result to the sms_log table.
 * Silently fails if DB is unavailable.
 */
function logSmsToDb(int $apptId, string $recipient, string $message,
                    ?string $sid, string $status, ?string $error): void
{
    try {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $stmt = $pdo->prepare(
            'INSERT INTO sms_log (appt_id, recipient, message, twilio_sid, status, error_message)
             VALUES (:appt_id, :recipient, :message, :sid, :status, :error)'
        );
        $stmt->execute([
            ':appt_id'   => $apptId,
            ':recipient' => $recipient,
            ':message'   => $message,
            ':sid'       => $sid,
            ':status'    => $status,
            ':error'     => $error,
        ]);
    } catch (Exception $e) {
        error_log('[Mahadev SMS] DB log failed: ' . $e->getMessage());
    }
}
