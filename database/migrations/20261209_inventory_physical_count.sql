-- Inventory: Physical Count (2026-12-09).
-- The Barangay Treasurer, as Supplies and Property Officer (COA Manual on Financial Management of Barangays), counts
-- barangay property and supplies. A count lists the items in its scope with the quantity on hand in the system when the
-- count started; the counted quantity, the condition found and remarks are entered per item. Completing the count sets
-- each item's quantity on hand to what was counted (recorded as an "adjusted" movement with the count's reference) and
-- updates the condition found. Medical items (medicines and medical supplies) are never part of a count.
-- Counts are never deleted: an unfinished count is cancelled with a reason. Only one count can be in progress at a time.
-- New tables only; no existing table or record is changed. The pages show a notice until this is run.

CREATE TABLE IF NOT EXISTS inventory_counts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference_no VARCHAR(20) NOT NULL COMMENT 'PC-2026-001',
    ref_year SMALLINT UNSIGNED NOT NULL,
    ref_seq INT UNSIGNED NOT NULL,
    count_date DATE NOT NULL COMMENT 'Date of the physical count',
    item_type ENUM('equipment', 'supply') NULL DEFAULT NULL COMMENT 'Scope: NULL = all types',
    category_id BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Scope: NULL = all categories (Medical is never included)',
    location_id BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Scope: NULL = all locations',
    status ENUM('in_progress', 'completed', 'cancelled') NOT NULL DEFAULT 'in_progress',
    remarks VARCHAR(500) NULL DEFAULT NULL,
    created_by BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by BIGINT UNSIGNED NULL DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    completed_by BIGINT UNSIGNED NULL DEFAULT NULL,
    completed_at DATETIME NULL DEFAULT NULL,
    cancelled_by BIGINT UNSIGNED NULL DEFAULT NULL,
    cancelled_at DATETIME NULL DEFAULT NULL,
    cancel_reason VARCHAR(255) NULL DEFAULT NULL,
    open_flag TINYINT(1) GENERATED ALWAYS AS (IF(status = 'in_progress', 1, NULL)) STORED COMMENT 'Only one count in progress',
    PRIMARY KEY (id),
    UNIQUE KEY uq_inventory_counts_reference (reference_no),
    UNIQUE KEY uq_inventory_counts_sequence (ref_year, ref_seq),
    UNIQUE KEY uq_inventory_counts_open (open_flag),
    KEY idx_inventory_counts_date (count_date),
    KEY fk_inventory_counts_category (category_id),
    KEY fk_inventory_counts_location (location_id),
    KEY fk_inventory_counts_created_by (created_by),
    KEY fk_inventory_counts_updated_by (updated_by),
    KEY fk_inventory_counts_completed_by (completed_by),
    KEY fk_inventory_counts_cancelled_by (cancelled_by),
    CONSTRAINT fk_inventory_counts_category FOREIGN KEY (category_id) REFERENCES inventory_categories (id) ON DELETE RESTRICT,
    CONSTRAINT fk_inventory_counts_location FOREIGN KEY (location_id) REFERENCES inventory_locations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_inventory_counts_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_inventory_counts_updated_by FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_inventory_counts_completed_by FOREIGN KEY (completed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_inventory_counts_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_count_lines (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    count_id BIGINT UNSIGNED NOT NULL,
    item_id BIGINT UNSIGNED NOT NULL,
    system_quantity INT UNSIGNED NOT NULL COMMENT 'Quantity on hand in the system when the count started (or was refreshed)',
    borrowed_out INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Pieces lent out at that time (not on the shelf)',
    system_condition ENUM('good', 'fair', 'poor', 'unserviceable') NOT NULL DEFAULT 'good',
    counted_quantity INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL = not counted yet',
    counted_condition ENUM('good', 'fair', 'poor', 'unserviceable') NULL DEFAULT NULL COMMENT 'Condition found; NULL = same as the system',
    remarks VARCHAR(255) NULL DEFAULT NULL,
    adjusted TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = the item was updated when the count was completed',
    PRIMARY KEY (id),
    UNIQUE KEY uq_inventory_count_lines_item (count_id, item_id),
    KEY fk_inventory_count_lines_item (item_id),
    CONSTRAINT fk_inventory_count_lines_count FOREIGN KEY (count_id) REFERENCES inventory_counts (id) ON DELETE RESTRICT,
    CONSTRAINT fk_inventory_count_lines_item FOREIGN KEY (item_id) REFERENCES inventory_items (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
