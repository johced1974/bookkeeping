-- Invoices through the API (automatic invoicing) and webhooks back to the external system.
-- Additive: new columns with defaults/NULL and one new table. No existing data is changed.

ALTER TABLE bookkeeping_api_keys
  ADD COLUMN allow_invoices TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_post,
  ADD COLUMN webhook_url VARCHAR(500) NULL AFTER default_series;

ALTER TABLE bookkeeping_customers
  ADD COLUMN external_source VARCHAR(50) NULL,
  ADD COLUMN external_id VARCHAR(100) NULL,
  ADD UNIQUE KEY uq_customer_external (tenant_id, external_source, external_id);

ALTER TABLE bookkeeping_invoices
  ADD COLUMN external_source VARCHAR(50) NULL,
  ADD COLUMN external_id VARCHAR(100) NULL,
  ADD COLUMN api_key_id INT UNSIGNED NULL,
  ADD UNIQUE KEY uq_invoice_external (tenant_id, external_source, external_id);

-- Outbox: written in the same transaction as the change it reports, delivered afterwards with retries.
CREATE TABLE IF NOT EXISTS bookkeeping_webhook_events (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  invoice_id INT UNSIGNED NOT NULL,
  event VARCHAR(50) NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  delivered_at DATETIME NULL,
  last_result VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_webhook_due (next_attempt_at),
  CONSTRAINT fk_webhook_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_webhook_invoice FOREIGN KEY (invoice_id) REFERENCES bookkeeping_invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;
