BEGIN;

ALTER TABLE components
    ADD COLUMN IF NOT EXISTS qty NUMERIC(18,4),
    ALTER COLUMN unit DROP NOT NULL,
    ALTER COLUMN unit_id DROP NOT NULL;

ALTER TABLE components ADD CONSTRAINT components_assembly_yes_no_check
    CHECK (assembly IS NULL OR assembly IN ('Yes', 'No')) NOT VALID;

ALTER TABLE bom_items
    ALTER COLUMN unit DROP NOT NULL,
    ALTER COLUMN unit_id DROP NOT NULL;

ALTER TABLE inventory_batches
    ALTER COLUMN unit DROP NOT NULL,
    ALTER COLUMN unit_id DROP NOT NULL;

ALTER TABLE material_inward
    ALTER COLUMN unit DROP NOT NULL,
    ALTER COLUMN unit_id DROP NOT NULL;

ALTER TABLE bom_import_lines
    ADD COLUMN IF NOT EXISTS assembly_correction_required BOOLEAN NOT NULL DEFAULT FALSE;

UPDATE bom_import_lines
SET assembly_correction_required = TRUE
WHERE assembly IS NULL OR btrim(assembly) = '' OR lower(btrim(assembly)) NOT IN ('yes','no');

COMMIT;
