<?php
/**
 * Migration Stage 0 (Read-Only): Pre-Migration Legacy Reconciliation Audit
 * PCC / PCM — Quick Request & Financial Integrity Support (V3.1)
 *
 * Classifies 100% of existing `request_items` into MECE Categories A, B1, B2, C, and D,
 * verifies zero silent drops (A + B1 + B2 + C + D === COUNT(request_items)),
 * computes pre-migration financial snapshot per project (Direct Cost, Non-RAB,
 * Category B2 double-counting amount, and legacy actualization remaining_c > gross_c),
 * and writes a JSON snapshot for Stage 3 reconciliation.
 *
 * Usage: php migrations/00_audit_legacy_reconciliation.php [--db=pcm_db] [--out=backup/pre_migration_reconciliation_snapshot.json]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/database.php';

function parseCliArg(array $argv, string $prefix, string $default): string {
    foreach ($argv as $arg) {
        if (strpos($arg, $prefix) === 0) {
            return substr($arg, strlen($prefix));
        }
    }
    return $default;
}

$dbName = parseCliArg($argv, '--db=', DB_NAME);
$outPath = parseCliArg($argv, '--out=', __DIR__ . '/../backup/pre_migration_reconciliation_snapshot.json');

$dsn = "mysql:host=" . DB_HOST . ";dbname={$dbName};charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$isEmptyExpr = "(ri.subcat_details IS NULL OR TRIM(ri.subcat_details) = '' OR (JSON_VALID(ri.subcat_details) = 1 AND JSON_TYPE(ri.subcat_details) = 'ARRAY' AND JSON_LENGTH(ri.subcat_details) = 0))";
$isValidJsonExpr = "(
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
          AND JSON_VALUE(ri.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id')) REGEXP '\\\\A[1-9][0-9]*\\\\z'
    )
)";

$itemTotalExpr = "((CASE WHEN COALESCE(ri.work_type, 'borongan') = 'harian' THEN COALESCE(ri.work_quantity, 0) * COALESCE(ri.work_duration, 1) ELSE COALESCE(ri.quantity, 0) END) * COALESCE(ri.unit_price, 0))";

$auditSql = "
SELECT
    ri.id,
    ri.request_id,
    r.project_id,
    r.request_number,
    r.status AS request_status,
    r.request_type,
    ri.subcategory_id,
    ri.item_code,
    ri.item_type,
    ri.item_name,
    {$itemTotalExpr} AS line_total,
    CASE
        WHEN r.id IS NOT NULL
             AND (
                 LOWER(TRIM(COALESCE(r.request_type, ''))) = 'non_rab'
                 OR (LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed') AND LOWER(TRIM(COALESCE(ri.item_type, ''))) = 'non_rab')
             )
             AND ri.subcategory_id IS NULL
             AND {$isEmptyExpr}
            THEN 'A'
        WHEN r.id IS NOT NULL
             AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
             AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
             AND ri.subcategory_id IS NOT NULL AND ri.subcategory_id > 0
             AND ({$isEmptyExpr} OR {$isValidJsonExpr})
            THEN 'B1'
        WHEN r.id IS NOT NULL
             AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
             AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
             AND ri.subcategory_id IS NULL
             AND {$isValidJsonExpr}
            THEN 'B2'
        WHEN r.id IS NOT NULL
             AND LOWER(TRIM(COALESCE(r.request_type, ''))) IN ('rab', 'mixed')
             AND LOWER(TRIM(COALESCE(ri.item_type, ''))) IN ('upah', 'material', 'alat')
             AND ri.subcategory_id IS NULL
             AND {$isEmptyExpr}
            THEN 'C'
        ELSE 'D'
    END AS category_code
FROM request_items ri
LEFT JOIN requests r ON ri.request_id = r.id
ORDER BY ri.id ASC
";

$rows = $pdo->query($auditSql)->fetchAll();
$totalInTable = (int)$pdo->query("SELECT COUNT(*) FROM request_items")->fetchColumn();

$counts = ['A' => 0, 'B1' => 0, 'B2' => 0, 'C' => 0, 'D' => 0];
$b2DoubleCountByProject = [];
$manualReviewRows = [];
$approvedByProjectPre = [];

foreach ($rows as $row) {
    $cat = $row['category_code'];
    $counts[$cat]++;
    $pid = (int)($row['project_id'] ?? 0);
    $amt = round((float)$row['line_total'], 2);

    if ($cat === 'B2' && ($row['request_status'] ?? '') === 'approved') {
        $b2DoubleCountByProject[$pid] = round(($b2DoubleCountByProject[$pid] ?? 0.0) + $amt, 2);
    }
    if ($cat === 'C' || $cat === 'D') {
        $manualReviewRows[] = [
            'item_id' => (int)$row['id'],
            'category' => $cat,
            'request_id' => $row['request_id'] !== null ? (int)$row['request_id'] : null,
            'request_number' => $row['request_number'],
            'request_type' => $row['request_type'],
            'subcategory_id' => $row['subcategory_id'],
            'item_code' => $row['item_code'],
            'item_type' => $row['item_type'],
            'item_name' => $row['item_name'],
        ];
    }

    if (($row['request_status'] ?? '') === 'approved' && $pid > 0) {
        if (!isset($approvedByProjectPre[$pid])) {
            $approvedByProjectPre[$pid] = [
                'legacy_non_rab_total' => 0.0,
                'cat_a_non_rab_total' => 0.0,
                'cat_b1_direct_gross' => 0.0,
                'cat_b2_double_counted' => 0.0,
            ];
        }
        // Pre-migration legacy Non-RAB SQL rule: request_type='non_rab' OR item_type='non_rab' OR subcategory_id IS NULL
        $isLegacyNonRab = (strtolower(trim((string)$row['request_type'])) === 'non_rab')
            || (strtolower(trim((string)$row['item_type'])) === 'non_rab')
            || ($row['subcategory_id'] === null);
        if ($isLegacyNonRab) {
            $approvedByProjectPre[$pid]['legacy_non_rab_total'] = round($approvedByProjectPre[$pid]['legacy_non_rab_total'] + $amt, 2);
        }
        if ($cat === 'A') {
            $approvedByProjectPre[$pid]['cat_a_non_rab_total'] = round($approvedByProjectPre[$pid]['cat_a_non_rab_total'] + $amt, 2);
        } elseif ($cat === 'B1') {
            $approvedByProjectPre[$pid]['cat_b1_direct_gross'] = round($approvedByProjectPre[$pid]['cat_b1_direct_gross'] + $amt, 2);
        } elseif ($cat === 'B2') {
            $approvedByProjectPre[$pid]['cat_b2_double_counted'] = round($approvedByProjectPre[$pid]['cat_b2_double_counted'] + $amt, 2);
        }
    }
}

$sumCategories = $counts['A'] + $counts['B1'] + $counts['B2'] + $counts['C'] + $counts['D'];
if ($sumCategories !== $totalInTable) {
    fwrite(STDERR, "FATAL: MECE invariant failed! sum($sumCategories) !== COUNT(request_items)($totalInTable)\n");
    exit(2);
}

// Audit legacy actualizations with remaining_c > gross_c (strict component isolation impact) & consumed > remaining
$actualRows = $pdo->query("
    SELECT ra.*, r.project_id, r.request_number, r.status, r.is_actualized
    FROM request_actuals ra
    JOIN requests r ON ra.request_id = r.id
    ORDER BY ra.id ASC
")->fetchAll();

$overConsumedLegacy = [];
$actualExceedsCompGross = [];
$grossStmt = $pdo->prepare("
    SELECT LOWER(TRIM(COALESCE(ri.item_type, ''))) AS comp,
           SUM({$itemTotalExpr}) AS gross_amt
    FROM request_items ri
    WHERE ri.request_id = ?
      AND (ri.subcategory_id IS NOT NULL OR {$isValidJsonExpr})
    GROUP BY LOWER(TRIM(COALESCE(ri.item_type, '')))
");

foreach ($actualRows as $ar) {
    foreach (['upah', 'material', 'alat'] as $c) {
        $rem = round((float)$ar['remaining_' . $c], 2);
        $con = round((float)$ar['consumed_' . $c], 2);
        if ($con > $rem + 0.001) {
            $overConsumedLegacy[] = [
                'actual_id' => (int)$ar['id'],
                'request_id' => (int)$ar['request_id'],
                'request_number' => $ar['request_number'],
                'component' => $c,
                'remaining' => $rem,
                'consumed' => $con,
            ];
        }
    }
    if ($ar['status'] === 'approved' && (int)$ar['is_actualized'] === 1) {
        $grossStmt->execute([$ar['request_id']]);
        $compGross = ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0];
        foreach ($grossStmt->fetchAll() as $g) {
            if (isset($compGross[$g['comp']])) {
                $compGross[$g['comp']] = round((float)$g['gross_amt'], 2);
            }
        }
        foreach (['upah', 'material', 'alat'] as $c) {
            $rem = round((float)$ar['remaining_' . $c], 2);
            if ($rem > $compGross[$c] + 0.001) {
                $actualExceedsCompGross[] = [
                    'actual_id' => (int)$ar['id'],
                    'project_id' => (int)$ar['project_id'],
                    'request_id' => (int)$ar['request_id'],
                    'request_number' => $ar['request_number'],
                    'component' => $c,
                    'gross' => $compGross[$c],
                    'remaining' => $rem,
                    'excess' => round($rem - $compGross[$c], 2),
                ];
            }
        }
    }
}

$snapshot = [
    'generated_at' => date('c'),
    'database' => $dbName,
    'mariadb_version' => $pdo->query("SELECT VERSION()")->fetchColumn(),
    'sql_mode' => $pdo->query("SELECT @@sql_mode")->fetchColumn(),
    'total_request_items' => $totalInTable,
    'category_counts' => $counts,
    'mece_check_passed' => ($sumCategories === $totalInTable),
    'manual_review_required_count' => $counts['C'] + $counts['D'],
    'manual_review_rows' => $manualReviewRows,
    'b2_double_count_by_project' => $b2DoubleCountByProject,
    'approved_by_project_pre' => $approvedByProjectPre,
    'over_consumed_legacy_count' => count($overConsumedLegacy),
    'over_consumed_legacy_rows' => $overConsumedLegacy,
    'actualization_exceeds_comp_gross_count' => count($actualExceedsCompGross),
    'actualization_exceeds_comp_gross_rows' => $actualExceedsCompGross,
];

$outDir = dirname($outPath);
if (!is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}
file_put_contents($outPath, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo "=== STAGE 0 LEGACY RECONCILIATION AUDIT ({$dbName}) ===\n";
echo "MariaDB Version   : {$snapshot['mariadb_version']}\n";
echo "Total Items       : {$totalInTable}\n";
echo "Category A (Non-RAB Auto)     : {$counts['A']}\n";
echo "Category B1 (Detail RAP Auto) : {$counts['B1']}\n";
echo "Category B2 (Double-Count Fix): {$counts['B2']}\n";
echo "Category C (Ambiguous Manual) : {$counts['C']}\n";
echo "Category D (Unexpected Manual): {$counts['D']}\n";
echo "MECE Check (Sum === Total)    : PASS ({$sumCategories} === {$totalInTable})\n";
echo "Legacy over_consumed entries  : " . count($overConsumedLegacy) . "\n";
echo "Legacy rem > comp_gross count : " . count($actualExceedsCompGross) . "\n";
echo "Snapshot saved to             : {$outPath}\n";

if (($counts['C'] + $counts['D']) > 0) {
    echo "WARNING: Found " . ($counts['C'] + $counts['D']) . " Category C/D row(s) requiring manual review before Stage 3 Go-Live!\n";
}
exit(0);
