-- finance_install_21 — the studio's cashflow: money coming in, and a starting balance.
--
-- FINANCE DATABASE. Applied from migrate.php → Finance database updates (or by
-- hand in phpMyAdmin, into the finance database, once).
--
-- David, 2026-12-09: "a new tab in the studio finances with a basic cashflow to
-- see what was paid per month, when a new payment was made and how are we
-- looking with the cash flow". He chose to type the money coming in himself and
-- to keep a running balance from a starting figure.
--
-- Money GOING OUT is not stored here: it is read from what Anima already has
-- (paid invoices, and the studio fixed costs of finance_install_20). Only the two
-- things nothing else records live in these tables.
--
-- Admin only, like every figure in this database. Until this is applied the
-- Cashflow tab still shows the money going out, and says this file is needed.

-- Money received: a client payment, a fee, anything that came into the account.
-- USD, like every figure in Anima by default.
CREATE TABLE IF NOT EXISTS cash_receipts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  received_date DATE NOT NULL,
  -- DECIMAL, never FLOAT: it is money and it is summed.
  amount DECIMAL(12,2) NOT NULL,
  -- Who paid it (a client, usually). Free text.
  source VARCHAR(160) NOT NULL DEFAULT '',
  -- The show it was for, when it was for one. projects.id in the PRODUCTION
  -- database; no foreign key, different database (DECISIONS, 2026-08-12).
  project_id INT DEFAULT NULL,
  project_code VARCHAR(20) DEFAULT NULL,
  notes VARCHAR(500) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  created_by VARCHAR(100) DEFAULT NULL,
  KEY idx_cash_receipts_date (received_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The cash the studio had on the 1st of a month: where the running balance
-- starts. A change is a NEW row, so the old figure, who typed it and when are
-- kept; the newest row is the one used.
CREATE TABLE IF NOT EXISTS cash_opening_balance (
  id INT AUTO_INCREMENT PRIMARY KEY,
  -- Always the 1st of a month.
  as_of DATE NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  notes VARCHAR(500) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  created_by VARCHAR(100) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
