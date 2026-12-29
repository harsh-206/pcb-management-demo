BEGIN;

ALTER TABLE pcb_dispatch_register
    ADD COLUMN IF NOT EXISTS production_order_id BIGINT REFERENCES production_orders(id),
    ADD COLUMN IF NOT EXISTS manufacturer_name VARCHAR(200),
    ADD COLUMN IF NOT EXISTS invoice_number VARCHAR(100);

ALTER TABLE bom_revisions
    ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE;

CREATE INDEX IF NOT EXISTS pcb_dispatch_register_production_idx
    ON pcb_dispatch_register(production_order_id)
    WHERE production_order_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS bom_revisions_active_idx
    ON bom_revisions(pcb_version_id,is_active,revision_number DESC);

COMMIT;
