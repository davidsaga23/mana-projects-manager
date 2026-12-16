-- 113 - Departments that apply to EPISODES: one task per episode of the show.
--
-- David, 2026-12-14: "how can I change the animatic to apply for episodes (one
-- animatic per episode)?", then "Yes, build it". A department's Applies to
-- could be Shots, Assets, Both or The whole project; this adds Episodes. The
-- rules live in includes/episodes.php; this file only makes room for the word.
--
-- Widening an ENUM is additive: every existing value keeps its meaning, and
-- re-running this file changes nothing (the same pattern as migration 006).
--
--   pipeline_steps           a show's own departments
--   pipeline_template_steps  saved pipelines, so a template can carry it
--   step_library             the remembered department names. It never got
--                            'project' either (migration 002 predates 006), so
--                            it takes both here, and remembering a whole-
--                            project department stops being refused.
--   quota_standards          the studio's days-per-unit sheet (migration 026)

ALTER TABLE pipeline_steps
  MODIFY COLUMN applies_to ENUM('shot','asset','both','project','episode') NOT NULL DEFAULT 'shot';

ALTER TABLE pipeline_template_steps
  MODIFY COLUMN applies_to ENUM('shot','asset','both','project','episode') NOT NULL DEFAULT 'shot';

ALTER TABLE step_library
  MODIFY COLUMN applies_to ENUM('shot','asset','both','project','episode') NOT NULL DEFAULT 'shot';

ALTER TABLE quota_standards
  MODIFY COLUMN applies_to ENUM('shot','asset','both','project','episode') NOT NULL DEFAULT 'shot';
