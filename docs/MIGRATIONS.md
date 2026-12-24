# Anima — Migrations ledger

**This is the authoritative record of which database change unlocks which feature, and which are
still pending.** Code ships to `master` (and goes live) ahead of the database; a feature that needs
a migration stays **dormant and harmless** until the migration runs, because every query guards on
the new column/table existing. **Do not assume a migration is applied just because the code is
merged.**

## Two kinds of database change

1. **Production DB migrations** — the numbered `migrations/NNN_name.sql` files. Applied by opening
   **`migrate.php`** in the browser (login required). It lists what is pending, runs nothing until
   the button is clicked, records each in `schema_migrations`, and reports applied/skipped/failed.
   Rules (see `migrations/README.md`): numbered ascending and never reused; **additive only** (never
   DROP data); each statement written to survive being re-run (`IF NOT EXISTS`, `INSERT IGNORE`,
   `UPDATE … WHERE x IS NULL`).
2. **Finance DB updates** — the `finance_install_NN.sql` files in the repo root, for the SEPARATE
   finance database. **Since 2026-11-11 they apply from `migrate.php` too**, in its second section
   ("Finance database updates"), not by hand in phpMyAdmin. The runner is in `includes/money.php`
   (the only file that opens the finance connection) and records each file in a
   `finance_migrations` table in the finance DB. Files imported by hand before then are recognised
   by the tables and columns they add (`finance_migration_checks()`), recorded as "found" and never
   run again; a half-imported one stops the run and offers **Mark as done**. Rules for a new file:
   the next free number, taken when merging; add its check to `finance_migration_checks()`; prefer
   statements that survive a re-run (`CREATE TABLE IF NOT EXISTS`). Only the baseline
   `finance_install.sql` is still imported by hand, once, when finance is first set up.
   **Rights:** the finance MySQL user needs CREATE, ALTER and INDEX on the finance DB (cPanel →
   MySQL Databases → Add User To Database → tick them, or ALL PRIVILEGES). `migrate.php` checks
   before running anything and says so in plain words if they are missing.

The app shows an **"updates waiting"** banner when production migrations or finance updates are
pending (finance counted for admins, refreshed every ten minutes).

---

## ⚠ Pending right now (as of 2026-10-21) — David to run

**Production (open `migrate.php`):** `047, 048, 049, 050, 051, 052, 053, 054, 055, 056, 057, 058, 059, 060 (both `060_crew_absences` and `060_notifications`), 061, 062, 064`. *(063 is being used by another branch in progress.)*

**Finance (import by hand into the finance DB via phpMyAdmin):** `finance_install_08.sql` (the
money side of the kick-off sign-off, needed together with migration 049).

Each is described below. Until they run, the matching features are switched off but cause no harm.

### ⚠ Renumbering history — so no one repeats a collision
Two migrations were renumbered because two branches grabbed the same number in parallel. If you see
these referenced by their old numbers anywhere, this is why:
- **Snooze was originally `053`**, collided with `053_mytasks_seen.sql`, and was renumbered to
  **`054_ticket_snooze.sql`** (via PR #22).
- **The view-as audit trail was originally `055`**, collided with `055_last_seen.sql`, and was
  renumbered to **`056_view_as_audit.sql`**.
- **To avoid this in future: always `git fetch origin master` and check the highest existing
  migration number before adding a new one.**

---

## Full ledger

Applied status is "✅ applied" up to and including 046 (confirmed live), and "⏳ pending" for
047–058. Finance imports 01–07 are applied; 08 is pending.

### v1 baseline + early schema (001–016)
| # | File | What it unlocks |
|---|---|---|
| — | `install.sql` | ✅ The v1 baseline. Fresh install only; **never run against a live DB — it drops every table.** |
| 001 | step_planning_fields | ✅ Planning fields on pipeline steps (days per unit, coverage, headcount). |
| 002 | step_library | ✅ Global step vocabulary (`step_library`) — the spine for cross-project comparison. |
| 003 | fractional_headcount | ✅ Fractional headcount/precision on planning. |
| 004 | status_model | ✅ The platform's own status vocabulary (`statuses`, `status_mapping`) + `maps_to`. |
| 005 | user_roles | ✅ User roles on logins. |
| 006 | project_level_steps | ✅ Steps that apply to the whole project (SFX, mix, master). |
| 007 | step_asset_type | ✅ A step can target one asset type. |
| 008 | step_coverage | ✅ `coverage_pct` on steps. |
| 009 | step_name_scope | ✅ A step's identity is `(name, applies_to, applies_to_asset_type)`. |
| 010 | scheduler | ✅ Scheduler tables + `statuses.is_excluded` (the board's N/A). |
| 011 | snapshot_history | ✅ `daily_snapshots` get a writer (progress history, can't be backfilled). |
| 012 | crew_placeholders | ✅ Crew slots/lanes — named positions the scheduler assigns to. |
| 013 | estimate_baseline | ✅ `step_estimate_baseline` — the estimate frozen at kick-off, append-only. |
| 014 | us_holiday_calendar | ✅ `non_working_days` so the scheduler + quotas skip holidays. |
| 015 | step_departments | ✅ `pipeline_steps.department` (pre-prod / production / post grouping). |
| 016 | step_library_department | ✅ Department on the global step library. |

### Tickets, finance split, time, hiring, project lifecycle (017–046)
| # | File | What it unlocks |
|---|---|---|
| 017 | tickets | ✅ Tickets/tasks board on the project's own statuses, threaded comments, attachments. |
| 018 | crew_department_and_terms | ✅ (Superseded by 019) briefly put rates on crew. |
| 019 | terms_move_to_finance_db | ✅ Removes rates from the production DB — money moves to the finance DB. |
| 020 | progress_version_and_notes | ✅ Per-step version (free text) + notes on an item. |
| 021 | progress_log | ✅ The status-change log + **retake classification** (backwards move). |
| 022 | time_logs | ✅ Per-day effort logging, entered from My tasks. |
| 023 | project_brief | ✅ The Brief screen. |
| 024 | hiring | ✅ Candidates per position, `hire_stage_log`. |
| 025 | hire_freelancer_fields | ✅ Bulk candidate paste in the freelancer-sheet column order. |
| 026 | quota_standards | ✅ Per-type ideal-quota sheets (kept but unread once 034 applies). |
| 027 | project_archived | ✅ Project status enum (`setup/active/on_hold/wrapped/archived`). |
| 028 | milestones | ✅ Client-review milestones on the timeline. |
| 029 | milestone_step | ✅ A milestone tied to a step's row. |
| 030 | artists_no_project | ✅ Artists in the database with no project yet. |
| 031 | portfolio_password | ✅ Reel/portfolio password on an artist. |
| 032 | project_types | ✅ Project type as an editable label, not a fixed enum. |
| 033 | step_days_precision | ✅ Precision for per-step days-per-unit. |
| 034 | ideal_quotas_per_project | ✅ Ideal quotas become **per project** (read via `effective_days_per_unit()`). |
| 035 | timeline_versions | ✅ "Save timeline's version" — a frozen drawing of both charts + milestones. |
| 036 | step_progress | ✅ Recorded progress on a step (the general timeline's fill). |
| 037 | role_artist | ✅ The read-only **artist** role (one write: status of their own assigned work). |
| 038 | ticket_about | ✅ A ticket can name a shot/asset/step. |
| 039 | ticket_threads_mentions | ✅ Ticket threads + @mentions. |
| 040 | mention_seen | ✅ "Seen" state on mentions. |
| 041 | ticket_no_project | ✅ **Nullable `tickets.project_id`** — capture a card before deciding its show (Studio Tasks). |
| 042 | shot_type_na | ✅ Mark a breakdown cell N/A when a shot needs none of an asset type. |
| 043 | time_timers | ✅ The live stopwatch on My tasks rows. |
| 044 | project_postmortem | ✅ A `postmortem` status between `wrapped` and `archived`. |
| 045 | studio_project | ✅ "The Studio" — one project row that is not a show, for cards belonging to none. |
| 046 | status_cbb | ✅ A CBB ("could be better") status. |

### The pending batch (047–058) — code merged, database change NOT yet run
| # | File | What it unlocks (dormant until run) |
|---|---|---|
| 047 | role_supervisor | ⏳ The **Supervisor** role — artist perms + view-only Timeline/Staffing + editable Shots. |
| 048 | pomodoro | ⏳ The My-tasks timer runs in **Pomodoro** cycles. |
| 049 | kickoff_signoff | ⏳ **Kick-off sign-off:** `setup` → `active` only once named signers approve; what they approved is kept. **Also needs `finance_install_08.sql` imported by hand into the finance DB.** |
| 050 | collaborator_type | ⏳ (Superseded by 051) Freelance/Vendor on the staffing *position*. |
| 051 | collaborator_type_on_artist | ⏳ Freelance/Vendor moves to the **person** (`hires.collaborator_type`, Freelance default), edited on Artists + person page, shown as a capsule in Staffing. Drops the 050 column. |
| 052 | overhead_time_categories | ⏳ The **Studio-time** overhead panel on My tasks (each role sees its own buckets). Ships with the **Editor → "Production"** display rename (no access change). |
| 053 | mytasks_seen | ⏳ A "last looked at My tasks" time, so the nav badge can tell **NEW** from merely open. (The count works without it; only the "new" colour needs it.) |
| 054 | ticket_snooze | ⏳ **Snooze** a card to a future wake-up date (`tickets.snoozed_until`); hidden from active lists until then. *(Was 053 — renumbered after a collision.)* |
| 055 | last_seen | ⏳ "Last seen" becomes real last-**activity** (`users.last_seen`, stamped per page view, throttled), not stale last-login. |
| 056 | view_as_audit | ⏳ Audit trail for "view the app as a specific person". **Audit only — the view-as feature itself works whether or not this runs.** *(Was 055 — renumbered after a collision.)* |
| 058 | status_begun | ⏳ `statuses.counts_as_started` — which of a show's statuses mean somebody has picked the work up, so a shot reads **In progress** as soon as one task does. **The Board is already right without it** (it falls back to an explicit list of spellings); this makes it editable per show on the Statuses screen. |
| 060 | crew_absences | ⏳ **Days off per person** (`crew_absences`), entered on the person page. The scheduler plans each person's lane around them, and around their engagement dates on the show, the next time the schedule is run. Without it, engagement dates already count; only days off are switched off. |
| 065 | review_version | ⏳ **Reviews on versions** (`ticket_comments.version_id`) and **a link to the final files** on each version (`progress_versions.link`). Until it runs, reviewers see the plain upload form, the Notes column stays empty and the link field is hidden. |
| 066 | task_events | ⏳ **The task Timeline's row changes** (`progress_events`): reassignments, due dates, and edits to a task's note and link, logged from now on. The Timeline works without it, showing statuses, versions, comments and reviews. |
| 067 | naming_convention | ⏳ **The show's file naming convention** on the Brief (`project_brief.naming_*`), checked on every version upload. Until it runs, the section is hidden and nothing is checked. |
| 068 | supervision_positions | ⏳ **Supervision positions** (`supervision_positions`): Anim Sup, CG Sup and the like, with a start and end date and no quota, set on Dates & headcount, filled on Staffing, costed on the expense projection. Until it runs, the Supervision section says it needs this update and nothing else changes. |
| 069 | hire_supervision | ⏳ **Candidates for a supervision position** (`hires.supervision_id`): line people up for Anim Sup / CG Sup on Staffing and hire them. Until it runs, those rows say they need it; the rest of supervision (068) works without it. |
| 070 | budget_changer | ⏳ **Who may change a signed-off budget** (`users.changes_budget`), ticked on Kick-off → Who signs off. Until it runs, a show whose kick-off is signed off has its budget locked for everybody. **Also needs `finance_install_10.sql` imported by hand** (the change history). |
| 071 | user_invites | ⏳ **Create user / Resend link** on the person page (`user_invites`): one-time set-your-password links and the log of who sent them. Until it runs, the person page says it needs this and logins are made on Users by hand. |
| 072 | user_salaried | ⏳ **Who is salaried staff** (`users.is_salaried`), ticked on the Users page. Home shows them no invoice information, amounts or invoice status. Until it runs, the tick is hidden and admin and Production logins count as salaried. |
| 073 | status_on_hold_lowercase | ⏳ **"On Hold" becomes "On hold"** on every show's statuses and in the template new shows copy from (David, 2026-10-29). Data only, re-runnable. Until it runs, Spell still reads "On Hold". |
| 074 | user_tour_seen | ⏳ **The first-time tour has been shown** (`users.tour_seen_at`). Until it runs, the browser remembers it instead (once per browser). Optional afterwards: `UPDATE users SET tour_seen_at = NOW();` to spare existing users the tour. |
| 075 | crew_profile | ⏳ **A person's own profile on Home** (`crew.phone`, `crew.bio`, `crew.photo_stored`, `crew.photo_mime`), written by the person on Home's General info tab. Until it runs, the tab shows name and email only. |
| 076 | time_on_step | ⏳ **Days logged on a step with no task** (`time_logs.step_id`), typed by an admin in the Expense projection's Actual days cell. Until it runs, the cell is read-only and says so. |
| 077 | feature_toggles | ⏳ **Access switches** (`role_features`, `user_features`, `access_log`): changing a switch on Users → Access by role or a person's own access, and the Access log. Until it runs, everybody gets the starting answers written in `includes/features.php` and the switches can't be changed. |
| 078 | every_show_has_every_status | ⏳ **Every show gets every default status it is missing** (David, 2026-11-06: FCM had no "Complete", so Reviews could not approve there). Adds only: nothing renamed or removed; "Completed" is skipped where a show already has "Complete". Data only, re-runnable. Until it runs, Reviews still accepts "Completed" as "Complete", but a show missing a status entirely keeps its warning. |
| 079 | notify_review | ⏳ **A bell for review notes** (`notifications.kind` gains `review`). Until it runs, the bell a review note rings for the task's followers is written as a mention ("mentioned you on") instead of "left review notes on". |
| 080 | log_reminders | ⏳ **Reminders to log time** (`log_reminders`, `log_reminder_recipients`; `notifications.kind` gains `reminder`). Until it runs, the 5 pm pop-up still works, but Log reminders cannot send one and no reminder rings the bell. |
| 081 | realm | ⏳ **The Realm, stage 1** (`realm_people`, `realm_lands`). Until it runs, `realm.php` says the update is waiting and draws nothing; the rest of Anima is untouched. |
| 082 | realm_chat | ⏳ **The Realm, stage 2: chat** (`realm_messages`, `realm_reads`; `notifications.kind` gains `raven`). Until it runs, the Realm works as before with no channels or ravens in it, and no raven rings the bell. |
| 083 | realm_chat_images | ⏳ **The Realm's chat: pictures and tagging** (`realm_messages` gains `image`, `image_name`, `image_mime`; `notifications.kind` gains `tag`). Until it runs, chat works as before: no button to add a picture, and tagging somebody does not ring their bell. |
| 084 | realm_knocks | ⏳ **The Realm: knocking on an ajar door** (`realm_knocks`). Until it runs, an ajar door cannot be entered and its card says knocking needs a database update; everything else in the Realm is unchanged. |
| 085 | realm_voice | ⏳ **The Realm: voice in a room** (`realm_voice`, `realm_signals`). Until it runs, the Join call button in a room is greyed out and says calls need a database update; everything else in the Realm is unchanged. |
| 086 | realm_rooms | ⏳ **The Realm: decorating your office** (`realm_rooms`, one row per person, the room as JSON). Until it runs every house shows the starting room and Decorate says it needs a database update; the chest and the portrait work without it. |
| 087 | realm_spots | ⏳ **The Realm: seeing each other walk** (`realm_people` gains `spot_x`, `spot_y`). Until it runs you can walk around inside a room but only you see it; everybody else stands where they stood before. |
| 088 | realm_share | ⏳ **The Realm: sharing a screen in a call** (`realm_voice` gains `sharing`, `share_since`). Until it runs calls work as before and there is no Share screen button. Run once; a second run stops with "Duplicate column name", which is harmless. |
| 089 | commercial_crm | ⏳ **Commercial, the CRM** (`crm_leads`, `crm_contacts`, `crm_activities`, `crm_proposals`, `crm_quotes`, `crm_quote_items`). Until it runs, Commercial says it needs this update and shows nothing; the rest of Anima is untouched. |
| 090 | realm_praise | ⏳ **The Realm: mana, gold and praise** (`realm_purse`, one row per person; `realm_praise`, one row per praise). Until it runs the Praise button does not appear and the chest says a database update is needed. |
| 091 | realm_camp_things | ⏳ **The Realm: one decoration each in a show's camp** (`realm_camp_things`, one row per show and person). Until it runs every camp has its slaying bar, scroll, calendar and board, and Decorate says it needs a database update. *(090 is held by the open praise branch, so this took 091.)* |
| 092 | realm_owned | ⏳ **The Realm: the merchant, what each person owns, and giving and swapping** (`realm_owned`, one row per thing owned; `realm_offers`, one row per offer of a gift or a swap). Needs 090 for there to be gold. Until it runs the merchant says a database update is needed, the things for sale cannot be bought, worn or placed, there is no Give or swap button, and nobody is given the starting 5 gold and 5 mana (`realm_purse` gains `started`). Run once; a second run stops with "Duplicate column name", which is harmless. |
| 093 | realm_reactions | ⏳ **The Realm: emoji reactions on chat messages** (`realm_reactions`, one row per person, message and emoji). Until it runs the chat works as before with no react button. Safe to re-run. |
| 094 | realm_search | ⏳ **The Realm: search across all chat history** (a FULLTEXT index `ft_realm_msg_body` on `realm_messages.body`). Only for speed: the search works before it runs, using LIKE. With it, a word of three or more letters is found at the start of a word rather than anywhere inside one. *(093 went to reactions.)* |
| 095 | realm_threads | ⏳ **The Realm: threads in chat** (`parent_id` and `also_channel` on `realm_messages`, `realm_thread_reads` for what each person has read in a thread). Until it runs the chat works as before with no "Reply in thread". Run once; a second run stops with "Duplicate column name", which is harmless. |
| 096 | realm_message_actions | ⏳ **The Realm: Slack's message actions** (`realm_saved` for saved messages and reminders; `edited_at`, `deleted_at`, `fwd_from`, `fwd_channel`, `fwd_user`, `fwd_at` on `realm_messages`; bell kind `later`). Until it runs, forward, save/remind, edit and delete are hidden; reactions, threads, copy link and mark unread work. Run once; a second run stops with "Duplicate column name", which is harmless. |
| 097 | realm_made_channels | ⏳ **The Realm: channels people make, public or private, for a show or studio-wide** (`realm_chat_channels`, one row per channel; `realm_chat_members`, who is in a private one). Until it runs the chat works as before and the + beside CHANNELS says a database update is needed. Safe to re-run.  *(096 went to message actions.)* |
| 098 | realm_activity | ⏳ **The Realm: the Activity list's read marks** (`realm_activity_reads`, one row per row marked read, and one per person for "Mark all as read"). Until it runs the Activity list shows and conversations read in the chat count as read, but reactions cannot be marked read and Mark all as read is greyed out. Safe to re-run. |
| 099 | realm_status | ⏳ **The Realm: status messages and lunch in the Diner** (six `status_*` columns on `realm_people`). Until it runs the Realm works as before, the Diner included, and the status window says a database update is needed. Run it again if it fails: one statement. |
| 100 | crew_birthday | ⏳ **The Realm: birthdays** (`crew` gains `birth_month`, `birth_day`: month and day only, never the year). Until it runs the profile does not offer a birthday and no house is decorated. Safe to fill in any time after. |
| 101 | day_off_requests | ⏳ **Asking for days off** (`day_off_requests`, one row per request: pending, approved or declined; bell kind `dayoff`). Until it runs Home has no Request days off button and Bookings → Days off has no Requests list; entering days off directly works as before. Safe to re-run. |
| 103 | notifications_opened | ⏳ **The bell: clicked notifications fold under Earlier** (`notifications.opened_at`). Until it runs the bell lists everything together, as before. |
| 104 | email_digest | ⏳ **Email summaries, 9 am and 5 pm Pacific** (`digest_people`: each person's choice, last summary sent, last bell item looked at; `digest_runs`: one row per run). ⚠ The one-at-a-time emails for mentions and ticket assignments stop when the code ships; until 104 runs no summary is sent (the bell still shows everything). Also add the cPanel Cron Job in `docs/EMAIL_DIGEST.md`. Safe to re-run. |
| 105 | review_note_pins | ⏳ **Review notes: frame and pin** (`ticket_comments.review_frame`, `pin_x`, `pin_y`). Until it runs the review viewer works, several notes at once included: the frame is in each note's text and the pin is painted into its picture, but published pins are not clickable. Run once; a second run stops with "Duplicate column name", which is harmless. |
| 106 | realm_call_transcripts | ⏳ **Realm calls written down** (`realm_calls`, `realm_call_people`, `realm_call_lines`, `realm_call_messages`). Until it runs calls work as before and nothing is written down or posted. Notes need the Anthropic key already in `config.php`. Safe to re-run. |
| 107 | status_names_and_default | ⏳ **Status names and default.** Renames Ready for review → **Ready for approval** and Completed → **Approved** on every show and in the defaults, and gives every task with no status its show's **Waiting to start**. Until it runs the screens already show Waiting to start for those tasks and Reviews accepts both spellings. Safe to re-run. |
| 108 | task_subscriptions | ⏳ **Subscribing to tasks on Spell** (`task_subscriptions`, and `update` added to `notifications.kind`). Until it runs Spell draws no tick boxes, the task panel no Subscribe bell, and the bell works exactly as before. Safe to re-run. |
| 109 | shot_thumbnails | ⏳ **A picture per shot** (`shot_thumbnails`). Until it runs the breakdown shows the versions' pictures but offers no **+ Picture** button. Safe to re-run. |
| 110 | studio_days | ⏳ **Studio days and Supervision days** (`projects.studio_days`, `supervision_positions.days`). Until it runs Dates & headcount says so and Supervision counts its dates as before. Run once; a second run stops with "Duplicate column name", which is harmless. |
| 111 | project_signoff_status | ⏳ **A Sign-off project status** (`projects.status` gains `signoff`, between setup and active). Until it runs the projects list does not offer Sign-off, and a project waiting for sign-off stays in Setup; Finish in the wizard already leaves it in Setup. Changes no rows. Safe to re-run. |
| 112 | pto_allowance | ⏳ **PTO and Sick days** (`studio_settings`, `pto_carryovers`, `pto_notices`, and `kind` on `day_off_requests` and `crew_absences`). Until it runs Home shows no balances, Request days off has no PTO / Sick day choice, and nobody is told anything in December. Run once; a second run stops with "Duplicate column name", which is harmless. |
| 113 | episode_departments | ⏳ **Departments that apply to Episodes** (`applies_to` gains `episode` on `pipeline_steps`, `pipeline_template_steps`, `step_library` and `quota_standards`; `step_library` also gains `project`, which it never had). Until it runs Applies to shows Episodes greyed out, "needs migration 113", and nothing else changes. Changes no rows. Safe to re-run. |
| 114 | sheet_backup | ⏳ **The Google Sheet backup of Spell** (`sheet_backup_tabs`: per show, the tab it is written to and a snapshot of every Status and Assignee as written; `sheet_backup_runs`: one row per hourly copy). Until it runs the copy does nothing and the Sheet backup screen says so. Also needs the Google set-up and the cPanel cron job in `docs/SHEET_BACKUP.md`. Safe to re-run. |
| 115 | status_change_of_scope | ⏳ **A new task status, "Change of scope"** on every show and in the template for new shows (counts as not finished, not blocked, a Board column, pink). Until it runs the status is simply not there. Adds rows only. Safe to re-run. |
| 116 | log_reminder_emails | ⏳ **The 8 am log reminder email** (`log_reminder_emails`: who was emailed which morning, for which day). Until it runs, `cron_log_reminders.php` sends nothing. Needs the hourly cron job too (CHANGELOG 2026-12-16). Safe to re-run. |
| 117 | franky_saves | ⏳ **Saved Frankies** (`franky_saves`: a copy of a show's Franky timeline, with its versions and statuses, as it stood when saved). Until it runs, Franky plays as before and Save says it needs this update. Adds a table only. Safe to re-run. |
| 118 | crm_lead_research | ⏳ **Commercial lead research** (`crm_lead_facts`, `crm_contact_facts`: Apollo's columns and Claude's grade; `crm_jobs`: the background queue; `crm_sheet_rows`: what the leads sheet and Anima last agreed). Until it runs Commercial works as before, imports skip Apollo's extra columns, and Grade / Fill / Check jobs are not offered. Also needs the setup in `docs/LEADS_SETUP.md`. Adds tables only. Safe to re-run. |
| 120 | crm_sheet_fields | ⏳ **Prospects per person** (`crm_row_fields`: each sheet row's Priority, Outreach status, Contacted through, Date of First Lead, Date Last Contacted, Other Notes and Contacted by; keyed by contact id, or minus the lead id for a company row). Until it runs, Prospects shows those columns empty, the person detail saves only name, email, LinkedIn, phones and place, and the sheet sync leaves those columns alone. The first sync after it runs copies the sheet's values in. Adds a table only. Safe to re-run. |
| 121 | crm_new_tag | ⏳ **"New" tag on fresh leads** (`crm_leads.seen_at`, `crm_contacts.seen_at`): a company or person with no `seen_at` shows New in Prospects until someone opens or edits it. Marks everything already there as seen, so only leads arriving afterwards are tagged. Until it runs, nothing shows New. Adds two columns; not safe to re-run (the columns would already exist). |
| 119 | review_note_checks | ⏳ **Following review notes** (`review_note_checks`: one row per review note written after it runs, with the artist's tick, the supervisor's confirmation and when the final approval closed it). Until it runs, uploads and reviews work as before and no note is followed. Adds a table only. Safe to re-run. |
| 057 | progress_link | ⏳ **The Board's Link column** (`progress.link`) — a Replay or LucidLink address per task. The Board itself works without it; only that one column is switched off. |
| 060 | notifications | ⏳ **The bell** beside your name (shares the number 060 with crew_absences; both run, they are recorded by filename). |
| 061 | comment_files | ⏳ **Files on a Board comment.** |
| 062 | bug_reports | ⏳ **Bug reports** (`bug_reports`, `bug_attachments`): the 🐞 button on every screen and the Bugs page. Hidden entirely until run. |
| 064 | bug_needs_info | ⏳ **Bug reports wait for David** (`needs_info`, `flag_reason`, `admin_notes`, `fix_note` on `bug_reports`): video reports are flagged for a description, admins write notes for Claude, and the export records how each was fixed. Needs 062 first. |

### Finance DB updates (from `migrate.php` since 2026-11-11; before that by hand, phpMyAdmin)

The ✅/⏳ marks below were kept by hand and may be stale: `migrate.php` now shows the real state.

| File | What it unlocks |
|---|---|
| finance_install.sql … _03 | ✅ The finance DB baseline (rates, budgets, invoices). |
| finance_install_04 | ✅ Hiring quotes + contract status. |
| finance_install_05 | ✅ Other (non-labour) expenses. |
| finance_install_06 | ✅ Per-second rates. |
| finance_install_07 | ✅ Finance Overview's seven cost figures (incl. an unused `revenue_amount` column, kept not dropped). |
| finance_install_08 | ⏳ **The money side of the kick-off sign-off — import with migration 049.** |
| finance_install_09 | ⏳ **Invoice status becomes Expected / Pending / Paid.** Received, approved and disputed become pending; a disputed one keeps "Disputed." at the front of its note. Until it is imported, the dropdown offers the old four. |
| finance_install_10 | ⏳ **The history of a budget changed after kick-off sign-off** (`budget_changes`: old and new amount, who, when, reason). Import with migration 070. Until it is imported, nobody can change a signed-off budget. |
| finance_install_11 | ✅ One exchange rate per project per foreign currency (`project_fx_rates`, `project_fx_rates_log`). Imported by David 2026-10-28. |
| finance_install_12 | ⏳ **Monthly invoices split across projects (IN4)**: `invoice_headers`, and `header_id`, `quantity`, `quantity_unit`, `unit_rate` on `invoices`. Until it is imported, Finance → Monthly invoices shows the log figures but saves nothing; every other invoice screen works as before. |
| finance_install_13 | ⏳ **A contract per position** (`position_terms`, `position_terms_log`): one position on one show paid on its own rate and contract, the person's terms staying the default. Import by hand in phpMyAdmin. Until it is, every position is paid on the person's one rate, as before. *(12 is taken by the invoice-split work.)* |
| finance_install_14 | ⏳ **Done tick per position** (`position_done`, `position_done_log`): marks a position finished on the Expense projection so its Difference reads *final*. Import by hand in phpMyAdmin. Until it is, the ticks are greyed out. |
| finance_install_15 | ⏳ **Invoice position separate from its sender** (`position_crew_id` on `invoices`): an invoice on a whole step, or on a position somebody else holds. Import by hand in phpMyAdmin. Until it is, only a whole step with no crew sender can be chosen. *(14 is the Done tick, PR #167.)* |
| finance_install_16 | ⏳ **Budget requests** (`budget_requests`): an administrator asks for a change to a signed-off budget, Jorik approves or declines, and approving saves the next kick-off version. Import by hand in phpMyAdmin. Until it is, the request form says so; Jorik can still change the budget directly. |
| finance_install_17 | ⏳ **Monthly salary** (`monthly_salary` on `crew_terms` and `crew_terms_log`): a salaried person's day rate is the salary ÷ 21, greyed out on the person page and the projection. Import by hand in phpMyAdmin. Until it is, the salary box says so and rates work as before. |
| finance_install_18 | ⏳ **Invoice details** (`invoice_details`): the legal name, address, tax ID and bank details on a freelancer's invoice template (invoice.php). Apply from migrate.php → Finance database updates. Until it is, the invoice prints its lines without them and the details panel says so. |
| finance_install_19 | ⏳ **Invoice move log** (`invoice_moves`): who moved an invoice to another project, when, from where to where. Apply from migrate.php → Finance database updates. Optional: until it is, a move still works and is written in the invoice's note. |
| finance_install_20 | ⏳ **Studio fixed costs and the studio day rate** (`studio_cost_pools` with one "Studio" row: headcount 3, 21 days; `studio_fixed_costs`; `studio_cost_members`). Apply from migrate.php → Finance database updates. Until it is, Studio finances says so and no show's forecast changes. |
| finance_install_21 | ⏳ **Cashflow: money in and a starting balance** (`cash_receipts`, `cash_opening_balance`). Apply from migrate.php → Finance database updates. Until it is, the Cashflow tab on Studio finances shows money out only and says so. |

---

## Doing a fresh install (if ever needed)
1. Import `install.sql` (production DB) — baseline only.
2. Open `migrate.php` and apply every pending migration in order.
3. Import `finance_install.sql` by hand into the new finance DB (giving its user CREATE, ALTER and
   INDEX), then apply the rest from `migrate.php` → Finance database updates.
4. Create `config.php` from `config.example.php` on the server (DB creds, SMTP, the finance_db
   block, timezone `America/Los_Angeles`, and the Anthropic key if the transcript/AI feature is
   wanted). `config.php` lives only on the server and is never in git or deployed.
