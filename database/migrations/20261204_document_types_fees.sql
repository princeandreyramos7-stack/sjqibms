-- ============================================================================================
-- SJQIBMS — Document types, fees, copies and multi-document requests
-- Target: MariaDB 10.4+ (database `sjqibms`). Additive only: no table or column is dropped and no existing value
-- is changed. Take a backup (phpMyAdmin Export) before importing.
--
--  * document_types: the list of requestable documents with a fee per copy. The System Administrator adds new
--    documents and sets the fees (document_types.php or "Add New Document" on the New Document Request form).
--    Same definition as step 1 of review/20260925_documents_management.sql, which now uses IF NOT EXISTS.
--  * document_requests: copies, the fee per copy and the amount due (both set when the request is approved),
--    batch_code (documents requested together in one submission) and the Financial Management record created
--    automatically when the document is released and paid.
-- ============================================================================================

-- No USE statement: select the SJQIBMS database in phpMyAdmin first (its name differs between localhost and the
-- hosting server).

CREATE TABLE IF NOT EXISTS document_types (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    name_normalized VARCHAR(100) NOT NULL,            -- lower-cased, single-spaced; prevents duplicate names
    description TEXT NULL,
    requirements TEXT NULL,                           -- one requirement per line
    fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,   -- fee per copy; 0.00 = free
    is_active TINYINT(1) NOT NULL DEFAULT 1,          -- inactive types accept no new requests; history is kept
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_document_types_name (name_normalized),
    KEY idx_document_types_active (is_active),
    CONSTRAINT fk_document_types_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_document_types_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The documents offered until now (fees start at 0.00 = free; the System Administrator sets them).
INSERT IGNORE INTO document_types (name, name_normalized, description) VALUES
    ('Barangay Clearance', 'barangay clearance', 'General clearance for employment, travel, banking, and other requirements.'),
    ('Certificate of Residency', 'certificate of residency', 'Certifies that you are a resident of Barangay San Jose.'),
    ('Certificate of Indigency', 'certificate of indigency', 'For medical, burial, educational, or financial assistance applications.'),
    ('Certificate of Good Moral Character', 'certificate of good moral character', 'For school, scholarship, or employment requirements.'),
    ('Business Clearance', 'business clearance', 'Required for new or renewing small businesses operating in the barangay.');

-- Type names already used by existing requests but not listed above (kept, without fee or description).
INSERT IGNORE INTO document_types (name, name_normalized, is_active)
SELECT DISTINCT document_type, LOWER(TRIM(document_type)), 0 FROM document_requests;

ALTER TABLE document_requests
    ADD COLUMN batch_code VARCHAR(40) NULL AFTER reference_code,
    ADD COLUMN copies SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER purpose,
    ADD COLUMN unit_fee DECIMAL(10,2) NULL AFTER copies,          -- fee per copy, copied from document_types at approval
    ADD COLUMN amount_due DECIMAL(12,2) NULL AFTER unit_fee,      -- unit_fee × copies, set at approval
    ADD COLUMN finance_transaction_id BIGINT UNSIGNED NULL AFTER released_at,
    ADD KEY idx_document_requests_batch (batch_code),
    ADD CONSTRAINT fk_document_requests_finance FOREIGN KEY (finance_transaction_id) REFERENCES finance_transactions(id) ON DELETE SET NULL;
