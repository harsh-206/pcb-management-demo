BEGIN;

ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_entity_type_check;
ALTER TABLE documents ADD CONSTRAINT documents_entity_type_check
    CHECK (entity_type IN (
        'component', 'supplier', 'pcb_version', 'bom_revision', 'material_inward',
        'material_outward', 'rejected_material', 'pcb_inward', 'finished_pcb_batch',
        'pcb_dispatch', 'production_order', 'device_serial', 'qc_inspection',
        'work_instruction', 'sop', 'bom_import_line'
    )) NOT VALID;
ALTER TABLE documents VALIDATE CONSTRAINT documents_entity_type_check;

COMMIT;
