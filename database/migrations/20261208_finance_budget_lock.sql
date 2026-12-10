-- Financial Management: budget approval and lock (2026-12-08)
-- Each year's budget is either Draft (the Treasurer may add, change or remove amounts) or Locked (approved by the
-- System Administrator / Punong Barangay; nobody can change it until it is unlocked with a reason). The status is kept
-- on every finance_budgets row of the year; all rows of one year always have the same status.
--   status          : 'draft' or 'locked'.
--   approved_amount : the amount as it was when the budget was last approved and locked. Budget vs Actual reports and
--                     the budget warning on disbursements use this, so a supplemental budget being drafted after an
--                     unlock does not count until it is locked again. NULL = never approved.
--   locked_by / locked_at : who approved and locked it, and when (kept after an unlock as "last approved").
--   archived_at / archived_by : an entry removed by the Treasurer while Draft is archived, never deleted. Entering an
--                     amount for the same category again restores it.
-- Unlock reasons are saved in the audit log (audit_logs, action finance_budget_unlocked).
-- Existing budgets become Draft with no approved amount: open Budget as the System Administrator and click
-- "Approve & Lock" for each year so that reports use them. Run once, after a backup.

ALTER TABLE finance_budgets
  ADD COLUMN status          ENUM('draft','locked') NOT NULL DEFAULT 'draft' AFTER appropriated,
  ADD COLUMN approved_amount DECIMAL(14,2)   NULL DEFAULT NULL AFTER status,
  ADD COLUMN locked_by       BIGINT UNSIGNED NULL DEFAULT NULL AFTER approved_amount,
  ADD COLUMN locked_at       DATETIME        NULL DEFAULT NULL AFTER locked_by,
  ADD COLUMN archived_at     DATETIME        NULL DEFAULT NULL AFTER locked_at,
  ADD COLUMN archived_by     BIGINT UNSIGNED NULL DEFAULT NULL AFTER archived_at,
  ADD KEY idx_finance_budgets_year_status (budget_year, status),
  ADD CONSTRAINT fk_finance_budgets_locked_by FOREIGN KEY (locked_by) REFERENCES users (id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_finance_budgets_archived_by FOREIGN KEY (archived_by) REFERENCES users (id) ON DELETE SET NULL;
