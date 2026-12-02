-- 111 — A "Sign-off" project status, between Setup and Active.
--
-- David, 2026-12-01: finishing the setup wizard sent a new show straight to the
-- kick-off pop-up (freeze it and send it for sign-off). After setup he still
-- lines people up, sets the show's daily rates and checks the expense
-- projection, and once a show is signed off only Jorik can change its budget.
-- His words: "Let's just avoid this entirely and add a sign off status, once I
-- changed it from setup to signoff then we see the same pop up."
--
-- So: Finish now leaves the project in Setup, fully editable. Choosing Sign-off
-- on the projects list opens the same pop-up; sending it freezes the setup and
-- puts the project in 'signoff'. It turns Active by itself once everybody has
-- approved, exactly as before. Withdrawing, reopening, or being sent back for
-- changes returns it to Setup.
--
-- The code works before this runs: index.php only offers Sign-off once
-- enum_has_value() sees it, and until then a project waiting for sign-off stays
-- in setup, as it always has.
--
-- ⚠ NO EXISTING ROW CHANGES. A show already waiting for its first sign-off keeps
-- 'setup'; picking Sign-off for it on the list moves it there without sending
-- anything again.
--
-- POSITION IN THE ENUM IS FOR READABILITY: every ordering in the app is an
-- explicit FIELD(...) list, and those were edited by hand to include it.
--
-- ADDITIVE and re-runnable: MODIFY on an ENUM only widens it; every row keeps
-- its value.

ALTER TABLE projects
  MODIFY status ENUM('setup','signoff','active','on_hold','wrapped','postmortem','archived')
         NOT NULL DEFAULT 'setup';
