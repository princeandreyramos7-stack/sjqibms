-- Inventory: each category says what kind of items it holds (2026-12-13).
--   The Add / Edit Item form no longer asks for the Type separately: it follows the category
--   (Supplies: Supply; Furniture, IT Equipment, Disaster Equipment, Vehicle: Equipment).
--   NULL = the category holds both kinds (Medical: medicines are supplies, a BP monitor is equipment),
--   so the form still asks for that category, and for any new category until its kind is set in
--   Inventory > Categories & Locations.
--   Existing items keep their own type; nothing else changes.
-- Run once. Requires inventory_categories (Inventory module).

ALTER TABLE inventory_categories
    ADD COLUMN item_type ENUM('equipment', 'supply') NULL DEFAULT NULL
        COMMENT 'Kind of items in this category; NULL = both (the item form asks)'
        AFTER name;

UPDATE inventory_categories SET item_type = 'supply' WHERE name = 'Supplies';
UPDATE inventory_categories SET item_type = 'equipment'
WHERE name IN ('Furniture', 'IT Equipment', 'Equipment', 'Disaster Equipment', 'Communication', 'Vehicle');
