-- Barangay Officials: archive former officials (2026-12-07)
-- An official whose term has ended (or who resigned, died, was replaced) is archived instead of deleted: kept with the
-- date, the person who archived and the reason, listed under "Former officials", and can be restored. Archiving also
-- sets the status to Inactive, so Complaints (hearings), Disaster and Health stop offering the person without any change
-- there; status_before_archive is what Restore puts back. Existing records are not changed (all new columns are NULL).
-- Run once, after a backup.

ALTER TABLE barangay_personnel
  ADD COLUMN archived_at DATETIME NULL DEFAULT NULL AFTER status,
  ADD COLUMN archived_by BIGINT UNSIGNED NULL DEFAULT NULL AFTER archived_at,
  ADD COLUMN archive_reason VARCHAR(500) NULL DEFAULT NULL AFTER archived_by,
  ADD COLUMN status_before_archive ENUM('active','inactive','on_leave') NULL DEFAULT NULL AFTER archive_reason,
  ADD KEY idx_barangay_personnel_archived (archived_at),
  ADD CONSTRAINT fk_barangay_personnel_archived_by FOREIGN KEY (archived_by) REFERENCES users (id) ON DELETE SET NULL;
