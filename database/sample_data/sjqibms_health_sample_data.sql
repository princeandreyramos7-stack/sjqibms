-- Sample Health data (LOCAL TESTING ONLY). Import once.
-- Encoded by the Health Worker "Dine Dine Caronan Gammad" (Purok 1), so it shows under "My records".
-- Consultations, chronic care (hypertension / diabetes) and RHU referrals for Purok 1 residents.
START TRANSACTION;

SET @hw := (SELECT id FROM users WHERE role = 'health_worker' AND name = 'Dine Dine Caronan Gammad' LIMIT 1);
SET @hwname := 'Dine Dine Caronan Gammad';
SET @n := (SELECT CAST(COALESCE(MAX(CAST(SUBSTRING(record_no, 5) AS UNSIGNED)), 0) AS UNSIGNED) FROM health_records WHERE record_no REGEXP '^HLT-[0-9]+$');

SET @fever := (SELECT id FROM health_conditions WHERE name = 'Fever');
SET @urti  := (SELECT id FROM health_conditions WHERE name = 'Cough and Colds (URTI)');
SET @htn   := (SELECT id FROM health_conditions WHERE name = 'Hypertension');
SET @dm    := (SELECT id FROM health_conditions WHERE name = 'Diabetes Mellitus');
SET @age   := (SELECT id FROM health_conditions WHERE name = 'Diarrhea / Acute Gastroenteritis');
SET @mjp   := (SELECT id FROM health_conditions WHERE name = 'Muscle / Joint Pain');
SET @head  := (SELECT id FROM health_conditions WHERE name = 'Headache');
SET @skin  := (SELECT id FROM health_conditions WHERE name = 'Skin Infection / Wound');
SET @dengue:= (SELECT id FROM health_conditions WHERE name = 'Dengue (suspected)');
SET @tooth := (SELECT id FROM health_conditions WHERE name = 'Toothache');

-- Residents (Purok 1)
SET @jayson   := 11;  -- Jayson Vicente, 50
SET @marrieta := 12;  -- Marrieta Vicente, 50
SET @erlinda  := 16;  -- Erlinda Bautista, 71
SET @corazon  := 24;  -- Corazon Ramos, 78
SET @kristine := 20;  -- Kristine Joy Tumaliuan, 22
SET @jhon     := 13;  -- Jhon Lenard Vicente, 24
SET @ryco     := 9;   -- Ryco Gammad, 22
SET @jayel    := 4;   -- Jay el Lamag, 22

INSERT INTO health_records
 (record_no, resident_id, service, service_details, bp_systolic, bp_diastolic, weight_kg, height_cm, temperature_c, blood_sugar_mgdl,
  chief_complaint, findings, condition_id, health_worker, service_date, status, follow_up_date,
  referred_rhu, referral_reason, referral_status, referral_completed_on, referral_outcome, remarks, created_by, updated_by)
VALUES
 (CONCAT('HLT-', LPAD(@n+1, 4, '0')), @jayson, 'bp_monitoring', 'Monthly BP check', 150, 95, 78.50, 168.0, 36.6, NULL,
  'Occasional headache and nape pain', 'BP elevated. Advised low-salt diet and to continue Amlodipine.', @htn, @hwname, '2026-09-08', 'completed', NULL,
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+2, 4, '0')), @jayson, 'bp_monitoring', 'Monthly BP check', 142, 90, 77.80, 168.0, 36.5, NULL,
  NULL, 'BP slightly lower. Taking maintenance regularly.', @htn, @hwname, '2026-10-07', 'completed', NULL,
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+3, 4, '0')), @jayson, 'bp_monitoring', 'Monthly BP check', 138, 88, 77.20, 168.0, 36.4, NULL,
  NULL, 'BP improving. Return next month.', @htn, @hwname, '2026-11-05', 'follow_up', '2026-12-05',
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+4, 4, '0')), @corazon, 'blood_sugar_monitoring', 'FBS monitoring', 130, 80, 52.00, 150.0, 36.5, 168.0,
  'Frequent urination, easily tired', 'FBS high. Advised diet control; continue Metformin.', @dm, @hwname, '2026-10-14', 'completed', NULL,
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+5, 4, '0')), @corazon, 'blood_sugar_monitoring', 'FBS monitoring', 135, 85, 51.60, 150.0, 36.6, 212.0,
  'Numbness of feet, blurred vision', 'FBS very high with new symptoms. Referred to RHU for doctor evaluation.', @dm, @hwname, '2026-11-12', 'follow_up', '2026-11-26',
  1, 'Uncontrolled blood sugar with numbness and blurred vision', 'pending', NULL, NULL, 'Family informed. Daughter will accompany her to RHU.', @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+6, 4, '0')), @erlinda, 'bp_monitoring', 'Senior citizen BP check', 160, 100, 58.40, 152.0, 36.7, NULL,
  'Dizziness since yesterday', 'BP high. Referred to RHU same day.', @htn, @hwname, '2026-10-21', 'completed', NULL,
  1, 'BP 160/100 with dizziness', 'completed', '2026-10-22', 'Seen by RHU physician; maintenance changed to Losartan 50mg.', NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+7, 4, '0')), @erlinda, 'bp_monitoring', 'Senior citizen BP check', 140, 88, 58.10, 152.0, 36.5, NULL,
  NULL, 'BP controlled on Losartan.', @htn, @hwname, '2026-11-18', 'follow_up', '2026-12-16',
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+8, 4, '0')), @marrieta, 'check_up', NULL, 120, 80, 61.00, 155.0, 36.4, NULL,
  'Knee pain when walking', 'Mild swelling of right knee. Paracetamol given; advised warm compress.', @mjp, @hwname, '2026-10-02', 'completed', NULL,
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+9, 4, '0')), @kristine, 'check_up', NULL, 110, 70, 49.50, 156.0, 38.4, NULL,
  'Fever for 3 days, body pain, rashes', 'High fever with rashes. Suspected dengue; referred to RHU for CBC.', @dengue, @hwname, '2026-11-20', 'completed', NULL,
  1, 'Suspected dengue - needs CBC / platelet count', 'completed', '2026-11-20', 'CBC normal platelet count; viral fever. Home care advised.', NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+10, 4, '0')), @kristine, 'family_planning', 'Counseling', 108, 70, 49.80, 156.0, 36.5, NULL,
  NULL, 'Family planning counseling done.', NULL, @hwname, '2026-09-15', 'completed', NULL,
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+11, 4, '0')), @jhon, 'check_up', NULL, 118, 76, 65.00, 172.0, 37.9, NULL,
  'Cough and colds, sore throat', 'URTI. Advised fluids and rest; Paracetamol for fever.', @urti, @hwname, '2026-11-03', 'completed', NULL,
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+12, 4, '0')), @ryco, 'check_up', NULL, 120, 78, 63.20, 170.0, 36.6, NULL,
  'Wound on left foot from farm work', 'Wound cleaned and dressed. Return for dressing change.', @skin, @hwname, '2026-11-24', 'follow_up', '2026-11-27',
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+13, 4, '0')), @jayel, 'check_up', NULL, 116, 74, 60.00, 168.0, 37.2, NULL,
  'LBM since last night', 'Mild dehydration. ORS given; advised to increase fluids.', @age, @hwname, '2026-10-28', 'completed', NULL,
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+14, 4, '0')), @marrieta, 'check_up', NULL, 124, 82, 61.20, 155.0, 36.5, NULL,
  'Toothache', 'Decayed molar. Referred to RHU dentist.', @tooth, @hwname, '2026-11-26', 'completed', NULL,
  1, 'Tooth extraction', 'pending', NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+15, 4, '0')), @jayson, 'deworming', 'Adult deworming (Albendazole)', NULL, NULL, NULL, NULL, NULL, NULL,
  NULL, NULL, NULL, @hwname, '2026-12-03', 'scheduled', NULL,
  0, NULL, NULL, NULL, NULL, NULL, @hw, @hw),
 (CONCAT('HLT-', LPAD(@n+16, 4, '0')), @jhon, 'check_up', NULL, NULL, NULL, NULL, NULL, NULL, NULL,
  'Headache', NULL, @head, @hwname, '2026-11-10', 'cancelled', NULL,
  0, NULL, NULL, NULL, NULL, 'Did not come; feeling better per text.', @hw, @hw);

INSERT INTO health_chronic_cases (resident_id, condition_type, diagnosed_on, status, maintenance_medicines, is_serious, remarks, created_by, updated_by) VALUES
 (@jayson,  'hypertension', '2024-03-12', 'active', 'Amlodipine 5mg once a day', 0, 'Monthly BP check at the health station.', @hw, @hw),
 (@erlinda, 'hypertension', '2019-07-01', 'active', 'Losartan 50mg once a day', 1, 'Senior citizen; changed from Amlodipine after RHU visit (Oct 2026).', @hw, @hw),
 (@corazon, 'diabetes',     '2021-05-18', 'active', 'Metformin 500mg twice a day', 1, 'Uncontrolled FBS Nov 2026; referred to RHU.', @hw, @hw),
 (@corazon, 'hypertension', '2018-02-10', 'active', 'Losartan 50mg once a day', 0, NULL, @hw, @hw);

COMMIT;
