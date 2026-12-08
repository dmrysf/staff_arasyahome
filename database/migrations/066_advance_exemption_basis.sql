-- Migration 066 (API 2.86.0, YD SOFT 2.37.0, owner decision 2026-12-08): the source may state the Confirmare financial
-- clearance basis `advance_exempt`: a cash-on-delivery order the owner exempted from the advance, per order and audited
-- in the shop (AdvanceExemption), with no money received. The courier collects the whole total.
--
-- The 036 basis CHECK of operational_orders is replaced once by a CHECK that also accepts `advance_exempt` (every other
-- CHECK of the table unchanged). No row is changed.
--
-- Idempotent (each step checks information_schema first): the 036 CHECK is dropped whenever it is present and the 066
-- CHECK added once. Rollback: an older API refuses the basis at ingestion (SourceOrderPayloadMapper), so no new row can
-- carry it; the wider CHECK stays.
SET @arasya_066_basis_old = (SELECT COUNT(*) > 0 FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'operational_orders' AND constraint_name = 'chk_operational_orders_financial_basis');
SET @arasya_066_basis_new = (SELECT COUNT(*) = 0 FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'operational_orders' AND constraint_name = 'chk_operational_orders_financial_basis_066');

SET @arasya_066_basis_drop = IF(@arasya_066_basis_old,
    'ALTER TABLE operational_orders DROP CONSTRAINT chk_operational_orders_financial_basis',
    'DO 0');
PREPARE arasya_066_basis_drop_statement FROM @arasya_066_basis_drop;
EXECUTE arasya_066_basis_drop_statement;
DEALLOCATE PREPARE arasya_066_basis_drop_statement;

SET @arasya_066_basis_add = IF(@arasya_066_basis_new,
    'ALTER TABLE operational_orders ADD CONSTRAINT chk_operational_orders_financial_basis_066 CHECK (source_financial_basis IS NULL OR source_financial_basis IN (''online_payment'', ''zero_total'', ''advance_collected'', ''advance_exempt''))',
    'DO 0');
PREPARE arasya_066_basis_add_statement FROM @arasya_066_basis_add;
EXECUTE arasya_066_basis_add_statement;
DEALLOCATE PREPARE arasya_066_basis_add_statement;
