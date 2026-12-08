-- ============================================================================================
-- SJQIBMS — History of document fee changes
-- Requires 20261204_document_types_fees.sql first. Additive only. Take a backup first, and select the SJQIBMS
-- database in phpMyAdmin (no USE statement: its name differs between localhost and the hosting server).
--
--  * document_fee_changes: every change of a document's fee per copy, with the reason (required), who changed it and
--    when. Shown as "Fee history" on Document Templates, as a "Fee updated" note next to the fee on the request forms
--    for 30 days, and sent as a bell notification to every active account when the fee changes.
-- ============================================================================================

CREATE TABLE IF NOT EXISTS document_fee_changes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    document_type_id BIGINT UNSIGNED NOT NULL,
    old_fee DECIMAL(10,2) NOT NULL,
    new_fee DECIMAL(10,2) NOT NULL,
    reason VARCHAR(255) NOT NULL,
    changed_by BIGINT UNSIGNED NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_document_fee_changes_type (document_type_id, changed_at),
    CONSTRAINT fk_document_fee_changes_type FOREIGN KEY (document_type_id) REFERENCES document_types(id),
    CONSTRAINT fk_document_fee_changes_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
