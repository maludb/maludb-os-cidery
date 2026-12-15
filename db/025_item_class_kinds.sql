-- 025_item_class_kinds.sql — an item class's kind says what the items are: ingredient, packaging,
-- in_process, product or other (it was material / finished). Kind product lists the items under
-- Inventory, Finished product; every other kind under Inventory, Materials. The kind of a built-in
-- class can now change: behaviour in PHP hangs on the built-in codes, never on the kind, so only
-- the code stays fixed.
SET search_path = app, public;
BEGIN;

CREATE OR REPLACE FUNCTION app.item_classes_guard_builtin() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.is_builtin THEN
            RAISE EXCEPTION 'built-in item class % cannot be deleted', OLD.code USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN OLD;
    END IF;
    IF OLD.is_builtin AND (NEW.code <> OLD.code OR NOT NEW.is_builtin) THEN
        RAISE EXCEPTION 'built-in item class %: the code cannot change', OLD.code USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NOT OLD.is_builtin THEN
        NEW.is_builtin := false;
    END IF;
    RETURN NEW;
END $$;

ALTER TABLE app.item_classes DROP CONSTRAINT item_classes_kind_check;

UPDATE app.item_classes SET kind = CASE
    WHEN kind = 'finished' THEN 'product'
    WHEN code IN ('fruit', 'juice', 'yeast', 'additive') THEN 'ingredient'
    WHEN code IN ('packaging', 'returnable_asset') THEN 'packaging'
    WHEN code = 'intermediate' THEN 'in_process'
    WHEN is_builtin THEN 'other'                    -- consumable, co_product
    WHEN recipe_ingredient THEN 'ingredient'        -- a client's own material type used in recipes
    ELSE 'other' END
 WHERE kind IN ('material', 'finished');   -- a second run changes nothing

ALTER TABLE app.item_classes ADD CONSTRAINT item_classes_kind_check
    CHECK (kind IN ('ingredient', 'packaging', 'in_process', 'product', 'other'));

COMMIT;
