-- ============================================================================================
-- SJQIBMS — Evacuation centers: Standby status and more facilities
-- Additive only: no column is dropped and the existing status values stay valid. Take a backup first, and select the
-- SJQIBMS database in phpMyAdmin (no USE statement: its name differs between localhost and the hosting server).
--
--  * status: adds 'standby' (ready but not open). The choices on the form become Standby, Open and Closed; Full is now
--    shown automatically when the persons checked in (not departed) reach the capacity. 'full' stays valid for centers
--    the check-in already marked Full. New value appended at the end, so stored values are not renumbered.
--  * has_pwd_access, has_first_aid, has_women_area, has_generator: new facility checkboxes (default 0 = not available).
--  * An Open center becomes Standby when no incident is active (Incident, not archived, Planned / Ongoing / Monitoring:
--    the same rule as the "Active Incidents" card) and nobody is checked in there.
-- ============================================================================================

ALTER TABLE drr_evacuation_centers
    MODIFY COLUMN status ENUM('open','closed','full','standby') NOT NULL DEFAULT 'closed',
    ADD COLUMN has_pwd_access TINYINT(1) NOT NULL DEFAULT 0 AFTER has_kitchen,
    ADD COLUMN has_first_aid TINYINT(1) NOT NULL DEFAULT 0 AFTER has_pwd_access,
    ADD COLUMN has_women_area TINYINT(1) NOT NULL DEFAULT 0 AFTER has_first_aid,
    ADD COLUMN has_generator TINYINT(1) NOT NULL DEFAULT 0 AFTER has_women_area;

UPDATE drr_evacuation_centers c
   SET c.status = 'standby'
 WHERE c.status = 'open'
   AND c.archived_at IS NULL
   AND NOT EXISTS (SELECT 1 FROM drr_records d WHERE d.record_type = 'incident' AND d.archived_at IS NULL AND d.status IN ('planned', 'ongoing', 'monitoring'))
   AND NOT EXISTS (SELECT 1 FROM drr_evacuations e WHERE e.center_id = c.id AND e.departed_at IS NULL AND e.archived_at IS NULL);
