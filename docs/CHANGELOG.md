# Anima — Feature changelog

Plain-language record of what shipped, newest first, so a new account can see what already exists
before proposing it again. Each entry notes whether it needed a database migration (see
`docs/MIGRATIONS.md` for which migrations are still pending — a few of the newest features are
**merged and live in code but dormant until David runs their migration**).

For the deeper reasoning behind any of these, see `docs/DECISIONS.md` (append-only, dated) and the
build logs in `docs/ROADMAP.md`. This file is the "what", those are the "why".

> **PR numbers** are the GitHub pull-request numbers as merged to `master`. A handful of the
> commit-message `(#NN)` tags differ from their merge-PR number because branches were merged out of
> order; where that happens the date and description are the reliable part.

---

## 2026-12-24 — Franky for every artist, from a button on Spell *(no migration)*

David: "let's also replicate or make available the access to the franky for all the artists, I'm thinking on including a big button at the top of the spell screen".
- **▶ Watch Franky** at the top of Spell opens Franky on the show picked there. Full width on a phone. It is only a link, so Spell loads nothing more.
- **Artists get a page of their own**, `franky.php`: the same timeline and player as the tab on Reviews, for the shows they are on (the rule Spell uses, checked on the server). They can play, step, scrub, use the pickers and open saved Frankies.
- **Watching only:** no Save, Delete, "Review this shot" or Export video. Saving and deleting are refused on the server too. Artists still cannot open Reviews.
- **Reviewers** pressing the button land on the full Franky on Reviews, unchanged.
- **Its own switch**, "Franky: watch a show back to back", in Users → Access: on for Production, supervisors and artists. Off hides the button and closes `franky.php`; the tab on Reviews still follows the Reviews switch.
- Fixed on the way: on a phone, the Saved Frankies list ran off the right of the screen.

`franky.php`, `includes/franky.php` (`franky_page_state()`, `franky_may_save()`), `includes/franky_view.php`, `includes/features.php`, `review.php`, `spell.php`, `assets/style.css`, `assets/franky.css`.

## 2026-12-24 — "Add to new company" moves the person *(no migration)*

David: "let's change add there to add to new company, and once you do that we should delete that entry and enrich the new one with the new company". When a job check finds someone at a new company, the **Add to new company** button **moves** them there:
- Their entry under the old company goes. The new company is found by name in Commercial or added to Prospects.
- The old job's email, phone and email status are cleared, and Fill from Apollo is queued for the new ones.
- LinkedIn, Apollo id and the sheet's own columns (priority, status, dates, notes) go with them.
- They are tagged New at the new company.
- They keep their Anima ID, so their row in the leads sheet changes company at the next sync instead of leaving a stale row behind. If they were the old company's only person, it stays as "nobody yet".
- If the person is already listed at the new company, the old entry is simply removed.

**Dropdowns are pick-only** (David: "in the dropdowns don't let people type, only offer the options available"). In the Prospects table, Priority, Outreach status, Contacted through and Type of games now open as a list of choices with no typing. The same goes in the person's detail for those fields, plus Contacted by and Email status. Each list holds the usual values, any the sheet already uses, and a blank to clear it. A new type of games is still typed in the company window.

`includes/crm_jobs.php` (`crm_moved_add`), `assets/commercial.js`.

## 2026-12-24 — Commercial: location in grades, grades set by hand, New tag, column widths, Email filter *(migration 121)*

- **Location is a fifth criterion in Claude's grade.** David: "we're prioritizing USA, Canada and LATAM at the moment". It's rated **strong** if the company is headquartered there, **ok** if it has a studio, office or marketing team there, and **weak** if it has neither. A company with no presence there should rarely be an A. The markets are set in one constant, `CRM_PRIORITY_MARKETS` in `includes/crm_research.php`. Grades made before this have no Location line until they're graded again.
- **Grades set by hand.** David: "override the grade manually if needed and the option to add or edit to the summary text". **Edit grade** in the company drawer lets you set the letter, score and summary. The drawer then says who set it and what Claude had said, and the change is logged on the lead. "Grade again" starts over from a fresh Claude grade. New `grade_edit` action.
- **"New" tag** on a company or person that has just arrived, whether from Find leads, a CSV import, the sheet sync or Apollo. It clears when someone opens the company drawer or the person's detail, or edits them. Needs **migration 121**, which marks everything already there as seen.
- **Resizable Prospects columns.** David: "the same as excel". Drag a header's right edge to resize. Widths are kept in that browser, and double-clicking an edge resets them to automatic.
- **Email filter in Prospects:** Has an email, No email, and Apollo's email status where known. Filter to the people without an address, tick them, then Fill from Apollo.
- **Changing "Contacted through" sets "Date last contacted" to today**, in the sheet's format, from the table or the person's detail, unless the same save types a date.
- **The numbers band (Prospects, Open pipeline, Weighted forecast…) is gone from Prospects.** It stays on the other tabs.

`includes/crm_research.php`, `includes/crm.php`, `includes/crm_facts.php`, `commercial_api.php`, `commercial.php`, `assets/commercial.js`, `assets/commercial.css`, `migrations/121_crm_new_tag.sql`.

## 2026-12-24 — File naming accepts one-letter initials; display names can be edited *(no migration)*

An artist with a one-word name (Titouan) couldn't upload: Anima made his initial **T**, told him to name the file `FCM_SH170_RA_V03_T`, then refused it because initials had to be 2 to 4 letters. They may now be 1 to 4 (`includes/naming.php`; the upload form and `board_version.php` share that rule). And David asked "is it possible to edit the user name?": the **display name** on Users is now an editable box with Save (admins, and Production for the accounts it manages; logged as "display name"). Initials come from it, so "Titouan Pimont" gives TP. A changed name shows on the person's next page, without logging out (`current_user_display()` reads the database). `users.php`, `includes/auth.php`.

## 2026-12-23 — Prospects: edit cells right in the table *(no migration)*

David: "most of these columns should be editable in this context and sync with the spreadsheet". Click a cell in Prospects, type, and press Enter (or click away) to save; Esc puts it back. Editable: the company's name and type of games, and each person's name, position, priority, outreach status (with the usual choices offered), contacted through, date of first lead and date last contacted. Each save goes to the sheet at once. LinkedIn and email stay icons (open, copy) and are edited in the person's detail. The sheet's own columns need migration 120. `assets/commercial.js`, `assets/commercial.css`, `commercial_api.php`.

## 2026-12-23 — Find leads: company industry, email status, revenue, company keywords *(no migration)*

David: "we need to better match the most important filters… I was looking for marketing directors in america for video game companies and the key words will never give me the company industry", and asked to look for buying intent.
- **Company industry**, as Apollo files companies: video game studios and publishers are **Computer games**. Ticks for the industries near Mana's work, plus a box for any other Apollo industry name. Claude now picks the industry instead of writing keywords.
- **Email status** ticks; **Verified** is on by default, so a fill-in credit isn't spent on a bad address.
- **Company revenue** (US$ millions), **Leave out titles**, and **Company keywords** for a niche inside an industry ("game publishing"). Company keywords exist only in Apollo's company search, so a search with them costs about 2 Apollo credits (counted in the monthly cap); paging through the people found is free.
- The old Keywords box is now "Words on the person's profile", marked as narrowing a lot.
- **More filters** (David: "add them"): companies **hiring** for a title (where, at least N open jobs, posted in the last 7/30/90/180 days), **headcount growth** over 6/12/24 months, **lookalike companies** (up to 5 websites; 1 Apollo credit each unless the company is in Commercial with its Apollo id), **technologies** used (any / all / none), leave out people's or companies' locations, past titles and company websites, NAICS/SIC codes, and a person's name. **"Leave out companies already in Commercial"** is ticked by default.
- **Buying intent is not available through Apollo's API** (no filter or score is documented for API searches; checked 2026-12-23). The window says so: filter by intent in Apollo and use Import CSV.

`includes/crm_find.php`, `includes/apollo.php`, `includes/crm_jobs.php`, `commercial_api.php`, `assets/commercial.js`, `assets/commercial.css`.

## 2026-12-23 — Commercial: company edits reach the leads sheet at once *(no migration)*

David changed a company's name in Commercial and the sheet still showed the old one: edits made in a company's window, and status moves, waited for the background sync (up to 10 minutes). They now sync as soon as they are saved, like the person detail already did. `assets/commercial.js`.

## 2026-12-23 — Review viewer: every version's notes in the side panel *(no migration)*

David: "I still only see the latest note linked to the latest version, but not all of the notes". Below the notes on
the version on screen, the viewer now lists the notes of every other version, newest first, each under "Notes on
v02" and so on. A click on one opens that version at its frame. Only the version on screen draws its pins and marks
over the picture. (The ticked **Open notes** list is separate: it follows only notes written after migration 119.)
`assets/review-viewer.js`, `assets/style.css`.

## 2026-12-23 — Prospects v2: one row per person, the sheet's columns, filters *(migration 120)*

From David and Tim's review of the leads tool, 2026-12-23 (David ticked which items to build). Also David: "each lead needs to have their own entries and these should be editable so that if I change or add an email by hand in anima, it should write that down in the spreadsheet too".
- **One row per person, under a thin company line.** The company line shows the type of games, Apollo's revenue estimate, the grade and a link to the website. Each person has their own row and their own tick box: Fill from Apollo, Check jobs, Grade their companies, Copy emails and **Set outreach status** work on just the people ticked.
- **The GAMES tab's columns:** Name, Position, **LinkedIn and email as icons** (coloured when there is one; LinkedIn opens the profile, email copies the address), Priority, **Outreach status in colour** (grey Ready to contact, blue Contacted/Connected, yellow Interested, orange Meeting booked/Opportunity, green Closed deal, red Closed/no fit), Contacted through, **Date of First Lead and Date Last Contacted** (sortable, replacing Last touch and Follow-up, which said "today" for every imported row), Revenue. The phone column is gone from the table.
- **Click a person** to open their detail: name, position, email, LinkedIn, phones, country, city, email status, and the outreach fields with **Other notes** and **Contacted by**. Everything is editable. Saving writes it to their row of the sheet at once.
- **Closed/no fit people are hidden** unless the Outreach status filter asks for them. With them shown, **"Check where these N are now"** asks Apollo whether they moved to another company (about 1 credit each).
- **New filters on Prospects:** Outreach status, Priority, Country, Revenue (bands) and Website.
- **Find leads** now says which filter to drop when nobody matches ("Without the keywords → 1,240 people", click to apply), and Claude leaves keywords empty unless they are really needed. The AAA marketing-director search found nobody because of the keyword.
- The sheet sync carries Priority, Outreach status, Contacted through, the two dates, Other Notes and Contacted by both ways.

Migration 120 (`crm_row_fields`). `includes/crm_facts.php`, `includes/crm_sheet.php`, `includes/crm_find.php`, `includes/crm.php`, `commercial_api.php`, `commercial.php`, `assets/commercial.js`, `assets/commercial.css`.

## 2026-12-23 — Reviews cards: "All notes on this shot" *(no migration)*

David: "let's just add it to the one below and put a text before it like All notes on this shot". The 💬 count on the
card's picture is gone; the line under the title now lists the notes of every version, the one shown included, and
each still opens the viewer on that version. The version tag on the picture now sits on a dark, solid
capsule so it reads on light frames ("can we obscure the capsule BG?"). And the review viewer shows the uploader's
**What changed** for the version on screen at the top of its side panel ("so it's easier for the supervisors and
director"). `review.php`, `assets/review-viewer.js`, `assets/style.css`.

## 2026-12-23 — Find leads: search Apollo from Commercial *(no migration)*

David: "Where can I prompt a new query for claude in anima, so it goes to apollo and filters some options there for us? If they look good we can enrich them, export them and append them to the current system/spreadsheet", and "this will not replace the export/import from a CSV, this is an additional feature".
- **Find leads** button beside Import CSV. Describe the people in a sentence and **Suggest filters with Claude** turns it into Apollo's filters: titles, seniority, company size, where people and companies are, keywords, specific companies. They show before anything runs and can be changed, or typed by hand without Claude.
- **Search Apollo** lists 25 people a page with title, company and whether Apollo has their email. People already in Commercial are greyed out, and companies already there are marked. The search uses no Apollo credits. Apollo masks surnames and gives no emails until a person is filled.
- **Add to Prospects** puts the ticked people under their company (found by name, or new), as Contacted. "Fill names & emails from Apollo" (ticked by default, about 1 credit each) brings their real name, email and LinkedIn, and now also the company's website, size, industry and location where Commercial had none. "Grade new companies with Claude" queues grading. The sheet sync then appends them to the GAMES tab.
- Claude's cost for writing filters (about a cent each) counts towards the monthly Claude cap.

`includes/crm_find.php` (new), `includes/apollo.php` (lists sent as Apollo reads them), `includes/crm_jobs.php`, `commercial_api.php`, `commercial.php`, `assets/commercial.js`, `assets/commercial.css`.


## 2026-12-23 — Review notes are followed until they are addressed *(migration 119)*

**Asked by David:** "We're also having the issue of following up with the notes and making sure those have been
addressed". Every review note written from now on is followed until the director approves the task.

- **Send for review** (artist, or anyone uploading for them) first shows a pop-up with every open note on the task,
  from **any** version, each tagged v01 / v02 with its frame. Each must be ticked **Done**; until then the pop-up's
  Send for review stays off and says how many are left. The server refuses an upload with a note unticked too.
  Each tick records the uploader's initials and date.
- **Open notes** sits at the top of the Versions tab and beside the picture in the review viewer: every open note,
  its version tag, the artist's ✓ with initials and the supervisor's ✓ with initials. Click one in the viewer to go
  to its version and frame. Supervisors, Production and admins get **Confirm** and **Reopen** on each; Reopen clears
  both ticks and puts the note back on the artist's next upload.
- **Approve at Pending review** with notes not confirmed warns "N notes are not marked as done by you yet. If you
  continue and approve, all of them will be marked as done", in the viewer and on the Reviews cards. Continuing
  confirms them. **Retake** hands unconfirmed notes back to the artist.
- **Approve at Pending approval** (the director) closes every note; closed notes show on no later version.
- **Only notes written after migration 119 runs are followed**; older notes never block an upload. Until it runs,
  versions and notes work as before.

`includes/note_checks.php` (new), `includes/board.php`, `board_version.php`, `includes/review.php`, `review.php`,
`includes/auth.php`, `assets/board-screen.js`, `assets/review-viewer.js`, `assets/style.css`.

## 2026-12-23 — Commercial's tables keep their headings in view *(no migration)*

David: "let's get a sticky header here". With 151 companies and 229 contacts in Prospects, the column headings stay pinned while scrolling: each Commercial table scrolls inside 78% of the window, the same as Spell's tables. Short tables look as before. `assets/commercial.css`.

## 2026-12-23 — The leads sheet sync reads the GAMES tab as it is *(no migration)*

David's main list is the GAMES tab of the outreach sheet, with its own headings. The sync now recognises them (Company, Name, Position, Contact Linkedin, Contact Email, Type of games, Company website, Company main phone, Email status (Apollo), Employees and Annual revenue (Apollo est.), City, Country) as well as Apollo's, and leaves the studio's own columns (Priority, Outreach status, Contacted through/by, dates, notes, CLAUDE NOTES) alone. A row with only a company becomes a Prospect with no contacts (Anima ID `L…`), and a name typed into it later becomes its first contact. A Phone column is added so Apollo's numbers show in the sheet. When the sheet isn't connected, Commercial now says why on screen rather than in a tooltip. `includes/crm_sheet.php`, `assets/commercial.js`, `docs/LEADS_SETUP.md`.

## 2026-12-23 — Review viewer: compare two versions side by side, and Franky's info over the picture *(no migration)*

**Asked by David:** "for the review preview screen we need a couple of extra features: Let's have a way to see and
compare side by side versions by picking them in a selector and putting them side by side. Include the frame count,
task and status the same way you did on the franky display".

- **⇆ Compare** by the version picker (or press **C**; **Esc** leaves it). The picture splits in two, each side with its
  own version picker; it starts with the version you are on and the one before it. The left side is always the one
  being **reviewed**: the pen, pins, review box, notes and Approve / Retake are about it. The right side is
  **view only**.
- **One set of play controls drives both**, frame by frame: play, pause, step, scrub, speed, loop. When one film is
  shorter it waits on its last frame and says "ended, holding". A still next to a film works. Sound comes from one
  side only. Zooming and panning move both sides together.
- The second film is only loaded while Compare is on. Side by side on a computer and a phone held sideways, one above
  the other on a phone held upright (full screen gives them the most room).
- **The info overlay from Franky**, top-left over the picture: shot, Department and version; the frame; the task's
  status with the date it last changed. Hide it with **ⓘ** or **I** (remembered on that computer). In Compare each side
  shows its own version and frame; the status is the task's, so it shows once, on the side being reviewed. It is never
  part of a drawing or a pin.
- `assets/review-viewer.js`, `assets/style.css` (Franky's overlay style moved here from `assets/franky.css`, so both
  share it), `includes/board.php` (`board_viewer_info_html()`).

## 2026-12-22 — Commercial: Apollo leads, the leads sheet both ways, Claude grading, Apollo fill-in and job checks *(migration 118)*

David: "We go to apollo, create a list or filters, export and get a CSV ... It appends it to the spreadsheet but it also displays all the same leads in commercial ... We can either modify the spreadsheet or the data from the Commercial tab, they should sync", then grade the leads with Claude, fill missing phones and emails from Apollo, and check who has changed company.
- **Apollo exports import as they are.** Apollo's columns are recognised by themselves: company size, revenue, funding, LinkedIn, seniority, email status, and the work, mobile and office phones. Each company lands in Prospects as Contacted. Re-importing a fresh export fills blank fields on people already saved and changes nothing typed.
- **Prospects shows more:** a grade square (A–D) per company, its size, funding and intent as chips, Claude's one-line reason, a LinkedIn link and a verified-email tick per person. There is a Grade filter.
- **The leads Google Sheet syncs both ways** every 10 minutes, after every import, and on Sync now. Rows are matched by an Anima ID column. When the same cell changed on both sides, the sheet wins and the lead's activity keeps Anima's value. A new row typed in the sheet becomes a Prospect. A row deleted in the sheet deletes nothing in Anima.
- **Grade with Claude**, for the selection or a single lead. Claude searches the web and grades the company on size, budget, current projects and buying intent. Each grade comes with its sources, what the company is working on, who to reach, and openers for a first message. These are shown in a Research section of the lead. Nothing is sent to anyone.
- **Fill from Apollo** fills missing emails, phones and LinkedIn; mobiles are optional (they cost more credits). **Check jobs** marks each person "Still there" or "Moved → New company", with **Add there**, which adds them at the new company and fills their new email.
- The work runs in the background (`cron_crm.php`, every 2 minutes), with monthly caps on Claude spend and Apollo credits. A strip under the filters shows the queue, this month's spend and the sheet's last sync.

Needs migration 118, the Google Sheet converted from Excel and shared with the service account, `apollo_api_key` and `crm_leads_sheet` in config.php, and the cron job: `docs/LEADS_SETUP.md`. `includes/crm_facts.php`, `crm_sheet.php`, `crm_research.php`, `crm_jobs.php`, `apollo.php`, `cron_crm.php`, `commercial_api.php`, `assets/commercial.js`, `assets/commercial.css`; `includes/google_sheets.php` (signs in without the Spell backup being set up).

## 2026-12-18 — Films shorter or longer than the breakdown: Franky flags them, uploads refuse the long ones *(no migration)*

David: "The video should play the whole frame duration and for those frames missing we just add the same background when there's no media, and for the longer ones we only reproduce the frame count on the shot breakdown", and "don't allow the new video to be uploaded if it's longer than the system. If it's shorter that's fine, we'll notice in the franky".
- **Franky plays every shot at its breakdown length.** A film that is too short plays to its end, then the grey card fills the frames it lacks ("SH030 · 6 frames short of the breakdown"). A film that is too long is cut at the shot's last frame. Frame stepping, dragging and the video export follow the same rule.
- **Flags on the timeline:** each clip whose film differs shows by how much, **−6f** or **+12f**. Short ones also get a **thick orange frame**. The overlay adds "film 6f short".
- **Uploads:** a film longer than the shot's frame count is refused. The upload form measures it as soon as it is picked, says by how much it is over, and keeps Send for review off. `board_version.php` also reads the length from the .mp4 itself, using the picture track rather than the sound, for both normal and fragmented MP4s. A shorter film uploads as before. Shots with no frame count, and tasks that are not shots, are not checked.

`assets/franky.js`, `assets/franky.css`, `assets/board-screen.js`, `includes/uploads.php` (`mp4_video_seconds()`, `upload_too_long()`), `includes/board.php`, `board_version.php`.

## 2026-12-17 — Franky: export the timeline as one video *(no migration)*

David: "is it possible you think to export a video of that timeline?", and his choice, "Record in the browser".
- **Export video** beside Franky's controls plays the sequence once from the start and records it as one 1920×1080 file, with sound if it is on: films, stills, and a grey card for each shot with no version yet. The shot, frame and status can be burned in (on by default).
- It downloads as `.mp4` where the browser can write one (Chrome, Edge, Safari), else `.webm`, named like `FCM_Franky_2026-12-17.mp4` (`_saved` when exporting a saved Franky).
- It takes as long as the sequence runs. The tab must stay in front: a hidden tab pauses it, and it carries on when you come back. The player is locked while recording; **Cancel** saves nothing.
- Nothing new for the server: the films stream just as when you press Play. The file is re-compressed, good for watching and sending, not for mastering.

- **Tidier top:** the intro paragraph is gone, and Save sits up beside the Show and Department pickers (David, on a screenshot). The note on "Furthest along (auto)" is now the Department picker's tooltip.

`assets/franky.js`, `assets/franky.css`, `includes/franky_view.php`.

## 2026-12-17 — Franky: save a copy of the timeline, and look back at saved ones *(migration 117)*

David: "let's build a save button, that will save a copy of the timeline with those versions, status and so on through time ... we could be able to take a look at previous frankies".
- **Save this Franky** (with an optional name, e.g. "Before the client call") keeps the show's timeline as it is now, for the Department and episode on screen. For each shot it keeps the version that plays, its Department, its length, and its status with the date that status last changed. The copy is rebuilt on the server, never taken from the browser.
- **Saved Frankies** lists a show's saves, newest first: date, name, who saved it and which Department.
- **Opening a save** plays exactly those versions with those statuses, under a banner saying it is a saved copy, with **Back to now**. A version deleted since shows as "could not be played" and the rest plays.
- **Deleting a save:** whoever saved it, or an admin.

The files are not copied: a save points at the versions, which stay on the server, and `attachment.php` still checks the show. Until migration 117 runs, Franky works as before and the Save button's place says it needs the update. `migrations/117_franky_saves.sql`, `includes/franky.php`, `includes/franky_view.php`, `review.php`, `includes/auth.php` (Save and Delete on the supervisors' allow-list).

## 2026-12-17 — Franky: status colours on the timeline *(no migration)*

Each clip on Franky's timeline now has a bar in its status's colour, between the picture and the label (David: "I still don't see the colored bars per status in the timeline"). The colours are the show's own, from the Statuses screen, and a status without a colour is grey. The status is the one the overlay shows: the task whose version plays, or the picked Department's task for a gap. A gap in "Furthest along (auto)" has no task, so it has no bar. Hovering a clip names its status. `assets/franky.js`, `assets/franky.css`.

## 2026-12-17 — Franky: timecode and frames, for the sequence and for the shot *(no migration)*

On Reviews → Franky, the readout beside the controls is now two groups split by a line (David: "let's also add total frame count and then a division for time code and frame count per shot"). **The whole sequence:** shot n / all shots, timecode now / total, and frame now / total frames, e.g. "1 / 41 · 00:00:00:18 / 00:00:48:22 · fr 19 / 1,174". The total counts every shot's frames, gaps included. **The shot on screen:** "SH010 · 00:00:00:18 / 00:00:02:05 · fr 19 / 54". Timecode is the editorial HH:MM:SS:FF at the show's fps. Frames count from 1, as in the review viewer, so frame 1 is 00:00:00:00. On a phone, the shot's group wraps under the sequence's. `assets/franky.js`, `assets/franky.css`, `includes/franky_view.php`.

## 2026-12-17 — Franky: shot, frame and status over the picture *(no migration)*

On Reviews → Franky, an overlay in the corner of the picture (David: "can we add as an overlay the Shot, the frame counter, status and last status change date?") shows the shot and the version playing, the frame within the shot ("frame 12 / 48"), and the status of that task with the date it last changed ("Approved · changed 14 Dec 2026"). The date comes from the status-change log. A task with no logged change shows the date it was last updated instead, worded "updated" so it is not mistaken for a status change. A gap shows its status when one Department is picked. The ⓘ button or the **I** key hides the overlay, and the choice is remembered. Two more queries per page; if they fail, the timeline still plays without statuses. `includes/franky.php` (`franky_statuses()`), `assets/franky.js`, `assets/franky.css`, `includes/franky_view.php`.

## 2026-12-17 — Franky: frame by frame, and a playhead you can drag *(no migration)*

On Reviews → Franky (David: "could you add a frame by frame controls and be able to pass frames with the arrows?" and "is it possible to move the slider?"). **◂ 1f** and **1f ▸** either side of Play step one frame at the show's fps, and so do the **← →** keys (**Shift + ← →** now moves a whole shot). Stepping past a shot's last frame goes on to the next shot's first, and back from the first to the previous shot's last. The readout shows the frame within the shot ("frame 12 / 48"). **The playhead can be moved by hand.** With a mouse, press and drag anywhere on the timeline and the picture follows. On a phone, drag the playhead by its round knob (a finger elsewhere still scrolls the strip), or tap a clip to jump to that spot. If it was playing, it carries on after the drag. `assets/franky.js`, `assets/franky.css`, `includes/franky_view.php`.

## 2026-12-17 — Reviews: Franky, the show's shots back to back on a timeline *(no migration)*

A fourth tab on Reviews, **Franky**, after Approved (David: "a 'timeline' like in an editorial software where we can see one shot after the other in chronological order"). For everyone who sees Reviews. Pick a show from the ones you can see; the last one picked comes back. Pick a Department, or **Furthest along (auto)**: each shot's newest film from the furthest Department that has one, and a still if there is no film. On a show with several episodes, an Episode picker appears. The shots play one after another in shot order (SH010, SH020 … SH100, a natural sort within each episode), with the next film already loading, so the cuts are near-seamless. Under the player, a timeline strip has one clip per shot, as wide as its frames ÷ fps from the Shots tab, labelled with the shot, the Department and the version. A shot with nothing up yet is a grey gap of its planned length, "no version yet". A still holds for the shot's length. A film that will not load becomes a card, and the sequence carries on. The controls are play/pause, previous/next shot, loop, sound, full screen (the review viewer's way, sideways on a phone) and **Review this shot**, which opens the current shot's version in the review viewer. Keys: space, ← →, L, M, F. The playlist is in the page, so there are no extra requests and no polling. At most two films stream at once, and the strip's small pictures are taken one or two at a time as they scroll into view; each film is let go once its picture is taken. `review.php`, `includes/franky.php`, `includes/franky_view.php`, `assets/franky.js`, `assets/franky.css`.

`attachment.php` already answered Range requests (video seeking). It now also lets go of the session before sending a file, so a person's second film, a thumbnail or the bell no longer waits for the first film to finish, each wait holding one of the host's ten PHP processes. Two Range cases now follow the HTTP rules: "the last N bytes" (`bytes=-N`) and an end past the file.

## 2026-12-17 — Studio Tasks: the due date is editable, and Snooze is labelled *(no migration)*

David couldn't pick today as a card's due date on Studio Tasks: the only date box on the row was Snooze, which only takes a future day. The due date is now its own date box (saves on pick, empty it to clear it), as on My tasks, and the Snooze box below it says "Snooze until". Editors and admins only. `alltasks.php`.

## 2026-12-17 — Studio Tasks: thumbnail previews *(no migration)*

Studio Tasks rows show a small preview (64×36) after the Ref (David: "can we also include a thumbnail preview in the studio task tab for all the ones that applies?"). A production task shows its own newest picture or film. Without one, it shows its shot's or asset's picture by the same rule the breakdown uses: the furthest Department's newest version, else a shot's hand-added picture. That rule is now one shared function. A card shows its first image attachment. Rows with nothing keep an empty box, so the rows stay lined up. A picture opens in the zoom, and a film opens in a new tab. The previews are read in three batched queries per page. Pictures load lazily, and films load only when their row scrolls into view, which spares the server's ten-process limit. `alltasks.php`, `item_thumbs()` / `task_thumbs()` in `includes/breakdown.php`, `ticket_first_images()` in `includes/tickets.php`.
## 2026-12-17 — Files open only for people who can see their show *(no migration)*

`attachment.php`, the one route to every uploaded file, used to hand any file to anyone signed in, so a freelancer on one show could fetch another show's versions by changing the number in the address. Each file is now checked against the same rule as the page that shows it: a **version, shot picture or brief file** needs the show (staffed on it, the person's own task, or the Studio); a **card or task-comment file** needs the card to be openable (as `ticket.php`: their show, an unfiled card, a card assigned to them, or the Studio); a **bug screenshot** stays with admins and whoever filed it. Admins and Production see everything; whoever put a file up can always fetch it back. A refusal is a 403 with one plain sentence. `attachment.php`.

## 2026-12-17 — Tasks board: "Owner" is now "Assignee" *(no migration)*

On a show's Tasks board, the filter and the New / Edit card dialogs say **Assignee** instead of Owner (David: "change owner in this context and change it for assignee"). Wording only. `tasks.php`.

## 2026-12-17 — Reviews: tick cards and download them as one zip *(no migration)*

Every card on Reviews (all three tabs) has a tick box over its picture. **Select all** ticks the cards on screen, so the show, department and sort already picked decide what it takes; **Download N selected** sends the latest version of each ticked card as **one zip**, named like `FCM_CH-Layout_2026-12-17.zip`, with files named like `FCM_SH100_CH-Layout_v05.png` (videos included). David: "a selection box and a download all button so it downloads automatically all images selected in their last versions". Only files from shows the person reviews; at most 200 files or 500 MB at once; a file missing from the server is listed in `_missing.txt` inside the zip. Needs PHP's zip extension on the host, and says so if it is off. `review.php`, new `review_zip.php`, `includes/auth.php` (supervisors may use it), `includes/features.php`, `assets/style.css`.

## 2026-12-17 — Report a bug moved into the top-right menu *(no migration)*

The floating 🐞 Report a bug button in the bottom-right corner is gone; **🐞 Report a bug** is now in the Admin / More menu, above Tour, and opens the same form (David: "let's move this bug report to the menu above"). Same access switch. The tour's bug step points at the menu. `includes/header.php`, `includes/bugs.php`, `assets/tour.js`.

## 2026-12-17 — My tasks: Snooze has its own column, with lines between the date columns *(no migration)*

In Tasks/Tickets the snooze date box sat unlabelled inside Due, so two date boxes read as one column. It is now its own "Snooze until" column, and a thin vertical line separates Snooze, Finished and Logged from what comes before (David: "let's better differienciate with vertical lines these sections"). `mytasks.php`, `assets/style.css`.

## 2026-12-17 — Studio Tasks: sort by name *(no migration)*

A **Sort** box sits beside Group by on Studio Tasks: Due date (the default), Name A–Z or Name Z–A (David: "let's also add a sort option for the tasks names"). A card sorts by its title. A production task sorts by what the What column says, its Department and then its shot or asset. The order is natural, so SH20 comes before SH100, and capitals don't matter. Rows stay in their show's (or person's) band and are sorted inside it. The choice is kept in the page address and remembered with the filters. `alltasks.php`.

## 2026-12-17 — Studio Tasks: the tabs and From / To go by the due date only *(no migration)*

Today, Upcoming, Overdue and the From / To boxes now look only at the **Due** column (David: "the criteria for filtering in the studio tasks should be the due date and only show all those tasks which comply with the filter in the due date column"). Today is due today, Upcoming is due later, and Overdue is due before today and not finished. From / To keep rows whose due date falls between them. Before, a production task whose schedule ran across today, or any task being worked, also counted as Today's. In the Finished view the column shows the finished date, so that date is what is filtered. Rows with no due date appear only under All, and the line above the table counts them. `alltasks.php`.

## 2026-12-17 — Studio Tasks is a button in the top bar *(no migration)*

Studio Tasks moved out of the Admin menu to its own button between Realm and My tasks (David: "let's move this from the menu to the main screen"). Same access switch as before. `includes/header.php`.

## 2026-12-16 — An 8 am email to artists who did not log the day before *(migration 116, a cron job)*

- Every working morning at **8 am Pacific**, each active artist with **no time logged on the previous
  working day** gets a short email naming that day, with a button to **My tasks**. Monday checks Friday;
  the day after a studio holiday checks the day before it.
- Nobody is emailed for a day they were off (a day off, PTO or sick day on Bookings), a day they had no
  show, or a day they already logged. One email per person per morning, however often it runs.
- **Pause it** on Users → Access by role: switch **Log reminder email** off for Artist. It starts on for
  Artists only; admins are never emailed.
- Needs **migration 116** and a cPanel cron job, set up once:
  `0 * * * * /usr/local/bin/php /home/ACCOUNT/public_html/cron_log_reminders.php >/dev/null 2>&1`
  (hourly; it works out Pacific time itself and only sends between 8 am and noon).
## 2026-12-16 — Studio Tasks: group by Project or by Assignee *(no migration)*

A **Group by: Project | Assignee** switch sits beside the Studio Tasks filters (David: "in the studio task view, let's make a new feature to toggle the grouping by project or by assignee"). Project is the default and is unchanged. **Assignee** shows one band per person, A–Z, with "Unassigned" last. Within a band, rows are soonest first, and each row keeps its show's colour stripe. Work with several people on it appears under **each** of them, marked *shared*. Each band's count says how many of its rows are shared, and a note above the table says the bands add up to more than the total. The choice stays in the page address with the filters, so it is remembered like them. Tabs, filters, Logged, status, project, due date and Snooze work in both modes. `alltasks.php`.

## 2026-12-16 — Spell: a new task status, "Change of scope" *(migration 115)*

David: "add a new task status in spell called 'Change of scope'". Migration 115 adds it to every show and to the template for new shows. It counts as not finished (the task stays on the plan), is not blocked, shows as a Board column, and is pink. Each show can rename, recolour or change it on the Statuses screen. `migrations/115_status_change_of_scope.sql`.

## 2026-12-16 — Review viewer: full screen, and a proper landscape view on a phone *(no migration)*

**Asked by David (on his iPhone):** "can we make the preview to have a full screen option and able to rotate in landscape mode?"

- **A ⛶ Full screen button** in the viewer's top bar (or press **F**): only the picture and its play controls are left, on
  black, filling the screen. Out with the **✕**, **Esc**, **F** or the browser's own exit. On a computer and Android the
  browser's bars go too; iPhone Safari does not allow that for a page, so there it fills everything below Safari's bar.
  On Android it also tries to hold the screen sideways while in full screen.
- **Turn the phone sideways** and the viewer lays itself out for it: the picture on the left as big as the screen
  allows, the play controls in one strip under it, and the review box with Approve / Retake in a column on the right.
- Drawings and pins stay on the right spot through full screen and turning. Computers look the same as before, apart
  from the new button. `assets/review-viewer.js`, `assets/style.css`.

## 2026-12-16 — Timer capsule: tidier layout, and My tasks opens your open tasks *(no migration)*

**Asked by David** on the first live version: "let's better align these and when you hit my tasks let's
display a pop up listing all the open tasks".

- **Aligned:** the title and the clock sit on the left, and a long title is cut with "…" before the buttons.
  Stop, My tasks and – now sit on one line at the same height, on desktop and on a phone.
- **My tasks opens a list over the page** instead of leaving it. The list shows your open Tasks/Tickets and
  Production tasks, each with ref, title, show and due date (red when late), and links to the task. The one
  being timed is marked. **▶ Focus** on any other row switches the timer to that row, through the same
  server path as My tasks, which stops and logs the running timer first. "Go to My tasks" is at the bottom.
  Close it with Esc, a click outside, or ×.
- **Loaded only when you press the button:** one request each time, and nothing in the background.

## 2026-12-16 — Realm: Close works again on profiles and other windows *(no migration)*

Close on a profile (and on the chest, the camp windows and other Realm windows) did nothing: the message-actions script took every Close click and only closed its own forward/delete/saved window. It now handles only Close inside that window. `assets/realm_msgact.js`.

## 2026-12-16 — Floating timer capsule on every page *(no migration)*

**Asked by David:** "once you hit focus time on any task, let's have a floating capsule you can move around
where you can see how much time has passed, add the option to leave the clock running and include a button
to take you back to my tasks".

- **While a timer runs, a small capsule floats on every Anima page** (bottom-left at first, clear of Report a
  bug): what it is on (e.g. "FCM-56 · Test full pipeline", "Meetings"), the time passed, ticking, and for a
  pomodoro which block it is ("Focus 2 of 4 · 12:26 left") or the break.
- **Drag it anywhere**, with the mouse or a finger. Where you leave it is remembered on that computer, and it
  stays inside the window when the window shrinks.
- **Stop** logs the time exactly like Stop on My tasks (same server code) and keeps you on the page you were on.
  **–** hides it to a small tab with just the clock, which keeps running; tap it to open it again.
  **My tasks** goes back to My tasks and brings the timed row into view.
- **No extra load on the server:** it is read with the page (one query) and ticks in the browser; it never
  asks the server anything in the background. A focus block that ran out while you were on another page is
  logged the next time any page opens, as My tasks already did.

## 2026-12-16 — A Google Sheet copy of Spell for when Anima is down *(migration 114)*

**Asked by David** after a morning he could not open Anima: a spreadsheet, especially for Spell, updated hourly.

- **Every hour** a cPanel cron job (`cron_sheet_backup.php`) copies Spell into one Google Sheet: a tab per show,
  a row per task with phase, group, shot or asset, shot status, department, status, assignee, latest version,
  due date, frames, notes and link, and "Last updated …" at the top. Status and Assignee have dropdowns; every
  other column is grey and warns if typed in. A "Read me" tab explains the rules.
- **Edits come back only when Production approves them**, on the new **Sheet backup** screen (menu, Production
  only): every changed Status or Assignee is listed (e.g. SH040 Comp: In progress → Pending review), changes
  also made in Anima since the copy are flagged **Both changed**, and only ticked ones are applied. They are
  saved through Spell's own save, so history and bells behave normally.
- **The hourly copy never overwrites unreviewed edits:** a tab with changes waiting is left alone and says so,
  and the menu shows a count. **Finish review** rewrites the tab and the hourly copy carries on.
- Set-up (Google service account, Drive folder, key on the server, config, cron) is in `docs/SHEET_BACKUP.md`.
- Spell's status and assignee saving moved into `includes/board_write.php`, unchanged, so both screens share it
  (Episodes Departments and task subscribers included).

## 2026-12-15 — Financial summary: a "Cost by department" title on the department table *(no migration)*

The department table on Finance management → Overview now has the heading **Cost by department** (David, marking it on a screenshot). `includes/step_variance.php`.

## 2026-12-15 — Financial summary: the Final balance explanation is gone *(no migration)*

The paragraph under the Final balance cards ("Final balance is the approved production budget less what the show has actually cost…") is removed (David: "delete this text"). `finance_project.php`.

## 2026-12-15 — Financial summary: a "Paid invoices" card *(no migration)*

- David: "include a card stating all the paid invoices and the amount". A third card beside the two
  final balances: "Paid invoices · 14 invoices paid · 23,335.00 USD", the same paid total and count
  the Invoiced bar shows. Clicking it opens the Invoices tab. The three cards share one row and
  stack on a narrow screen.

## 2026-12-15 — Finance Overview: the forecast bar is orange *(no migration)*

- David: "let's change the color on one of these so there's no confusion". "Committed so far" (the
  Forecast at the actual pace bar) was lavender and read as the violet of "other"; it is now orange,
  with "still to come" a pale orange, in the bar, the key and the lists.

## 2026-12-15 — Saved counts only once everyone on the department has invoiced *(no migration)*

- David's finance table, item 4. A department under its plan is counted in "Saved" only once every
  real person with a planned cost on it has sent an invoice for it (slots excluded). Until then the
  card names it: "Not counted until everyone has invoiced: Comp." There is no "won't invoice"
  marker yet, so someone who will never invoice keeps their department pending.

## 2026-12-15 — Finance Overview: Budget result, Financial summary, clearer header *(no migration)*

- David's finance wording table, items 1-3 and 5. The project name in the header is bigger and no
  longer cut off, with a single status badge ("Wrapped", not "· wrap" and "wrapped").
  "Is the money on track · every department against its own plan…" is now **Budget result**, with
  the show's result on one line under it ("Over budget by $8,875.00" / "Under budget by …"). The
  red card says "6 departments over plan: +$10,964.98" (no more "Over budget already", which read
  as the show's total) and clicking it jumps to the department table. "The money" is now
  **Financial summary**.

## 2026-12-15 — My tasks: change a card's due date where it is shown *(no migration)*

On My tasks the **Due** cell of each open card is now a date box (David: "add the due date inline in my tasks"). Pick a day and it saves; empty it and the due date is cleared. The change is written into the card's thread, in the same words the card page uses. It is for Production and admins on cards assigned to them, the same rule as Snooze and the card page; others see the date as text. `mytasks.php`, `set_ticket_due_date()` in `includes/tickets.php`.

## 2026-12-15 — Studio Tasks: grouped by show, under each show's colour *(no migration)*

Studio Tasks now groups its rows by show (David: "can we divide with a project's color line each one of them vs the global tasks and tickets?"). The Studio's own tasks and tickets, the global work, come first. Each show follows in A–Z order, then cards with no project yet. Each group opens with a line in the show's colour, giving its code, name and how many rows it has in this view. A thin stripe of the same colour runs down the left of every row. Within a show, rows keep the view's order, soonest first. The column headings no longer sort, because sorting would pull rows out of their groups. `alltasks.php`.

## 2026-12-15 — My tasks: Logged total on tasks and tickets *(no migration)*

The Tasks/Tickets list on My tasks has a **Logged** column: the total time logged on each card by everybody, as the Production tasks list already showed for its rows (David: "add the total sum of time logged per task in my tasks and studio tasks view"). `logged_by_ticket()` in `includes/timelog.php`. Studio Tasks has the same column since its overview rebuild.

## 2026-12-15 — Studio Tasks is the global overview of work *(no migration)*

Studio Tasks now shows **all the work across every show** (David: "let's make studio tasks the global overview page where we can see, filter and check today, future and past tasks being work globally"; STUDIO-123). Beside the cards it lists **production tasks**: one Department's work on one shot or asset, with its show, artist(s), status and start / due dates from the schedule. A task not on the schedule uses its Department's deadline. Only work someone is on or that is on the calendar is listed. At the top are **Today** (due or scheduled today, or being worked), **Upcoming**, **Overdue** and **All**, each with a count, plus **Finished** when "include finished work" is on. The page opens on Today. Filters for kind, show, owner / artist, Department, status, priority and a From / To date apply to every view. Each is pick-several with Include / Exclude, and the last choice is remembered on each computer. A line under the views counts the work per show. Finished work goes back 30 days unless dates are picked; a production task keeps no finished date, so it shows when it last changed. A **Logged** column gives the total time everybody has logged on each row (David: "can we add the total sum of time logged per task in my tasks and studio tasks view?"). The table is drawn 100 rows a page. Production tasks are read-only here and are changed on Spell or My tasks. `alltasks.php`.

## 2026-12-15 — Read a transcript: a Due date column *(no migration)*

The action items read out of a meeting now have a **Due** column (David: "let's also add a due date column in this view"). The reader fills it in when the meeting says when ("by Friday" becomes the date, counted from the day it is read) and leaves it empty otherwise; pick or change any date before creating. The cards are created with that due date, and the owner's email shows it. `transcript.php`, `ai_extract_tasks()` in `includes/ai.php`.

## 2026-12-14 — Videos are .mp4 only *(no migration)*

Anima now refuses any video that is not a .mp4: versions, task and ticket attachments, comments, briefs and bug reports (David: "they should be in .mp4 extension, if they're not a warning should trigger and no video should be able to be uploaded"). Picking, dropping or pasting a .mov (or .webm, .avi, .mkv…) shows a warning and nothing is sent (`assets/upload-guard.js`, on every page); the server refuses the same files whatever sends them (`accept_upload()` in `includes/uploads.php`, where 'mov' and 'webm' left the allowed list). Videos already uploaded are untouched.

## 2026-12-14 — Expense projection: rates per day or per second *(no migration)*

Each rate box on Finance management → Expense projection now has a **day / second** picker beside it, and **Set a rate for many rows** has one too (David: "these departments are supposed to be by the second, why isn't it reflected like that in the expense projection?" then "automatic from the pipeline and a switcher between days and seconds"). Automatic: a row with no rate yet on a Department ticked "seconds" starts on per second, so the first rate typed is saved per second; the bulk bar's default does the same for every ticked row (a person on a mix of seconds and non-seconds Departments keeps their unit). Before, the box saved only the amount and every new slot was per day. A per-second row costs rate × its share of the seconds. Existing rates are not changed. `finance_project.php`.

## 2026-12-14 — Fix: Delete ticked on a long assets list *(no migration)*

On the project's Assets screen, Delete ticked (and Change type, and a row's ✕) did nothing on a long list (David: "delete ticked is not properly working"). Each row posts four fields and the server keeps only the first 1,000, so past about 250 assets the pressed button never arrived and the page fell back to Save and continue; a row cut in half could even lose its type. Now only rows you edited or ticked are sent, and a post that still arrives cut short changes nothing and says so. `includes/wizard/assets.php`, `assets/wizard.js`.

## 2026-12-14 — A Department can apply to Episodes: one task per episode *(migration 113)*

David: "how can I change the animatic to apply for episodes (one animatic per episode)?". **Applies
to** gains a fifth choice, **Episodes**, beside Shots, Assets, Both and The whole project. An Episodes
Department has one task per episode of the show (the episodes are the ones typed on the shots, EP01,
EP02, … in natural order); a show with no episodes gets one task for the whole show. Each task works
like a whole-project one: on Spell it is its own row ("Animatic · EP01") with status, assignee, due
date, versions, notes, comments and subscriptions; Production tracking has a **Per episode** switch
with one row per episode; Reviews, My tasks, Home and the bell name the episode. The plan, the budget
and the expense projection count it as days per episode × episodes, never per shot or second, and the
scheduler places one bar per episode, with a shot that waits on it waiting only for ITS episode. Until
migration 113 runs the choice shows greyed out, "needs migration 113".

To switch the Animatic: Setup → Pipeline, set its **Applies to** to **Episodes**, Save.

## 2026-12-10 — Public holidays in amber on the timelines and Bookings *(no migration)*

David: "a different highlight color in the timelines (per project) and the booking page for those days
that are an official holiday in america". Every day on the studio Calendar (the US holidays of migration
014, and any added there) that falls on a weekday is now an amber column on each project's timeline
(with its day letter in amber), down every row of the Bookings timeline, as an amber day with the
holiday's name on the Bookings calendar, and on the Days off grid (legend: Weekend, Public holiday).
Weekends stay grey.

## 2026-12-10 — PTO violet, Sick days red *(no migration)*

David: "differentiate the sick vs the PTO days in an easy, appealing way". Home's two tiles take the
Bookings calendar's colours (🌴 violet PTO, 🤒 red sick) with a bar of what is used; every day off in
the list has a matching chip and coloured edge (faded, "not counted", before 2027). Bookings colours a
day off by its kind when a request set it, so a sick day saved as "Flu" is red there too.

## 2026-12-10 — Sick days need no approval; PTO is asked 3 weeks ahead *(no migration)*

- **Sick days** (salaried people): choosing Sick day on Home saves it at once, no approval; the reason
  is required, and Production and admins are told by bell and email with it (David: "change the
  behavior to be automatically added, stating the reason of the sick day leave").
- **PTO** has to be asked at least **21 days** before its first day (David: "at the very least 3 weeks
  previous to those dates"); an earlier start is refused with the earliest allowed date. The form
  will not offer earlier dates. An admin can change the 21 with the allowance on Bookings → Days off.
  Production entering days off directly on Bookings follows neither rule.

## 2026-12-10 — Finance Overview: the Saved card shows one total *(no migration)*

- David: "don't describe how much was saved per department, just one total figure". The card reads
  "Saved 2,000.00 USD — Color Script, BG Layout finished under their plan."

## 2026-12-10 — Finance Overview: a "Saved" card beside the verdict *(no migration)*

- David: "another card on the side of that one to list (the same way of the over budget) those
  departments where we saved money and how much we saved on those". Green when there are savings:
  "Saved 2,000.00 USD — Color Script 1,200.00 USD, BG Layout 800.00 USD less than planned." Grey
  otherwise. The same savings the reserve counts: finished departments under their plan with all their
  work invoiced; one still waiting for an invoice is not listed yet.

## 2026-12-10 — Finance Overview: a shorter "over budget" sentence *(no migration)*

- David: commas instead of "and" between the departments, end at "more than planned.", and drop
  "That is more than the … reserve: the show needs more money or a cut."

## 2026-12-10 — Cashflow: edit money in, see what a total adds up, totals under Coming up *(no migration)*

- David: "let's make these editable with a pencil on a side or with a textbox that only receives numbers
  as input". Each month's Money in has a pencil; the box takes numbers only. The figure is the month's
  total: it records, changes or removes that month's one entry. A month with several entries says so and
  is changed in the Money in list.
- "In the total out column, make it clickable to display the invoices and fixed costs that are summing
  the whole amount. Same for the paid invoices column." Both open a row underneath with the list and its
  total.
- "Let's add a total at the bottom" of Coming up: waiting, expected, and all together.

## 2026-12-09 — My tasks: Show finished, with the date each was finished *(no migration)*

Above Tasks/Tickets, a **Show finished** switch, off by default (David: "include finished and completed tasks here in the filters. They should be off by default"). On, the cards you finished join the list, greyed, with a **Finished** column (the date the card reached its finished status) that the column filters can pick, and "finished from / to" dates narrow them to a stretch. Archived cards count; the latest 300 at most. A finished card is never red for being past its due date. `mytasks.php`, `finished_tickets_for_crew()` in `includes/tickets.php`.

## 2026-12-09 — Studio finances: a Cashflow tab *(finance_install_21)*

- David: "a new tab in the studio finances with a basic cashflow to see what was paid per month, when a
  new payment was made and how are we looking with the cash flow". Studio finances now has two tabs,
  *Shows & studio costs* (the page as it was) and *Cashflow* (`finance.php?tab=cashflow`).
- At the top: cash now, invoices waiting to be paid, next month's fixed costs, and what is left after
  paying both. Then month by month (paid invoices, studio fixed costs, total out, money in, net,
  running balance, a small bar), what is coming up by due date, every payment newest first linking to
  its invoice, the money-in list with its form, and the starting balance.
- Money out is read, never stored: paid invoices by their paid date (a monthly invoice once) and the
  studio fixed costs. Money in and the starting balance are typed, in `cash_receipts` and
  `cash_opening_balance` (finance_install_21). Until that is applied the tab shows money out only.

## 2026-12-09 — Finance Overview: The money between the verdict and the department table *(no migration)*

- David: The money "should be in between the card and the department bars". The Overview now reads:
  "Is the money on track" heading and verdict card, then The money (bars, final balances and the
  note under them), then the sign-off note and the department table.

## 2026-12-09 — Finance Overview: the three tiles leave "Is the money on track" *(no migration)*

- David: "let's delete this whole section". Departments over budget, Overrun expected and Reserve
  left are gone, with the colour key above the department table. What is left: the heading, the
  verdict box, the amber sign-off note, Plan at sign-off (once signed off) and the department table.
  The reserve and overrun figures are still worked out, because the verdict's sentence uses them.

## 2026-12-09 — Finance Overview: "Is the money on track" at the top *(no migration)*

- David: "let's move this bar to the top". The whole "Is the money on track" section (heading,
  verdict, the sign-off note, the three boxes and the department table) now opens the Overview tab,
  directly under the tabs and above The money. Nothing else changed order.

## 2026-12-09 — PTO and Sick days for salaried people *(migration 112)*

Every salaried person (the Salaried tick on Users) has **15 PTO days and 10 sick days a year**,
counted in working days from **1 January 2027** and reset every 1 January (David: "let's leave the
ones that are as they are, and starting Jan 1st start counting again"). Weekends and the studio
Calendar's public holidays never count.
- **Home:** Request days off asks **PTO or Sick day**. Your days off shows the two balances (left,
  used, waiting, carried over) and every day off this year with what it counted as and when. Until
  1 January 2027 the tiles show 2027's balances (15 / 10, less any 2027 days already approved).
- **Bookings → Days off:** each request shows the person's balance and "over by N" when it goes over.
  Going over is a warning, never a block. Any day off on Bookings counts: "Sick" is a sick day,
  "Course" counts as neither, the rest is PTO. An admin can change the 15 / 10 / 3 there.
- **1 December:** salaried people with PTO left get a bell and an email (once a year, from the
  15-minute cron run) and can ask on Home, until 31 December, to carry **up to 3 PTO days** into the
  next year. Production approves it on Bookings. Sick days never carry over. First notice: 1 Dec 2027.

## 2026-12-09 — Approving a day-off request no longer fails *(no migration, PR #368)*

Tim's Approve on Bookings → Days off stopped with a foreign-key error: the new day off's id was read
after a holiday-calendar query had reset it to 0. `add_crew_absence()` now returns the id itself.

## 2026-12-09 — Reviews: note chips open their version; department filter and sort on every tab *(no migration)*

The "Notes on earlier versions" chips on a Reviews card (v02 💬 1) are now buttons: each opens that version in the review viewer with its notes, scrolled to the newest (David: "make these comments/notes clickable"). And the department chips and the Sort from the Approved tab are now on Supervisor approvals and Pending approvals too (David: "let's add the same filters from the approved tab"). Newest first stays the default, so nothing moves until somebody picks something. `review.php`.

## 2026-12-09 — Finance Overview: bars you can open, a forecast bar, a reserve bar that tells the truth *(no migration)*

- **The money:** hover any piece of a bar to see what it is (amount, share, count); click a row to open
  the list behind its total: budget changes since sign-off, the projection by department plus each
  other expense, every invoice with its status, and the forecast department by department. Works by
  keyboard and on a phone (a tap opens the list). New fourth bar: **Forecast at the actual pace**, solid
  for what is committed so far and lighter for what the pace says is still to come.
- **Is the money on track:** the left box is now just "Departments over budget" and the list, 50%
  bigger. The reserve bar no longer shows green once overruns have used the reserve up; a white mark
  shows where it ran out. Committed so far and the forecast tile left the strip (the forecast is a bar).
- **Other expenses** no longer count in the committed and forecast totals (David: the 4,400 for Art
  Direction will also come in as an invoice). They still count in the expense projection.

## 2026-12-08 — Finance Overview: The money drawn as bars *(no migration)*

- David picked option C of three mock-ups: the row of seven tiles at the top of a project's Finance
  Overview is now three bars on one scale (approved budget, expense projection split into people,
  other and studio, invoiced split into paid and unpaid), with one white mark at the approved budget
  running down all three and anything past it hatched red. Every figure is still there as text beside
  its bar; the two final balances are tiles underneath, amber until final as before.
- Under "Is the money on track", Approved budget, Plan today and Spent so far are gone (David: "the
  same numbers as above"). Committed so far and Forecast at the actual pace stay; Plan at sign-off
  stays once a show is signed off, because then it differs from the expense projection.
- On a phone each bar takes the full width with its name and amount above it.

## 2026-12-08 — Finance: "Expense projection" and "Budget vs Expenses" *(no migration)*

- David: "let's call this expense projection and budget variance Budget vs Expenses". "Current
  forecast cost" is now "Expense projection" and "Budget variance" is now "Budget vs Expenses", on
  the project's money strip, the Finance list, the help text and the projection spreadsheet. Same
  figures. The expenses note also says "invoice", not "bill".

## 2026-12-07 — Artist workload: Total, Done, Open, Overdue, Due dates *(no migration)*

- Wording review W21, W22. The dashboard table (already titled "Artist workload") now has the
  columns Artist, Total, Done, Open, Overdue and Due dates. Done and Overdue are new: Done is total
  less open; Overdue is open with its last scheduled day before today (red when above zero). Every
  number above zero opens its list of tasks, like Total and Open already did. Due dates read
  "Oct 29 → Nov 19".

## 2026-12-07 — Dashboard: "Activity log" *(no migration)*

- Wording review W16–W20. "Status changes" is now "Activity log · 10 changes today" (or "on Fri,
  Nov 20"); the Pre-production / Production / Post-production sub-headings only show when the day
  has more than one of them. Columns From → To. Type reads Approved, Delivered, Retake or a dash,
  and the note under the table explains them in plain words. Source reads "Spell · Renata Ruiz", or
  "Bulk import" (also in a task's history, which said "from the Plaky import").

## 2026-12-07 — Shots table: "Whole project", Total row, status names *(no migration)*

- Wording review W14, W15. A show without episodes has a single "Whole project" row (was "No
  episode"); with several episodes a "Total" row sums them. The status names are now On track / At
  risk / Behind (plus Finished) on the shots table legend, the overall pace card and the Department
  page (they said On target / At risk / Critical, or on track / behind / critical). Legend: "Status
  compares progress to how much of the department's scheduled time has passed."

## 2026-12-07 — Department cards: "Department progress", "Project" tag, whole counts *(no migration)*

- Wording review W9, W10, W12. The dashboard section is titled "Department progress"; a card for a
  department that covers the whole show is tagged "Project"; counts read "18 of 18" and "0 to go"
  (no "1.0" or "0.00" on whole counts). Seconds keep their running time, and the pace figures keep
  their decimals. The Department page's Approved / Waiting / Remaining counts follow the same rule.

## 2026-12-07 — Actual pace measured over the last 5 working days *(no migration)*

- David: "5 working days (past week)". The Actual pace figures (Overall progress card, every
  Department card and page) now compare against the count from 5 working days back, instead of 7
  calendar days back. Labelled "Actual pace, last 5 working days".

## 2026-12-07 — Overall progress and pace cards: clearer labels *(no migration)*

- Wording review W4–W8. Overall progress now reads "145 tasks in total (every shot and asset, in
  every department)" then "Due today." / "1 working day left" / "3 working days left"; the big
  figure says "of tasks approved"; the legend says "Waiting for approval" and "Not delivered yet"
  (now counting what has not been delivered, so the three add up to the total). The cards are
  "Newly approved" / "Newly delivered" with "since Mon, Dec 7, 12:00 AM Pacific", "Pace needed to
  finish on time" and "Actual pace, last 7 days". The Department page uses the same pace labels.

## 2026-12-07 — Dashboard header: today and delivery in words *(no migration)*

- Wording review W1/W2. The dashboard header now reads **"Today: Fri, Nov 20"** (bold, in the
  page's own ink, so it is never mixed up with a deadline) and **"Delivery: Friday, November 20,
  2026"**. Delivery is normal more than 7 days out, yellow with "5 days left" within 7 days, bold
  red "DUE TODAY" on the day, and red "N days late" after it.

## 2026-12-07 — Status changes: no Who column *(no migration)*

- The Who column (the task's assignee) is gone from the dashboard's Status changes list. Source still
  names who changed the status.

## 2026-12-07 — Dashboard: the chart, the headline and the 7-day pace agree *(no migration)*

- **Approved over time** ends on the live count, the same figure Overall progress shows (it ended
  on that morning's count before: 129 against 132 on MSD). Only while the show is active or on hold.
- The once-a-day count now uses Overall progress's own rule: only tasks a Department covers, and
  never more approved than a Department has tasks. Counts already stored are unchanged, so the line
  may step once on the first day of the new count.
- **Real pace, last 7 days** on Overall progress really is the last 7 days (it averaged over the
  whole show), the same window the Department cards use.

## 2026-12-07 — Dashboard: "today" runs midnight to midnight Pacific; Status changes shows the status today *(no migration)*

- Overall progress: **Approved today** and **Delivered today** are counted from the status-change log,
  from 12 am Pacific, with the previous working day beside them and any task sent back today. They
  agree row for row with the Status changes list. A task already approved (Approved → Final) is not
  counted again.
- The once-a-day count behind the chart and the 7-day pace is now where each show stood at midnight
  Pacific: it still runs on the first visit of the day, but winds out whatever changed since
  midnight.
- Status changes: a **Status today** column right of Type (the task's current status), and the Source
  reads **Spell · who changed it** (old Plaky imports still say Plaky import).

## 2026-12-07 — Overall progress: no more "since last reading" *(no migration)*

- The two Overall progress cards that read "Approved since last reading" and "Delivered since last
  reading" now name the day they compare against ("Approved since 2026-12-04"). "Reading" came from
  the Plaky days; everything is live from Spell now and Anima counts once a day on its own. The
  matching "readings" wording on the dashboard chart note and the step page went too.

## 2026-12-03 — My tasks: a status filter on Production tasks *(no migration)*

Beside the Production tasks heading, a Status filter: pick one or more statuses, or switch to Exclude ("everything but Ready for approval"). The count says how many are showing, and the choice is remembered on that computer. Statuses are matched by name, so the same status on two shows is one choice. `mytasks.php`.

## 2026-12-03 — Edit and delete a review note *(no migration)*

A review note now has **Edit** and **Delete** buttons, in the viewer's side bar and on the Versions tab (David: "please add an edit and delete button for the review notes"). Edit is for whoever wrote the note and changes only its text; the drawing, pin and frame stay. Delete is for the writer or an admin and takes the note's drawing, files and replies with it; a note somebody else has replied to can only be deleted by an admin. Anybody newly @named in an edit gets their bell. `board_version.php` (edit_review, delete_review, also on the allow-list in `includes/auth.php`), `includes/board.php`, `assets/review-viewer.js`.

## 2026-12-02 — Artists can set the Link on their own tasks *(no migration)*

On Spell's Link column and in the task's side panel, an artist can now type or change the link of a task they are assigned to (David: "let's allow artists to edit the link column in both context, this and the side bar"). The same rule as their status: only their own tasks, and only the link; notes, dates and assignees stay Production's. `board_api.php` checks both again (`set_text` with `field=link`, plus the task-is-yours check). `spell.php`, `board_task.php`, `includes/auth.php`.

## 2026-12-02 — Read a transcript: a progress bar while it reads *(no migration)*

After **Read it →**, a bar under the button fills while Anthropic reads the meeting, with roughly how many seconds are left (David: "is it possible to add a progress bar when processing the transcripts?"). It is an estimate from the file's size, and says so: the page waits on one answer that reports no progress of its own. It slows near the end instead of claiming to be done; the list of action items replacing the page is the finish. `transcript.php`.

## 2026-12-02 — Edit your own comment *(no migration)*

Each comment and reply on a task in Spell now has an **Edit** button, shown only to the person who wrote it (David: "an edit button for the comments for the people that send that comment"). The text turns into a box with Save and Cancel. Admins can still delete anybody's comment but cannot edit it. Anybody @named for the first time in the new text gets their bell; people already named are not rung again. `board_comment.php` (edit_comment, also on the artist allow-list in `includes/auth.php`), `includes/board.php`, `assets/board-screen.js`.

## 2026-12-02 — The bell opens the comment, not the task's Details *(no migration)*

Clicking a mention, review-note or comment notification now opens the task on its Comments tab, scrolled to that comment and highlighted for a moment, instead of the Details tab (David: "it just takes me to the details page instead of the comments where I was mentioned"). The same link is used by the bell, its pop-up and the email digest. `includes/notify.php` `notify_link()`.

## 2026-12-02 — Task comments: newest at the top *(no migration)*

A task's Comments panel in Spell now lists the newest conversation first and the oldest at the bottom, with the box to write in above the list (David: "show the newest comments on the top of the bar"). A conversation is placed by its latest word, so a new reply brings an old thread back to the top; the replies inside a thread still read oldest first. `includes/board.php` `board_comments_html()`.

## 2026-12-02 — Studio fixed cost: every salaried person's time, at one rate *(no migration)*

- **Logged × rate** on the Studio fixed cost is now the logged days × the show's studio day rate, whatever month
  the time was logged in (2.3 days × 168.25 = 386.98).
- The time counted is **every salaried person's** (the Salaried tick on Users) on any task of the show, **except
  Junior**, who is told apart by his own monthly salary on his person page and is costed on his departments.
- The "whose logged time counts" ticks on Studio finances are gone; the section now lists who counts.

## 2026-12-02 — Studio fixed cost: logged days are never priced at zero *(no migration)*

- Logged days that fall in a month with no fixed costs on Studio finances were priced at nothing, so
  2.3 days read 99.55 instead of about 387. They are now priced at the show's studio day rate, and the
  Studio fixed cost block names the months, so the costs can be added for them.

## 2026-12-01 — A Sign-off status; finishing setup no longer sends a show for sign-off *(migration 111)*

- **Finish setup** in the wizard now just saves: the project stays in **Setup**, fully editable, so people can
  be lined up, rates set and the expense projection checked first. It no longer opens the "Who should sign
  off?" pop-up or shows the "One more step before … goes active" banner.
- A new status, **Sign-off**, sits between Setup and Active on the projects list. Choosing it opens the same
  pop-up as before (who signs off, "I've checked the setup", **Freeze and send**). Sending it freezes the
  project and moves it to Sign-off; **Cancel** leaves it in Setup. It turns **Active by itself** once everybody
  has approved, as before.
- Withdrawing, **Reopen edits**, choosing Setup again, or a signer asking for changes puts it back in Setup,
  unfrozen. A Sign-off project can't be set Active by hand; it stays on the projects list and on every list
  a Setup project appears on.
- Until **migration 111** runs, Sign-off is not offered and a project waiting for sign-off stays in Setup;
  the project page's **Ask for sign-off** button opens the pop-up.

## 2026-12-01 — Studio fixed cost counts leadership's time on every task *(no migration)*

- Logged time on a show's **Studio fixed cost** now counts every hour David, Tim and Renata log on that show,
  on **any task**: Desk time on the show, cards and department tasks. Before, only time outside a department
  counted.
- **Who counts** is still ticked on Studio finances ("whose logged time counts"). While nobody is ticked,
  everyone with the Salaried tick and an administrator login counts, and both Studio finances and the show's
  Studio fixed cost block name who that is. Before, nobody counted until someone was ticked, which is why 8
  hours of Desk time showed nothing.

## 2026-12-01 — Studio fixed cost row: logged and actual *(no migration)*

- The **Studio fixed cost** row at the foot of the people table now fills **Actual days** (leadership's logged
  days on the show), **Logged × rate**, **Actual** and **Difference**. The studio has no invoices: what is
  charged is the time logged, so its Actual is the logged days at the studio day rate.
- **Total projected, people and studio fixed cost** adds them in, so its Logged × rate, Actual and
  Difference cover both.

## 2026-12-01 — My tasks: no empty Production tasks section *(no migration)*

- **Production tasks** only appears on My tasks when something is assigned to you; the empty heading and its
  explanation are gone.

## 2026-12-01 — "Studio fixed cost" on a show's finance page *(no migration)*

- On a show's finance page the studio days' cost is now called **Studio fixed cost** (the block, the row
  at the foot of the people table, its total and the forecast line). The row also shows the **days booked**
  on Dates & headcount, and those days in months. Dates & headcount still books "Studio days".
## 2026-12-01 — My tasks: Tasks/Tickets first *(no migration)*

- My tasks now reads, top to bottom: **Tasks/Tickets** (with Snoozed), Production tasks, **Desk time on a show**,
  **Studio time**, **Recently logged**, and **Mentioned** last.

## 2026-12-01 — Expense projection: tips instead of paragraphs *(no migration)*

- The long explanation under the people table is gone: **Projected, Actual days, Logged × rate, Actual,
  Difference and Done** each have a small **i** beside the header that explains the column on hover.
- The "Laid out like RTC_ExpenseProjection_v01.xlsx" paragraph above the table is removed.
- **Minimum against ideal** moves to the bottom of the Expense projection tab.

## 2026-12-01 — Studio days in the projection's total *(no migration)*

- The people table on a show's finance page now ends with **+ Studio days** and **Total projected, people
  and studio days**, so the studio days' cost is in the total you read there. The forecast at the top
  already counted them; nothing else moves.

## 2026-11-30 — Desk time on a show *(no migration)*

- **My tasks** has a new **Desk time on a show** table for salaried staff (the Salaried tick on Users):
  one row per Active or Set-up show, with **Start** and **Log**, like the Studio time categories.
- The time is logged **on that show**, with no Department. For David, Tim and Renata it draws down the
  show's **studio days** on the Budget pool; for a supervisor it draws down their Supervision card. Junior's
  is recorded on the show and costed nowhere new.
- The Studio's own **Desk time** is unchanged and separate: it is for work that is not for any one show.
- Each show gets a hidden "Desk time" card the first time someone uses it (it never shows on a board), so
  that show's card numbering skips one.

## 2026-11-30 — The studio day rate is per person again *(no migration)*

- Back to **the month's fixed costs ÷ (3 people × 21 days)**: 10,600 a month is **$168.25** a person-day.
- **Studio days on Dates & headcount are person-days** again: all three of you for 10 days is 30 studio days.
- Logged time counts as it is logged: each person's full day is one studio day.

## 2026-11-30 — Studio fixed costs: edit a cost's name, delete an ended one *(no migration)*

- On Studio finances, each cost has **Edit**: its name, kind and note. The amount and dates still change only
  through **Change from this date**, so earlier months keep their rate.
- A cost that has **ended** can be **deleted** (it asks first). The months it covered lose it, so their studio
  day rate drops; budgets already signed off do not move. A running cost must be ended before it can be deleted.

## 2026-11-30 — The studio day rate is the whole studio for a day *(no migration)*

- **Studio day rate = the month's fixed costs ÷ 21** (it was ÷ 3 × 21). With 10,600 a month that is
  **$504.76**, the cost of David, Tim and Renata together for one day.
- **Studio days on Dates & headcount are whole-studio days**: all three for a day is 1 studio day.
- Logged time is divided by the number of people (3, set on Studio finances), so all three logging a full
  day on a show uses 1 studio day.

## 2026-11-30 — Studio fixed costs, the studio day rate, and supervision in days *(migration 110, finance_install_20)*

- **Studio finances** has a new **Studio fixed costs** block (administrators only): leadership payroll as one
  monthly figure (David, Tim, Renata), rent, licences and any other fixed cost. A cost can be monthly, yearly
  (counted as one twelfth a month) or once (a one-off, which never changes the rate). Changing an amount is
  done **from a date**: the old line ends, a new one starts, and earlier months keep their rate. A cost in
  another currency keeps one fixed rate of its own.
- **Studio day rate** = the month's fixed costs ÷ (headcount × 21 working days). Headcount (3), the 21 days
  and whose logged time counts are set in the same block. No personal salary is kept for anybody in it.
- **Dates & headcount** has a **Studio days** box: the leadership days a show needs, for the whole show.
  Production types the days; only administrators see the rate and the cost.
- **Supervision** positions now take **Days** per person and a **People** count (each person still one
  position on Staffing). Empty Days still counts the working days between the dates.
- Studio days and Supervision now count in the **Budget pool** total, as cards of their own drawn down by
  logged time (time logged outside any Department). Logging past the studio days booked shows as over
  budget and raises the forecast.
- The **expense projection**, the Studio finances project list ("of which studio days"), the **kick-off
  sign-off snapshot** (so the approved days, rate and cost never move afterwards), the **Overview** and the
  **Excel export** all carry the studio days. The export shows only "Studio day rate", the days and the
  cost, never the names or amounts of the fixed costs.
- A show that books no studio days reads exactly as before. Needs **migration 110** (the days) and
  **finance_install_20** (the costs), both from `migrate.php`.

## 2026-11-25 — Shots breakdown: a picture per shot *(migration 109)*

- Each shot on **Shots** (what appears in each one) now shows a small picture under its code, so a shot can
  be recognised at a glance. **Click it** to see it full size (a film opens in a new tab).
- Production adds one by hand with **+ Picture** (or by dropping an image file on the shot), and can
  **Change** or remove it (×). PNG, JPG, GIF or WebP.
- **As soon as a Department puts a version up on the shot, the version replaces it**, and from then on it is
  always the newest version of the Department furthest along the pipeline (Comp v01 beats Rough Animation
  v07). The label under the picture says which ("Comp v02"). Only pictures and films count; a PDF is skipped.
- Versions show up without the migration; adding a picture by hand needs **migration 109**.

## 2026-11-25 — Realm channel settings: public/private switch, readable Archive, clearer errors *(no migration)*

- A channel's Settings can now **make it public or private**. Going private keeps whoever is already listed, plus
  the person who made it and the person switching it; everybody else stops seeing it. Asks to confirm first.
- The **Archive channel** button was a blank red block (red text on red). It is now a red outline with the words.
- Saving no longer says "could not be saved" when the save worked and only the redraw after it stumbled, and a
  busy server or an unreadable answer now says so, with the details in the browser console.

## 2026-11-25 — Realm: the channel settings button says Settings *(no migration)*

- The button that opens a channel's settings (name, members, archiving) is now a proper gear with the word
  **Settings**, left of Close. The old icon looked like a sun, so nobody found it.

## 2026-11-25 — Reviews: a note count for each version *(no migration)*

Every Reviews card (all three tabs) shows how many review notes its versions have, only when there
are any: a 💬 count on the picture for the version shown, and a line under the card ("Notes on
earlier versions: v01 💬 3") for older versions, so notes on v01 stay visible once v02 is up.
Replies to a note are not counted.

## 2026-11-24 — Spell: whole-show deliverables open like tasks *(no migration)*

- A whole-show deliverable (Animatic, Color Script…) has no tasks under it because it IS the task. Its name is
  now the same coloured button a task row has: it opens the task panel, so versions can be uploaded and reviewed
  there like any task. The subscribe bell shows on it too.

## 2026-11-23 — Dashboard: "Who is carrying what" is now "Artist workload" *(no migration)*

On a project's **Dashboard** tab, the section listing each person's tasks, Still to do and Runs
is now titled **Artist workload** (W21 in the MSD Dashboard changes). Only the title changed: the
table, its columns and the PNG download are the same, and it applies to every project.

## 2026-11-20 — Fewer background requests, so Anima fits the hosting's limit *(no migration)*

KnownHost found Anima hitting the plan's limit of **10 PHP requests at once** ("Reached max
children process limit: 10"); past it, pages spin, logins look stuck and pop-ups cannot close.

- **One request for the top bar.** Every Anima page polled twice (the bell every 30 seconds, the
  Realm button's count every 20). The bell's request now brings both: one every 30 seconds.
- **Nothing is asked from a hidden tab** (except one tab, when desktop notifications are on, and
  the Realm's heartbeat, slowed to once a minute so you still show as here). Coming back to a tab
  asks once, at once.
- **The Realm asks less often:** unread counts every 15 seconds (5 when you share a room with
  somebody), an open conversation every 5 (was 3), a call's signalling every second only while a
  line is connecting and every 10 once it is up (was every second throughout), the transcript
  every 30 seconds (was 8). A call's "still here" window on the server went from 15 to 35 seconds.
- **Backing off.** A request that fails waits twice as long before trying again, up to five
  minutes, then returns to normal on the first success.
- **One slow request no longer blocks your other tabs.** The login session is let go while
  Claude reads a transcript or writes call notes, while statements and invoices are worked out,
  while an email is sent, and on every Board save.

## 2026-11-20 — Reviews: departments in pipeline order *(no migration)*

On the **Approved** tab of Reviews, the department chips now run in the show's pipeline order
(Concept → … → Comp) instead of A → Z, and the **Department** sort follows the same order. A
department two shows share takes the earliest place either show gives it.

## 2026-11-20 — Assign and change status on many tasks at once *(no migration)*

- **Spell's selection bar has Assign… and Change status…** for Production: tick tasks (or a shot,
  or "select all"), pick a person or a status, and every ticked task changes in one go. The rows,
  the shot's bar and its status update in place; the tasks stay ticked for the next change.
- Each task is saved exactly as changing it on its own row would be: the dashboards' flags, the
  status log, the task's Timeline, an "assigned you" bell for the new owner, and a bell for anybody
  following or subscribed. A task that already had that person or status is left alone and tells
  nobody.
- Artists and supervisors still change their own tasks one at a time; the bar offers them Subscribe
  only. A Production login with no person linked now gets the tick boxes too (without Subscribe).

## 2026-11-20 — Subscribe to tasks on Spell *(migration 108)*

- **Tick boxes on Spell:** one on every task, one on each shot or asset for all of its tasks, and
  one in the heading for every task the filters show (with Status: Retake picked, that is the
  retakes). Shift-click ticks a run. A filter that hides a ticked task unticks it.
- **A bar at the bottom while anything is ticked:** "N tasks selected · Subscribe · Unsubscribe ·
  Clear" (Esc clears too). One request for the lot. A small bell marks the tasks you subscribed to.
- **Subscribe in the task panel:** a bell button under the task's name, pressed when you hear about
  that task (because you subscribed, or because you are on it or have spoken on it).
- **What a subscriber hears**, in the bell and the 9 am / 5 pm email summary: status changes, new
  versions, review notes, comments and replies, a new assignee, a moved due date.
- **Unsubscribe mutes a task**, even one you would hear about because you are on it. Being handed a
  task or @named still reaches you.
- Anybody may subscribe themselves to tasks on shows they can see, artists included; nobody can
  subscribe somebody else.

## 2026-11-20 — Admin: Email diagnostic page removed *(no migration)*

- The **Email** page under Admin (`smtp_test.php`) is gone: mail works on the new host, so the diagnostic is
  no longer needed. Its link is removed from the Admin menu.

## 2026-11-20 — Reply to a review note *(no migration)*

- **Every review note has a Reply button**, on the Versions tab and in the viewer's notes beside
  the picture. The replies sit under the note, oldest first, so the artist and the reviewer can talk
  it through on the version itself. @names work in a reply as in a note.
- **Anybody who can open the task may reply**, the artist included, as anybody may comment. Your
  own reply (or any, for an admin) has an × to delete it.
- **Who hears:** the note's author, everybody who already replied to it and whoever put the version
  up get a bell; anybody @named gets the mention bell instead.
- A reply is an ordinary comment threaded under the note, so it also shows under that note on the
  Comments tab, and never counts as a note of its own (#numbers and pins are unchanged).

## 2026-11-20 — The top bar stays on screen *(no migration)*

- **The top bar (logo, bell, Home, Spell, … Admin) stays at the top of the window** when you scroll,
  on every page and on a phone. On Spell the row of show chips (FCM, MST, …) stays under it too.
- Everything else that already stuck to the top (table headings, Spell's filter row, the colour
  key, the bulk rates) now sticks just under the bar instead of sliding behind it.
  `assets/pin-top.js` measures the bar; `assets/style.css` (by `.topbar`) explains the rule.

## 2026-11-20 — Filters pick several, and can exclude *(no migration)*

- **Every filter dropdown picks one or more**, as ticks, with a search box when the list is long.
  The chip says what is on: "Status: In progress, Pending review", or "Status: 3 selected".
- **Include / Exclude** in each list. Exclude is "everything except the ticked ones"; the chip turns
  amber and reads "Status: not Final". Each list has Clear and Done, works by keyboard (↓ opens,
  ↑/↓ move, Space ticks, Esc closes) and opens as a sheet along the bottom on a phone.
- **Where:** Spell (department, ready, asset type, status, assignee, due), the column filters of the
  Shots, Artists, Studio tasks and My tasks grids, the Tasks board, Production tracking, the
  Timeline's episode (and its .gan export), Reviews' show picker (in place of a chip per show),
  Kick-off's department and person, the Bookings calendar's person, the CRM's type, source, owner
  and follow-up, project finance's statement filters (position, rate, status), Shots' episode (and
  its Excel export), Days off's department, Fee history's project, and the set-up wizard's lists.
- **Old links still work** (`?status=3`, `?episode=EP01`, `?project=12`), and Spell's filters kept
  until midnight from before today come back as they were.
- One control for all of them: `assets/multi-filter.js` + `assets/multi-filter.css`, loaded by the
  header; `includes/filters.php` reads the address on the server.

## 2026-11-20 — Reviews in three tabs *(no migration)*

- **Pending approvals**: tasks in Ready for approval, the last sign-off. Jorik and Tim approve them;
  Production can see them but not approve them.
- **Supervisor approvals**: tasks in Pending review, for the supervisors (and Production and admins).
- **Approved**: everything Approved or Final on the shows you can see. It has department chips (pick
  one or several) and a Sort: newest, oldest, shot/asset A→Z or Z→A, department, show. Both stay
  in the address, so a filtered list can be bookmarked or sent. The cards have no verdict buttons.
- Who sees which: admins and Production get all three tabs, supervisors get Supervisor approvals and
  Approved, and anybody else gets no Reviews button (unchanged). Each tab shows its count; the
  top-bar count is still what waits on you.

## 2026-11-20 — Statuses: Ready for approval, Approved, Waiting to start by default *(migration 107)*

- **Ready for review** is now **Ready for approval**, and **Completed** is now **Approved**. Reviews treats the old and
  new names as the same status, so nothing breaks before or after migration 107 renames them.
- The blank **Not started** choice is gone from Spell's and My tasks' status dropdowns. A task with no status
  reads as its show's **Waiting to start**, and migration 107 writes that status into those tasks.

## 2026-11-19 — Realm: every call written down, notes in the room's chat *(migration 106)*

- **Calls are transcribed.** In any Realm room, each person's browser writes down their own voice
  with the speech recognition it already has (Chrome, Edge, Safari) and sends only the text to
  Anima. No new service, no new key; the sound still never passes through Anima.
- **Call notes in the room's chat.** When the last person leaves, Claude (the Anthropic key already
  in `config.php`) writes the agreements and the to-dos, posted in the room's channel as "Call
  notes" with a "Read the full transcript" link. A house has no channel, so its notes go by raven
  to each guest. A call with almost nothing said gets no notes.
- **Everybody is told.** The room says calls are transcribed before Join call; a red pulsing
  "Transcribing" mark shows during the call, with each person's language (English or Español,
  remembered by the browser). Muted is not written down. Firefox cannot do it and says so.
- **The transcript page** (`realm_call.php`): the calls you were in, who, when, the notes and every
  line. Only the people in the call and admins can read it. Notes that failed can be written again.
- Dormant until migration 106 runs.

## 2026-11-19 — Review viewer: several notes at once, and numbered pins *(migration 105, optional)*

- **A note per frame.** In the review viewer, each frame of a video (or the picture, for an image)
  keeps its own note: text, drawing and pin. Moving to another frame no longer wipes the first; going
  back brings it back. The notes waiting are listed above the box (#number, timecode, text) with
  edit and delete, and marked in yellow over the scrubber.
- **"Publish N notes"** sends them all, each as its own review on its frame with its drawing, so the
  bell, the @mentions and the emails work for every one. Attached files go with the first. If one
  fails, the ones already sent stay sent and the rest wait.
- **Kept in this browser.** The notes waiting are saved as you go, so a refresh or a closed viewer
  does not lose them; they come back when the viewer opens on that task again (forgotten after 14
  days). Leaving the page asks first.
- **Pins, like Frame.io.** A 📍 tool (or N): click the picture to drop a numbered pin, then type the
  note. Published notes show their pins on their frame; hovering or clicking a note lights its pin and
  jumps to its frame, and the other way round. Notes are numbered (#1, #2…) on the Versions tab too.
- **Migration 105** (`ticket_comments.review_frame`, `pin_x`, `pin_y`) keeps the frame and the
  clickable pin. Before it runs everything works: the frame is in the note's text, and the pin is
  painted into the picture sent with the note.

## 2026-11-19 — iPhone install guide redrawn from the real iOS 26 screens *(no migration)*

- Redrawn from David's screen recording of the install on his iPhone:
  1. **≡** at the left of the address;
  2. **Share** in the floating menu;
  3. **View More** among the share sheet's round buttons;
  4. **Add to Home Screen** in the list;
  5. **Add** (blue, top right), with Open as Web App on.

  Each step is a drawing in iOS 26's style with the place to tap ringed in yellow, and it ends
  with the home-screen icon.
- Fix: the app now comes out as **Anima Reviews** and opens on Reviews. The recording showed it
  saved as "Anima", opening on the home page, because iOS read the site-wide manifest before the
  page's script could swap it. `includes/header.php` now names `manifest-review.json` on the Reviews
  page on a phone, with its iPhone title and icon.

## 2026-11-19 — iPhone install: Share → Add to Home Screen, on one screen *(no migration)*

- The profile route (approve in Settings, "Not Verified") is gone: David found it too complicated.
  On an iPhone, **Install Reviews as an app** now shows the three Share-menu taps on one screen, each
  drawn with the place to tap ringed: ⋯ → Share, **Add to Home Screen**, **Add**. Chrome on an
  iPhone is shown its Share button at the top right instead. `review_app.php` is removed.
- A website cannot install itself on an iPhone: Safari has no install API or prompt, so those taps
  are the person's. Since iOS 26 the result opens full screen as a web app, named Reviews, with the
  Anima icon.

## 2026-11-19 — iPhone: the Install button walks you through every step *(no migration)*

- On an iPhone, **Install Reviews as an app** now opens a step-by-step guide (`assets/install-guide.js`)
  instead of a paragraph of text:
  1. **Start** downloads the app.
  2. Tap Allow, then Close, shown with drawings of those exact boxes.
  3. What to tap in Settings: Profile Downloaded → Install → passcode → Install. It explains that
     "Not Verified" is normal.
  4. Open Reviews from the home screen.
- Coming back from Settings moves the guide to the last step by itself, and it resumes if the page
  reloads (kept 20 minutes). "I can't find Profile Downloaded" explains the 8-minute expiry and
  downloads it again.
- In Chrome or another browser on an iPhone, it says to open the page in Safari and copies the link.
- iPhone still needs the person's own taps in Settings; no web page can approve an install for them.

## 2026-11-19 — Top bar on a phone: one row and a ☰ menu *(no migration)*

- On a phone the top bar used to wrap into three rows of buttons. It is now one slim row: the logo,
  the bell and a ☰ button. ☰ opens every page as a list with its count (My tasks, Reviews,
  Invoices…), the page you are on highlighted, and Admin's links laid out flat at the end. A red dot
  on ☰ says something inside is waiting. Tapping outside or pressing Escape closes it.
- On a computer the top bar is unchanged.

## 2026-11-19 — Reviews app: a real install on Android and iPhone *(no migration)*

- **Android**: the Install button now opens the browser's own "Install app" window. A small service
  worker (`review-sw.js`) makes Chrome and Samsung offer it. It caches nothing: every page still
  comes from the server. A tap made before the browser is ready installs as soon as it is.
- **iPhone**: Safari has no install window, so the button downloads a configuration profile holding a
  full-screen "Web Clip" (`review_app.php`). The person taps **Allow**, then **Settings → Profile
  Downloaded → Install**, and the Reviews icon appears. The profile is unsigned, so Settings
  labels it "Not Verified". Chrome on iPhone is told to open the page in Safari.
- On a phone the Reviews page no longer zooms with a pinch or double tap, so it handles like an
  app. A picture in the review viewer can still be pinched.

## 2026-11-19 — Reviews work on a phone *(no migration)*

- On a phone the Reviews cards stack one per row (two on a wide phone) with big Approve and Retake
  buttons, and the show chips fold behind one "Show: …" button.
- The review viewer fills the phone screen: the top bar wraps into two rows, the pen tools sit in a
  strip under it, Approve and Retake move to the bottom under the review box, and a Notes button
  shows the review notes (also on tablets, where the notes column was hidden).
- Fingers on the picture: pinch to zoom, drag to move about when zoomed, swipe left or right at fit
  size for the older or newer version. On a touch screen the pen starts off; tap ✎ to draw, and a
  second finger turns a line into a pinch. Videos play in the page, not the phone's own player.
- **Install Reviews as an app**: on a phone or tablet (never on a computer) the Reviews page shows
  an "Install Reviews as an app" button. On Android it opens the browser's install window, or says
  which menu item to tap. On iPhone it shows the two taps in Safari (Share → Add to Home Screen),
  because iPhones have no install window for websites. The app is "Anima Reviews" (`manifest-review.json`):
  its own icon, full screen, opening on Reviews. The × hides the button for a month. Once installed it
  no longer shows.
- Desktop is unchanged.

## 2026-11-18 — Spell remembers filters until midnight, and filters by asset type *(no migration)*

- A filter set on Spell (department, tasks, asset type, status, assignee, due date, search) stays
  on when you come back, switch pages or reload, until 12:00 am Pacific, then resets. It is per
  person, per show and per browser; what you expanded or collapsed is kept the same way. A small
  "Filters kept until midnight · Clear" line shows while one is on. A link that opens a task
  (`?open=`) ignores the remembered filters for that visit, so the task is never hidden.
- New "Any asset type" dropdown, built from the show's own asset types: BG, CH and Environments are
  labelled that way whatever spelling Set-up stored (Background, Character, Environment…); other
  types show as written. Picking one hides shots and whole-show deliverables, since they are not
  assets. Groups left empty by any filter are now hidden too.

## 2026-11-18 — Review viewer: a Download button *(no migration)*

- The review viewer's top bar has a Download button that saves the version on screen under its
  original name (`attachment.php?…&download=1`).

## 2026-11-18 — Production tracking: the tabs are each department's phase *(no migration)*

- The tabs used to be fixed: assets were "Pre-production", shots "Production" and every whole-project
  department (Animatic, Color Script…) "Post-production", whatever phase it had. Now each tab is a
  phase as set in Set-up, in pipeline order, and shows only that phase's departments. When a phase
  holds more than one kind of work, a small switch picks Assets, Shots or Whole-show deliverables.
  Departments with no phase appear under "No phase". Old ?scope= links still open the right tab.

## 2026-11-18 — Spell shows each project's colour *(no migration)*

- Spell now carries the show's colour like every project page: the thin bar across the top, the
  faint wash, the coloured code tag beside the title, and a dot per show on the switcher, with the
  current show filled in its colour.

## 2026-11-17 — Finance Overview: Where the show is, Cost to date and Cost by phase removed *(no migration)*

- The Overview no longer shows those three sections, their explanations, the notes under Cost to date
  (contract obligations, logged hours with no rate, flat fees) or the person-by-person arithmetic.
  "Is the money on track" and the money strip stay, as does the budget form.

## 2026-11-17 — Shots: the "all broken down" line is gone; the warning stays *(no migration)*

- When every shot is broken down, the Shots page no longer prints "All N shots are broken down…".
  The yellow warning for shots with nothing linked still shows whenever it applies.

## 2026-11-17 — Timeline: the Detailed schedule explanation line is gone *(no migration)*

- "N tasks scheduled · the name to the left of each bar… · amber outline = hand-locked…" no longer
  shows under Detailed schedule.

## 2026-11-17 — Staffing: no "Not set: following the department's dates" line *(no migration)*

- The grey line under empty Start / End fields on Staffing is gone.

## 2026-11-17 — Timeline: the milestones list folds away, closed by default *(no migration)*

- Under Milestones, the table and the Add milestone form sit behind "Show milestones (N)", closed
  when the page opens. The milestone markers on the charts are unchanged.

## 2026-11-17 — Staffing: Start and End on the capsule line, saved when picked *(no migration)*

- The Start and End date fields now sit on the same line as Freelance / Signed / Open contract,
  instead of stacked under the name, and there is no Save button: picking a date saves it.

## 2026-11-17 — Timeline: help text behind an ⓘ *(no migration)*

- The Timeline's "Drag a bar…" and Milestones explanations are hidden behind a small ⓘ that opens
  on hover, keyboard focus or a tap. The "saved" note after a drag still shows on its own. The ⓘ
  (`.info-tip` in `assets/style.css`) is reusable on any screen.

## 2026-11-17 — Staffing: Start and End date fields right on each position *(no migration)*

- For those who can edit Staffing, each filled position now shows two date pickers, **Start** and
  **End**, with Save, instead of a line of text behind "Edit dates". When none are set, a grey
  line says it is following the department's dates. Everybody else still sees the dates as text.

## 2026-11-17 — Staffing: each position shows and edits its start and end dates *(no migration)*

- A filled position shows its person's dates on this show ("12 Oct → 30 Nov 2026"). With none set,
  it shows the department's dates greyed, "from the department's dates"; empty positions show only
  that. **Edit dates** on the row opens two date fields and Save (Production only).
- They are the same dates as the person page and Hiring (one pair per person per show), so Bookings,
  statements, Home, head count and the scheduler's availability follow them. Somebody on two
  positions here is told the dates are shared. An end before the start is refused; dates outside
  the department's own dates save with a warning, and the flash says to re-run the schedule when the
  person already has planned work.
- The contract's Drive address on each row is now an **Open contract** capsule, beside the Freelance
  and Signed ones, that opens the contract in a new tab.

## 2026-11-17 — Staffing: the intro paragraph about slots is gone *(no migration)*

- "A crew is never complete until a show nearly is…" no longer shows at the top of Staffing.

## 2026-11-17 — Finance Overview: the reserve is always green on its bar *(no migration)*

- The Reserve left bar now shows the reserve (green), what finished departments went over (red) and
  what running ones are expected to go over (amber) side by side, each sized by its amount, with a
  key. Any amount above a cent stays visible, so even 1 USD of reserve shows green.

## 2026-11-17 — Finance Overview: "locked in" reads "over budget" *(no migration)*

- A finished department that cost more than its plan now shows "+X over budget", and the summary and
  legend say "Over budget" instead of "Overrun locked in" / "Locked in".

## 2026-11-17 — Finance: the bars' colour key sits above the table *(no migration)*

**Asked by David**: "let's move these to the top of the table".

- On a project's Finance overview, the key for the bars (committed so far, committed beyond the
  plan, still to commit, forecast past the plan, the plan) is now **above** the department table
  instead of below it.

## 2026-11-17 — Bell: the task's latest version as a thumbnail *(no migration)*

- David: "is it possible to get the latest version as a thumbnail in the notifications? So we can
  easily visualize the task". Each bell line about a task (a Department on a shot or asset) now shows
  a small 16:9 picture of the newest version put up on it; a film shows its first frame. Lines about
  anything else, tasks with no version yet, or whose newest version is a PDF or other file, keep
  their old layout.
- One query for the whole list (`notify_thumbs()` in `includes/notify.php`), on the page and on the
  30-second poll. The pictures load only when the bell is first opened, not on every page.
- Same doors as Spell's panel: the Spell switch, only shows you are staffed on, only shows Spell
  lists (set up, active, on hold). Before migration 063 or on any error, simply no pictures.

## 2026-11-17 — Projects list: Departments, Shots, Assets and Head count open their lists *(no migration)*

- On the projects list, clicking one of those numbers opens the list behind it under the row:
  departments in pipeline order (colour, what they apply to, deadline, linking to the department
  page); shots and assets (linking to the item page); the people in the head count (positions on
  the show, engagement dates, linking to their person page). A 0 stays plain text. Lists load on
  click (`project_count_list.php`) and respect who may see which show.
- The head-count rule now lives once, in `head_count_where_sql()` (`includes/project_lists.php`),
  used for both the number and its list, so they always match.

## 2026-11-17 — Hiring replaces the placeholder; the projects list loses Crew *(no migration)*

- Putting a real person into a slot (hiring, or choosing them on Staffing) now deletes the placeholder
  they replaced ("Animation 02"), so it no longer sits on the show's crew list. It is kept only if
  something still holds it or time was logged against it.
- Staffing offers **Tidy leftover placeholders (N)** for the ones earlier hires left behind.
- The projects list no longer has a Crew column; Head count is the people on each show.

## 2026-11-17 — Users: a set-password link for any login, admins included *(no migration)*

**Asked by David**, for Jorik (an admin who is on no show, so has no person page): "yeah let's do the
set password link".

- **On Users, each login has "Set-password link"** (admins only, never your own account): **Email
  link** or **Copy link**, the same one-time link as the person page (works once, for 7 days, and
  replaces any earlier one). The address box starts with the one Anima knows; for a login with none,
  the address typed is saved on it. With no address, Copy link still works.
- **Admin logins too**, after ticking "This gives full access to money and every show. Send it?".
  The person page still never sends one for an admin; it points at Users.
- **Add someone: leave the password blank** and the new login is emailed a link at once, instead of
  a temporary password passed on by hand. An Admin added this way needs the same tick.
- Every link is logged as before, and now also in the **Access log** (who, whose, emailed or copied).
- A switched-off login is switched back on by sending it a link, and the page says so.

## 2026-11-17 — Projects list: a Head count column *(no migration)*

**Asked by David**: "let's add here another column with the head count for each project".

- **Head count** sits next to **Crew** on the projects list. Crew still counts every crew entry on
  the show, empty placeholder slots ("Animation 02") and teams included. Head count counts only
  **real people**: each person once, no slots, no teams, still active in the studio, and not past
  the end date of their engagement on that show (someone booked to start later counts).
- Hovering either heading says what it counts. One query for the whole list; if it ever fails the
  column shows a dash instead of breaking the page.

## 2026-11-17 — Email summaries: two a day instead of one email per thing *(migration 104)*

**Asked by David**: "instead of sending an email for each mention, new task or comment, let's send 2
instead. One at the beginning of the day (around 9 am PST) and one at the end (5 pm PST) with a
summary of new stuff for that person."

- **No more one-at-a-time emails** for an @mention (ticket or board task), a ticket assigned to you
  or changing status, or cards made for you from a meeting transcript. They ring the **bell**
  instead (tickets did not ring it before) and go in the next summary. Saving a comment with an @ no
  longer waits on the mail server.
- **Two summaries a day, 9 am and 5 pm Pacific**, listing what is new and still unread in that
  person's bell, grouped (new tasks, mentions with the first lines of the comment, review notes,
  updates on tasks you follow, the Realm), each with a link. **No email when nothing is new.**
- **Each person chooses** on Home → General info → Email summaries: both (default), morning only,
  end of day only, or none.
- **Unchanged, still sent at once:** invitations, days off, kick-off sign-off, budget requests,
  "log your time" emails, the hire note to admins.
- **Set-up (David):** run migration 104, make sure `site_url` is in config.php, and add one cPanel
  Cron Job every 15 minutes (`docs/EMAIL_DIGEST.md`). Without the cron job, the bell's 30-second
  check sends them 20 minutes late.
## 2026-11-17 — The bell: clicked notifications fold under "Earlier", and a bigger bell *(migration 103)*

**Asked by Tim** ("is it possible to have the notifications (once clicked on) get cleared from the
list?") and **David** ("a collapsible notification for past/read notifications", and "let's make the
notification bell 50% larger").

- **A notification you click leaves the list** and waits under a folded **Earlier** section at the
  bottom of the bell; open it to see them. The rest stay on top until you click them.
- The red count still clears when you open the bell, as before.
- **The bell icon is 50% larger.**
- Needs **migration 103**: until it runs the bell lists everything together, as it always did.

---

## 2026-11-17 — Duplicate people: pick the rate to keep *(no migration)*

**Decided by David**: Agustin Scavino (USD 150/flat and 200/flat) and James Douglas Murphy (USD
200/day and 250/day) still could not be merged because their records carry different rates.
Offered keeping each job's rate or picking one, he chose "Pick one rate".

- When duplicates carry different rates, the screen now asks **which rate to keep** (the rate on
  the record ticked to keep is pre-picked), and the merge goes ahead with it.
- The other rates are dropped, and the person's **rate history** records the change, who made it
  and which rates were dropped. Invoices already made keep their amounts.

---

## 2026-11-17 — A colour per project *(no migration)*

**Asked by David**: "add a color code per project and change the hue a little bit so when we're
navigating anima we know visually which project we're on", then, on the projects list, "I still
don't see the color codes here".

- **Every project has a colour.** Inside a project, every page shows it: a thin bar across the top of
  the window, the show's code tag beside its name, the underline of the current tab, and a very
  faint wash over the page.
- **The projects list** shows each show's code in its colour.
- **Pick it on the project's Edit screen** (Basics), from eight colours, or leave it on Automatic,
  which gives each show a colour no other show has chosen.
- Identity only: **buttons stay blue and approved stays green on every show**, and the palette
  leaves out blue, green, amber and red, so a show's colour never reads as a status.

## 2026-11-17 — Duplicate people: the same rate twice no longer blocks a merge *(no migration)*

**Asked by David**, on the Duplicate people screen with Agustin Scavino and James Douglas Murphy
both refused: "how do I merge these duplicates?"

- **A merge is now refused only when the records carry DIFFERENT rates.** The same rate on several
  records (which is how these duplicates were made: one hire registered into several slots), or a
  rate that was cleared, no longer blocks it. One rate row survives; the copies are deleted, and
  every record's rate history still moves to the person kept.
- Before, the screen refused whenever more than one record had a rate row at all, and its advice to
  "clear the other" could never work: clearing a rate empties it but keeps the row.
- **The Money column now shows each record's rate** (for example "USD 400/day", or "empty rate"),
  and when the rates really differ the warning lists them.

## 2026-11-17 — Who is carrying what: "Still to do" counts unfinished work, not future dates *(no migration)*

**Reported by David**, with Dan's list open: "why is still showing 8 tasks to go for Dan when in the
list they're all final?"

- **"Still to do" now counts the tasks that are not finished**: not approved (Final, or whatever the
  show calls its approved status) and not N/A. It used to count every task whose scheduled end
  date was today or later, so finished work kept counting until its date passed.
- The other side of the same fix: **a task that ran late and is still open now stays in "Still to
  do"**. Before, it dropped out of the count the day after its scheduled date.
- The list that opens when you click the number uses the same rule, so it always matches the number.

## 2026-11-17 — "Real pace" instead of "Actual" *(no migration)*

**Asked by David**, with a picture of the Overall progress block: "let's change this for 'Real pace'
instead of 'Actual'".

- The figure beside **Required pace** is now labelled **Real pace, last 7 days** (it was "Actual,
  last 7 days"), on the project overview, the dashboard and each department's page. The number and
  how it is worked out are unchanged.

## 2026-11-17 — The Realm: everyone with a login is in People and can be sent a raven *(no migration)*

**Asked by David**: "let's also list in the people's section in realm all the people with active
users that can be DM in realm, that includes Tim, Jorik, Junior, Diego and Angelys".

- **Everybody with an active login now has a house and is listed under People**, even before their
  first visit. Until today a person appeared only after opening the Realm once, and could not be
  sent a raven before that.
- Someone who has not come in yet shows as **away**, with their house unlit on the map. A raven left
  for them waits, and their bell and the Realm button's count tell them about it.
- Clients are never included, nor anyone switched off for the Realm on Users, Access.

---

## 2026-11-17 — The Realm: a show's flag shows its real progress *(no migration)*

**Asked by David**, with the project page saying 86% and the flag by the show's camp saying 75%:
"why do I see 2 different completion percentages?", then "Yes, show current %".

- The flag used to go up only on the day a show crossed 25, 50, 75 or 100%, and carried that
  milestone, so "75%" read as the show's progress when it meant "passed 75% today".
- **Now, for a show you are on, the flag always flies with the show's current figure**, the same
  "of all work approved" number as the project page. On a milestone day it gets a gold edge and a
  star.
- For a show you are not on there is still no figure: its flag flies only on a milestone day, as
  before.

## 2026-11-16 — The Realm is open to the whole studio *(no migration)*

**Asked by David**: "let's remove the hard code and let's realm be available for everyone".

- **Everybody in the studio now has the Realm**: editors (Production), supervisors and artists, as
  well as admins. Until today only David and Renata could open it, through a list of names written
  into the code; that list is gone.
- **Clients never see it**, as decided on day one ("This is an internal development so no clients
  allowed").
- It is now an ordinary switch on **Users, Access**: it can still be turned off for a role or for one
  person there.

---

## 2026-11-16 — Days off requests: ask on Home, Production approves on Bookings *(migration 101)*

**Asked by David:** "let's add a button to request days off in peoples home page, that one need to
be sent to production or admins for approval. New requests should be available in bookings".

- **Request days off on Home**, a button at the top (every tab): first and last day, and a reason.
  It is for the person's own record only. Under *General info*, **Your days off** lists each
  request as *Waiting for approval* (with **Withdraw**) or *Declined* (with who and why), and the
  approved days off coming up.
- **Production and admins are told**: in the bell, and by email.
- **Bookings → Days off** gets a **Requests** list at the top, with **Approve**, or **Decline**
  with an optional note. A requested run is **outlined** on the calendar, not filled, so it is
  never mistaken for an approved day off. The waiting count shows on the Bookings link and the
  Days off tab.
- **Approving** writes the real day off (the same as entering it there), so the scheduler, Home's
  missing-log days, the 5 pm reminder and Bookings honour it. **A pending request counts nowhere.**
  The person is told the answer in the bell and by email.
- **Needs migration 101** (`migrate.php`). Until it runs, none of this appears and days off work
  as before.

## 2026-11-16 — Dashboard: click a "Who is carrying what" number to see those tasks *(no migration)*

- In "Who is carrying what", the Tasks and Still to do numbers open the list behind them: each task
  (shot or asset), its department, its status and its due date, with a button that opens it in
  Spell's side panel. A 0 stays plain text. The list loads on click (`dashboard_crew_tasks.php`) and
  always matches the number: both use `workload_remaining_sql()` in `includes/dashboard.php`.

## 2026-11-16 — "Approved over time" is wider, interactive, and shows the task total *(no migration)*

- The chart on a project's **Dashboard** now fills the page width (it was a fixed ~600 px) and stays
  readable on a phone: lines stretch, labels don't.
- A **dotted line marks the total number of tasks**, labelled "Total · 145 tasks" on MSD. It is the
  same total as **Overall progress**. The dashed line it replaces was the highest count of status
  rows any daily snapshot had recorded (191 on MSD), which also counted rows for removed, excluded or
  out-of-scope items, so it never matched the headline.
- **Hover, tap or use the arrow keys** (after clicking or tabbing to the chart) to read any day: date,
  approved, delivered and the % of the total, with a guide line following the cursor.
- **Delivery** (red, dotted) and **Today** (grey, dotted) are marked and labelled when they fall in
  the chart's range. Before, the only vertical line was the delivery date, unlabelled.
- The department page's **Trend** chart got the same hover and keyboard read-out.

## 2026-11-16 — The Schedule tab is folded into the Timeline *(no migration)*

- **No Schedule tab any more.** Its preview now opens on the Timeline from **Draft dates from the
  plan…** (editors only): each department's start and finish, which finish late and by how much,
  how many tasks are blocked, and the hand-planned tasks it leaves alone. **Apply** saves it and the
  Timeline reloads with the new dates; **Cancel** changes nothing. **Clear the saved schedule** is at
  the foot of the same dialog, behind a confirmation.
- The Timeline's **Regenerate** and **Build the detailed schedule** buttons became this one button,
  so nothing is saved without the preview first.
- **"The plan has changed since the dates were drafted. Draft again?"** appears on the Timeline when
  headcount, days per item, coverage, the workflow, the breakdown, the estimates or days off changed
  after the last Apply. It starts working from each show's first Apply after this change.
- **Old links still work:** `schedule.php` opens the Timeline with the dialog open. Links on
  Staffing, Shots, a department's page, a person's page and the Dashboard now point there too.
- **Access:** the "Schedule" switch is gone from Users. Dragging bars on the Timeline now follows
  the Timeline's own switches ("Timeline: see" / "Edit") rather than that separate one.

## 2026-11-16 — Dashboard: the "Counted in tasks" note is gone *(no migration)*

- The paragraph under Overall progress's four cards no longer shows.

## 2026-11-16 — Words: steps are Departments, departments are Phases *(no migration)*

- What Anima called a **step** (Animatic, BG Layout, Comp…) is now called a **Department** on every
  screen, email, download and tour card: "Progress by department", "All departments", the
  DEPARTMENT column and so on.
- What Anima called a **department** (Pre-production / Production / Post-production) is now a
  **Phase**: the Expense projection's bands and subtotals, the Workflow set-up column, the Kick-off
  tables and the projection download's first column.
- Wording only: the database, web addresses and saved data are unchanged. A person's own Department
  field, the `{STEP}` naming code and other meanings of "step" (the set-up wizard's screens, the
  import's stages, the CRM's "Next step") stay as they were.
- Downloads: the progress CSV, staffing and workflow sheets now head the column "Department", and
  the expense projection's first column reads "Phase". Nothing in Anima reads those headers back.

## 2026-11-16 — Project Overview: click a progress count to see what it counts *(no migration)*

- In "Progress by step", the Tracked, Delivered and Approved numbers open the list behind them:
  each shot or asset (or the one whole-project deliverable), its status on that step, who has it,
  and a button that opens the task in Spell's side panel. A 0 stays plain text. The list loads on
  click (`project_step_items.php`), and its length always equals the number clicked: both use
  `progress_measure_sql()` in `includes/dashboard.php`.
- Fixed: Tracked read "22 of 1" on Color Script. The table counted every progress row of the step,
  including the 21 shot rows left from before it was re-scoped to the whole project. It now reads
  the same scoped numbers as the Dashboard. The old rows were not deleted.

## 2026-11-16 — Brief page: shorter, two columns, "The ask" reads "Brief" *(no migration)*

- The paragraph under the Brief heading ("What the client asked for, in their terms…") no longer
  shows. The page now opens on the "Last updated" line and the fields.
- The naming convention sits in a second column beside the brief instead of below it (they stack
  again on screens narrower than 1100px).
- The main field is labelled "Brief" instead of "The ask", here and on the Realm's brief panel.
- The note at the bottom of the page ("Files live in the same protected directory…") is gone.

## 2026-11-16 — Project Overview: the Export buttons sit at the top right *(no migration)*

- Export progress, Export shot list and Export asset list moved from under the progress table to the
  top right of the Overview, beside the project's title.

## 2026-11-16 — Project Overview: the tasks-scheduled and crew-slots line is gone *(no migration)*

- Under Overall progress, "N tasks scheduled. N crew slots, N still a placeholder." no longer shows.
  The crew figures are in the summary at the top; the schedule has its own tab.

## 2026-11-16 — Projects list: "Code" reads "Project code" *(no migration)*

- The first column heading on the projects list (the home page) is now "Project code".

## 2026-11-16 — Freelancers change their own email on Home *(no migration)*

**Asked by David**: "let's include email to the invoice details and to the profile". Asked which,
he chose letting people edit it on Home.
- Home → General info → **Edit your profile** has an **Email** box. It is the one address Anima has
  for them (`crew.email`): notifications and invites go there, and it prints in the From block of
  their invoice. It can be changed but not emptied from Home; Production can still edit or clear it
  on the person page. Logins are by username, so a new email locks nobody out.
- The invoice already printed this email; it now stays up to date without asking Production.

## 2026-11-16 — Desktop notifications with a sound; Anima installs as an app *(no migration)*

**Asked by David**: "let's enable desktop notifications so we can send sounds and reminders" (2026-11-12),
chosen as "desktop notifications with sound" on 2026-11-16. Somebody working in Maya, Toon Boom or
Photoshop now gets a Windows notification and a soft two-note chime for a **raven**, an **@tag**, a
**knock** on their Realm door, a **call starting** in the room they are in, a **reminder** (saved
message, log your time) and anything else the bell rings (task assigned, moved, review notes).

- Turned on from **Turn on desktop notifications** at the foot of the bell, or **Notifications** in the
  Realm's top bar: a window explains, then the browser asks. Never asked on page load.
- Per kind on/off, sound on/off, a test button; kept on each computer (localStorage).
- Nothing pops up while you are looking at Anima; one tab speaks for all; a raven says who, not what.
- Clicking one opens the thing (in the Realm, the raven or the message, without reloading).
- `manifest.json` + icons: Edge and Chrome offer **Install Anima**; with "Start automatically on
  device login" it opens with Windows. How-to: `docs/DESKTOP_NOTIFICATIONS.md`.
- Limits: rides on the existing polls (about 30 s late at most; about a minute in a long-hidden tab);
  nothing while every Anima tab is closed. Web Push proposed as a follow-up.

---

## 2026-11-16 — The Realm: birthdays decorate the person's house *(migration 100)*

**Asked by David**: "Celebrations: but only for birthdays, and only if they're available in their
profile. Their house should be decorated with balloons, and colors so everyone knows."

Each person can add their **birthday, month and day only (no year)**, to their own profile: on Home's
General info tab, or from the portrait in their Realm house. It is optional; nobody else ever sees the
date. On the day, their house on the map gets a bunch of **balloons** tied to its corner that bob
gently, a string of **coloured flags** under the eaves and, now and then, a puff of **confetti** over
the roof; inside the house there are balloons in the corners and flags along the wall. Their row in
**People**, their house card, the card over their character and their profile say **🎂 Birthday
today**. A birthday on a Saturday or Sunday is celebrated on the **Friday before**; 29 February is
celebrated on 28 February in other years. With "reduce motion" the balloons stand still and there is
no confetti. No upcoming-birthdays list. Needs **migration 100**: until it runs the birthday field is
not offered and no house is decorated.

---

## 2026-11-16 — Realm chat: @here and @channel *(no migration)*

**Asked by David**: "@here @channel too", as in Slack. In any Realm channel (not in ravens),
**@channel** rings everybody who can read the channel and **@here** only those of them who have the
Realm open right now (idle counts as here). Each person gets what an @name tag gives: the line on
Anima's bell ("Renata tagged you in The Tavern in the Realm"), the channel's unread count, and (once
PR 252 ships it) the Activity view. Both show in the message as pills and are offered in the @ picker after the people.
Before a message that would ring **6 people or more** the page asks "@channel will notify 18 people
in this channel. Send?"; Cancel keeps the words in the box. Everybody may use them.
A private channel rings only its members, and a show's channel only the people on that show.
Files: `includes/realm_broadcast.php` (new), `includes/realm_chat.php`, `realm_api.php`
(GET `reach=`), `assets/realm.js`, `assets/realm.css`.

---

## 2026-11-16 — The Realm: status messages, and the Diner *(migration 099)*

**Asked by David**: "Status messages: Let's also create a diner so people's avatars go immediately
there when they set up their status 'Lunch'". **Status**, as in Slack: an emoji and a short line
beside your name. Set from the new status button in the Realm's top bar (it shows your status once
set) or from **Your character**: five ready-made ones (🍔 Lunch, 🎬 In review, 🎧 Focusing, 🤒 Out
sick, 🌴 Off today), or your own words and an emoji from a list, and **Clear after** 30 minutes,
1 hour, today or never. Shown beside the name in **People** (its words where the whereabouts were),
on the card of a person's house, on the card over a character, and beside the writer's name in chat.
The **server** clears a status when its time is up, so nobody stays on "Lunch" for a week.

**The Diner** is a new place to meet at the east end of the second street: a roadside diner with a
striped awning, DINER in neon and a burger sign; inside, a counter with stools, a jukebox and two
booths. Anybody can walk in; it has its own channel (**The Diner**) and calls, like the Tavern.
**Setting Lunch teleports you inside, onto a stool** (with the teleport sparkle), and everybody sees
you there; **when lunch ends or is cleared you go back where you were** (David chose this the same
day over "back home"; inside again if that door still lets you in). Walking out of the
Diner during lunch is allowed. The "Village" zoom reaches a little further east to include it.
Until migration 099 runs, the Diner works and the status window says an update is needed. A hook
for the days-off calendar to set "Off" by itself is in place (`realm_status_set(..., 'calendar')`),
not used yet.

---

## 2026-11-16 — The Realm: Activity, everything for you in one list *(migration 098)*

**Asked by David**: an Activity view, as in Slack, so nothing gets lost when channels are busy. An
**Activity** row now sits at the top of the CHANNELS list, with a number for what is unread. It
opens one list, newest first, of the last 30 days: messages that **tag you** (@your name, @here,
@channel), **replies** in threads you started or replied in, **reactions** to your messages
("Renata reacted 👍 to your message"), and **ravens** sent to you (a forwarded one says so). Each
row says who, what, where and when, with the start of the message; clicking it opens that
conversation or thread **at that message**, lit up, with a back arrow to Activity. Filters: All,
Mentions, Threads, Reactions, Ravens. **Mark all as read**.

Reading a conversation reads its rows too, so the Activity number and the channel numbers go down
together. Only conversations you can read are in it: a private channel only for its members, a raven
only for its two people. The number rides on the polling the Realm already does. Migration 098 only
remembers rows marked read in the list; until it runs the list works, but reactions cannot be marked
read and Mark all as read is greyed out. The bell: "Mark all as read" also quiets the Realm's raven
and tag lines in Anima's bell, and opening a mention quiets the bell line from its sender.

## 2026-11-13 — Invoices: move an invoice to another project *(finance_install_19, optional)*

**Asked by David**: "can we add a new button in the edit to change this invoice to another project?"
In an invoice's **edit** row on Finance → a project → **Invoices**, **Move to another project…** opens a
confirmation panel: pick the show, then the position on it (the sender's own positions first, then
somebody else's, a whole step, or unattached), then **Move**. The panel says, before anything changes:
that only this line moves when it is part of a monthly invoice (the invoice's total, status and paid
date stay), when the sender is not on the new show, the amount in dollars at each show's own fixed
rate when it is not in USD, and when its period comes from the timeline.

The invoice is **updated in place**: amount, currency, sender, reference, document link, dates,
status, paid date and note all stay; only the project and position change. Every page that reads
invoices by project (totals, Final balance, the projection's Actual, statements, the hub) follows.
The move is added to the invoice's note ("Moved from FCM · Layout by David, 2026-11-13.") and, once
**finance_install_19** is applied from migrate.php → Finance database updates, to a move log
(`invoice_moves`). Without it the move still works and the page says the log was not written.
Files: `includes/invoice_move.php` (new), `finance_project.php`, `includes/money.php`,
`assets/style.css`, `finance_install_19.sql`.

## 2026-11-13 — The Realm: the names of things in a room sit behind the characters *(no migration)*

**Asked by David**, with a picture of "Timeline" and its blue frame drawn across his character in a
camp: "let's make these stay behind the character".

- **The name tags in a room (Your tasks, Your gold, Your profile, Brief, Timeline, Tracking,
  Merchant) and the blue frame round the thing you stand next to are now part of the picture.** A
  character standing in front of one covers it; a speech bubble covers it too.
- Clicking a thing, pressing Enter next to it and reaching it with Tab work as before.
---

## 2026-11-13 — The Realm: make your own channels, public or private, under their show *(migration 097)*

**Asked by David**: "let's add the option to create new channels (public/private) and ask if it's
linked to a specific project so they can be nested inside the general channels for each project".
For **Production and admins only** (David: "only admins and prod can create channels"), a **+**
beside CHANNELS opens *New channel*: a name, **public** (everybody in the Realm reads and
writes) or **private** (only the people you tick; nobody else sees it exists, admins included), and
*Is it for a show?* (or *No, studio-wide*). A show's channels are listed indented under its own
channel, with an arrow to fold them; a folded show shows their unread count. Private channels wear a
lock. The cog in an open channel's head renames it, changes who is in a private one, archives it
(it leaves the list but its messages stay searchable), or leaves a private one. Who may see what is
decided on the server, everywhere chat reads a channel (opening it, counts, threads, search,
pictures, reactions, tags in the bell). Dormant until **migration 097** runs: before that the + says
a database update is needed. Files: `includes/realm_made.php` (new), `includes/realm_chat.php`,
`includes/realm_search.php`, `realm_api.php`, `includes/auth.php`, `assets/realm_made.js` (new),
`assets/realm.js`, `assets/realm.css`, `realm.php`.
## 2026-11-13 — Top bar: an Admin menu instead of a row of links *(no migration)*

**Asked by David**: "let's create a button that says admin, inside that let's include all these tabs
so we don't have such a busy top bar". The plain links at the right of the top bar are now one
**Admin** button after Commercial. It opens a menu in three groups: Studio Tasks, Artists pool,
Bookings, Historic quotas, Historic fees; then Users, Email, Migrations, Bugs; then Tour and Log out.
It opens on a click (works on a tablet), shuts on Escape or a click outside, works from the keyboard,
and highlights the page you are on. The Migrations and Bugs counts show inside the menu and, added
together, on the button. Each link keeps its old permission and access-switch check. Anybody who is
not an admin gets the same menu with only their links, labelled **More**. The tour's "Users and Bugs"
step now points at the Admin button. Files: `includes/header.php`, `assets/nav-menu.js`,
`assets/style.css`, `assets/tour.js`.

## 2026-11-13 — The Realm: Slack's bar over a message *(migration 096)*

**Asked by David**, with a screenshot of Slack: "let's add these same features from slack so the
transition is smoother". Pointing at a message (or reaching it with Tab, or tapping it on a phone)
shows one small bar on its corner, in Slack's order:
- **three quick reactions**: your three most used, from the Realm's six (no new emoji, as agreed);
- **add a reaction** and **reply in thread** (these two existed; they moved into the bar);
- **forward** to any channel or raven you can write in, with an optional note. The copy says
  "Forwarded from #place · who". A raven is only ever called "a raven", and a show you are not on
  "a show channel";
- **save for later / remind me**: in 20 minutes, 1 hour, 3 hours or tomorrow at 9:00. The reminder
  rings Anima's bell ("Reminder about Renata's message in the Realm", which opens the Realm at the
  message) and shows a notice in the Realm. "Saved" in the channel list opens your own list;
- **More (⋮)**: copy a link to the message, mark unread (it stays unread until you leave the
  conversation or write in it), and for your own messages **edit** ("(edited)") and **delete**
  ("This message was deleted.", which keeps the row, so a thread under it stays).
The arrow keys move between messages and Enter goes into the bar. No new polling: edits and
deletions ride on the open conversation's 3-second poll, reminders on the bell's.
**Needs migration 096.** Until it runs, the bar shows reactions, reply in thread, copy link and mark
unread. Files: `includes/realm_msgact.php` (new), `assets/realm_msgact.js` (new),
`includes/realm_chat.php`, `realm_api.php`, `assets/realm.js`, `assets/realm_react.js`,
`assets/realm.css`, `realm.php`, `includes/notify.php`, `notify_poll.php`, `includes/auth.php`.

## 2026-11-13 — The Realm: a wider arrow back from a thread *(no migration)*

**Asked by David**: "wider arrow to go back please". The back button at the top of a thread is now a
wide, drawn arrow instead of a small text one. Files: `realm.php`, `assets/realm.css`.

## 2026-11-13 — The Realm: "Reply in thread" is an icon *(no migration)*

**Asked by David**: "let's add an icon like in slack instead of text here". The words on a message
are now a small speech-bubble button on its top edge, beside the reactions button, shown while the
pointer is over the message. Its tooltip still says "Reply in thread". Files: `assets/realm.js`,
`assets/realm.css`.

## 2026-11-13 — The Realm: each show's sky reacts to production *(no migration)*

**Asked by David**: "shows that react to production", so the state of every show can be seen at a
glance on the map.

- **Weather over each show's land**, from Anima's own pace rule (the green / amber / red of the
  breakdown grid, applied to the whole show: work approved against working days used between its
  start and delivery dates): **clear** on pace, **clouds** a little behind, **rain** well behind,
  a **storm** with lightning once the delivery date has passed with work still open. No delivery
  date, or too early to judge, is a clear sky.
- **Fireworks over the camp** while work is being approved (a task approved within the hour, read
  from Anima's status log).
- **Milestones:** when a show crosses 25, 50, 75 or 100% approved today, a pennant flies beside its
  camp for the rest of the day, and each person gets one big volley (and a message, if they are on
  the show) the first time they are on the map that day.
- **Everyone sees every sky** (David's choice). A show you are not on is still "Another show"; only
  its weather travels, never a count.
- **Said in words too:** a camp's card and its map label read out the weather, for screen readers.
- **Reduced motion:** clouds and rain stand still, no lightning, no fireworks; the banner stays.
- **Cheap:** the percentage is the slaying bar's own (`projects_overall_pct()`), plus one query on
  today's status log; worked out at most every 90 seconds for the whole studio and kept in a small
  file in the server's temp folder, so the 25-second heartbeat does not run it for each person.
  Rules in `includes/realm_weather.php`.
- **Not verified:** PHP was never run and no real show data was seen; the map was tried in a local
  mock with made-up weather on all five lands, with and without reduced motion.

---

## 2026-11-13 — The Realm: threads in chat *(migration 095)*

**Asked by David**, who chose threads for the Realm's chat: "reply to one message without flooding
the channel; long channels get unreadable without them".

- **Reply in thread** appears on any message, in every channel and in ravens, while the pointer is
  over it (always on a touch screen). The replies live in the thread, not in the channel. The panel
  shows the thread with a back arrow to the channel; it fills in live, like the channel.
- **Under the message**, the channel shows "3 replies · last 10:42"; click it to open the thread.
- **"Also send to #The Tavern"**: a tick box under a thread's writing box, off by default. Ticked, the
  reply shows in the channel too, with "Replied in a thread: …" above it (as in Slack).
- **Threads you started or replied in are yours to follow.** Their new replies count in that channel's
  number, show "2 new" under the message, and gather in a new **Threads** row at the top of the
  channel list, which lists them latest first. Other people's threads light nothing up.
- **Pictures, tags and reactions work in replies** as in messages; a tag in a thread rings the bell
  as before. **A search result inside a thread** opens that thread.
- **Needs migration 095** (`parent_id` and `also_channel` on `realm_messages`, and
  `realm_thread_reads`). Until David runs it the chat looks exactly as before.
- Files: `includes/realm_chat.php`, `realm_api.php`, `realm.php`, `assets/realm.js`,
  `assets/realm.css`, one line each in `assets/realm_react.js` and `includes/realm_search.php`.

---

## 2026-11-13 — The Realm: a creature in every show's land *(no migration)*

**Asked by David**: "let's also add a creature to defeat per land/project. An ogre in the forest,
a dragon in the volcan, etc. They can peak or come out once in a while (not at the same time) so
people can see them."

- Each land with a show on it has its own creature, drawn in the Realm's pixel style: an **ogre**
  in the Wood, a **yeti** over the Peaks, a **dragon** out of the Ashlands' lava, a **serpent** in
  the Lake and a **wraith** on the Moor.
- Every 30 to 90 seconds **one** of them (a random land, never the same one twice running) rises
  from behind the trees, over the tallest peak, out of the lava or the water, roars, flaps or
  splashes for a few seconds, and sinks back. The first one comes 20 to 45 seconds after arriving.
- None on an unclaimed land (still mist and a sign), none while the tab is hidden or you are inside
  a building, and none at all for somebody who asked their computer for reduced motion.
- **Defeating them** (David chose "weakens with tasks"): as the show's tasks are approved its
  creature is scratched with a plaster on its face (a quarter done), bandaged (half), worn out, only
  half rising and no longer roaring (three quarters), and when every task is approved it **lies
  defeated** on its land for good, stars over its head, for everybody to see. The stage comes with
  the land's weather from the server (`sky.beast`); until that change is live every creature is healthy.

---

## 2026-11-13 — The Realm: search every conversation *(migration 094, optional for speed)*

**Asked by David**: search across all chat history, "all channels and dms". The studio is on
Slack's free plan and loses everything older than 90 days; every Realm message is kept in Anima,
so it can be found again forever.

- **A search box at the top of the side panel.** Typing a word or two lists the matching messages,
  newest first: who, where (the channel, or "Ravens with Renata Ruiz"), when (with the year once it
  is not this year), and the line with the words marked. 30 at a time, with **Older results** below.
- **Clicking a result opens that conversation at that message**, lit up for a moment, with about
  twenty messages above it; newer messages keep arriving below as usual.
- **Only conversations you can read**: the shared channels, the show channels you may see, and your
  own ravens. Decided on the server; nobody's ravens but your own, admins included.
- Escape, or emptying the box, brings back Channels, People and Places.
- **Migration 094** adds a search index to the messages so it stays quick over years. The search
  works before it runs, just more slowly on a big history.

---

## 2026-11-13 — The Realm: a building's card shows all round it, and nobody walks off the map *(no migration)*

**Asked by David**, with two pictures: "right now only appears the buttons when you are on the left
side of the buildings, is it possible to expand the trigger area?", and "right now the characters can
go off the map, let's restrict that".

- **A building's card ("Go inside", "Knock") now shows when you stand anywhere around it**: either
  side, in front or just behind, not only at the spot left of its door. Where two buildings stand
  close, the one whose door is nearer wins.
- **Characters can no longer walk off the edge of the map.** The whole figure, its arrow and its
  companion stay in the picture.

---

## 2026-11-13 — The Realm: point at somebody to see what they are working on *(no migration)*

**Asked by David**: point at a character on the Realm map, or in a room, to see the task they have
the clock running on.

- **Hover a character** (or **tap** one on a phone or tablet) and a small card opens over their head:
  their name, the task ("Lighting, FCM_sh020" or a card's title), the show, and the time on that task
  **today** ("1 h 20 today": what is already logged today plus the clock now running). During a
  Pomodoro break it says "Short break" or "Long break" instead. **Open in Anima** opens the task in
  Spell, or the card; Anima's own page still decides what you may see there.
- **Everyone in the Realm sees everybody's** task (David's choice). Somebody with **no clock running
  shows just their name.**
- **Read only.** It reads the timer My tasks and the focus desk already run, and today's time log;
  it never changes either. It rides on the heartbeat the map already sends every 25 s, so nothing new
  is asked of the server; the card counts the minutes on between heartbeats.

---

## 2026-11-13 — The Realm: sending jumps to the bottom, and rooms say "Exit" *(no migration)*

**Asked by David**: "when writing in a chat, when hit enter it should take you to the end of the
conversation (the bottom) so we can see what's the last thing we sent", and, with a picture of the
doorway in his room, "add the exit name here in each room's door".

- **Sending a message scrolls the conversation to the bottom**, even if you had scrolled up to read,
  so your message is always in view. New messages from others still only pull you down when you are
  already near the bottom.
- **Every room's doorway has a small "Exit" plate** on the floor just inside it. Someone standing on
  it covers it.
---

## 2026-11-13 — The Realm: emoji reactions on chat messages *(migration 093)*

**Asked by David**: emoji reactions, "the most-used Slack feature, a 👍 saves typing 'ok'".

- **Every message, in every channel and every raven,** has a small react button on its top corner
  while the pointer is over it (always there, faintly, on a touch screen). It opens a row of six:
  👍 ❤️ 😂 🎉 👀 🙏. A fixed set, not a full emoji picker, to keep it light and in the Realm's look.
- **Under the message**, a chip per reaction with how many; yours is lit. Click a chip to add or take
  back yours; hover it to see who ("Renata Ruiz and You reacted with thumbs up").
- **Anybody who can read the conversation can react**, Announcements included; a raven only by its two
  people. The server checks the channel the message is really in.
- **Others see it within seconds** (the open conversation's 3-second check). A reaction is not a
  message: no unread count, no bell.
- **Needs migration 093** (`realm_reactions`). Until David runs it the chat looks exactly as before.
- Files: `assets/realm_react.js` (new), small hooks in `assets/realm.js`, `includes/realm_chat.php`,
  `realm_api.php`, `includes/auth.php` (`react` on the allow-list), `assets/realm.css`, `realm.php`.

## 2026-11-13 — The Realm: small animations *(no migration)*

**Asked by David**: "let's create some basic animations for when you: teleport, open a chest, access
the book shelf, open your profile, get a praise, are idle (zzzz), talk with voice or in voice chat".

- **Teleport:** a ring of sparks and a beam where you were, and the same closing in where you land.
- **Chest:** the lid lifts and gold coins hop out, then your purse opens.
- **Bookshelf:** pages flutter up off the shelf, then your library opens.
- **Portrait:** a light sweeps across the frame with a few violet stars, then the profile opens.
  The window for these three now opens about half a second after the click, so the animation shows.
- **Praise:** a fan of stars opens over the person praised, in the colour of the kind of praise
  (Craft blue, Help green, Idea gold, Rescue red), for everybody who can see them.
- **Idle:** three Z's drift up and fade over a resting character, instead of one still Z.
- **Talking in a call:** sound rings leave the microphone mark and the ring at the feet breathes.
- Nothing moves for somebody whose computer asks for reduced motion; the windows then open at once.

## 2026-11-13 — The Realm: names behind the characters, and a reload keeps your place *(no migration)*

**Reported by David**, with a picture of "Renata" and "The Tavern" written across the characters
standing there: "these names should be behind the characters".

- **A character standing in front of a house's name or a place's name plate now covers it.** The
  names, the door marks beside them and the plates are painted as part of the map.
- A name still lights up blue when you point at its building, and buildings are clicked as before.
- The big land names (a show's name, "Anima Village") are unchanged and still sit on top.

**Asked by David**: "is it possible when you reload to be kept in the same spot or house where you
left?"

- **Reloading the Realm puts you back where you were**: in the same room, at the same place in it,
  or at the same spot on the map. It used to stand you outside the last door you arrived at.
- Remembered in the browser, per person, for 12 hours; after that you start at your own door.
- If the room's door no longer lets you in (it was sealed, the owner left, or it is ajar and you
  had been let in), you are stood outside it instead.
---

## 2026-11-13 — The Realm: the merchant in the Tavern, giving and swapping, and a starting purse *(migration 092, needs 090)*

**Asked by David:** "let's open a new thread for that" (the shop and prices), then, after the
choices were put to him a few at a time: "Agree to all three", "yeah let's move forward", "Yes,
build it".

- **A merchant stands in the Tavern.** Walk up to the counter and press Enter, or click. The window
  shows your own coins and eight things, each with its picture and price. You buy there and nowhere
  else; the server checks you are inside the Tavern.
- **Eight things, three prices.** 5 coins: the shield and swords, the crown, the feathered cap.
  12 coins: the crystal ball, the fox, the starry cloak. 25 coins: the throne, the small dragon.
  The crown, the cap, the fox, the dragon and the starry cloak are new drawings; the three office
  things were already drawn and waiting. Everything that was free stays free.
- **Buying asks first**: "Buy the throne for 25 coins? This cannot be undone." One of each per
  person, no selling back, nothing runs out and nothing is limited.
- **What you buy is yours for good.** Office things are then in the Decorate library ("Yours"),
  clothes and companions in Your character. Until then both places show the price and say "at the
  merchant", and Your character lets you try a thing on without being able to save it.
- **Private.** The chest now lists what you own, under your coins. Nobody else can see your coins
  or your list, only what you wear and what stands in your office.
- **Giving and swapping** (David: "let's build the giving and swapping"). While somebody stands
  where you are and you own something from the merchant, a "Give or swap" button appears. A gift:
  the other person accepts or says no thanks. A swap: the other person chooses one of their own
  things to give back, and you agree or not; nothing moves until both have. Only bought things
  change hands, face to face, one of each still holds, and a thing that leaves you comes off your
  character and out of your office. Only the two of you see any of it. An offer ends after five
  minutes, or if one of you walks away.
- **Everybody starts with 5 gold and 5 mana** (David: "let's also start with 5 gold and 5 mana for
  all the new people landing in the realm", "includeing renata and myself"). Given once to every
  person, the next time their chest or the Realm is opened after migration 092 has run. Gold went
  live while this was being built, so it is a mark on each purse: purses that already exist get
  it too, on top of what they hold (mana stops at 5).
- **Not in this version:** things drawn by the studio's artists, new things arriving with a notice.
- **Built on PR 229** (gold, migration 090), which was merged on 2026-11-13.
- **Bought things do not stand in a show's camp**, only in your own office (my choice; camps
  arrived from another pull request while this was built).
- **Not verified:** PHP was never run here. The screen was tried against a pretend server
  (buying, refusing, trying on, placing the throne, the chest, and a gift and a swap between two
  pretend people); real coins, the Tavern check, the one-of-each rule in the database, things
  really changing hands and coming off a character need David and Renata on the live site.
  Saying no thanks, calling an offer off and walking away mid-offer were not tried at all.

---

## 2026-11-13 — The Realm: praise, mana and gold, first version *(migration 090)*

**Asked by David:** "people should be able to praise with a spell or something people doing a good
job" (2026-11-12), and on 2026-11-13, after agreeing the rules of a praise: "Let's build it".

- **Praise somebody standing where you are.** A Praise button appears on the map when another
  person is in the same place as you, inside the same room or at the same spot outside. Choose who,
  what for (Craft, Help, Idea or Rescue) and a line: one of the ready-made ones, or your own, which
  can name the work.
- **It costs 1 mana and lands at once.** Everybody in the Realm sees a notice within seconds, and
  the praise is kept in the receiver's profile (the portrait in their house), with a count per kind.
- **Mana comes from logging your time**: one for each working day you log, up to 5. A day can be
  logged until noon of the next working day. Weekends, studio holidays and booked days off neither
  earn nor break the run.
- **Gold is counted now**, and the chest shows it: one coin for every five working days logged in a
  row, and one coin the first time each person praises you in a week. Only you see your chest,
  and it lists the rules for earning mana and gold under your balance.
- **Approved work pays too** (David, 2026-11-13: "1 gold for each approved, and if you approved on
  time based on the task due dates you receive 1 mana and 1 gold"). Each task of yours that is
  approved gives 1 gold, and 1 mana as well when it is approved on or before its due date. A task
  pays once, and statuses loaded by an import do not pay.
- **Not in this version:** anything to buy with gold, giving and swapping
  things, the Herald, and a keepsake drawn in the office. The chest says there is nothing to buy yet.
- **Not verified:** PHP was never run here. The screen was tried against a pretend server; the real
  counting of time logs and the face to face check need David and Renata on the live site.


## 2026-11-13 — The Realm: what is always in a show's camp *(migration 091)*

**Asked by David:** "for all the project camps, let's always have the following: A bar with the
finished tasks and the progress for 'slaying' the project. A kind of papyrus on the wall so they
can see live the brief of that project. A calendar to visualize the timeline. A checkbox list so
they can see the production tracking, to see all the shots and their status in the checkbox.
Decorate is also available but only one item per person."

- **The slaying bar** runs across the top of every camp: a sword, a bar that fills green as tasks
  are finished and stays red for what is left, a dragon's head at the far end, and the numbers
  beside it (248/400). Click it for the percentage and how many are to go. It is the same count as
  the show's progress capsule on the project list: tasks approved out of all tasks.
- **The scroll** opens the show's Brief on paper: the client, the ask, the deliverables, the
  references (web addresses become links), the notes and the attached files by name, with a
  button to the full Brief in Anima. The client's contact is not shown.
- **The calendar** opens the show's whole Timeline chart, the "General, pipeline steps" widget
  itself (David, the same day: "let's bring the whole timeline as the attachment, the whole
  widget"): every step's bar with its progress, the arrows between steps, the milestones, the
  today line, zoom, and the PNG and PDF downloads, with the milestones list under it and a button
  to the full Timeline. It is Anima's Timeline page shown in a frame (`timeline.php?embed=1`), so
  it cannot differ from the Timeline, and nothing on it can be moved from the camp.
- **The board** opens Production tracking as Anima draws it: a row per shot, a small square per
  step in the status's colour, a dash where a step does not apply, the DONE count, the legend of
  the show's own statuses, and the three phases (Pre-production, Production, Post-production).
  The header and the shot names stay put while a long show scrolls.
- **One decoration each.** Decorate in a camp offers the house library; each person may stand one
  thing, move it and take it out. Nobody can touch somebody else's, except that Production and
  admins can take any out. The fixtures cannot be moved or covered.
- **Read only.** Nothing in a camp changes a status, a date or the brief.
- **Who sees it.** Only somebody who may see the show. The scroll and the board only while their
  own switch in Anima (Brief, Production tracking) is on for them. The calendar is for everybody
  on the show, artists included, although their Timeline switch is off (David, asked: "Yes, show
  artists"); the button to the full Timeline is offered only to those who have that switch. Somebody from another show can
  still walk into the tent and sees the furniture with one sentence, and no data.
- **Until migration 091 runs** every camp has its fixtures and windows, and Decorate says it needs
  a database update.
- **Not verified:** PHP was never run; real show data was never seen; nobody could log in to try
  it on live. Tried in a stand-in page with made-up data.
## 2026-11-13 — The Realm: what somebody says is in front of the names of things *(no migration)*

**Reported by David**, with a picture of "Your tasks" and "Your profile" sitting on top of a speech
bubble: "let's make sure the names of the objects are behind the dialogues".

- **A speech bubble now covers the name of the bookshelf, the chest or the portrait** where it
  reaches it. The name comes back when the bubble goes. The thing itself still works when clicked.
## 2026-11-12 — Commercial: the CRM *(migration 089)*

**Asked by David:** "can we incorporate this to anima?", about the CRM he built as a prototype.

- **A Commercial button in the top bar**, with six tabs: **Prospects** (every company at Contacted,
  its people listed under it, and an outreach summary for 7, 30 or 90 days or all time),
  **Pipeline** (Interested and later, grouped by stage, Won and Lost folded, a stage strip that
  filters), **Follow-ups** (Overdue, Today, Next 7 days, Later, Not set, with +1d and +1w),
  **Clients** (one row per company), **Proposals** (a board you drag cards across) and **Quotes**
  (line items, discount and tax, numbered Q-2026-001 and on).
- **A strip of five figures** on every tab (prospects, open pipeline, weighted forecast, won this
  quarter with win rate, overdue follow-ups) that follows the filters. Filters are remembered per
  person, in their browser.
- **The rules, kept exactly:** one lead per company with many contacts; stage odds of 5, 25, 50, 75,
  100 and 0 percent; every stage change logged; a proposal marked Sent moves a Contacted or
  Interested lead to Proposal; a quote marked Approved sets the deal value; logging an email, call,
  networking or meeting sets the last-touch date.
- **CSV import and export.** Upload or paste; columns matched by name; rows grouped by company; a
  company already here gets the new people; anyone already saved is skipped; a preview before
  anything is saved. Export writes one row per contact in the same format.
- **Who:** the new "Commercial" switch on Users → Access. **Administrators only** to begin with;
  Production can be switched on later, by role or by person. Everybody who can open it can edit.
- **Sales, not show budgets.** These are what the studio is selling. Nothing here reads or changes
  a show's budget, costs or the finance database, and a won deal does not create a project. USD
  throughout.
- **Not in this version:** Gmail sync (the contacts and activity are ready for it), a client's
  proposals and quotes inside Clients, PDF quotes, reminders for overdue follow-ups.

## 2026-11-13 — The Realm: share your screen in a call *(migration 088)*

**Asked by David:** "let's discuss the option to share your screen while in a voice chat", then,
after the choices were talked through, "Yes, build it".

- **Share screen**, a button in the room's bar once you are in a call. The browser asks what to
  show, every time: a tab, a window or the whole screen. That choice is the sharer's ("They can
  share the whole window if they want").
- **It is for looking at a still thing together**, 2 to 5 people: a board, a paused frame, a
  timeline, a file. The picture is kept sharp and slow (up to 1280 by 720, 5 pictures a second),
  so text reads well and playing footage looks poor. Footage goes to a Reviews link, a big meeting
  to Google Meet.
- **One person at a time.** While somebody shares, nobody else is offered the button. If two press
  it in the same second, the first holds the screen and the other is told who was first.
- **Where it shows:** a large panel over the room, under the room's bar, with **Full screen** and
  **Back to the room** (then **Show screen** in the bar brings it back). A small screen is drawn
  beside the sharer's character.
- **Only the people in the call see it.** Somebody who joins the call later sees it within a few
  seconds. Somebody in the room who has not joined reads "Renata is sharing a screen, join the
  call to see it."
- **It ends** when the sharer presses Stop sharing (in the bar, on the red band, or the browser's
  own button), leaves the call, leaves the room or closes the page.
- **The sharer cannot miss it:** a red band across the top of the page, "You are sharing your
  screen", with Stop sharing on it, for as long as the screen is out.
- **No sound from the screen, and nothing is recorded.** The picture goes straight from the
  sharer's browser to each viewer's, like the sound, and never through Anima's server.
- **If it cannot get through** to one person, the sharer is told who, the others keep seeing it,
  and the sound is not affected: the picture travels on its own lines.
- **Computers only for sharing.** A phone has no Share screen button; it can watch.
- **Not in this version:** taking over from the current sharer (they press Stop first), and sound
  from a shared tab.
- **Not verified:** PHP was never run. A real screen, two real people on two networks, a weak
  upload, Firefox and Safari are all untested; three stand-in people in one browser were. See
  `docs/DECISIONS.md`.
- **Database:** migration 088 (two columns on `realm_voice`). Until it runs calls work as before
  and there is no Share screen button.

---

## 2026-11-13 — The Realm: "Join call" instead of "Join voice" *(no migration)*

**Asked by David:** "let's change 'Join voice' for 'Join call'".

- **The button in a room reads Join call**, and once in, **Leave call**. Mute is unchanged.
- **Every sentence about it says call:** "Renata is in a call.", "In a call with Tim.", "2 inside,
  2 in a call" in Places to meet, "The call is full, 5 people are talking.", and the messages when
  something goes wrong (microphone blocked, connection lost, moved to another window, database
  update needed).
- **Nothing else changes.** How a call works is as it was on 2026-11-12. In the code, the tables
  and the requests the word is still "voice"; older entries below keep the wording of their day.
- **Not verified:** PHP was never run; the browser side was checked in a stand-in copy of the page.

---

## 2026-11-13 — The Realm: walk around inside a room, and see each other walk *(migration 087)*

**Asked by David:** "let's also have the option for the avatars to move freely inside each house".
Asked whether the others should see it: "Yes", then "let's make see other people walk a feature
across the board".

- **Inside any room your character walks**, in every house and every place to meet: the arrow keys,
  or click a spot on the floor and it finds its way round the furniture.
- **Walls and furniture are solid**, including whatever an owner placed when decorating. You can
  step behind a tall thing and it covers you, as a house does on the map. The bar, barrels and
  tables of the Tavern, the Council Hall and the war rooms now behave the same way.
- **The door is the way out.** Walk onto the strip of light at the bottom of the room and you
  leave. Escape and Leave room still work. You come in at the door, not at a fixed seat.
- **What belongs to a person follows them:** the speech bubble, the voice mark and speaking ring,
  the resting Z, the companion, and a small mark under your own feet.
- **The bookshelf, the chest and the portrait** still answer a click. Standing next to one lights
  its frame, and Enter opens it.
- **While the message box is empty, the arrow keys walk** instead of doing nothing in the box.
- **Others see you walk, in rooms and on the village map** (needs migration 087). Your character
  is shown walking to where you are, one to three seconds behind. Somebody arriving at a building
  or walking into your room now shows within seconds instead of at the next 25-second heartbeat.
- **"In the same room" is still the rule** for voice, and for praise and trades when they come.
  Where exactly you stand is for show and decides nothing.
- **Until migration 087 runs** you can walk inside a room but only you see it, and everybody else
  stands where they stood before.


## 2026-11-12 — The Realm: decorate your office, with a chest and a portrait *(migration 086)*

**Asked by David:** "let's start with decorate my office. Let's all start with the same basic look
and they can modify it from a library of free and opt to buy new stuff. All of them should have at
least these: Book shelf: for tasks. Treasure chest: to check their gold. A portrait in the wall: so
they can see theirs and others bio and profile from Anima, and update it."

- **Everybody's office starts the same**: two windows, a bookshelf, a portrait, a desk, a chest and
  a rug in your cloak's colour. Cottage, Tower and Forge are now only the outside of a house.
- **Decorate**, a button at the top of your own house. Drag a thing to move it, or pick it and use
  the arrow keys. Add things from the library along the bottom, remove what you do not want, and
  choose the wall, the floor and the rug. Nothing changes for anybody until you press Save.
- **The library has 20 free things** (windows, banners, a clock, wall candles, a potion shelf, a
  map, a hearth, a desk, armchairs, a table, plants, barrels, crates, candle stands, an anvil, a
  telescope, a cauldron) and **three marked "Costs gold, later"** (a shield and swords, a crystal
  ball, a throne), which cannot be placed until gold exists.
- **Three things are in every house and cannot be removed**, only moved: the **bookshelf** (your
  tasks, as before), the **treasure chest** (your gold) and the **portrait** (your profile).
- **The chest** says there is no gold yet, and how it will be earned and spent when it arrives.
- **The portrait** opens the profile from Anima's Home: name, role, bio and picture. In somebody
  else's house you see theirs; in your own you can change your phone, bio and picture, and it
  changes on Home too. Your picture shows inside the frame on the wall.
- **Visitors see your office as you saved it.** Only you can change it.
- **Needs migration 086.** Until it runs every house shows the starting room and Decorate says it
  needs a database update; the chest and the portrait work straight away.

---

## 2026-11-12 — The Realm: voice in every room *(migration 085)*

**Asked by David:** "let's start working on the voice chats".

- **The people inside the same room can talk.** A house, the Tavern, the Council Hall, a show's war
  room: one rule everywhere. Up to five at a table ("I think is fine 3-5 people talking
  informally"). A house still needs its door open, or a knock and being let in.
- **Nobody is heard by surprise.** Walking in never opens a microphone. The room's bar has **Join
  voice**; the browser asks for the microphone the first time. Once in: **Mute** and **Leave
  voice**. Walking out of the room, or the door closing on a visitor, hangs up.
- **You can see it.** A small microphone beside each character who is in voice (struck through in
  red while muted), green with a ring at the feet while that person is speaking. On the map, a
  green line under the head of anybody in voice inside a building, and "2 inside, 2 in voice" in
  Places to meet.
- **The sound goes straight from one browser to another**, encrypted by the browsers. It never
  passes through Anima's server and nothing is recorded.
- **One outside service, agreed by David:** to find each other across different networks each
  browser asks Google's free address-lookup service what its own internet address is. No sound and
  nothing of Anima's goes to it, and it is only contacted while somebody is in voice.
- **Plain messages when it cannot work:** microphone blocked, no microphone, a browser too old, a
  full table, and a connection that could not be made (tried twice, then said, with what to do).
- **Load:** somebody in voice asks the server once a second; a five-person call is about five
  small requests a second in total, and nobody outside a call pays anything.
- **Not in this version:** "Summon the Council" (the saved Google Meet link for bigger meetings),
  a relay for strict networks, desktop notifications and sounds.
- **Not verified:** PHP never run; real microphones, two real computers on two networks, and the
  hosting under once-a-second requests are all untested. See `docs/DECISIONS.md`.
- **Database:** migration 085 (`realm_voice`, `realm_signals`). Until it runs, Join voice is greyed
  out and says voice needs a database update; the rest of the Realm is unchanged.

## 2026-11-12 — The Realm: the focus music no longer crackles *(no migration)*

**Reported by David:** "there's a bit of noise in the lo-fi music, it sounds like if the speaker
was broken. Let's ... fix it".

- **What it was:** the lofi loop had a "record crackle" layer under it. Measured, it was about
  thirty sharp clicks a second, nearly as loud as the loudest note in the music, and it skipped the
  filter that softens everything else. That is what a torn speaker sounds like. Nothing was
  actually overloading: no sound ever went past full scale.
- **The crackle is gone**, not turned down.
- **The kick drum is gentler.** It was more than twice as loud as the chords and dipped very low,
  the kind of thump a laptop speaker rattles on. It is now about level with the chords and the
  bass. The snare is a little softer and duller too.
- **Every note and drum hit now starts and ends at silence**, so none can click, and the music
  passes a rumble filter and a safety limiter before the volume. At the top of the slider it peaks
  at about half of full scale, so no setting can distort.
- **The numbers, before and after** (30 to 60 seconds of the real code rendered in a browser, top
  volume): biggest sudden jump between two samples 0.43 of full scale before, 0.04 after; sudden
  jumps about 58 a second before, 1 to 2 after (those are the snare's own soft hiss); peak 0.70
  before, 0.45 after. At the default volume there are now none at all.
- **Not verified:** nobody has listened to it. The measurements say the fault is gone; whether it
  is pleasant to work to is for David's ears on the live site.

## 2026-11-12 — The Realm: a conversation can be laid over the map *(no migration)*

**Asked by David:** "can you have an arrow pointing left at the middle of the chat bar so there's an
option to extend it over the map?"

- **A handle on the conversation's left edge**, half way down, with an arrow pointing left. Click
  it and the conversation takes the map's place, so there is far more room to read and write. The
  arrow then points right, and a second click brings the map back.
- **The lists stay**: channels, people and places are still on the left, so you can switch
  conversation without narrowing first. Clicking a person's house or a place in the lists brings
  the map back, since that click is about the map.
- **Wide, the words keep to a readable column** in the middle instead of running the full width of
  a large screen, and pictures may show taller.
- **Your choice is remembered** on that computer, for the next conversation and the next visit.
- **The arrow keys do nothing while the map is covered**, so your character never walks, enters a
  house or leaves a room where you cannot see it.
- On a phone-width screen there is no handle: the conversation is already full width there.

## 2026-11-12 — The Realm: each task shows its status and due date, and the status can be changed there *(no migration)*

**Asked by David**, with a picture of the Production tasks table on My tasks: "work on how tasks
are seen in realm. I'd like to expand what we see for each task and include status, editable in
this context, and due date".

- **Each task in the Realm's task window now shows its status**, in the status's own colour, and
  **its due date**. A date that has passed is red, says "overdue", and tints the row, as on My tasks.
  A task with no date says "No due date".
- **The status can be changed there.** It is a dropdown when you may change it, and the same words
  as a plain label when you may not.
- **Who can change it to what is exactly what My tasks allows**: Production can choose any status of
  that show (and clear it); an artist or supervisor can move their own work to In progress or
  Pending review, nothing else. With "Set the status of my own task" switched off for somebody, or
  on a show that spells those two statuses differently, they see a label and no dropdown.
- **A task that becomes approved leaves the list**, as it leaves My tasks.
- **Also shown**: hours already logged on a production task, a card's reference (such as STU-38),
  "blocked" when the status is a blocked one, and a link that opens the task in Spell or opens the
  card, in a new tab so the Realm stays where it is.
- **My tasks was touched, and behaves as before**: its two status handlers were moved, word for
  word, into one shared file (`includes/own_status.php`) that both screens now call, so the rules
  cannot drift apart.
- **Not shown, on purpose**: the Log time box and priority. The window sits over the map and the
  clock already logs time; My tasks is one click away.

## 2026-11-12 — The Realm looks like Anima *(no migration)*

**Asked by David:** "let's do a whole pass on the UI aesthetics and try to match it closer to what
anima has already, it should feel like we're in the same universe".

- **Anima's top bar**: the same mark, "Anima | Realm", and the same navigation buttons (Home,
  Spell, Realm, My tasks), each shown only while its switch is on. Your name is at the right.
- **Anima's colours, in the same roles**: the near-black ground and raised panels, sky blue for
  anything you press, spring green for an open door, amber for ajar, red for sealed. The night-blue
  and gold are gone from the frame.
- **Anima's type and shapes**: the same typeface (no more serif headings), the same corner radii,
  hairline borders, and a shadow only on what floats (the house card, notices, windows).
- **Buttons are Anima's buttons**: a blue fill for the main action, a blue outline for the rest.
- **The map is untouched**: it stays a small pixel world inside Anima's frame. Its place names now
  use Anima's blue, and the space around a room is Anima's black.
- Nothing works differently; this is how it looks only.

## 2026-11-12 — The Realm: your tasks are on the bookshelf, and the music is lofi *(no migration)*

**Asked by David**, circling the bookshelf in his house: "let's change the focus button to this
library where all our 'tasks' will be. If you click on that shelf you'll see all your tasks and you
can decide which one to work on". And of the music: "can we try something more lofi?"

- **Click the bookshelf in your own house to see your tasks** and start the clock on one. It carries
  a small "Your tasks" tag, and every kind of house has a shelf (the forge gained one).
- **The Focus desk button has left the top bar.** A button appears there only while a clock is
  running ("Focus 18:42"), so the time can be seen and stopped from anywhere in the village.
  Somebody with no house yet keeps a "Your tasks" button, since they have no shelf.
- **The music is now a lofi loop**: mellow chords, a soft bass, a slow dusty beat, record crackle.
  Still made by the page itself, with the same switch and volume.
## 2026-11-12 — The Realm: a notice is never hidden behind an open window *(no migration)*

**Found while testing the focus desk:** with the Focus desk open, "... is knocking at your door"
appeared behind it, dimmed, and could not be clicked until the desk was closed.

- **Notices now sit on top of whichever window is open** (the Focus desk, Your character, the
  picture viewer) and can be answered there. They go back to the corner of the page when it shuts.

## 2026-11-12 — The Realm: a name in the People list opens your ravens with them *(no migration)*

**Asked by David**, pointing at Renata's name in the list while she was away: "clicking here
should automatically open the ravens with Renata".

- **Clicking anybody in the People list opens your ravens with them**, whether or not anything is
  unread and whether or not they are in the Realm. It still finds their house on the map.
- Your own name selects your house, as before.

## 2026-11-12 — The Realm: a focus desk, with the timer and soft music *(no migration)*

**Asked by David:** "how can I change to in focus time? I think we should play a soft music while
on focus and maybe list all the pending tasks you have in anima? With the option to start the
clock."

- **A Focus desk button in the Realm's top bar** lists your open work, the same tasks and cards My
  tasks shows, each with a Start button.
- **Start begins Anima's own timer**, the one My tasks runs: a 25-minute focus block, then a break.
  There is one clock, so the hours logged from the Realm are the hours My tasks shows. Stop logs
  the minutes so far, and the message says what was written.
- **Your door seals itself while a focus block runs** and opens again when it stops or becomes a
  break. Other people already see smoke over the house of anybody in focus.
- **The button shows the clock** ("Focus 18:42", "Break 4:10"), so it is in sight with the desk
  shut.
- **Soft music during a focus block**, made by the page itself: no audio file, nothing loaded from
  another site. A switch and a volume in the desk, remembered on that computer. Two bell notes mark
  the end of a block.
- Still only for the Realm's testers (David and Renata).
## 2026-11-12 — The Realm: knock on an ajar door, and pictures open inside the Realm *(migration 084)*

**Asked by David:** "when a door is ajar, let's open the option to knock", and "the visualization of
the images in a chat should happen inside the realm not in a blank tab".

- **Knock**: standing at a door that is ajar, the card's button is Knock. The owner gets a notice,
  "Renata is knocking at your door", with **Let in** and **Not now**. Being let in walks you inside.
- **Face to face**: a knock is only taken from somebody standing at that door. A raven is the way
  to reach somebody from elsewhere.
- **A knock waits two minutes.** Unanswered, the visitor is told there was no answer. Being let in
  lasts ten minutes, so stepping out and back needs no second knock.
- **Somebody knocking counts on the Realm button** in Anima's top bar, with unread ravens.
- **A picture in chat opens in a viewer inside the Realm** (click it; Close, Escape or a click
  beside it shuts it), not in a new browser tab.
- **Until migration 084 runs**, an ajar door's card says knocking needs a database update.

## 2026-11-12 — The Realm: speech bubbles no longer cover each other *(no migration)*

**Reported by David**, with a screenshot of two bubbles on top of one another: "is there a way we
can avoid overlapping bubbles?"

- **The newest bubble stays just above its speaker; an older one that would touch it is lifted
  clear**, with a line down to its own character so it is still plain who said it.

## 2026-11-12 — The Realm's chat: pictures and tagging people *(migration 083)*

**Asked by David:** "let's also allow images and tagging people possible in all chats".

- **A picture in a message**: the + button beside the chat box, or paste an image straight into
  it. One per message, PNG, JPG, GIF or WebP, up to 5 MB, with or without words. It shows in the
  conversation and opens full size in a new tab.
- **A picture is as private as its conversation.** One sent by raven is served only to the two
  people in that raven; one in a show's channel only to people who may see that show.
- **Tagging**: type @ and pick a name (arrow keys and Enter, or click). The tagged name stands out
  in the message, and your own is highlighted.
- **Being tagged in a channel rings your bell**: "David tagged you in The Tavern in the Realm",
  once per person and place until read. Not for ravens, which already ring.
- **Until migration 083 runs**, chat works as before: no + button, and a tag is only text.

## 2026-11-12 — The bell refreshes itself, for everybody *(no migration)*

**Asked by David:** the bell "only refreshes when a page loads ... Can we change that behavior to
be more real-time and get those notifications?"

- **The bell beside your name now updates every 30 seconds without a reload**, and the moment you
  come back to the tab: the count, and the list inside. For every kind of notification
  (assignments, mentions, status changes, review notes, reminders, ravens) and for everybody.
- **Asking marks nothing read.** Only opening the bell does, as before.
- **The list is not redrawn while the bell is open**, so a row cannot move under the cursor.
- A page in a background tab does not ask.
- One side effect: on Users, "Last seen" now counts a page left open and in front as that person
  being here (it used to need a click).
## 2026-11-12 — The Realm: characters say what they write, in a speech bubble *(no migration)*

**Asked by David:** "when two or more characters are in the same space inside a house or project,
let's make the avatars 'say' the text they sent through chat in a dialogue bubble".

- **Inside a room, a message written in that room's conversation appears over the speaker's
  character** for seven seconds: the place's channel in the Tavern, the Council Hall or a war room,
  and your ravens with the owner in somebody's house. Yours too.
- **Only what is said while you are in the room.** Walking in does not replay the history. Up to
  three lines; the chat panel keeps the whole message.
- Somebody writing in a channel from elsewhere has no bubble: they are not in the room.

## 2026-11-12 — The Realm tells you about a raven wherever you are in Anima *(no migration)*

**Reported by David**, trying ravens with Renata: the count beside her name was "not working atm",
then "we don't get any notifications in anima", then "I do see a new counter here but I need to be
on that page", then "I can't click on that notification/counter/message".

- **The "Realm" button in Anima's top bar carries the unread count**, on every page, refreshed every
  20 seconds without a reload. The browser tab's title carries it too.
- **The bell rings for a raven whether or not the other person has the Realm open.** It used to
  stay silent for anybody with the Realm open in another tab. Reading the ravens in the Realm takes
  the line out of the bell's unread count again.
- **In the Realm, the count beside a name arrives within 8 seconds** (it rode the 25-second
  heartbeat), and a short message says who the raven is from.
- **Clicking a name that has a count, or that message, opens the ravens.** A name with nothing
  unread still selects the person's house, as before.
- Long channel names in the Realm's list end in an ellipsis and no longer run under the map.

## 2026-11-12 — The Realm, stage 2: written chat and ravens *(migration 082)*

**Asked by David:** "what's the next step? I'd like to see if we can open a chat or a voice chat".
Chat first: a voice call needs the same message delivery, and chat can be tried by one person alone.

- **Channels**, listed above the people: Announcements, The Tavern, Council Hall, and one for each
  show that holds a land. Read and written from anywhere, without walking there ("the Discord way").
- **Announcements** is read by everybody and written by Production and admins.
- **A show's channel** is listed only for people who may see that show.
- **Ravens**: a conversation between two people, opened with "Send a raven" on a person's house.
  Only those two can read it; there is no admin override.
- **Unread counts** beside each channel and each person, and in the browser tab's title.
- **Walking into a place opens its conversation**: a place's channel, or ravens with a house's owner.
- **A raven for somebody who is not in the Realm rings Anima's bell** ("Renata sent you a raven in
  the Realm"), once per sender until it is read. The bell says who, never what.
- **Until migration 082 runs**, the Realm works as before with no chat in it.
- **Not in this step:** the Herald news panel, images in messages, and knocks. Still limited to
  David and Renata (`REALM_TESTERS`).

## 2026-11-12 — The Realm is open to David and Renata only, for now *(no migration)*

**Asked by David:** "can you hard code the access to realm only to Renata and myself for the time
being? Jorik and Tim have access because they're admins but they are not suppose to see it just yet."

- **Only David and Renata have the Realm**, admins included: no button in the top bar and no page
  for anybody else. The list is `REALM_TESTERS` in `includes/features.php`.
- **The Realm switch on Users, Access does nothing while that list has names in it.** Emptying the
  list hands the Realm back to the switch (admins always, others by role or by person).

## 2026-11-12 — The Realm, stage 1: the studio as a village *(migration 081)*

**Asked by David:** "an epic fantasy office space where we can hang out, visit other artist's
offices, request meetings so they open up a voice chat ... something that mixes the fantasy world
of magic the gathering/lord of the rings, with slack/discord."

- **A new full-screen page, `realm.php`** (a "Realm" button in the top bar): a pixel-art map with
  one village holding everybody's house, and each active show as a piece of landscape around it
  (peaks, wood, ashlands, lake, moor). Land with no show lies under a mist with a signpost.
- **A character on the map means that person is here now.** Resting (dimmed, with a Z) after 25
  minutes without touching the page; away (dark house, no character) once the page is closed.
- **Door status on every house**: open, ajar or sealed, shown on the door itself, by a lantern
  above it and in the list of people. You set your own from the top bar.
- **Walking**: arrow keys, or click a building and choose Walk there or Teleport. Houses, water and
  the peaks are solid, and a character behind a building is covered by it.
- **Going inside**: your character walks in through the door and the view changes to the room,
  showing who is there. From the map, the heads of whoever is inside show above the building.
  Somebody else's house can be entered only while their door is open and they are home.
- **Your character**: cloak colour, headwear, companion and the kind of house, from "Your character".
- **A smoke plume** rises from the house of anybody whose Pomodoro is in a focus phase.
- **Off for every role to begin with** (Users, Access, "The Realm: the studio village"). Admins
  always have it; switch it on by person to test, by role when it is ready. Never for clients.
- **No chat, voice, praise or Slack yet.** Those are the next stages; see `docs/ROADMAP.md`.
- **Until migration 081 runs**, the page says the update is waiting and draws nothing.

## 2026-11-12 — Days off: a Bookings tab for everybody's days away *(no migration)*

**Asked by David:** "let's create a calendar for days off so anima can register those days", and
"let's include it as a tab in the bookings page".

- **A Days off tab on Bookings**, beside Timeline and Calendar (`bookings.php?tab=days-off`): a
  month, one row per person, a column per day. Weekends and studio holidays are greyed; today is outlined.
- **Drag across a person's days** to add days off, with a reason (Holiday, Sick, Personal, Course,
  or anything typed). **Click a day off** to change its dates or reason, or remove it. Each reason
  has its own colour. A list of the month's days off, and an *Add days off* form, sit under the grid.
- **Filters:** a show (default: everybody on a running show; or everybody in Anima) and a department.
- **Who:** whoever can open Bookings sees it (Production, admins and supervisors by default); only
  Production and admins edit, through Bookings' existing *Edit* switch.
- Saves use the same rules as the person page, and the flash says to re-run the schedule. The
  scheduler, Home's missing-log days, Bookings' stripes and the Realm streak all read the same days.

## 2026-11-11 — Invoice payments: every invoice waiting to be paid, in one list *(no migration)*

**Asked by David:** "an invoice payment tab/button at the top next to reviews for Jorik. It should
list all the pending invoices, access to the pdfs, amounts, positions, names, dates and status so
Jorik can easily check them, pay each one of them [...] and then that invoice disappears from the
filter".

- **An Invoices button in the top bar**, beside Reviews, for administrators, with a count of the
  invoices waiting to be paid. It opens **`payments.php`**.
- **One row per invoice, on every show:** who, show and position, their invoice number and a link
  to the document, period, received and due dates (late ones in red), the amount in USD (a non-USD
  contract shows its own currency too), status and notes. Total waiting at the top.
- **Mark paid**, with the date editable (today by default), moves an invoice from *Waiting to be
  paid* to *Paid*. Nothing is deleted. *Expected*, *Paid* and *All* are one click away, and a paid
  one can be set back ("Not paid after all").
- **A monthly invoice split across shows is one row**, its shows and positions listed, and paying
  it pays every line (the same as Monthly invoices).

## 2026-11-11 — The invoice template: Anima fills in each freelancer's monthly invoice *(finance_install_18)*

- **Home → Invoice and billing → Make my invoice** opens the month's invoice, filled in from the days
  logged on every show: invoice number (suggested `MANA-2026-11-ABC`, editable), date of issue,
  period, **Billed to** (Mana / Saga Productions LLC), **From**, one table of lines (project · position,
  days worked, unit cost, qty, amount), the invoice total in USD, notes and bank account details.
  **Print or save as PDF** turns it into the PDF to email to accounting@mana.tv. No PDF library.
- The layout follows the two invoices David shared as good examples. A non-USD contract shows both
  amounts at the project's fixed rate ("$2,080.00 (£1,600.00)"). A per-second or flat-fee line has an
  amount box to fill in from the statement, and the total adds it.
- The artist's legal name, job title, email, address, tax ID, bank details and payment notes are
  saved once, in the **finance database**, and go on every month's invoice. Only the person and
  administrators can see them; the panel says who last changed them.
- Admins open anybody's from **Finance → Monthly invoices → (person) → Open their invoice template**.
- Salaried staff have no invoice, as before.
- Needs **finance_install_18** applied from migrate.php → Finance database updates for the details to save.
  Until then the invoice still fills in its lines and prints without them.


## 2026-11-11 — Home: show references are buttons, and none goes to Dates & headcount *(no migration)*

- On Home → Your shows, References are now buttons: **Spell**, **Brief**, and **Naming convention**
  (the Brief, at its naming section). "Standards" is gone: it led to the retired ideal-quotas page,
  which forwards to Dates & headcount.

## 2026-11-11 — Finance database updates apply from migrate.php *(no migration; finance user needs CREATE/ALTER/INDEX)*

**Asked by David:** "why do I need to paste so many codes to the DB when we used to do it through the
migration system?"

- **`migrate.php` has a second section, Finance database updates**: every `finance_install_NN.sql`
  from 02 up, which are applied, which are waiting, and one **Apply finance updates** button. No more
  pasting into phpMyAdmin.
- **Files you already imported by hand are recognised** by the tables and columns they add, recorded
  as "imported by hand" and never run again. A file only partly there stops the run and offers
  **Mark as done**.
- **What is applied is kept in a new `finance_migrations` table** in the finance database, created
  by the first run.
- **The finance user needs CREATE, ALTER and INDEX rights.** The page checks first; without them it
  says what to tick in cPanel → MySQL Databases and runs nothing.
- **The "database updates waiting" banner counts finance updates too** (admins only, refreshed every
  ten minutes).
- Only the very first `finance_install.sql` (setting finance up at all) is still imported by hand.

---

## 2026-11-11 — Reminders to log time reach the desktop too *(no migration)*

- Anima now asks once, with a small card: **Get Anima reminders on your desktop?** with **Turn on**
  (the browser then asks to confirm) and **Not now** (asked again in two weeks).
- Once allowed, a reminder to log time (the 5 pm one, or one sent from Log reminders) also arrives as
  a desktop notification when Anima is in a background tab or another window is in front. Clicking it
  brings Anima back. The page keeps checking in the background (every five minutes) only for people
  who allowed it.

## 2026-11-11 — Reminders to log time: a 5 pm pop-up, and an instant one from an admin *(migration 080)*

- **At 5 pm studio time**, on working days, anyone on a show who has logged nothing today gets a pop-up
  in the bottom-right corner: "You haven't logged today", with **Log my time** (goes to My tasks),
  **Remind me in an hour** and **Dismiss**. Not on weekends, studio holidays or their own days off,
  and not for anyone with no show that day. Salaried staff get it too. It also leaves a line in the bell.
- **Send one now:** Users → **Remind people to log time** opens **Log reminders**, which lists
  everyone, who is on a show today and how much they have logged, with the people who have logged
  nothing already ticked. A line from the sender and an **also email them** tick are optional. The
  pop-up shows on their open pages within a few minutes and waits in their bell. Every reminder sent
  is listed: when, by whom, to whom, emailed or not, how many have put it away.
- Two new access switches on Users → Access: **Reminders to log time** (who gets the pop-up) and
  **Send a reminder to log time** (admins always; Production by default).
- Needs **migration 080** for sending one and for the bell line. The 5 pm pop-up works before it runs.

## 2026-11-11 — Salaried staff: a monthly salary, and the day rate worked out from it *(finance_install_17)*

- On the person page, **Terms and contract** has a **Monthly salary** box for anyone ticked Salaried on
  the Users page (or who already has a salary). With a salary, the day rate is **salary ÷ 21 working
  days** (3,500 → 166.67/day), greyed out with "Salary calculation", and cannot be edited there.
- Every page that prices a day uses it: the expense projection, the artist statements, invoices.
  On the projection the rate box is greyed out and says "salary calculation"; the quick edit
  refuses, and a bulk rate leaves salaried people alone and says so.
- Needs **finance_install_17.sql** imported by hand into the finance database. Until then the box
  says so and every rate works as before. Asked by David for Junior.

## 2026-11-11 — Artist statements: one row per position, Position at the far left *(no migration)*

- Somebody on two or more positions (slots in the Staffing tab, or a supervision position) now gets
  **a row per position**, each with that position's planned days, logged time, approved seconds,
  rate (its own contract, else the person's default) and the invoices whose step is that position.
  **Position** is the first column (David).
- Anything that belongs to no position they hold (time on cards, an invoice with no step) goes on
  their supervision position if they have one, otherwise on an **"Other work"** row.
- One position, or none, is one row with the same figures as before. The Total row counts people
  and rows; the filter's **Over-invoiced** now means invoiced more than the logged work is worth.

## 2026-11-11 — Every merge also deploys to the new host, anima-mana.com *(no migration)*

- A second deploy job sends each merge to KnownHost as well as the old host, until the cut-over.
  It uses its own secrets (`KH_FTP_*`) and skips itself until they are set; the same files are
  never sent (config.php, uploads, sessions, docs, tools).

## 2026-11-11 — Artist statements count days typed from Finance *(no migration)*

- Days an admin types with "+ days" on the Expense projection's Actual days now show on that
  person's Artist statement, on Home's Invoice and billing tab and on Home's show card, whatever
  date they carry. Before, the statement only counted time dated inside the person's contract
  dates, and a typed entry is dated the day it was typed: Dan Elder's 8 days on MSD (typed
  11 Nov, contract 22 Oct – 5 Nov) showed as 0 there while Actual days said 8.
- An artist's own logging is still counted only inside their dates, as before.
- On a per-second rate, typed days show in the hours and days but add nothing to "Earned so far":
  approved footage is what that rate pays for.
## 2026-11-11 — Artist statements: Position column and filters *(no migration)*

- A **Position** column next to Artist: the step or supervision position each person holds, the
  names invoices use (one per line for somebody on two; "—" for logged time with no position).
- A bar above **Artist statements** (Finance management): **search by name**, **position**, **rate** (per day,
  per second, flat fee; only the kinds somebody on the show is paid in), **status** (left to invoice,
  invoiced ahead of logged, nothing logged, settled = nothing left and everything earned invoiced) and **on the
  show** today or on a chosen date, from the Dates column (a row with no dates is never hidden).
  "Showing N of M" and a **Clear** link (David).
- **The Total row follows the filter:** it adds up only the rows showing, labelled "3 of 23 people
  · filtered", and goes back to the server's own total when the filter is cleared. Days left is counted too.
- Done in the browser on the rows already drawn: no figure or query changed. Each viewer's filter
  is remembered in their own browser, per show.

## 2026-11-11 — Artist statements: Days left, and Left to invoice is the work still to do *(no migration)*

- A **Days left** column (days planned less days logged) on Finance management → Artist statements,
  on each statement and on the artist's Home. Logging past the plan reads **"2.5 over"** in amber.
- **Left to invoice** is now the planned work not yet logged, at the person's rate: days left × a day
  rate (× hours per day for an hourly rate), seconds not yet approved × a per-second rate, and for a
  flat fee the fee less what has been invoiced. It never goes below zero. Until now it was "earned
  minus invoiced", which showed −900 for anyone who invoiced before logging time.
- Invoices ahead of the logged time are still flagged: **"ahead of logged"** under Invoiced on the
  list, and a note on the statement.

## 2026-11-11 — Kick-off vs now: pick both versions, paired columns *(no migration)*

- **From / to pickers** at the top of Kick-off vs now: any recorded version on the left, a later
  version or Now on the right (David). Old `&with=` links still open what they did.
- **By step** (and the other compared lists): Tasks, Starts and Ends each split into a kick-off |
  now pair (headed "v1" / "Now", or "Kick-off" / "Now"), one value per cell. A cell used to read
  "2 Sep → 26 Oct", which looked like a start and an end. The figure that moved is bold, a line
  divides the pairs, and the table no longer stretches across the page.
- **Timeline as bars:** the Timeline's steps are drawn on one calendar, a solid bar in the step's
  colour for the kick-off dates and a faded bar of the same colour under it for now, with month
  lines and today marked (David). Hover a bar for its dates; the table folds away underneath.
  Steps saved before today have no colour stored and take it from the project as it is now.
- **Cost beside Shots and assets** (administrators only): two columns, kick-off cost and now cost,
  from the expense projection's labour step by step. A step for all assets is shared across the
  types by count, and a step for shots and assets is split by count (David's choice). Project-wide
  steps are left out and their total is noted under the table.
- **Budget, days and Time logged, days** in Setup (administrators only), kick-off and now, from
  the budget pool stored with each side's money, to see at the end how much more or less time was
  paid for than budgeted.
- **Workflow list removed** from Kick-off vs now and the frozen view (David). The step links are
  still saved with each kick-off, only not shown.
- **Committed so far** row in Finance management, under Invoiced so far: the Overview's figure
  (every invoice plus logged days not invoiced yet). Kick-offs saved before today show "—" (David).
- **Changes grouped by step:** every compared list keeps one pipeline order, so a new row sits
  beside the rows of its step (all of Animatic, then the next step…) instead of all additions
  trailing at the bottom (David).
- **Filter by step or person** at the top of Kick-off vs now: shows only the rows (and timeline
  bars) for one pipeline step or one person; the totals stay whole-show (David).
- **Finance management moved to the top** of Kick-off vs now and the frozen view (David).

## 2026-11-11 — Kick-off "Tasks not assigned" *(no migration)*

- The kick-off figure "Tasks with nobody on them" is now **"Tasks not assigned"** (David). Kick-offs
  saved earlier still hold the old label; it is renamed when drawn, so v1 and now stay one row.

## 2026-11-11 — Emails can name several reply-to addresses *(no migration)*

- `mail_reply_to` in config.php takes a list, `['david@mana.tv', 'tim@mana.tv']`, or comma-separated
  addresses; replying to any Anima email then goes to all of them. A single address still works.

## 2026-11-10 — robots.txt, and pre-flight checks privacy before the real certificate *(no migration)*

- `robots.txt` tells every search engine to stay out: Anima is a private tool behind a login.
- The pre-flight page's "Kept private" checks now ask this server directly and accept its temporary
  (self-signed) certificate, so they give a real answer on a new host before AutoSSL has run.

## 2026-11-09 — Ready to move hosts: pre-flight page, maintenance switch, one site address *(no migration)*

- **`preflight.php?key=…`** checks a host for everything Anima needs: PHP and extensions, upload and
  time limits, writable folders, both databases (and that they are kept apart), that includes/,
  migrations/, uploads/ and sessions/ cannot be read from a browser, and the outside services. Shut
  (404) unless `preflight_key` is set in config.php.
- **`'maintenance' => true`** in config.php stops the whole site with a "back shortly" page, before
  the database is touched.
- **`'site_url'`** in config.php: every emailed link (invites, @mentions, kick-off, hires) is built from
  it. Unset, links are built from the request exactly as before.
- `docs/HOSTING_MIGRATION.md`: the step-by-step move to KnownHost / anima-mana.com, and
  `tools/hosting/old-host-redirect.htaccess` to send old links to the new address.

## 2026-11-06 — "Artists" is now "Artists pool" *(no migration)*

- The top-bar link and the page title of the artist database read **Artists pool**. Same page,
  label only.

## 2026-11-06 — Projects list: no "My tasks" button *(no migration)*

- The "My tasks" button above the Projects list is gone. My tasks is still one click away in the
  top bar, on every page.

## 2026-11-06 — Projects list: text 20% bigger *(no migration)*

- Every piece of text on the Projects list (headings, names, figures, status pills, the progress
  capsule and the Open / Finance / Edit buttons) is 20% bigger. Only that table changes; the rest of
  the app keeps its sizes.

## 2026-11-06 — Review notes ring the whole task; any upload goes to Pending review *(migration 079)*

- A review note on a version now rings everybody on the task (the assignee, second names, anybody who
  has commented or been named on it) and whoever uploaded that version, not only the people it
  @names. The bell reads "left review notes on" once migration 079 has run; before that it reads as a
  mention. Plain comments still ring only who they name.
- Uploading a new version moves the task to Pending review whoever uploads it (Production and admins
  too), not only the assignee. An approved task is still left alone.

## 2026-11-06 — Kick-off versions: re-plans, budget requests, and comparing with the original *(finance_install_16)*

- **Re-plan sign-off.** A signed-off project shows "Send a re-plan for sign-off…" on its Kick-off page.
  The people chosen are emailed; the project is **not frozen** while they look. When everybody has
  approved, the plan as it was sent becomes the next kick-off version (v2, v3…). Withdraw or send
  again work as for a first sign-off. A re-plan changes no status and leaves Historic quotas alone.
- **Budget requests.** On a signed-off budget, an administrator can "Ask for a budget change" (new
  amount, currency, why). Whoever is ticked "Changes budget" (Jorik) is emailed and approves or
  declines on the finance Overview; approving changes the budget, records it under "Changes since
  sign-off", and saves the next kick-off version. Answered requests are listed underneath. Jorik can
  still change the budget directly. Needs **finance_install_16.sql** imported by hand.
- **Kick-off vs now** still opens on the latest version against now, and now has a dropdown to
  compare the original (v1) with now or with any later version. All versions are listed with what
  made each one and who approved it.

## 2026-11-06 — Kick-off: no client revenue *(no migration)*

- "Revenue (billed to the client)" is no longer saved in a kick-off's money snapshot, and is no longer
  shown on Kick-off vs now or the Sign-off page for older kick-offs that still hold it (dropped as
  they are read; the stored records are not rewritten). Anima tracks budget against cost, never
  profit; this was the last place the figure appeared.

## 2026-11-06 — Kick-off versions: a budget change saves a new approved kick-off *(no migration)*

- When someone ticked "Changes budget" (Jorik) changes the amount of a signed-off budget, the whole
  show is saved again as a new approved kick-off version. **Kick-off vs now** compares with the
  latest version, lists every version (the original sign-off first) and opens any earlier one. The
  budget lock and the Overview's per-step "plan at sign-off" also follow the latest version. A change
  to the terms or notes alone is recorded as before but makes no new version.
- The links inside the Kick-off page (Sign-off, Kick-off vs now, Who signs off) keep the Finance
  bar when the page was opened from the Finance tab.

## 2026-11-06 — Reviews: the task panel opens on the Reviews page *(no migration)*

- A card's task name and its "No version uploaded yet" box now open Spell's task side panel right on
  Reviews, on its Versions tab, instead of switching to Spell. It is the same panel My tasks borrows.
  Closing it after a change reloads the list. "Open in Spell" still goes to Spell.

## 2026-11-06 — Reviews: a card's task name opens it in Spell *(no migration)*

- The shot · step title on each Reviews card, and the "No version uploaded yet" box, now open that
  task's side panel in Spell on its Versions tab (the same place "Open in Spell" goes), so a task
  with no version can be checked in one click.

## 2026-11-06 — Every show has every status Reviews needs *(migration 078)*

- Migration 078 gives every show any default status it is missing (adds only; nothing renamed or
  removed). FCM gets its "Complete".
- Reviews treats "Completed" (the default list's spelling) as "Complete", so a show that kept the
  default can approve to it.
- On a show's Statuses screen, the last Pending review, Ready for review, Complete/Completed, Retake
  and In progress can no longer be deleted or renamed to something else; recolouring and reordering
  still work.

## 2026-11-05 — Artist statements say "Earned so far", not "Due so far"

- The column and row that showed what a person's logged time, approved footage or flat fee is worth
  now read **"Earned so far"** (David's wording), on the Artist statements list, each statement and
  the artist's Home. Same figure as before; label only, no migration.

## 2026-11-05 — Days budget cards: going over budget is red, and the bar runs past it

- On a **Days budget** step card that has worked more days than its budget, the big number and the
  note (**"6 days over budget"**) are red, and the bar no longer stops at full: the budget part
  keeps the step's colour, a line marks where the budget ends, and the overrun after it is red.
- The pace colour (ahead / level / behind) is unchanged. Display only; no migration.

## 2026-11-05 — Days budget says "worked", not "used"

- Everywhere on the **Days budget** tab, days from logged time are now **worked**: the Pace line
  ("5% of days worked, 64% done"), the donut ("of days worked", "X days worked"), the step detail
  tiles (**Days worked**, **Days worked in money**), the per-person table column (**Worked**) and
  its readings, and the footnote. "Unused" stays.
- The kick-off sign-off snapshot keeps its saved field names ("Budget pool, days used"): they are
  how a signed-off project is compared later, and renaming them would break that comparison.
- Wording only; no figures change. No migration.

## 2026-11-05 — "Budget pool" tab renamed "Days budget"; "Days worked"; "No time logged yet"

- Finance management: the **Budget pool** tab is now **Days budget** — it has no money in it.
- Top strip: the tile counting days from logged hours reads **Days worked** instead of "Used".
- A step nobody has logged time on now says **No time logged yet** in amber, on its card and in
  the step detail underneath (was a grey "no time logged on this step yet").
- Labels only; no figure changes. The Pace line, donut and per-step "used" wording are unchanged
  until David decides. No migration.

## 2026-11-05 — Access switches on Users: who can open what, per role and per person *(migration 077)*

- **Users** has three tabs. **Access by role** is one switch per feature per role (Production,
  Supervisor, Artist, and Client for when client logins exist). **People** gains an Access column;
  click it to give one person their own On or Off for any feature, with a reason. **Access log**
  records who changed whose role, account, switches or responsibilities, and every "view as".
- **A switch that is off closes the screen, not just the link.** Typing its address shows "That
  screen isn't open to your account". Before, an artist could open Dashboard, Schedule, Setup or
  download Export by typing the address.
- **Every project screen now checks the show is one of yours** (it was the Overview only), and the
  project switcher lists only your shows. A card assigned to you still opens wherever it is.
- **New answers from David:** Bookings for Admin, Production and Supervisors; Historic quotas and the
  Bugs list for Admin and Production (the 🐞 button stays for everyone); Tour for everyone.
- **Production can open Users and View as.** On Users they change Supervisor and Artist accounts
  only and can't switch on anything Production doesn't have; responsibilities stay with admins. View
  as goes only to roles below theirs and never shows money.
- **Responsibilities** (Salaried, Signs off kick-offs, Changes a signed-off budget) are on the person
  page too, admins only.
- Admins keep everything; Finance, Historic fees, Email and Migrations are not switches.
- **Needs migration 077** to *change* a switch. The starting answers apply from the moment this is
  live, before the migration runs.

## 2026-11-05 — Fix: dashboard seconds use the step's coverage % *(no migration)*

- A step measured in seconds (e.g. FX) now has its share of the show as its total on the Dashboard
  card and the step page: running time × the step's coverage %, the same rule as the quota and the
  scheduler. MSD's FX, set to 30%, reads about 17 seconds instead of 55.5, and its "to go" and the
  pace it asks for shrink with it.

## 2026-11-05 — Expense projection: admins can log days in Actual days *(migration 076)*

- Each position's **Actual days** cell has a **+ days** link: type a number of days and the day it
  was worked, and it is saved as logged time for that person on that step, with no task. It adds to
  what they logged themselves, never replaces it, and the cell says how much was typed from Finance.
  Each typed entry can be removed from the same place.
- It counts wherever their own logged time does: Actual days, Logged × rate, the artist's statement,
  the budget pool and their hours on Home. No shot or task is touched.
- **Needs migration 076** (open `migrate.php`). Until then the link says so and saves nothing.

## 2026-11-04 — Invoices: a whole step, or several artists on one position *(finance_install_15.sql)*

- **Pays for** on an invoice can now be a **whole step, no position** as well as a position. Such
  invoices get their own line under the step on the Expense projection ("CH Layout, not on a
  position"), counted in the department's actual and difference and in the Excel download.
- **Sent by** is a second picker: the person on the position, anyone on the show, or somebody not on
  the crew (the typed name, for a vendor like Go Gap). An invoice from another artist stays on the
  position it pays for; the row shows "+ James" or "+ 2 others", with the amounts on hover.
- **Statements** still list every invoice by who sent it, so nobody's invoices go missing.
- **"unattached"** in the Invoices list is now a button that opens the invoice at its picker.
  Nothing existing is moved; each one is re-attached by hand.
- **Needs `finance_install_15.sql` imported by hand into the finance database** for an invoice sent by
  one crew member on another's position or on a whole step. A whole step with no crew sender works
  before it.

## 2026-11-04 — Expense projection: Done tick per position *(finance_install_14.sql)*

- A **Done** column on the Expense projection: tick it when the person has finished on that position.
  Its Difference is then marked *final*; a department subtotal is final once every row with a person
  in it is ticked. Unticking is allowed; every tick and untick is logged with who and when.
- **Needs `finance_install_14.sql` imported by hand into the finance database.** Until then the ticks
  are greyed out and the note under the table says so.

## 2026-11-04 — Invoice period from the timeline *(no migration)*

- **Finance → Invoices:** an invoice with no period typed now shows its position's dates from the
  timeline (the step's start and deadline, or a supervision position's dates), marked *from
  timeline*. A typed period always wins. Picking a position when recording invoices fills the
  period boxes; **edit** on an invoice has a **use timeline dates** button. Nothing is written to
  existing invoices; an unattached invoice has no timeline and still shows dashes.

## 2026-11-04 — Expense projection: a zero Difference is plain *(no migration)*

- **Fix.** A row whose actual matches its projection exactly (Difference 0.00) is no longer green;
  green is for under budget, red for over.

## 2026-11-03 — Ask for sign-off from the project's Overview *(no migration)*

- A project still in set-up shows a bar on its **Overview** with an **Ask for sign-off** button,
  which opens the same freeze-and-send pop-up as **Finish setup**. While the request waits it says so
  and links to it; after *Ask for changes* it links to the note and offers to ask again; with no
  pipeline steps yet it sends you back to the wizard instead. Editors only.
- **Setup wizard:** *Start empty* on the Pipeline step now opens the empty step list with its Add box
  (it used to land back on the template picker, #162), and the Shots step can **delete all shots** at
  once while a project is in set-up (#163).

## 2026-11-02 — Expense projection download: summary totals fixed *(no migration)*

- **Fix.** In the Excel download's Summary, **Total projected person-days** (and person-months)
  added the department subtotal rows on top of the rows they total, so every day counted twice
  (found in an FCM export). It now reads the grand total's days. **Total headcount** counted rows,
  so a person on three steps was three people, and Other expenses vendors counted too; it now
  counts each person or slot once.

## 2026-11-02 — A month is 21 working days, not 22 *(no migration)*

- **Months** on the expense projection, the person page and both Excel exports are now days ÷ 21
  (David). Every row's months reads about 5% higher; 11 days is 0.52 months instead of 0.50.
- **No money changes:** costs are rate × days, so budgets, projected cost, invoices and statements
  are the same. The export's *Monthly cost (ref)* column is now rate × 21.

## 2026-11-02 — A non-USD rate shows dollars first *(no migration)*

- On the expense projection, the rate box of a contract in another currency now shows the **USD**
  rate, like the Projected column, with the contract's own currency under it: `535.96 USD / day
  (400.00 GBP)`. Typing a dollar rate saves the contract in its own currency at the project's fixed
  exchange rate (535.96 USD saves 400.00 GBP). The *Set a rate for many rows* box is in dollars too.
- The artist statements tab and the statement page show the rate the same way.

## 2026-11-02 — Expense projection: a "Logged × rate" column *(no migration)*

- **Feature.** Beside **Actual days**, a new column shows those days at the row's rate: what the
  work logged so far is worth. Department subtotals and the total add it up. It is an estimate,
  shown muted, and it never changes **Actual** or **Difference**, which stay the invoices. A flat
  fee or a per-second rate has no days to price, so the cell says "not by day". Supervision rows
  log no days and show a dash. The Excel export is unchanged.

## 2026-11-02 — Expense projection: invoices show on their row without logged time *(no migration)*

- **Fix.** On the Expense projection, a row's **Actual** and **Difference** stayed a dash until the
  person had logged time on that step, even when an invoice was attached to the position. The
  department subtotal and the Excel export counted those invoices, so on MSD every Pre-production
  row showed a dash under a subtotal of 12,575. The wait was left over from the first version, when
  actual cost was logged days × rate; since 2026-08-18 it is the invoices. Rows now show them.
- The footnote also says what a subtotal's Difference is: the department's whole projection minus
  what has been invoiced so far.

## 2026-11-02 — Finance Overview: "The money" at the top *(no migration)*

- **Change.** On Finance management → Overview, the **"The money"** strip (approved budget, current
  forecast cost, variance, invoiced, paid, unpaid and the two final balances) is now the first thing
  on the tab, above "Is the money on track" and "Where the show is". David: "let's add this at the
  top of the screen".
- Moved, not copied: its explanation and any mixed-currency warning move with it, and "set it ↓"
  still jumps to the budget form. Admin-only, as before.

## 2026-11-02 — Bookings calendar: days off first, crew on request *(no migration)*

- **Change.** The Calendar tab showed every booked person on every day, which was a lot. Each week
  now starts folded: only the studio's days off (dimmed, with the holiday's name) and the **people
  who are off**, with a small count of how many are booked each day (red when one of them is on two
  shows). **"Show crew this week"** under a week lists everybody booked on it; **"Show crew every
  week"** in the toolbar opens them all and is remembered in your browser.
- "Only people on two shows at once" and the Person picker still list the names, since they are the
  answer. In an opened day, the people who are off come first.

## 2026-10-30 — Bookings: Timeline and Calendar tabs *(no migration)*

- **Feature.** Bookings has two tabs. **Timeline** is the page as it was (By person / By show,
  zoom, the clash list). **Calendar** shows the same bookings as a month, Monday first, with
  previous / next / today: each working day lists who is booked, in their show's colour
  ("Giselle · MSD · CH layout"), **red** when they are needed on two shows that day, and
  **struck through** with the reason when they are off. Weekends and studio holidays are dimmed
  and list nobody.
- A busy day shows six names and folds the rest into "+N more", which opens the whole day, show by
  show. The show chips and "Only people on two shows at once" work on both tabs; the calendar also
  has a Person picker for one person's month. Clicking a name opens that show's timeline.
- The tab you chose is remembered in your browser.

## 2026-10-30 — Naming somebody with @ works in the review viewer *(no migration)*

- **Fix.** Typing @ in the review viewer's box (on Spell, My tasks and Reviews) opened the list of
  names behind the full-screen viewer, so nobody could be picked. It now opens on top.

## 2026-10-30 — Fix: Bookings shows days off *(no migration; uses 060)*

- A person's days off (entered on their person page, `crew_absences`) are now drawn as stripes over
  their bars on Bookings, By person, with the dates and reason on hover. Before, Bookings showed
  somebody as needed on every day from a step's start to its deadline, even on a day off.
- Clashes are still worked out from the steps' dates: a day off inside two overlapping bookings does
  not remove the overlap.

## 2026-10-30 — Fix: Home's Invoice tab could not read a show's statement *(no migration)*

- "Call to undefined function pipeline_steps()": the statement code needed a file the statement
  page always loaded and Home did not. It now loads it itself, so each show's statement figures
  appear on the Invoice and billing tab.

## 2026-10-30 — Fix: Home's Invoice and billing tab answered HTTP 500 *(no migration)*

- Each part of the tab (contract, invoice lines, invoices, logged time, each show's statement) is now
  read on its own. If one fails, the rest of the tab still shows and that part says so; an admin, or
  an admin viewing as somebody, sees the reason, and the server log gets the full message.

## 2026-10-30 — Home's General info in three columns *(no migration)*

- The profile picture in a square on the far left, name, email and phone in the middle, and the bio
  in its own column on the right. On a narrow screen the bio drops below.

## 2026-10-30 — Home in three tabs: General info, Work, Invoice and billing *(migration 075)*

- **General info:** your name and email, and a phone, a bio and a profile picture you add yourself
  ("Edit your profile"), then the shows you are on with dates, days left, supervisor and links.
- **Work:** time logged at the top; **Current tasks** (in progress, waiting for review, sent back),
  **What's next** (not started, due this week or late), **Lined up after**; notes waiting on you;
  **My versions**, the latest version of each task you are on as picture cards; **My notes**, the
  latest note somebody left on each of your tasks. Supervisors' team panel is here too.
- **Invoice and billing** (freelancers): the month's lines with a **Copy** button each and **Copy
  every line**, each line listing the days worked; how to invoice; the studio's details to address
  it to (with a Copy button) and the bank and address details the artist must include; a **Write the
  email** button to accounting@mana.tv, copied to David and Tim, with the lines already in it; your invoices as Expected / Received · pending payment / Paid with
  dates; logged time this month per task; each show's statement figures; your contracts.
- Salaried staff see General info and Work only.
- **Migration 075** adds phone, bio and picture to the person. Until it runs, General info shows
  name and email only.

## 2026-10-30 — First-time tour, per role *(migration 074)*

- A short guided tour opens by itself the first time somebody logs in: a card beside the real
  button, tab or panel, with **Next / Back / Skip**. Artists, supervisors, Production and admins
  each get their own 7 or 8 steps; freelancers get an invoice step, salaried staff do not.
- It crosses screens (Home → My tasks → Spell, or Projects → a project → Staffing). Where a step's
  element is not on the page (no tasks yet, no project), the card shows in the middle instead.
- **Tour** in the top bar, beside Log out, opens it again at any time. While viewing as somebody,
  Tour shows that person's tour, which is how to check each role's copy.
- The words are all at the top of `assets/tour.js`, one list per role.
- Migration 074 adds `users.tour_seen_at`. Until it runs, the browser remembers "seen" instead.

## 2026-10-29 — Spell: "On hold" and a wider Status column *(migration 073)*

- "On Hold" is renamed "On hold" on every show and in the list new shows copy from, once David runs
  migration 073 in `migrate.php`. Until then it still reads "On Hold".
- The Status column is wider (175px) so "Pending review" is no longer cut off in the dropdown.

## 2026-10-29 — Spell: the Assignee list grouped by Staffing; New ticket Owner shows people *(no migration)*

- A task's Assignee dropdown opens on the people with a slot on that step in Staffing, then the
  rest of the show's crew, then "Other people" (everybody else in the studio). It used to be the
  same A-Z list of 23 on every task, including people not on the show's Staffing.
- The "Anybody" filter lists the show's crew, then "Other people" who hold a task on the show.
- A crew name that is a username ("Julia_tolstova") shows the full name from that person's login.
- The Assignee column is wider (220px) so full names are not cut off.
- The Owner list when creating a ticket (Studio board, My tasks, a show's Tickets) no longer lists
  unfilled slots, and a name that exists twice shows once. Teams are still listed.

## 2026-10-29 — Delete a comment in Spell *(no migration)*

- **Delete** beside Reply and Copy URL on a task's comments, for whoever wrote it and for admins.
  Its attached files are removed from the server, and its replies go with it. A comment somebody
  ELSE has replied to can only be deleted by an admin, so nobody deletes another person's answer.

## 2026-10-29 — Spell: each column title over its own column *(no migration)*

- The yellow-number column is titled "Review notes" (it said "Notes", like the free-text column at
  the end). "Frames" and "Link" no longer run together, and Version and Review notes are centred
  over their columns like the cells under them. The filters did not move.

## 2026-10-29 — Spell: plainer filter and footer wording *(no migration)*

- The second filter reads "All tasks" / "Ready to start" (was "Started or not" / "Ready to pick
  up"), and the note under the board is now "A shot's status comes from its tasks. Due dates set
  here also move the Timeline."

## 2026-10-29 — Spell task panel: plainer wording *(no migration)*

- Details: the Due date help now reads "Changing this date moves the task on the Timeline.", and
  Current version reads "The latest version uploaded."
- Versions and notes: "Make a review" is now "Review this version"; the upload form no longer repeats
  its title under "Upload a new version"; the drop zone says "Drop your video or image here, or
  choose a file"; the help lines say "Several files? Each one becomes the next version (v09,
  v10...)" with the task's real next numbers, "Images you paste or attach are added to your
  review.", and "Type @ and a name to notify someone (bell)." (David asked to mention only the bell).
- Comments: a comment that is only an image shows just the image, not "(attachment)". The saved
  text is unchanged, so notifications still read the same.

## 2026-10-29 — Fix: a paid invoice can be set back to Pending *(no migration)*

- Editing a paid invoice and choosing another status was turned straight back into Paid, because
  its paid date was still in the form. Moving a paid invoice to another status now clears its paid
  date; typing a new paid date still marks it paid.

## 2026-10-29 — Spell board: header counts match the bar *(no migration)*

- The line under a show's name ("N shots and assets · N tasks · N finished") now agrees with the
  green bar's hover. On MSD it read 23 · 144 · 73 above a bar saying 75 of 146: the header skipped
  whole-show deliverables' tasks (Animatic, Color Script) and counted those deliverables as shots
  and assets. It now reads 21 · 146 · 75, and the task and finished counts come from the bar itself,
  so the two can't drift apart again.

## 2026-10-29 — Finance Overview: Committed and Spent are two figures *(no migration)*

- **"Spent so far" is now only money that has actually left:** invoices marked paid, plus other
  expenses with a paid date. It says how much is invoiced and not paid yet.
- **"Committed so far"** is the old figure: every invoice, paid or not, plus logged days nobody has
  invoiced yet at the person's rate.
- The step table's column, its bar and the forecast are about Committed and say so; each step also
  shows how much of it is paid.

## 2026-10-29 — Finance Overview: is the money on track, step by step *(no migration)*

- **A new block at the top of Finance management → Overview** judges every step against its own
  plan from the kick-off sign-off, so an animatic that went over shows red the day it does, even
  while later steps have not spent their money yet.
- **Three figures, never netted:** *Overrun locked in* (finished steps over their plan),
  *Overrun expected* (running steps heading over at the pace they are really going), and
  *Reserve left* (approved budget less the plan, plus what finished, fully invoiced steps saved),
  with one sentence on top that sums them up.
- **A row per step:** plan, spent so far, work done, a bar of spent against plan, the forecast at
  the end, and the result. Spent is invoices plus logged days not invoiced yet at the person's
  rate; work done is approved items; the forecast is spent ÷ done once a step is 15% in.
- **Warns when a step has people on it but nobody has logged time** for 4 working days, since
  spent comes from the logs.
- A show not signed off yet is judged against today's projection, and says so.

## 2026-10-29 — Reviews follow the studio's approval rules; admins see both stages *(no migration)*

- The rules (David): a new version → **Pending review**; Production or a supervisor approves →
  **Ready for review**; Jorik / Tim approve → **Complete**; the client approves → **Final**, set
  by hand for now.
- **Production now reviews the first stage**, beside the supervisors (it used to give the final
  approval).
- **Admins see Pending review as well as Ready for review**, so work on a show with no supervisor
  is not waiting on nobody. Each card says which status it is in, and **Approve moves it one step
  on**. The top-bar count includes both. The Approve / Retake buttons in Spell's viewer follow the
  same rule.

## 2026-10-29 — Approve and Retake in the viewer from Spell and My tasks too *(no migration)*

- **The review viewer opened from a task** (Spell's panel, or My tasks) now shows the same
  **Approve** and **Retake** buttons in its top bar as it does from the Reviews screen, for the
  reviewer whose turn it is: a supervisor on a task in Pending review, Production and admins on one
  in Ready for review.
- They give the verdict through the same rules as the Reviews screen, then the Versions pane is
  redrawn so the task shows where it went. Nothing is posted with them; notes and drawings are
  posted with Post review as before.
- They only show while the task is waiting on you.

## 2026-10-29 — Reviews: a grid of cards, Approve / Retake, and Spell's viewer *(no migration)*

- **The Reviews screen is a grid of cards**: the newest version's picture (or a video's first
  frame), the shot or asset and step, the show, the artist, and two buttons.
- **Two verdicts: Approve and Retake.** Approve moves the task on as before (supervisors: Pending
  review → Ready for review; admins and Production: Ready for review → Complete). Retake moves it
  to the show's **Retake** status. The status dropdown and Send back are gone. A note is optional.
- **Clicking the picture opens the same review viewer as Spell**: frame by frame, speeds, timecode,
  drawing on a frame, notes. Approve and Retake are in the viewer's top bar too.
- **Images can go with a review written in the viewer**, in Spell as well: Attach files, paste a
  screenshot into the box, or drop files on it, with the same thumbnails as Spell's panel.
- A show with no "Retake" (or no "Complete" / "Ready for review") gets a warning and that button is
  off there.

## 2026-10-29 — Budget pool: used days come only from logged time *(no migration)*

- **Used days on the Budget pool are now always logged time**, never worked out from the step
  dates. Before, a show with nothing logged at all counted each person's share across their
  step's window up to today.
- A step nobody has logged on reads 0 used and says "no time logged on this step yet"; the
  headline counts those steps. The same goes for each person in "Who is on it".

## 2026-10-29 — The Budget pool is the expense projection's days *(no migration)*

- **The Day pool now equals the days on the Expense projection** (MSD: 219, not 269). It used to be
  each step's slots times its dated window, which is the time the dates allow, not the work.
- **"Dates allow"** sits beside it: slots times each step's window. Every card says whether its
  work fits ("needs 48, dates allow 36 — 12 days short"), and the headline counts the steps that
  do not.
- A step without dates is now in the pool and flagged as unchecked, instead of left out.
- Before any time is logged, used days are each person's share spread evenly over the window.
- "Who is on it": each person's budget is their Days on the projection.
- A card's rate range shows day rates only (a flat fee was shown as "a day").

## 2026-10-29 — Budget pool: "Used, from logged hours" is only logged hours *(no migration)*

- **Fix.** Once anyone on a show had logged time, the Budget pool headline said "from logged
  hours", but every step with nothing logged still counted the calendar days its window had run.
  On MSD that made 180.4 days "used" when about 6 had actually been logged.
- Now a step with no logged time counts **0 used**, its card says "no time logged on this step
  yet" instead of a pace verdict, and the headline says how many steps have none. The step's
  "Who is on it" table already worked this way, so the card and the table now agree.
- A show with no logged time at all still uses the plan up to today, labelled as before.

## 2026-10-29 — A new version from the artist sends the task to Pending review *(no migration)*

- **When the person assigned to a task puts up a new version, the task moves to the show's
  "Pending review" status**, from Spell's panel or from My tasks. The reviewer's queue picks it up
  straight away.
- Only the task's own artist triggers it (the main assignee or a second name on the task); a
  supervisor or producer uploading a file leaves the status alone.
- **Approved work is never moved back.** Uploading on an approved task says so and leaves the
  status as it is.
- It is saved like any status change: the bell for everyone following the task, and a line in the
  status history (source "version").
- A show with no status called "Pending review" is left as it is.

## 2026-10-29 — A contract per position *(finance DB: finance_install_13)*

- **A position can have its own contract.** On the person page, under Terms and contract, a new
  **A contract per position** table lists every position the person holds on that show. "Give it its
  own contract" sets a rate, unit, currency, contract link and status for that one position. The
  terms above it stay the person's **default**, used by every position without its own.
  Example: Angelys on FC Mobile, CH Layout per second and Cleanup, Color and Lighting per day.
- **Everything that prices a person uses it:** the expense projection (its rate box edits that
  position's contract and says "own contract"), bulk rates, the budget pool, the stop-cost figure,
  the contract line on Staffing, the artist statement and the Finance statements tab.
- **The statement** shows one line per contract (position, rate, what it is counted on, due) when a
  position has its own. Time and approved seconds on that position's step go on its line, and
  everything else on the default. A supervisor's own supervision contract covers time not logged
  on a production step.
- **Home** lists each contract ("FC Mobile · CH Layout", then "All your other positions"), and the
  month's invoice lines use the right rate for each step.
- "Back to the default terms" removes a position's own contract. Every change is kept in
  `position_terms_log`.
- **Needs `finance_install_13.sql` imported by hand into the finance database.** Until then nothing
  changes and the person page says the file is needed.

## 2026-10-29 — Aesthetic pass, phases (b) and (c): project, finance, people and admin screens *(no migration)*

- **Still nothing about content or behaviour**, and still only `assets/style.css`: no screen's PHP
  was edited, the finance screens included.
- **Every panel, card, pop-up and small control** on those screens now uses the same rounded corners
  as Spell, instead of each screen's own. Pop-ups (step filter, status menu, @ picker, shot
  picker, hire popover, saved-place toast) float with Spell's shadow.
- **Tasks, Studio Tasks and My tasks boards**: columns are Spell panels with hairline dividers;
  cards are flat, with the priority stripe and crew bar unchanged.
- **Every table row lifts slightly under the pointer**, like Spell's rows. A tinted row (late,
  short, filled, a heat-map cell) keeps its colour and only gets a shade lighter.
- **Number columns line up digit under digit.**

## 2026-10-29 — My tasks opens Spell's task panel *(no migration)*

- **Clicking a production task on My tasks opens Spell's side panel** over the list: details,
  versions (upload yours, see the review notes), comments and timeline, exactly as in Spell.
- **"Show details"** beside each task goes to the item page, where the click used to go.
- The list reloads when you close the panel after changing something in it, so the row's status
  and versions are current.

## 2026-10-29 — Monthly invoices: one freelancer invoice split across projects (IN4) *(finance_install_12, imported by hand)*

- **Finance → Monthly invoices** (`finance_invoice.php`, linked from Studio finances): pick a month
  and see everybody who logged time on a show, what the log says they should invoice, and whether
  their invoice is in. Salaried people are listed apart: they send none.
- **One person's invoice** has its number, received date, status, paid date, the total printed on
  it, a PDF link, notes and a "needs a look" flag with a reason. Its **lines** (project + position +
  days or hours + rate + amount) come **filled in from the days logged that month**, the same
  figures the artist's Home tells them to invoice; untick, correct or add lines before saving.
- **Each line is an ordinary invoice on its own project's Invoices tab**, so project totals, actual
  cost, statements and Final balance count it with nothing else changed. The row shows a "monthly
  invoice →" link back to it.
- **Mark paid** pays the invoice and every line on every project at once.
- **The artist's Home** shows a monthly invoice as one row with its projects listed.
- **Invoices recorded before this** are untouched: one-project invoices, as before.
- Until `finance_install_12.sql` is imported, the page shows the log figures and saves nothing.

## 2026-10-29 — Copy link beside Resend link on the person page *(no migration)*

- **Copy link** makes a fresh one-time login link and shows it on the page, with a Copy button,
  instead of emailing it, for sending on WhatsApp or Slack. Same rules as Resend link: who may press
  it, older unused links stop working, and it is logged ("copied by hand, not emailed"). A link that
  was already emailed cannot be shown again, because Anima only stores a hash of it.

## 2026-10-29 — Aesthetic pass, phase (a): every screen borrows Spell's look *(no migration)*

- **Nothing about content or behaviour changed**: the same words, fields, columns and buttons in
  the same order. Only the look moved, in `assets/style.css`.
- **The same few rounded corners everywhere**, the ones Spell uses: buttons, fields, tabs and
  messages slightly rounder; panels, tiles and cards rounder still. Hairline rules instead of
  boxes, and a shadow only on what floats (pop-ups).
- **Table headings read like Spell's column heads**: small capitals in a quieter ink, so the eye
  goes to the rows. Row dividers are a shade softer.
- **Project tabs**: the tab you are on is shown by its underline alone, and pointing at one no
  longer turns it blue. The Project / Finance switcher sits on a neutral strip.
- **Top bar**: the plain links (Studio Tasks, Artists, …) are quiet ink, so Home, Spell, My tasks
  and Reviews are the only blue up there. Migrations still turns amber when one is waiting.
- Fields have a softer outline that firms up under the pointer; thin dark scrollbars.
- Phases (b) project screens and (c) finance, people and admin screens follow as their own PRs.

## 2026-10-29 — Files on a new task or ticket, from Studio Tasks and My tasks *(no migration)*

- **The New task / New ticket dialog on Studio Tasks and My tasks takes attachments**: pick them,
  drop them on the zone, or paste a screenshot anywhere in the form. Images, video or PDF, within
  the usual upload limits; saved through `create_ticket()` like the project board's form.

## 2026-10-29 — Person / slot page in two columns *(no migration)*

- The four panels on a person's page — **Details**, **Anima login**, **Days off** and **Terms and
  contract** — now sit in **two columns** instead of one, so the page is about one screen instead
  of four and the right half of a wide screen is no longer empty.
- **The tables above stay full width.** Pace step-by-step and Open tickets are five columns wide;
  halving them would be worse than a long page.
- Each panel is a card, and a panel somebody does not get (Terms is administrators-only, Days off
  is hidden on a planning slot) leaves **no empty box** where it would have been.
- One column again below 900px, where two genuinely do not fit.

## 2026-10-28 — Home: an artist's shows, logs, notes and invoice information on one page *(no migration)*

- **New Home page (`home.php`)**, a **Home** button in the top bar for anybody whose login is linked
  to a person. **Artists and supervisors now land on it after signing in**; Production and admins
  still land on the project list.
- **Your shows:** each show you're on, your position, your start and end dates, working days left,
  the show's supervisor(s) (from supervision positions), the time you've logged on it, and links to
  Spell, the Brief, Standards and (freelancers) your statement.
- **Missing log days:** "You haven't logged Tuesday or Wednesday", for last week and this week up to
  yesterday, leaving out weekends, studio holidays, your days off and days outside your dates. Links
  to My tasks to log.
- **What's next:** overdue, due this week, then what's lined up after (tasks and cards). Editing
  stays on My tasks and Spell.
- **Notes waiting on you:** notes on your Spell tasks that you haven't answered with a reply or a new
  version, and tasks sent back (a retake status) with no note yet.
- **Your latest versions** put up in Spell.
- **Freelancers only:** your contract rate ("$520/day (£400)" once a show has a fixed exchange rate),
  **invoice information** for the month (one line per project and step: rate, days or hours, line
  total, month total, with a link to the previous month), and **your invoices** with their status
  (not received yet / received, not paid yet / paid) and dates. Information to put on your own
  invoice, not a ready-made invoice. The panel says plainly how to send it (Tim, 2026-10-28): one
  invoice a month, one line per project, to accounting@mana.tv and nowhere else (not to producers
  or supervisors); Jorik pays it once.
- **Supervisors** also get **Your team**: each person on the shows they supervise, the days they
  haven't logged this week and how many notes are waiting on them. No money.
- **Salaried staff** see no invoice information, amounts or invoice status. **A new Salaried tick on
  the Users page** says who they are (migration 072, `users.is_salaried`). Until 072 runs, admin and
  Production logins count as salaried.
- Always your own: there is no way to ask for somebody else's Home. No budgets, other people's
  rates, forecasts or comparisons appear anywhere on it.

## 2026-10-28 — A contract in another currency is converted at one rate fixed per project *(finance DB: finance_install_11)*

- **USD stays the default for everything.** A rare contract in another currency (Lewis in £) is
  still entered in that currency, and is now costed in dollars at **one exchange rate fixed for the
  project**, shown both ways: `531.52 USD (400.00 GBP)`.
- **The rate is saved automatically**: the day's European Central Bank reference rate (through
  frankfurter, free) the first time a project's Finance page meets the currency, and at sign-off
  for any still missing. It never moves after that unless an admin changes it, with a reason;
  every change is kept (old, new, who, when, why).
- **If the fetch fails, nothing is blocked**: the Overview's new *Exchange rates* table says so and
  takes the rate by hand. Each rate shows its date and its source.
- Converted at that rate: the expense projection and its totals, other expenses, Invoiced / Paid /
  Final balance, Cost to date, invoice totals, the Finance hub, artist statements (the artist's own
  too), the person page, the Excel export and the kick-off snapshot.
- A currency **without** a fixed rate keeps the old "more than one currency" warning, now naming it.
- Needs **`finance_install_11.sql`** in the finance database (imported by David, 2026-10-28).

## 2026-10-28 — Create user / Resend link from the person page *(migration 071)*

- **On a person's page (Team performance → a person), Production and admins get an "Anima login"
  section.** A person with no login gets **Create user**: an **artist** login linked to them, with a
  suggested username (from their email, else their first name) that can be changed.
- **Nobody types or emails a password.** The person is emailed a **one-time link** to choose their
  own. It works once, for 7 days, and only the newest link for a login works. The email names the
  show, the site address and their username.
- **A person who already has a login** shows it (username, role, last seen, when the last link was
  sent, by whom and whether it was used) and gets **Resend link**, e.g. for an old hire back on a new
  show. If the login had been switched off, sending the link switches it back on and says so.
- **If they are on the team page but not staffed on the show**, a ticked box also lets them see it,
  so they do not log in to an empty list.
- **If the email cannot go out** (no address, mail not set up, or a send error), the link is shown
  once on the page to pass on privately.
- **Never for an admin login.** Only an admin can send a link for a Production login.
- The public page is `set_password.php`; after setting the password they are logged straight in.
- Until migration 071 runs, the section says it needs it and logins are made on Users as before.

## 2026-10-28 — A signed-off show's budget is fixed; only a ticked admin changes it *(migration 070 + finance_install_10)*

- **Once a show's kick-off is signed off, its approved production budget is read-only** on the
  finance Overview, with a 🔒 line saying when it was fixed and who can still change it. Before
  sign-off nothing changes.
- **Who can change it is a tick, "Changes budget"**, on the Kick-off page under *Who signs off*,
  beside the sign-off tick. Only administrators can be ticked (nobody else can see a budget).
- **Every change after sign-off needs a short reason** and is recorded: old amount, new amount, who,
  when, why. The list sits under the budget box as *Changes since sign-off*.
- Needs **migration 070** (the tick) and **`finance_install_10.sql`** imported by hand into the
  finance DB (the history). Until both are in, a signed-off budget cannot be changed by anybody,
  and the box says which one is missing.

## 2026-10-27 — Videos open in the review viewer: frame by frame, 0.25× to 4× *(no migration)*

- **Video versions get the Review & draw / Open viewer button too**, and open full screen with a
  transport under the picture: play/pause, one frame back and forward, first and last frame, a
  scrubber, and **Frame N / total · HH:MM:SS:FF**.
- **Speeds .25× .5× 1× 1.5× 2× 3× 4×**, loop on by default, sound off by default (one click on).
- **The frame rate is a picker beside the counter (24 to start)**, remembered in your browser. The
  browser cannot read it from the file, and a wrong rate makes frame steps land between frames.
- **Reviewers draw on a paused frame.** The drawing shows only on that frame. The review is posted
  as "Frame 18 (00:00:00:17) — your note", with that frame and the drawing as a JPEG
  (`…_f0018_review.jpg`). Posting without drawing still records the frame you're paused on.
- Keys on a video: Space plays, ← → (or , .) step frames, Home/End, L loops, M sound. [ and ]
  switch version.
- A file the browser cannot play (usually a ProRes .mov) says so and asks for an H.264 .mp4.

## 2026-10-27 — A review viewer with a pen, for image versions *(no migration)*

- **Clicking an image version on Spell's Versions tab opens it full screen** (or its "Review & draw" /
  "Open viewer" button). Step through the task's versions at the top (‹ ›, the picker or the arrow
  keys), zoom in and out, fit or 100%, and read that version's review notes down the right.
- **Supervisors, Production and admins get a pen**: six colours, three thicknesses, undo (Ctrl+Z)
  and clear, and a box to write the review in. Posting sends the text, plus the version with the
  drawing on top as one JPEG at full resolution, as an ordinary review on that version. So the
  paint-over shows wherever review notes already do: the tab, the timeline, the email.
- Everyone else can open the viewer to look and read, without the pen. Videos and PDFs open as before.
- Ctrl-click on a version still opens the file on its own.
- The **Review & draw** / **Open viewer** button sits at the top of each image version, next to its
  review notes button (moved there the same day, at David's ask).

## 2026-10-27 — Reviews: a queue and a verdict for supervisors and Production *(no migration)*

- **A Reviews button in the top bar**, beside My tasks, with the number of tasks waiting on you.
  Shown to supervisors, Production and admins only.
- **Two stages, by status name.** Artists put work up as **Pending review**; a supervisor's
  queue is Pending review, and Approve moves it to **Ready for review**. Production's and admins'
  queue is Ready for review, and Approve moves it to **Complete**. Either can **Send back** to a
  status they pick, which needs a note.
- **Each card shows the current version** (thumbnail for images, the file otherwise), who did it,
  the version note, the final-files link, and how many review notes it already has. A note typed
  there is posted as a review on that version, so it sits in the task's own conversation in Spell.
- **Open in Spell** and **Copy URL** on every card; the URL lands on that version and opens for
  anyone signed in to Anima.
- A show without a "Ready for review" or "Complete" status is named on the screen, and Approve is
  refused there until the status is added on the Statuses screen.

## 2026-10-27 — Last import date on the Import screen *(no migration)*

- **The Import screen shows the last import**: date and time, who ran it, the file name and how many
  rows it had. Recorded when an import is applied (a cancelled one does not count), as a project
  setting. Imports before 27 Oct 2026 were never recorded, so a project shows "none recorded yet"
  until its next one.

## 2026-10-27 — Breakdown frames no longer change the setup seconds *(no migration)*

- **Frame counts on the shot breakdown belong to the breakdown only.** Typing one used to rewrite
  that shot's seconds on shot setup as well, which moved the expense projection, the per-second
  quotas and the artist statements. Now only shot setup sets the seconds the money reads; the
  breakdown's seconds are its own frames ÷ fps, worked out for display and its export.
- **"Spread evenly" asks before it overwrites** every shot's seconds.
- Shots with no frame count are yellow on the breakdown.

## 2026-10-26 — Export button on the planning table *(no migration)*

- **Export ↓ on the Dates & headcount planning table** (right of the Retake allowance bar) downloads
  the table as a CSV that opens in Excel: the retake allowance on top, then one row per step with
  every column, step and scope, start and deadline split into their own columns. It is read off the
  screen as it stands, so unsaved edits and the live Minimum / Retakes / Duration / verdict / Ideal
  figures are all in it.

## 2026-10-26 — Artist statements: totals row and pinned header *(no migration)*

- **A Total row under the Artist statements list**: days planned, hours and days logged, approved
  seconds, and due / invoiced / left to invoice. Money adds up per currency, one line each, since
  USD and GBP cannot be summed.
- **The list scrolls in its own box**, so the column headings stay at the top and the totals stay
  at the bottom however long the cast is. Prints straight through.

## 2026-10-26 — Supervision positions: candidates, invoices, staffing export *(migration 069)*

- **Line up candidates for a supervision position on Staffing**, exactly as for a slot: from the
  artist database or a new name, move their stage, press Hire. Hiring puts them in the position.
  "Talked to before" and "Also lined up" work the same. The Hiring screen lists them under
  Supervision. Needs migration 069.
- **Invoices can name a supervision position** ("Name, Anim Sup (supervision)" in the position
  picker, adding and editing). Its Actual and Difference columns on the expense projection fill in
  from those invoices. No finance-database import needed.
- **Rates can be set on supervision rows** on the Finance screen (the first version refused them as
  "not on this project").
- **The staffing export has a Supervision band first**, with each position's dates and working days.
- **Artist statements include supervisors**, with their position's dates as the window.

## 2026-10-26 — Supervision positions: Anim Sup, CG Sup, costed from their dates *(migration 068)*

- **Dates & headcount has a Supervision section** under the steps: a position title, a start and an
  end date, nothing else. No days per item, no headcount, never scheduled.
- **Staffing shows them first**, under "Supervision": put somebody from the crew list in, or type a
  new name; take them out again without losing the position.
- **The expense projection costs them**: a "Supervision" band right after Above the line, at the
  working days between the two dates (weekends and studio holidays left out) times the person's
  rate (per day, per hour at the show's hours per day, or flat). The Excel export, the person page
  and the kick-off snapshot carry the same rows.
- Not yet: lining up candidates for a supervision position on Hiring, invoices attached to one,
  and the staffing export. The studio's own leadership still goes in the quote's markup.

## 2026-10-26 — Invoices: Expected / Pending / Paid, and editable in place *(finance_install_09)*

- **An invoice's status is now Expected, Pending or Paid** (expected: not arrived yet; pending:
  arrived, waiting to be paid). Needs `finance_install_09.sql` imported into the finance database;
  until then the dropdown keeps the old four. Expected invoices do not count as "invoiced" on an
  artist's statement.
- **Every recorded invoice can be edited in place**: "edit" on its row opens all its fields under
  it (position, name, reference, amount, currency, status, period, dates, link, notes).

## 2026-10-26 — Artist statements: what each person should invoice *(no migration)*

- **A new Finance management tab, Artist statements**: everybody with a position, a task or logged
  time on the show, with their contract dates, rate, days planned, time logged, seconds approved,
  what is due so far, what they have invoiced and what is left to invoice.
- **Each person's full statement** (statement.php): the same figures with where the plan has them
  and their invoices, printable or saved as PDF.
- **Counted over each person's contract dates** from the person page, or the dates of their steps
  where none are set. Days come from logged time (÷ the show's hours per day), seconds only from
  **approved** shots (split evenly when shared), and the amount follows the rate unit (day, hour,
  second or flat).
- **Artists see their own** from a *My statement* button on My tasks, and nobody else's: the money
  is read through two new readers in `includes/money.php` that only return a record to an admin or
  to the person it belongs to.

## 2026-10-26 — Timeline bars fill themselves from what has been delivered *(no migration)*

- **Each step's bar on the general timeline now shows its progress automatically**: the share of
  its shots or assets delivered (approved counts), or of its seconds for a step measured in footage,
  with N/A items left out. The same figure the dashboard counts.
- **Setting it by hand still works and overrides it**: drag the bar's progress handle or type a
  percentage in the step editor. Hand-set numbers carry a ✎ after the percentage.
- **"Back to automatic"** in the step editor hands a bar back to the count. Progress set by hand
  before today stays as it was until then.

## 2026-10-23 — Invoice notes: a Notes column you can type in *(no migration)*

- **A project's Finance management → Invoices list has a Notes column**, and each row's note is a
  box you can type in: press Enter or click away and it saves (only the note; nothing else on the
  invoice changes). Empty the box to clear it. So a note can go on an invoice recorded weeks ago.
- Same day, first pass (#86): the list printed notes as a grey line under the name, but only for
  invoices that already had one, and there was no way to add one afterwards, so on most screens
  nothing appeared. The Record invoices form always saved a Notes box and the finance database
  always had the column; the list just never showed it.
- The Notes box in Record invoices is the last one on the right of the grid; it now has a
  placeholder and the help text above the form says where it is.

## 2026-10-23 — Upload progress bar on Spell's task panel *(no migration)*

- **Uploading a version, a review or a comment with files now shows a progress bar** with the
  percentage, "X MB of Y MB" and the time left ("about 3 min left"), and the button counts up
  with it. The ticket, task and Brief upload bars show the time left too. Once the bytes are up it says
  "Saving on the server…" until the reply is back. Tickets, tasks and the Brief already had one.
- Goes with raising the host's PHP limits to 512 MB a file (cPanel → MultiPHP INI Editor:
  `upload_max_filesize` 512M, `post_max_size` 600M, `max_input_time` 900) and `upload_max_bytes`
  in the live `config.php` to match.
- If the host itself refuses an upload (too large, the firewall), the panel says so with the HTTP
  code instead of pouring the host's error page into the pane.

## 2026-10-23 — Naming convention on the Brief, enforced on every upload *(needs migration 067)*

- **A Naming convention section on the Brief**: one template for shots and one for assets, written
  with placeholders ({PROJECT}, {EPISODE}, {SHOT}, {TYPE}, {ASSET}, {STEP}, {VERSION}, {INITIALS}),
  with one-click presets matching Mana's MSD, FCM and STFC2 documents.
- **Step and asset type codes** (FX, AN, CH, EN…) are set per show, guessed from the names until
  typed. Whether the first version is V00 or V01 is set per show too.
- **On Spell's upload form** the expected name is shown before anything is picked, every picked file
  is checked straight away, and Send for review stays off until each one matches and carries the
  next version number. The server refuses the same files, so nothing gets around it.
- Matching ignores capitals and the file extension. Whole-show deliverables are not checked.

## 2026-10-22 — Spell: a task's Activity is now its Timeline *(migration 066 for reassignments, dates and notes)*

- **The Activity tab is now Timeline**: everything that happened to the task on one vertical line,
  newest at the top, each with a small date. Status changes, new versions (with a thumbnail that
  expands when clicked), comments, review notes, and, once migration 066 runs, reassignments, due
  date changes and edits to the task's note and link.
- **Every entry opens in a pop-up** over the panel: the full-size version with what changed and its
  final-files link, the whole comment or review with its files, or the before and after of a
  change. Buttons in the pop-up jump to Comments or Versions and notes. Escape closes it.

## 2026-10-22 — Spell: reviews on versions, a Notes column, links to final files *(needs migration 065)*

- **Make a review** (supervisors, Production, admins): on the Versions tab, pick which version it
  is about, write notes, and paste images straight into the text or attach files. Naming somebody
  rings their bell and emails them. Uploading a new version is still there, one click away.
- **Every version has a button at its top**: *Review notes · N* to show its notes, or *Make a
  review* to start one with that version already picked. Reviews also appear on the Comments tab,
  marked "review of v02".
- **The Comments column is now Notes**: a button with how many review notes the current version
  has, opening the task straight to them. The Version column is a button too.
- **Link to the final files** (Drive or LucidLink) can be left with a version. It shows as *Open
  final files* on that version and fills the task's Link column.

## 2026-10-22 — Spell: Version and Comments columns; a note on every version *(no migration)*

- **Version column:** each task shows its current version (v03). Click it to open the latest
  file: an image opens full size over the board, a video or PDF in a new tab.
- **Comments column:** a circle with the number of comments on the task. Click it to open the task
  on its Comments tab. Empty when nobody has said anything.
- **"What changed" is now required** when sending a version for review, and the form is headed
  **Upload new version**, in larger text.

## 2026-10-22 — Spell: send a version for review, and name who should look *(no migration)*

- **The Versions tab's button now says "Send for review"**, and the form sits at the top of the
  tab, above the versions, instead of under every preview.
- **Type @ in "What changed" to name a reviewer**, with the same picker as comments. They get a
  bell notification and an email, and their name is highlighted on the version.
- **The task panel opens to half the screen** (at least 480px wide), so previews have room.

## 2026-10-22 — Bug reports reach Claude; videos wait for David's description *(needs migration 064)*

- **The Section list on the 🐞 form only offers screens the person can open.** An artist no longer
  sees Historic fees, Finance, Users, Dashboard, Staffing and the other screens hidden from them.
- **A report filed with a video is marked 🎥 and flagged "Waiting for your description"**, because
  Claude can read screenshots but cannot watch a video. A new **Needs your description** filter on
  the Bugs page lists them, and admins write **notes for Claude** on any report; saving a note
  clears the flag.
- **Claude can pull every open report, screenshots included, and close it after fixing it.**
  `bugs_export.php` answers only requests carrying the secret `bug_export_key` from `config.php`;
  `tools/pull_bugs.py` downloads into `bug-inbox/`; the `/bugs` command works through them, opens
  a PR per fix, marks the report Fixed with the PR number, and flags anything unclear back to David.
- **Setup once:** put a long random `bug_export_key` in the server's `config.php` and the same value
  in `tools/.bug_key` on the machine that runs Claude.

## 2026-10-22 — A 🐞 Report a bug button on every screen *(needs migration 062)*

- **A Report a bug button, bottom left of every screen**, for everyone, artists and supervisors
  included. It asks for the **section** (preselected from the screen you are on), **what went
  wrong**, and **screenshots, GIFs or videos**. Your **name, your role and the date** are added
  automatically, along with the page you were on.
- **A Bugs link in the top bar** opens `bugs.php`: admins see every report (with a count of the
  open ones) and can mark each **Fixed**, **Won't fix** or reopen it; everyone else sees their own.
- Oversized files are refused in the form before sending, so the description is never lost.
- The button stays hidden until migration 062 is applied.

## 2026-10-22 — The Board is now called Spell *(no migration)*

- **The Board button and screen are renamed Spell**, and the page moved from `board.php` to
  `spell.php`. `board.php` redirects there, so old bookmarks and mention emails still open it.

## 2026-10-22 — Days off, and the schedule plans around them *(needs migration 060)*

- **A Days off section on every person page**: a first and last day and a reason. It counts on
  every show the person is on.
- **The scheduler now plans around each person's days off and their start and finish dates on the
  show.** Their tasks skip those days, and work goes to whoever on the step can finish it first.
  Re-run the schedule to see it; saved plans and hand-placed bars do not move by themselves.

## 2026-10-22 — Timeline: a dragged bar moves alone *(no migration)*

- **Dragging a step on the general timeline moves only that step.** The steps that wait for it no
  longer come along. The dependency arrows are still drawn and turn red where the move broke one.

## 2026-10-22 — The Board: a task panel *(no migration)*

- **Clicking a task opens it in a panel over the board**, so you can open one, adjust it, close it
  and open the next without leaving the page. Escape or the backdrop closes it.
- It carries the same Status, Assignee, Due, Link and Notes controls as the row — edit either, both
  follow — plus the **version label**, **hours logged**, and the task's own **history**, which says
  who changed what and whether it came from a person or the Plaky importer.

## 2026-10-22 — The Board: the screen that replaces Plaky *(needs migration 057 for the Link column only)*

- **A new Board**, reached from a button at the top of every page, with a show picker — one screen
  for the whole studio rather than a tab inside each show.
- Shots and assets grouped by episode or asset type, each opening to show its pipeline steps.
  Whole-show deliverables (an animatic, a colour script) sit in their own group with no sub-rows,
  exactly as they do in Plaky.
- **Status, assignee, due date, link and notes all save in place**, with no page reload. A refusal
  puts the old value back and says why.
- **A shot's own status is worked out from its tasks**, so nobody has to keep it up to date.
- **Frames are shown, never edited** — they come from the breakdown.
- **A due date typed here is the timeline's own date.** Setting one moves that bar and marks the
  task hand-planned, so re-running the schedule will not overwrite it.
- **Artists** see the shows they are staffed on and may set their own work to In progress or
  Pending review, the same limit My tasks keeps. The other statuses are listed but greyed.
- Search, expand-all and collapse-all across the board, plus a menu on each group for that
  group alone. Shots and assets start collapsed.
- **A bar across the top for the whole show**, and one on **each shot and each group** made of its tasks' own status colours,
  filling from the left as work finishes. Hovering one lists how many tasks are in each status.
  The bars line up down the column whatever the shots are called.
- **A shot or asset can carry its own note**, about the thing itself rather than about one
  step's work on it.
- **The headings stick to the top**, with filters on Status, Assignee and Due, a count of what
  matches, and a Clear button. Due filters by overdue, today, yesterday, this week (Mon to Fri),
  the next 7 days, a specific date, a range, has a date, or no date.
- **A shot reads In progress as soon as one of its tasks has been picked up**, rather than waiting
  for something to be finished. Which statuses mean that is now a tick on the Statuses screen
  *(migration 058 — the board is already right without it)*.
- Groups are named for the studio's phases — Pre-production, Production, Post-production —
  with the episode or asset type beside the name.

## 2026-10-21 — Budget pool: who is on each step *(no migration)*

- **A step's detail on the Budget pool lists everyone on it.** For each person: rate, budget in
  days and money, used, unused, invoiced, work done, and a plain reading. Over budget shows in
  red, worst first.

## 2026-10-21 — Budget pool donuts *(no migration)*

- **The Budget pool shows used and unused days as interactive donuts**, for the whole show and per
  step. Hovering a part says how many days it is. "Left" now reads "Unused".
- **Each step's detail has a status pie** beside the days: its shots or assets by status, with a
  legend, and hovering works there too.

## 2026-10-21 — Expense projection in whole days *(no migration)*

- **Every row's days are rounded up to a whole day on every project's expense projection.** Months,
  cost, subtotals, the total and the Excel export follow. Hover over a Days cell to see the
  unrounded figure. Projected costs rise slightly as a result.

## 2026-10-21 — Admins can make changes while viewing as a person *(no migration)*

- **"View the app as a specific person" now saves.** The admin acts as that person, with that
  person's permissions and on that person's own work, and everything is recorded as done by the
  admin. Previewing a generic role is still read-only.

## 2026-10-21 — My tasks: filters on Tasks/Tickets *(no migration)*

- **Tasks/Tickets on My tasks has column filters** on Project, Type, Status, Priority and Due, each a
  dropdown of what is on the list (Due also offers "(nothing)" for cards with no due date), with a
  live "N of M cards" count and a Clear button. Ref and Title keep their sort buttons only.

## 2026-10-21 — supervisor hiring, artist statuses, time removal, step days (PR #29 + follow-up, merged)

All four need **no migration**.

- **Supervisors can press Hire on Staffing**, and only Hire (the stage dropdown, adding candidates
  and filling slots stay with Production). **Every hire now emails the administrators** who hired
  whom, into which position, on which show. A hire by someone who cannot see rates does not carry a
  quoted rate across; the email says so.
- **Artists and supervisors set their own work only to In progress or Pending review** on My tasks.
  Anything else is Production's.
- **Production can remove any time entry on their own My tasks list**, including ones somebody else
  typed for them. Artists still remove only what they typed.
- **Dates & headcount has a Business days column**: the business days from start to deadline, both
  counted, weekends and studio holidays left out. (First shipped as calendar days plus working days,
  changed the same day.)

## 2026-10-21 — the latest batch (all merged to `master`, live)

- **PR #26 — Per-user project visibility + "view the app as a specific person".** *(needs migration
  056, for the audit trail only — the feature works without it.)*
  Two linked things. (1) Non-admin users now see only the shows they are **staffed on**; admins and
  Production still see everything; supervisors and artists are scoped. Reuses existing staffing data
  (`crew_projects` + `users.crew_id`) — no new "who sees what" table. (2) An admin can **preview the
  app as a specific named person** (read-only) from the Users page — their My tasks, their nav
  badge, their scoped project list — a step beyond the existing "preview as a role".
  **Known boundary:** this scopes the project *list* and the project-*hub* door only; direct
  deep-links to sub-pages are still reachable (matches the app's "hide the tab, don't lock the
  door" posture). **Prerequisite:** every real login needs `users.crew_id` set on the Users page, or
  a scoped user sees nothing.
- **PR #12 — Freelance/Vendor collaborator type lives on the person.** *(needs migrations 050 + 051.)*
  Each collaborator is Freelance (default) or Vendor. The type belongs to the **person** (in the
  artist database), edited on the Artists grid and the person page, and shown as a capsule inline in
  Staffing. (An earlier cut, migration 050, stored it per position and was superseded.)
- **PR #25 — "Last seen" shows real activity, not stale login.** *(needs migration 055.)*
  The Users-page "Last seen" column used to show each person's last *login*, which only refreshes on
  a fresh sign-in (a session lasts a week), so it read as stale. Now the app stamps a real last-seen
  on every authenticated page load, throttled to once per ~5 minutes per person. Old values
  self-heal the next time each person opens a page.
- **PR #24 — Artists & supervisors can log their own time on their own cards.** *(no migration.)*
  On My tasks, artists and supervisors can now start the timer, log hours by hand, and delete their
  own log entry on their own task cards — the same controls editors already had. Ownership is
  unchanged (still only your own rows; only admins can delete across people). A user needs a crew
  link to see these controls.
- **PR #23 — My tasks "Tasks/Tickets" UI polish.** *(no migration.)*
  Renamed the section heading to "Tasks/Tickets", added a Type column (Task vs Ticket), and moved
  the per-row Snooze control inline to match the Log button. Same inline styling applied to Studio
  Tasks for consistency.

## 2026-10-20

- **PR #21 — Snooze a card to a future date.** *(needs migration 054.)*
  Production (editor) and admins can snooze a task/ticket to a wake-up **date**. While that date is
  in the future the card drops off every active list (My tasks, board, Studio Tasks, step page) and
  returns on its own that day. Snooze is **separate from the due date** and does not move it.
- **PR #20 — New-task email + My-tasks nav badge.** *(the count works without a migration; the "new"
  colour needs migration 053.)*
  (a) Creating cards from the transcript / tasks flow now sends **one summary email per assigned
  person** (not one per card), and the screen reports who was emailed and who had no address.
  (b) The top-bar "My tasks" shows a count of your active cards, and the badge changes colour when a
  card is **new since you last opened My tasks**, clearing when you open it.

## 2026-10-19

- **PR #18 — Studio-time overhead panel on My tasks.** *(needs migration 052.)*
  A "Studio time" panel at the top of My tasks. Each person sees only their role's overhead
  categories, each with a Pomodoro Start button and a quick "log Xh" box, so leadership can log
  meetings/desk/reviews. **This batch also renames the "Editor" role to display as "Production"
  everywhere** (role unchanged underneath, no access change). Artists & supervisors can log their
  own overhead here.
- **PR #19 — Artist database search fix.** *(no migration.)*
  Artist search now **POSTs** the term (a GET with a URL in it tripped the host's firewall as "Not
  Acceptable"), and search now actually checks stored portfolio URLs, so pasting an ArtStation/reel
  link finds the artist. Same POST fix applied to the "Download as Excel" button. **Confirm on the
  live site** — the WAF isn't reproducible from the cloud dev environment.
- **PR #17 — Kick-off sign-off behaviour.** *(no migration — reuses the 049 tables.)*
  (a) Setting a project to Active opens the signer pop-up straight away, but only on the **first**
  activation. (b) A "Reopen edits" button withdraws a pending sign-off request and unfreezes the
  project, emailing each signer to wait for a new request. (c) A signed-off project can't go back to
  Setup (use On hold); the dropdown shows Setup greyed as "(signed off)".
- **PR #16 — Auto-archive at "Final".** *(no migration.)*
  Setting a task's status to "Final" archives it instantly (findable under the project's Archive /
  "Show archived"; revert the status to un-archive). Only "Final" is instant; other statuses still
  archive on the usual timer.
- **PR #15 — "+ New ticket" on both My tasks and Studio Tasks.** *(no migration.)*
  A Type dropdown (task vs ticket). A ticket must have an owner (My tasks defaults to you; Studio
  Tasks you pick). Shot/asset/pipeline pickers stay on the board.
- **PR #14 — Task detail "← Back" returns to My tasks for your own cards.** *(no migration.)*
  When the card is the viewer's own, the back link reads "← Back to my tasks"; others keep going to
  the board.
- **PR #13 — "+ New task" on My tasks (editors/admins).** *(no migration.)*
  Create a task without leaving the screen, via the shared `create_ticket()`; owner defaults to you;
  project optional/unfiled. Also fixed a latent bug: the create path now always loads the mailer.

## 2026-10-17 (and the first batch of this run)

- **PR #2 — Supervisor role.** *(needs migration 047.)* Artist permissions plus view-only Timeline
  and Staffing, and editable Shots. Artists/Bookings readable by all (rates stay admin-only).
- **PR #3 — Pomodoro timer + clock fix.** *(needs migration 048.)* The My-tasks running timer works
  in Pomodoro cycles; overruns cap at the block length and extra time is logged manually.
- **PR #4 / #17 — Kick-off sign-off.** *(needs migration 049 + `finance_install_08.sql` by hand.)*
  A project in `setup` becomes `active` only once the named signers (Tim and Jorik, pre-ticked)
  approve; what they approved is kept as a snapshot. The postmortem's "Kick-off vs now" screen
  compares that snapshot with today. (Behaviour refinements shipped as PR #17, above.)
- **PR #1 — Project switcher dropdown.** The project name in the top bar switches you to the same
  screen on another show.
- **PR #5 — Ideal quotas tab removed.** Days-per-item now lives only on Dates & headcount (the
  Finance "Ideal quotas" tab showed the same number and was dropped).
- **PR #6 — Plaky import stops reading "Time spent".** Time is logged in Anima now, so the importer
  ignores that column whether or not the file carries it. Old figures already imported are left
  untouched.
- **PR #7 — Bulk rates on the expense projection.** Set one rate on many rows at once.
- **PR #8 — Editable status dropdown on Studio Tasks.** Change a card's status straight from the
  list.
- **PR #9 — Freelance/Vendor type (position-based).** *(Superseded by PR #12, which moved the type to
  the person.)*
- **PR #10 — Removed the old Plaky "time logged" display screens** from dashboard, person, team, item
  and My tasks.
- **PR #11 — Narrowed the Status column** on the projects list to fit its content.

---

## Earlier milestones (before this run)

These were built and deployed earlier; the detail and reasoning live in `docs/ROADMAP.md` and
`docs/DECISIONS.md`. Headlines:

- **2026-10-07 → 10-16:** unfiled cards (capture before filing), the stop-cost panel
  ("what has this show cost us so far?"), a rebuilt Finance Overview with seven cost figures and a
  Final balance, N/A on the shot breakdown, a stopwatch on My tasks, the `postmortem` project state,
  "The Studio" (a project row that is not a show), and the **Budget pool** (the show in days). An
  AI transcript-to-tasks reader (`includes/ai.php`, the app's one external call).
- **2026-09:** the app went dark in Mana's colours (tokenised CSS), per-project ideal quotas,
  Bookings (cross-show clashes), Staffing merging Crew + Hiring, the artist database grid, the
  read-only artist role, timeline versions, step-progress editing, the Studio Tasks view.
- **2026-08:** the core was built phase by phase — schema + migrations, the setup wizard, Plaky
  import + the status model, the forward/reverse scheduler, the timeline UI (ported from STFC),
  reporting, tickets/tasks with attachments and email, the tracking grid, people/performance, the
  whole money side in its separate database, and hiring/contracts.

For the full origin story, the build order, and the ~20 hard-won engineering lessons, read
`START_HERE.md`.
