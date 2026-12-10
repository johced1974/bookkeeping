-- Manual links between bank payments and invoices (supplier D / customer B), and the OBS-konto for unmatched payments.
-- New table only, plus account 2999 for companies that lack it. No existing data is changed.
CREATE TABLE IF NOT EXISTS bookkeeping_payment_links (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  payment_voucher_id INT UNSIGNED NOT NULL,
  supplier_invoice_id INT UNSIGNED NULL,
  invoice_id INT UNSIGNED NULL,
  invoice_payment_id INT UNSIGNED NULL,
  clearing_voucher_id INT UNSIGNED NULL,
  amount_ore BIGINT NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pl_payment (tenant_id, payment_voucher_id),
  KEY ix_pl_clearing (clearing_voucher_id),
  KEY ix_pl_sinv (supplier_invoice_id),
  KEY ix_pl_inv (invoice_id),
  CONSTRAINT fk_pl_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

INSERT IGNORE INTO bookkeeping_accounts (tenant_id, number, name_sv, name_en)
  SELECT id, 2999, 'OBS-konto (omatchade betalningar)', 'Suspense account (unmatched payments)' FROM bookkeeping_tenants;
