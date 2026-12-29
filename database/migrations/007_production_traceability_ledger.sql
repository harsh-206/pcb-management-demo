ALTER TABLE outward_allocations
    ADD COLUMN quantity_consumed NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_consumed >= 0),
    ADD COLUMN quantity_returned NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_returned >= 0),
    ADD COLUMN quantity_rejected NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (quantity_rejected >= 0),
    ADD CONSTRAINT outward_allocation_quantity_accounting_check
        CHECK (quantity_consumed + quantity_returned + quantity_rejected <= quantity_issued);

CREATE TABLE material_issue_batch_history (
    id BIGSERIAL PRIMARY KEY,
    outward_allocation_id BIGINT NOT NULL REFERENCES outward_allocations(id),
    event_type VARCHAR(24) NOT NULL CHECK (event_type IN ('issued', 'consumed', 'returned', 'rejected', 'reversed')),
    quantity NUMERIC(18,4) NOT NULL CHECK (quantity > 0),
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX material_issue_batch_history_allocation_idx
    ON material_issue_batch_history (outward_allocation_id, created_at DESC, id DESC);

CREATE TABLE device_serial_history (
    id BIGSERIAL PRIMARY KEY,
    device_serial_id BIGINT NOT NULL REFERENCES device_serial_number_register(id),
    old_status VARCHAR(24),
    new_status VARCHAR(24) NOT NULL,
    note TEXT,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX device_serial_history_device_idx
    ON device_serial_history (device_serial_id, created_at DESC, id DESC);
