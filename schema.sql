-- ═══════════════════════════════════════════════════════════
-- Mahadev Clinic — schema.sql
-- Run once:  mysql -u root -p < schema.sql
-- ═══════════════════════════════════════════════════════════

CREATE DATABASE IF NOT EXISTS mahadev_clinic
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE mahadev_clinic;

-- ── APPOINTMENTS ─────────────────────────────────────────────
-- notify_sms       : 1 = patient wants SMS reminders
-- notify_whatsapp  : 1 = patient wants WhatsApp reminders
-- reminder_sent    : 0 = not sent, 1 = sent (prevents duplicates)
-- reminder_sent_at : exact timestamp when reminder was dispatched
CREATE TABLE IF NOT EXISTS appointments (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phone_number     VARCHAR(15)  NOT NULL,
  patient_name     VARCHAR(120) NOT NULL,
  age              TINYINT UNSIGNED NOT NULL,
  gender           ENUM('Male','Female','Other') NOT NULL,
  appt_date        DATE         NOT NULL,
  appt_time        TIME         NOT NULL,          -- 24h: 18:00:00
  appt_slot        VARCHAR(20)  NOT NULL,          -- display: "06:00 PM"
  notes            TEXT         DEFAULT NULL,
  doctor           VARCHAR(120) NOT NULL DEFAULT 'Dr. Sandeep (Physiotherapist)',
  status           ENUM('Pending','Completed','Cancelled') NOT NULL DEFAULT 'Pending',
  notify_sms       TINYINT(1)   NOT NULL DEFAULT 1,
  notify_whatsapp  TINYINT(1)   NOT NULL DEFAULT 1,
  reminder_sent    TINYINT(1)   NOT NULL DEFAULT 0,
  reminder_sent_at TIMESTAMP    NULL DEFAULT NULL,
  created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  INDEX idx_phone    (phone_number),
  INDEX idx_date     (appt_date),
  INDEX idx_status   (status),
  INDEX idx_reminder (reminder_sent, status, appt_date, appt_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── ADR RECORDS ──────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS adr_records (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phone_number  VARCHAR(15)  NOT NULL,
  medicine_name VARCHAR(120) NOT NULL,
  reaction_type ENUM('Mild','Moderate','Severe') NOT NULL,
  symptoms      TEXT         NOT NULL,
  reaction_date DATE         NOT NULL,
  notes         TEXT         DEFAULT NULL,
  appt_id       INT UNSIGNED DEFAULT NULL,
  created_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  INDEX idx_phone    (phone_number),
  INDEX idx_severity (reaction_type),
  FOREIGN KEY (appt_id) REFERENCES appointments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── RATINGS ──────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS ratings (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phone_number VARCHAR(15)  NOT NULL,
  appt_id      INT UNSIGNED DEFAULT NULL,
  rating       TINYINT UNSIGNED NOT NULL,
  feedback     TEXT         DEFAULT NULL,
  rated_at     DATE         NOT NULL,
  created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT chk_rating CHECK (rating BETWEEN 1 AND 5),
  INDEX idx_phone (phone_number),
  FOREIGN KEY (appt_id) REFERENCES appointments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── NOTIFY LOG ───────────────────────────────────────────────
-- Replaces the old sms_log — now tracks both SMS and WhatsApp
-- channel: 'sms' or 'whatsapp'
CREATE TABLE IF NOT EXISTS notify_log (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  appt_id       INT UNSIGNED NOT NULL,
  channel       ENUM('sms','whatsapp') NOT NULL,
  recipient     VARCHAR(30)  NOT NULL,
  message       TEXT         NOT NULL,
  twilio_sid    VARCHAR(60)  DEFAULT NULL,
  status        ENUM('sent','failed','pending') NOT NULL DEFAULT 'pending',
  error_message TEXT         DEFAULT NULL,
  sent_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,

  INDEX idx_appt      (appt_id),
  INDEX idx_channel   (channel),
  INDEX idx_status    (status),
  FOREIGN KEY (appt_id) REFERENCES appointments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Keep old sms_log for backward compatibility (optional)
CREATE TABLE IF NOT EXISTS sms_log (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  appt_id       INT UNSIGNED NOT NULL,
  recipient     VARCHAR(20)  NOT NULL,
  message       TEXT         NOT NULL,
  twilio_sid    VARCHAR(60)  DEFAULT NULL,
  status        ENUM('sent','failed','pending') NOT NULL DEFAULT 'pending',
  error_message TEXT         DEFAULT NULL,
  sent_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_appt (appt_id),
  FOREIGN KEY (appt_id) REFERENCES appointments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── VIEWS ────────────────────────────────────────────────────

-- Upcoming appointments with time remaining
CREATE OR REPLACE VIEW v_upcoming_appointments AS
SELECT
    a.id, a.phone_number, a.patient_name,
    a.appt_date, a.appt_slot, a.status,
    a.notify_sms, a.notify_whatsapp, a.reminder_sent,
    TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(a.appt_date,' ',a.appt_time)) AS minutes_away
FROM appointments a
WHERE a.status = 'Pending'
  AND CONCAT(a.appt_date,' ',a.appt_time) > NOW()
ORDER BY a.appt_date ASC, a.appt_time ASC;

-- Appointments due for reminder right now (29–31 min window)
CREATE OR REPLACE VIEW v_reminders_due AS
SELECT
    id, phone_number, patient_name,
    appt_date, appt_slot, notify_sms, notify_whatsapp,
    TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date,' ',appt_time)) AS minutes_away
FROM appointments
WHERE status        = 'Pending'
  AND reminder_sent = 0
  AND TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(appt_date,' ',appt_time)) BETWEEN 29 AND 31;

-- Notification delivery summary
CREATE OR REPLACE VIEW v_notify_summary AS
SELECT
    a.id, a.patient_name, a.phone_number, a.appt_date, a.appt_slot,
    SUM(n.channel = 'sms'       AND n.status = 'sent') AS sms_sent,
    SUM(n.channel = 'whatsapp'  AND n.status = 'sent') AS wa_sent,
    SUM(n.status = 'failed')                            AS failed_count
FROM appointments a
LEFT JOIN notify_log n ON n.appt_id = a.id
GROUP BY a.id;

-- ── MIGRATION: add columns to existing table ──────────────────
-- Run these if you already have an appointments table without the new columns:
--
-- ALTER TABLE appointments
--   ADD COLUMN notify_sms      TINYINT(1) NOT NULL DEFAULT 1 AFTER status,
--   ADD COLUMN notify_whatsapp TINYINT(1) NOT NULL DEFAULT 1 AFTER notify_sms,
--   ADD COLUMN reminder_sent_at TIMESTAMP NULL DEFAULT NULL AFTER reminder_sent;

-- ── VERIFY ───────────────────────────────────────────────────
-- SELECT @@global.time_zone, @@session.time_zone, NOW();
-- SELECT * FROM v_upcoming_appointments LIMIT 10;
-- SELECT * FROM v_reminders_due;
-- SELECT * FROM v_notify_summary LIMIT 10;
