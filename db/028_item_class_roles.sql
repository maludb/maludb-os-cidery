-- 028_item_class_roles.sql — consumable, co_product and returnable_asset stop being built-in, so a
-- client can delete them (while no item uses them) or change their code. What PHP asked of those
-- codes becomes two flags any class can carry: packaging_component offers the class's items on a
-- packaging configuration's bill of materials (it was packaging, consumable, returnable_asset);
-- co_product makes them press-run co-product outputs whose lots the dispositions screen lists
-- (it was co_product). The seven other built-in classes stay built in.
SET search_path = app, public;
BEGIN;

ALTER TABLE app.item_classes
    ADD COLUMN IF NOT EXISTS packaging_component boolean NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS co_product          boolean NOT NULL DEFAULT false;

-- The guard refuses to clear is_builtin, so it stands aside for this one statement.
ALTER TABLE app.item_classes DISABLE TRIGGER item_classes_guard;
UPDATE app.item_classes
   SET packaging_component = code IN ('packaging', 'consumable', 'returnable_asset'),
       co_product = (code = 'co_product'),
       is_builtin = is_builtin AND code NOT IN ('consumable', 'co_product', 'returnable_asset')
 WHERE is_builtin;                                   -- a second run changes nothing: the three are no longer built in
ALTER TABLE app.item_classes ENABLE TRIGGER item_classes_guard;

COMMIT;
