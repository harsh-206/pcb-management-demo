BEGIN;

-- Legacy unit columns remain nullable for historical compatibility.
-- New workflows do not expose or require unit-of-measure data.
ALTER TABLE components ALTER COLUMN unit DROP NOT NULL;
ALTER TABLE components ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE bom_items ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE material_inward ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE inventory_batches ALTER COLUMN unit DROP NOT NULL;
ALTER TABLE inventory_batches ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE material_outward ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE production_order_items ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE inward_item_details ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE finished_pcb_batches ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE pcb_dispatch_items ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE material_issue_items ALTER COLUMN unit_id DROP NOT NULL;
ALTER TABLE device_component_batch_usage ALTER COLUMN unit_id DROP NOT NULL;

-- The legacy finished-PCB source trigger also enforced unit equality.
DROP TRIGGER IF EXISTS finished_pcb_batch_source_check ON finished_pcb_batches;
DROP FUNCTION IF EXISTS validate_finished_pcb_batch_source();

-- Newly created models and versions are active by default.
ALTER TABLE pcb_models ALTER COLUMN is_active SET DEFAULT TRUE;
ALTER TABLE pcb_versions ALTER COLUMN status SET DEFAULT 'active';

CREATE INDEX IF NOT EXISTS pcb_serial_numbers_serial_status_idx
    ON pcb_serial_numbers(serial_number,status);

COMMIT;
