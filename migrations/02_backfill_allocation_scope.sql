-- =============================================================================
-- Migration Stage 2 (DML - Atomic Transaction): Backfill request_items.allocation_scope
-- Target: MariaDB 10.4+ (InnoDB)
-- Prerequisites:
--   1. Stage 0 audit completed (00_audit_legacy_reconciliation.php)
--   2. Stage 1 DDL completed (01_schema_quick_request_support.sql)
-- Guarantees:
--   - Single pure DML transaction (atomic rollback on any error)
--   - Idempotent: only processes rows WHERE allocation_scope IS NULL and not yet audited
--   - 100% MECE coverage across Categories A, B1, B2, C, and D
--   - Categories C and D are NEVER auto-updated; they remain NULL with NEEDS_MANUAL_REVIEW audit entries
-- =============================================================================

START TRANSACTION;

-- -----------------------------------------------------------------------------
-- STEP 1: Record 100% of unclassified rows into migration_backfill_audit (MECE A/B1/B2/C/D)
--         Skip rows already logged for this migration_name to preserve idempotency.
-- -----------------------------------------------------------------------------
INSERT INTO `migration_backfill_audit`
    (`migration_name`, `table_name`, `record_id`, `category_code`, `old_value`, `new_value`, `rule_applied`, `notes`)
SELECT
    '02_backfill_allocation_scope_v3_1' AS migration_name,
    'request_items' AS table_name,
    classified.id AS record_id,
    classified.category_code,
    classified.old_value,
    classified.new_value,
    classified.rule_applied,
    classified.notes
FROM (
    SELECT
        ri.id,
        ri.allocation_scope AS old_value,
        CASE
            -- Category A: Unambiguous Non-RAB (no subcategory conflict)
            WHEN r.id IS NOT NULL
                 AND (
                     LOWER(TRIM(COALESCE(r.request_type, ''))) = 'non_rab'
                     OR (
                         LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
                         AND LOWER(TRIM(COALESCE(ri.item_type, ''))) = 'non_rab'
                     )
                 )
                 AND ri.subcategory_id IS NULL
                 AND (
                     ri.subcat_details IS NULL
                     OR TRIM(ri.subcat_details) = ''
                     OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0)
                 )
                THEN 'A'

            -- Category B1: Unambiguous Normal Detail RAP (subcategory_id > 0, subcat_details empty or valid JSON)
            WHEN r.id IS NOT NULL
                 AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
                 AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
                 AND ri.subcategory_id IS NOT NULL AND ri.subcategory_id > 0
                 AND (
                     ri.subcat_details IS NULL
                     OR TRIM(ri.subcat_details) = ''
                     OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0)
                     OR (
                         ri.subcat_details IS NOT NULL
                         AND ri.subcat_details != ''
                         AND JSON_VALID(ri.subcat_details) = 1
                         AND JSON_TYPE(ri.subcat_details) = 'ARRAY'
                         AND JSON_LENGTH(ri.subcat_details) > 0
                         AND EXISTS (
                             SELECT 1
                             FROM (
                                 SELECT (d0.n + d1.n * 10 + d2.n * 100) AS idx
                                 FROM (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d0
                                 CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d1
                                 CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d2
                             ) seq
                             WHERE seq.idx < LEAST(JSON_LENGTH(ri.subcat_details), 1000)
                               AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, ']'))) = 'OBJECT'
                               AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id'))) IN ('INTEGER', 'STRING')
                               AND JSON_VALUE(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id')) REGEXP '\\A[1-9][0-9]*\\z'
                         )
                     )
                 )
                THEN 'B1'

            -- Category B2: Unambiguous Legacy Detail RAP via valid subcat_details JSON (previously double-counted)
            WHEN r.id IS NOT NULL
                 AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
                 AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
                 AND ri.subcategory_id IS NULL
                 AND (
                     ri.subcat_details IS NOT NULL
                     AND ri.subcat_details != ''
                     AND JSON_VALID(ri.subcat_details) = 1
                     AND JSON_TYPE(ri.subcat_details) = 'ARRAY'
                     AND JSON_LENGTH(ri.subcat_details) > 0
                     AND EXISTS (
                         SELECT 1
                         FROM (
                             SELECT (d0.n + d1.n * 10 + d2.n * 100) AS idx
                             FROM (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d0
                             CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d1
                             CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d2
                         ) seq
                         WHERE seq.idx < LEAST(JSON_LENGTH(ri.subcat_details), 1000)
                           AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, ']'))) = 'OBJECT'
                           AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id'))) IN ('INTEGER', 'STRING')
                           AND JSON_VALUE(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id')) REGEXP '\\A[1-9][0-9]*\\z'
                     )
                 )
                THEN 'B2'

            -- Category C: Ambiguous Legacy Without Subcategory (NEEDS_MANUAL_REVIEW - DO NOT AUTO UPDATE)
            WHEN r.id IS NOT NULL
                 AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
                 AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
                 AND ri.subcategory_id IS NULL
                 AND (
                     ri.subcat_details IS NULL
                     OR TRIM(ri.subcat_details) = ''
                     OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0)
                 )
                THEN 'C'

            -- Category D: Exact complement - all unexpected / conflicting / malformed / NULL request_type rows
            ELSE 'D'
        END AS category_code,

        CASE
            WHEN r.id IS NOT NULL
                 AND (
                     LOWER(TRIM(COALESCE(r.request_type, ''))) = 'non_rab'
                     OR (LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed') AND LOWER(TRIM(COALESCE(ri.item_type, ''))) = 'non_rab')
                 )
                 AND ri.subcategory_id IS NULL
                 AND (ri.subcat_details IS NULL OR TRIM(ri.subcat_details) = '' OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0))
                THEN 'non_rab'
            WHEN r.id IS NOT NULL
                 AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
                 AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
                 AND (
                     (ri.subcategory_id IS NOT NULL AND ri.subcategory_id > 0
                      AND (
                          ri.subcat_details IS NULL OR TRIM(ri.subcat_details) = ''
                          OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0)
                          OR (
                              JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) > 0
                              AND EXISTS (
                                  SELECT 1 FROM (
                                      SELECT (d0.n + d1.n * 10 + d2.n * 100) AS idx
                                      FROM (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d0
                                      CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d1
                                      CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d2
                                  ) seq
                                  WHERE seq.idx < LEAST(JSON_LENGTH(ri.subcat_details), 1000)
                                    AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, ']'))) = 'OBJECT'
                                    AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id'))) IN ('INTEGER', 'STRING')
                                    AND JSON_VALUE(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id')) REGEXP '\\A[1-9][0-9]*\\z'
                              )
                          )
                      ))
                     OR (ri.subcategory_id IS NULL
                         AND ri.subcat_details IS NOT NULL AND ri.subcat_details != ''
                         AND JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) > 0
                         AND EXISTS (
                             SELECT 1 FROM (
                                 SELECT (d0.n + d1.n * 10 + d2.n * 100) AS idx
                                 FROM (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d0
                                 CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d1
                                 CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d2
                             ) seq
                             WHERE seq.idx < LEAST(JSON_LENGTH(ri.subcat_details), 1000)
                               AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, ']'))) = 'OBJECT'
                               AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id'))) IN ('INTEGER', 'STRING')
                               AND JSON_VALUE(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id')) REGEXP '\\A[1-9][0-9]*\\z'
                         ))
                 )
                THEN 'detail_rap'
            ELSE NULL
        END AS new_value,

        CASE
            WHEN r.id IS NOT NULL
                 AND (
                     LOWER(TRIM(COALESCE(r.request_type, ''))) = 'non_rab'
                     OR (LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed') AND LOWER(TRIM(COALESCE(ri.item_type, ''))) = 'non_rab')
                 )
                 AND ri.subcategory_id IS NULL
                 AND (ri.subcat_details IS NULL OR TRIM(ri.subcat_details) = '' OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0))
                THEN 'cat_a_unambiguous_non_rab'
            WHEN r.id IS NOT NULL
                 AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
                 AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
                 AND ri.subcategory_id IS NOT NULL AND ri.subcategory_id > 0
                 AND (
                     ri.subcat_details IS NULL OR TRIM(ri.subcat_details) = ''
                     OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0)
                     OR (
                         JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) > 0
                         AND EXISTS (
                             SELECT 1 FROM (
                                 SELECT (d0.n + d1.n * 10 + d2.n * 100) AS idx
                                 FROM (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d0
                                 CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d1
                                 CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d2
                             ) seq
                             WHERE seq.idx < LEAST(JSON_LENGTH(ri.subcat_details), 1000)
                               AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, ']'))) = 'OBJECT'
                               AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id'))) IN ('INTEGER', 'STRING')
                               AND JSON_VALUE(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id')) REGEXP '\\A[1-9][0-9]*\\z'
                         )
                     )
                 )
                THEN 'cat_b1_detail_rap_subcat_id'
            WHEN r.id IS NOT NULL
                 AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
                 AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
                 AND ri.subcategory_id IS NULL
                 AND ri.subcat_details IS NOT NULL AND ri.subcat_details != ''
                 AND JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) > 0
                 AND EXISTS (
                     SELECT 1 FROM (
                         SELECT (d0.n + d1.n * 10 + d2.n * 100) AS idx
                         FROM (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d0
                         CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d1
                         CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d2
                     ) seq
                     WHERE seq.idx < LEAST(JSON_LENGTH(ri.subcat_details), 1000)
                       AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, ']'))) = 'OBJECT'
                       AND JSON_TYPE(JSON_EXTRACT(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id'))) IN ('INTEGER', 'STRING')
                       AND JSON_VALUE(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id')) REGEXP '\\A[1-9][0-9]*\\z'
                 )
                THEN 'cat_b2_detail_rap_subcat_details'
            WHEN r.id IS NOT NULL
                 AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
                 AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
                 AND ri.subcategory_id IS NULL
                 AND (ri.subcat_details IS NULL OR TRIM(ri.subcat_details) = '' OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0))
                THEN 'NEEDS_MANUAL_REVIEW'
            ELSE 'NEEDS_MANUAL_REVIEW'
        END AS rule_applied,

        CONCAT(
            '{"request_id":', COALESCE(ri.request_id, 'null'),
            ',"request_exists":', IF(r.id IS NOT NULL, 'true', 'false'),
            ',"request_type":', IF(r.request_type IS NULL, 'null', JSON_QUOTE(r.request_type)),
            ',"subcategory_id":', COALESCE(ri.subcategory_id, 'null'),
            ',"item_type":', IF(ri.item_type IS NULL, 'null', JSON_QUOTE(ri.item_type)),
            ',"item_code":', IF(ri.item_code IS NULL, 'null', JSON_QUOTE(ri.item_code)),
            ',"subcat_details_valid_json":', IF(ri.subcat_details IS NULL, 'null', IF(JSON_VALID(ri.subcat_details)=1, 'true', 'false')),
            '}'
        ) AS notes
    FROM `request_items` ri
    LEFT JOIN `requests` r ON ri.request_id = r.id
    WHERE ri.allocation_scope IS NULL
      AND NOT EXISTS (
          SELECT 1
          FROM `migration_backfill_audit` mba
          WHERE mba.migration_name = '02_backfill_allocation_scope_v3_1'
            AND mba.table_name = 'request_items'
            AND mba.record_id = ri.id
      )
) classified;

-- -----------------------------------------------------------------------------
-- STEP 2: Apply UPDATE strictly ONLY for audited Category A, B1, and B2 rows.
--         Category C and Category D remain allocation_scope = NULL until
--         explicit manual decision is documented in migration_backfill_audit.
-- -----------------------------------------------------------------------------
UPDATE `request_items` ri
JOIN `migration_backfill_audit` mba
  ON mba.table_name = 'request_items'
 AND mba.record_id = ri.id
 AND mba.migration_name = '02_backfill_allocation_scope_v3_1'
SET ri.allocation_scope = mba.new_value
WHERE ri.allocation_scope IS NULL
  AND mba.category_code IN ('A', 'B1', 'B2')
  AND mba.new_value IN ('non_rab', 'detail_rap');

COMMIT;

