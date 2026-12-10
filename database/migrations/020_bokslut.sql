-- Bokslut (year-end closing). Numbered 020 so it never clashes with migrations added on other branches.

-- One closing per fiscal year: the inputs for the tax calculation and the annual report (årsredovisning).
CREATE TABLE IF NOT EXISTS bookkeeping_closings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  fiscal_year_id INT UNSIGNED NOT NULL,
  data_json MEDIUMTEXT NOT NULL,
  status ENUM('draft','ready','filed') NOT NULL DEFAULT 'draft',
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_closing_year (tenant_id, fiscal_year_id),
  CONSTRAINT fk_closing_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_closing_fy FOREIGN KEY (fiscal_year_id) REFERENCES bookkeeping_fiscal_years(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Earlier years' bokslut uploaded as help: annual report PDFs (read by AI) and INK2 SRU files (parsed).
CREATE TABLE IF NOT EXISTS bookkeeping_closing_documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  period_start DATE NULL,
  period_end DATE NULL,
  kind ENUM('annual_report','sru','other') NOT NULL DEFAULT 'other',
  original_name VARCHAR(255) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  storage_path VARCHAR(255) NOT NULL,
  extracted_json MEDIUMTEXT NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_cdoc_tenant (tenant_id, period_end),
  CONSTRAINT fk_cdoc_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;
