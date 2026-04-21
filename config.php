<?php
/**
 * Mahadev Clinic — config.php
 * ─────────────────────────────────────────────
 * Central configuration: Twilio SMS + WhatsApp + Database
 *
 * QUICK SETUP:
 *  1. https://www.twilio.com/try-twilio  → get SID, Token, phone number
 *  2. https://console.twilio.com/us1/develop/sms/try-it-out/whatsapp-learn
 *     → join the WhatsApp sandbox (send "join <keyword>" to +14155238886)
 *  3. Replace ALL placeholder values below
 *  4. mysql -u root -p < schema.sql
 *  5. crontab -e  →  * * * * * php /path/to/notify.php >> /var/log/mahadev.log 2>&1
 */

// ── TWILIO CREDENTIALS ────────────────────────────────────────
// From: https://console.twilio.com → Account Info
define('TWILIO_ACCOUNT_SID', 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx');
define('TWILIO_AUTH_TOKEN',  'your_auth_token_here');

// ── TWILIO SMS ────────────────────────────────────────────────
// Your Twilio phone number for sending SMS (E.164 format)
// Get one at: console.twilio.com → Phone Numbers → Buy a Number
define('TWILIO_FROM_NUMBER', '+1XXXXXXXXXX');

// ── TWILIO WHATSAPP ───────────────────────────────────────────
// SANDBOX (for testing — free, no approval needed):
//   Use: +14155238886
//   Recipient must first send "join <keyword>" to this number via WhatsApp
//   Find your keyword at: console.twilio.com → Messaging → Try it out → Send a WhatsApp message
//
// PRODUCTION (for real users — requires WhatsApp Business API approval):
//   Use your approved WhatsApp Business number
//   Apply at: https://www.twilio.com/whatsapp
define('TWILIO_WHATSAPP_FROM', '+14155238886');  // sandbox default; change for production

// Should the doctor also receive WhatsApp notifications?
define('WA_NOTIFY_DOCTOR', true);

// ── CLINIC / DOCTOR SETTINGS ──────────────────────────────────
define('DOCTOR_PHONE',  '9999999999');   // Doctor's 10-digit Indian mobile (no +91)
define('CLINIC_NAME',   'Mahadev Clinic');
define('COUNTRY_CODE',  '+91');          // India dial code

// ── MYSQL DATABASE ────────────────────────────────────────────
define('DB_HOST',    'localhost');
define('DB_NAME',    'mahadev_clinic');
define('DB_USER',    'root');
define('DB_PASS',    '');
define('DB_CHARSET', 'utf8mb4');

// ── TIMEZONE ─────────────────────────────────────────────────
// CRITICAL: PHP and MySQL must use the same timezone.
// India Standard Time = Asia/Kolkata = UTC+05:30
// Check MySQL: SELECT @@global.time_zone, NOW();
define('APP_TIMEZONE',   'Asia/Kolkata');
define('MYSQL_TIMEZONE', '+05:30');
date_default_timezone_set(APP_TIMEZONE);

// ── REMINDER WINDOW ───────────────────────────────────────────
// Minutes before appointment to send reminder (default: 30)
define('REMINDER_MINUTES_BEFORE', 30);

// ── CRON SECURITY TOKEN ───────────────────────────────────────
// Used to trigger notify.php via URL on shared hosting (no crontab).
// URL: https://yourdomain.com/mahadev/notify.php?token=YOUR_TOKEN
// Change this to a long random string before deploying.
define('CRON_SECRET_TOKEN', 'mahadev_notify_cron_secret_2025');

// ── ENVIRONMENT ───────────────────────────────────────────────
define('PRODUCTION', false);  // set true on live server
if (!PRODUCTION) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
}

// ── CORS (HTTP requests only, not CLI) ────────────────────────
if (PHP_SAPI !== 'cli') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}
