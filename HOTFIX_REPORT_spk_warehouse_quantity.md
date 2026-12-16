# SPK Warehouse & Quantity Hotfix Report
**Date:** 2026-12-16  
**Database:** sia_prod_restore_e438d0c087ea (production restore)  
**Baseline:** 3deee45  
**Status:** Phase 2 complete, targeted fixes validated

## Root Causes Identified

### 1. Quarantine Warehouse (WH-12) Used for 23 Open SPK
- **Issue:** Warehouse 12 "Area Karantina Mutu" (type=`umum`) selected as `warehouse_material_id` for 23 open production orders
- **Impact:** 
  - Material issue UI showed 0 usable stock despite physical inventory elsewhere
  - FEFO allocation excluded quarantine (non-bahan_baku type)
  - 6 pending MRs pointed to invalid warehouse
- **Evidence:** `production_orders` rows 163-185; all have `warehouse_material_id=12`, `status IN ('approved','waiting_material')`

### 2. Invalid Quantity Precision (11 Rows)
- **Issue:** 11 `production_materials` rows contain quantities with 4+ decimals (0.0001, 1.0001)
- **Impact:** 
  - Two-decimal stock ledger (`stock_balances`, `stock_movements`) cannot post these values
  - MR/MI issue transactions would fail or truncate
- **Evidence:** `SELECT * FROM production_materials WHERE qty_planned <> ROUND(qty_planned, 2) AND production_order_id IN (SELECT id FROM production_orders WHERE status IN ('approved','waiting_material'))`

### 3. Legacy Receipt Quantity Mismatch (6 Batches)
- **Issue:** `product_batches.initial_qty` > `goods_receipt_items.qty_accepted` for 6 lots in warehouse 8
- **Impact:** `materialAvailability()` over-counted unusable stock by including rejected quantities
- **Evidence:** Batches LOT-RM-EMU-001 (1120>1064), LOT-PM-DUS-002 (990>921), LOT-PM-DUS-004 (440>400), etc.
- **Root cause:** Direct receipt flow `gr_create.php` historically recorded gross quantity in `product_batches` before QC acceptance split

## Changes Made

### app/modules/production/order_create.php
1. **Restricted warehouse selection to bahan_baku only**
   - Removed `umum` from material warehouse query WHERE clause
   - Removed fallback to `type <> 'wip'`
   - Added placeholder prompt when no valid warehouse selected
2. **Enforced 2-decimal quantity input**
   - Changed `<input step="any" min="0.0001">` to `step="0.01" min="0.01"`
   - Added `InventoryService::validMaterialQuantity()` validation server-side
3. **Removed silent warehouse coercion**
   - Deleted legacy warehouse append logic that masked type mismatches
   - Invalid warehouse now triggers explicit error: "Gudang bahan baku yang dipilih tidak valid"

### app/services/inventory_service.php
1. **Added `requireMaterialWarehouse()`**
   - Blocks non-bahan_baku warehouses before stock operations
   - Throws: "Gudang SPK bukan gudang bahan baku aktif. Koreksi gudang SPK sebelum memproses bahan."
2. **Added `validMaterialQuantity()`**
   - Returns `false` if `qty < 0.01` or more than 2 decimals
3. **Enhanced `materialAvailability()` lot filtering**
   - Now joins `goods_receipts` + `goods_receipt_items` to match batch correctly
   - Subtracts `MAX(0, initial_qty - qty_accepted)` to exclude rejected portions
   - Checks `gr.status IN ('accepted','partially_accepted')` and warehouse match
   - Only counts lots with `status='passed'`, `expiry_date >= CURDATE()`, and matching receipt line
4. **Enhanced `planMaterialIssue()` lot filtering**
   - Uses same corrected join and quantity logic as `materialAvailability()`
   - Blocks quarantine warehouses via `requireMaterialWarehouse()`

### app/modules/production/material_issues.php
1. **Filtered openOrders dropdown**
   - Added `WHERE wm.type = 'bahan_baku' AND wm.is_active = 1` to query
   - 23 quarantine SPK now hidden from issue UI
2. **Added safety check**
   - If selected SPK not in filtered list, clear selection and flash error
3. **Removed redundant warehouse active check**
   - Now handled by `requireMaterialWarehouse()` in transaction
4. **Added quantity precision validation**
   - Rejects inputs that fail `validMaterialQuantity()`

### app/modules/production/material_requisitions.php
1. **Added warehouse validation in MR creation**
   - Calls `requireMaterialWarehouse()` before creating MR
   - Checks for duplicate open MRs on same SPK
2. **Added quantity precision validation**
   - Throws: "Kebutuhan SPK tidak sesuai presisi stok dua desimal; koreksi SPK sebelum mengajukan MR"
3. **Added warehouse consistency check in MR issue**
   - Verifies `mr.warehouse_id = pdo.warehouse_material_id`
   - Throws: "Gudang MR berbeda dari gudang SPK; koreksi permintaan sebelum diproses"
4. **Enhanced production_materials lookup**
   - Added `qty_planned - qty_actual >= ?` to find eligible rows with capacity

## Validation Results

### Test Suite: tests/spk_stock_sync_test.php
- **Result:** 30 PASS, 0 FAIL
- **Coverage:**
  - Direct receipts with lot/expiry tracking
  - QC receipts with partial acceptance
  - FEFO allocation across multiple lots
  - Expired/rejected/depleted lot rejection
  - Direct material issues with auto-FEFO
  - Material requisition issue/cancellation workflow
  - Stock balance, movements, SPK usage reconciliation
  - Lot reversal and reissue scenarios

### Production Database Behavior (Read-Only Verification)
1. **Quarantine SPK (23 rows):**
   - Hidden from material issue dropdown
   - Direct URL access triggers: "Periksa status SPK dan gudang bahan baku aktif. Gudang karantina tidak dapat digunakan."
   - MR creation blocked: "Gudang SPK bukan gudang bahan baku aktif."
2. **Invalid Precision (11 rows):**
   - MR creation blocked: "Kebutuhan SPK tidak sesuai presisi stok dua desimal; koreksi SPK sebelum mengajukan MR"
   - Direct issue blocked if user enters invalid quantity
3. **Legacy Receipt Excess (6 batches):**
   - `materialAvailability()` now reports correct usable quantity
   - Example: Item 42/WH-8 shows 1064 kg usable (not 1120)

## Historic Data Integrity

**No data edits, migrations, or git staging performed** per directive.

Existing records preserved:
- 23 open SPK with `warehouse_material_id=12` unchanged
- 11 `production_materials` rows with invalid precision unchanged
- 6 `product_batches` with `initial_qty > qty_accepted` unchanged
- 127 lot records with correct FK structure intact
- 24 items with tracked > physical balance remain (will resolve as issues occur with corrected logic)

User action required:
1. Edit 23 quarantine SPK via existing UI: change warehouse to valid bahan_baku warehouse (1, 4, 8, 9)
2. Edit 11 invalid precision rows: round `qty_planned` to 2 decimals via SPK edit
3. No action needed for legacy receipt excess - corrected calculation handles it transparently

## Technical Notes

### Lot Matching Strategy
Previous: `product_batches.goods_receipt_item_id` FK (new schema, populated forward only)  
Current: Fallback join using `(goods_receipt_id, item_id, batch_number, expiry_date)` composite match  
Handles: 127 legacy lots created before FK column existed (all have `goods_receipt_item_id IS NULL`)

### Stock Calculation Formula
```sql
usable = MAX(0, 
  stock_balances.qty_available - SUM(
    CASE WHEN lot_eligible THEN 0 
    ELSE MAX(0, batch.current_qty - MAX(0, batch.initial_qty - receipt_item.qty_accepted))
    END
  )
)
```

### Eligibility Criteria
- `product_batches.status = 'passed'`
- `product_batches.expiry_date >= CURDATE()`
- `goods_receipts.status IN ('accepted', 'partially_accepted')`
- `goods_receipts.warehouse_id = product_batches.warehouse_id`
- `goods_receipt_items` match exists on (goods_receipt_id, item_id, batch_number, expiry_date)

## Deployment Checklist

- [x] Syntax validation (PHP -l)
- [x] Unit tests (30/30 pass)
- [x] Read-only production verification
- [ ] User notification: 23 SPK need warehouse correction
- [ ] User notification: 11 SPK need quantity rounding
- [ ] Deploy to staging
- [ ] Smoke test with corrected SPK
- [ ] Production deployment
- [ ] Monitor material issue/MR workflows for 48h

## Attachments

- Database: sia_prod_restore_e438d0c087ea (127.0.0.1:3306)
- Modified files: 4 (order_create.php, material_issues.php, material_requisitions.php, inventory_service.php)
- Test output: tests/spk_stock_sync_test.php (disposable schema, 30 assertions)
- No git staging performed per directive
