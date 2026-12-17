-- 116 - The 8 am "you have not logged yesterday" email: who was sent one.
--
-- David, 2026-12-16: "for any active artist let's send an email around 8 am PST
-- to remind them to log any pending time logs from the previous day".
-- cron_log_reminders.php runs every hour and sends in the 8 am Pacific hour
-- (includes/log_reminder_email.php). This table is how it knows it already has:
-- one row per person per morning, written BEFORE the email goes, so two runs at
-- once or a run repeated by hand never send anybody a second one. Until this
-- runs, nothing is sent at all.
--
-- Safe to run twice.

CREATE TABLE IF NOT EXISTS log_reminder_emails (
  crew_id  INT  NOT NULL,
  sent_on  DATE NOT NULL,      -- the Pacific morning it went out
  for_day  DATE NOT NULL,      -- the working day it was about (Monday: the Friday)
  sent_at  DATETIME NOT NULL,
  PRIMARY KEY (crew_id, sent_on),
  KEY idx_for_day (for_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
