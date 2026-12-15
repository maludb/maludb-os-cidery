-- 031_stages_setup.sql — production stages become setup data a client can manage (Setup, Stages): add a
-- stage of their own, rename any stage, reorder them, and switch off the ones they do not use (a cidery that
-- buys juice has no use for "Fruit received" or "Press"). The sixteen stages of 007 are marked built in: their
-- codes are what batches, readings and the packaging screens refer to, so a built-in stage keeps its code and
-- cannot be deleted — it can be renamed, reordered and made inactive. An inactive stage is no longer offered
-- when a recipe or a spec chooses a stage; records that already name it keep it.
SET search_path = app, public;
BEGIN;

ALTER TABLE app.stages
    ADD COLUMN IF NOT EXISTS id         bigint GENERATED ALWAYS AS IDENTITY UNIQUE,
    ADD COLUMN IF NOT EXISTS is_builtin boolean NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS active     boolean NOT NULL DEFAULT true;

UPDATE app.stages SET is_builtin = true
 WHERE code IN ('fruit','press','juice','juice_blend','pitch','primary','rack','maturation','blend','back_sweeten',
                'carbonate','package','mash','boil','condition','barrel');

ALTER TABLE app.stages DROP CONSTRAINT IF EXISTS stages_code_check;
ALTER TABLE app.stages ADD CONSTRAINT stages_code_check CHECK (code ~ '^[a-z][a-z0-9_]{1,29}$');

COMMIT;
