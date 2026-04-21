# Mahadev Clinic — Cron SMS Reminder Setup

## How It Works

```
Every 1 minute
     │
     ▼
check_reminders.php runs
     │
     ▼
MySQL query:
  TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date,' ',appt_time))
  BETWEEN 29 AND 31
  AND status = 'Pending'
  AND reminder_sent = 0
     │
     ├── Match found?
     │       │
     │       ▼
     │   Send SMS to Patient via Twilio
     │   Send SMS to Doctor  via Twilio
     │   UPDATE appointments SET reminder_sent=1, reminder_sent_at=NOW()
     │   INSERT into sms_log
     │
     └── No match → exit silently
```

**Key design decisions:**
- Uses `TIMESTAMPDIFF()` inside MySQL — timezone is always consistent
- 2-minute window (29–31 min) absorbs cron timing drift
- `reminder_sent = 1` flag prevents duplicate SMS on every run
- Works even if browser is closed / user is offline
- Logs every attempt to `sms_log` table for auditing

---

## Step 1 — Configure Credentials

Edit `config.php`:

```php
define('TWILIO_ACCOUNT_SID', 'ACxxxx...');      // from console.twilio.com
define('TWILIO_AUTH_TOKEN',  'your_token');
define('TWILIO_FROM_NUMBER', '+14155550000');    // your Twilio number
define('DOCTOR_PHONE',       '9876543210');      // doctor's 10-digit mobile
define('APP_TIMEZONE',       'Asia/Kolkata');    // your timezone
define('MYSQL_TIMEZONE',     '+05:30');          // MySQL offset for same timezone
define('CRON_SECRET_TOKEN',  'change_this_now'); // for web-based cron trigger
```

---

## Step 2 — Set Up Database

```bash
mysql -u root -p < schema.sql
```

Verify:
```sql
USE mahadev_clinic;
SHOW TABLES;
-- Should show: appointments, adr_records, ratings, sms_log
-- Plus views:  v_upcoming_appointments, v_reminders_due
```

---

## Step 3 — Verify Timezone Alignment

**This is the most common cause of wrong timing.**

```bash
# Check PHP timezone
php -r "echo date_default_timezone_get() . PHP_EOL;"

# Check MySQL timezone
mysql -u root -p -e "SELECT @@global.time_zone, @@session.time_zone, NOW();"
```

Both must show the same timezone. If MySQL shows `SYSTEM` or `UTC`:

```sql
-- Option A: set in MySQL config (/etc/mysql/my.cnf)
[mysqld]
default-time-zone = '+05:30'

-- Option B: set per-session (check_reminders.php does this automatically)
SET time_zone = '+05:30';
```

---

## Step 4 — Install Cron Job

```bash
# Open crontab editor
crontab -e

# Add this line (adjust path to your actual file location):
* * * * * /usr/bin/php /var/www/html/mahadev/check_reminders.php >> /var/log/mahadev_reminders.log 2>&1
```

Find your PHP path:
```bash
which php
# e.g. /usr/bin/php  or  /usr/local/bin/php
```

Verify cron is running:
```bash
tail -f /var/log/mahadev_reminders.log
```

---

## Step 5 — Test Everything

### Test 1: Dry run (no SMS sent)
```bash
php check_reminders.php --dry-run
```

### Test 2: Check pending reminders
```bash
php check_reminders.php --status
```

### Test 3: Live run
```bash
php check_reminders.php
```

### Test 4: Send a test SMS directly
```bash
curl -X POST http://localhost/mahadev/api_appointments.php \
  -H "Content-Type: application/json" \
  -d '{"action":"test_sms","phone":"9876543210"}'
```

### Test 5: Insert a test appointment 31 minutes from now
```sql
INSERT INTO appointments
  (phone_number, patient_name, age, gender, appt_date, appt_time, appt_slot, status)
VALUES
  ('9876543210', 'Test Patient', 25, 'Male',
   CURDATE(),
   ADDTIME(CURTIME(), '00:31:00'),
   'Test Slot',
   'Pending');

-- Then run:
php check_reminders.php --status
-- Should show this appointment as ~31 min away

-- Wait 1 minute, then:
php check_reminders.php
-- Should send SMS and mark reminder_sent = 1
```

### Test 6: Verify SMS log
```sql
SELECT * FROM sms_log ORDER BY sent_at DESC LIMIT 10;
```

---

## Shared Hosting (No Crontab Access)

Use a URL-based cron trigger. Set up a free external cron service
(e.g. cron-job.org, EasyCron) to call this URL every minute:

```
https://yourdomain.com/mahadev/check_reminders.php?token=mahadev_sms_cron_secret_2025
```

The token must match `CRON_SECRET_TOKEN` in `config.php`.

---

## Twilio Trial Account Limits

| Limitation | Solution |
|------------|----------|
| Can only send to verified numbers | Add numbers at console.twilio.com → Verified Caller IDs |
| Messages prefixed with "Sent from your Twilio trial account" | Upgrade to paid account |
| Limited credits | Purchase credits at twilio.com |

---

## Troubleshooting

| Symptom | Cause | Fix |
|---------|-------|-----|
| No SMS at all | Cron not running | Check `crontab -l`, check log file |
| SMS sent at wrong time | Timezone mismatch | Align `APP_TIMEZONE` + `MYSQL_TIMEZONE` |
| Duplicate SMS | `reminder_sent` not updating | Check DB write permissions |
| `cURL error` | No internet / SSL issue | Check server firewall, verify curl extension |
| `HTTP 401` from Twilio | Wrong credentials | Double-check SID and Auth Token |
| `HTTP 400` from Twilio | Unverified number (trial) | Verify number in Twilio console |
| `HTTP 21211` from Twilio | Invalid phone format | Ensure E.164 format: +91XXXXXXXXXX |

---

## File Reference

| File | Purpose |
|------|---------|
| `check_reminders.php` | **Main cron script** — runs every minute |
| `config.php` | All credentials and settings |
| `schema.sql` | Database tables + views |
| `send_sms.php` | HTTP endpoint for on-demand SMS |
| `api_appointments.php` | REST API (book, cancel, reschedule) |
