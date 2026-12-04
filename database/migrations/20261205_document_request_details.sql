-- ============================================================================================
-- SJQIBMS — Details filled in for each requested document
-- Requires 20261204_document_types_fees.sql first. Additive only: no table or column is dropped and no existing value
-- is changed. Take a backup (phpMyAdmin Export) before importing, and select the SJQIBMS database first (no USE
-- statement: its name differs between localhost and the hosting server).
--
--  * document_requests.details: what the resident filled in for that document (JSON), for example the name and
--    address of the business on a Business Clearance, or the civil status / years of residency when the resident's
--    profile does not have them yet. Printed on the document. Existing requests keep NULL (no details).
--  * document_types.request_fields: extra fields the System Administrator asks for on a document, one label per
--    line (a label ending in "(optional)" may be left blank).
-- ============================================================================================

ALTER TABLE document_requests
    ADD COLUMN details TEXT NULL AFTER purpose;

ALTER TABLE document_types
    ADD COLUMN request_fields TEXT NULL AFTER requirements;
