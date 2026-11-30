-- 109 — Studio days on a show, and supervision counted in days.
--
-- David, 2026-11-24 (the studio day rate, docs/DECISIONS.md):
--
-- 1. "sum payroll + rent + licenses or any other fixed cost, get a daily cost as
--    Studio cost and then I'll add the total days for that in the headcount and
--    dates." projects.studio_days is that total: the leadership days (David,
--    Tim, Renata) this show needs, for the whole show. DAYS, NOT MONEY, so it
--    lives here with the plan and Production can type it on Dates & headcount;
--    the rate and the cost are in the finance database and only admins see them.
--
-- 2. Supervision positions (068) "should work similarly to the other departments
--    where I can add how many people/slots and how many days. He (or any
--    supervisor) doesn't really have a quota but only a day count".
--    supervision_positions.days is that count, per person. When it is empty the
--    position counts the working days between its dates, as it always has, so
--    every existing position reads exactly as before.
--
-- The code works before this runs: both columns are checked with column_exists()
-- and the screens say the update is pending.

ALTER TABLE projects
  ADD COLUMN studio_days DECIMAL(7,1) DEFAULT NULL;

ALTER TABLE supervision_positions
  ADD COLUMN days DECIMAL(7,1) DEFAULT NULL AFTER end_date;
