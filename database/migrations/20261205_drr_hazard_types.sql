-- ============================================================================================
-- SJQIBMS — Hazard types on the Risk Profile match the incident records
-- Additive only: the existing values (including storm_surge) stay, so every hazard already recorded keeps its type and
-- still displays. Take a backup first, and select the SJQIBMS database in phpMyAdmin (no USE statement: its name differs
-- between localhost and the hosting server).
--
--  * drr_hazard_areas.hazard_type: adds typhoon (Typhoon/Strong wind), earthquake and drought (Drought/El Niño). New values
--    are appended at the end of the list, so stored values are not renumbered. "Storm surge" is no longer offered on the
--    form (the barangay is inland), but it stays valid for older records.
-- ============================================================================================

ALTER TABLE drr_hazard_areas
    MODIFY COLUMN hazard_type ENUM('flood','landslide','storm_surge','fire','other','typhoon','earthquake','drought') NOT NULL;
