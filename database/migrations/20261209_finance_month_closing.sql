-- Financial Management: Month Closing (2026-12-09).
-- The Treasurer closes a month after checking the cash; from then on nothing dated in that month can be added, cancelled
-- or backdated, so printed cashbooks and reports stay true. Months are closed in order. Only the System Administrator can
-- reopen the latest closed month, with a reason. Rows are never deleted: a reopened month keeps its row (reopened_at set)
-- and closing it again adds a new row. The figures at closing are kept as a snapshot.
-- Safe to run once; the pages keep working (without Month Closing) until it is run.

CREATE TABLE IF NOT EXISTS finance_period_closes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    period_month DATE NOT NULL COMMENT 'First day of the closed month',
    beginning_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_collections DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_disbursements DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    ending_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    ending_cash DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Cash on Hand part of the ending balance',
    ending_bank DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Cash in Bank part (0 until 20261209_finance_bank_accounts)',
    remarks VARCHAR(500) NULL DEFAULT NULL,
    closed_by BIGINT UNSIGNED NULL DEFAULT NULL,
    closed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reopened_by BIGINT UNSIGNED NULL DEFAULT NULL,
    reopened_at DATETIME NULL DEFAULT NULL,
    reopen_reason VARCHAR(255) NULL DEFAULT NULL,
    current_flag TINYINT(1) GENERATED ALWAYS AS (IF(reopened_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_finance_period_current (period_month, current_flag),
    KEY idx_finance_period_month (period_month),
    KEY fk_finance_period_closed_by (closed_by),
    KEY fk_finance_period_reopened_by (reopened_by),
    CONSTRAINT fk_finance_period_closed_by FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_finance_period_reopened_by FOREIGN KEY (reopened_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
