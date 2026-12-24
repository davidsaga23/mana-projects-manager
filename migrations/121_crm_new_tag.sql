-- 121 - Commercial: the "New" tag on freshly added leads.
--
-- David, 2026-12-24: "for any new or fresh lead added/appended let's add a tag
-- saying it's new". A company or person whose seen_at is empty shows New in
-- Prospects. It is stamped when someone opens it (the company drawer, the
-- person's detail) or edits it, wherever the lead came from: Find leads, a CSV
-- import, the sheet sync, Apollo.
--
-- Everything already in Commercial when this runs counts as seen, so only what
-- arrives from now on is tagged. Until it runs, nothing shows New.

ALTER TABLE crm_leads
  ADD COLUMN seen_at DATETIME NULL DEFAULT NULL;

ALTER TABLE crm_contacts
  ADD COLUMN seen_at DATETIME NULL DEFAULT NULL;

UPDATE crm_leads SET seen_at = NOW() WHERE seen_at IS NULL;
UPDATE crm_contacts SET seen_at = NOW() WHERE seen_at IS NULL;
