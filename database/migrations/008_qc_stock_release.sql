ALTER TABLE finished_pcb_batches
    ADD COLUMN is_qc_released BOOLEAN NOT NULL DEFAULT TRUE;
CREATE INDEX finished_pcb_batches_qc_release_idx
    ON finished_pcb_batches (is_qc_released, available_quantity)
    WHERE is_qc_released = FALSE;
