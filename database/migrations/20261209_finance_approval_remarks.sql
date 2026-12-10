-- Financial Management: optional remarks of the System Administrator (Punong Barangay) when approving a disbursement.
-- Shown to the Treasurer on the DV details, in the approval notification and on the printed DV.
-- Existing records get NULL (no remarks). Run once, after a backup. Before this is run, remarks are still kept in the
-- DV history (audit log) and the notification, but not shown on the DV details or printout.

ALTER TABLE finance_transactions
  ADD COLUMN approval_remarks VARCHAR(500) NULL DEFAULT NULL AFTER approved_at;
