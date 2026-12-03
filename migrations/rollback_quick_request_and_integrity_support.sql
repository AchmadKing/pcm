-- =============================================================================
-- Rollback Script: Quick Request & Financial Integrity Support (V3.1)
-- WARNING:
--   DO NOT RUN THIS SCRIPT IN PRODUCTION IF QUICK REQUEST TRANSACTIONS ALREADY
--   EXIST (requests.entry_mode = 'quick' OR request_fifo_deductions rows > 0)
--   WITHOUT TAKING A FULL BACKUP AND RECONCILING NEW TRANSACTIONS FIRST!
-- =============================================================================

DROP TABLE IF EXISTS `financial_anomaly_logs`;
DROP TABLE IF EXISTS `migration_backfill_audit`;
DROP TABLE IF EXISTS `request_fifo_deductions`;

DROP INDEX IF EXISTS `idx_request_items_req_scope` ON `request_items`;
DROP INDEX IF EXISTS `idx_request_items_item_type` ON `request_items`;
ALTER TABLE `request_items`
    DROP COLUMN IF EXISTS `allocation_scope`;

DROP INDEX IF EXISTS `uq_requests_idempotency_key` ON `requests`;
ALTER TABLE `requests`
    DROP COLUMN IF EXISTS `idempotency_key`,
    DROP COLUMN IF EXISTS `entry_mode`;

