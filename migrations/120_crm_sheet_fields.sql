-- 120 - Commercial: the leads sheet's own per-person columns, kept in Anima.
--
-- David and Tim, 2026-12-23 (review of the leads tool): each person is a lead
-- of their own, with the GAMES tab's Priority (H), Outreach status (I),
-- Contacted through (J), Date of First Lead (K), Date Last Contacted (L),
-- Other Notes (M) and Contacted by (N), shown and editable in Prospects, and
-- synced both ways with the sheet like the other columns (includes/crm_sheet.php).
-- Until 2026-12-23 these columns lived only in the sheet.
--
-- One row per sheet row: row_id is the contact's id, or MINUS the lead's id
-- for a company row with nobody on it yet (the same key crm_sheet_rows uses).
-- The dates are kept as the sheet writes them (text), so a sync never rewrites
-- how a date looks in the sheet; Anima reads them for sorting.
--
-- Until this runs, Prospects shows these columns empty and the sync leaves
-- them alone. Safe to run twice.

CREATE TABLE IF NOT EXISTS crm_row_fields (
  row_id            INT NOT NULL PRIMARY KEY,         -- crm_contacts.id, or -crm_leads.id for a company row
  priority          VARCHAR(60) NOT NULL DEFAULT '',
  outreach_status   VARCHAR(120) NOT NULL DEFAULT '',
  contacted_through VARCHAR(120) NOT NULL DEFAULT '',
  first_lead        VARCHAR(40) NOT NULL DEFAULT '',  -- as typed in the sheet, e.g. 3/14/2025
  last_contacted    VARCHAR(40) NOT NULL DEFAULT '',
  notes             TEXT NULL,
  contacted_by      VARCHAR(120) NOT NULL DEFAULT '',
  updated_at        DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
