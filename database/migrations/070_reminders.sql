-- Reminders: filing deadlines to the company (e-mail/SMS/dashboard) and payment reminders to customers.
-- New tables only. No existing data is changed. Undo: DROP the three tables.

-- One row per company that has saved its reminder settings. No row = nothing is sent (opt-in),
-- but the dashboard still shows upcoming deadlines.
CREATE TABLE IF NOT EXISTS bookkeeping_reminder_settings (
  tenant_id INT UNSIGNED NOT NULL PRIMARY KEY,
  email VARCHAR(191) NOT NULL DEFAULT '',
  phone VARCHAR(50) NOT NULL DEFAULT '',
  remind_vat TINYINT(1) NOT NULL DEFAULT 1,
  remind_agi TINYINT(1) NOT NULL DEFAULT 0,
  remind_ink2 TINYINT(1) NOT NULL DEFAULT 1,
  remind_annual_report TINYINT(1) NOT NULL DEFAULT 1,
  deadline_sms TINYINT(1) NOT NULL DEFAULT 0,
  customer_reminders TINYINT(1) NOT NULL DEFAULT 0,
  customer_reminder_days SMALLINT UNSIGNED NOT NULL DEFAULT 7,
  customer_reminder_sms TINYINT(1) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_rs_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- A deadline the user has marked as done (e.g. "vat:2026-01-01:2026-03-31"). Stops its reminders.
CREATE TABLE IF NOT EXISTS bookkeeping_deadline_done (
  tenant_id INT UNSIGNED NOT NULL,
  ref VARCHAR(80) NOT NULL,
  done_by INT UNSIGNED NULL,
  done_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, ref),
  CONSTRAINT fk_dd_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Every reminder sent, one row per deadline/invoice, step and channel. The unique key is what
-- stops the daily job from sending the same reminder twice, also if it runs more than once a day.
CREATE TABLE IF NOT EXISTS bookkeeping_reminders_sent (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  ref VARCHAR(80) NOT NULL,
  step VARCHAR(10) NOT NULL,
  channel ENUM('email','sms') NOT NULL,
  recipient VARCHAR(191) NOT NULL DEFAULT '',
  result VARCHAR(255) NOT NULL DEFAULT '',
  sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_reminder (tenant_id, ref, step, channel),
  CONSTRAINT fk_rsent_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;
