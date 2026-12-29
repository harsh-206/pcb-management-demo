ALTER TABLE material_inward
    ADD CONSTRAINT material_inward_id_component_supplier_unique
    UNIQUE (id, component_id, supplier_id);

ALTER TABLE inventory_batches
    ADD CONSTRAINT inventory_batches_inward_component_supplier_fkey
    FOREIGN KEY (inward_id, component_id, supplier_id)
    REFERENCES material_inward (id, component_id, supplier_id);

ALTER TABLE bom_revisions
    ADD CONSTRAINT bom_revisions_id_version_unique
    UNIQUE (id, pcb_version_id);

ALTER TABLE production_order_items
    ADD CONSTRAINT production_order_items_bom_version_fkey
    FOREIGN KEY (bom_revision_id, pcb_version_id)
    REFERENCES bom_revisions (id, pcb_version_id);

ALTER TABLE stock_movements
    ADD CONSTRAINT stock_movements_batch_component_fkey
    FOREIGN KEY (batch_id, component_id)
    REFERENCES inventory_batches (id, component_id);

CREATE FUNCTION validate_outward_allocation_batch_component() RETURNS TRIGGER AS $$
DECLARE
    outward_component_id BIGINT;
    batch_component_id BIGINT;
BEGIN
    SELECT component_id INTO outward_component_id
      FROM material_outward
     WHERE id = NEW.outward_id;
    SELECT component_id INTO batch_component_id
      FROM inventory_batches
     WHERE id = NEW.batch_id;

    IF outward_component_id IS NOT NULL
       AND batch_component_id IS NOT NULL
       AND outward_component_id <> batch_component_id THEN
        RAISE EXCEPTION 'Outward allocation batch component must match the outward request component'
            USING ERRCODE = '23514';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER outward_allocations_validate_batch_component
BEFORE INSERT OR UPDATE OF outward_id, batch_id ON outward_allocations
FOR EACH ROW EXECUTE FUNCTION validate_outward_allocation_batch_component();
