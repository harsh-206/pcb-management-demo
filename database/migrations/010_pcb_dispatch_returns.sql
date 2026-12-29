CREATE TABLE pcb_dispatch_returns (
    id BIGSERIAL PRIMARY KEY,
    return_reference VARCHAR(80) NOT NULL UNIQUE,
    pcb_dispatch_id BIGINT NOT NULL REFERENCES pcb_dispatch_register(id),
    pcb_dispatch_item_id BIGINT NOT NULL REFERENCES pcb_dispatch_items(id),
    finished_pcb_batch_id BIGINT NOT NULL REFERENCES finished_pcb_batches(id),
    quantity NUMERIC(18,4) NOT NULL CHECK (quantity > 0),
    reason TEXT NOT NULL CHECK (length(trim(reason)) > 0),
    returned_date DATE NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted','approved','rejected')),
    created_by BIGINT NOT NULL REFERENCES users(id),
    decided_by BIGINT REFERENCES users(id),
    decided_at TIMESTAMPTZ,
    decision_note TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (pcb_dispatch_item_id, finished_pcb_batch_id) REFERENCES pcb_dispatch_items(id, finished_pcb_batch_id),
    CHECK (status <> 'rejected' OR (decision_note IS NOT NULL AND length(trim(decision_note)) > 0))
);
CREATE INDEX pcb_dispatch_returns_dispatch_idx ON pcb_dispatch_returns (pcb_dispatch_id, status, returned_date);

CREATE TABLE pcb_dispatch_return_serials (
    id BIGSERIAL PRIMARY KEY,
    pcb_dispatch_return_id BIGINT NOT NULL REFERENCES pcb_dispatch_returns(id) ON DELETE CASCADE,
    pcb_serial_number_id BIGINT NOT NULL REFERENCES pcb_serial_numbers(id),
    UNIQUE (pcb_dispatch_return_id, pcb_serial_number_id),
    UNIQUE (pcb_serial_number_id)
);
