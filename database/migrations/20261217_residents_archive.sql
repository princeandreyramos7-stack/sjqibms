-- Residents: Archive, Restore and Delete (2026-12-17)
-- A resident who is no longer Active (Inactive, Moved, Deceased) or a Pending profile that will not be approved can be
-- archived: hidden from the Residents list (shown under Status: Archived), with the date, who archived it and the
-- reason. The Secretary and the System Administrator can archive and restore.
-- Only the System Administrator can delete an archived resident permanently, and only when the resident has no records
-- in any module (documents, relief, evacuation, finance, blotter, BDRRMC, borrowed items, login account, household head,
-- or other records). A resident with records stays archived. The name is kept in the Audit Logs.
-- Existing residents are not changed (all new columns are NULL = not archived). Run once, after a backup.
-- The pages work before this is run (the Archive buttons are simply not shown).

ALTER TABLE residents
  ADD COLUMN archived_at DATETIME NULL DEFAULT NULL AFTER status,
  ADD COLUMN archived_by BIGINT UNSIGNED NULL DEFAULT NULL AFTER archived_at,
  ADD COLUMN archive_reason VARCHAR(500) NULL DEFAULT NULL AFTER archived_by,
  ADD KEY idx_residents_archived (archived_at),
  ADD CONSTRAINT fk_residents_archived_by FOREIGN KEY (archived_by) REFERENCES users (id) ON DELETE SET NULL;
