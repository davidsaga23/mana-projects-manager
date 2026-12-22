-- 118 - Commercial: Apollo leads, Claude grading, Apollo fill-in and job checks,
-- and the two-way Google Sheet of leads.
--
-- David, 2026-12-22, with Jorik and Tim: "We go to apollo, create a list or
-- filters, export and get a CSV", feed it to Commercial, keep it in a Google
-- Sheet that is "the source of truth" and syncs both ways, and from Commercial
-- ask Claude to grade leads (deep search, size, budget, current projects,
-- buying intent), fill missing emails and phones from Apollo, and check who
-- has changed company. The rules live in includes/crm_facts.php,
-- includes/crm_jobs.php, includes/crm_research.php, includes/apollo.php and
-- includes/crm_sheet.php; this file only makes room for them.
--
-- ⚠ SIDE TABLES, NOT NEW COLUMNS on crm_leads / crm_contacts. Every statement
-- here is CREATE TABLE IF NOT EXISTS, so the file re-runs harmlessly if it ever
-- has to (migrations/README.md), and the CRM's own tables, and every screen
-- that reads them, are untouched. A lead or contact with no row here simply
-- has no Apollo or research data yet.
--
--   crm_lead_facts     one row per lead: the company facts from Apollo (size,
--                      revenue, funding, location, LinkedIn, buying intent) and
--                      Claude's grade with its reasons, projects and hooks.
--   crm_contact_facts  one row per contact: Apollo's ids, LinkedIn, seniority,
--                      the three Apollo phones, email status, and the last job
--                      check (still there / moved, and where to).
--   crm_jobs           the background queue: grade a lead, fill a contact from
--                      Apollo, check a contact's job. Run by cron_crm.php, never
--                      inside a page, so a slow search cannot slow Anima down.
--   crm_sheet_rows     what the last sheet sync agreed each contact's row said,
--                      so the next sync can tell which side changed a cell.
--
-- Until this runs, Commercial works exactly as before and the new buttons say
-- that this update is needed.

CREATE TABLE IF NOT EXISTS crm_lead_facts (
  lead_id                INT NOT NULL PRIMARY KEY,
  apollo_account_id      VARCHAR(40)   NOT NULL DEFAULT '',
  linkedin_url           VARCHAR(255)  NOT NULL DEFAULT '',
  employees              INT           DEFAULT NULL,
  industry               VARCHAR(120)  NOT NULL DEFAULT '',
  annual_revenue         BIGINT        DEFAULT NULL,           -- USD, as Apollo estimates it
  total_funding          BIGINT        DEFAULT NULL,           -- USD
  latest_funding         VARCHAR(60)   NOT NULL DEFAULT '',    -- e.g. Series B
  latest_funding_amount  BIGINT        DEFAULT NULL,           -- USD
  last_raised_at         DATE          DEFAULT NULL,
  city                   VARCHAR(120)  NOT NULL DEFAULT '',
  country                VARCHAR(80)   NOT NULL DEFAULT '',
  keywords               TEXT          DEFAULT NULL,
  parent_company         VARCHAR(255)  NOT NULL DEFAULT '',
  intent_topic           VARCHAR(160)  NOT NULL DEFAULT '',
  intent_score           VARCHAR(20)   NOT NULL DEFAULT '',
  grade                  CHAR(1)       DEFAULT NULL,           -- A / B / C / D
  grade_score            TINYINT UNSIGNED DEFAULT NULL,        -- 0-100
  grade_summary          TEXT          DEFAULT NULL,
  grade_detail           MEDIUMTEXT    DEFAULT NULL,           -- JSON: criteria, projects, hooks, sources
  graded_at              DATETIME      DEFAULT NULL,
  updated_at             DATETIME      NOT NULL,
  KEY idx_crm_lf_grade (grade),
  FOREIGN KEY (lead_id) REFERENCES crm_leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_contact_facts (
  contact_id        INT NOT NULL PRIMARY KEY,
  apollo_person_id  VARCHAR(40)   NOT NULL DEFAULT '',
  linkedin_url      VARCHAR(255)  NOT NULL DEFAULT '',
  seniority         VARCHAR(60)   NOT NULL DEFAULT '',
  department        VARCHAR(160)  NOT NULL DEFAULT '',
  email_status      VARCHAR(30)   NOT NULL DEFAULT '',
  direct_phone      VARCHAR(80)   NOT NULL DEFAULT '',
  mobile_phone      VARCHAR(80)   NOT NULL DEFAULT '',
  corporate_phone   VARCHAR(80)   NOT NULL DEFAULT '',
  city              VARCHAR(120)  NOT NULL DEFAULT '',
  country           VARCHAR(80)   NOT NULL DEFAULT '',
  job_status        VARCHAR(10)   NOT NULL DEFAULT '',         -- '' not checked / same / moved / unknown
  job_company       VARCHAR(255)  NOT NULL DEFAULT '',         -- where Apollo says they are now
  job_title         VARCHAR(255)  NOT NULL DEFAULT '',
  job_checked_at    DATETIME      DEFAULT NULL,
  enriched_at       DATETIME      DEFAULT NULL,
  updated_at        DATETIME      NOT NULL,
  KEY idx_crm_cf_person (apollo_person_id),
  FOREIGN KEY (contact_id) REFERENCES crm_contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_jobs (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  kind         VARCHAR(10)  NOT NULL,                          -- grade / enrich / jobcheck
  lead_id      INT NOT NULL,
  contact_id   INT DEFAULT NULL,
  status       VARCHAR(10)  NOT NULL DEFAULT 'queued',         -- queued / running / waiting / done / failed
  phones       TINYINT(1)   NOT NULL DEFAULT 0,                -- enrich: also reveal mobile numbers (costs more)
  attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ext_ref      VARCHAR(80)  NOT NULL DEFAULT '',               -- Apollo's request id while phones are pending
  note         TEXT         DEFAULT NULL,                      -- what happened, or why it failed
  cost_usd     DECIMAL(8,4) NOT NULL DEFAULT 0,                -- Claude: estimated from the usage it reports
  credits      SMALLINT UNSIGNED NOT NULL DEFAULT 0,           -- Apollo credits, estimated
  created_by   INT DEFAULT NULL,
  created_at   DATETIME NOT NULL,
  started_at   DATETIME DEFAULT NULL,
  finished_at  DATETIME DEFAULT NULL,
  KEY idx_crm_job_status (status, id),
  KEY idx_crm_job_lead (lead_id),
  FOREIGN KEY (lead_id) REFERENCES crm_leads(id) ON DELETE CASCADE,
  FOREIGN KEY (contact_id) REFERENCES crm_contacts(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_sheet_rows (
  contact_id  INT NOT NULL PRIMARY KEY,                        -- no foreign key: a deleted contact must still be recognised
  vals        MEDIUMTEXT NOT NULL,                             -- JSON: column => the value both sides last agreed on
  gone        TINYINT(1) NOT NULL DEFAULT 0,                   -- 1 once its row was deleted from the sheet
  synced_at   DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
