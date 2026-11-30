-- finance_install_20 — the studio's fixed costs, and the studio day rate.
--
-- FINANCE DATABASE. Applied from migrate.php → Finance database updates (or by
-- hand in phpMyAdmin, into the finance database, once).
--
-- David, 2026-11-24: "sum payroll + rent + licenses or any other fixed cost, get
-- a daily cost as Studio cost". Leadership payroll comes from Jorik as ONE
-- monthly figure for David, Tim and Renata: no personal salary is stored here,
-- and nothing in these tables can hold one. Junior keeps his own salary
-- (crew_terms.monthly_salary, finance_install_17); Diego stays a freelancer.
--
-- day rate = the month's fixed costs ÷ (headcount × 21 working days)
--
-- Admin only, like every figure in this database. Until this is applied, Studio
-- finances says so and every show's forecast is exactly what it was.

-- The group the costs belong to. One row, "Studio", to start; kept as a table
-- so a second group can be added later without a new file.
CREATE TABLE IF NOT EXISTS studio_cost_pools (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60) NOT NULL,
  -- People the costs pay for. Never a list of salaries, only a count.
  headcount INT NOT NULL DEFAULT 3,
  -- The fixed divisor (DECISIONS 2026-11-02), so the rate does not move between
  -- a short month and a long one.
  working_days_per_month DECIMAL(4,1) NOT NULL DEFAULT 21.0,
  -- For turning leadership's logged hours into days.
  hours_per_day DECIMAL(4,1) NOT NULL DEFAULT 8.0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  updated_by VARCHAR(100) DEFAULT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The settings row, not data: headcount 3 (David, Tim, Renata) and 21 days,
-- both editable on Studio finances. No cost is seeded.
INSERT INTO studio_cost_pools (name, headcount, working_days_per_month, hours_per_day)
SELECT 'Studio', 3, 21.0, 8.0 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM studio_cost_pools);

-- One recurring cost. A change of amount is a NEW ROW from a date: the old one
-- gets effective_to and is never overwritten, so past months keep their rate.
CREATE TABLE IF NOT EXISTS studio_fixed_costs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pool_id INT NOT NULL,
  name VARCHAR(120) NOT NULL,
  category ENUM('payroll','rent','license','service','overtime','other') NOT NULL DEFAULT 'other',
  amount DECIMAL(12,2) NOT NULL,
  -- USD by default. Another currency (rent in pesos) keeps its own amount and
  -- ONE fixed rate for this row, shown as "$1,000.00 (MXN 20,000.00)". A new
  -- rate is a new row from a date, like a new amount.
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  usd_per_unit DECIMAL(14,6) DEFAULT NULL,
  -- one_off is money spent in one month (overtime paid): in that month's cost,
  -- never in the rate.
  period ENUM('monthly','annual','one_off') NOT NULL DEFAULT 'monthly',
  effective_from DATE NOT NULL,
  effective_to DATE DEFAULT NULL,
  notes VARCHAR(255) DEFAULT NULL,
  created_by VARCHAR(100) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_studio_fixed_costs_pool (pool_id, effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Whose logged time draws a show's studio days down. crew ids from the main
-- database (David, Tim, Renata). NO salary or rate column, on purpose.
CREATE TABLE IF NOT EXISTS studio_cost_members (
  pool_id INT NOT NULL,
  crew_id INT NOT NULL,
  PRIMARY KEY (pool_id, crew_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
