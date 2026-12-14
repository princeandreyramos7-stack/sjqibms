-- Inventory: what each supply is given for in Relief & Assistance (2026-12-10).
--   On Give Assistance, the item list follows the Assistance category: the supplies marked for it come first (e.g. Food:
--   rice, noodles, canned goods), then the supplies not yet classified; supplies marked for another category or
--   "Not for assistance" (e.g. bond paper) are left out.
--   NULL = not yet classified (every existing item starts here, so nothing changes until it is set in Inventory).
--   Only supplies use it; equipment keeps NULL.

ALTER TABLE inventory_items
    ADD COLUMN assistance_use ENUM('food', 'educational', 'medical', 'hygiene', 'other', 'none') NULL DEFAULT NULL
        COMMENT 'Relief & Assistance category this supply is given for; none = not given as assistance; NULL = not yet classified'
        AFTER category_id;
