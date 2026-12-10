-- Financial Management: Tax Identification Number (TIN) of the payee of a disbursement voucher (optional).
-- Stored with dashes, 9 to 12 digits: 123-456-789 or 123-456-789-000. Existing records get NULL ("Not recorded").
-- Run once, after a backup. The system works before this is run (the TIN field is simply not shown).

ALTER TABLE finance_transactions
  ADD COLUMN payee_tin VARCHAR(15) NULL DEFAULT NULL AFTER payor_or_payee;
