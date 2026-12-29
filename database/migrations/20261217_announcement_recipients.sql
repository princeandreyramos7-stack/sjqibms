-- Announcements: "Specific Residents" audience (2026-12-17)
-- An announcement can be sent to residents picked one by one (for example the five beneficiaries of a financial
-- education assistance). It uses the audience value 'selected_users' that announcements.audience already has; this
-- table lists who the picked residents are. Only they see it in the Resident Portal and get the notification (when they
-- have an account) and the text message (to the mobile number on their resident profile). The office staff who manage
-- announcements see it too.
-- A recipient row goes away with its announcement (an archived announcement that is deleted) or with a resident who is
-- deleted (only archived residents without records can be). New table only: no existing table or record is changed.
-- Run once, after a backup. Until it is run, "Specific Residents" is simply not offered.

CREATE TABLE IF NOT EXISTS announcement_recipients (
  announcement_id BIGINT UNSIGNED NOT NULL,
  resident_id BIGINT UNSIGNED NOT NULL,
  added_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (announcement_id, resident_id),
  KEY idx_announcement_recipients_resident (resident_id),
  CONSTRAINT fk_announcement_recipients_announcement FOREIGN KEY (announcement_id) REFERENCES announcements (id) ON DELETE CASCADE,
  CONSTRAINT fk_announcement_recipients_resident FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
