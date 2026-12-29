BEGIN;

-- 022_remove_obsolete_location_transfer_adjustment_tables.sql
-- Removes ONLY empty, obsolete tables belonging exclusively to removed workflows:
-- Stock Transfers, Stock Adjustments, Storage Locations, Outward Allocation Locations,
-- and PCB Dispatch Item Locations.
-- Existing historical nullable *_location_id columns on business tables are preserved;
-- only their FK constraints to storage_locations(id) are dropped.

ALTER TABLE IF EXISTS finished_pcb_batches DROP CONSTRAINT IF EXISTS finished_pcb_batches_storage_location_id_fkey;
ALTER TABLE IF EXISTS finished_pcb_stock_movements DROP CONSTRAINT IF EXISTS finished_pcb_stock_movements_from_location_id_fkey;
ALTER TABLE IF EXISTS finished_pcb_stock_movements DROP CONSTRAINT IF EXISTS finished_pcb_stock_movements_to_location_id_fkey;
ALTER TABLE IF EXISTS inventory_batches DROP CONSTRAINT IF EXISTS inventory_batches_storage_location_id_fkey;
ALTER TABLE IF EXISTS inward_item_details DROP CONSTRAINT IF EXISTS inward_item_details_storage_location_id_fkey;
ALTER TABLE IF EXISTS material_inward DROP CONSTRAINT IF EXISTS material_inward_storage_location_id_fkey;
ALTER TABLE IF EXISTS stock_movements DROP CONSTRAINT IF EXISTS stock_movements_from_location_id_fkey;
ALTER TABLE IF EXISTS stock_movements DROP CONSTRAINT IF EXISTS stock_movements_to_location_id_fkey;

DROP TABLE IF EXISTS outward_allocation_locations;
DROP TABLE IF EXISTS pcb_dispatch_item_locations;
DROP TABLE IF EXISTS stock_location_balances;
DROP TABLE IF EXISTS stock_adjustment_history;
DROP TABLE IF EXISTS stock_adjustment_register;
DROP TABLE IF EXISTS stock_transfer_history;
DROP TABLE IF EXISTS stock_transfer_register;
DROP TABLE IF EXISTS storage_locations;

COMMIT;
