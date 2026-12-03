<?php
/**
 * Fase 2 Unit & Core Engine Verification Suite
 * Covers: Largest Remainder Method, Simulasi 7.3 (#22), Simulasi 7.4 & Symmetric Actualization (#33),
 * Scenarios #6, #7, #8, #9, #23 (3 zero-RAP subcats), #28 (duplicateProject), #29 & #34 (live PHP vs MariaDB 10.4 SQL),
 * #30 (Excl./Inc. PPN consistency), and Mathematical Invariants #1–#6, #8, #9.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$passCount = 0;
function ok($cond, string $msg): void {
    global $passCount;
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$msg}\n");
        exit(1);
    }
    $passCount++;
    echo "  [PASS] {$msg}\n";
}

function assertApprox(float $actual, float $expected, string $msg, float $eps = 0.005): void {
    ok(abs($actual - $expected) <= $eps, "{$msg} (actual=" . number_format($actual, 2, '.', '') . ", expected=" . number_format($expected, 2, '.', '') . ")");
}

echo "=== 1. Largest Remainder Method (Integer Cents & Caps) ===\n";
$dist1 = distributeCentsLargestRemainder(100, ['a' => 1, 'b' => 1, 'c' => 1]);
ok($dist1 === ['a' => 34, 'b' => 33, 'c' => 33] && array_sum($dist1) === 100, "100 cents / 3 equal weights -> [34, 33, 33] deterministic tie-break");

$dist2 = distributeCentsLargestRemainder(1000, ['a' => 50, 'b' => 50, 'c' => 50], ['a' => 100, 'b' => 600, 'c' => 600]);
ok($dist2['a'] === 100 && $dist2['b'] === 450 && $dist2['c'] === 450 && array_sum($dist2) === 1000, "Capped Largest Remainder redistributes excess cleanly without exceeding cap");

echo "\n=== 2. Scenario #22: Simulasi 7.3 (Zero Cross-Component Contamination & Exact Variance) ===\n";
$subcats73 = [
    ['id' => 101, 'target_upah' => 40000000, 'target_material' => 60000000, 'target_alat' => 0],
    ['id' => 102, 'target_upah' => 60000000, 'target_material' => 40000000, 'target_alat' => 0],
];
$reqs73 = [
    ['id' => 1, 'request_number' => 'REQ-1', 'request_type' => 'rab', 'status' => 'approved', 'target_week' => 1, 'is_actualized' => 0],
    ['id' => 2, 'request_number' => 'REQ-2', 'request_type' => 'rab', 'status' => 'approved', 'target_week' => 2, 'is_actualized' => 0],
    ['id' => 3, 'request_number' => 'REQ-3', 'request_type' => 'rab', 'status' => 'approved', 'target_week' => 3, 'is_actualized' => 0],
];
$items73 = [
    1 => [
        ['id' => 1, 'allocation_scope' => 'detail_rap', 'subcategory_id' => 101, 'item_type' => 'upah', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 40000000],
        ['id' => 2, 'allocation_scope' => 'detail_rap', 'subcategory_id' => 101, 'item_type' => 'material', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 20000000],
    ],
    2 => [
        ['id' => 3, 'allocation_scope' => 'global_rap', 'subcategory_id' => null, 'item_type' => 'upah', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 80000000],
        ['id' => 4, 'allocation_scope' => 'global_rap', 'subcategory_id' => null, 'item_type' => 'material', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 40000000],
    ],
    3 => [
        ['id' => 5, 'allocation_scope' => 'global_rap', 'subcategory_id' => null, 'item_type' => 'alat', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 10000000],
    ],
];
$res73 = runTwoPassAllocationEngine($subcats73, $reqs73, $items73);
assertApprox($res73['spending'][101], 93000000, "Sub A.1 Total Realisasi = Rp93 Jt");
assertApprox($res73['spending'][102], 97000000, "Sub B.1 Total Realisasi = Rp97 Jt");
assertApprox($res73['totals']['grand_direct_excl_ppn'], 190000000, "Total Realisasi = Rp190 Jt (exact conservation)");
assertApprox($res73['spending'][101] - 100000000, -7000000, "Sub A.1 Variance (Realisasi - Target) = -Rp7 Jt");
assertApprox($res73['spending'][102] - 100000000, -3000000, "Sub B.1 Variance (Realisasi - Target) = -Rp3 Jt");
assertApprox($res73['totals']['grand_direct_excl_ppn'] - 200000000, -10000000, "Total Variance = -Rp10 Jt");
assertApprox($res73['totals']['direct_by_component']['upah'] - 100000000, 20000000, "Component Variance Upah = +Rp20 Jt");
assertApprox($res73['totals']['direct_by_component']['material'] - 100000000, -40000000, "Component Variance Material = -Rp40 Jt");
assertApprox($res73['totals']['direct_by_component']['alat'] - 0, 10000000, "Component Variance Alat = +Rp10 Jt");
assertApprox($res73['quick_within_cap'][101]['material'], 20000000, "Overflow Upah did NOT contaminate Material within-cap A.1 (20 Jt)");
assertApprox($res73['quick_within_cap'][102]['material'], 20000000, "Overflow Upah did NOT contaminate Material within-cap B.1 (20 Jt)");
assertApprox($res73['quick_overbudget'][101]['upah'], 8000000, "Quick Overbudget Upah A.1 = 8 Jt");
assertApprox($res73['quick_overbudget'][102]['upah'], 12000000, "Quick Overbudget Upah B.1 = 12 Jt");
assertApprox($res73['quick_cross_absorbed'][101]['alat'], 5000000, "Cross-Absorbed Alat A.1 = 5 Jt");
assertApprox($res73['quick_cross_absorbed'][102]['alat'], 5000000, "Cross-Absorbed Alat B.1 = 5 Jt");
assertApprox($res73['totals']['within_cap_total'] + $res73['totals']['detail_net_total'] + $res73['totals']['quick_overbudget_total'], 190000000, "Invariant #3: Within-cap + Detail + Overbudget = 190 Jt");
ok(empty($res73['anomalies']), "Zero anomalies on clean Simulasi 7.3");

// Verify order-invariance: shuffling subcategory input? No, deterministic ordering is guaranteed by SQL ORDER BY,
// and shuffling request_items order within same request produces identical results!
$items73Shuffled = $items73;
$items73Shuffled[2] = array_reverse($items73Shuffled[2]);
$res73Shuf = runTwoPassAllocationEngine($subcats73, $reqs73, $items73Shuffled);
ok($res73['spending'] === $res73Shuf['spending'] && $res73['breakdown'] === $res73Shuf['breakdown'], "Deterministic distribution invariant to item order");

echo "\n=== 3. Scenario #33: Simulasi 7.4 & Symmetric Actualization Component Isolation ===\n";
$subcats74 = [['id' => 201, 'target_upah' => 50000000, 'target_material' => 50000000, 'target_alat' => 50000000]];
$reqs74 = [[
    'id' => 10, 'request_number' => 'REQ-ACT-ISO', 'request_type' => 'rab', 'status' => 'approved', 'target_week' => 1,
    'is_actualized' => 1, 'remaining_upah' => 15000000, 'remaining_material' => 0, 'remaining_alat' => 2000000
]];
$items74 = [
    10 => [
        ['id' => 1, 'allocation_scope' => 'detail_rap', 'subcategory_id' => 201, 'item_type' => 'upah', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 10000000],
        ['id' => 2, 'allocation_scope' => 'detail_rap', 'subcategory_id' => 201, 'item_type' => 'material', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 20000000],
    ],
];
$res74 = runTwoPassAllocationEngine($subcats74, $reqs74, $items74);
assertApprox($res74['breakdown'][201]['upah'], 0, "Simulasi 7.4: Nett Upah = Rp0");
assertApprox($res74['breakdown'][201]['material'], 20000000, "Simulasi 7.4: Nett Material = Rp20 Jt (0% cross-component spillover!)");
assertApprox($res74['breakdown'][201]['alat'], 0, "Simulasi 7.4: Nett Alat = Rp0");
ok(count($res74['anomalies']) === 2, "Simulasi 7.4: Exactly 2 excess actualization anomalies recorded (Upah 5 Jt & Alat 2 Jt)");
assertApprox($res74['anomalies'][0]['excess'] + $res74['anomalies'][1]['excess'], 7000000, "Total excess anomaly = Rp7 Jt");

// Symmetric test: varying remaining_upah NEVER changes Nett Material or Nett Alat; mixed detail_rap + global_rap preserves LRM cents!
$reqsSymBase = [[
    'id' => 11, 'request_number' => 'REQ-SYM', 'request_type' => 'rab', 'status' => 'approved', 'target_week' => 1,
    'is_actualized' => 1, 'remaining_upah' => 0, 'remaining_material' => 3000000, 'remaining_alat' => 1000000
]];
$itemsSym = [
    11 => [
        ['id' => 1, 'allocation_scope' => 'detail_rap', 'subcategory_id' => 201, 'item_type' => 'upah', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 3333333.33],
        ['id' => 2, 'allocation_scope' => 'global_rap', 'subcategory_id' => null, 'item_type' => 'upah', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 6666666.67],
        ['id' => 3, 'allocation_scope' => 'global_rap', 'subcategory_id' => null, 'item_type' => 'material', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 10000000],
        ['id' => 4, 'allocation_scope' => 'detail_rap', 'subcategory_id' => 201, 'item_type' => 'alat', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 5000000],
    ],
];
$sym0 = runTwoPassAllocationEngine($subcats74, $reqsSymBase, $itemsSym);
$reqsSymUpah = $reqsSymBase;
$reqsSymUpah[0]['remaining_upah'] = 4000001.01; // non-round cents to exercise Largest Remainder Method!
$sym1 = runTwoPassAllocationEngine($subcats74, $reqsSymUpah, $itemsSym);
assertApprox($sym1['breakdown'][201]['upah'], 10000000 - 4000001.01, "LRM exact cent conservation across detail_rap + global_rap Upah");
assertApprox($sym1['breakdown'][201]['material'], $sym0['breakdown'][201]['material'], "Changing remaining_upah does NOT change Nett Material (diff = Rp0.00)");
assertApprox($sym1['breakdown'][201]['alat'], $sym0['breakdown'][201]['alat'], "Changing remaining_upah does NOT change Nett Alat (diff = Rp0.00)");

echo "\n=== 4. Scenarios #6, #7, #8, #9 & #23 (Zero-RAP Subcats, Overflow, Clamping, T_proj=0) ===\n";
// Scenario #23A: 1 RAP subcat + 3 zero-RAP subcats (X.1, X.2, X.3)
$subcats23A = [
    ['id' => 301, 'target_upah' => 10000000, 'target_material' => 0, 'target_alat' => 0],
    ['id' => 302, 'target_upah' => 0, 'target_material' => 0, 'target_alat' => 0],
    ['id' => 303, 'target_upah' => 0, 'target_material' => 0, 'target_alat' => 0],
    ['id' => 304, 'target_upah' => 0, 'target_material' => 0, 'target_alat' => 0],
];
$reqs23 = [['id' => 20, 'request_number' => 'REQ-Q23', 'request_type' => 'rab', 'status' => 'approved', 'target_week' => 1, 'is_actualized' => 0]];
$items23 = [20 => [['id' => 1, 'allocation_scope' => 'global_rap', 'subcategory_id' => null, 'item_type' => 'upah', 'work_type' => 'borongan', 'quantity' => 1, 'unit_price' => 15000000]]];
$res23A = runTwoPassAllocationEngine($subcats23A, $reqs23, $items23);
$rat23A = computeQuickConsumptionRatiosFromAllocation($res23A);
assertApprox($rat23A[301]['upah']['raw'], 1.5, "Sub 301 raw ratio = 1.5 (15 Jt / 10 Jt)");
assertApprox($rat23A[301]['upah']['eff'], 1.0, "Scenario #8: Sub 301 eff ratio clamped to 1.0 (sisaQty/Vol >= 0)");
assertApprox($rat23A[301]['upah']['overflow'], 0.5, "Sub 301 overflow ratio = 0.5 while 5 Jt overbudget preserved financially");
assertApprox($res23A['quick_overbudget'][301]['upah'], 5000000, "Scenario #7: Quick overbudget 5 Jt recorded on Sub 301");
foreach ([302, 303, 304] as $zSid) {
    assertApprox($rat23A[$zSid]['upah']['eff'], 0.0, "Scenario #23A: Zero-RAP subcat {$zSid} has r_eff = 0.0 (0% repeated volume deduction!)");
    assertApprox($res23A['spending'][$zSid], 0.0, "Scenario #23A: Zero-RAP subcat {$zSid} has spending = 0");
}

// Scenario #9 & #23B: Project with ONLY 3 zero-RAP subcategories (T_proj = 0)
$subcats23B = [
    ['id' => 401, 'target_upah' => 0, 'target_material' => 0, 'target_alat' => 0],
    ['id' => 402, 'target_upah' => 0, 'target_material' => 0, 'target_alat' => 0],
    ['id' => 403, 'target_upah' => 0, 'target_material' => 0, 'target_alat' => 0],
];
$res23B = runTwoPassAllocationEngine($subcats23B, $reqs23, $items23);
$rat23B = computeQuickConsumptionRatiosFromAllocation($res23B);
assertApprox($res23B['unallocated_overbudget']['total'], 15000000, "Scenario #9: T_proj=0 routes 100% (15 Jt) to unallocated_overbudget (no fake equal split)");
foreach ([401, 402, 403] as $zSid) {
    assertApprox($rat23B[$zSid]['upah']['eff'], 0.0, "Scenario #23B: Zero-RAP subcat {$zSid} retains 100% physical volume (r_eff=0.0)");
}

echo "\n=== 5. Scenarios #29 & #34: Live PHP vs MariaDB 10.4 SQL 4-State Parity ===\n";
$pdo = getDB();
$scopeSql = sqlAllocationScopeExpr('r', 'ri');
$nonRabSql = sqlNonRabItemCondition('r', 'ri');
$directSql = sqlDirectCostItemCondition('r', 'ri');
$ambigSql = sqlAmbiguousItemCondition('r', 'ri');

$liveRows = $pdo->query("
    SELECT ri.*, r.request_type,
           {$scopeSql} AS sql_scope,
           IF({$nonRabSql}, 1, 0) AS sql_is_nonrab,
           IF({$directSql}, 1, 0) AS sql_is_direct,
           IF({$ambigSql}, 1, 0) AS sql_is_ambig
    FROM request_items ri
    LEFT JOIN requests r ON ri.request_id = r.id
")->fetchAll(PDO::FETCH_ASSOC);

$mismatch = 0;
foreach ($liveRows as $row) {
    $php = classifyRequestItem($row);
    $sql = $row['sql_scope'];
    $mece = (int)$row['sql_is_nonrab'] + (int)$row['sql_is_direct'] + (int)$row['sql_is_ambig'];
    if ($php !== $sql || $mece !== 1 || (int)$row['sql_is_ambig'] !== 0) {
        $mismatch++;
    }
}
ok($mismatch === 0, "Scenario #29: Live pcm_db (" . count($liveRows) . " rows) PHP === SQL 4-state parity & MECE (mismatch=0, ambiguous=0)");

echo "\n=== 6. Scenario #30: Canonical Financial Summary (Excl./Inc. PPN) Consistency ===\n";
$projIds = $pdo->query("SELECT id FROM projects WHERE status = 'on_progress' LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
foreach ($projIds as $pid) {
    $sum = computeProjectFinancialSummary((int)$pid, true);
    $stats = calculateProjectRealtimeStats((int)$pid);
    $expectedGrandActual = round($sum['grand_direct_excl_ppn'] + $sum['non_rab_actual_excl_ppn'], 2);
    $expectedPpn = $expectedGrandActual * ($sum['ppn_percentage'] / 100.0);
    $expectedRounded = ceil(($expectedGrandActual + $expectedPpn) / 10) * 10;
    assertApprox($sum['grand_actual_excl_ppn'], $expectedGrandActual, "Project {$pid}: Direct + Non-RAB = Grand Actual Excl. PPN");
    assertApprox($sum['grand_actual_inc_ppn_rounded'], $expectedRounded, "Project {$pid}: Rounded Inc. PPN formula exact");
    assertApprox($stats['total_consolidated_actual'], $sum['grand_actual_excl_ppn'], "Project {$pid}: calculateProjectRealtimeStats matches canonical Excl. PPN");
    assertApprox($stats['net_project_margin'], $sum['rab_inc_ppn_rounded'] - $sum['grand_actual_inc_ppn_rounded'], "Project {$pid}: Margin apple-to-apple Inc. PPN vs Inc. PPN");
}

echo "\n=== 7. Scenario #28: duplicateProject() Integrity Test ===\n";
// Pick a real project with subcategories, create a cloned temp project, add quick request + idempotency_key + actual + FIFO ledger, then duplicate it!
$srcPid = (int)$pdo->query("
    SELECT p.id FROM projects p
    JOIN rab_categories rc ON rc.project_id = p.id
    JOIN rab_subcategories rs ON rs.category_id = rc.id
    WHERE p.status = 'on_progress'
    GROUP BY p.id LIMIT 1
")->fetchColumn();
$userId = (int)$pdo->query("SELECT id FROM users LIMIT 1")->fetchColumn();
$tmpProjA = null;
$tmpProjB = null;
try {
    $tmpProjA = duplicateProject($srcPid, 'TMP-DUP-SRC-' . time(), 'TMP-SRC-' . rand(1000,9999), $userId);
    ok($tmpProjA > 0, "Created temporary source project A (id={$tmpProjA})");
    $pdo->prepare("UPDATE projects SET status = 'on_progress' WHERE id = ?")->execute([$tmpProjA]);

    // Insert a Quick Request with idempotency_key and approve + actualize + consume FIFO on tmpProjA
    $idemKey = 'test_dup_idem_' . bin2hex(random_bytes(8));
    $cRes1 = createRequestTransaction([
        'project_id' => $tmpProjA,
        'entry_mode' => 'quick',
        'idempotency_key' => $idemKey,
        'target_week' => 1,
        'description' => 'Quick for dup test',
        'items' => [
            ['item_name' => 'Semen Cepat', 'item_type' => 'material', 'quantity' => 10, 'unit' => 'sak', 'unit_price' => 50000],
            ['item_name' => 'Biaya Tak Terduga', 'item_type' => 'non_rab', 'quantity' => 1, 'unit' => 'ls', 'unit_price' => 100000],
        ],
    ], null, $userId, null, true);
    ok($cRes1['success'] === true, "Created Quick Mixed request on temp source project A");
    $ap1 = processRequestApproval($cRes1['request_id'], 'approve', $userId);
    ok($ap1['success'] === true, "Approved request 1 on temp source project A");
    $act1 = saveActualizationTransaction($cRes1['request_id'], ['remaining_material' => 200000], null, $userId, null, true);
    ok($act1['success'] === true, "Saved actualization (remaining_material=200k) on temp source project A");

    $cRes2 = createRequestTransaction([
        'project_id' => $tmpProjA,
        'entry_mode' => 'quick',
        'idempotency_key' => 'test_dup_idem2_' . bin2hex(random_bytes(8)),
        'target_week' => 1,
        'items' => [['item_name' => 'Pasir Cepat', 'item_type' => 'material', 'quantity' => 1, 'unit' => 'truk', 'unit_price' => 300000]],
    ], null, $userId, null, true);
    $ap2 = processRequestApproval($cRes2['request_id'], 'approve', $userId);
    ok($ap2['success'] === true && abs($ap2['deduction_total'] - 200000) < 0.01, "Approved request 2 on temp source project A (FIFO deducted 200k)");

    // Now duplicate tmpProjA -> tmpProjB!
    $tmpProjB = duplicateProject($tmpProjA, 'TMP-DUP-CLONE-' . time(), 'TMP-CLN-' . rand(1000,9999), $userId);
    ok($tmpProjB > 0, "Duplicated project A -> B (id={$tmpProjB})");

    $nonNullIdem = (int)$pdo->query("SELECT COUNT(*) FROM requests WHERE project_id = {$tmpProjB} AND idempotency_key IS NOT NULL")->fetchColumn();
    ok($nonNullIdem === 0, "Scenario #28: Cloned project B has 0 non-NULL idempotency_key");

    $clonedLedgers = (int)$pdo->query("
        SELECT COUNT(*) FROM request_fifo_deductions f
        JOIN requests r ON f.target_request_id = r.id
        WHERE r.project_id = {$tmpProjB}
    ")->fetchColumn();
    ok($clonedLedgers === 0, "Scenario #28: Cloned project B has 0 request_fifo_deductions rows");

    $nonZeroConsumed = (int)$pdo->query("
        SELECT COUNT(*) FROM request_actuals ra
        JOIN requests r ON ra.request_id = r.id
        WHERE r.project_id = {$tmpProjB}
          AND (ra.consumed_upah != 0 OR ra.consumed_material != 0 OR ra.consumed_alat != 0)
    ")->fetchColumn();
    ok($nonZeroConsumed === 0, "Scenario #28: Cloned project B has consumed_* = 0.00 on all request_actuals");

    $quickPreserved = (int)$pdo->query("SELECT COUNT(*) FROM requests WHERE project_id = {$tmpProjB} AND entry_mode = 'quick'")->fetchColumn();
    $scopePreserved = (int)$pdo->query("
        SELECT COUNT(*) FROM request_items ri JOIN requests r ON ri.request_id = r.id
        WHERE r.project_id = {$tmpProjB} AND ri.allocation_scope IN ('global_rap', 'non_rab')
    ")->fetchColumn();
    ok($quickPreserved === 2 && $scopePreserved >= 3, "Scenario #28: Cloned project B preserves entry_mode='quick' and allocation_scope ('global_rap'/'non_rab')");

    // Verify subcat_details remapped to project B's own subcategories (none pointing to project A!)
    $bSubIds = array_flip(array_map('intval', $pdo->query("SELECT rs.id FROM rab_subcategories rs JOIN rab_categories rc ON rs.category_id = rc.id WHERE rc.project_id = {$tmpProjB}")->fetchAll(PDO::FETCH_COLUMN)));
    $bSdItems = $pdo->query("SELECT ri.subcat_details FROM request_items ri JOIN requests r ON ri.request_id = r.id WHERE r.project_id = {$tmpProjB} AND ri.subcat_details IS NOT NULL AND ri.subcat_details != ''")->fetchAll(PDO::FETCH_COLUMN);
    $badRemap = 0;
    foreach ($bSdItems as $sdJson) {
        $dec = json_decode($sdJson, true);
        if (is_array($dec)) {
            foreach ($dec as $el) {
                if (isset($el['subcategory_id']) && !isset($bSubIds[(int)$el['subcategory_id']])) {
                    $badRemap++;
                }
            }
        }
    }
    ok($badRemap === 0, "Scenario #28: All subcat_details JSON subcategory_id values remapped to cloned project B");
} finally {
    $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
    foreach ([$tmpProjB, $tmpProjA] as $dp) {
        if ($dp) {
            $pdo->prepare("DELETE ri FROM request_items ri JOIN requests r ON ri.request_id = r.id WHERE r.project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE ra FROM request_actuals ra JOIN requests r ON ra.request_id = r.id WHERE r.project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE FROM requests WHERE project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE rs FROM rab_subcategories rs JOIN rab_categories rc ON rs.category_id = rc.id WHERE rc.project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE FROM rab_categories WHERE project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE FROM project_ahsp WHERE project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE FROM project_ahsp_rap WHERE project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE FROM project_items WHERE project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE FROM project_items_rap WHERE project_id = ?")->execute([$dp]);
            $pdo->prepare("DELETE FROM projects WHERE id = ?")->execute([$dp]);
        }
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS=1");
}

echo "\n=== ALL FASE 2 UNIT & CORE ENGINE TESTS PASSED ({$passCount} assertions) ===\n";
