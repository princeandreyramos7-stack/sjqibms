-- System settings that the System Administrator can change inside SJQIBMS (2026-12-17).
-- First use: the Officials Portal access code (the 6-digit code on admin_gate.php). Only a bcrypt hash of the code is
-- stored (setting_key 'admin_gate_code_hash'), never the code itself.
-- The table starts EMPTY: until the System Administrator saves a new code, the code in config/config.php
-- (ADMIN_GATE_CODE_HASH) keeps working, so nothing changes when this runs.
-- Forgotten code: delete the 'admin_gate_code_hash' row and the code in config/config.php works again.
CREATE TABLE IF NOT EXISTS system_settings (
  setting_key VARCHAR(100) NOT NULL,
  setting_value VARCHAR(255) NOT NULL,
  updated_by BIGINT UNSIGNED NULL DEFAULT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key),
  KEY idx_system_settings_updated_by (updated_by),
  CONSTRAINT fk_system_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
