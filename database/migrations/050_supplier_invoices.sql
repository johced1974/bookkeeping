-- Leverantörsfakturor: a register of the bills the company has received, linked to the verifikat that books each one.
-- Faktureringsmetoden: booked on 2440 in series D when registered; the payment (series E) clears 2440.
-- Kontantmetoden: the verifikat stays a draft until payment, then it is booked against the bank in series E.
-- New table only; no existing table is changed.
CREATE TABLE IF NOT EXISTS bookkeeping_supplier_invoices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  voucher_id INT UNSIGNED NULL,
  supplier_name VARCHAR(191) NOT NULL DEFAULT '',
  supplier_orgnr VARCHAR(20) NOT NULL DEFAULT '',
  invoice_number VARCHAR(64) NOT NULL DEFAULT '',
  invoice_date DATE NULL,
  due_date DATE NULL,
  total_ore BIGINT NOT NULL DEFAULT 0,
  vat_ore BIGINT NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT 'SEK',
  ocr VARCHAR(64) NOT NULL DEFAULT '',
  bankgiro VARCHAR(20) NOT NULL DEFAULT '',
  plusgiro VARCHAR(20) NOT NULL DEFAULT '',
  status ENUM('unpaid','paid') NOT NULL DEFAULT 'unpaid',
  paid_date DATE NULL,
  paid_account INT UNSIGNED NULL,
  payment_voucher_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_si_voucher (voucher_id),
  KEY ix_si_status (tenant_id, status, due_date),
  KEY ix_si_date (tenant_id, invoice_date),
  CONSTRAINT fk_sinv_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_sinv_voucher FOREIGN KEY (voucher_id) REFERENCES bookkeeping_vouchers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;
