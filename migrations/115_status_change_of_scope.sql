-- 115 — "Change of scope", a new task status.
--
-- David, 2026-12-16: "add a new task status in spell called 'Change of scope'".
--
-- For a task whose brief changed after it started: the work has to be looked at
-- again against the new scope, so it is neither done nor simply in progress.
--
-- ⚠ IT DOES NOT COUNT AS FINISHED. maps_to = 'none', like Retake and CBB
-- (migration 046): a task marked Change of scope stays in Remaining, stays on the
-- plan and keeps counting against the expense forecast, which is what a task
-- that must be redone should do. Not blocked (is_blocked = 0): the work can go
-- on. counts_as_started is left at its default 1: the task had begun.
--
-- A BOARD COLUMN (on_ticket_board = 1) so it can be picked from the Status
-- dropdowns and seen at a glance, like CBB.
--
-- SORT ORDER 6, tying with Retake on purpose: both mean "go at it again", and a
-- tie sorts by name (ORDER BY sort_order, name), so nothing existing is
-- renumbered. COLOUR: pink, apart from Retake's red and On hold's orange.
--
-- Every setting can be changed per show on the Statuses screen.

INSERT IGNORE INTO status_templates
  (name, sort_order, maps_to, is_blocked, color, is_excluded, on_ticket_board)
  VALUES ('Change of scope', 6, 'none', 0, '#E91E63', 0, 1);

-- Every show that exists now, the Studio included. INSERT IGNORE against
-- uniq_project_status (project_id, name) makes this safe to re-run and leaves
-- alone a show that already has its own "Change of scope".
INSERT IGNORE INTO statuses
  (project_id, name, sort_order, maps_to, is_blocked, color, is_excluded, on_ticket_board)
  SELECT p.id, 'Change of scope', 6, 'none', 0, '#E91E63', 0, 1
    FROM projects p;
