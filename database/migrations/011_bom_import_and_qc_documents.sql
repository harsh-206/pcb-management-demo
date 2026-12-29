BEGIN;

CREATE TABLE IF NOT EXISTS bom_import_lines (
    id BIGSERIAL PRIMARY KEY,
    bom_revision_id BIGINT NOT NULL REFERENCES bom_revisions(id),
    source_sheet VARCHAR(80) NOT NULL,
    source_row INTEGER NOT NULL CHECK (source_row > 0),
    reference_value TEXT,
    line_number TEXT,
    qty TEXT,
    description TEXT,
    manufacturer TEXT,
    manufacturer_part_number TEXT,
    value1 TEXT,
    footprint TEXT,
    assembly TEXT,
    raw_row JSONB NOT NULL DEFAULT '{}'::jsonb,
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (bom_revision_id, source_sheet, source_row)
);

CREATE INDEX IF NOT EXISTS bom_import_lines_revision_sheet_idx
    ON bom_import_lines (bom_revision_id, source_sheet, source_row);

CREATE TABLE IF NOT EXISTS qc_reports (
    id BIGSERIAL PRIMARY KEY,
    pcb_model_id BIGINT REFERENCES pcb_models(id),
    pcb_version_id BIGINT REFERENCES pcb_versions(id),
    finished_pcb_batch_id BIGINT REFERENCES finished_pcb_batches(id),
    production_order_id BIGINT REFERENCES production_orders(id),
    serial_number VARCHAR(160),
    title VARCHAR(255) NOT NULL,
    remarks TEXT,
    created_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (pcb_model_id IS NOT NULL OR pcb_version_id IS NOT NULL OR finished_pcb_batch_id IS NOT NULL
        OR production_order_id IS NOT NULL OR serial_number IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS qc_reports_model_version_idx ON qc_reports (pcb_model_id, pcb_version_id);
CREATE INDEX IF NOT EXISTS qc_reports_batch_idx ON qc_reports (finished_pcb_batch_id);
CREATE INDEX IF NOT EXISTS qc_reports_production_idx ON qc_reports (production_order_id);
CREATE INDEX IF NOT EXISTS qc_reports_serial_idx ON qc_reports (serial_number);

COMMIT;
