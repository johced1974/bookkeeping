-- Bookkeeping platform: initial schema. All tables are prefixed bookkeeping_.
-- Money is stored as integer öre (BIGINT) to avoid rounding errors.

CREATE TABLE IF NOT EXISTS bookkeeping_users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  auth_subject VARCHAR(191) NOT NULL,
  email VARCHAR(191) NOT NULL,
  name VARCHAR(191) NOT NULL DEFAULT '',
  locale CHAR(2) NOT NULL DEFAULT 'sv',
  is_super_admin TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_tenant_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL,
  UNIQUE KEY uq_users_subject (auth_subject),
  KEY ix_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- A tenant is one company (one set of books).
CREATE TABLE IF NOT EXISTS bookkeeping_tenants (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(191) NOT NULL,
  org_nr VARCHAR(20) NOT NULL,
  legal_form VARCHAR(20) NOT NULL DEFAULT 'AB',
  vat_number VARCHAR(20) NOT NULL DEFAULT '',
  address_line1 VARCHAR(191) NOT NULL DEFAULT '',
  address_line2 VARCHAR(191) NOT NULL DEFAULT '',
  postal_code VARCHAR(10) NOT NULL DEFAULT '',
  city VARCHAR(100) NOT NULL DEFAULT '',
  country CHAR(2) NOT NULL DEFAULT 'SE',
  email VARCHAR(191) NOT NULL DEFAULT '',
  phone VARCHAR(50) NOT NULL DEFAULT '',
  website VARCHAR(191) NOT NULL DEFAULT '',
  contact_person VARCHAR(191) NOT NULL DEFAULT '',
  bankgiro VARCHAR(20) NOT NULL DEFAULT '',
  plusgiro VARCHAR(20) NOT NULL DEFAULT '',
  iban VARCHAR(40) NOT NULL DEFAULT '',
  bic VARCHAR(20) NOT NULL DEFAULT '',
  sni_code VARCHAR(10) NOT NULL DEFAULT '',
  f_skatt TINYINT(1) NOT NULL DEFAULT 1,
  vat_registered TINYINT(1) NOT NULL DEFAULT 1,
  vat_period ENUM('month','quarter','year') NOT NULL DEFAULT 'quarter',
  accounting_method ENUM('invoice','cash') NOT NULL DEFAULT 'invoice',
  accounting_standard ENUM('K1','K2','K3') NOT NULL DEFAULT 'K2',
  fiscal_year_start_month TINYINT UNSIGNED NOT NULL DEFAULT 1,
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_tenants_orgnr (org_nr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bookkeeping_memberships (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  invited_email VARCHAR(191) NOT NULL DEFAULT '',
  role ENUM('owner','bookkeeper','readonly') NOT NULL DEFAULT 'bookkeeper',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_membership (tenant_id, user_id),
  KEY ix_membership_email (invited_email),
  CONSTRAINT fk_mem_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_mem_user FOREIGN KEY (user_id) REFERENCES bookkeeping_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bookkeeping_fiscal_years (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  locked_through DATE NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_fy (tenant_id, start_date),
  CONSTRAINT fk_fy_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Chart of accounts per tenant (BAS). vat_box = momsdeklaration box (ruta) the account reports to.
CREATE TABLE IF NOT EXISTS bookkeeping_accounts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  number INT UNSIGNED NOT NULL,
  name_sv VARCHAR(191) NOT NULL,
  name_en VARCHAR(191) NOT NULL DEFAULT '',
  vat_box VARCHAR(4) NULL,
  sru_code VARCHAR(10) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_account (tenant_id, number),
  CONSTRAINT fk_acc_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Opening balances (ingående balans) per fiscal year and balance account.
CREATE TABLE IF NOT EXISTS bookkeeping_opening_balances (
  fiscal_year_id INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  account_number INT UNSIGNED NOT NULL,
  amount_ore BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (fiscal_year_id, account_number),
  KEY ix_ob_tenant (tenant_id),
  CONSTRAINT fk_ob_fy FOREIGN KEY (fiscal_year_id) REFERENCES bookkeeping_fiscal_years(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bookkeeping_voucher_series (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  code VARCHAR(5) NOT NULL,
  name VARCHAR(100) NOT NULL,
  UNIQUE KEY uq_series (tenant_id, code),
  CONSTRAINT fk_series_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Verifikat. Drafts have number NULL; posting assigns the next gapless number in the series and year.
CREATE TABLE IF NOT EXISTS bookkeeping_vouchers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  fiscal_year_id INT UNSIGNED NOT NULL,
  series VARCHAR(5) NOT NULL DEFAULT 'A',
  number INT UNSIGNED NULL,
  voucher_date DATE NOT NULL,
  description VARCHAR(255) NOT NULL DEFAULT '',
  status ENUM('draft','posted') NOT NULL DEFAULT 'draft',
  reverses_voucher_id INT UNSIGNED NULL,
  reversed_by_voucher_id INT UNSIGNED NULL,
  source VARCHAR(20) NOT NULL DEFAULT 'manual',
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  posted_by INT UNSIGNED NULL,
  posted_at DATETIME NULL,
  UNIQUE KEY uq_voucher_number (tenant_id, fiscal_year_id, series, number),
  KEY ix_voucher_date (tenant_id, voucher_date),
  CONSTRAINT fk_v_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_v_fy FOREIGN KEY (fiscal_year_id) REFERENCES bookkeeping_fiscal_years(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bookkeeping_voucher_rows (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  voucher_id INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  row_no SMALLINT UNSIGNED NOT NULL,
  account_number INT UNSIGNED NULL,
  description VARCHAR(255) NOT NULL DEFAULT '',
  debit_ore BIGINT NOT NULL DEFAULT 0,
  credit_ore BIGINT NOT NULL DEFAULT 0,
  KEY ix_rows_voucher (voucher_id),
  KEY ix_rows_account (tenant_id, account_number),
  CONSTRAINT fk_rows_voucher FOREIGN KEY (voucher_id) REFERENCES bookkeeping_vouchers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bookkeeping_attachments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  voucher_id INT UNSIGNED NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  storage_path VARCHAR(255) NOT NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_att_voucher (voucher_id),
  CONSTRAINT fk_att_voucher FOREIGN KEY (voucher_id) REFERENCES bookkeeping_vouchers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Append-only audit trail (behandlingshistorik).
CREATE TABLE IF NOT EXISTS bookkeeping_audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NULL,
  entity VARCHAR(40) NOT NULL,
  entity_id INT UNSIGNED NULL,
  action VARCHAR(40) NOT NULL,
  before_json MEDIUMTEXT NULL,
  after_json MEDIUMTEXT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY ix_audit_entity (tenant_id, entity, entity_id),
  KEY ix_audit_time (tenant_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Saved VAT returns, so a declared period is frozen and can later be exported to Skatteverket.
CREATE TABLE IF NOT EXISTS bookkeeping_vat_returns (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  boxes_json TEXT NOT NULL,
  settlement_voucher_id INT UNSIGNED NULL,
  status ENUM('draft','reported') NOT NULL DEFAULT 'draft',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_vat_period (tenant_id, period_start, period_end),
  CONSTRAINT fk_vat_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;
