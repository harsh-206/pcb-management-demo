CREATE TABLE document_library_entries (
    id BIGSERIAL PRIMARY KEY,
    category VARCHAR(24) NOT NULL CHECK (category IN ('work_instruction', 'sop')),
    title VARCHAR(200) NOT NULL,
    description TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT NOT NULL REFERENCES users(id),
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (category, title)
);
CREATE INDEX document_library_entries_category_idx ON document_library_entries (category, is_active, title);
