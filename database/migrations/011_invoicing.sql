-- Invoicing: products, customers, customer invoices (kundfakturor), payments and per-company settings.
-- Money in öre (BIGINT). Quantities in hundredths (1,5 h = 150).

CREATE TABLE IF NOT EXISTS bookkeeping_products (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  sku VARCHAR(50) NOT NULL DEFAULT '',
  name VARCHAR(191) NOT NULL,
  description VARCHAR(500) NOT NULL DEFAULT '',
  unit VARCHAR(20) NOT NULL DEFAULT 'st',
  price_ore BIGINT NOT NULL DEFAULT 0,
  vat_rate TINYINT UNSIGNED NOT NULL DEFAULT 25,
  kind ENUM('service','goods') NOT NULL DEFAULT 'service',
  account_number INT UNSIGNED NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_products_tenant (tenant_id, is_active),
  CONSTRAINT fk_products_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bookkeeping_customers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  customer_no INT UNSIGNED NOT NULL,
  name VARCHAR(191) NOT NULL,
  org_nr VARCHAR(20) NOT NULL DEFAULT '',
  vat_number VARCHAR(20) NOT NULL DEFAULT '',
  email VARCHAR(191) NOT NULL DEFAULT '',
  phone VARCHAR(50) NOT NULL DEFAULT '',
  address_line1 VARCHAR(191) NOT NULL DEFAULT '',
  address_line2 VARCHAR(191) NOT NULL DEFAULT '',
  postal_code VARCHAR(20) NOT NULL DEFAULT '',
  city VARCHAR(100) NOT NULL DEFAULT '',
  country CHAR(2) NOT NULL DEFAULT 'SE',
  vat_type ENUM('se','eu','export') NOT NULL DEFAULT 'se',
  language CHAR(2) NOT NULL DEFAULT 'sv',
  payment_terms SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  their_reference VARCHAR(191) NOT NULL DEFAULT '',
  notes VARCHAR(1000) NOT NULL DEFAULT '',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_customer_no (tenant_id, customer_no),
  CONSTRAINT fk_customers_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Drafts have number NULL. Issued invoices are locked (corrections are made with a credit invoice).
CREATE TABLE IF NOT EXISTS bookkeeping_invoices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  customer_id INT UNSIGNED NULL,
  kind ENUM('invoice','credit') NOT NULL DEFAULT 'invoice',
  number INT UNSIGNED NULL,
  status ENUM('draft','issued','paid') NOT NULL DEFAULT 'draft',
  invoice_date DATE NOT NULL,
  due_date DATE NOT NULL,
  delivery_date DATE NULL,
  payment_terms SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  customer_name VARCHAR(191) NOT NULL DEFAULT '',
  customer_address TEXT NULL,
  customer_org_nr VARCHAR(20) NOT NULL DEFAULT '',
  customer_vat_number VARCHAR(20) NOT NULL DEFAULT '',
  customer_email VARCHAR(191) NOT NULL DEFAULT '',
  vat_type ENUM('se','eu','export') NOT NULL DEFAULT 'se',
  language CHAR(2) NOT NULL DEFAULT 'sv',
  our_reference VARCHAR(191) NOT NULL DEFAULT '',
  their_reference VARCHAR(191) NOT NULL DEFAULT '',
  notes TEXT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'SEK',
  net_ore BIGINT NOT NULL DEFAULT 0,
  vat_ore BIGINT NOT NULL DEFAULT 0,
  rounding_ore BIGINT NOT NULL DEFAULT 0,
  total_ore BIGINT NOT NULL DEFAULT 0,
  paid_ore BIGINT NOT NULL DEFAULT 0,
  ocr VARCHAR(30) NOT NULL DEFAULT '',
  credit_of_invoice_id INT UNSIGNED NULL,
  voucher_id INT UNSIGNED NULL,
  sent_at DATETIME NULL,
  sent_to VARCHAR(500) NOT NULL DEFAULT '',
  public_token CHAR(32) NULL,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  issued_by INT UNSIGNED NULL,
  issued_at DATETIME NULL,
  UNIQUE KEY uq_invoice_number (tenant_id, number),
  UNIQUE KEY uq_invoice_token (public_token),
  KEY ix_invoices_status (tenant_id, status, due_date),
  CONSTRAINT fk_invoices_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bookkeeping_invoice_rows (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  row_no SMALLINT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NULL,
  description VARCHAR(500) NOT NULL DEFAULT '',
  quantity_centi BIGINT NOT NULL DEFAULT 100,
  unit VARCHAR(20) NOT NULL DEFAULT '',
  unit_price_ore BIGINT NOT NULL DEFAULT 0,
  vat_rate TINYINT UNSIGNED NOT NULL DEFAULT 25,
  account_number INT UNSIGNED NULL,
  net_ore BIGINT NOT NULL DEFAULT 0,
  KEY ix_invoice_rows (invoice_id),
  CONSTRAINT fk_invoice_rows FOREIGN KEY (invoice_id) REFERENCES bookkeeping_invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Payments and settlements. account_number NULL = offset against a credit invoice (no voucher).
CREATE TABLE IF NOT EXISTS bookkeeping_invoice_payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  pay_date DATE NOT NULL,
  amount_ore BIGINT NOT NULL,
  account_number INT UNSIGNED NULL,
  voucher_id INT UNSIGNED NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_payments_invoice (invoice_id),
  CONSTRAINT fk_payments_invoice FOREIGN KEY (invoice_id) REFERENCES bookkeeping_invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bookkeeping_invoice_settings (
  tenant_id INT UNSIGNED NOT NULL PRIMARY KEY,
  next_number INT UNSIGNED NOT NULL DEFAULT 1,
  payment_terms SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  round_to_krona TINYINT(1) NOT NULL DEFAULT 1,
  voucher_series VARCHAR(5) NOT NULL DEFAULT 'A',
  bank_account INT UNSIGNED NOT NULL DEFAULT 1930,
  our_reference VARCHAR(191) NOT NULL DEFAULT '',
  late_interest VARCHAR(191) NOT NULL DEFAULT '',
  footer_text VARCHAR(1000) NOT NULL DEFAULT '',
  email_subject VARCHAR(255) NOT NULL DEFAULT '',
  email_body TEXT NULL,
  email_bcc_self TINYINT(1) NOT NULL DEFAULT 1,
  logo_path VARCHAR(255) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_invset_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Delivery proof: e-mails sent, read pixel loads, online views and PDF downloads by the recipient.
CREATE TABLE IF NOT EXISTS bookkeeping_invoice_events (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  event ENUM('emailed','email_opened','viewed','downloaded') NOT NULL,
  detail VARCHAR(500) NOT NULL DEFAULT '',
  ip VARCHAR(45) NOT NULL DEFAULT '',
  user_agent VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_invoice_events (invoice_id, id),
  CONSTRAINT fk_invoice_events FOREIGN KEY (invoice_id) REFERENCES bookkeeping_invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;
