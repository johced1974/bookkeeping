-- API access for external systems (e.g. booking apps) to push verifikat.

CREATE TABLE IF NOT EXISTS bookkeeping_api_keys (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  key_prefix VARCHAR(16) NOT NULL,
  key_hash CHAR(64) NOT NULL,
  allow_post TINYINT(1) NOT NULL DEFAULT 1,
  default_series VARCHAR(5) NOT NULL DEFAULT 'A',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  revoked_at DATETIME NULL,
  UNIQUE KEY uq_api_key_hash (key_hash),
  CONSTRAINT fk_api_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

ALTER TABLE bookkeeping_vouchers
  ADD COLUMN external_source VARCHAR(50) NULL AFTER source,
  ADD COLUMN external_id VARCHAR(100) NULL AFTER external_source,
  ADD COLUMN api_key_id INT UNSIGNED NULL AFTER external_id,
  ADD UNIQUE KEY uq_voucher_external (tenant_id, external_source, external_id);
