ALTER TABLE material_inward
    ADD COLUMN pcb_version_id BIGINT REFERENCES pcb_versions(id);
CREATE INDEX material_inward_pcb_version_idx ON material_inward (pcb_version_id);

CREATE TABLE pcb_model_history (
    id BIGSERIAL PRIMARY KEY,
    model_id BIGINT NOT NULL REFERENCES pcb_models(id),
    event_type VARCHAR(40) NOT NULL,
    detail JSONB NOT NULL,
    changed_by BIGINT NOT NULL REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX documents_entity_revision_idx
    ON documents (entity_type, entity_id, revision_number);

CREATE UNIQUE INDEX bom_one_published_per_version_idx
    ON bom_revisions (pcb_version_id)
    WHERE status = 'published';
