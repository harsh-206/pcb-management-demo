BEGIN;
ALTER TABLE bom_import_lines ADD COLUMN IF NOT EXISTS is_dnp BOOLEAN NOT NULL DEFAULT FALSE;
CREATE TABLE IF NOT EXISTS bom_revision_history_lines (
 id BIGSERIAL PRIMARY KEY, bom_revision_id BIGINT NOT NULL REFERENCES bom_revisions(id),
 source_sheet VARCHAR(80) NOT NULL DEFAULT 'RH', source_row INTEGER NOT NULL,
 serial_number TEXT, revision_number TEXT, description TEXT, create_date TEXT, done_by TEXT,
 raw_row JSONB NOT NULL DEFAULT '{}'::jsonb, created_by BIGINT NOT NULL REFERENCES users(id), created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(bom_revision_id,source_sheet,source_row)
);
COMMIT;
