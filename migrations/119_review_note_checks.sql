-- 119 - Following up review notes: each note ticked done by the artist, then
-- confirmed by the supervisor, then closed when the director approves.
--
-- David, 2026-12-23: "We're also having the issue of following up with the notes
-- and making sure those have been addressed". The artist cannot send a new
-- version until every open note on the task is ticked done; the supervisor sees
-- every open note (from any version, tagged v01, v02...) with the artist's tick
-- and initials, and confirms or reopens each one; approving at Pending review
-- confirms whatever is left (after a warning); the director's final approval
-- closes them all, and a closed note shows on no later version.
--
-- One row per review note, made when the note is written (board_comment_add()).
-- ⚠ ONLY NOTES WRITTEN AFTER THIS RUNS ARE FOLLOWED (David's answer, same day:
-- "Only new notes"): an older note has no row, so it never blocks an upload.
-- The note itself stays in ticket_comments; this only says where it stands.
--
-- The names are copied next to the ids, as franky_saves does, so the initials
-- still read right if an account is renamed or removed.
--
-- Until this runs, versions and notes work exactly as before. Safe to run twice.

CREATE TABLE IF NOT EXISTS review_note_checks (
  comment_id      INT NOT NULL PRIMARY KEY,           -- the review note (ticket_comments.id)
  progress_id     INT NOT NULL,                       -- its task
  artist_by       INT DEFAULT NULL,                   -- users.id who ticked it done with an upload
  artist_name     VARCHAR(100) NOT NULL DEFAULT '',
  artist_at       DATETIME DEFAULT NULL,
  sup_by          INT DEFAULT NULL,                   -- users.id of the reviewer who confirmed it
  sup_name        VARCHAR(100) NOT NULL DEFAULT '',
  sup_at          DATETIME DEFAULT NULL,
  closed_at       DATETIME DEFAULT NULL,              -- set by the final approval
  closed_by_name  VARCHAR(100) NOT NULL DEFAULT '',
  created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_progress_open (progress_id, closed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
