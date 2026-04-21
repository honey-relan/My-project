<?php
/**
 * Mahadev Clinic — api_appointments.php
 * ─────────────────────────────────────────────
 * REST API endpoint called by the frontend JS.
 *
 * POST /api_appointments.php
 *   action: "book"       → save appointment + send confirmation SMS
 *   action: "cancel"     → cancel appointment
 *   action: "reschedule" → update date/slot + reset reminder + send new SMS
 *   action: "complete"   → mark as completed
 *
 * GET  /api_appointments.php?action=list&phone=XXXXXXXXXX
 *   → returns all appointments for that phone number
 *
 * GET  /api_appointments.php?action=all
 *   → returns all appointments (doctor view)
 */

require_once __DIR__ . '/config.php';
// sendTwilioSms() and sendWhatsAppMsg() are defined below — no extra file needed

header('Content-Type: application/json');

// ── DB CONNECTION ─────────────────────────────
function getDb(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

// ── SLOT → 24H TIME ───────────────────────────
function slotTo24h(string $slot): string {
    // "06:00 PM" → "18:00:00"
    return date('H:i:s', strtotime($slot));
}

// ── ROUTE ─────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$action = '';

if ($method === 'GET') {
    $action = $_GET['action'] ?? '';
} elseif ($method === 'POST') {
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';
}

try {
    switch ($action) {

        // ── BOOK ──────────────────────────────
        case 'book':
            $required = ['phone', 'name', 'age', 'gender', 'date', 'slot'];
            foreach ($required as $f) {
                if (empty($body[$f])) {
                    respond(false, "Missing field: {$f}");
                }
            }

            $phone  = preg_replace('/\D/', '', $body['phone']);
            $date   = $body['date'];
            $slot   = $body['slot'];
            $time24 = slotTo24h($slot);
            $notifySms = isset($body['notify_sms'])      ? (int)(bool)$body['notify_sms']      : 1;
            $notifyWa  = isset($body['notify_whatsapp']) ? (int)(bool)$body['notify_whatsapp'] : 1;

            // Check Sunday
            if (date('N', strtotime($date)) == 7) {
                respond(false, 'Clinic is closed on Sundays.');
            }

            // Check double booking
            $pdo  = getDb();
            $chk  = $pdo->prepare(
                "SELECT id FROM appointments
                 WHERE appt_date = :date AND appt_slot = :slot AND status != 'Cancelled'"
            );
            $chk->execute([':date' => $date, ':slot' => $slot]);
            if ($chk->fetch()) {
                respond(false, 'This slot is already booked. Please choose another.');
            }

            // Insert
            $ins = $pdo->prepare(
                "INSERT INTO appointments
                   (phone_number, patient_name, age, gender, appt_date, appt_time, appt_slot,
                    notes, doctor, notify_sms, notify_whatsapp)
                 VALUES
                   (:phone, :name, :age, :gender, :date, :time, :slot,
                    :notes, :doctor, :nsms, :nwa)"
            );
            $ins->execute([
                ':phone'  => $phone,
                ':name'   => $body['name'],
                ':age'    => (int)$body['age'],
                ':gender' => $body['gender'],
                ':date'   => $date,
                ':time'   => $time24,
                ':slot'   => $slot,
                ':notes'  => $body['notes'] ?? '',
                ':doctor' => DOCTOR_NAME,
                ':nsms'   => $notifySms,
                ':nwa'    => $notifyWa,
            ]);
            $apptId = (int)$pdo->lastInsertId();

            // Send confirmation SMS immediately
            $patSmsMsg = "Confirmed: Your appointment at " . CLINIC_NAME . " with Dr. Sandeep is on "
                    . date('d M Y', strtotime($date)) . " at {$slot}. You will receive SMS & WhatsApp reminders 30 min before.";
            $patWaMsg  = "Hello *{$body['name']}*! 👋\n\n"
                    . "Your appointment at *" . CLINIC_NAME . "* is confirmed.\n\n"
                    . "📅 *Date:* " . date('d M Y', strtotime($date)) . "\n"
                    . "⏰ *Time:* {$slot}\n"
                    . "🩺 *Doctor:* Dr. Sandeep (Physiotherapist)\n\n"
                    . "You will receive a reminder 30 minutes before. See you! 🏥";
            $docMsg    = "New booking: {$body['name']} on " . date('d M Y', strtotime($date)) . " at {$slot}. — " . CLINIC_NAME;

            $patSmsRes = $notifySms ? sendTwilioSms(COUNTRY_CODE . $phone, $patSmsMsg) : ['success'=>false,'sid'=>null,'error'=>'SMS disabled by patient'];
            $patWaRes  = $notifyWa  ? sendWhatsAppMsg(COUNTRY_CODE . $phone, $patWaMsg) : ['success'=>false,'sid'=>null,'error'=>'WhatsApp disabled by patient'];
            $docSmsRes = sendTwilioSms(COUNTRY_CODE . DOCTOR_PHONE, $docMsg);

            logNotify($pdo, $apptId, 'sms',       COUNTRY_CODE . $phone,        $patSmsMsg, $patSmsRes);
            logNotify($pdo, $apptId, 'whatsapp',  COUNTRY_CODE . $phone,        $patWaMsg,  $patWaRes);
            logNotify($pdo, $apptId, 'sms',       COUNTRY_CODE . DOCTOR_PHONE,  $docMsg,    $docSmsRes);

            respond(true, 'Appointment booked! Confirmation SMS & WhatsApp sent.', [
                'appt_id'       => $apptId,
                'sms_sent'      => $patSmsRes['success'],
                'whatsapp_sent' => $patWaRes['success'],
                'sms_sid'       => $patSmsRes['sid'] ?? null,
                'wa_sid'        => $patWaRes['sid']  ?? null,
            ]);
            break;

        // ── CANCEL ────────────────────────────
        case 'cancel':
            $apptId = (int)($body['appt_id'] ?? 0);
            if (!$apptId) respond(false, 'Missing appt_id');

            $pdo = getDb();
            $upd = $pdo->prepare("UPDATE appointments SET status = 'Cancelled' WHERE id = :id");
            $upd->execute([':id' => $apptId]);

            respond(true, 'Appointment cancelled.');
            break;

        // ── RESCHEDULE ────────────────────────
        case 'reschedule':
            $apptId = (int)($body['appt_id'] ?? 0);
            $date   = $body['date'] ?? '';
            $slot   = $body['slot'] ?? '';
            if (!$apptId || !$date || !$slot) respond(false, 'Missing appt_id, date, or slot');

            if (date('N', strtotime($date)) == 7) respond(false, 'Clinic is closed on Sundays.');

            $pdo  = getDb();
            $chk  = $pdo->prepare(
                "SELECT id FROM appointments
                 WHERE appt_date = :date AND appt_slot = :slot AND status != 'Cancelled' AND id != :id"
            );
            $chk->execute([':date' => $date, ':slot' => $slot, ':id' => $apptId]);
            if ($chk->fetch()) respond(false, 'That slot is already booked.');

            $upd = $pdo->prepare(
                "UPDATE appointments
                 SET appt_date = :date, appt_time = :time, appt_slot = :slot, reminder_sent = 0
                 WHERE id = :id"
            );
            $upd->execute([':date' => $date, ':time' => slotTo24h($slot), ':slot' => $slot, ':id' => $apptId]);

            // Fetch patient info for SMS
            $row = $pdo->prepare('SELECT phone_number, patient_name FROM appointments WHERE id = :id');
            $row->execute([':id' => $apptId]);
            $appt = $row->fetch();

            if ($appt) {
                $msg = "Rescheduled: Your appointment at " . CLINIC_NAME . " is now on "
                     . date('d M Y', strtotime($date)) . " at {$slot}.";
                $res = sendTwilioSms(COUNTRY_CODE . $appt['phone_number'], $msg);
                logSmsRecord($pdo, $apptId, COUNTRY_CODE . $appt['phone_number'], $msg, $res);
            }

            respond(true, 'Appointment rescheduled.');
            break;

        // ── COMPLETE ──────────────────────────
        case 'complete':
            $apptId = (int)($body['appt_id'] ?? 0);
            if (!$apptId) respond(false, 'Missing appt_id');
            $pdo = getDb();
            $pdo->prepare("UPDATE appointments SET status = 'Completed' WHERE id = :id")
                ->execute([':id' => $apptId]);
            respond(true, 'Appointment marked as completed.');
            break;

        // ── LIST (patient view) ───────────────
        case 'list':
            $phone = preg_replace('/\D/', '', $_GET['phone'] ?? '');
            if (!$phone) respond(false, 'Missing phone');
            $pdo  = getDb();
            $stmt = $pdo->prepare(
                'SELECT * FROM appointments WHERE phone_number = :phone ORDER BY appt_date DESC, appt_time DESC'
            );
            $stmt->execute([':phone' => $phone]);
            respond(true, 'OK', ['appointments' => $stmt->fetchAll()]);
            break;

        // ── ALL (doctor view) ─────────────────
        case 'all':
            $pdo  = getDb();
            $stmt = $pdo->query('SELECT * FROM appointments ORDER BY appt_date DESC, appt_time ASC');
            respond(true, 'OK', ['appointments' => $stmt->fetchAll()]);
            break;

        // ── SEND TEST SMS ─────────────────────
        case 'test_sms':
            $phone = preg_replace('/\D/', '', $body['phone'] ?? '');
            if (!$phone) respond(false, 'Missing phone');
            $msg = "Test SMS from " . CLINIC_NAME . ". Your SMS reminders are working correctly!";
            $res = sendTwilioSms(COUNTRY_CODE . $phone, $msg);
            respond($res['success'], $res['success'] ? 'Test SMS sent!' : $res['error'], $res);
            break;

        // ── DIRECT SMS (called by JS reminder) ──
        case 'send_sms_direct':
            $phone   = preg_replace('/\D/', '', $body['to'] ?? '');
            $message = trim($body['message'] ?? '');
            $apptId  = (int)($body['appt_id'] ?? 0);
            if (!$phone || !$message) respond(false, 'Missing to or message');
            $res = sendTwilioSms(COUNTRY_CODE . $phone, $message);
            if ($apptId) {
                $pdo = getDb();
                logSmsRecord($pdo, $apptId, COUNTRY_CODE . $phone, $message, $res);
            }
            respond($res['success'], $res['success'] ? 'SMS sent successfully!' : ($res['error'] ?? 'Failed'), $res);
            break;

        default:
            http_response_code(400);
            respond(false, 'Unknown action: ' . $action);
    }
} catch (PDOException $e) {
    error_log('[Mahadev API] DB error: ' . $e->getMessage());
    respond(false, 'Database error. Please try again.');
} catch (Exception $e) {
    error_log('[Mahadev API] Error: ' . $e->getMessage());
    respond(false, 'Server error: ' . $e->getMessage());
}


// ── HELPERS ───────────────────────────────────
function respond(bool $success, string $message, array $data = []): void {
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $data));
    exit;
}

function logSmsRecord(PDO $pdo, int $apptId, string $recipient,
                      string $message, array $result): void {
    try {
        $pdo->prepare(
            'INSERT INTO sms_log (appt_id, recipient, message, twilio_sid, status, error_message)
             VALUES (:appt_id, :recipient, :message, :sid, :status, :error)'
        )->execute([
            ':appt_id'   => $apptId,
            ':recipient' => $recipient,
            ':message'   => $message,
            ':sid'       => $result['sid'] ?? null,
            ':status'    => $result['success'] ? 'sent' : 'failed',
            ':error'     => $result['error'] ?? null,
        ]);
    } catch (Exception $e) {
        error_log('[Mahadev API] SMS log error: ' . $e->getMessage());
    }
}

// ── TWILIO HELPERS ────────────────────────────────────────────

function sendTwilioSms(string $to, string $body): array {
    return twilioPost(TWILIO_FROM_NUMBER, $to, $body);
}

function sendWhatsAppMsg(string $to, string $body): array {
    return twilioPost('whatsapp:' . TWILIO_WHATSAPP_FROM, 'whatsapp:' . $to, $body);
}

function twilioPost(string $from, string $to, string $body): array {
    if (TWILIO_ACCOUNT_SID === 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx') {
        return ['success' => false, 'sid' => null, 'error' => 'Twilio not configured'];
    }
    $url  = 'https://api.twilio.com/2010-04-01/Accounts/' . TWILIO_ACCOUNT_SID . '/Messages.json';
    $data = http_build_query(['From' => $from, 'To' => $to, 'Body' => $body]);
    $ch   = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS     => $data,
        CURLOPT_USERPWD        => TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) return ['success' => false, 'sid' => null, 'error' => $err];
    $json = json_decode($resp, true) ?? [];
    if ($code >= 400) return ['success' => false, 'sid' => null, 'error' => $json['message'] ?? "HTTP {$code}"];
    return ['success' => true, 'sid' => $json['sid'] ?? null, 'error' => null];
}

function logNotify(PDO $pdo, int $apptId, string $channel,
                   string $recipient, string $message, array $result): void {
    try {
        $pdo->prepare(
            'INSERT INTO notify_log (appt_id, channel, recipient, message, twilio_sid, status, error_message)
             VALUES (:appt_id, :channel, :recipient, :message, :sid, :status, :error)'
        )->execute([
            ':appt_id'   => $apptId,
            ':channel'   => $channel,
            ':recipient' => $recipient,
            ':message'   => $message,
            ':sid'       => $result['sid'] ?? null,
            ':status'    => $result['success'] ? 'sent' : 'failed',
            ':error'     => $result['error'] ?? null,
        ]);
    } catch (Exception $e) {
        error_log('[Mahadev API] notify_log error: ' . $e->getMessage());
    }
}
