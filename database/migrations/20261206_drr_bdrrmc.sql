-- ============================================================================================
-- SJQIBMS — BDRRMC members (position, thematic area, trainings, link to a resident / official), more hotline
-- categories, BDRRMC settings, and 911 as its own hotline.
-- Additive only: no column is dropped and no record is deleted. Take a backup first, and select the SJQIBMS database in
-- phpMyAdmin (no USE statement: its name differs between localhost and the hosting server).
--
--  * drr_contacts.resident_id / personnel_id: the member picked from Residents or Officials (NULL = typed name, for
--    members who are not residents). The name is still stored, so old records and the lists keep working.
--  * drr_contacts.bdrrmc_position: Chairperson, Vice Chairperson, Member, Team Leader, Secretary (default Member).
--    Existing members are set from their position text where it clearly says so (Chair / Vice / Team Leader /
--    Secretary); the old text stays in `position`, now shown as "Designation" (e.g. Kagawad, Chief Tanod).
--  * drr_contacts.thematic_area: the four RA 10121 thematic areas. NULL for existing members ("Not set" on the list);
--    the form asks for it the next time the member is saved.
--  * drr_contacts.trainings: optional text, e.g. "BLS, WASAR 2025".
--  * member_role: adds 'evacuation' (Evacuation / Camp Management) and 'early_warning' (Early Warning).
--  * hotline_category: adds 'electric_coop', 'red_cross', 'rhu'. New values are appended, so stored values keep their
--    meaning.
--  * drr_settings: one row per setting (EO / Resolution number and date that created the BDRRMC, Chairperson).
--  * 911: added as "National Emergency Hotline" (category Other) unless a current 911 hotline already exists; the
--    "Alt: 911" on hotlines is cleared so 911 is not listed twice.
-- ============================================================================================

ALTER TABLE drr_contacts
    MODIFY COLUMN member_role ENUM('rescue','relief','medical','communication','security','other','evacuation','early_warning') NULL,
    MODIFY COLUMN hotline_category ENUM('mdrrmo','bfp','pnp','hospital','other','electric_coop','red_cross','rhu') NULL,
    ADD COLUMN resident_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER name,
    ADD COLUMN personnel_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER resident_id,
    ADD COLUMN bdrrmc_position ENUM('chairperson','vice_chairperson','member','team_leader','secretary') NULL DEFAULT NULL AFTER member_role,
    ADD COLUMN thematic_area ENUM('prevention_mitigation','preparedness','response','recovery_rehabilitation') NULL DEFAULT NULL AFTER bdrrmc_position,
    ADD COLUMN trainings VARCHAR(255) NULL DEFAULT NULL AFTER notes,
    ADD KEY idx_drr_contacts_resident (resident_id),
    ADD KEY idx_drr_contacts_personnel (personnel_id),
    ADD CONSTRAINT fk_drr_contacts_resident FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_drr_contacts_personnel FOREIGN KEY (personnel_id) REFERENCES barangay_personnel (id) ON DELETE SET NULL;

UPDATE drr_contacts
   SET bdrrmc_position = CASE
           WHEN position LIKE '%vice%chair%' THEN 'vice_chairperson'
           WHEN position LIKE '%chair%' THEN 'chairperson'
           WHEN position LIKE '%team leader%' THEN 'team_leader'
           WHEN position LIKE '%secretary%' THEN 'secretary'
           ELSE 'member'
       END
 WHERE contact_type = 'member';

CREATE TABLE IF NOT EXISTS drr_settings (
    setting_key VARCHAR(60) NOT NULL PRIMARY KEY,
    setting_value VARCHAR(255) NULL DEFAULT NULL,
    updated_by BIGINT UNSIGNED NULL DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_drr_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO drr_settings (setting_key, setting_value) VALUES
    ('bdrrmc_order_no', NULL),
    ('bdrrmc_order_date', NULL),
    ('bdrrmc_chairperson', NULL);

INSERT INTO drr_contacts (contact_type, name, hotline_category, contact_number, notes)
SELECT 'hotline', 'National Emergency Hotline', 'other', '911', 'Police, fire and medical emergencies'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM drr_contacts WHERE contact_type = 'hotline' AND contact_number = '911' AND archived_at IS NULL);

UPDATE drr_contacts SET alternate_number = NULL WHERE contact_type = 'hotline' AND alternate_number = '911';
