-- ============================================================================================
-- SJQIBMS — Evacuees: who exactly is in the center, and non-resident evacuees
-- Requires 20261001_disaster_response (drr_evacuations). Additive only: no table or column is dropped and no existing
-- value is changed. Take a backup first, and select the SJQIBMS database in phpMyAdmin (no USE statement: its name
-- differs between localhost and the hosting server).
--
--  * drr_evacuee_members: the household members ticked at check-in (one row per resident). departed_at is set when a
--    member leaves before the rest of the family (check out selected members). drr_evacuations.family_members stays
--    the number of persons checked in, so older check-ins (without member rows) keep working; persons still in the
--    center = family_members minus the members who already left.
--  * drr_evacuee_guests: evacuees who are not residents of the barangay: name, sex, age, home barangay/town, contact
--    and companions. They count in the center occupancy (1 + companions) and in the evacuee reports.
--  * Existing check-ins of a resident without a household get that resident as their member row (exact). Family
--    check-ins made before this update keep their count only (who came was not recorded).
-- ============================================================================================

CREATE TABLE IF NOT EXISTS drr_evacuee_members (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    evacuation_id BIGINT UNSIGNED NOT NULL,
    resident_id BIGINT UNSIGNED NOT NULL,
    departed_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_drr_evacuee_members (evacuation_id, resident_id),
    KEY idx_drr_evacuee_members_resident (resident_id, departed_at),
    CONSTRAINT fk_drr_evacuee_members_evacuation FOREIGN KEY (evacuation_id) REFERENCES drr_evacuations (id),
    CONSTRAINT fk_drr_evacuee_members_resident FOREIGN KEY (resident_id) REFERENCES residents (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS drr_evacuee_guests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    incident_id BIGINT UNSIGNED NOT NULL,
    center_id INT UNSIGNED NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    sex ENUM('male','female') NULL DEFAULT NULL,
    age TINYINT UNSIGNED NULL DEFAULT NULL,
    home_address VARCHAR(150) NOT NULL,
    contact_number VARCHAR(20) NULL DEFAULT NULL,
    companions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    arrived_at DATETIME NOT NULL,
    departed_at DATETIME NULL DEFAULT NULL,
    remarks VARCHAR(500) NULL DEFAULT NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    archived_at DATETIME NULL DEFAULT NULL,
    archived_by BIGINT UNSIGNED NULL,
    KEY idx_drr_evacuee_guests_center (center_id, departed_at, archived_at),
    KEY idx_drr_evacuee_guests_incident (incident_id),
    CONSTRAINT fk_drr_evacuee_guests_incident FOREIGN KEY (incident_id) REFERENCES drr_records (id),
    CONSTRAINT fk_drr_evacuee_guests_center FOREIGN KEY (center_id) REFERENCES drr_evacuation_centers (id),
    CONSTRAINT fk_drr_evacuee_guests_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_drr_evacuee_guests_updated_by FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_drr_evacuee_guests_archived_by FOREIGN KEY (archived_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A resident checked in alone: that resident is the member (departed with the check-in, if it already ended).
INSERT IGNORE INTO drr_evacuee_members (evacuation_id, resident_id, departed_at)
SELECT id, resident_id, departed_at FROM drr_evacuations WHERE resident_id IS NOT NULL AND family_members = 1;
