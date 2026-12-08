-- ============================================================================================
-- SJQIBMS — Date the resident needs the requested documents
-- Requires 20261204_document_types_fees.sql first. Additive only. Take a backup first, and select the SJQIBMS
-- database in phpMyAdmin (no USE statement: its name differs between localhost and the hosting server).
--
--  * document_requests.needed_by: optional date the resident needs the document. Open requests (Pending / Approved)
--    are listed for staff with the nearest date first and a "Bukas na" / "Kailangan sa Lunes" label. No fee is
--    attached to it. Existing requests keep NULL (no date given).
-- ============================================================================================

ALTER TABLE document_requests
    ADD COLUMN needed_by DATE NULL AFTER purpose,
    ADD KEY idx_document_requests_needed (status, needed_by);
