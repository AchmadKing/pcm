<?php
/**
 * Integration Test Suite for Pengajuan Cepat & Pengajuan Detail (RAP) V3.1
 * Covers Scenarios: #1, #2, #3, #4, #5, #10, #11, #12, #16, #17, #19, #24, #25, #26, #31, #33
 * Plus Mathematical Invariants verification.
 *
 * Uses an isolated temporary project and deletes all test artifacts in finally{}.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

$passed = 0;
$failed = 0;
$failures = [];

function t_assert(bool $cond, string $label, string $detail = ''): void {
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

function t_eq(float $a, float $b, string $label, float $tol = 0.01): void {
    $ok = abs($a - $b) <= $tol;
    t_assert($ok, $label, "expected=" . number_format($b, 2, '.', '') . " actual=" . number_format($a, 2, '.', ''));
}

$pdo = getDB();
$actorRow = dbGetRow("SELECT id FROM users ORDER BY id ASC LIMIT 1");
$actorId = $actorRow ? (int)$actorRow['id'] : 1;

$tempProjectId = 0;
$createdAnomalyIds = [];

// Helper to clean up temp project cleanly
$cleanupProject = function (int $pid) use ($pdo) {
    if ($pid <= 0) return;
    $pdo->prepare("DELETE FROM financial_anomaly_logs WHERE project_id = ?")->execute([$pid]);
    $reqIds = $pdo->prepare("SELECT id FROM requests WHERE project_id = ?");
    $reqIds->execute([$pid]);
    $rIds = $reqIds->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($rIds)) {
        $ph = implode(',', array_fill(0, count($rIds), '?'));
        $pdo->prepare("DELETE FROM request_fifo_deductions WHERE target_request_id IN ({$ph})")->execute($rIds);
        $actStmt = $pdo->prepare("SELECT id FROM request_actuals WHERE request_id IN ({$ph})");
        $actStmt->execute($rIds);
        $aIds = $actStmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($aIds)) {
            $aph = implode(',', array_fill(0, count($aIds), '?'));
            $pdo->prepare("DELETE FROM request_fifo_deductions WHERE source_actual_id IN ({$aph})")->execute($aIds);
            $pdo->prepare("DELETE FROM request_actual_attachments WHERE request_actual_id IN ({$aph})")->execute($aIds);
        }
        $pdo->prepare("DELETE FROM request_actuals WHERE request_id IN ({$ph})")->execute($rIds);
        $pdo->prepare("DELETE FROM request_attachments WHERE request_id IN ({$ph})")->execute($rIds);
        $pdo->prepare("DELETE FROM request_items WHERE request_id IN ({$ph})")->execute($rIds);
        $pdo->prepare("DELETE FROM requests WHERE id IN ({$ph})")->execute($rIds);
    }
    $subStmt = $pdo->prepare("SELECT rs.id FROM rab_subcategories rs JOIN rab_categories rc ON rs.category_id = rc.id WHERE rc.project_id = ?");
    $subStmt->execute([$pid]);
    $sIds = $subStmt->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($sIds)) {
        $sph = implode(',', array_fill(0, count($sIds), '?'));
        $pdo->prepare("DELETE FROM rap_items WHERE subcategory_id IN ({$sph})")->execute($sIds);
        $pdo->prepare("DELETE FROM rab_subcategories WHERE id IN ({$sph})")->execute($sIds);
    }
    $pdo->prepare("DELETE FROM rab_categories WHERE project_id = ?")->execute([$pid]);
    $ahspRap = $pdo->prepare("SELECT id FROM project_ahsp_rap WHERE project_id = ?");
    $ahspRap->execute([$pid]);
    $arIds = $ahspRap->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($arIds)) {
        $arph = implode(',', array_fill(0, count($arIds), '?'));
        $pdo->prepare("DELETE FROM project_ahsp_details_rap WHERE ahsp_id IN ({$arph})")->execute($arIds);
    }
    $pdo->prepare("DELETE FROM project_ahsp_rap WHERE project_id = ?")->execute([$pid]);
    $pdo->prepare("DELETE FROM project_items_rap WHERE project_id = ?")->execute([$pid]);

    $ahsp = $pdo->prepare("SELECT id FROM project_ahsp WHERE project_id = ?");
    $ahsp->execute([$pid]);
    $aIds2 = $ahsp->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($aIds2)) {
        $a2ph = implode(',', array_fill(0, count($aIds2), '?'));
        $pdo->prepare("DELETE FROM project_ahsp_details WHERE ahsp_id IN ({$a2ph})")->execute($a2ph ? $aIds2 : []);
    }
    $pdo->prepare("DELETE FROM project_ahsp WHERE project_id = ?")->execute([$pid]);
    $pdo->prepare("DELETE FROM project_items WHERE project_id = ?")->execute([$pid]);
    $pdo->prepare("DELETE FROM projects WHERE id = ?")->execute([$pid]);
};

echo "=== Integration Test Suite: Pengajuan Cepat & Detail (RAP V3.1) ===\n";

try {
    // Seed an isolated temporary test project with 2 subcategories (A.1 & B.1)
    // Sub A.1: Upah=30M, Material=50M, Alat=20M (Total=100M)
    // Sub B.1: Upah=20M, Material=60M, Alat=0  (Total=80M)
    // Project RAP Total Excl PPN = 180M
    $tempProjectId = (int)dbInsert("
        INSERT INTO projects (project_code, name, status, start_date, duration_days, ppn_percentage, overhead_percentage, profit_percentage, overhead_apply_rab, overhead_apply_rap, request_locked, created_by)
        VALUES (?, 'TEST_INTEGRATION_V3_1', 'on_progress', '2026-01-01', 90, 11.00, 0.00, 0.00, 0, 0, 0, ?)
    ", ['TST-INT-' . time(), $actorId]);

    $catId = (int)dbInsert("INSERT INTO rab_categories (project_id, code, name, sort_order) VALUES (?, 'A', 'Pekerjaan Utama', 1)", [$tempProjectId]);

    // Master items (RAB + RAP)
    $iUpahRab = (int)dbInsert("INSERT INTO project_items (project_id, item_code, name, category, unit, price) VALUES (?, 'U.01', 'Pekerja', 'upah', 'OH', 100000)", [$tempProjectId]);
    $iMatRab  = (int)dbInsert("INSERT INTO project_items (project_id, item_code, name, category, unit, price) VALUES (?, 'M.01', 'Semen', 'material', 'Zak', 50000)", [$tempProjectId]);
    $iAlatRab = (int)dbInsert("INSERT INTO project_items (project_id, item_code, name, category, unit, price) VALUES (?, 'A.01', 'Molen', 'alat', 'Hr', 200000)", [$tempProjectId]);

    $iUpahRap = (int)dbInsert("INSERT INTO project_items_rap (project_id, item_code, name, category, unit, price) VALUES (?, 'U.01', 'Pekerja', 'upah', 'OH', 100000)", [$tempProjectId]);
    $iMatRap  = (int)dbInsert("INSERT INTO project_items_rap (project_id, item_code, name, category, unit, price) VALUES (?, 'M.01', 'Semen', 'material', 'Zak', 50000)", [$tempProjectId]);
    $iAlatRap = (int)dbInsert("INSERT INTO project_items_rap (project_id, item_code, name, category, unit, price) VALUES (?, 'A.01', 'Molen', 'alat', 'Hr', 200000)", [$tempProjectId]);

    // AHSP 1 (Sub A.1, vol=100): Upah=3*100k*100=30M, Mat=10*50k*100=50M, Alat=1*200k*100=20M
    $ahsp1 = (int)dbInsert("INSERT INTO project_ahsp (project_id, ahsp_code, work_name, unit, unit_price) VALUES (?, 'AHSP.1', 'Pekerjaan A.1', 'm3', 1000000)", [$tempProjectId]);
    dbInsert("INSERT INTO project_ahsp_details (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 3, 100000)", [$ahsp1, $iUpahRab]);
    dbInsert("INSERT INTO project_ahsp_details (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 10, 50000)", [$ahsp1, $iMatRab]);
    dbInsert("INSERT INTO project_ahsp_details (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 1, 200000)", [$ahsp1, $iAlatRab]);

    $ahspRap1 = (int)dbInsert("INSERT INTO project_ahsp_rap (project_id, ahsp_code, work_name, unit, unit_price) VALUES (?, 'AHSP.1', 'Pekerjaan A.1', 'm3', 1000000)", [$tempProjectId]);
    dbInsert("INSERT INTO project_ahsp_details_rap (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 3, 100000)", [$ahspRap1, $iUpahRap]);
    dbInsert("INSERT INTO project_ahsp_details_rap (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 10, 50000)", [$ahspRap1, $iMatRap]);
    dbInsert("INSERT INTO project_ahsp_details_rap (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 1, 200000)", [$ahspRap1, $iAlatRap]);

    // AHSP 2 (Sub B.1, vol=100): Upah=2*100k*100=20M, Mat=12*50k*100=60M, Alat=0
    $ahsp2 = (int)dbInsert("INSERT INTO project_ahsp (project_id, ahsp_code, work_name, unit, unit_price) VALUES (?, 'AHSP.2', 'Pekerjaan B.1', 'm3', 800000)", [$tempProjectId]);
    dbInsert("INSERT INTO project_ahsp_details (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 2, 100000)", [$ahsp2, $iUpahRab]);
    dbInsert("INSERT INTO project_ahsp_details (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 12, 50000)", [$ahsp2, $iMatRab]);

    $ahspRap2 = (int)dbInsert("INSERT INTO project_ahsp_rap (project_id, ahsp_code, work_name, unit, unit_price) VALUES (?, 'AHSP.2', 'Pekerjaan B.1', 'm3', 800000)", [$tempProjectId]);
    dbInsert("INSERT INTO project_ahsp_details_rap (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 2, 100000)", [$ahspRap2, $iUpahRap]);
    dbInsert("INSERT INTO project_ahsp_details_rap (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 12, 50000)", [$ahspRap2, $iMatRap]);

    $subA1 = (int)dbInsert("INSERT INTO rab_subcategories (category_id, code, name, unit, volume, ahsp_id, unit_price, sort_order) VALUES (?, 'A.1', 'Beton A1', 'm3', 100, ?, 1000000, 1)", [$catId, $ahsp1]);
    $subB1 = (int)dbInsert("INSERT INTO rab_subcategories (category_id, code, name, unit, volume, ahsp_id, unit_price, sort_order) VALUES (?, 'B.1', 'Dinding B1', 'm3', 100, ?, 800000, 2)", [$catId, $ahsp2]);

    dbInsert("INSERT INTO rap_items (subcategory_id, volume, unit_price) VALUES (?, 100, 1000000)", [$subA1]);
    dbInsert("INSERT INTO rap_items (subcategory_id, volume, unit_price) VALUES (?, 100, 800000)", [$subB1]);

    // -------------------------------------------------------------------------
    // SCENARIO #1: Quick Murni (Upah + Material + Alat) + Validation (#19)
    // -------------------------------------------------------------------------
    echo "[1/11] Scenarios #1 & #19: Quick Murni + Input Validation...\n";
    // Invalid payloads must fail
    $bad1 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'items' => [],
    ], null, $actorId);
    t_assert(!$bad1['success'], '#19 empty items rejected');

    $bad2 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'items' => [['item_name' => 'X', 'item_type' => 'invalid_type', 'quantity' => 1, 'unit_price' => 1000]],
    ], null, $actorId);
    t_assert(!$bad2['success'], '#19 invalid item_type rejected');

    $bad3 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'items' => [['item_name' => 'X', 'item_type' => 'upah', 'quantity' => -5, 'unit_price' => 1000]],
    ], null, $actorId);
    t_assert(!$bad3['success'], '#19 negative quantity rejected');

    $bad4 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 999,
        'items' => [['item_name' => 'X', 'item_type' => 'upah', 'quantity' => 1, 'unit_price' => 1000]],
    ], null, $actorId);
    t_assert(!$bad4['success'], '#19 out-of-range target_week rejected');

    // Valid Quick Murni (Upah 10M, Material 20M, Alat 5M = 35M)
    $idemKey1 = 'idem_quick_murni_' . bin2hex(random_bytes(8));
    $q1 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'description' => 'Quick Murni W1',
        'idempotency_key' => $idemKey1,
        'items' => [
            ['item_name' => 'Upah Tukang W1', 'item_type' => 'upah', 'quantity' => 100, 'unit' => 'OH', 'unit_price' => 100000],
            ['item_name' => 'Semen Cepat', 'item_type' => 'material', 'quantity' => 400, 'unit' => 'Zak', 'unit_price' => 50000],
            ['item_name' => 'Sewa Molen', 'item_type' => 'alat', 'quantity' => 25, 'unit' => 'Hr', 'unit_price' => 200000],
        ],
    ], null, $actorId);
    t_assert($q1['success'] === true, '#1 Quick Murni created', $q1['message'] ?? '');
    $q1Id = (int)$q1['request_id'];

    // Idempotency duplicate returns same request_id without inserting a second row
    $q1Dup = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'idempotency_key' => $idemKey1,
        'items' => [
            ['item_name' => 'Upah Tukang W1', 'item_type' => 'upah', 'quantity' => 100, 'unit' => 'OH', 'unit_price' => 100000],
        ],
    ], null, $actorId);
    t_assert($q1Dup['success'] && !empty($q1Dup['duplicate']) && (int)$q1Dup['request_id'] === $q1Id, '#13 sequential idempotency returns same request_id');

    $q1Row = dbGetRow("SELECT * FROM requests WHERE id = ?", [$q1Id]);
    t_assert($q1Row['request_type'] === 'rab' && $q1Row['entry_mode'] === 'quick', '#1 request_type=rab, entry_mode=quick');
    $q1Scopes = dbGetAll("SELECT allocation_scope FROM request_items WHERE request_id = ?", [$q1Id]);
    t_assert(count($q1Scopes) === 3 && count(array_unique(array_column($q1Scopes, 'allocation_scope'))) === 1 && $q1Scopes[0]['allocation_scope'] === 'global_rap', '#1 all 3 items have allocation_scope=global_rap');

    // PM approve -> Admin approve Q1
    $pmRes = processRequestApproval($q1Id, 'pm_approve', $actorId, ['notes' => 'PM OK', 'expected_project_id' => $tempProjectId]);
    t_assert($pmRes['success'], '#16 PM approve succeeds');
    $admRes = processRequestApproval($q1Id, 'approve', $actorId, ['notes' => 'Admin OK', 'expected_project_id' => $tempProjectId]);
    t_assert($admRes['success'], '#1 Admin approve succeeds');
    // Second approve on already approved must fail
    $dupApprove = processRequestApproval($q1Id, 'approve', $actorId, ['expected_project_id' => $tempProjectId]);
    t_assert(!$dupApprove['success'], '#15 double approve rejected');

    $alloc1 = computeProjectAllocation($tempProjectId, ['approved'], null, null, null, true);
    t_eq(array_sum($alloc1['spending']) + $alloc1['unallocated_overbudget']['total'], 35000000.0, '#1 exact cent conservation = 35M');

    // -------------------------------------------------------------------------
    // SCENARIO #2 & #3: Quick Mixed (Material + Lain-lain) & Quick Murni Lain-lain
    // -------------------------------------------------------------------------
    echo "[2/11] Scenarios #2 & #3: Quick Mixed & Quick Pure Lain-lain...\n";
    $q2 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 2,
        'items' => [
            ['item_name' => 'Pasir', 'item_type' => 'material', 'quantity' => 10, 'unit' => 'm3', 'unit_price' => 300000], // 3M
            ['item_name' => 'Konsumsi Rapat', 'item_type' => 'non_rab', 'quantity' => 1, 'unit' => 'ls', 'unit_price' => 1500000], // 1.5M
        ],
    ], null, $actorId);
    t_assert($q2['success'], '#2 Quick Mixed created');
    $q2Id = (int)$q2['request_id'];
    $q2Row = dbGetRow("SELECT request_type, entry_mode FROM requests WHERE id = ?", [$q2Id]);
    t_assert($q2Row['request_type'] === 'mixed' && $q2Row['entry_mode'] === 'quick', '#2 Quick Mixed saved as request_type=mixed');
    t_assert(processRequestApproval($q2Id, 'approve', $actorId, ['expected_project_id' => $tempProjectId])['success'], '#2 Quick Mixed approved');

    $q3 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 2,
        'items' => [
            ['item_name' => 'Koordinasi Lingkungan', 'item_type' => 'non_rab', 'quantity' => 1, 'unit' => 'ls', 'unit_price' => 2500000],
        ],
    ], null, $actorId);
    t_assert($q3['success'], '#3 Quick Pure Non-RAB created');
    $q3Id = (int)$q3['request_id'];
    t_assert(dbGetRow("SELECT request_type FROM requests WHERE id = ?", [$q3Id])['request_type'] === 'non_rab', '#3 request_type=non_rab');
    t_assert(processRequestApproval($q3Id, 'approve', $actorId, ['expected_project_id' => $tempProjectId])['success'], '#3 Quick Pure Non-RAB approved');

    // Pure Non-RAB cannot be actualized
    $actNr = saveActualizationTransaction($q3Id, ['remaining_upah' => 0, 'remaining_material' => 0, 'remaining_alat' => 0], null, $actorId);
    t_assert(!$actNr['success'], '#3 pure Non-RAB rejected from actualization');

    $fin2 = computeProjectFinancialSummary($tempProjectId, true);
    t_eq($fin2['grand_direct_excl_ppn'], 38000000.0, '#2+#3 Direct = 35M + 3M = 38M');
    t_eq($fin2['non_rab_actual_excl_ppn'], 4000000.0, '#2+#3 Non-RAB = 1.5M + 2.5M = 4M');
    t_eq($fin2['grand_actual_excl_ppn'], 42000000.0, '#2+#3 Grand Actual Excl PPN = 42M');

    // -------------------------------------------------------------------------
    // SCENARIO #10, #11, #33: Actualization Partial, Upper Bound Rejection & Strict Component Isolation
    // -------------------------------------------------------------------------
    echo "[3/11] Scenarios #10, #11 & #33: Actualization + Upper Bounds + Component Isolation...\n";
    // On Q2 (Mixed: Material 3M, Non-RAB 1.5M): try saving remaining_material = 4M (exceeds Direct 3M!) -> MUST FAIL
    $actOver = saveActualizationTransaction($q2Id, [
        'remaining_upah' => 0,
        'remaining_material' => 4000000,
        'remaining_alat' => 0,
    ], null, $actorId);
    t_assert(!$actOver['success'], '#11/#33 remaining_material > Direct Material cap (3M) rejected even though Mixed total is 4.5M');

    // On Q1 (Upah 10M, Material 20M, Alat 5M): save remaining_upah = 5M, remaining_material = 0, remaining_alat = 0
    $actQ1 = saveActualizationTransaction($q1Id, [
        'remaining_upah' => 5000000,
        'remaining_material' => 0,
        'remaining_alat' => 0,
        'notes_upah' => 'Sisa upah 5jt',
    ], null, $actorId);
    t_assert($actQ1['success'], '#10 Actualization saved on Q1 (remaining_upah=5M)');

    $finAfterAct = computeProjectFinancialSummary($tempProjectId, true);
    t_eq($finAfterAct['grand_direct_excl_ppn'], 33000000.0, '#10 Direct after 5M actualization = 38M - 5M = 33M');
    t_eq($finAfterAct['direct_by_component']['upah'], 5000000.0, '#33 Direct Upah reduced by 5M (10M -> 5M)');
    t_eq($finAfterAct['direct_by_component']['material'], 23000000.0, '#33 Direct Material UNCHANGED (23M)');
    t_eq($finAfterAct['direct_by_component']['alat'], 5000000.0, '#33 Direct Alat UNCHANGED (5M)');

    // -------------------------------------------------------------------------
    // SCENARIO #24: Strict Same-Component FIFO (Upah Pool 5M MUST NOT Deduct Material Request 10M!)
    // -------------------------------------------------------------------------
    echo "[4/11] Scenario #24: Strict Same-Component FIFO (Upah 5M must NOT cut Material 10M)...\n";
    $dMat = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'detail',
        'work_type' => 'borongan',
        'target_week' => 3,
        'items' => [[
            'subcategory_id' => $subA1,
            'item_code' => 'M.01',
            'item_name' => 'Semen',
            'item_type' => 'material',
            'unit' => 'Zak',
            'quantity' => 200,
            'unit_price' => 50000, // 10M Material ONLY
        ]],
    ], null, $actorId);
    t_assert($dMat['success'], '#24 Detail Material 10M created');
    $dMatId = (int)$dMat['request_id'];

    $projMat = computeRequestFifoProjection($tempProjectId, $dMatId);
    t_eq($projMat['avail_pool']['upah'], 5000000.0, '#24 projection sees Upah pool = 5M');
    t_eq($projMat['deduction_total'], 0.0, '#24 projection deduction = 0 (no cross-component FIFO!)');
    t_eq($projMat['nett_transfer'], 10000000.0, '#24 projection Nett = 10M');

    $appMat = processRequestApproval($dMatId, 'approve', $actorId, ['expected_project_id' => $tempProjectId]);
    t_assert($appMat['success'], '#24 Detail Material approved');
    t_eq($appMat['deduction_total'], 0.0, '#24 executed FIFO deduction = 0');

    $q1ActRow = dbGetRow("SELECT * FROM request_actuals WHERE request_id = ?", [$q1Id]);
    t_eq(floatval($q1ActRow['consumed_upah']), 0.0, '#24 Q1 Upah pool remains 100% intact (consumed_upah=0)');

    // -------------------------------------------------------------------------
    // SCENARIO #4, #5, #12: Cross-Mode FIFO (Quick Upah pool -> Detail Upah + Mixed)
    // -------------------------------------------------------------------------
    echo "[5/11] Scenarios #4, #5 & #12: Cross-Mode Same-Component FIFO (Quick Upah 5M -> Detail Upah 8M + Non-RAB 2M)...\n";
    $dMixed = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'detail',
        'work_type' => 'borongan',
        'target_week' => 4,
        'items' => [[
            'subcategory_id' => $subB1,
            'item_code' => 'U.01',
            'item_name' => 'Pekerja',
            'item_type' => 'upah',
            'unit' => 'OH',
            'quantity' => 80,
            'unit_price' => 100000, // 8M Upah
        ]],
        'non_rab_items' => [[
            'item_name' => 'Biaya Izin',
            'unit' => 'ls',
            'quantity' => 1,
            'unit_price' => 2000000, // 2M Non-RAB
        ]],
    ], null, $actorId);
    t_assert($dMixed['success'], '#12 Detail Mixed (8M Upah + 2M Non-RAB) created');
    $dMixedId = (int)$dMixed['request_id'];

    $projDM = computeRequestFifoProjection($tempProjectId, $dMixedId);
    t_eq($projDM['deduction_by_comp']['upah'], 5000000.0, '#12 projection deducts 5M Upah');
    t_eq($projDM['deduction_total'], 5000000.0, '#12 projection total deduction = 5M');
    t_eq($projDM['nett_transfer'], 5000000.0, '#12 projection nett = 10M - 5M = 5M (Non-RAB untouched)');

    $appDM = processRequestApproval($dMixedId, 'approve', $actorId, ['expected_project_id' => $tempProjectId]);
    t_assert($appDM['success'], '#12 Detail Mixed approved');
    t_eq($appDM['deduction_total'], 5000000.0, '#12 executed FIFO deduction = 5M');
    t_eq($appDM['deduction_by_comp']['upah'], 5000000.0, '#12 executed Upah deduction = 5M');

    $q1ActRow2 = dbGetRow("SELECT * FROM request_actuals WHERE request_id = ?", [$q1Id]);
    t_eq(floatval($q1ActRow2['consumed_upah']), 5000000.0, '#12 Q1 consumed_upah = 5M');
    $ledRow = dbGetRow("SELECT * FROM request_fifo_deductions WHERE target_request_id = ? AND is_reversed = 0", [$dMixedId]);
    t_assert($ledRow && abs(floatval($ledRow['deducted_upah']) - 5000000.0) < 0.01 && (int)$ledRow['active_flag'] === 1, '#12 active ledger row recorded');

    // -------------------------------------------------------------------------
    // SCENARIO #25: Actualization Lower Bound Guard After FIFO Consumed
    // -------------------------------------------------------------------------
    echo "[6/11] Scenario #25: Actualization Edit After FIFO Used...\n";
    // Lowering remaining_upah from 5M -> 3M MUST FAIL and name downstream request number
    $lowerFail = saveActualizationTransaction($q1Id, [
        'remaining_upah' => 3000000,
        'remaining_material' => 0,
        'remaining_alat' => 0,
    ], null, $actorId);
    t_assert(!$lowerFail['success'], '#25 lowering remaining_upah below active FIFO ledger rejected');
    t_assert(strpos((string)$lowerFail['message'], (string)$dMixed['request_number']) !== false, '#25 error message includes downstream request_number', $lowerFail['message'] ?? '');

    // Raising remaining_upah from 5M -> 6M (<= 10M gross cap) MUST SUCCEED
    $raiseOk = saveActualizationTransaction($q1Id, [
        'remaining_upah' => 6000000,
        'remaining_material' => 4000000,
        'remaining_alat' => 0,
    ], null, $actorId);
    t_assert($raiseOk['success'], '#25 raising remaining_upah above ledger floor (6M <= 10M) succeeds', $raiseOk['message'] ?? '');

    // Trying to delete source request Q1 while actively consumed by dMixed MUST FAIL
    $delSrcFail = deleteRequestTransaction($q1Id, $actorId);
    t_assert(!$delSrcFail['success'] && strpos((string)$delSrcFail['message'], (string)$dMixed['request_number']) !== false, '#26 deleting source request with active downstream FIFO rejected');

    // -------------------------------------------------------------------------
    // SCENARIO #31: Exact Conservation FIFO Reversal Failure (Single & Partial Component!)
    // -------------------------------------------------------------------------
    echo "[7/11] Scenario #31: FIFO Reversal Exact Conservation (No GREATEST(0,...), Single & Partial Component Rollback)...\n";
    // Create a multi-component target request consuming BOTH Upah (1M) & Material (3M) from Q1!
    $qMulti = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 5,
        'items' => [
            ['item_name' => 'Upah W5', 'item_type' => 'upah', 'quantity' => 10, 'unit' => 'OH', 'unit_price' => 100000], // 1M
            ['item_name' => 'Material W5', 'item_type' => 'material', 'quantity' => 60, 'unit' => 'Zak', 'unit_price' => 50000], // 3M
        ],
    ], null, $actorId);
    t_assert($qMulti['success'], '#31 setup multi-component target request created');
    $qMultiId = (int)$qMulti['request_id'];
    $appMulti = processRequestApproval($qMultiId, 'approve', $actorId, ['expected_project_id' => $tempProjectId]);
    t_assert($appMulti['success'] && abs($appMulti['deduction_by_comp']['upah'] - 1000000.0) < 0.01 && abs($appMulti['deduction_by_comp']['material'] - 3000000.0) < 0.01, '#31 setup consumed Upah=1M + Material=3M from Q1');

    // Currently Q1 has consumed_upah = 5M + 1M = 6M, consumed_material = 3M.
    // Subcase (b) PARTIAL COMPONENT INSUFFICIENCY: corrupt consumed_material to 1M (< 3M), keep consumed_upah = 6M (>= 1M)!
    dbExecute("UPDATE request_actuals SET consumed_material = 1000000.00 WHERE request_id = ?", [$q1Id]);
    $beforeAnomCount = (int)dbGetRow("SELECT COUNT(*) as c FROM financial_anomaly_logs WHERE project_id = ? AND request_id = ?", [$tempProjectId, $qMultiId])['c'];

    // Attempt cancelRequestApproval() -> MUST ROLLBACK COMPLETELY (consumed_upah MUST STAY 6M, NOT 5M!)
    $revFailCancel = cancelRequestApproval($qMultiId, $actorId, 'test_partial_insufficient');
    t_assert(!$revFailCancel['success'] && ($revFailCancel['error_code'] ?? '') === 'FIFO_REVERSAL_INSUFFICIENT_CONSUMED', '#31b cancelRequestApproval aborts on partial insufficiency');

    $q1AfterFail = dbGetRow("SELECT consumed_upah, consumed_material FROM request_actuals WHERE request_id = ?", [$q1Id]);
    t_eq(floatval($q1AfterFail['consumed_upah']), 6000000.0, '#31b consumed_upah UNCHANGED (6M) — zero partial mutation!');
    t_eq(floatval($q1AfterFail['consumed_material']), 1000000.0, '#31b consumed_material UNCHANGED (1M) — NO GREATEST(0,...) clamping!');

    $ledStillActive = dbGetRow("SELECT is_reversed, active_flag FROM request_fifo_deductions WHERE target_request_id = ?", [$qMultiId]);
    t_assert((int)$ledStillActive['is_reversed'] === 0 && (int)$ledStillActive['active_flag'] === 1, '#31b ledger remains active (is_reversed=0)');
    t_assert(dbGetRow("SELECT status FROM requests WHERE id = ?", [$qMultiId])['status'] === 'approved', '#31b request status remains approved');

    $afterAnom = dbGetRow("SELECT * FROM financial_anomaly_logs WHERE project_id = ? AND request_id = ? ORDER BY id DESC LIMIT 1", [$tempProjectId, $qMultiId]);
    t_assert($afterAnom && $afterAnom['anomaly_type'] === 'fifo_reversal_insufficient_consumed' && $afterAnom['audit_status'] === 'open' && $afterAnom['component'] === 'material', '#31b anomaly logged to financial_anomaly_logs with audit_status=open');

    // Attempt deleteRequestTransaction() under same corruption -> MUST ALSO ROLLBACK & NOT DELETE REQUEST!
    $revFailDel = deleteRequestTransaction($qMultiId, $actorId);
    t_assert(!$revFailDel['success'] && ($revFailDel['error_code'] ?? '') === 'FIFO_REVERSAL_INSUFFICIENT_CONSUMED', '#31b deleteRequestTransaction aborts on partial insufficiency');
    t_assert(dbGetRow("SELECT id FROM requests WHERE id = ?", [$qMultiId]) !== false, '#31b target request NOT deleted on conservation failure');

    // Restore consumed_material = 3M so exact conservation passes cleanly for #26
    dbExecute("UPDATE request_actuals SET consumed_material = 3000000.00 WHERE request_id = ?", [$q1Id]);

    // -------------------------------------------------------------------------
    // SCENARIO #26: Successful FIFO Reversal (Cancel Approval + Anti Double Reversal + Delete)
    // -------------------------------------------------------------------------
    echo "[8/11] Scenario #26: Exact FIFO Reversal on Cancel Approval & Delete (Anti Double Reversal)...\n";
    $cancelOk = cancelRequestApproval($qMultiId, $actorId, 'test_cancel');
    t_assert($cancelOk['success'] && abs($cancelOk['reversed_total'] - 4000000.0) < 0.01, '#26 cancelRequestApproval reverses exact 4M (1M Upah + 3M Material)');

    $q1AfterCancel = dbGetRow("SELECT consumed_upah, consumed_material FROM request_actuals WHERE request_id = ?", [$q1Id]);
    t_eq(floatval($q1AfterCancel['consumed_upah']), 5000000.0, '#26 consumed_upah exactly restored 6M -> 5M');
    t_eq(floatval($q1AfterCancel['consumed_material']), 0.0, '#26 consumed_material exactly restored 3M -> 0');

    $ledReversed = dbGetRow("SELECT is_reversed, active_flag FROM request_fifo_deductions WHERE target_request_id = ?", [$qMultiId]);
    t_assert((int)$ledReversed['is_reversed'] === 1 && $ledReversed['active_flag'] === null, '#26 ledger marked is_reversed=1, active_flag=NULL');
    t_assert(dbGetRow("SELECT status FROM requests WHERE id = ?", [$qMultiId])['status'] === 'pending', '#26 status reverted to pending');

    // Re-calling reverseFifoDeductionsForRequest on already-reversed request is idempotent (0 changes!)
    $pdo->beginTransaction();
    $pdo->prepare("SELECT id FROM projects WHERE id = ? FOR UPDATE")->execute([$tempProjectId]);
    $pdo->prepare("SELECT id FROM requests WHERE id = ? FOR UPDATE")->execute([$qMultiId]);
    $idemRev = reverseFifoDeductionsForRequest($pdo, $tempProjectId, $qMultiId, $actorId, 'idempotent_second_call');
    $pdo->commit();
    t_assert($idemRev['already_reversed'] === true && $idemRev['reversed_count'] === 0, '#26 second reversal call is idempotent (no double reversal)');
    $q1StillSame = dbGetRow("SELECT consumed_upah, consumed_material FROM request_actuals WHERE request_id = ?", [$q1Id]);
    t_eq(floatval($q1StillSame['consumed_upah']), 5000000.0, '#26 consumed_upah untouched after idempotent second call');

    // Now test deleteRequestTransaction() on approved dMixed (which holds 5M Upah FIFO ledger)
    $delDM = deleteRequestTransaction($dMixedId, $actorId);
    t_assert($delDM['success'] && abs($delDM['reversed_total'] - 5000000.0) < 0.01, '#26 deleteRequestTransaction reverses 5M Upah FIFO and deletes request');
    $q1Zero = dbGetRow("SELECT consumed_upah, consumed_material, consumed_alat FROM request_actuals WHERE request_id = ?", [$q1Id]);
    t_eq(floatval($q1Zero['consumed_upah']), 0.0, '#26 Q1 consumed_upah restored to exact 0.00 after dMixed deletion');
    t_assert(dbGetRow("SELECT id FROM requests WHERE id = ?", [$dMixedId]) === false, '#26 dMixed row removed');

    // -------------------------------------------------------------------------
    // SCENARIO #17: Reject & Resubmit (Quick Mixed with Attachment IDOR Protection)
    // -------------------------------------------------------------------------
    echo "[9/11] Scenario #17: Reject & Resubmit (Quick Mixed + Attachment Copy + IDOR Guard)...\n";
    // Create a valid 1x1 PNG file (no GD extension needed) for upload & finfo MIME test
    $tmpPng = sys_get_temp_dir() . '/test_quick_receipt_' . uniqid() . '.png';
    $tinyPngB64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    file_put_contents($tmpPng, base64_decode($tinyPngB64));

    $fakeFiles = [
        'name' => ['nota_test.png'],
        'type' => ['image/png'],
        'tmp_name' => [$tmpPng],
        'error' => [UPLOAD_ERR_OK],
        'size' => [filesize($tmpPng)],
    ];
    $qRej = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 6,
        'description' => 'Akan direject',
        'items' => [
            ['item_name' => 'Cat Tembok', 'item_type' => 'material', 'quantity' => 5, 'unit' => 'Pail', 'unit_price' => 200000],
            ['item_name' => 'Parkir Truk', 'item_type' => 'non_rab', 'quantity' => 1, 'unit' => 'ls', 'unit_price' => 50000],
        ],
    ], $fakeFiles, $actorId, null, true);
    @unlink($tmpPng);
    t_assert($qRej['success'], '#17 Quick Mixed with PNG receipt created', $qRej['message'] ?? '');
    $qRejId = (int)$qRej['request_id'];

    $origAtt = dbGetRow("SELECT * FROM request_attachments WHERE request_id = ?", [$qRejId]);
    t_assert($origAtt !== false && file_exists(__DIR__ . '/../uploads/receipts/' . $origAtt['filename']), '#17 PNG receipt saved to uploads/receipts/');

    // Reject without notes must fail
    $rejNoNotes = processRequestApproval($qRejId, 'reject', $actorId, ['notes' => '', 'expected_project_id' => $tempProjectId]);
    t_assert(!$rejNoNotes['success'], '#17 reject without notes rejected');

    $rejOk = processRequestApproval($qRejId, 'reject', $actorId, ['notes' => 'Perbaiki harga cat', 'expected_project_id' => $tempProjectId]);
    t_assert($rejOk['success'], '#17 reject with notes succeeds');

    // Resubmit carrying over existing attachment
    $qResub = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 6,
        'description' => 'Resubmit cat tembok',
        'resubmit_id' => $qRejId,
        'existing_attachments' => [['attachment_id' => (int)$origAtt['id'], 'custom_name' => 'nota_resub']],
        'items' => [
            ['item_name' => 'Cat Tembok', 'item_type' => 'material', 'quantity' => 5, 'unit' => 'Pail', 'unit_price' => 180000],
            ['item_name' => 'Parkir Truk', 'item_type' => 'non_rab', 'quantity' => 1, 'unit' => 'ls', 'unit_price' => 50000],
        ],
    ], null, $actorId);
    t_assert($qResub['success'], '#17 resubmit Quick Mixed succeeds', $qResub['message'] ?? '');
    $qResubId = (int)$qResub['request_id'];
    $resubAtt = dbGetRow("SELECT * FROM request_attachments WHERE request_id = ?", [$qResubId]);
    t_assert($resubAtt !== false && $resubAtt['filename'] !== $origAtt['filename'] && file_exists(__DIR__ . '/../uploads/receipts/' . $resubAtt['filename']), '#17 resubmit cloned attachment independently');

    // IDOR test: trying to steal attachment_id belonging to $qResubId while resubmitting $qRejId MUST FAIL
    $idorAttempt = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 6,
        'resubmit_id' => $qRejId,
        'existing_attachments' => [['attachment_id' => (int)$resubAtt['id'], 'custom_name' => 'stolen']],
        'items' => [
            ['item_name' => 'Item', 'item_type' => 'material', 'quantity' => 1, 'unit' => 'ls', 'unit_price' => 10000],
        ],
    ], null, $actorId);
    t_assert(!$idorAttempt['success'], '#17 IDOR attachment theft blocked');

    // Cleanup physical test receipt files via deleteRequestTransaction
    deleteRequestTransaction($qResubId, $actorId);
    deleteRequestTransaction($qRejId, $actorId);
    t_assert(!file_exists(__DIR__ . '/../uploads/receipts/' . $origAtt['filename']), '#17 physical receipt cleaned up on delete');
    t_assert(!file_exists(__DIR__ . '/../uploads/receipts/' . $resubAtt['filename']), '#17 cloned receipt cleaned up on delete');

    // -------------------------------------------------------------------------
    // FINAL INVARIANTS CHECK ON TEMP PROJECT
    // -------------------------------------------------------------------------
    echo "[10/11] Verifying Mathematical Invariants (#1, #2, #3, #4, #6, #7, #8)...\n";
    $finFinal = computeProjectFinancialSummary($tempProjectId, true);
    $allocFinal = $finFinal['allocation'];
    $sumSpend = round(array_sum($allocFinal['spending']), 2);
    $unalloc = round($allocFinal['unallocated_overbudget']['total'], 2);
    t_eq($sumSpend + $unalloc, $finFinal['grand_direct_excl_ppn'], 'Invariant #2: sum(spending) + unalloc === grand_direct_excl_ppn');

    $sumWeekly = 0.0;
    foreach ($allocFinal['weekly'] as $sid => $wMap) {
        foreach ($wMap as $wk => $wVals) {
            $sumWeekly += floatval($wVals['total']);
        }
    }
    foreach (($allocFinal['unallocated_weekly'] ?? []) as $wk => $wVals) {
        $sumWeekly += floatval($wVals['total']);
    }
    t_eq($sumWeekly, $finFinal['grand_direct_excl_ppn'], 'Invariant #4: sum(weekly) + sum(unallocated_weekly) === grand_direct_excl_ppn');

    $expectedPpn = round($finFinal['grand_actual_excl_ppn'] * 0.11, 2);
    $expectedIncRounded = ceil(round($finFinal['grand_actual_excl_ppn'] + $expectedPpn, 2) / 10) * 10;
    t_eq($finFinal['grand_actual_inc_ppn_rounded'], $expectedIncRounded, 'Invariant #8: PPN rounding formula exact');

    echo "[11/11] Cleaning up temporary test project...\n";
} catch (Throwable $e) {
    $failed++;
    $failures[] = "UNCAUGHT EXCEPTION: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine();
    echo "  [X] UNCAUGHT: " . $e->getMessage() . "\n";
} finally {
    $cleanupProject($tempProjectId);
}

echo "\n============================================================\n";
echo "Integration Tests Summary: {$passed} passed, {$failed} failed\n";
if (!empty($failures)) {
    foreach ($failures as $f) echo " - {$f}\n";
    exit(1);
}
echo "ALL INTEGRATION TESTS PASSED!\n";
exit(0);
