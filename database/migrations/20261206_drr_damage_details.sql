-- ============================================================================================
-- SJQIBMS — Damage assessment: measurable crop damage, livestock, costs and families affected
-- Additive only: no column is dropped and no record is deleted. Take a backup first, and select the SJQIBMS database in
-- phpMyAdmin (no USE statement: its name differs between localhost and the hosting server).
--
--  * families_affected: families affected in the assessed area (default 0).
--  * Rice and corn: hectares affected, hectares totally damaged (part of the affected hectares) and estimated value (₱).
--  * other_crops / other_crops_value: other crops (text) and their estimated value (₱).
--  * livestock_heads / livestock_value: livestock and poultry lost (heads) and estimated value (₱).
--  * roads_cost, bridges_cost, public_facilities_cost: estimated cost (₱) next to the existing descriptions.
--  * The old free-text `crops` is copied into `other_crops`. The `crops` column is kept (not dropped) but is no longer
--    shown or edited.
-- All new number columns default to 0, so existing assessments keep working and total correctly.
-- ============================================================================================

ALTER TABLE drr_damage_assessments
    ADD COLUMN families_affected INT UNSIGNED NOT NULL DEFAULT 0 AFTER assessed_on,
    ADD COLUMN rice_ha_affected DECIMAL(9,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER houses_total,
    ADD COLUMN rice_ha_damaged DECIMAL(9,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER rice_ha_affected,
    ADD COLUMN rice_value DECIMAL(14,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER rice_ha_damaged,
    ADD COLUMN corn_ha_affected DECIMAL(9,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER rice_value,
    ADD COLUMN corn_ha_damaged DECIMAL(9,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER corn_ha_affected,
    ADD COLUMN corn_value DECIMAL(14,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER corn_ha_damaged,
    ADD COLUMN other_crops VARCHAR(255) NULL DEFAULT NULL AFTER corn_value,
    ADD COLUMN other_crops_value DECIMAL(14,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER other_crops,
    ADD COLUMN livestock_heads INT UNSIGNED NOT NULL DEFAULT 0 AFTER other_crops_value,
    ADD COLUMN livestock_value DECIMAL(14,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER livestock_heads,
    ADD COLUMN roads_cost DECIMAL(14,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER roads,
    ADD COLUMN bridges_cost DECIMAL(14,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER bridges,
    ADD COLUMN public_facilities_cost DECIMAL(14,2) UNSIGNED NOT NULL DEFAULT 0.00 AFTER public_facilities;

UPDATE drr_damage_assessments
   SET other_crops = crops
 WHERE crops IS NOT NULL AND TRIM(crops) <> '' AND other_crops IS NULL;
