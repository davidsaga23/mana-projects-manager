-- 112 - PTO and Sick days: the yearly allowance of salaried people.
--
-- David, 2026-12-09: "all the salaried people have: 10 sick days ..., 15 days
-- off (I believe it is called PTO?). All these are yearly and reset on january
-- 1. If the people have days left they should be notified 1st day of december
-- and they can request to pass up to 3 days to the next year after being
-- notified." And: "let's leave the ones that are as they are, and starting Jan
-- 1st start counting again" - so counting starts on 1 January 2027.
--
-- The rules live in includes/pto.php; this file only makes room for them.
--
--   studio_settings  The numbers, so they can change without a code change:
--                    15 PTO, 10 sick, up to 3 carried over, counting from
--                    2027-01-01. An admin edits the first three on Bookings →
--                    Days off. A small name/value table, meant to hold other
--                    studio-wide settings later.
--   day_off_requests.kind   PTO or Sick day, chosen when asking on Home.
--                    Requests made before this are PTO (they are all before
--                    2027, so they count nowhere anyway).
--   crew_absences.kind      What an approved day off counts as. NULL (every row
--                    so far, and days Production drags in) means "read it from
--                    the reason": Sick is a sick day, Course is neither, the
--                    rest is PTO.
--   pto_carryovers   A request to carry 1-3 unused PTO days into next year,
--                    answered on Bookings like a day-off request.
--   pto_notices      One row per person per year once the 1 December notice
--                    went out. Its PRIMARY KEY is what makes the notice go out
--                    ONCE however often the cron job runs.
--
-- Until this runs, Home shows no balances, a request has no kind, and nobody
-- is notified in December.

CREATE TABLE IF NOT EXISTS studio_settings (
  name        VARCHAR(40)  NOT NULL PRIMARY KEY,
  value       VARCHAR(255) NOT NULL,
  updated_by  VARCHAR(100) NULL,
  updated_at  DATETIME     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO studio_settings (name, value) VALUES
  ('pto_days_per_year', '15'),
  ('sick_days_per_year', '10'),
  ('pto_carry_max', '3'),
  ('pto_count_from', '2027-01-01');

ALTER TABLE day_off_requests
  ADD COLUMN kind ENUM('pto', 'sick') NOT NULL DEFAULT 'pto' AFTER to_date;

ALTER TABLE crew_absences
  ADD COLUMN kind ENUM('pto', 'sick', 'other') NULL DEFAULT NULL AFTER to_date;

CREATE TABLE IF NOT EXISTS pto_carryovers (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  crew_id      INT NOT NULL,
  from_year    SMALLINT NOT NULL,              -- the year the days come FROM; they add to from_year + 1
  days         TINYINT UNSIGNED NOT NULL,
  state        ENUM('pending', 'approved', 'declined') NOT NULL DEFAULT 'pending',
  requested_by VARCHAR(100) NULL,
  requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  decided_by   VARCHAR(100) NULL,
  decided_at   DATETIME NULL,
  note         VARCHAR(255) NULL,
  KEY idx_pco_crew (crew_id, from_year),
  KEY idx_pco_state (state),
  FOREIGN KEY (crew_id) REFERENCES crew(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pto_notices (
  crew_id    INT NOT NULL,
  year       SMALLINT NOT NULL,
  days_left  SMALLINT NOT NULL,
  sent_at    DATETIME NOT NULL,
  PRIMARY KEY (crew_id, year),
  FOREIGN KEY (crew_id) REFERENCES crew(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
