-- Saved AI assistant conversations, per company and user. messages_json holds the turns
-- ([{role, text, drafts}]) exactly as the panel shows them, including proposal cards.
CREATE TABLE IF NOT EXISTS bookkeeping_ai_conversations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL DEFAULT '',
  message_count INT UNSIGNED NOT NULL DEFAULT 0,
  messages_json MEDIUMTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ai_conv_owner (tenant_id, user_id, updated_at),
  CONSTRAINT fk_ai_conv_tenant FOREIGN KEY (tenant_id) REFERENCES bookkeeping_tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_ai_conv_user FOREIGN KEY (user_id) REFERENCES bookkeeping_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
