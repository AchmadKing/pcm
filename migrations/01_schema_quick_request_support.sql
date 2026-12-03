-- =============================================================================
-- Migration Stage 1 (DDL - Idempotent): Quick Request & Financial Integrity Support
-- Target: MariaDB 10.4+ (InnoDB, utf8mb4_unicode_ci)
-- NOTE: DDL statements trigger implicit commits in MariaDB and are strictly
--       separated from DML backfill (Stage 2: 02_backfill_allocation_scope.sql).
--       Every statement is idempotent so re-running after a partial stop is safe.
-- =============================================================================

-- 1. Add internal routing & idempotency columns to `requests`
ALTER TABLE `requests`
    ADD COLUMN IF NOT EXISTS `entry_mode` ENUM('detail', 'quick') NOT NULL DEFAULT 'detail'
        COMMENT 'Internal form routing only (never displayed in UI)' AFTER `request_type`,
    ADD COLUMN IF NOT EXISTS `idempotency_key` VARCHAR(64) NULL DEFAULT NULL
        COMMENT 'Client-generated idempotency key to prevent duplicate submissions' AFTER `entry_mode`;

CREATE UNIQUE INDEX IF NOT EXISTS `uq_requests_idempotency_key`
    ON `requests` (`idempotency_key`);

-- 2. Add explicit item-level MECE classification column to `request_items`
ALTER TABLE `request_items`
    ADD COLUMN IF NOT EXISTS `allocation_scope` ENUM('detail_rap', 'global_rap', 'non_rab') NULL DEFAULT NULL
        COMMENT 'Explicit item-level MECE classification' AFTER `item_type`;

CREATE INDEX IF NOT EXISTS `idx_request_items_req_scope`
    ON `request_items` (`request_id`, `allocation_scope`);

CREATE INDEX IF NOT EXISTS `idx_request_items_item_type`
    ON `request_items` (`item_type`);

-- 3. Create FIFO Deduction Ledger with soft-reversal anti double-deduction & anti double-reversal
CREATE TABLE IF NOT EXISTS `request_fifo_deductions` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `target_request_id` INT(11) NOT NULL COMMENT 'Request yang dipotong oleh sisa dana lapangan',
    `source_actual_id` INT(11) NOT NULL COMMENT 'Baris request_actuals sumber sisa dana',
    `deducted_upah` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
    `deducted_material` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
    `deducted_alat` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
    `deducted_total` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
    `is_reversed` TINYINT(1) NOT NULL DEFAULT 0,
    `active_flag` TINYINT(1) NULL DEFAULT 1 COMMENT '1=aktif, NULL=reversed (menjaga unique key khusus baris aktif)',
    `reversed_at` DATETIME NULL DEFAULT NULL,
    `reversed_by` INT(11) NULL DEFAULT NULL,
    `reversal_reason` VARCHAR(100) NULL DEFAULT NULL,
    `created_by` INT(11) NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_fifo_active_target_source` (`target_request_id`, `source_actual_id`, `active_flag`),
    KEY `idx_fifo_target_active` (`target_request_id`, `is_reversed`),
    KEY `idx_fifo_source_active` (`source_actual_id`, `is_reversed`),
    CONSTRAINT `fk_fifo_target_request` FOREIGN KEY (`target_request_id`) REFERENCES `requests` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fifo_source_actual` FOREIGN KEY (`source_actual_id`) REFERENCES `request_actuals` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Create Migration Backfill Audit table (100% legacy audit trail)
CREATE TABLE IF NOT EXISTS `migration_backfill_audit` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `migration_name` VARCHAR(100) NOT NULL,
    `table_name` VARCHAR(64) NOT NULL,
    `record_id` INT(11) NOT NULL,
    `category_code` VARCHAR(16) NOT NULL COMMENT 'A, B1, B2, C, D, atau MANUAL',
    `old_value` VARCHAR(255) NULL,
    `new_value` VARCHAR(255) NULL,
    `rule_applied` VARCHAR(100) NOT NULL,
    `notes` TEXT NULL,
    `executed_by` INT(11) NULL DEFAULT NULL,
    `executed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mba_mig_rec` (`migration_name`, `table_name`, `record_id`),
    KEY `idx_mba_cat_rule` (`category_code`, `rule_applied`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Create Financial Anomaly Logs table (persisted outside rolled-back transactions for manual audit)
CREATE TABLE IF NOT EXISTS `financial_anomaly_logs` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `project_id` INT(11) NULL,
    `request_id` INT(11) NULL,
    `source_actual_id` INT(11) NULL,
    `anomaly_type` VARCHAR(80) NOT NULL COMMENT 'fifo_reversal_insufficient_consumed, actualization_exceeds_component_gross, ambiguous_item_classification, dll',
    `component` VARCHAR(20) NULL,
    `expected_amount` DECIMAL(18,2) NULL,
    `actual_amount` DECIMAL(18,2) NULL,
    `details_json` TEXT NULL,
    `audit_status` ENUM('open', 'investigating', 'resolved_manual') NOT NULL DEFAULT 'open',
    `actor_user_id` INT(11) NULL,
    `resolved_by` INT(11) NULL DEFAULT NULL,
    `resolved_at` DATETIME NULL DEFAULT NULL,
    `resolution_notes` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_fal_type_status` (`anomaly_type`, `audit_status`, `created_at`),
    KEY `idx_fal_req` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

