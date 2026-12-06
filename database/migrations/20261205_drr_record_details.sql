-- ============================================================================================
-- SJQIBMS — More details on Disaster Management records (incidents, drills, …)
-- Additive only: no table or column is dropped and no existing value is overwritten. Take a backup (phpMyAdmin
-- Export) before importing, and select the SJQIBMS database first (no USE statement: its name differs between
-- localhost and the hosting server).
--
--  * hazard_type: Typhoon, Flood, Rain-induced landslide, Fire, Earthquake, Drought/El Niño or Other. Required on the
--    form for Incidents and Drills; existing records keep NULL ("Not recorded") until they are edited.
--  * warning_level: the PAGASA warning, which depends on the hazard (Typhoon → Wind Signal No. 1–5; Flood/Landslide
--    → Rainfall Advisory / Yellow / Orange / Red Rainfall Warning; others → Advisory). The old alert_level column is
--    kept untouched (the alerts module still uses its own levels); its value is copied here as the rainfall level.
--  * barangay_action: None, Monitoring, Preemptive Evacuation or Forced Evacuation (default None).
--  * started_at / ended_at: start date & time (filled from the existing record_date at 00:00) and optional end.
--    record_date and area_id stay and are kept in step by the form (the start's date and the first area), because the
--    reports, the evacuation and relief pages still read them.
--  * casualties_dead / casualties_injured / casualties_missing: optional counts for incidents (NULL = not recorded).
--  * handled_by: optional BDRRMC member (drr_contacts, type member).
--  * drr_record_areas: every affected area of a record (several Puroks or the whole barangay). Each existing record's
--    single area is copied into it.
-- ============================================================================================

ALTER TABLE drr_records
    ADD COLUMN hazard_type ENUM('typhoon','flood','landslide','fire','earthquake','drought','other') NULL DEFAULT NULL AFTER record_type,
    ADD COLUMN started_at DATETIME NULL DEFAULT NULL AFTER record_date,
    ADD COLUMN ended_at DATETIME NULL DEFAULT NULL AFTER started_at,
    ADD COLUMN warning_level ENUM('advisory','rainfall_advisory','rainfall_yellow','rainfall_orange','rainfall_red','signal_1','signal_2','signal_3','signal_4','signal_5') NULL DEFAULT NULL AFTER alert_level,
    ADD COLUMN barangay_action ENUM('none','monitoring','preemptive','forced') NOT NULL DEFAULT 'none' AFTER warning_level,
    ADD COLUMN casualties_dead INT UNSIGNED NULL DEFAULT NULL AFTER affected_persons,
    ADD COLUMN casualties_injured INT UNSIGNED NULL DEFAULT NULL AFTER casualties_dead,
    ADD COLUMN casualties_missing INT UNSIGNED NULL DEFAULT NULL AFTER casualties_injured,
    ADD COLUMN handled_by INT UNSIGNED NULL DEFAULT NULL AFTER incident_details,
    ADD KEY idx_drr_records_started (started_at),
    ADD KEY idx_drr_records_hazard (hazard_type),
    ADD CONSTRAINT fk_drr_records_handled_by FOREIGN KEY (handled_by) REFERENCES drr_contacts (id) ON DELETE SET NULL;

-- Existing records: the date becomes the start (time unknown, so 00:00), and the old warning becomes the rainfall level.
UPDATE drr_records SET started_at = CAST(record_date AS DATETIME) WHERE started_at IS NULL;
UPDATE drr_records
   SET warning_level = CASE alert_level
       WHEN 'advisory' THEN 'rainfall_advisory'
       WHEN 'yellow' THEN 'rainfall_yellow'
       WHEN 'orange' THEN 'rainfall_orange'
       WHEN 'red' THEN 'rainfall_red'
   END
 WHERE alert_level IS NOT NULL AND warning_level IS NULL;

CREATE TABLE IF NOT EXISTS drr_record_areas (
    record_id BIGINT UNSIGNED NOT NULL,
    area_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (record_id, area_id),
    KEY idx_drr_record_areas_area (area_id),
    CONSTRAINT fk_drr_record_areas_record FOREIGN KEY (record_id) REFERENCES drr_records (id) ON DELETE CASCADE,
    CONSTRAINT fk_drr_record_areas_area FOREIGN KEY (area_id) REFERENCES drr_areas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each existing record's single area becomes its first affected area.
INSERT IGNORE INTO drr_record_areas (record_id, area_id) SELECT id, area_id FROM drr_records;
