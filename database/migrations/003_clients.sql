-- Clients (kunder): a client is a customer of the platform owner and owns one or more companies.

CREATE TABLE IF NOT EXISTS bookkeeping_clients (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(191) NOT NULL,
  contact_email VARCHAR(191) NOT NULL DEFAULT '',
  notes TEXT NULL,
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Users at client level. role admin = may create companies and sees all of the client's companies.
CREATE TABLE IF NOT EXISTS bookkeeping_client_users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  invited_email VARCHAR(191) NOT NULL DEFAULT '',
  role ENUM('admin','member') NOT NULL DEFAULT 'admin',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_client_user (client_id, user_id),
  KEY ix_client_email (invited_email),
  CONSTRAINT fk_cu_client FOREIGN KEY (client_id) REFERENCES bookkeeping_clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_cu_user FOREIGN KEY (user_id) REFERENCES bookkeeping_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

ALTER TABLE bookkeeping_tenants
  ADD COLUMN client_id INT UNSIGNED NULL AFTER id,
  ADD KEY ix_tenant_client (client_id),
  ADD CONSTRAINT fk_tenant_client FOREIGN KEY (client_id) REFERENCES bookkeeping_clients(id);
