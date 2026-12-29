CREATE TABLE components (
    id BIGSERIAL PRIMARY KEY,
    component_code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    category VARCHAR(100),
    part_number VARCHAR(100),
    manufacturer VARCHAR(200),
    manufacturer_part_number VARCHAR(150),
    description TEXT,
    technical_specifications TEXT,
    is_critical BOOLEAN NOT NULL DEFAULT FALSE,
    ul_applicable BOOLEAN NOT NULL DEFAULT FALSE,
    ul_file_number VARCHAR(100),
    ul_e_file_number VARCHAR(100),
    iec_ce_details TEXT,
    unit VARCHAR(40) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX components_name_idx ON components (name);
CREATE INDEX components_category_idx ON components (category);

CREATE TABLE component_revisions (
    id BIGSERIAL PRIMARY KEY,
    component_id BIGINT NOT NULL REFERENCES components(id),
    revision_number INTEGER NOT NULL CHECK (revision_number > 0),
    snapshot JSONB NOT NULL,
    change_reason TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (component_id, revision_number)
);

CREATE TABLE suppliers (
    id BIGSERIAL PRIMARY KEY,
    supplier_code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    contact_person VARCHAR(150),
    phone VARCHAR(50),
    email VARCHAR(254),
    address TEXT,
    gst_number VARCHAR(30),
    status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'inactive')),
    is_approved BOOLEAN NOT NULL DEFAULT FALSE,
    notes TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX suppliers_name_idx ON suppliers (name);
CREATE INDEX suppliers_approval_idx ON suppliers (is_approved, status);

CREATE TABLE supplier_history (
    id BIGSERIAL PRIMARY KEY,
    supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
    event_type VARCHAR(40) NOT NULL,
    detail JSONB NOT NULL,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE pcb_models (
    id BIGSERIAL PRIMARY KEY,
    model_code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    description TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE pcb_versions (
    id BIGSERIAL PRIMARY KEY,
    model_id BIGINT NOT NULL REFERENCES pcb_models(id),
    version_number VARCHAR(40) NOT NULL,
    revision_date DATE,
    description TEXT,
    status VARCHAR(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'active', 'obsolete')),
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (model_id, version_number)
);
CREATE INDEX pcb_versions_status_idx ON pcb_versions (status);

CREATE TABLE pcb_version_history (
    id BIGSERIAL PRIMARY KEY,
    version_id BIGINT NOT NULL REFERENCES pcb_versions(id),
    event_type VARCHAR(40) NOT NULL,
    detail JSONB NOT NULL,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE component_supplier_sources (
    id BIGSERIAL PRIMARY KEY,
    component_id BIGINT NOT NULL REFERENCES components(id),
    supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
    manufacturer VARCHAR(200),
    approved_make VARCHAR(200),
    manufacturer_part_number VARCHAR(150),
    is_approved BOOLEAN NOT NULL DEFAULT FALSE,
    notes TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (component_id, supplier_id)
);

CREATE TABLE component_supplier_history (
    id BIGSERIAL PRIMARY KEY,
    source_id BIGINT NOT NULL REFERENCES component_supplier_sources(id),
    event_type VARCHAR(40) NOT NULL,
    detail JSONB NOT NULL,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE bom_revisions (
    id BIGSERIAL PRIMARY KEY,
    pcb_version_id BIGINT NOT NULL REFERENCES pcb_versions(id),
    revision_number INTEGER NOT NULL CHECK (revision_number > 0),
    status VARCHAR(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'superseded')),
    effective_date DATE,
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    published_by BIGINT REFERENCES users(id),
    published_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (pcb_version_id, revision_number)
);
CREATE INDEX bom_revisions_version_status_idx ON bom_revisions (pcb_version_id, status);

CREATE TABLE bom_items (
    id BIGSERIAL PRIMARY KEY,
    bom_revision_id BIGINT NOT NULL REFERENCES bom_revisions(id),
    component_id BIGINT NOT NULL REFERENCES components(id),
    component_part_number VARCHAR(100),
    required_quantity NUMERIC(18,4) NOT NULL CHECK (required_quantity > 0),
    unit VARCHAR(40) NOT NULL,
    remarks TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (bom_revision_id, component_id)
);

CREATE TABLE storage_locations (
    id BIGSERIAL PRIMARY KEY,
    location_code VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    description TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE documents (
    id BIGSERIAL PRIMARY KEY,
    entity_type VARCHAR(40) NOT NULL CHECK (entity_type IN ('component', 'supplier', 'pcb_version', 'bom_revision', 'material_inward', 'material_outward', 'rejected_material')),
    entity_id BIGINT NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_key VARCHAR(80) NOT NULL UNIQUE,
    mime_type VARCHAR(100) NOT NULL,
    file_size BIGINT NOT NULL CHECK (file_size > 0),
    sha256 CHAR(64) NOT NULL,
    revision_number INTEGER NOT NULL DEFAULT 1 CHECK (revision_number > 0),
    uploaded_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX documents_entity_idx ON documents (entity_type, entity_id, revision_number DESC);

CREATE TABLE material_inward (
    id BIGSERIAL PRIMARY KEY,
    reference_number VARCHAR(64) NOT NULL UNIQUE,
    received_date DATE NOT NULL,
    supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
    invoice_number VARCHAR(100),
    challan_number VARCHAR(100),
    component_id BIGINT NOT NULL REFERENCES components(id),
    manufacturer VARCHAR(200),
    supplier_lot_number VARCHAR(120),
    quantity_received NUMERIC(18,4) NOT NULL CHECK (quantity_received > 0),
    accepted_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (accepted_quantity >= 0),
    rejected_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (rejected_quantity >= 0),
    unit VARCHAR(40) NOT NULL,
    storage_location_id BIGINT REFERENCES storage_locations(id),
    inspection_status VARCHAR(30) NOT NULL DEFAULT 'pending' CHECK (inspection_status IN ('pending', 'accepted', 'partially_accepted', 'rejected')),
    status VARCHAR(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'rejected')),
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    submitted_at TIMESTAMPTZ,
    decided_by BIGINT REFERENCES users(id),
    decided_at TIMESTAMPTZ,
    decision_note TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (accepted_quantity + rejected_quantity <= quantity_received)
);
CREATE INDEX material_inward_status_idx ON material_inward (status, received_date DESC);
CREATE INDEX material_inward_component_idx ON material_inward (component_id, supplier_lot_number);

CREATE TABLE inward_history (
    id BIGSERIAL PRIMARY KEY,
    inward_id BIGINT NOT NULL REFERENCES material_inward(id),
    event_type VARCHAR(30) NOT NULL,
    old_status VARCHAR(20),
    new_status VARCHAR(20),
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE inventory_batches (
    id BIGSERIAL PRIMARY KEY,
    component_id BIGINT NOT NULL REFERENCES components(id),
    supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
    inward_id BIGINT NOT NULL UNIQUE REFERENCES material_inward(id),
    lot_number VARCHAR(120),
    pcb_version_id BIGINT REFERENCES pcb_versions(id),
    storage_location_id BIGINT REFERENCES storage_locations(id),
    received_date DATE NOT NULL,
    quantity_accepted NUMERIC(18,4) NOT NULL CHECK (quantity_accepted > 0),
    available_quantity NUMERIC(18,4) NOT NULL CHECK (available_quantity >= 0),
    reserved_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (reserved_quantity >= 0),
    issued_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (issued_quantity >= 0),
    rejected_quantity NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (rejected_quantity >= 0),
    unit VARCHAR(40) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (available_quantity + reserved_quantity + issued_quantity = quantity_accepted)
);
CREATE INDEX inventory_batches_fifo_idx ON inventory_batches (component_id, received_date, id) WHERE available_quantity > 0;
CREATE INDEX inventory_batches_lot_idx ON inventory_batches (lot_number);

CREATE TABLE stock_movements (
    id BIGSERIAL PRIMARY KEY,
    batch_id BIGINT NOT NULL REFERENCES inventory_batches(id),
    component_id BIGINT NOT NULL REFERENCES components(id),
    movement_type VARCHAR(30) NOT NULL CHECK (movement_type IN ('inward', 'issue', 'transfer', 'adjustment', 'reversal')),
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
CREATE INDEX stock_movements_batch_idx ON stock_movements (batch_id, created_at DESC, id DESC);
CREATE INDEX stock_movements_reference_idx ON stock_movements (reference_type, reference_id);

CREATE TABLE material_outward (
    id BIGSERIAL PRIMARY KEY,
    reference_number VARCHAR(64) NOT NULL UNIQUE,
    requested_date DATE NOT NULL,
    component_id BIGINT NOT NULL REFERENCES components(id),
    pcb_version_id BIGINT REFERENCES pcb_versions(id),
    production_reference VARCHAR(100),
    quantity_requested NUMERIC(18,4) NOT NULL CHECK (quantity_requested > 0),
    quantity_issued NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_issued >= 0),
    purpose TEXT NOT NULL,
    remarks TEXT,
    requested_by BIGINT NOT NULL REFERENCES users(id),
    status VARCHAR(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'submitted', 'approved', 'rejected')),
    manual_batch_selection BOOLEAN NOT NULL DEFAULT FALSE,
    manual_selection_reason TEXT,
    decided_by BIGINT REFERENCES users(id),
    decided_at TIMESTAMPTZ,
    decision_note TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (quantity_issued <= quantity_requested),
    CHECK (NOT manual_batch_selection OR (manual_selection_reason IS NOT NULL AND length(trim(manual_selection_reason)) > 0))
);
CREATE INDEX material_outward_status_idx ON material_outward (status, requested_date DESC);

CREATE TABLE outward_allocations (
    id BIGSERIAL PRIMARY KEY,
    outward_id BIGINT NOT NULL REFERENCES material_outward(id),
    batch_id BIGINT NOT NULL REFERENCES inventory_batches(id),
    quantity_issued NUMERIC(18,4) NOT NULL CHECK (quantity_issued > 0),
    issued_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (outward_id, batch_id)
);

CREATE TABLE outward_history (
    id BIGSERIAL PRIMARY KEY,
    outward_id BIGINT NOT NULL REFERENCES material_outward(id),
    event_type VARCHAR(30) NOT NULL,
    old_status VARCHAR(20),
    new_status VARCHAR(20),
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE rejected_materials (
    id BIGSERIAL PRIMARY KEY,
    component_id BIGINT NOT NULL REFERENCES components(id),
    supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
    lot_number VARCHAR(120),
    inward_id BIGINT NOT NULL UNIQUE REFERENCES material_inward(id),
    rejected_quantity NUMERIC(18,4) NOT NULL CHECK (rejected_quantity > 0),
    reason TEXT NOT NULL,
    rejected_date DATE NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'returned', 'replacement_received', 'scrapped', 'closed')),
    return_reference VARCHAR(120),
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX rejected_materials_status_idx ON rejected_materials (status, rejected_date DESC);

CREATE TABLE rejected_material_history (
    id BIGSERIAL PRIMARY KEY,
    rejected_material_id BIGINT NOT NULL REFERENCES rejected_materials(id),
    old_status VARCHAR(30),
    new_status VARCHAR(30) NOT NULL,
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO pcb_models (model_code, name, description, created_by)
SELECT 'MODEL-A', 'Model A', 'Configurable initial PCB model.', id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1;
INSERT INTO pcb_models (model_code, name, description, created_by)
SELECT 'MODEL-B', 'Model B', 'Configurable initial PCB model.', id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1;
INSERT INTO pcb_versions (model_id, version_number, description, created_by)
SELECT m.id, v.version_number, 'Initial configurable version label.', u.id
FROM pcb_models m
CROSS JOIN (VALUES ('1.0'), ('1.1'), ('1.2'), ('1.3'), ('1.4')) AS v(version_number)
CROSS JOIN LATERAL (SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1) u
WHERE m.model_code IN ('MODEL-A', 'MODEL-B');
