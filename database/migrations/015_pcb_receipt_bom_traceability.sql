BEGIN;

ALTER TABLE inward_item_details
    ADD COLUMN IF NOT EXISTS production_order_item_id BIGINT REFERENCES production_order_items(id),
    ADD COLUMN IF NOT EXISTS bom_revision_id BIGINT REFERENCES bom_revisions(id),
    ADD COLUMN IF NOT EXISTS manufacturer_name VARCHAR(200);

ALTER TABLE finished_pcb_batches
    ADD COLUMN IF NOT EXISTS bom_revision_id BIGINT REFERENCES bom_revisions(id);

CREATE INDEX IF NOT EXISTS inward_item_details_production_idx
    ON inward_item_details (production_order_item_id)
    WHERE production_order_item_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS inward_item_details_bom_idx
    ON inward_item_details (bom_revision_id)
    WHERE bom_revision_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS finished_pcb_batches_bom_idx
    ON finished_pcb_batches (bom_revision_id)
    WHERE bom_revision_id IS NOT NULL;

COMMIT;
