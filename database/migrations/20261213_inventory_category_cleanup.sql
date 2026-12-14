-- Inventory: a shorter Category list.
-- "Equipment" repeats the Type filter (Equipment / Supply), and two-way radios fit "Disaster Equipment" or
-- "IT Equipment", so "Equipment" and "Communication" are no longer offered. They are deactivated, not deleted
-- (same as the Deactivate button in Inventory > Categories & Locations): items that already use them keep them,
-- and they can be activated again there at any time. No table or column changes.
-- Safe to run more than once.

UPDATE inventory_categories
SET is_active = 0
WHERE name IN ('Equipment', 'Communication')
  AND is_active = 1;
