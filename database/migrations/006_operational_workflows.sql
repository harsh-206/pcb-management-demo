CREATE TABLE customer_history (
    id BIGSERIAL PRIMARY KEY,
    customer_id BIGINT NOT NULL REFERENCES customers(id),
    event_type VARCHAR(40) NOT NULL,
    detail JSONB NOT NULL,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX customer_history_customer_idx ON customer_history (customer_id, created_at DESC, id DESC);

ALTER TABLE stock_adjustment_register
    ADD COLUMN adjustment_date DATE NOT NULL DEFAULT CURRENT_DATE,
    ADD COLUMN storage_location_id BIGINT REFERENCES storage_locations(id),
    ADD COLUMN remarks TEXT;
CREATE TABLE stock_adjustment_history (
    id BIGSERIAL PRIMARY KEY,
    stock_adjustment_id BIGINT NOT NULL REFERENCES stock_adjustment_register(id),
    old_status VARCHAR(20),
    new_status VARCHAR(20) NOT NULL,
    previous_quantity NUMERIC(18,4),
    new_quantity NUMERIC(18,4),
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX stock_adjustment_history_register_idx ON stock_adjustment_history (stock_adjustment_id, created_at DESC, id DESC);

ALTER TABLE stock_transfer_register
    ADD COLUMN transfer_date DATE NOT NULL DEFAULT CURRENT_DATE,
    ADD COLUMN remarks TEXT;
CREATE TABLE stock_transfer_history (
    id BIGSERIAL PRIMARY KEY,
    stock_transfer_id BIGINT NOT NULL REFERENCES stock_transfer_register(id),
    old_status VARCHAR(20),
    new_status VARCHAR(20) NOT NULL,
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX stock_transfer_history_register_idx ON stock_transfer_history (stock_transfer_id, created_at DESC, id DESC);

CREATE TABLE production_order_history (
    id BIGSERIAL PRIMARY KEY,
    production_order_id BIGINT NOT NULL REFERENCES production_orders(id),
    old_status VARCHAR(24),
    new_status VARCHAR(24) NOT NULL,
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX production_order_history_order_idx ON production_order_history (production_order_id, created_at DESC, id DESC);

ALTER TABLE material_issue_items
    ADD COLUMN quantity_consumed NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_consumed >= 0),
    ADD COLUMN quantity_returned NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_returned >= 0),
    ADD COLUMN quantity_rejected NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_rejected >= 0),
    ADD CONSTRAINT material_issue_item_quantity_accounting_check
        CHECK (quantity_consumed + quantity_returned + quantity_rejected <= quantity_issued);
CREATE UNIQUE INDEX material_issue_items_id_component_unique ON material_issue_items (id, component_id);
ALTER TABLE device_component_batch_usage
    ADD COLUMN material_issue_item_id BIGINT;
ALTER TABLE device_component_batch_usage
    ADD CONSTRAINT device_usage_issue_component_fkey
        FOREIGN KEY (material_issue_item_id, component_id)
        REFERENCES material_issue_items (id, component_id);
CREATE INDEX device_usage_issue_item_idx ON device_component_batch_usage (material_issue_item_id, component_batch_id)
    WHERE material_issue_item_id IS NOT NULL;

ALTER TABLE device_serial_number_register
    ADD COLUMN manufacturing_date DATE,
    ADD COLUMN operator_id BIGINT REFERENCES users(id);

ALTER TABLE pcb_dispatch_register
    ADD COLUMN challan_number VARCHAR(100),
    ADD COLUMN transport_details TEXT;

ALTER TABLE stock_adjustment_register
    ADD CONSTRAINT stock_adjustment_location_required_for_approval_check
    CHECK (status <> 'approved' OR storage_location_id IS NOT NULL) NOT VALID;

CREATE TABLE stock_location_balances (
    id BIGSERIAL PRIMARY KEY,
    component_batch_id BIGINT REFERENCES inventory_batches(id),
    finished_pcb_batch_id BIGINT REFERENCES finished_pcb_batches(id),
    storage_location_id BIGINT NOT NULL REFERENCES storage_locations(id),
    available_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (available_quantity >= 0),
    reserved_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (reserved_quantity >= 0),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK ((component_batch_id IS NOT NULL AND finished_pcb_batch_id IS NULL)
        OR (component_batch_id IS NULL AND finished_pcb_batch_id IS NOT NULL))
);
CREATE UNIQUE INDEX stock_location_component_batch_unique
    ON stock_location_balances (component_batch_id, storage_location_id)
    WHERE component_batch_id IS NOT NULL;
CREATE UNIQUE INDEX stock_location_finished_batch_unique
    ON stock_location_balances (finished_pcb_batch_id, storage_location_id)
    WHERE finished_pcb_batch_id IS NOT NULL;
CREATE INDEX stock_location_location_idx ON stock_location_balances (storage_location_id, component_batch_id, finished_pcb_batch_id);
INSERT INTO stock_location_balances (component_batch_id, storage_location_id, available_quantity, reserved_quantity)
SELECT id, storage_location_id, available_quantity, reserved_quantity
FROM inventory_batches
WHERE storage_location_id IS NOT NULL AND available_quantity + reserved_quantity > 0
ON CONFLICT DO NOTHING;
INSERT INTO stock_location_balances (finished_pcb_batch_id, storage_location_id, available_quantity, reserved_quantity)
SELECT id, storage_location_id, available_quantity, reserved_quantity
FROM finished_pcb_batches
WHERE storage_location_id IS NOT NULL AND available_quantity + reserved_quantity > 0
ON CONFLICT DO NOTHING;

CREATE TABLE outward_allocation_locations (
    id BIGSERIAL PRIMARY KEY,
    outward_allocation_id BIGINT NOT NULL REFERENCES outward_allocations(id),
    storage_location_id BIGINT NOT NULL REFERENCES storage_locations(id),
    quantity_issued NUMERIC(18,4) NOT NULL CHECK (quantity_issued > 0),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (outward_allocation_id, storage_location_id)
);
CREATE TABLE pcb_dispatch_item_locations (
    id BIGSERIAL PRIMARY KEY,
    pcb_dispatch_item_id BIGINT NOT NULL REFERENCES pcb_dispatch_items(id),
    storage_location_id BIGINT NOT NULL REFERENCES storage_locations(id),
    quantity NUMERIC(18,4) NOT NULL CHECK (quantity > 0),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (pcb_dispatch_item_id, storage_location_id)
);

ALTER TABLE rejected_materials
    ADD COLUMN inspection_reference VARCHAR(120),
    ADD COLUMN returned_date DATE,
    ADD COLUMN replacement_received_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (replacement_received_quantity >= 0),
    ADD COLUMN scrapped_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (scrapped_quantity >= 0),
    ADD CONSTRAINT rejected_component_disposition_quantity_check
        CHECK (replacement_received_quantity + scrapped_quantity <= rejected_quantity);
ALTER TABLE rejected_pcb_register
    ADD COLUMN inspection_reference VARCHAR(120),
    ADD COLUMN returned_date DATE,
    ADD COLUMN replacement_received_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (replacement_received_quantity >= 0),
    ADD COLUMN scrapped_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (scrapped_quantity >= 0),
    ADD CONSTRAINT rejected_pcb_disposition_quantity_check
        CHECK (replacement_received_quantity + scrapped_quantity <= rejected_quantity);

CREATE TABLE qc_inspection_stages (
    id BIGSERIAL PRIMARY KEY,
    stage_code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    subject_scope VARCHAR(24) NOT NULL CHECK (subject_scope IN ('component_inward', 'pcb_inward', 'in_process', 'finished_pcb', 'final_device')),
    sequence_number INTEGER NOT NULL DEFAULT 1 CHECK (sequence_number > 0),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX qc_inspection_stages_scope_idx ON qc_inspection_stages (subject_scope, is_active, sequence_number);
CREATE TABLE qc_test_templates (
    id BIGSERIAL PRIMARY KEY,
    stage_id BIGINT NOT NULL REFERENCES qc_inspection_stages(id),
    test_code VARCHAR(64) NOT NULL,
    name VARCHAR(150) NOT NULL,
    acceptance_criteria TEXT NOT NULL,
    measurement_unit VARCHAR(40),
    is_required BOOLEAN NOT NULL DEFAULT TRUE,
    requires_measurement BOOLEAN NOT NULL DEFAULT FALSE,
    sequence_number INTEGER NOT NULL DEFAULT 1 CHECK (sequence_number > 0),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (stage_id, test_code),
    CHECK (NOT requires_measurement OR measurement_unit IS NOT NULL)
);
CREATE INDEX qc_test_templates_stage_idx ON qc_test_templates (stage_id, is_active, sequence_number);
CREATE TABLE qc_inspections (
    id BIGSERIAL PRIMARY KEY,
    inspection_reference VARCHAR(80) NOT NULL UNIQUE,
    stage_id BIGINT NOT NULL REFERENCES qc_inspection_stages(id),
    component_inward_id BIGINT REFERENCES material_inward(id),
    pcb_inward_id BIGINT REFERENCES pcb_inward_register(id),
    production_order_item_id BIGINT REFERENCES production_order_items(id),
    finished_pcb_batch_id BIGINT REFERENCES finished_pcb_batches(id),
    device_serial_id BIGINT REFERENCES device_serial_number_register(id),
    status VARCHAR(20) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'in_progress', 'pass', 'fail', 'hold', 'rework', 'released')),
    inspector_id BIGINT REFERENCES users(id),
    inspected_at TIMESTAMPTZ,
    released_by BIGINT REFERENCES users(id),
    released_at TIMESTAMPTZ,
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (num_nonnulls(component_inward_id, pcb_inward_id, production_order_item_id, finished_pcb_batch_id, device_serial_id) = 1),
    CHECK (status <> 'released' OR (released_by IS NOT NULL AND released_at IS NOT NULL))
);
CREATE INDEX qc_inspections_status_idx ON qc_inspections (status, created_at DESC);
CREATE INDEX qc_inspections_component_inward_idx ON qc_inspections (component_inward_id, stage_id);
CREATE INDEX qc_inspections_pcb_inward_idx ON qc_inspections (pcb_inward_id, stage_id);
CREATE INDEX qc_inspections_production_idx ON qc_inspections (production_order_item_id, stage_id);
CREATE INDEX qc_inspections_finished_batch_idx ON qc_inspections (finished_pcb_batch_id, stage_id);
CREATE INDEX qc_inspections_device_idx ON qc_inspections (device_serial_id, stage_id);
CREATE TABLE qc_inspection_results (
    id BIGSERIAL PRIMARY KEY,
    inspection_id BIGINT NOT NULL REFERENCES qc_inspections(id),
    test_template_id BIGINT NOT NULL REFERENCES qc_test_templates(id),
    result_status VARCHAR(16) NOT NULL CHECK (result_status IN ('pass', 'fail', 'hold', 'rework')),
    measured_value TEXT,
    remarks TEXT,
    performed_by BIGINT NOT NULL REFERENCES users(id),
    performed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (inspection_id, test_template_id)
);
CREATE INDEX qc_inspection_results_template_idx ON qc_inspection_results (test_template_id, result_status);

ALTER TABLE documents DROP CONSTRAINT documents_entity_type_check;
ALTER TABLE documents ADD CONSTRAINT documents_entity_type_check
    CHECK (entity_type IN ('component', 'supplier', 'pcb_version', 'bom_revision', 'material_inward', 'material_outward', 'rejected_material', 'pcb_inward', 'finished_pcb_batch', 'pcb_dispatch', 'production_order', 'device_serial', 'qc_inspection', 'work_instruction', 'sop'));
