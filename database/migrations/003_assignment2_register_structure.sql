CREATE TABLE customers (
    id BIGSERIAL PRIMARY KEY,
    customer_code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    contact_person VARCHAR(150),
    phone VARCHAR(50),
    email VARCHAR(254),
    address TEXT,
    gst_number VARCHAR(30),
    status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'inactive')),
    notes TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX customers_name_idx ON customers (name);
CREATE INDEX customers_status_idx ON customers (status);

CREATE TABLE units_of_measure (
    id BIGSERIAL PRIMARY KEY,
    unit_code VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(100) NOT NULL,
    symbol VARCHAR(40),
    decimal_places SMALLINT NOT NULL DEFAULT 4 CHECK (decimal_places BETWEEN 0 AND 8),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO units_of_measure (unit_code, name, symbol, created_by)
SELECT normalized.unit_code, MIN(normalized.unit_name), MIN(normalized.unit_name), admin.id
FROM (
    SELECT UPPER(BTRIM(unit)) AS unit_code, BTRIM(unit) AS unit_name FROM components WHERE BTRIM(unit) <> ''
    UNION ALL SELECT UPPER(BTRIM(unit)), BTRIM(unit) FROM bom_items WHERE BTRIM(unit) <> ''
    UNION ALL SELECT UPPER(BTRIM(unit)), BTRIM(unit) FROM material_inward WHERE BTRIM(unit) <> ''
    UNION ALL SELECT UPPER(BTRIM(unit)), BTRIM(unit) FROM inventory_batches WHERE BTRIM(unit) <> ''
) AS normalized
CROSS JOIN LATERAL (SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1) AS admin
GROUP BY normalized.unit_code, admin.id
ON CONFLICT (unit_code) DO NOTHING;

ALTER TABLE components ADD COLUMN unit_id BIGINT REFERENCES units_of_measure(id);
ALTER TABLE bom_items ADD COLUMN unit_id BIGINT REFERENCES units_of_measure(id);
ALTER TABLE material_inward ADD COLUMN unit_id BIGINT REFERENCES units_of_measure(id);
ALTER TABLE inventory_batches ADD COLUMN unit_id BIGINT REFERENCES units_of_measure(id);
ALTER TABLE material_outward ADD COLUMN unit VARCHAR(40);
ALTER TABLE material_outward ADD COLUMN unit_id BIGINT REFERENCES units_of_measure(id);

UPDATE components c SET unit_id = u.id FROM units_of_measure u WHERE UPPER(BTRIM(c.unit)) = u.unit_code AND c.unit_id IS NULL;
UPDATE bom_items b SET unit_id = u.id FROM units_of_measure u WHERE UPPER(BTRIM(b.unit)) = u.unit_code AND b.unit_id IS NULL;
UPDATE material_inward i SET unit_id = u.id FROM units_of_measure u WHERE UPPER(BTRIM(i.unit)) = u.unit_code AND i.unit_id IS NULL;
UPDATE inventory_batches b SET unit_id = u.id FROM units_of_measure u WHERE UPPER(BTRIM(b.unit)) = u.unit_code AND b.unit_id IS NULL;
UPDATE material_outward o SET unit = c.unit FROM components c WHERE c.id = o.component_id AND o.unit IS NULL;
UPDATE material_outward o SET unit_id = u.id FROM units_of_measure u WHERE UPPER(BTRIM(o.unit)) = u.unit_code AND o.unit_id IS NULL;
CREATE INDEX components_unit_id_idx ON components (unit_id);
CREATE INDEX bom_items_unit_id_idx ON bom_items (unit_id);
CREATE INDEX material_inward_unit_id_idx ON material_inward (unit_id);
CREATE INDEX inventory_batches_unit_id_idx ON inventory_batches (unit_id);
CREATE INDEX material_outward_unit_id_idx ON material_outward (unit_id);

CREATE TABLE bom_masters (
    id BIGSERIAL PRIMARY KEY,
    pcb_version_id BIGINT NOT NULL UNIQUE REFERENCES pcb_versions(id),
    status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'inactive')),
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
INSERT INTO bom_masters (pcb_version_id, created_by)
SELECT v.id, admin.id
FROM pcb_versions v
CROSS JOIN LATERAL (SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1) AS admin
ON CONFLICT (pcb_version_id) DO NOTHING;

ALTER TABLE bom_revisions ADD COLUMN bom_master_id BIGINT REFERENCES bom_masters(id);
UPDATE bom_revisions r SET bom_master_id = m.id FROM bom_masters m WHERE m.pcb_version_id = r.pcb_version_id AND r.bom_master_id IS NULL;
ALTER TABLE bom_revisions ALTER COLUMN bom_master_id SET NOT NULL;
CREATE INDEX bom_revisions_master_idx ON bom_revisions (bom_master_id, revision_number DESC);

CREATE FUNCTION assign_bom_master_to_revision() RETURNS TRIGGER AS $$
BEGIN
    IF NEW.bom_master_id IS NULL THEN
        INSERT INTO bom_masters (pcb_version_id, created_by)
        VALUES (NEW.pcb_version_id, NEW.created_by)
        ON CONFLICT (pcb_version_id) DO UPDATE SET pcb_version_id = EXCLUDED.pcb_version_id
        RETURNING id INTO NEW.bom_master_id;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER bom_revisions_assign_master
BEFORE INSERT OR UPDATE OF pcb_version_id ON bom_revisions
FOR EACH ROW EXECUTE FUNCTION assign_bom_master_to_revision();

CREATE TABLE bom_revision_history (
    id BIGSERIAL PRIMARY KEY,
    bom_revision_id BIGINT NOT NULL REFERENCES bom_revisions(id),
    event_type VARCHAR(40) NOT NULL,
    old_status VARCHAR(20),
    new_status VARCHAR(20),
    detail JSONB NOT NULL DEFAULT '{}'::JSONB,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX bom_revision_history_revision_idx ON bom_revision_history (bom_revision_id, created_at DESC, id DESC);
INSERT INTO bom_revision_history (bom_revision_id, event_type, old_status, new_status, detail, changed_by, created_at)
SELECT id, 'revision_recorded', NULL, status, jsonb_build_object('revision_number', revision_number, 'effective_date', effective_date), created_by, created_at
FROM bom_revisions;

CREATE TABLE pcb_inward_register (
    id BIGSERIAL PRIMARY KEY,
    reference_number VARCHAR(64) NOT NULL UNIQUE,
    received_date DATE NOT NULL,
    supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
    invoice_number VARCHAR(100),
    challan_number VARCHAR(100),
    status VARCHAR(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'rejected')),
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    submitted_at TIMESTAMPTZ,
    approved_by BIGINT REFERENCES users(id),
    approved_at TIMESTAMPTZ,
    rejection_reason TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (status <> 'rejected' OR (rejection_reason IS NOT NULL AND length(trim(rejection_reason)) > 0))
);
CREATE INDEX pcb_inward_status_idx ON pcb_inward_register (status, received_date DESC, id DESC);
CREATE INDEX pcb_inward_supplier_idx ON pcb_inward_register (supplier_id, received_date DESC);

CREATE TABLE inward_item_details (
    id BIGSERIAL PRIMARY KEY,
    component_inward_id BIGINT REFERENCES material_inward(id),
    pcb_inward_id BIGINT REFERENCES pcb_inward_register(id),
    legacy_source BOOLEAN NOT NULL DEFAULT FALSE,
    item_type VARCHAR(20) NOT NULL CHECK (item_type IN ('component', 'finished_pcb')),
    component_id BIGINT REFERENCES components(id),
    pcb_version_id BIGINT REFERENCES pcb_versions(id),
    compatible_pcb_version_id BIGINT REFERENCES pcb_versions(id),
    batch_number VARCHAR(120),
    quantity_received NUMERIC(18,4) NOT NULL CHECK (quantity_received > 0),
    accepted_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (accepted_quantity >= 0),
    rejected_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (rejected_quantity >= 0),
    unit_id BIGINT REFERENCES units_of_measure(id),
    storage_location_id BIGINT REFERENCES storage_locations(id),
    inspection_status VARCHAR(30) NOT NULL DEFAULT 'pending' CHECK (inspection_status IN ('pending', 'accepted', 'partially_accepted', 'rejected')),
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK ((component_inward_id IS NOT NULL AND pcb_inward_id IS NULL AND item_type = 'component' AND component_id IS NOT NULL AND pcb_version_id IS NULL)
        OR (component_inward_id IS NULL AND pcb_inward_id IS NOT NULL AND item_type = 'finished_pcb' AND component_id IS NULL AND pcb_version_id IS NOT NULL AND compatible_pcb_version_id IS NULL)),
    CHECK (accepted_quantity + rejected_quantity <= quantity_received)
);
CREATE INDEX inward_items_component_register_idx ON inward_item_details (component_inward_id, id) WHERE component_inward_id IS NOT NULL;
CREATE INDEX inward_items_pcb_register_idx ON inward_item_details (pcb_inward_id, id) WHERE pcb_inward_id IS NOT NULL;
CREATE INDEX inward_items_component_idx ON inward_item_details (component_id, pcb_version_id);
CREATE UNIQUE INDEX inward_items_legacy_register_unique ON inward_item_details (component_inward_id) WHERE legacy_source;

INSERT INTO inward_item_details (
    component_inward_id, legacy_source, item_type, component_id, compatible_pcb_version_id, batch_number,
    quantity_received, accepted_quantity, rejected_quantity, unit_id, storage_location_id,
    inspection_status, remarks, created_by, created_at, updated_at
)
SELECT i.id, TRUE, 'component', i.component_id, i.pcb_version_id, i.supplier_lot_number,
       i.quantity_received, i.accepted_quantity, i.rejected_quantity, i.unit_id, i.storage_location_id,
       i.inspection_status, i.remarks, i.created_by, i.created_at, i.updated_at
FROM material_inward i;

CREATE FUNCTION sync_legacy_component_inward_item() RETURNS TRIGGER AS $$
BEGIN
    INSERT INTO inward_item_details (
        component_inward_id, legacy_source, item_type, component_id, compatible_pcb_version_id, batch_number,
        quantity_received, accepted_quantity, rejected_quantity, unit_id, storage_location_id,
        inspection_status, remarks, created_by
    ) VALUES (
        NEW.id, TRUE, 'component', NEW.component_id, NEW.pcb_version_id, NEW.supplier_lot_number,
        NEW.quantity_received, NEW.accepted_quantity, NEW.rejected_quantity, NEW.unit_id, NEW.storage_location_id,
        NEW.inspection_status, NEW.remarks, NEW.created_by
    )
    ON CONFLICT (component_inward_id) WHERE legacy_source DO UPDATE SET
        component_id = EXCLUDED.component_id,
        compatible_pcb_version_id = EXCLUDED.compatible_pcb_version_id,
        batch_number = EXCLUDED.batch_number,
        quantity_received = EXCLUDED.quantity_received,
        accepted_quantity = EXCLUDED.accepted_quantity,
        rejected_quantity = EXCLUDED.rejected_quantity,
        unit_id = EXCLUDED.unit_id,
        storage_location_id = EXCLUDED.storage_location_id,
        inspection_status = EXCLUDED.inspection_status,
        remarks = EXCLUDED.remarks,
        updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER material_inward_sync_legacy_item
AFTER INSERT OR UPDATE OF component_id, pcb_version_id, supplier_lot_number, quantity_received, accepted_quantity, rejected_quantity, unit_id, storage_location_id, inspection_status, remarks
ON material_inward FOR EACH ROW EXECUTE FUNCTION sync_legacy_component_inward_item();

ALTER TABLE inward_history ALTER COLUMN inward_id DROP NOT NULL;
ALTER TABLE inward_history ADD COLUMN pcb_inward_id BIGINT REFERENCES pcb_inward_register(id);
ALTER TABLE inward_history ADD CONSTRAINT inward_history_register_check
    CHECK ((inward_id IS NOT NULL AND pcb_inward_id IS NULL) OR (inward_id IS NULL AND pcb_inward_id IS NOT NULL));
CREATE INDEX inward_history_pcb_inward_idx ON inward_history (pcb_inward_id, created_at DESC, id DESC) WHERE pcb_inward_id IS NOT NULL;
