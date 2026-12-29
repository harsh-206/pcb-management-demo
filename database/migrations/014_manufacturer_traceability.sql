BEGIN;

ALTER TABLE production_orders
    ADD COLUMN IF NOT EXISTS manufacturer_name VARCHAR(200);

ALTER TABLE material_outward
    ADD COLUMN IF NOT EXISTS manufacturer_name VARCHAR(200);

ALTER TABLE finished_pcb_batches
    ADD COLUMN IF NOT EXISTS manufacturer_name VARCHAR(200);

CREATE INDEX IF NOT EXISTS production_orders_manufacturer_idx
    ON production_orders (manufacturer_name)
    WHERE manufacturer_name IS NOT NULL;
CREATE INDEX IF NOT EXISTS material_outward_manufacturer_idx
    ON material_outward (manufacturer_name)
    WHERE manufacturer_name IS NOT NULL;
CREATE INDEX IF NOT EXISTS finished_pcb_batches_manufacturer_idx
    ON finished_pcb_batches (manufacturer_name)
    WHERE manufacturer_name IS NOT NULL;

COMMIT;
