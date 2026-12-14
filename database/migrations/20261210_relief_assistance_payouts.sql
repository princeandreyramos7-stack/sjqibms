-- Relief & Assistance: payouts, Senior Citizen group, who released it, and proof files (2026-12-10).
--   * Senior Citizen (60 years and above, from the birth date) becomes a priority group next to PWD and Solo Parent.
--   * The sectors added in Residents (4P's and others, table resident_sectors) can also receive a payout:
--     recipient_group = 'sector' with sector_id (the members come from resident_sector_members).
--   * recipient_mode: 'everyone' = everyone in the group received a record; 'selected' = only the names ticked on the
--     form (for example educational assistance for the approved students only).
--   * A payout (PAY-2026-0001) groups the Scheduled records made at once for All residents, All households, PWD,
--     Solo Parent or Senior Citizens. It shows how many claimed it and can be closed: the records not claimed are
--     voided with the reason (kept on record, never deleted).
--   * given_by / given_at: the staff member who released the assistance (recorded as Given or marked as Given).
--   * Proof files (signed distribution sheet, signed acknowledgment, photos) for a payout or for one record. A removed
--     file is archived, never deleted.
-- Existing records keep working: payout_id stays NULL and the earlier Given records get given_by from the audit log
-- (who marked it as Given) or from the user who recorded it. The pages keep the earlier behaviour until this is run.

ALTER TABLE assistance_distributions
    MODIFY COLUMN priority_groups SET('pwd', 'solo_parent', 'senior') NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS assistance_payouts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payout_no VARCHAR(20) NOT NULL COMMENT 'PAY-2026-0001',
    ref_year SMALLINT UNSIGNED NOT NULL,
    ref_seq INT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL COMMENT 'Purpose of the payout (the same text as on its records)',
    recipient_group ENUM('all', 'households', 'pwd', 'solo_parent', 'senior', 'sector') NOT NULL,
    sector_id INT UNSIGNED NULL DEFAULT NULL COMMENT 'resident_sectors.id when recipient_group = sector (4P''s and other added sectors)',
    recipient_mode ENUM('everyone', 'selected') NOT NULL DEFAULT 'everyone' COMMENT 'everyone in the group, or only the names selected',
    purok VARCHAR(50) NULL DEFAULT NULL COMMENT 'NULL = all Puroks',
    incident_id BIGINT UNSIGNED NULL DEFAULT NULL,
    assistance_type VARCHAR(30) NOT NULL,
    assistance_form ENUM('cash', 'in_kind') NOT NULL,
    cash_amount DECIMAL(12,2) NULL DEFAULT NULL COMMENT 'Cash for each recipient',
    source VARCHAR(40) NOT NULL,
    scheduled_on DATE NOT NULL,
    status ENUM('open', 'closed') NOT NULL DEFAULT 'open',
    closed_at DATETIME NULL DEFAULT NULL,
    closed_by BIGINT UNSIGNED NULL DEFAULT NULL,
    close_reason VARCHAR(255) NULL DEFAULT NULL,
    created_by BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assistance_payouts_no (payout_no),
    UNIQUE KEY uq_assistance_payouts_sequence (ref_year, ref_seq),
    KEY idx_assistance_payouts_status (status, scheduled_on),
    KEY idx_assistance_payouts_sector (sector_id),
    KEY fk_assistance_payouts_incident (incident_id),
    KEY fk_assistance_payouts_closed_by (closed_by),
    KEY fk_assistance_payouts_created_by (created_by),
    CONSTRAINT fk_assistance_payouts_incident FOREIGN KEY (incident_id) REFERENCES drr_records (id),
    CONSTRAINT fk_assistance_payouts_closed_by FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_assistance_payouts_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE assistance_distributions
    ADD COLUMN payout_id BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Payout this record belongs to; NULL = recorded on its own' AFTER incident_id,
    ADD COLUMN given_by BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Staff who released it (Given)' AFTER receiver_relationship,
    ADD COLUMN given_at DATETIME NULL DEFAULT NULL COMMENT 'When it was recorded as Given' AFTER given_by,
    ADD KEY idx_assistance_payout (payout_id, status),
    ADD KEY fk_assistance_given_by (given_by),
    ADD CONSTRAINT fk_assistance_payout FOREIGN KEY (payout_id) REFERENCES assistance_payouts (id),
    ADD CONSTRAINT fk_assistance_given_by FOREIGN KEY (given_by) REFERENCES users (id) ON DELETE SET NULL;

-- Earlier Given records: who marked it as Given (audit log), otherwise the user who recorded it.
UPDATE assistance_distributions a
SET a.given_by = COALESCE((SELECT l.user_id FROM audit_logs l WHERE l.entity_type = 'assistance' AND l.entity_id = a.id AND l.action = 'assistance_marked_given' ORDER BY l.id DESC LIMIT 1), a.created_by),
    a.given_at = COALESCE((SELECT l.created_at FROM audit_logs l WHERE l.entity_type = 'assistance' AND l.entity_id = a.id AND l.action = 'assistance_marked_given' ORDER BY l.id DESC LIMIT 1), a.created_at)
WHERE a.status = 'given' AND a.given_by IS NULL;

CREATE TABLE IF NOT EXISTS assistance_attachments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payout_id BIGINT UNSIGNED NULL DEFAULT NULL,
    distribution_id BIGINT UNSIGNED NULL DEFAULT NULL,
    kind ENUM('signed_list', 'acknowledgment', 'photo', 'other') NOT NULL DEFAULT 'other',
    description VARCHAR(150) NULL DEFAULT NULL,
    file VARCHAR(100) NOT NULL COMMENT 'Random stored name in storage/assistance',
    file_name VARCHAR(150) NOT NULL COMMENT 'Original file name',
    file_size INT UNSIGNED NOT NULL DEFAULT 0,
    uploaded_by BIGINT UNSIGNED NULL DEFAULT NULL,
    uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    archived_at DATETIME NULL DEFAULT NULL,
    archived_by BIGINT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_assistance_attachments_payout (payout_id, archived_at),
    KEY idx_assistance_attachments_record (distribution_id, archived_at),
    KEY fk_assistance_attachments_uploaded_by (uploaded_by),
    KEY fk_assistance_attachments_archived_by (archived_by),
    CONSTRAINT fk_assistance_attachments_payout FOREIGN KEY (payout_id) REFERENCES assistance_payouts (id),
    CONSTRAINT fk_assistance_attachments_record FOREIGN KEY (distribution_id) REFERENCES assistance_distributions (id),
    CONSTRAINT fk_assistance_attachments_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_assistance_attachments_archived_by FOREIGN KEY (archived_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT ck_assistance_attachments_parent CHECK ((payout_id IS NULL) <> (distribution_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
