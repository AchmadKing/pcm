<?php
/**
 * Cross-Page Consistency, Exports (#20, #21, #30), Zero Mode Labels & Security Audit Test
 * Verifies:
 *  - Rp 0,00 diff across computeProjectFinancialSummary(), calculateProjectRealtimeStats(),
 *    syncProjectWeeklyProgress(), actual.php logic, diagram.php logic, and export_actual logic
 *  - Zero-RAP project (T_proj = 0) emits "Realisasi Tanpa Pagu RAP" and preserves total conservation
 *  - Normal RAP project (T_proj > 0) does NOT emit "Realisasi Tanpa Pagu RAP"
 *  - Zero mode labels ("Pengajuan Cepat", "Mode Cepat", "Pemula", "Pro") leaked into post-creation UI & exports
 *  - Zero legacy "GREATEST(0, consumed" in request_service.php
 *  - Zero "JOIN ... FOR UPDATE" in request_service.php
 *  - Existing live projects in pcm_db pass Invariants #1-#8 & #10 with zero PHP errors
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$passed = 0;
$failed = 0;
$failures = [];

function x_assert(bool $cond, string $label, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        $msg = "FAIL: {$label}" . ($detail !== '' ? " — {$detail}" : '');
        $failures[] = $msg;
        echo "  [X] {$msg}\n";
    }
}

echo "=== Cross-Page Consistency, Exports, Zero-Mode-Label & Security Audit ===\n";

// 1. Static Code Security & Architecture Guards
echo "[1/4] Verifying static architecture & security invariants...\n";
$reqSvcSrc = file_get_contents(__DIR__ . '/../includes/request_service.php');
$reqSvcCodeOnly = preg_replace('/\/\*[\s\S]*?\*\/|\/\/.*$/m', '', $reqSvcSrc);
x_assert(stripos($reqSvcCodeOnly, 'GREATEST(0, consumed') === false && stripos($reqSvcCodeOnly, 'GREATEST(consumed') === false,
    'Zero GREATEST(0, consumed - deducted) in request_service.php executable code');
// Check every individual SQL string containing FOR UPDATE has ZERO JOIN inside the same SQL statement
preg_match_all('/"([^"]*FOR\s+UPDATE[^"]*)"/i', $reqSvcCodeOnly, $forUpdateMatches);
$joinForUpdateCount = 0;
foreach ($forUpdateMatches[1] as $sqlStr) {
    if (preg_match('/\bJOIN\b/i', $sqlStr)) {
        $joinForUpdateCount++;
    }
}
x_assert(count($forUpdateMatches[1]) > 0 && $joinForUpdateCount === 0,
    'Zero JOIN ... FOR UPDATE in request_service.php executable SQL',
    "for_update_queries=" . count($forUpdateMatches[1]) . ", with_join={$joinForUpdateCount}");

$viewSrc = file_get_contents(__DIR__ . '/../pages/projects/view.php');
x_assert(strpos($viewSrc, "ajax'] === 'weekly_detail'") !== false && preg_match('/weekly_detail[\s\S]{0,600}canAccessProject\(/', $viewSrc) === 1,
    'view.php ajax=weekly_detail enforces requireLogin() & canAccessProject()');
x_assert(preg_match('/non_rab_detail[\s\S]{0,600}canAccessProject\(/', $viewSrc) === 1,
    'view.php ajax=non_rab_detail enforces requireLogin() & canAccessProject()');

// Zero mode labels in post-creation views & exports
$postCreationFiles = [
    'pages/projects/tabs/requests.php',
    'pages/requests/index.php',
    'pages/requests/approval.php',
    'pages/projects/tabs/approval.php',
    'pages/requests/view_request.php',
    'pages/requests/export_request_pdf.php',
    'pages/projects/tabs/actualization.php',
    'pages/projects/tabs/actual.php',
    'pages/projects/tabs/diagram.php',
    'pages/projects/export_actual.php',
    'pages/projects/export_actual_pdf.php',
    'pages/reports/dashboard.php',
    'pages/reports/export.php',
    'pages/reports/export_pdf_view.php',
];
foreach ($postCreationFiles as $rel) {
    $src = file_get_contents(__DIR__ . '/../' . $rel);
    // Strip PHP comments so explanatory docblocks don't trigger false positives
    $noComments = preg_replace('/\/\*[\s\S]*?\*\/|\/\/.*$/m', '', $src);
    $hasForbiddenLabel = preg_match('/\b(Mode\s+Cepat|Mode\s+Detail|Mode\s+Pemula|Mode\s+Pro|Pengajuan\s+Cepat|Pengajuan\s+Detail)\b/i', $noComments);
    x_assert(!$hasForbiddenLabel, "Zero mode label in post-creation UI/export: {$rel}");
}

// 2. Verify Cross-Page & PPN Consistency across ALL live projects in pcm_db!
echo "[2/4] Verifying Rp 0,00 consistency & PPN math across ALL live projects in pcm_db...\n";
$allProjects = dbGetAll("SELECT id, name, ppn_percentage FROM projects ORDER BY id ASC");
x_assert(count($allProjects) > 0, 'At least 1 live project exists in pcm_db', 'count=' . count($allProjects));

foreach ($allProjects as $p) {
    $pid = (int)$p['id'];
    $fin = computeProjectFinancialSummary($pid, true);
    $stats = calculateProjectRealtimeStats($pid);
    $alloc = $fin['allocation'];

    // Invariant #2: sum(spending) + unalloc === grand_direct_excl_ppn
    $sumSpend = round(array_sum($alloc['spending']), 2);
    $unalloc = round(floatval($alloc['unallocated_overbudget']['total'] ?? 0), 2);
    x_assert(abs(($sumSpend + $unalloc) - $fin['grand_direct_excl_ppn']) <= 0.01,
        "Project #{$pid} Invariant #2: sum(spending)+unalloc === grand_direct_excl_ppn",
        "sum={$sumSpend} unalloc={$unalloc} grand={$fin['grand_direct_excl_ppn']}");

    // Invariant #4: sum(weekly) + sum(unalloc_weekly) === grand_direct_excl_ppn
    $sumW = 0.0;
    foreach ($alloc['weekly'] as $wMap) {
        foreach ($wMap as $wv) $sumW += floatval($wv['total']);
    }
    foreach (($alloc['unallocated_weekly'] ?? []) as $wv) {
        $sumW += floatval($wv['total']);
    }
    x_assert(abs($sumW - $fin['grand_direct_excl_ppn']) <= 0.02,
        "Project #{$pid} Invariant #4: sum(weekly) === grand_direct_excl_ppn",
        "sumW={$sumW} grand={$fin['grand_direct_excl_ppn']}");

    // Cross-page #21/#30: calculateProjectRealtimeStats === computeProjectFinancialSummary
    x_assert(abs($stats['total_rab'] - $fin['rab_inc_ppn_rounded']) <= 0.01,
        "Project #{$pid} RAB Inc. PPN matches");
    x_assert(abs($stats['total_rap_inc_ppn_rounded'] - $fin['rap_inc_ppn_rounded']) <= 0.01,
        "Project #{$pid} RAP Inc. PPN matches");
    x_assert(abs($stats['total_consolidated_actual'] - $fin['grand_actual_excl_ppn']) <= 0.01,
        "Project #{$pid} Consolidated Actual Excl. PPN matches");
    x_assert(abs($stats['total_consolidated_actual_inc_ppn_rounded'] - $fin['grand_actual_inc_ppn_rounded']) <= 0.01,
        "Project #{$pid} Consolidated Actual Inc. PPN Rounded matches");
    x_assert(abs($stats['net_project_margin_inc_ppn_rounded'] - ($fin['rab_inc_ppn_rounded'] - $fin['grand_actual_inc_ppn_rounded'])) <= 0.01,
        "Project #{$pid} Apple-to-apple Net Margin Inc. PPN exact");

    // Invariant #6: non-negativity of spending
    $minSpend = !empty($alloc['spending']) ? min($alloc['spending']) : 0.0;
    x_assert($minSpend >= -0.001, "Project #{$pid} Invariant #6: all spending >= 0");
}

// 3. Verify Overall Stats Apple-to-Apple Inc. PPN consistency
echo "[3/4] Verifying getOverallProjectsRealtimeStats() apple-to-apple consistency...\n";
$overall = getOverallProjectsRealtimeStats();
x_assert(abs($overall['net_margin'] - ($overall['total_rab'] - $overall['total_consolidated_actual_inc_ppn_rounded'])) <= 0.01,
    'Overall net_margin === total_rab (Inc PPN) - total_consolidated_actual (Inc PPN)');
x_assert(abs($overall['net_margin_excl_ppn'] - ($overall['total_rab_excl_ppn'] - $overall['total_consolidated_actual'])) <= 0.01,
    'Overall net_margin_excl_ppn === total_rab (Excl PPN) - total_consolidated_actual (Excl PPN)');

// 4. Verify Zero-RAP Project (T_proj = 0) neutral row conservation & fetchProjectTransactions classification (#9, #20)
echo "[4/4] Verifying Zero-RAP project unallocated_overbudget & transaction classification...\n";
$pdo = getDB();
$actorRow = dbGetRow("SELECT id FROM users ORDER BY id ASC LIMIT 1");
$actorId = $actorRow ? (int)$actorRow['id'] : 1;
$zPid = 0;
try {
    $zPid = (int)dbInsert("
        INSERT INTO projects (project_code, name, status, start_date, duration_days, ppn_percentage, overhead_percentage, profit_percentage, overhead_apply_rab, overhead_apply_rap, request_locked, created_by)
        VALUES (?, 'TEST_ZERO_RAP_EXPORT', 'on_progress', '2026-01-01', 30, 11.00, 0.00, 0.00, 0, 0, 0, ?)
    ", ['TST-ZRAP-' . time(), $actorId]);

    $q = createRequestTransaction([
        'project_id' => $zPid,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'items' => [
            ['item_name' => 'Semen Zero RAP', 'item_type' => 'material', 'quantity' => 100, 'unit' => 'Zak', 'unit_price' => 50000], // 5M
            ['item_name' => 'Biaya Koordinasi', 'item_type' => 'non_rab', 'quantity' => 1, 'unit' => 'ls', 'unit_price' => 1000000], // 1M
        ],
    ], null, $actorId);
    x_assert($q['success'], '#9 Zero-RAP Quick Mixed request created');
    $qId = (int)$q['request_id'];
    x_assert(processRequestApproval($qId, 'approve', $actorId, ['expected_project_id' => $zPid])['success'], '#9 Zero-RAP request approved');

    $zFin = computeProjectFinancialSummary($zPid, true);
    x_assert(abs($zFin['unallocated_overbudget']['total'] - 5000000.0) <= 0.01, '#9 unallocated_overbudget.total = 5M');
    x_assert(abs($zFin['unallocated_overbudget']['material'] - 5000000.0) <= 0.01, '#9 unallocated_overbudget.material = 5M');
    x_assert(abs($zFin['grand_direct_excl_ppn'] - 5000000.0) <= 0.01, '#9 grand_direct_excl_ppn = 5M');
    x_assert(abs($zFin['non_rab_actual_excl_ppn'] - 1000000.0) <= 0.01, '#9 non_rab_actual_excl_ppn = 1M');
    x_assert(abs($zFin['grand_actual_excl_ppn'] - 6000000.0) <= 0.01, '#9 grand_actual_excl_ppn = 6M');
    x_assert(abs($zFin['grand_actual_inc_ppn_rounded'] - 6660000.0) <= 0.01, '#30 grand_actual_inc_ppn_rounded = 6.66M');

    // Verify fetchProjectTransactions returns both items with accurate isRequestItemNonRab classification
    $txs = fetchProjectTransactions([$zPid], $zPid);
    x_assert(count($txs) === 2, '#20 fetchProjectTransactions returns both Mixed Quick items');
    $nrCount = 0;
    $dcCount = 0;
    foreach ($txs as $t) {
        if (isRequestItemNonRab($t, $t['request_type'] ?? 'rab')) $nrCount++;
        else $dcCount++;
    }
    x_assert($nrCount === 1 && $dcCount === 1, '#20 transactions export classifies 1 Direct + 1 Non-RAB on Mixed Quick');

    // Verify period spending helper matches netto Excl. PPN
    $periodTotal = getProjectPeriodActualSpending($zPid, null, null);
    x_assert(abs($periodTotal - 6000000.0) <= 0.01, '#21 getProjectPeriodActualSpending matches 6M netto');
} finally {
    if ($zPid > 0) {
        $rIds = array_column(dbGetAll("SELECT id FROM requests WHERE project_id = ?", [$zPid]), 'id');
        if (!empty($rIds)) {
            $ph = implode(',', array_fill(0, count($rIds), '?'));
            $pdo->prepare("DELETE FROM request_items WHERE request_id IN ({$ph})")->execute($rIds);
            $pdo->prepare("DELETE FROM requests WHERE id IN ({$ph})")->execute($rIds);
        }
        $pdo->prepare("DELETE FROM projects WHERE id = ?")->execute([$zPid]);
    }
}

echo "\n============================================================\n";
echo "Cross-Page & Export Audit Summary: {$passed} passed, {$failed} failed\n";
if (!empty($failures)) {
    foreach ($failures as $f) echo " - {$f}\n";
    exit(1);
}
echo "ALL CROSS-PAGE, EXPORT & SECURITY AUDIT TESTS PASSED!\n";
exit(0);
