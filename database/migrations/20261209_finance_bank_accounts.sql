-- Financial Management: Cash on Hand and Cash in Bank (2026-12-09).
-- Every collection and released disbursement belongs to one account:
--   cash : Cash on Hand (cash received at the office, cash payments)
--   bank : Cash in Bank (direct bank deposits such as the NTA share, payments by check or bank transfer)
-- Money moved between them is recorded as a Deposit (cash to bank) or a Withdrawal (bank to cash) in finance_transfers;
-- transfers never change the total fund balance. Rows are never deleted: a wrong transfer is cancelled with a reason.
-- Existing records keep working: every one of them counts in Cash on Hand (DEFAULT 'cash'), as the system has treated
-- them so far, and the beginning balance stays all Cash on Hand (bank_amount DEFAULT 0). To match the bank statement,
-- the Treasurer records a Deposit (or cancels and re-enters the beginning balance with the bank part).
-- Run once. The pages keep working (single balance, cash only) until it is run.

ALTER TABLE finance_transactions
    ADD COLUMN fund_account ENUM('cash', 'bank') NOT NULL DEFAULT 'cash' AFTER payment_mode,
    ADD KEY idx_finance_transactions_account (fund_account);

ALTER TABLE finance_opening_balances
    ADD COLUMN bank_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER amount;

CREATE TABLE IF NOT EXISTS finance_transfers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference_no VARCHAR(30) NOT NULL COMMENT 'DEP-2026-0001 (deposit) or WDL-2026-0001 (withdrawal)',
    kind ENUM('deposit', 'withdrawal') NOT NULL,
    ref_year SMALLINT UNSIGNED NOT NULL,
    ref_seq INT UNSIGNED NOT NULL,
    transfer_date DATE NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    bank_reference VARCHAR(60) NULL DEFAULT NULL COMMENT 'Deposit slip or check number',
    remarks VARCHAR(255) NULL DEFAULT NULL,
    status ENUM('posted', 'cancelled') NOT NULL DEFAULT 'posted',
    created_by BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_by BIGINT UNSIGNED NULL DEFAULT NULL,
    cancelled_at DATETIME NULL DEFAULT NULL,
    cancel_reason VARCHAR(255) NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_finance_transfers_reference (reference_no),
    UNIQUE KEY uq_finance_transfers_sequence (kind, ref_year, ref_seq),
    KEY idx_finance_transfers_date (transfer_date),
    KEY fk_finance_transfers_created_by (created_by),
    KEY fk_finance_transfers_cancelled_by (cancelled_by),
    CONSTRAINT fk_finance_transfers_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_finance_transfers_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_finance_transfers_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
