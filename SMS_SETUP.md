# Mahadev Clinic — SMS Reminder Setup Guide

## Architecture Overview

```
Browser (JS)
  │
  ├─ On booking     → POST api_appointments.php?action=book
  │                   → sends confirmation SMS immediately via Twilio
  │
  ├─ setTimeout()   → fires 30 min before appointment
  │                   → POST api_appointments.php (send_sms_direct)
  │                   → Twilio sends real SMS to patient + doctor
  │                   → fallback: in-app popup if Twilio fails
  │
  └─ (Optional) Cron Job (server-side, more reliable)
       * * * * * php cron_reminder.php
       → queries DB for appointments due in 30 min
       → sends SMS via Twilio
       → marks reminder_sent = 1 (no duplicates)
```

---

## Step 1 — Get Twilio Credentials

1. Go to [https://www.twilio.com/try-twilio](https://www.twilio.com/try-twilio)
2. Create a free account (includes trial credits)
3. From the Console Dashboard, copy:
   - **Account SID** (starts with `AC`)
   - **Auth Token**
4. Buy or use a trial phone number (e.g. `+1 415 555 0000`)

---

## Step 2 — Configure `config.php`

Open `config.php` and replace the placeholder values:

```php
define('TWILIO_ACCOUNT_SID', 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx');
define('TWILIO_AUTH_TOKEN',  'your_actual_auth_token');
define('TWILIO_FROM_NUMBER', '+14155550000');  // your Twilio number
define('DOCTOR_PHONE',       '9999999999');    // doctor's Indian mobile
```

---

## Step 3 — Set Up MySQL Database

```bash
mysql -u root -p < schema.sql
```

This creates:
- `appointments` table
- `adr_records` table
- `ratings` table
- `sms_log` table (tracks every SMS sent)

---

## Step 4 — Deploy to PHP Server

Upload all files to your server (Apache/Nginx with PHP 7.4+):

```
mahadev/
├── index.html
├── app.js
├── style.css
├── config.php          ← credentials here
├── send_sms.php        ← Twilio SMS sender
├── api_appointments.php ← REST API
├── cron_reminder.php   ← cron scheduler
└── schema.sql
```

Make sure PHP has `curl` extension enabled:
```bash
php -m | grep curl
```

---

## Step 5 — Set Up Cron Job (Recommended)

Add to crontab (`crontab -e`):

```cron
# Run every minute — checks for appointments due in 30 min
* * * * * php /var/www/html/mahadev/cron_reminder.php >> /var/log/mahadev_cron.log 2>&1
```

### Test the cron manually:
```bash
php cron_reminder.php
php cron_reminder.php --dry-run   # shows what would be sent without sending
```

---

## Step 6 — Web-Based Cron (Shared Hosting)

If you can't use crontab, trigger via URL with a daily token:

```
https://yourdomain.com/mahadev/cron_reminder.php?token=mahadev_cron_20250418
```

Token format: `mahadev_cron_YYYYMMDD` (changes daily for security).

---

## Step 7 — Test SMS

From the browser console (after login):

```javascript
// Test sending a real SMS to any number
callSmsApi('9876543210', 'Test from Mahadev Clinic!').then(console.log);
```

Or via curl:
```bash
curl -X POST http://localhost/mahadev/api_appointments.php \
  -H "Content-Type: application/json" \
  -d '{"action":"test_sms","phone":"9876543210"}'
```

---

## SMS Flow Summary

| Event              | SMS to Patient                          | SMS to Doctor                        |
|--------------------|-----------------------------------------|--------------------------------------|
| Appointment booked | Confirmation with date + slot           | New booking notification             |
| 30 min before      | "Your appointment is at [time] today"   | "Appointment with [name] at [time]"  |
| Rescheduled        | New date/time confirmation              | —                                    |

---

## Twilio Trial Limitations

- Trial accounts can only send to **verified numbers**
- Verify numbers at: Console → Phone Numbers → Verified Caller IDs
- Upgrade to paid account to send to any number

---

## Troubleshooting

| Issue | Fix |
|-------|-----|
| `curl` error | Enable PHP curl extension |
| `HTTP 401` | Wrong Account SID or Auth Token |
| `HTTP 400` | Invalid phone format or unverified number (trial) |
| No SMS received | Check `sms_log` table for error_message |
| Cron not running | Check `/var/log/mahadev_cron.log` |
