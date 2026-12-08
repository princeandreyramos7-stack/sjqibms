-- ============================================================================================
-- SJQIBMS — Realistic sample data (demo / thesis presentation)
-- Modules: Financial Management, Relief & Assistance, Inventory, Projects, Disaster Management, Documents.
-- Also adds 12 sample residents (needed by Documents and Relief & Assistance).
--
-- HOW TO USE: phpMyAdmin → select the SJQIBMS database → Import → choose this file → Import.
-- Make a backup first (Export tab). Run this file ONCE only: running it again adds a second copy of the data.
--
-- Safe with existing data: reference numbers (DV, NTA, AST, DRR, BR, INV, PRJ) continue after the last number already
-- in the database, staff accounts are looked up by role, and categories / locations / areas are looked up by name.
-- No health records are included.
-- ============================================================================================

SET NAMES utf8mb4;

-- Projects category / budget (same change as migration 20261119_project_details.sql; skipped if already there).
ALTER TABLE barangay_projects
    ADD COLUMN IF NOT EXISTS category VARCHAR(80) NULL AFTER description,
    ADD COLUMN IF NOT EXISTS budget DECIMAL(14,2) NULL AFTER category;

START TRANSACTION;

-- --------------------------------------------------------------------------------------------
-- Staff accounts (looked up by role; falls back to the System Administrator)
-- --------------------------------------------------------------------------------------------
SET @admin := (SELECT id FROM users WHERE role = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1);
SET @sec   := COALESCE((SELECT id FROM users WHERE role = 'secretary' AND status = 'active' ORDER BY id LIMIT 1), @admin);
SET @treas := COALESCE((SELECT id FROM users WHERE role = 'treasurer' AND status = 'active' ORDER BY id LIMIT 1), @admin);
SET @capt  := COALESCE((SELECT id FROM users WHERE role = 'punong_barangay' AND status = 'active' ORDER BY id LIMIT 1), @admin);

-- ============================================================================================
-- RESIDENTS (12)
-- ============================================================================================
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Ricardo', 'Manuel', 'Agustin', '1968-03-14', 'male', 'married', 0, 0, '09171234501', 'Purok 2, San Jose, Quirino, Isabela', '2', 1990, 'active', '2026-01-12 09:10:00');
SET @r1 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Erlinda', 'Pascual', 'Bautista', '1955-11-02', 'female', 'widowed', 0, 0, '09181234502', 'Purok 1, San Jose, Quirino, Isabela', '1', 1975, 'active', '2026-01-12 09:25:00');
SET @r2 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Jomar', 'Cabrera', 'Domingo', '1992-07-21', 'male', 'married', 0, 0, '09271234503', 'Purok 3, San Jose, Quirino, Isabela', '3', 2015, 'active', '2026-01-13 10:02:00');
SET @r3 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Rosalie', 'Galang', 'Mariano', '1985-01-30', 'female', 'separated', 0, 1, '09351234504', 'Purok 4, San Jose, Quirino, Isabela', '4', 2008, 'active', '2026-01-13 10:40:00');
SET @r4 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Danilo', 'Ramos', 'Soriano', '1960-09-09', 'male', 'married', 1, 0, '09451234505', 'Purok 2, San Jose, Quirino, Isabela', '2', 1982, 'active', '2026-01-14 08:55:00');
SET @r5 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Kristine Joy', 'Villanueva', 'Tumaliuan', '2004-05-17', 'female', 'single', 0, 0, '09561234506', 'Purok 1, San Jose, Quirino, Isabela', '1', 2004, 'active', '2026-01-14 09:30:00');
SET @r6 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Arnel', 'Guzman', 'Salvador', '1979-12-05', 'male', 'married', 0, 0, '09661234507', 'Purok 3, San Jose, Quirino, Isabela', '3', 2003, 'active', '2026-01-15 13:15:00');
SET @r7 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Liza Mae', 'Aquino', 'Dumlao', '1990-04-11', 'female', 'married', 0, 0, '09751234508', 'Purok 4, San Jose, Quirino, Isabela', '4', 2012, 'active', '2026-01-15 14:05:00');
SET @r8 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Nestor', 'Bautista', 'Pagulayan', '1972-08-26', 'male', 'married', 0, 0, '09081234509', 'Purok 2, San Jose, Quirino, Isabela', '2', 1995, 'active', '2026-01-16 08:40:00');
SET @r9 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Corazon', 'Dela Cruz', 'Ramos', '1948-02-19', 'female', 'widowed', 1, 0, '09191234510', 'Purok 1, San Jose, Quirino, Isabela', '1', 1970, 'active', '2026-01-16 09:20:00');
SET @r10 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Mark Anthony', 'Soriano', 'Galang', '2005-10-03', 'male', 'single', 0, 0, '09391234511', 'Purok 3, San Jose, Quirino, Isabela', '3', 2005, 'active', '2026-01-19 10:00:00');
SET @r11 := LAST_INSERT_ID();
INSERT INTO residents (first_name, middle_name, last_name, birth_date, sex, civil_status, is_pwd, is_solo_parent, contact_number, address, purok, residency_start_year, status, created_at) VALUES
('Gemma', 'Tolentino', 'Cabrera', '1983-06-22', 'female', 'married', 0, 0, '09211234512', 'Purok 4, San Jose, Quirino, Isabela', '4', 2005, 'active', '2026-01-19 10:45:00');
SET @r12 := LAST_INSERT_ID();

-- ============================================================================================
-- FINANCIAL MANAGEMENT
-- ============================================================================================
-- Beginning balance (only if none is set yet)
INSERT INTO finance_opening_balances (as_of_date, amount, remarks, created_by, created_at)
SELECT '2026-01-01', 412560.25, 'Cash in bank as of December 31, 2025, per bank statement', @treas, '2026-01-05 09:00:00'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM finance_opening_balances WHERE cancelled_at IS NULL);

-- 2026 budget per expense category (existing budgets are kept)
INSERT IGNORE INTO finance_budgets (budget_year, category_id, appropriated, created_by, updated_by, created_at)
SELECT 2026, id, CASE name
    WHEN 'Personnel' THEN 432000.00
    WHEN 'Supplies' THEN 120000.00
    WHEN 'Infrastructure' THEN 1500000.00
    WHEN 'Utilities' THEN 60000.00
    WHEN 'Programs/Activities' THEN 350000.00
    WHEN 'Other Expense' THEN 100000.00 END, @treas, @treas, '2026-01-06 10:00:00'
FROM finance_categories WHERE type = 'expense' AND name IN ('Personnel', 'Supplies', 'Infrastructure', 'Utilities', 'Programs/Activities', 'Other Expense');

SET @c_fees   := (SELECT id FROM finance_categories WHERE name = 'Service Fees' LIMIT 1);
SET @c_allot  := (SELECT id FROM finance_categories WHERE is_allotment = 1 ORDER BY id LIMIT 1);
SET @c_don    := (SELECT id FROM finance_categories WHERE name = 'Donations' LIMIT 1);
SET @c_oinc   := (SELECT id FROM finance_categories WHERE name = 'Other Income' LIMIT 1);
SET @c_pers   := (SELECT id FROM finance_categories WHERE name = 'Personnel' LIMIT 1);
SET @c_supp   := (SELECT id FROM finance_categories WHERE name = 'Supplies' LIMIT 1);
SET @c_infra  := (SELECT id FROM finance_categories WHERE name = 'Infrastructure' LIMIT 1);
SET @c_util   := (SELECT id FROM finance_categories WHERE name = 'Utilities' LIMIT 1);
SET @c_prog   := (SELECT id FROM finance_categories WHERE name = 'Programs/Activities' LIMIT 1);
SET @c_oexp   := (SELECT id FROM finance_categories WHERE name = 'Other Expense' LIMIT 1);

SET @nta := (SELECT CAST(COALESCE(MAX(ref_seq), 0) AS UNSIGNED) FROM finance_transactions WHERE ref_kind = 'nta' AND ref_year = 2026);
SET @dv  := (SELECT CAST(COALESCE(MAX(ref_seq), 0) AS UNSIGNED) FROM finance_transactions WHERE ref_kind = 'dv' AND ref_year = 2026);

-- Income: quarterly allotments (NTA)
INSERT INTO finance_transactions (reference_no, ref_kind, ref_year, ref_seq, type, transaction_date, category_id, description, amount, payor_or_payee, payment_mode, check_no, status, created_by, updated_by, created_at) VALUES
(CONCAT('NTA-2026-', LPAD(@nta + 1, 2, '0')), 'nta', 2026, @nta + 1, 'income', '2026-01-20', @c_allot, 'National Tax Allotment (NTA) share, 1st quarter 2026', 925350.00, 'Municipal Treasurer''s Office, Quirino, Isabela', 'check', '0012451', 'posted', @treas, @treas, '2026-01-20 14:10:00'),
(CONCAT('NTA-2026-', LPAD(@nta + 2, 2, '0')), 'nta', 2026, @nta + 2, 'income', '2026-04-15', @c_allot, 'National Tax Allotment (NTA) share, 2nd quarter 2026', 925350.00, 'Municipal Treasurer''s Office, Quirino, Isabela', 'check', '0012788', 'posted', @treas, @treas, '2026-04-15 15:02:00'),
(CONCAT('NTA-2026-', LPAD(@nta + 3, 2, '0')), 'nta', 2026, @nta + 3, 'income', '2026-07-17', @c_allot, 'National Tax Allotment (NTA) share, 3rd quarter 2026', 925350.00, 'Municipal Treasurer''s Office, Quirino, Isabela', 'check', '0013142', 'posted', @treas, @treas, '2026-07-17 10:35:00'),
(CONCAT('NTA-2026-', LPAD(@nta + 4, 2, '0')), 'nta', 2026, @nta + 4, 'income', '2026-10-16', @c_allot, 'National Tax Allotment (NTA) share, 4th quarter 2026', 925350.00, 'Municipal Treasurer''s Office, Quirino, Isabela', 'check', '0013520', 'posted', @treas, @treas, '2026-10-16 11:20:00');

-- Income: collections with official receipts
INSERT INTO finance_transactions (reference_no, ref_kind, ref_year, ref_seq, type, transaction_date, category_id, description, amount, payor_or_payee, resident_id, payment_mode, status, created_by, updated_by, created_at) VALUES
('OR-2026-0581', 'or', NULL, NULL, 'income', '2026-10-06', @c_fees, 'Barangay Clearance fee', 100.00, 'Ricardo M. Agustin', @r1, 'cash', 'posted', @treas, @treas, '2026-10-06 14:25:00'),
('OR-2026-0582', 'or', NULL, NULL, 'income', '2026-10-07', @c_fees, 'Business Clearance fee, Salvador Sari-Sari Store (renewal)', 500.00, 'Arnel G. Salvador', @r7, 'cash', 'posted', @treas, @treas, '2026-10-07 09:40:00'),
('OR-2026-0583', 'or', NULL, NULL, 'income', '2026-10-08', @c_fees, 'Certificate of Residency fee', 50.00, 'Nestor B. Pagulayan', @r9, 'cash', 'posted', @treas, @treas, '2026-10-08 10:12:00'),
('OR-2026-0584', 'or', NULL, NULL, 'income', '2026-10-09', @c_fees, 'Certificate of Good Moral Character fee', 50.00, 'Kristine Joy V. Tumaliuan', @r6, 'cash', 'posted', @treas, @treas, '2026-10-09 13:30:00'),
('OR-2026-0585', 'or', NULL, NULL, 'income', '2026-10-20', @c_oinc, 'Rental of the covered court, birthday celebration (October 24, 2026)', 1500.00, 'Gemma T. Cabrera', @r12, 'cash', 'posted', @treas, @treas, '2026-10-20 15:45:00'),
('OR-2026-0586', 'or', NULL, NULL, 'income', '2026-11-03', @c_don, 'Donation for the Christmas food pack distribution', 15000.00, 'JMR Rice Mill, San Jose, Quirino', NULL, 'bank_transfer', 'posted', @treas, @treas, '2026-11-03 11:05:00'),
('OR-2026-0587', 'or', NULL, NULL, 'income', '2026-11-05', @c_fees, 'Certificate of Residency fee', 50.00, 'Corazon D. Ramos', @r10, 'cash', 'posted', @treas, @treas, '2026-11-05 09:18:00');

-- Expenses: released disbursements
INSERT INTO finance_transactions (reference_no, ref_kind, ref_year, ref_seq, type, transaction_date, category_id, description, amount, payor_or_payee, resident_id, payment_mode, check_no, status, created_by, updated_by, approved_by, approved_at, released_by, released_at, release_date, created_at) VALUES
(CONCAT('DV-2026-', LPAD(@dv + 1, 4, '0')), 'dv', 2026, @dv + 1, 'expense', '2026-01-31', @c_pers, 'Honoraria of Barangay Tanods (12), January 2026', 36000.00, 'Barangay Tanods of San Jose', NULL, 'check', '0045101', 'released', @treas, @treas, @capt, '2026-01-31 10:00:00', @treas, '2026-02-02 09:30:00', '2026-02-02', '2026-01-31 08:45:00'),
(CONCAT('DV-2026-', LPAD(@dv + 2, 4, '0')), 'dv', 2026, @dv + 2, 'expense', '2026-02-10', @c_util, 'Electricity bill of the Barangay Hall, January 2026', 4385.60, 'Electric Cooperative (Barangay Hall account)', NULL, 'cash', NULL, 'released', @treas, @treas, @capt, '2026-02-10 11:00:00', @treas, '2026-02-10 14:00:00', '2026-02-10', '2026-02-10 09:15:00'),
(CONCAT('DV-2026-', LPAD(@dv + 3, 4, '0')), 'dv', 2026, @dv + 3, 'expense', '2026-03-05', @c_supp, 'Office supplies: 20 reams bond paper, printer ink, folders', 6750.00, 'JM Office and School Supplies', NULL, 'cash', NULL, 'released', @treas, @treas, @capt, '2026-03-05 10:20:00', @treas, '2026-03-05 15:10:00', '2026-03-05', '2026-03-05 08:50:00'),
(CONCAT('DV-2026-', LPAD(@dv + 4, 4, '0')), 'dv', 2026, @dv + 4, 'expense', '2026-04-08', @c_infra, 'Repainting and roof repair of the Barangay Hall (materials and labor)', 182450.00, 'RDM Construction Supply', NULL, 'check', '0045188', 'released', @treas, @treas, @capt, '2026-04-08 09:40:00', @treas, '2026-04-10 10:00:00', '2026-04-10', '2026-04-08 08:30:00'),
(CONCAT('DV-2026-', LPAD(@dv + 5, 4, '0')), 'dv', 2026, @dv + 5, 'expense', '2026-06-15', @c_prog, 'Vegetable seedlings for the backyard gardening program (300 households)', 44800.00, 'Quirino Agri Supply', NULL, 'check', '0045230', 'released', @treas, @treas, @capt, '2026-06-15 10:15:00', @treas, '2026-06-16 09:00:00', '2026-06-16', '2026-06-15 08:40:00'),
(CONCAT('DV-2026-', LPAD(@dv + 6, 4, '0')), 'dv', 2026, @dv + 6, 'expense', '2026-07-20', @c_prog, 'Tree planting activity along the creek: seedlings and snacks for volunteers', 23600.00, 'Various suppliers', NULL, 'cash', NULL, 'released', @treas, @treas, @capt, '2026-07-20 09:00:00', @treas, '2026-07-20 13:30:00', '2026-07-20', '2026-07-20 08:10:00'),
(CONCAT('DV-2026-', LPAD(@dv + 7, 4, '0')), 'dv', 2026, @dv + 7, 'expense', '2026-08-12', @c_oexp, 'Burial assistance', 5000.00, 'Erlinda P. Bautista', @r2, 'cash', NULL, 'released', @treas, @treas, @capt, '2026-08-12 09:30:00', @treas, '2026-08-12 10:45:00', '2026-08-12', '2026-08-12 08:55:00'),
(CONCAT('DV-2026-', LPAD(@dv + 8, 4, '0')), 'dv', 2026, @dv + 8, 'expense', '2026-08-20', @c_prog, 'Educational assistance for college students, 1st semester SY 2026-2027', 3000.00, 'Kristine Joy V. Tumaliuan', @r6, 'cash', NULL, 'released', @treas, @treas, @capt, '2026-08-20 09:00:00', @treas, '2026-08-20 14:00:00', '2026-08-20', '2026-08-20 08:20:00'),
(CONCAT('DV-2026-', LPAD(@dv + 9, 4, '0')), 'dv', 2026, @dv + 9, 'expense', '2026-08-20', @c_prog, 'Educational assistance for college students, 1st semester SY 2026-2027', 3000.00, 'Mark Anthony S. Galang', @r11, 'cash', NULL, 'released', @treas, @treas, @capt, '2026-08-20 09:00:00', @treas, '2026-08-20 14:05:00', '2026-08-20', '2026-08-20 08:22:00'),
(CONCAT('DV-2026-', LPAD(@dv + 10, 4, '0')), 'dv', 2026, @dv + 10, 'expense', '2026-08-25', @c_infra, 'Rehabilitation of the drainage canal in Purok 2, first billing (50%)', 240000.00, 'RDM Construction Supply', NULL, 'check', '0045302', 'released', @treas, @treas, @capt, '2026-08-25 10:30:00', @treas, '2026-08-27 09:15:00', '2026-08-27', '2026-08-25 08:35:00'),
(CONCAT('DV-2026-', LPAD(@dv + 11, 4, '0')), 'dv', 2026, @dv + 11, 'expense', '2026-09-10', @c_supp, 'Relief goods: 150 packs rice (5 kg), 400 canned sardines, 400 instant noodles, 60 hygiene kits', 108500.00, 'San Jose Trading and General Merchandise', NULL, 'check', '0045337', 'released', @treas, @treas, @capt, '2026-09-10 09:20:00', @treas, '2026-09-10 15:30:00', '2026-09-10', '2026-09-10 08:15:00'),
(CONCAT('DV-2026-', LPAD(@dv + 12, 4, '0')), 'dv', 2026, @dv + 12, 'expense', '2026-10-31', @c_pers, 'Honoraria of Barangay Tanods (12), October 2026', 36000.00, 'Barangay Tanods of San Jose', NULL, 'check', '0045410', 'released', @treas, @treas, @capt, '2026-10-31 10:00:00', @treas, '2026-11-03 09:00:00', '2026-11-03', '2026-10-31 08:40:00');

-- Expenses: approved (not yet released), pending and rejected
INSERT INTO finance_transactions (reference_no, ref_kind, ref_year, ref_seq, type, transaction_date, category_id, description, amount, payor_or_payee, payment_mode, status, created_by, updated_by, approved_by, approved_at, rejected_by, rejected_at, reject_reason, created_at) VALUES
(CONCAT('DV-2026-', LPAD(@dv + 13, 4, '0')), 'dv', 2026, @dv + 13, 'expense', '2026-11-18', @c_infra, 'CCTV cameras (8 units) and installation, 50% down payment', 110000.00, 'North Luzon Security Systems', 'check', 'approved', @treas, @treas, @capt, '2026-11-19 10:30:00', NULL, NULL, NULL, '2026-11-18 09:10:00'),
(CONCAT('DV-2026-', LPAD(@dv + 14, 4, '0')), 'dv', 2026, @dv + 14, 'expense', '2026-11-25', @c_util, 'Electricity bill of the Barangay Hall, October 2026', 4912.35, 'Electric Cooperative (Barangay Hall account)', 'cash', 'pending_approval', @treas, @treas, NULL, NULL, NULL, NULL, NULL, '2026-11-25 13:40:00'),
(CONCAT('DV-2026-', LPAD(@dv + 15, 4, '0')), 'dv', 2026, @dv + 15, 'expense', '2026-11-10', @c_oexp, 'Tokens and trophies for the Liga ng Barangay basketball tournament', 12000.00, 'Santiago Trophies and Awards', 'cash', 'rejected', @treas, @treas, NULL, NULL, @capt, '2026-11-11 09:15:00', 'Not included in the approved budget. Please attach the approved program proposal.', '2026-11-10 10:00:00');

SET @dv_burial := (SELECT id FROM finance_transactions WHERE ref_kind = 'dv' AND ref_year = 2026 AND ref_seq = @dv + 7);
SET @dv_educ1  := (SELECT id FROM finance_transactions WHERE ref_kind = 'dv' AND ref_year = 2026 AND ref_seq = @dv + 8);
SET @dv_educ2  := (SELECT id FROM finance_transactions WHERE ref_kind = 'dv' AND ref_year = 2026 AND ref_seq = @dv + 9);

-- ============================================================================================
-- INVENTORY
-- ============================================================================================
INSERT IGNORE INTO inventory_categories (name) VALUES ('Furniture'), ('IT Equipment'), ('Equipment'), ('Supplies'), ('Disaster Equipment'), ('Communication'), ('Vehicle');
INSERT IGNORE INTO inventory_locations (name) VALUES ('Barangay Hall'), ('Community Center'), ('Storage Room'), ('Supply Cabinet'), ('DRRM Storage'), ('Tanod Outpost');

SET @k_furn  := (SELECT id FROM inventory_categories WHERE name = 'Furniture');
SET @k_it    := (SELECT id FROM inventory_categories WHERE name = 'IT Equipment');
SET @k_equip := (SELECT id FROM inventory_categories WHERE name = 'Equipment');
SET @k_supp  := (SELECT id FROM inventory_categories WHERE name = 'Supplies');
SET @k_drr   := (SELECT id FROM inventory_categories WHERE name = 'Disaster Equipment');
SET @k_comm  := (SELECT id FROM inventory_categories WHERE name = 'Communication');
SET @k_veh   := (SELECT id FROM inventory_categories WHERE name = 'Vehicle');
SET @l_hall  := (SELECT id FROM inventory_locations WHERE name = 'Barangay Hall');
SET @l_cc    := (SELECT id FROM inventory_locations WHERE name = 'Community Center');
SET @l_store := (SELECT id FROM inventory_locations WHERE name = 'Storage Room');
SET @l_cab   := (SELECT id FROM inventory_locations WHERE name = 'Supply Cabinet');
SET @l_drr   := (SELECT id FROM inventory_locations WHERE name = 'DRRM Storage');
SET @l_tanod := (SELECT id FROM inventory_locations WHERE name = 'Tanod Outpost');

SET @inv := (SELECT CAST(COALESCE(MAX(CAST(SUBSTRING(item_code, 5) AS UNSIGNED)), 0) AS UNSIGNED) FROM inventory_items WHERE item_code REGEXP '^INV-[0-9]+$');

-- quantity = quantity on hand today (after the borrowings and relief issues recorded below)
INSERT INTO inventory_items (item_code, name, description, item_type, category_id, location_id, quantity, unit, status, item_condition, custodian, serial_number, property_number, date_acquired, unit_cost, source_of_funds, reorder_level, remarks, created_by, updated_by, created_at) VALUES
(CONCAT('INV-', LPAD(@inv + 1, 3, '0')),  'Monobloc Chairs (White)', 'Plastic chairs lent to residents for gatherings', 'equipment', @k_furn, @l_cc, 110, 'pcs', 'available', 'good', 'Barangay Secretary', NULL, 'SJ-PROP-2025-014', '2025-03-15', 350.00, 'barangay_fund', NULL, '40 pcs currently borrowed', @sec, @sec, '2025-03-15 10:00:00'),
(CONCAT('INV-', LPAD(@inv + 2, 3, '0')),  'Folding Tables (6 ft)', 'Plastic folding tables', 'equipment', @k_furn, @l_cc, 14, 'pcs', 'available', 'good', 'Barangay Secretary', NULL, 'SJ-PROP-2025-015', '2025-03-15', 2800.00, 'barangay_fund', NULL, NULL, @sec, @sec, '2025-03-15 10:05:00'),
(CONCAT('INV-', LPAD(@inv + 3, 3, '0')),  'Laptop (Acer Aspire 5)', 'Used by the Barangay Secretary for records and the BMS', 'equipment', @k_it, @l_hall, 1, 'unit', 'in_use', 'good', 'Barangay Secretary', 'NXK8XSP00A2215347', 'SJ-PROP-2025-021', '2025-06-02', 32500.00, 'barangay_fund', NULL, NULL, @sec, @sec, '2025-06-02 14:00:00'),
(CONCAT('INV-', LPAD(@inv + 4, 3, '0')),  'Printer (Epson L3210)', 'Ink tank printer for certificates and clearances', 'equipment', @k_it, @l_hall, 1, 'unit', 'available', 'good', 'Barangay Secretary', 'X8RA017452', 'SJ-PROP-2025-022', '2025-06-02', 9990.00, 'barangay_fund', NULL, NULL, @sec, @sec, '2025-06-02 14:05:00'),
(CONCAT('INV-', LPAD(@inv + 5, 3, '0')),  'Portable Generator (5 kVA)', 'Gasoline generator for power outages and evacuation centers', 'equipment', @k_equip, @l_drr, 1, 'unit', 'available', 'good', 'BDRRM Committee', 'GX5000-77821', 'SJ-PROP-2025-030', '2025-08-18', 38000.00, 'lgu_grant', NULL, 'Test run every first Monday of the month', @sec, @sec, '2025-08-18 09:00:00'),
(CONCAT('INV-', LPAD(@inv + 6, 3, '0')),  'Rubber Rescue Boat', 'Inflatable boat with paddles, for flood rescue', 'equipment', @k_drr, @l_drr, 1, 'unit', 'available', 'good', 'BDRRM Committee', NULL, 'SJ-PROP-2025-031', '2025-08-18', 95000.00, 'lgu_grant', NULL, NULL, @sec, @sec, '2025-08-18 09:10:00'),
(CONCAT('INV-', LPAD(@inv + 7, 3, '0')),  'Life Vests', 'Adult life vests', 'equipment', @k_drr, @l_drr, 20, 'pcs', 'available', 'good', 'BDRRM Committee', NULL, 'SJ-PROP-2025-032', '2025-08-18', 650.00, 'lgu_grant', NULL, NULL, @sec, @sec, '2025-08-18 09:15:00'),
(CONCAT('INV-', LPAD(@inv + 8, 3, '0')),  'Handheld Two-Way Radios', 'Used by tanods and the rescue team', 'equipment', @k_comm, @l_tanod, 6, 'units', 'available', 'good', 'Chief Tanod', NULL, 'SJ-PROP-2025-033', '2025-09-01', 1800.00, 'barangay_fund', NULL, NULL, @sec, @sec, '2025-09-01 10:00:00'),
(CONCAT('INV-', LPAD(@inv + 9, 3, '0')),  'Tents (4 x 6 m tarpaulin)', 'Tents for wakes, events and evacuation', 'equipment', @k_drr, @l_drr, 30, 'pcs', 'available', 'good', 'BDRRM Committee', NULL, 'SJ-PROP-2025-034', '2025-09-01', 1200.00, 'barangay_fund', NULL, NULL, @sec, @sec, '2025-09-01 10:10:00'),
(CONCAT('INV-', LPAD(@inv + 10, 3, '0')), 'Rechargeable Flashlights', 'LED flashlights for night patrol', 'equipment', @k_drr, @l_tanod, 12, 'pcs', 'available', 'fair', 'Chief Tanod', NULL, 'SJ-PROP-2025-035', '2025-09-01', 450.00, 'barangay_fund', NULL, NULL, @sec, @sec, '2025-09-01 10:15:00'),
(CONCAT('INV-', LPAD(@inv + 11, 3, '0')), 'Patrol Vehicle (Multicab)', 'Used for patrol, rescue and transport of residents', 'equipment', @k_veh, @l_hall, 1, 'unit', 'available', 'good', 'Punong Barangay', 'CH-DA64V-482190', 'SJ-PROP-2024-002', '2024-11-20', 420000.00, 'lgu_grant', NULL, 'Plate no. 1301-882451', @sec, @sec, '2024-11-20 11:00:00'),
(CONCAT('INV-', LPAD(@inv + 12, 3, '0')), 'Rice (5 kg pack)', 'Relief goods', 'supply', @k_supp, @l_store, 143, 'packs', 'available', 'good', 'Barangay Secretary', NULL, NULL, '2026-09-10', 260.00, 'barangay_fund', 30, NULL, @sec, @sec, '2026-09-10 16:00:00'),
(CONCAT('INV-', LPAD(@inv + 13, 3, '0')), 'Canned Sardines (155 g)', 'Relief goods', 'supply', @k_supp, @l_store, 384, 'cans', 'available', 'good', 'Barangay Secretary', NULL, NULL, '2026-09-10', 24.00, 'barangay_fund', 60, NULL, @sec, @sec, '2026-09-10 16:05:00'),
(CONCAT('INV-', LPAD(@inv + 14, 3, '0')), 'Instant Noodles', 'Relief goods', 'supply', @k_supp, @l_store, 388, 'packs', 'available', 'good', 'Barangay Secretary', NULL, NULL, '2026-09-10', 12.50, 'barangay_fund', 80, NULL, @sec, @sec, '2026-09-10 16:10:00'),
(CONCAT('INV-', LPAD(@inv + 15, 3, '0')), 'Hygiene Kits', 'Soap, shampoo, toothpaste, toothbrush, towel', 'supply', @k_supp, @l_store, 59, 'kits', 'available', 'good', 'Barangay Secretary', NULL, NULL, '2026-09-10', 220.00, 'barangay_fund', 15, NULL, @sec, @sec, '2026-09-10 16:15:00'),
(CONCAT('INV-', LPAD(@inv + 16, 3, '0')), 'Bond Paper (A4, 70 gsm)', 'Office supply', 'supply', @k_supp, @l_cab, 12, 'reams', 'available', 'good', 'Barangay Secretary', NULL, NULL, '2026-03-05', 245.00, 'barangay_fund', 5, NULL, @sec, @sec, '2026-03-05 15:30:00');

SET @i_chair  := (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 1, 3, '0')));
SET @i_table  := (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 2, 3, '0')));
SET @i_tent   := (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 9, 3, '0')));
SET @i_rice   := (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 12, 3, '0')));
SET @i_sard   := (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 13, 3, '0')));
SET @i_nood   := (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 14, 3, '0')));
SET @i_hyg    := (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 15, 3, '0')));
SET @i_paper  := (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 16, 3, '0')));

-- 'added' movement for every new item (starting quantity)
INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, status_to, reason, performed_by, created_at)
SELECT id, 'added',
       CASE id WHEN @i_chair THEN 150 WHEN @i_table THEN 20 WHEN @i_rice THEN 150 WHEN @i_sard THEN 400 WHEN @i_nood THEN 400 WHEN @i_hyg THEN 60 WHEN @i_paper THEN 20 ELSE quantity END,
       CASE id WHEN @i_chair THEN 150 WHEN @i_table THEN 20 WHEN @i_rice THEN 150 WHEN @i_sard THEN 400 WHEN @i_nood THEN 400 WHEN @i_hyg THEN 60 WHEN @i_paper THEN 20 ELSE quantity END,
       'available', 'New item recorded', @sec, created_at
FROM inventory_items WHERE item_code IN (
    CONCAT('INV-', LPAD(@inv + 1, 3, '0')), CONCAT('INV-', LPAD(@inv + 2, 3, '0')), CONCAT('INV-', LPAD(@inv + 3, 3, '0')), CONCAT('INV-', LPAD(@inv + 4, 3, '0')),
    CONCAT('INV-', LPAD(@inv + 5, 3, '0')), CONCAT('INV-', LPAD(@inv + 6, 3, '0')), CONCAT('INV-', LPAD(@inv + 7, 3, '0')), CONCAT('INV-', LPAD(@inv + 8, 3, '0')),
    CONCAT('INV-', LPAD(@inv + 9, 3, '0')), CONCAT('INV-', LPAD(@inv + 10, 3, '0')), CONCAT('INV-', LPAD(@inv + 11, 3, '0')), CONCAT('INV-', LPAD(@inv + 12, 3, '0')),
    CONCAT('INV-', LPAD(@inv + 13, 3, '0')), CONCAT('INV-', LPAD(@inv + 14, 3, '0')), CONCAT('INV-', LPAD(@inv + 15, 3, '0')), CONCAT('INV-', LPAD(@inv + 16, 3, '0')));
UPDATE inventory_movements SET status_to = 'in_use' WHERE item_id = (SELECT id FROM inventory_items WHERE item_code = CONCAT('INV-', LPAD(@inv + 3, 3, '0'))) AND movement_type = 'added';

-- Bond paper issued to the office
INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES
(@i_paper, 'issued', -8, 12, 'Office use (certificates and reports)', 'Office of the Barangay Secretary', @sec, '2026-06-01 09:00:00');

-- Borrowing records
SET @br := (SELECT CAST(COALESCE(MAX(CAST(SUBSTRING(borrow_code, 9) AS UNSIGNED)), 0) AS UNSIGNED) FROM inventory_borrow_records WHERE borrow_code LIKE 'BR-2026-%');

INSERT INTO inventory_borrow_records (borrow_code, item_id, borrower_name, borrower_contact, borrower_address, quantity, purpose, date_borrowed, expected_return_date, actual_return_date, returned_quantity, damaged_quantity, missing_quantity, return_condition, remarks, return_remarks, processed_by, returned_to, created_at) VALUES
(CONCAT('BR-2026-', LPAD(@br + 1, 4, '0')), @i_chair, 'Jomar C. Domingo', '09271234503', 'Purok 3, San Jose, Quirino, Isabela', 50, 'Wedding reception', '2026-06-12', '2026-06-14', '2026-06-14', 50, 0, 0, 'good', NULL, 'Returned complete and clean', @sec, @sec, '2026-06-12 08:30:00'),
(CONCAT('BR-2026-', LPAD(@br + 2, 4, '0')), @i_tent, 'Nestor B. Pagulayan', '09081234509', 'Purok 2, San Jose, Quirino, Isabela', 4, 'Wake (lamay) of a family member', '2026-08-01', '2026-08-06', '2026-08-06', 4, 0, 0, 'good', NULL, NULL, @sec, @sec, '2026-08-01 07:45:00'),
(CONCAT('BR-2026-', LPAD(@br + 3, 4, '0')), @i_table, 'Liza Mae A. Dumlao', '09751234508', 'Purok 4, San Jose, Quirino, Isabela', 6, 'Birthday celebration', '2026-11-26', '2026-11-29', NULL, NULL, NULL, NULL, NULL, 'Borrower will return after the event', NULL, @sec, NULL, '2026-11-26 09:10:00'),
(CONCAT('BR-2026-', LPAD(@br + 4, 4, '0')), @i_chair, 'Purok 1 Senior Citizens Association (c/o Corazon D. Ramos)', '09191234510', 'Purok 1, San Jose, Quirino, Isabela', 40, 'Christmas party of senior citizens', '2026-11-27', '2026-12-01', NULL, NULL, NULL, NULL, NULL, NULL, NULL, @sec, NULL, '2026-11-27 10:00:00');

SET @b1 := (SELECT id FROM inventory_borrow_records WHERE borrow_code = CONCAT('BR-2026-', LPAD(@br + 1, 4, '0')));
SET @b2 := (SELECT id FROM inventory_borrow_records WHERE borrow_code = CONCAT('BR-2026-', LPAD(@br + 2, 4, '0')));
SET @b3 := (SELECT id FROM inventory_borrow_records WHERE borrow_code = CONCAT('BR-2026-', LPAD(@br + 3, 4, '0')));
SET @b4 := (SELECT id FROM inventory_borrow_records WHERE borrow_code = CONCAT('BR-2026-', LPAD(@br + 4, 4, '0')));

INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, borrow_id, performed_by, created_at) VALUES
(@i_chair, 'borrowed', -50, 100, 'Wedding reception', 'Jomar C. Domingo', @b1, @sec, '2026-06-12 08:30:00'),
(@i_chair, 'returned', 50, 150, 'Returned complete and clean', 'Jomar C. Domingo', @b1, @sec, '2026-06-14 16:20:00'),
(@i_tent, 'borrowed', -4, 26, 'Wake (lamay) of a family member', 'Nestor B. Pagulayan', @b2, @sec, '2026-08-01 07:45:00'),
(@i_tent, 'returned', 4, 30, NULL, 'Nestor B. Pagulayan', @b2, @sec, '2026-08-06 15:00:00'),
(@i_table, 'borrowed', -6, 14, 'Birthday celebration', 'Liza Mae A. Dumlao', @b3, @sec, '2026-11-26 09:10:00'),
(@i_chair, 'borrowed', -40, 110, 'Christmas party of senior citizens', 'Purok 1 Senior Citizens Association (c/o Corazon D. Ramos)', @b4, @sec, '2026-11-27 10:00:00');

-- ============================================================================================
-- DISASTER MANAGEMENT
-- ============================================================================================
SET @a_all    := (SELECT id FROM drr_areas WHERE area_type = 'all_puroks' ORDER BY id LIMIT 1);
SET @a_p1     := (SELECT id FROM drr_areas WHERE area_type = 'purok' AND purok = '1' LIMIT 1);
SET @a_p2     := (SELECT id FROM drr_areas WHERE area_type = 'purok' AND purok = '2' LIMIT 1);
SET @a_p3     := (SELECT id FROM drr_areas WHERE area_type = 'purok' AND purok = '3' LIMIT 1);
SET @a_p4     := (SELECT id FROM drr_areas WHERE area_type = 'purok' AND purok = '4' LIMIT 1);
SET @a_hall   := COALESCE((SELECT id FROM drr_areas WHERE name = 'Barangay Hall' LIMIT 1), @a_all);
SET @a_cc     := COALESCE((SELECT id FROM drr_areas WHERE name = 'Community Center' LIMIT 1), @a_all);
SET @a_school := COALESCE((SELECT id FROM drr_areas WHERE name = 'San Jose Elementary School' LIMIT 1), @a_all);

SET @drr := (SELECT CAST(COALESCE(MAX(ref_seq), 0) AS UNSIGNED) FROM drr_records WHERE ref_year = 2026);

INSERT INTO drr_records (reference_no, ref_year, ref_seq, title, record_type, area_id, record_date, status, description, affected_families, affected_persons, alert_level, incident_details, created_by, updated_by, created_at) VALUES
(CONCAT('DRR-2026-', LPAD(@drr + 1, 2, '0')), 2026, @drr + 1, 'Grass fire near the rice fields', 'incident', @a_p4, '2026-03-18', 'completed', 'Dry grass caught fire beside the rice fields during the dry season.', NULL, NULL, 'advisory', 'The fire was put out by tanods and residents, with help from the BFP, within one hour. No houses or persons were affected.', @sec, @sec, '2026-03-18 15:20:00'),
(CONCAT('DRR-2026-', LPAD(@drr + 2, 2, '0')), 2026, @drr + 2, 'Earthquake and fire drill with San Jose Elementary School', 'drill', @a_school, '2026-06-11', 'completed', 'Joint drill with teachers and pupils during the 2nd quarter Nationwide Simultaneous Earthquake Drill. Evacuation time: 4 minutes 30 seconds.', NULL, NULL, NULL, NULL, @sec, @sec, '2026-06-11 13:00:00'),
(CONCAT('DRR-2026-', LPAD(@drr + 3, 2, '0')), 2026, @drr + 3, 'Pre-positioning of relief goods before the typhoon season', 'preparedness', @a_hall, '2026-09-10', 'completed', 'Relief goods (rice, canned goods, noodles and hygiene kits) were bought and stored at the barangay storage room.', NULL, NULL, NULL, NULL, @sec, @sec, '2026-09-10 16:30:00'),
(CONCAT('DRR-2026-', LPAD(@drr + 4, 2, '0')), 2026, @drr + 4, 'Flooding in low-lying areas of Purok 2 due to the typhoon', 'incident', @a_p2, '2026-09-22', 'completed', 'Continuous heavy rain caused the creek to overflow. Families near the creek were evacuated.', 18, 67, 'orange', 'Knee-deep water entered 18 houses near the creek. Three families stayed in the evacuation centers for two nights. No casualties. Relief packs were given on September 23, 2026.', @sec, @sec, '2026-09-22 17:45:00'),
(CONCAT('DRR-2026-', LPAD(@drr + 5, 2, '0')), 2026, @drr + 5, 'Declogging of drainage canals in Purok 3', 'mitigation', @a_p3, '2026-11-12', 'ongoing', 'Weekly clean-up of drainage canals by tanods and purok volunteers to prevent flooding.', NULL, NULL, NULL, NULL, @sec, @sec, '2026-11-12 08:00:00'),
(CONCAT('DRR-2026-', LPAD(@drr + 6, 2, '0')), 2026, @drr + 6, 'BDRRM Committee meeting: typhoon preparedness plan', 'preparedness', @a_all, '2026-12-03', 'planned', 'Review of the contingency plan, evacuation routes and the list of families at risk.', NULL, NULL, NULL, NULL, @sec, @sec, '2026-11-28 10:00:00');

SET @d_flood := (SELECT id FROM drr_records WHERE ref_year = 2026 AND ref_seq = @drr + 4);

-- Evacuation centers
INSERT IGNORE INTO drr_evacuation_centers (name, address, area_id, capacity, has_toilets, has_water, has_electricity, has_kitchen, contact_person, contact_number, status, created_by, updated_by, created_at) VALUES
('San Jose Elementary School', 'Main Road, Purok 1, San Jose, Quirino, Isabela', @a_school, 150, 1, 1, 1, 0, 'Teresita M. Ramos (School Principal)', '09171239876', 'closed', @sec, @sec, '2026-02-03 09:00:00'),
('Barangay Hall', 'Purok 1, San Jose, Quirino, Isabela', @a_hall, 60, 1, 1, 1, 1, 'Barangay Secretary', '09181239877', 'closed', @sec, @sec, '2026-02-03 09:05:00'),
('Community Center (Covered Court)', 'Purok 3, San Jose, Quirino, Isabela', @a_cc, 120, 1, 1, 1, 0, 'Arnel G. Salvador', '09661234507', 'closed', @sec, @sec, '2026-02-03 09:10:00');

SET @ec_school := (SELECT id FROM drr_evacuation_centers WHERE name = 'San Jose Elementary School');
SET @ec_hall   := (SELECT id FROM drr_evacuation_centers WHERE name = 'Barangay Hall');

-- Families evacuated during the flood (all already went home)
INSERT INTO drr_evacuations (incident_id, center_id, resident_id, family_members, arrived_at, departed_at, remarks, created_by, updated_by, created_at) VALUES
(@d_flood, @ec_hall, @r1, 5, '2026-09-22 18:30:00', '2026-09-24 08:00:00', 'House near the creek; water reached knee level', @sec, @sec, '2026-09-22 18:35:00'),
(@d_flood, @ec_hall, @r5, 4, '2026-09-22 19:10:00', '2026-09-24 08:15:00', 'Family member is a PWD; given a space near the entrance', @sec, @sec, '2026-09-22 19:15:00'),
(@d_flood, @ec_school, @r9, 6, '2026-09-22 20:00:00', '2026-09-24 07:30:00', NULL, @sec, @sec, '2026-09-22 20:05:00');

-- Damage assessment after the flood
INSERT INTO drr_damage_assessments (incident_id, area_id, assessed_on, houses_partial, houses_total, roads, bridges, crops, public_facilities, notes, created_by, updated_by, created_at) VALUES
(@d_flood, @a_p2, '2026-09-24', 5, 0, 'Road near the creek covered with mud; passable after clearing', 'None', 'About 4 hectares of rice fields flooded', 'None', 'Five houses had damaged walls and flooring. Report submitted to the MDRRMO.', @sec, @sec, '2026-09-24 14:00:00');

-- Hazard-prone areas
INSERT INTO drr_hazard_areas (area_id, hazard_type, risk_level, families_at_risk, notes, created_by, updated_by, created_at) VALUES
(@a_p2, 'flood', 'high', 18, 'Houses along the creek; water rises quickly during continuous heavy rain', @sec, @sec, '2026-02-05 10:00:00'),
(@a_p3, 'flood', 'medium', 10, 'Low-lying area near the drainage canal', @sec, @sec, '2026-02-05 10:05:00'),
(@a_p4, 'fire', 'low', 6, 'Grass fires near the rice fields during the dry season (March to May)', @sec, @sec, '2026-02-05 10:10:00');

-- BDRRM team members and hotline
INSERT INTO drr_contacts (contact_type, name, member_role, hotline_category, position, contact_number, alternate_number, notes, created_by, updated_by, created_at) VALUES
('member', 'Arnel G. Salvador', 'rescue', NULL, 'Rescue Team Leader', '09661234507', NULL, NULL, @sec, @sec, '2026-02-04 09:00:00'),
('member', 'Nestor B. Pagulayan', 'security', NULL, 'Chief Tanod', '09081234509', NULL, NULL, @sec, @sec, '2026-02-04 09:05:00'),
('member', 'Gemma T. Cabrera', 'relief', NULL, 'Relief Operations In-charge', '09211234512', NULL, NULL, @sec, @sec, '2026-02-04 09:10:00'),
('member', 'Kristine Joy V. Tumaliuan', 'communication', NULL, 'Early Warning and Communication', '09561234506', NULL, NULL, @sec, @sec, '2026-02-04 09:15:00'),
('hotline', 'National Emergency Hotline', NULL, 'other', NULL, '911', NULL, 'Police, fire and medical emergencies', @sec, @sec, '2026-02-04 09:20:00');

-- ============================================================================================
-- RELIEF AND ASSISTANCE
-- ============================================================================================
SET @ast := (SELECT CAST(COALESCE(MAX(ref_seq), 0) AS UNSIGNED) FROM assistance_distributions WHERE ref_year = 2026);

INSERT INTO assistance_distributions (reference_no, ref_year, ref_seq, beneficiary_type, resident_id, priority_groups, incident_id, assistance_type, assistance_form, source, source_details, purpose, cash_amount, finance_transaction_id, status, received_by, receiver_relationship, document_no, given_on, remarks, created_by, updated_by, created_at) VALUES
(CONCAT('AST-2026-', LPAD(@ast + 1, 4, '0')), 2026, @ast + 1, 'resident', @r2, '', NULL, 'burial', 'cash', 'barangay_fund', NULL, 'Burial assistance for the death of her husband', 5000.00, @dv_burial, 'given', 'Erlinda P. Bautista', 'Self', 'Death certificate', '2026-08-12', NULL, @sec, @sec, '2026-08-12 10:50:00'),
(CONCAT('AST-2026-', LPAD(@ast + 2, 4, '0')), 2026, @ast + 2, 'resident', @r6, '', NULL, 'educational', 'cash', 'barangay_fund', NULL, 'Educational assistance, 1st semester SY 2026-2027 (college)', 3000.00, @dv_educ1, 'given', 'Kristine Joy V. Tumaliuan', 'Self', 'Certificate of enrollment', '2026-08-20', NULL, @sec, @sec, '2026-08-20 14:10:00'),
(CONCAT('AST-2026-', LPAD(@ast + 3, 4, '0')), 2026, @ast + 3, 'resident', @r11, '', NULL, 'educational', 'cash', 'barangay_fund', NULL, 'Educational assistance, 1st semester SY 2026-2027 (college)', 3000.00, @dv_educ2, 'given', 'Mark Anthony S. Galang', 'Self', 'Certificate of enrollment', '2026-08-20', NULL, @sec, @sec, '2026-08-20 14:15:00'),
(CONCAT('AST-2026-', LPAD(@ast + 4, 4, '0')), 2026, @ast + 4, 'resident', @r1, '', @d_flood, 'rice', 'in_kind', 'barangay_inventory', NULL, 'Relief pack for a flood-affected family (Purok 2)', NULL, NULL, 'given', 'Ricardo M. Agustin', 'Self', NULL, '2026-09-23', NULL, @sec, @sec, '2026-09-23 09:30:00'),
(CONCAT('AST-2026-', LPAD(@ast + 5, 4, '0')), 2026, @ast + 5, 'resident', @r5, 'pwd', @d_flood, 'rice', 'in_kind', 'barangay_inventory', NULL, 'Relief pack for a flood-affected family (Purok 2)', NULL, NULL, 'given', 'Danilo R. Soriano', 'Self', NULL, '2026-09-23', NULL, @sec, @sec, '2026-09-23 09:40:00'),
(CONCAT('AST-2026-', LPAD(@ast + 6, 4, '0')), 2026, @ast + 6, 'resident', @r9, '', @d_flood, 'rice', 'in_kind', 'barangay_inventory', NULL, 'Relief pack for a flood-affected family (Purok 2)', NULL, NULL, 'given', 'Nestor B. Pagulayan', 'Self', NULL, '2026-09-23', NULL, @sec, @sec, '2026-09-23 09:55:00'),
(CONCAT('AST-2026-', LPAD(@ast + 7, 4, '0')), 2026, @ast + 7, 'resident', @r12, '', NULL, 'financial', 'cash', 'donation', 'Donation from a private donor', 'Financial assistance for house repair after strong winds damaged the roof', 2000.00, NULL, 'given', 'Gemma T. Cabrera', 'Self', NULL, '2026-10-02', NULL, @sec, @sec, '2026-10-02 11:00:00'),
(CONCAT('AST-2026-', LPAD(@ast + 8, 4, '0')), 2026, @ast + 8, 'resident', @r4, 'solo_parent', NULL, 'hygiene', 'in_kind', 'barangay_inventory', NULL, 'Assistance for a solo parent family', NULL, NULL, 'given', 'Rosalie G. Mariano', 'Self', 'Solo Parent ID', '2026-10-14', NULL, @sec, @sec, '2026-10-14 10:20:00'),
(CONCAT('AST-2026-', LPAD(@ast + 9, 4, '0')), 2026, @ast + 9, 'resident', @r10, 'pwd', NULL, 'food', 'in_kind', 'barangay_inventory', NULL, 'Food assistance for an elderly widow living alone', NULL, NULL, 'given', 'Corazon D. Ramos', 'Self', NULL, '2026-11-05', NULL, @sec, @sec, '2026-11-05 09:30:00'),
(CONCAT('AST-2026-', LPAD(@ast + 10, 4, '0')), 2026, @ast + 10, 'resident', @r7, '', NULL, 'food', 'in_kind', 'barangay_inventory', NULL, 'Christmas food pack distribution', NULL, NULL, 'scheduled', 'Arnel G. Salvador', 'Self', NULL, '2026-12-05', 'Distribution at the Barangay Hall, 8:00 AM', @sec, @sec, '2026-11-28 15:00:00');

SET @s4  := (SELECT id FROM assistance_distributions WHERE ref_year = 2026 AND ref_seq = @ast + 4);
SET @s5  := (SELECT id FROM assistance_distributions WHERE ref_year = 2026 AND ref_seq = @ast + 5);
SET @s6  := (SELECT id FROM assistance_distributions WHERE ref_year = 2026 AND ref_seq = @ast + 6);
SET @s8  := (SELECT id FROM assistance_distributions WHERE ref_year = 2026 AND ref_seq = @ast + 8);
SET @s9  := (SELECT id FROM assistance_distributions WHERE ref_year = 2026 AND ref_seq = @ast + 9);
SET @s10 := (SELECT id FROM assistance_distributions WHERE ref_year = 2026 AND ref_seq = @ast + 10);

-- Items given (each one is deducted from Inventory with an 'issued' movement)
INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_rice, 'issued', -2, 148, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 4, 4, '0'))), 'Ricardo M. Agustin', @sec, '2026-09-23 09:30:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s4, @i_rice, 2, 'packs', LAST_INSERT_ID());
INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_sard, 'issued', -6, 394, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 4, 4, '0'))), 'Ricardo M. Agustin', @sec, '2026-09-23 09:30:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s4, @i_sard, 6, 'cans', LAST_INSERT_ID());

INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_rice, 'issued', -2, 146, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 5, 4, '0'))), 'Danilo R. Soriano', @sec, '2026-09-23 09:40:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s5, @i_rice, 2, 'packs', LAST_INSERT_ID());
INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_nood, 'issued', -6, 394, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 5, 4, '0'))), 'Danilo R. Soriano', @sec, '2026-09-23 09:40:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s5, @i_nood, 6, 'packs', LAST_INSERT_ID());

INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_rice, 'issued', -2, 144, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 6, 4, '0'))), 'Nestor B. Pagulayan', @sec, '2026-09-23 09:55:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s6, @i_rice, 2, 'packs', LAST_INSERT_ID());
INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_sard, 'issued', -6, 388, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 6, 4, '0'))), 'Nestor B. Pagulayan', @sec, '2026-09-23 09:55:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s6, @i_sard, 6, 'cans', LAST_INSERT_ID());

INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_hyg, 'issued', -1, 59, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 8, 4, '0'))), 'Rosalie G. Mariano', @sec, '2026-10-14 10:20:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s8, @i_hyg, 1, 'kits', LAST_INSERT_ID());
INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_nood, 'issued', -6, 388, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 8, 4, '0'))), 'Rosalie G. Mariano', @sec, '2026-10-14 10:20:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s8, @i_nood, 6, 'packs', LAST_INSERT_ID());

INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_rice, 'issued', -1, 143, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 9, 4, '0'))), 'Corazon D. Ramos', @sec, '2026-11-05 09:30:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s9, @i_rice, 1, 'packs', LAST_INSERT_ID());
INSERT INTO inventory_movements (item_id, movement_type, quantity_change, quantity_after, reason, recipient, performed_by, created_at) VALUES (@i_sard, 'issued', -4, 384, CONCAT('Relief and Assistance ', CONCAT('AST-2026-', LPAD(@ast + 9, 4, '0'))), 'Corazon D. Ramos', @sec, '2026-11-05 09:30:00');
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit, inventory_movement_id) VALUES (@s9, @i_sard, 4, 'cans', LAST_INSERT_ID());

-- Scheduled (not yet given): items are listed but not yet deducted from Inventory
INSERT INTO assistance_items (distribution_id, item_id, quantity, unit) VALUES
(@s10, @i_rice, 1, 'packs'),
(@s10, @i_nood, 5, 'packs');

-- ============================================================================================
-- PROJECTS
-- ============================================================================================
SET @p25 := (SELECT CAST(COALESCE(MAX(CAST(SUBSTRING(project_code, 10) AS UNSIGNED)), 0) AS UNSIGNED) FROM barangay_projects WHERE project_code LIKE 'PRJ-2025-%');
SET @p26 := (SELECT CAST(COALESCE(MAX(CAST(SUBSTRING(project_code, 10) AS UNSIGNED)), 0) AS UNSIGNED) FROM barangay_projects WHERE project_code LIKE 'PRJ-2026-%');

INSERT INTO barangay_projects (project_code, title, description, category, budget, status, start_date, target_end_date, completed_at, created_by, updated_by, created_at) VALUES
(CONCAT('PRJ-2025-', LPAD(@p25 + 1, 3, '0')), 'Concreting of Farm-to-Market Road, Purok 3 (250 meters)', 'Concreting of the 250-meter farm-to-market road connecting Purok 3 to the rice fields, funded by the 20% Development Fund.', 'Infrastructure', 1200000.00, 'completed', '2025-02-10', '2025-05-30', '2025-05-22', @sec, @sec, '2025-01-20 09:00:00'),
(CONCAT('PRJ-2025-', LPAD(@p25 + 2, 3, '0')), 'Installation of Solar Street Lights along the Main Road', 'Installation of 20 solar-powered street lights from Purok 1 to Purok 4 for the safety of residents at night.', 'Utilities', 350000.00, 'completed', '2025-08-04', '2025-09-30', '2025-09-26', @sec, @sec, '2025-07-15 10:00:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 1, 3, '0')), 'Repainting and Roof Repair of the Barangay Hall', 'Repainting of the Barangay Hall and replacement of rusted roof sheets.', 'Maintenance', 185000.00, 'completed', '2026-03-02', '2026-04-15', '2026-04-08', @sec, @sec, '2026-02-16 09:00:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 2, 3, '0')), 'Backyard Gardening Program: Vegetable Seedling Distribution', 'Distribution of vegetable seedlings (eggplant, tomato, pechay, okra) to 300 households to promote food security.', 'Agriculture', 45000.00, 'completed', '2026-06-15', '2026-06-30', '2026-06-27', @sec, @sec, '2026-05-25 14:00:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 3, 3, '0')), 'Livelihood Training: Kakanin (Rice Cake) Making', 'Three-day skills training for 30 women and out-of-school youth, in partnership with the Municipal Agriculture Office.', 'Livelihood', 60000.00, 'completed', '2026-07-08', '2026-07-10', '2026-07-10', @sec, @sec, '2026-06-20 10:30:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 4, 3, '0')), 'Tree Planting along the Creek, Purok 2', '500 bamboo and narra seedlings planted along the creek to reduce soil erosion and flooding.', 'Environment', 25000.00, 'completed', '2026-07-20', '2026-07-20', '2026-07-20', @sec, @sec, '2026-07-01 09:15:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 5, 3, '0')), 'Rehabilitation of the Drainage Canal, Purok 2', 'Desilting and concrete lining of 180 meters of drainage canal to prevent flooding in Purok 2.', 'Infrastructure', 480000.00, 'ongoing', '2026-08-25', '2026-12-15', NULL, @sec, @sec, '2026-08-10 08:30:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 6, 3, '0')), 'Installation of CCTV Cameras at Major Intersections', 'Eight CCTV cameras at the main road, the school and the Barangay Hall, monitored at the Tanod Outpost.', 'Peace & Order', 220000.00, 'ongoing', '2026-11-18', '2026-12-20', NULL, @sec, @sec, '2026-11-05 10:00:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 7, 3, '0')), 'Purchase of Additional Rescue Equipment for the BDRRM', 'Purchase of a second rescue boat, ropes and emergency lights. On hold while waiting for the release of the LGU grant.', 'Disaster Preparedness', 150000.00, 'suspended', '2026-10-01', '2026-12-31', NULL, @sec, @sec, '2026-09-28 09:45:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 8, 3, '0')), 'Repair of the Purok 4 Waiting Shed', 'Cancelled: the waiting shed will be rebuilt by the Municipal Engineering Office under its road widening project.', 'Infrastructure', 35000.00, 'cancelled', '2026-05-04', '2026-05-29', NULL, @sec, @sec, '2026-04-20 11:00:00'),
(CONCAT('PRJ-2026-', LPAD(@p26 + 9, 3, '0')), 'Construction of a Stage at the Covered Court', 'Concrete stage with ramp for barangay events, assemblies and programs.', 'Sports', 750000.00, 'planned', '2027-01-18', '2027-04-30', NULL, @sec, @sec, '2026-11-20 13:30:00');

-- ============================================================================================
-- DOCUMENTS (document requests)
-- ============================================================================================
INSERT INTO document_requests (resident_id, document_type, purpose, status, reference_code, requested_at, approved_at, released_at, approved_by) VALUES
(@r1,  'Barangay Clearance', 'Requirement for an employment application at a private company in Santiago City', 'released', 'DOC-2026-3A7F1C', '2026-10-06 08:42:00', '2026-10-06 10:15:00', '2026-10-06 14:30:00', @sec),
(@r7,  'Business Clearance', 'Renewal of the business permit of Salvador Sari-Sari Store', 'released', 'DOC-2026-8B2E40', '2026-10-07 08:15:00', '2026-10-07 09:20:00', '2026-10-07 09:45:00', @sec),
(@r9,  'Certificate of Residency', 'Requirement for opening a savings account at the bank', 'released', 'DOC-2026-C41D93', '2026-10-08 09:05:00', '2026-10-08 09:50:00', '2026-10-08 10:20:00', @sec),
(@r6,  'Certificate of Good Moral Character', 'Requirement for a scholarship application at Isabela State University', 'released', 'DOC-2026-5E9A06', '2026-10-09 10:30:00', '2026-10-09 11:40:00', '2026-10-09 13:35:00', @sec),
(@r10, 'Certificate of Residency', 'Requirement for a Senior Citizen ID application at the OSCA', 'released', 'DOC-2026-F07B28', '2026-11-05 08:30:00', '2026-11-05 08:55:00', '2026-11-05 09:25:00', @sec),
(@r3,  'Certificate of Indigency', 'Requirement for an educational assistance application at the MSWDO', 'released', 'DOC-2026-91C5E7', '2026-11-10 13:10:00', '2026-11-10 14:00:00', '2026-11-11 08:30:00', @sec),
(@r4,  'Certificate of Indigency', 'Requirement for an assistance application at the DSWD', 'approved', 'DOC-2026-2D68BA', '2026-11-24 09:40:00', '2026-11-24 13:15:00', NULL, @sec),
(@r11, 'Barangay Clearance', 'Requirement for a police clearance application', 'approved', 'DOC-2026-E3F4A1', '2026-11-26 10:05:00', '2026-11-26 14:20:00', NULL, @sec),
(@r8,  'Business Clearance', 'New business permit for a small eatery (Dumlao Carinderia)', 'pending', 'DOC-2026-7A10CF', '2026-11-28 15:30:00', NULL, NULL, NULL),
(@r12, 'Certificate of Residency', 'Requirement for the school enrollment of her child', 'pending', 'DOC-2026-B85D32', '2026-11-29 08:20:00', NULL, NULL, NULL),
(@r2,  'Certificate of Indigency', 'Requirement for a financial assistance application at the Municipal Hall', 'pending', 'DOC-2026-0C9E57', '2026-11-30 07:55:00', NULL, NULL, NULL),
(@r5,  'Barangay Clearance', 'Requirement for a motorcycle loan application', 'rejected', 'DOC-2026-6F3B84', '2026-11-12 10:00:00', NULL, NULL, @sec);

COMMIT;
