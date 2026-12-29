BEGIN;

ALTER TABLE qc_reports
    ADD COLUMN IF NOT EXISTS component_id BIGINT REFERENCES components(id),
    ADD COLUMN IF NOT EXISTS bom_import_line_id BIGINT REFERENCES bom_import_lines(id);

CREATE INDEX IF NOT EXISTS qc_reports_component_idx ON qc_reports(component_id);
CREATE INDEX IF NOT EXISTS qc_reports_bom_line_idx ON qc_reports(bom_import_line_id);

ALTER TABLE pcb_models ALTER COLUMN is_active SET DEFAULT TRUE;
ALTER TABLE pcb_versions ALTER COLUMN status SET DEFAULT 'active';

COMMIT;
