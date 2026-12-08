-- Disaster Management: Add/Edit DRR Record form update (2026-12-07)
-- * Status depends on the type: Incident = Monitoring / Ongoing / Recovery / Closed;
--   Drill, Preparedness, Mitigation = Planned / Ongoing / Completed / Cancelled.
-- * "Whole barangay" + "Most affected puroks (need evacuation or rescue)": drr_record_priority_areas.
-- * Venue (a building from Manage Areas) for Preparedness and Mitigation: drr_records.venue_area_id.
-- Nothing is deleted. Existing records keep working: their statuses are moved to the matching new status, and
-- Preparedness / Mitigation records whose area is a building get that building as their Venue.
-- Run once, after a backup. Safe to read: every statement is ALTER / CREATE / UPDATE.

-- 1) New statuses (the old values are kept in the list so no row becomes invalid)
ALTER TABLE drr_records
  MODIFY status ENUM('planned','ongoing','monitoring','recovery','completed','cancelled','closed') NOT NULL DEFAULT 'planned';

-- 2) Existing records → the status list of their type
UPDATE drr_records SET status = 'closed'     WHERE record_type = 'incident' AND status IN ('completed', 'cancelled');
UPDATE drr_records SET status = 'monitoring' WHERE record_type = 'incident' AND status = 'planned';
UPDATE drr_records SET status = 'ongoing'    WHERE record_type <> 'incident' AND status IN ('monitoring', 'recovery');
UPDATE drr_records SET status = 'completed'  WHERE record_type <> 'incident' AND status = 'closed';

-- 3) Venue (building) for Preparedness and Mitigation
ALTER TABLE drr_records
  ADD COLUMN venue_area_id INT UNSIGNED NULL DEFAULT NULL AFTER area_id,
  ADD KEY idx_drr_records_venue (venue_area_id),
  ADD CONSTRAINT fk_drr_records_venue FOREIGN KEY (venue_area_id) REFERENCES drr_areas (id);

UPDATE drr_records d
  SET d.venue_area_id = (SELECT MIN(ra.area_id) FROM drr_record_areas ra INNER JOIN drr_areas a ON a.id = ra.area_id
                         WHERE ra.record_id = d.id AND a.area_type = 'place')
  WHERE d.record_type IN ('preparedness', 'mitigation') AND d.venue_area_id IS NULL;

-- 4) Most affected puroks (used when the affected area is the Whole barangay)
CREATE TABLE IF NOT EXISTS drr_record_priority_areas (
  record_id BIGINT UNSIGNED NOT NULL,
  area_id   INT UNSIGNED NOT NULL,
  PRIMARY KEY (record_id, area_id),
  KEY idx_drr_priority_areas_area (area_id),
  CONSTRAINT fk_drr_priority_areas_record FOREIGN KEY (record_id) REFERENCES drr_records (id) ON DELETE CASCADE,
  CONSTRAINT fk_drr_priority_areas_area   FOREIGN KEY (area_id)   REFERENCES drr_areas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
