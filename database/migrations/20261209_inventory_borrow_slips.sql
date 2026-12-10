-- Inventory: Borrower's Slip (2026-12-09).
-- One slip per borrowing: the borrower (linked to the resident profile when the borrower is a registered resident),
-- contact number, address, purpose, borrow and return dates, and one or more items (for example 2 tents and 20 chairs).
-- Each item on a slip is a row of inventory_borrow_records (slip_id), with the condition of the item when it was
-- released. The printed slip is signed by the borrower before the items leave and again when they come back; photos or
-- scans of both signed slips can be uploaded. Who released and who received the items back are kept on every record.
-- Existing borrow records keep working without a slip (slip_id NULL, release_condition NULL). Nothing is deleted.
-- The pages keep the earlier one-item Borrow form until this is run.

CREATE TABLE IF NOT EXISTS inventory_borrow_slips (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slip_no VARCHAR(20) NOT NULL COMMENT 'BS-2026-0001',
    ref_year SMALLINT UNSIGNED NOT NULL,
    ref_seq INT UNSIGNED NOT NULL,
    resident_id BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Registered resident who borrowed; NULL = not a registered resident',
    borrower_name VARCHAR(150) NOT NULL,
    borrower_contact VARCHAR(30) NULL DEFAULT NULL,
    borrower_address VARCHAR(255) NOT NULL,
    purpose VARCHAR(255) NOT NULL,
    date_borrowed DATE NOT NULL,
    expected_return_date DATE NOT NULL,
    remarks TEXT NULL,
    released_by BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Staff who released the items',
    received_by BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Staff who received the last items back',
    returned_at DATE NULL DEFAULT NULL COMMENT 'Date the last item came back; NULL while any item is out',
    release_file VARCHAR(100) NULL DEFAULT NULL COMMENT 'Photo or scan of the slip signed at release',
    release_file_name VARCHAR(150) NULL DEFAULT NULL,
    release_file_by BIGINT UNSIGNED NULL DEFAULT NULL,
    release_file_at DATETIME NULL DEFAULT NULL,
    return_file VARCHAR(100) NULL DEFAULT NULL COMMENT 'Photo or scan of the slip signed at return',
    return_file_name VARCHAR(150) NULL DEFAULT NULL,
    return_file_by BIGINT UNSIGNED NULL DEFAULT NULL,
    return_file_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inventory_borrow_slips_no (slip_no),
    UNIQUE KEY uq_inventory_borrow_slips_sequence (ref_year, ref_seq),
    KEY idx_inventory_borrow_slips_open (returned_at, expected_return_date),
    KEY fk_inventory_borrow_slips_resident (resident_id),
    KEY fk_inventory_borrow_slips_released_by (released_by),
    KEY fk_inventory_borrow_slips_received_by (received_by),
    KEY fk_inventory_borrow_slips_release_file_by (release_file_by),
    KEY fk_inventory_borrow_slips_return_file_by (return_file_by),
    CONSTRAINT fk_inventory_borrow_slips_resident FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE SET NULL,
    CONSTRAINT fk_inventory_borrow_slips_released_by FOREIGN KEY (released_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_inventory_borrow_slips_received_by FOREIGN KEY (received_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_inventory_borrow_slips_release_file_by FOREIGN KEY (release_file_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_inventory_borrow_slips_return_file_by FOREIGN KEY (return_file_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT ck_inventory_borrow_slips_dates CHECK (expected_return_date >= date_borrowed)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE inventory_borrow_records
    ADD COLUMN slip_id BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Borrower''s Slip this item is on; NULL = recorded before slips' AFTER borrow_code,
    ADD COLUMN release_condition ENUM('good', 'fair', 'poor') NULL DEFAULT NULL COMMENT 'Condition when released' AFTER quantity,
    ADD KEY idx_inventory_borrow_slip (slip_id),
    ADD CONSTRAINT fk_inventory_borrow_slip FOREIGN KEY (slip_id) REFERENCES inventory_borrow_slips (id) ON DELETE RESTRICT;
