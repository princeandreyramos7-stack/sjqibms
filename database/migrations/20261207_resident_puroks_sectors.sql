-- Residents: Puroks and Sectors kept in the database instead of fixed in the code (2026-12-07)
-- * puroks: the list behind every Purok field and filter in the system (Residents, Households, Health, Disaster,
--   Documents, Relief & Assistance, Announcements, Registration). `code` is the value already stored in
--   residents.purok, households.purok, etc. ('1' = Purok 1), so no existing record changes. Purok 1-4 are added here.
-- * resident_sectors: PWD and Solo Parent (built-in, fixed: other modules read residents.is_pwd / is_solo_parent) plus
--   any sector the office adds (for example 4Ps, OFW, Indigenous People).
-- * resident_sector_members: which residents belong to an added sector.
-- Nothing is deleted. A Purok or Sector in use is archived (hidden from new entries, kept on records, can be restored);
-- only one that was never used can be deleted. Run once, after a backup.

CREATE TABLE IF NOT EXISTS puroks (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code        VARCHAR(10) NOT NULL,
  name        VARCHAR(80) NOT NULL,
  sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 100,
  created_by  BIGINT UNSIGNED DEFAULT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME DEFAULT NULL,
  archived_by BIGINT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_puroks_code (code),
  UNIQUE KEY uq_puroks_name (name),
  KEY idx_puroks_archived (archived_at),
  CONSTRAINT fk_puroks_created_by  FOREIGN KEY (created_by)  REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_puroks_archived_by FOREIGN KEY (archived_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO puroks (code, name, sort_order) VALUES
  ('1', 'Purok 1', 1), ('2', 'Purok 2', 2), ('3', 'Purok 3', 3), ('4', 'Purok 4', 4);

CREATE TABLE IF NOT EXISTS resident_sectors (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code        VARCHAR(40) DEFAULT NULL,
  name        VARCHAR(80) NOT NULL,
  is_builtin  TINYINT(1) NOT NULL DEFAULT 0,
  sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 100,
  created_by  BIGINT UNSIGNED DEFAULT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME DEFAULT NULL,
  archived_by BIGINT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_resident_sectors_code (code),
  UNIQUE KEY uq_resident_sectors_name (name),
  KEY idx_resident_sectors_archived (archived_at),
  CONSTRAINT fk_resident_sectors_created_by  FOREIGN KEY (created_by)  REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_resident_sectors_archived_by FOREIGN KEY (archived_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO resident_sectors (code, name, is_builtin, sort_order) VALUES
  ('pwd', 'PWD', 1, 1), ('solo_parent', 'Solo Parent', 1, 2);

CREATE TABLE IF NOT EXISTS resident_sector_members (
  resident_id BIGINT UNSIGNED NOT NULL,
  sector_id   INT UNSIGNED NOT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (resident_id, sector_id),
  KEY idx_resident_sector_members_sector (sector_id),
  CONSTRAINT fk_resident_sector_members_resident FOREIGN KEY (resident_id) REFERENCES residents (id),
  CONSTRAINT fk_resident_sector_members_sector   FOREIGN KEY (sector_id)   REFERENCES resident_sectors (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
