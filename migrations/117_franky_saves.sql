-- 117 - Saved Frankies: a copy of a show's timeline as it stood, to look back on.
--
-- David, 2026-12-17: "let's build a save button, that will save a copy of the
-- timeline with those versions, status and so on through time. Similarly to the
-- timeline feature, we could be able to take a look at previous frankies".
--
-- One row per save. `payload` is the playlist exactly as Franky played it at
-- that moment (includes/franky.php, franky_playlist()): each shot in order, its
-- length, the version id that played, its Department and version label, and its
-- status with the date that status last changed. Kept as JSON, not as rows, on
-- purpose: a save is a picture of a moment and is never queried shot by shot,
-- and copying the names (Department, status, shot code) means a save still reads
-- right after a status or a Department is renamed or a shot deleted.
--
-- The files themselves are NOT copied. A save points at the version ids, which
-- stay on the server (versions are never overwritten, only added), and
-- attachment.php still checks the show each time one is opened.
--
-- Until this runs, Franky works as before and its Save button explains that it
-- needs this update. Safe to run twice.

CREATE TABLE IF NOT EXISTS franky_saves (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  project_id      INT NOT NULL,
  title           VARCHAR(150) NOT NULL DEFAULT '',   -- optional, e.g. "Before the client call"
  dept_name       VARCHAR(100) NOT NULL DEFAULT '',   -- "Furthest along (auto)" or the Department picked
  episode         VARCHAR(20)  NOT NULL DEFAULT '',
  shot_count      INT NOT NULL DEFAULT 0,
  payload         MEDIUMTEXT NOT NULL,
  saved_by        INT DEFAULT NULL,
  saved_by_name   VARCHAR(100) NOT NULL DEFAULT '',
  created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_project_created (project_id, created_at),
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
