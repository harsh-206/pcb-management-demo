BEGIN;

ALTER TABLE components
    ADD COLUMN IF NOT EXISTS reference TEXT,
    ADD COLUMN IF NOT EXISTS value1 TEXT,
    ADD COLUMN IF NOT EXISTS footprint TEXT,
    ADD COLUMN IF NOT EXISTS assembly TEXT;

CREATE INDEX IF NOT EXISTS components_bom_search_idx
    ON components (component_code, manufacturer, manufacturer_part_number, reference);

COMMIT;
