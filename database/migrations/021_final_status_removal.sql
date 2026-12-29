BEGIN;

-- Existing valid masters and BOMs become immediately available.
ALTER TABLE bom_revisions DROP CONSTRAINT IF EXISTS bom_revisions_status_check;
UPDATE pcb_models SET is_active = TRUE, updated_at = CURRENT_TIMESTAMP WHERE is_active IS DISTINCT FROM TRUE;
UPDATE pcb_versions SET status = 'active', updated_at = CURRENT_TIMESTAMP WHERE status IS DISTINCT FROM 'active';
UPDATE bom_revisions SET status = 'active', is_active = TRUE, updated_at = CURRENT_TIMESTAMP
WHERE status IS DISTINCT FROM 'active' OR is_active IS DISTINCT FROM TRUE;
ALTER TABLE bom_revisions ADD CONSTRAINT bom_revisions_status_check CHECK (status = 'active');

-- Keep legacy status columns compatible, but only Active is used going forward.
ALTER TABLE pcb_models ALTER COLUMN is_active SET DEFAULT TRUE;
ALTER TABLE pcb_versions ALTER COLUMN status SET DEFAULT 'active';
ALTER TABLE bom_revisions ALTER COLUMN status SET DEFAULT 'active';
ALTER TABLE bom_revisions ALTER COLUMN is_active SET DEFAULT TRUE;

CREATE INDEX IF NOT EXISTS pcb_versions_active_model_idx
    ON pcb_versions(model_id,status) WHERE status='active';
CREATE INDEX IF NOT EXISTS bom_revisions_active_version_idx
    ON bom_revisions(pcb_version_id,status,is_active,revision_number DESC)
    WHERE status='active' AND is_active=TRUE;

COMMIT;
