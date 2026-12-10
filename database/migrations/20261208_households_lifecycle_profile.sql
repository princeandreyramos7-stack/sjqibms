-- Households: lifecycle (2026-12-08)
-- * Close Household (archive): a household nobody lives in anymore is closed, never deleted. It keeps its number,
--   members' history and every Relief, Disaster and document record, and is no longer offered for new records.
-- * resident_households.left_reason: why a membership ended ("Moved to P1-0002", "Household closed", ...), shown in
--   the membership history.
-- Every column is new and NULL by default: existing households and memberships keep working unchanged.
-- Run once, after a backup.

ALTER TABLE households
  ADD COLUMN closed_at            DATETIME     NULL DEFAULT NULL,
  ADD COLUMN closed_by            BIGINT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN closed_reason        VARCHAR(500) NULL DEFAULT NULL,
  ADD KEY idx_households_closed (closed_at),
  ADD CONSTRAINT fk_households_closed_by FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE resident_households
  ADD COLUMN left_reason VARCHAR(150) NULL DEFAULT NULL AFTER left_at;
