CREATE TABLE production_orders (
    id BIGSERIAL PRIMARY KEY,
    order_number VARCHAR(80) NOT NULL UNIQUE,
    status VARCHAR(24) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'rejected', 'in_progress', 'completed', 'cancelled')),
    planned_start_date DATE,
    planned_completion_date DATE,
    actual_start_at TIMESTAMPTZ,
    actual_completion_at TIMESTAMPTZ,
    purpose TEXT,
    notes TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    approved_by BIGINT REFERENCES users(id),
    approved_at TIMESTAMPTZ,
    rejection_reason TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (planned_completion_date IS NULL OR planned_start_date IS NULL OR planned_completion_date >= planned_start_date),
    CHECK (status <> 'rejected' OR (rejection_reason IS NOT NULL AND length(trim(rejection_reason)) > 0))
);
CREATE INDEX production_orders_status_idx ON production_orders (status, planned_start_date);

CREATE TABLE production_order_items (
    id BIGSERIAL PRIMARY KEY,
    production_order_id BIGINT NOT NULL REFERENCES production_orders(id),
    line_number INTEGER NOT NULL CHECK (line_number > 0),
    pcb_version_id BIGINT NOT NULL REFERENCES pcb_versions(id),
    bom_revision_id BIGINT REFERENCES bom_revisions(id),
    quantity_planned NUMERIC(18,4) NOT NULL CHECK (quantity_planned > 0),
    quantity_completed NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_completed >= 0),
    unit_id BIGINT REFERENCES units_of_measure(id),
    status VARCHAR(20) NOT NULL DEFAULT 'planned' CHECK (status IN ('planned', 'in_progress', 'completed', 'cancelled')),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (production_order_id, line_number),
    CHECK (quantity_completed <= quantity_planned)
);
CREATE INDEX production_order_items_version_idx ON production_order_items (pcb_version_id, status);

ALTER TABLE material_outward ADD COLUMN production_order_id BIGINT REFERENCES production_orders(id);
CREATE INDEX material_outward_production_order_idx ON material_outward (production_order_id) WHERE production_order_id IS NOT NULL;
ALTER TABLE material_outward ADD CONSTRAINT material_outward_rejection_reason_check
    CHECK (status <> 'rejected' OR (decision_note IS NOT NULL AND length(trim(decision_note)) > 0)) NOT VALID;

CREATE TABLE finished_pcb_batches (
    id BIGSERIAL PRIMARY KEY,
    batch_number VARCHAR(120) NOT NULL UNIQUE,
    source_type VARCHAR(20) NOT NULL CHECK (source_type IN ('supplier', 'manufactured')),
    pcb_version_id BIGINT NOT NULL REFERENCES pcb_versions(id),
    supplier_id BIGINT REFERENCES suppliers(id),
    pcb_inward_item_id BIGINT UNIQUE REFERENCES inward_item_details(id),
    production_order_item_id BIGINT REFERENCES production_order_items(id),
    received_date DATE NOT NULL,
    quantity_accepted NUMERIC(18,4) NOT NULL CHECK (quantity_accepted > 0),
    available_quantity NUMERIC(18,4) NOT NULL CHECK (available_quantity >= 0),
    reserved_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (reserved_quantity >= 0),
    issued_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (issued_quantity >= 0),
    rejected_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (rejected_quantity >= 0),
    unit_id BIGINT NOT NULL REFERENCES units_of_measure(id),
    has_individual_serials BOOLEAN NOT NULL DEFAULT FALSE,
    storage_location_id BIGINT REFERENCES storage_locations(id),
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id, pcb_version_id),
    UNIQUE (id, source_type),
    CHECK (available_quantity + reserved_quantity + issued_quantity = quantity_accepted),
    CHECK ((source_type = 'supplier' AND supplier_id IS NOT NULL AND pcb_inward_item_id IS NOT NULL AND production_order_item_id IS NULL)
        OR (source_type = 'manufactured' AND supplier_id IS NULL AND pcb_inward_item_id IS NULL AND production_order_item_id IS NOT NULL))
);
CREATE INDEX finished_pcb_batches_fifo_idx ON finished_pcb_batches (pcb_version_id, received_date, id) WHERE available_quantity > 0;
CREATE INDEX finished_pcb_batches_supplier_idx ON finished_pcb_batches (supplier_id, received_date DESC) WHERE supplier_id IS NOT NULL;
CREATE INDEX finished_pcb_batches_production_idx ON finished_pcb_batches (production_order_item_id) WHERE production_order_item_id IS NOT NULL;

CREATE FUNCTION validate_finished_pcb_batch_source() RETURNS TRIGGER AS $$
DECLARE
    source_version BIGINT;
    source_unit BIGINT;
    source_status VARCHAR(24);
    source_item_type VARCHAR(20);
BEGIN
    IF NEW.source_type = 'supplier' THEN
        SELECT d.pcb_version_id, d.unit_id, d.item_type, r.status
          INTO source_version, source_unit, source_item_type, source_status
          FROM inward_item_details d
          JOIN pcb_inward_register r ON r.id = d.pcb_inward_id
         WHERE d.id = NEW.pcb_inward_item_id;
        IF source_item_type IS DISTINCT FROM 'finished_pcb' OR source_status IS DISTINCT FROM 'approved' THEN
            RAISE EXCEPTION 'Supplier finished PCB stock must originate from an approved PCB inward item';
        END IF;
    ELSE
        SELECT i.pcb_version_id, i.unit_id, o.status
          INTO source_version, source_unit, source_status
          FROM production_order_items i
          JOIN production_orders o ON o.id = i.production_order_id
         WHERE i.id = NEW.production_order_item_id;
        IF source_status IS DISTINCT FROM 'approved' AND source_status IS DISTINCT FROM 'in_progress' AND source_status IS DISTINCT FROM 'completed' THEN
            RAISE EXCEPTION 'Manufactured PCB stock must originate from an approved production order';
        END IF;
    END IF;
    IF source_version IS DISTINCT FROM NEW.pcb_version_id THEN
        RAISE EXCEPTION 'Finished PCB batch version does not match its source';
    END IF;
    IF source_unit IS NOT NULL AND source_unit IS DISTINCT FROM NEW.unit_id THEN
        RAISE EXCEPTION 'Finished PCB batch unit does not match its source';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER finished_pcb_batch_source_check
BEFORE INSERT OR UPDATE OF source_type, pcb_version_id, pcb_inward_item_id, production_order_item_id, unit_id
ON finished_pcb_batches FOR EACH ROW EXECUTE FUNCTION validate_finished_pcb_batch_source();

CREATE TABLE pcb_serial_numbers (
    id BIGSERIAL PRIMARY KEY,
    serial_number VARCHAR(160) NOT NULL UNIQUE,
    finished_pcb_batch_id BIGINT NOT NULL REFERENCES finished_pcb_batches(id),
    status VARCHAR(20) NOT NULL DEFAULT 'available' CHECK (status IN ('available', 'reserved', 'dispatched', 'rejected', 'scrapped')),
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id, finished_pcb_batch_id)
);
CREATE INDEX pcb_serial_numbers_batch_status_idx ON pcb_serial_numbers (finished_pcb_batch_id, status);

CREATE TABLE finished_pcb_stock_movements (
    id BIGSERIAL PRIMARY KEY,
    finished_pcb_batch_id BIGINT NOT NULL REFERENCES finished_pcb_batches(id),
    movement_type VARCHAR(32) NOT NULL CHECK (movement_type IN ('pcb_inward', 'manufactured', 'dispatch', 'transfer', 'adjustment', 'reversal')),
    quantity NUMERIC(18,4) NOT NULL CHECK (quantity > 0),
    reference_type VARCHAR(40) NOT NULL,
    reference_id BIGINT NOT NULL,
    from_location_id BIGINT REFERENCES storage_locations(id),
    to_location_id BIGINT REFERENCES storage_locations(id),
    reason TEXT,
    performed_by BIGINT NOT NULL REFERENCES users(id),
    approved_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX finished_pcb_movements_batch_idx ON finished_pcb_stock_movements (finished_pcb_batch_id, created_at DESC, id DESC);
CREATE INDEX finished_pcb_movements_reference_idx ON finished_pcb_stock_movements (reference_type, reference_id);

CREATE TABLE stock_adjustment_register (
    id BIGSERIAL PRIMARY KEY,
    adjustment_reference VARCHAR(80) NOT NULL UNIQUE,
    component_batch_id BIGINT REFERENCES inventory_batches(id),
    finished_pcb_batch_id BIGINT REFERENCES finished_pcb_batches(id),
    quantity_delta NUMERIC(18,4) NOT NULL CHECK (quantity_delta <> 0),
    reason TEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted', 'approved', 'rejected')),
    created_by BIGINT NOT NULL REFERENCES users(id),
    approved_by BIGINT REFERENCES users(id),
    approved_at TIMESTAMPTZ,
    rejection_reason TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK ((component_batch_id IS NOT NULL AND finished_pcb_batch_id IS NULL) OR (component_batch_id IS NULL AND finished_pcb_batch_id IS NOT NULL)),
    CHECK (status <> 'rejected' OR (rejection_reason IS NOT NULL AND length(trim(rejection_reason)) > 0)),
    CHECK (status <> 'approved' OR (approved_by IS NOT NULL AND approved_at IS NOT NULL))
);
CREATE INDEX stock_adjustment_status_idx ON stock_adjustment_register (status, created_at DESC);

CREATE TABLE stock_transfer_register (
    id BIGSERIAL PRIMARY KEY,
    transfer_reference VARCHAR(80) NOT NULL UNIQUE,
    component_batch_id BIGINT REFERENCES inventory_batches(id),
    finished_pcb_batch_id BIGINT REFERENCES finished_pcb_batches(id),
    from_location_id BIGINT NOT NULL REFERENCES storage_locations(id),
    to_location_id BIGINT NOT NULL REFERENCES storage_locations(id),
    quantity NUMERIC(18,4) NOT NULL CHECK (quantity > 0),
    status VARCHAR(20) NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted', 'approved', 'rejected')),
    reason TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    approved_by BIGINT REFERENCES users(id),
    approved_at TIMESTAMPTZ,
    rejection_reason TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK ((component_batch_id IS NOT NULL AND finished_pcb_batch_id IS NULL) OR (component_batch_id IS NULL AND finished_pcb_batch_id IS NOT NULL)),
    CHECK (from_location_id <> to_location_id),
    CHECK (status <> 'rejected' OR (rejection_reason IS NOT NULL AND length(trim(rejection_reason)) > 0)),
    CHECK (status <> 'approved' OR (approved_by IS NOT NULL AND approved_at IS NOT NULL))
);
CREATE INDEX stock_transfer_status_idx ON stock_transfer_register (status, created_at DESC);
CREATE INDEX stock_transfer_batch_idx ON stock_transfer_register (component_batch_id, finished_pcb_batch_id);

CREATE TABLE material_issue_items (
    id BIGSERIAL PRIMARY KEY,
    material_outward_id BIGINT NOT NULL REFERENCES material_outward(id),
    legacy_source BOOLEAN NOT NULL DEFAULT FALSE,
    production_order_item_id BIGINT REFERENCES production_order_items(id),
    component_id BIGINT NOT NULL REFERENCES components(id),
    quantity_requested NUMERIC(18,4) NOT NULL CHECK (quantity_requested > 0),
    quantity_issued NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_issued >= 0),
    unit_id BIGINT REFERENCES units_of_measure(id),
    status VARCHAR(20) NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted', 'approved', 'rejected')),
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (quantity_issued <= quantity_requested)
);
CREATE UNIQUE INDEX material_issue_items_legacy_unique ON material_issue_items (material_outward_id) WHERE legacy_source;
CREATE UNIQUE INDEX material_issue_items_component_unique ON material_issue_items (material_outward_id, component_id) WHERE NOT legacy_source;
CREATE INDEX material_issue_items_order_idx ON material_issue_items (production_order_item_id) WHERE production_order_item_id IS NOT NULL;

INSERT INTO material_issue_items (material_outward_id, legacy_source, component_id, quantity_requested, quantity_issued, unit_id, status, created_by, created_at, updated_at)
SELECT o.id, TRUE, o.component_id, o.quantity_requested, o.quantity_issued, o.unit_id, o.status, o.requested_by, o.created_at, o.updated_at
FROM material_outward o;

CREATE FUNCTION sync_legacy_material_issue_item() RETURNS TRIGGER AS $$
DECLARE
    resolved_unit_id BIGINT;
BEGIN
    SELECT COALESCE(NEW.unit_id, c.unit_id) INTO resolved_unit_id FROM components c WHERE c.id = NEW.component_id;
    INSERT INTO material_issue_items (material_outward_id, legacy_source, component_id, quantity_requested, quantity_issued, unit_id, status, created_by)
    VALUES (NEW.id, TRUE, NEW.component_id, NEW.quantity_requested, NEW.quantity_issued, resolved_unit_id, NEW.status, NEW.requested_by)
    ON CONFLICT (material_outward_id) WHERE legacy_source DO UPDATE SET
        component_id = EXCLUDED.component_id,
        quantity_requested = EXCLUDED.quantity_requested,
        quantity_issued = EXCLUDED.quantity_issued,
        unit_id = EXCLUDED.unit_id,
        status = EXCLUDED.status,
        updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER material_outward_sync_legacy_item
AFTER INSERT OR UPDATE OF component_id, quantity_requested, quantity_issued, unit_id, status
ON material_outward FOR EACH ROW EXECUTE FUNCTION sync_legacy_material_issue_item();

ALTER TABLE outward_allocations ADD COLUMN material_issue_item_id BIGINT REFERENCES material_issue_items(id);
UPDATE outward_allocations a SET material_issue_item_id = i.id
FROM material_issue_items i
WHERE i.material_outward_id = a.outward_id AND i.legacy_source AND a.material_issue_item_id IS NULL;
CREATE INDEX outward_allocations_issue_item_idx ON outward_allocations (material_issue_item_id, batch_id) WHERE material_issue_item_id IS NOT NULL;

CREATE FUNCTION assign_legacy_issue_item_to_allocation() RETURNS TRIGGER AS $$
BEGIN
    IF NEW.material_issue_item_id IS NULL THEN
        SELECT id INTO NEW.material_issue_item_id FROM material_issue_items
         WHERE material_outward_id = NEW.outward_id AND legacy_source;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER outward_allocations_assign_issue_item
BEFORE INSERT OR UPDATE OF outward_id ON outward_allocations
FOR EACH ROW EXECUTE FUNCTION assign_legacy_issue_item_to_allocation();

CREATE TABLE pcb_dispatch_register (
    id BIGSERIAL PRIMARY KEY,
    dispatch_reference VARCHAR(80) NOT NULL UNIQUE,
    dispatch_date DATE NOT NULL,
    customer_id BIGINT NOT NULL REFERENCES customers(id),
    status VARCHAR(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'rejected', 'dispatched')),
    purpose TEXT,
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    approved_by BIGINT REFERENCES users(id),
    approved_at TIMESTAMPTZ,
    rejection_reason TEXT,
    dispatched_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (status <> 'rejected' OR (rejection_reason IS NOT NULL AND length(trim(rejection_reason)) > 0)),
    CHECK (status NOT IN ('approved', 'dispatched') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL))
);
CREATE INDEX pcb_dispatch_status_idx ON pcb_dispatch_register (status, dispatch_date DESC, id DESC);
CREATE INDEX pcb_dispatch_customer_idx ON pcb_dispatch_register (customer_id, dispatch_date DESC);

CREATE TABLE pcb_dispatch_items (
    id BIGSERIAL PRIMARY KEY,
    pcb_dispatch_id BIGINT NOT NULL REFERENCES pcb_dispatch_register(id),
    finished_pcb_batch_id BIGINT NOT NULL,
    pcb_version_id BIGINT NOT NULL,
    quantity NUMERIC(18,4) NOT NULL CHECK (quantity > 0),
    unit_id BIGINT NOT NULL REFERENCES units_of_measure(id),
    remarks TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (finished_pcb_batch_id, pcb_version_id) REFERENCES finished_pcb_batches(id, pcb_version_id),
    UNIQUE (id, finished_pcb_batch_id),
    UNIQUE (pcb_dispatch_id, finished_pcb_batch_id)
);
CREATE INDEX pcb_dispatch_items_batch_idx ON pcb_dispatch_items (finished_pcb_batch_id, pcb_version_id);

CREATE TABLE dispatch_serial_number_details (
    id BIGSERIAL PRIMARY KEY,
    pcb_dispatch_item_id BIGINT NOT NULL,
    finished_pcb_batch_id BIGINT NOT NULL,
    pcb_serial_number_id BIGINT NOT NULL,
    added_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (pcb_dispatch_item_id, finished_pcb_batch_id) REFERENCES pcb_dispatch_items(id, finished_pcb_batch_id),
    FOREIGN KEY (pcb_serial_number_id, finished_pcb_batch_id) REFERENCES pcb_serial_numbers(id, finished_pcb_batch_id),
    UNIQUE (pcb_serial_number_id),
    UNIQUE (pcb_dispatch_item_id, pcb_serial_number_id)
);
CREATE INDEX dispatch_serial_item_idx ON dispatch_serial_number_details (pcb_dispatch_item_id);

CREATE TABLE pcb_dispatch_history (
    id BIGSERIAL PRIMARY KEY,
    pcb_dispatch_id BIGINT NOT NULL REFERENCES pcb_dispatch_register(id),
    event_type VARCHAR(32) NOT NULL,
    old_status VARCHAR(20),
    new_status VARCHAR(20),
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX pcb_dispatch_history_idx ON pcb_dispatch_history (pcb_dispatch_id, created_at DESC, id DESC);

CREATE TABLE rejected_pcb_register (
    id BIGSERIAL PRIMARY KEY,
    rejection_reference VARCHAR(80) NOT NULL UNIQUE,
    pcb_version_id BIGINT NOT NULL REFERENCES pcb_versions(id),
    supplier_id BIGINT REFERENCES suppliers(id),
    pcb_inward_item_id BIGINT REFERENCES inward_item_details(id),
    finished_pcb_batch_id BIGINT REFERENCES finished_pcb_batches(id),
    pcb_serial_number_id BIGINT REFERENCES pcb_serial_numbers(id),
    rejected_quantity NUMERIC(18,4) NOT NULL CHECK (rejected_quantity > 0),
    reason TEXT NOT NULL,
    rejected_date DATE NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'returned', 'replacement_received', 'scrapped', 'closed')),
    return_reference VARCHAR(120),
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (pcb_inward_item_id IS NOT NULL OR finished_pcb_batch_id IS NOT NULL),
    CHECK (pcb_serial_number_id IS NULL OR finished_pcb_batch_id IS NOT NULL),
    FOREIGN KEY (pcb_serial_number_id, finished_pcb_batch_id) REFERENCES pcb_serial_numbers(id, finished_pcb_batch_id)
);
CREATE INDEX rejected_pcb_status_idx ON rejected_pcb_register (status, rejected_date DESC);
CREATE INDEX rejected_pcb_version_idx ON rejected_pcb_register (pcb_version_id, rejected_date DESC);

ALTER TABLE material_inward ADD CONSTRAINT material_inward_rejection_reason_check
    CHECK (status <> 'rejected' OR (decision_note IS NOT NULL AND length(trim(decision_note)) > 0)) NOT VALID;

ALTER TABLE rejected_material_history ALTER COLUMN rejected_material_id DROP NOT NULL;
ALTER TABLE rejected_material_history ADD COLUMN rejected_pcb_id BIGINT REFERENCES rejected_pcb_register(id);
ALTER TABLE rejected_material_history ADD CONSTRAINT rejection_history_register_check
    CHECK ((rejected_material_id IS NOT NULL AND rejected_pcb_id IS NULL) OR (rejected_material_id IS NULL AND rejected_pcb_id IS NOT NULL));
CREATE INDEX rejected_pcb_history_idx ON rejected_material_history (rejected_pcb_id, created_at DESC, id DESC) WHERE rejected_pcb_id IS NOT NULL;

CREATE TABLE device_serial_number_register (
    id BIGSERIAL PRIMARY KEY,
    device_serial_number VARCHAR(160) NOT NULL UNIQUE,
    production_order_item_id BIGINT REFERENCES production_order_items(id),
    customer_id BIGINT REFERENCES customers(id),
    pcb_serial_number_id BIGINT UNIQUE REFERENCES pcb_serial_numbers(id),
    status VARCHAR(24) NOT NULL DEFAULT 'registered' CHECK (status IN ('registered', 'assembled', 'tested', 'shipped', 'rejected', 'scrapped')),
    registered_by BIGINT NOT NULL REFERENCES users(id),
    registered_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    notes TEXT
);
CREATE INDEX device_serial_order_idx ON device_serial_number_register (production_order_item_id, registered_at DESC);

CREATE UNIQUE INDEX inventory_batches_id_component_unique ON inventory_batches (id, component_id);
CREATE TABLE device_component_batch_usage (
    id BIGSERIAL PRIMARY KEY,
    device_serial_id BIGINT NOT NULL REFERENCES device_serial_number_register(id),
    component_id BIGINT NOT NULL REFERENCES components(id),
    component_batch_id BIGINT NOT NULL,
    quantity_used NUMERIC(18,4) NOT NULL CHECK (quantity_used > 0),
    unit_id BIGINT REFERENCES units_of_measure(id),
    recorded_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (component_batch_id, component_id) REFERENCES inventory_batches(id, component_id),
    UNIQUE (device_serial_id, component_id, component_batch_id)
);
CREATE INDEX device_component_usage_batch_idx ON device_component_batch_usage (component_batch_id, component_id);
