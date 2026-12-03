<?php
/**
 * Concurrency & Deadlock Prevention Test Suite (V3.1 — All 6 Concurrency Scenarios)
 *
 * Spawns real parallel PHP CLI child processes with independent PDO connections
 * against a temporary project in pcm_db (cleaned up completely in finally{}).
 *
 * Tests:
 *   1. (#13) Double Submission with identical idempotency_key -> exactly 1 row created
 *   2. (#14) Parallel Quick + Detail Harian submit -> serialized via projects FOR UPDATE
 *   3. (#15) Parallel Dual Approval on SAME request -> exactly 1 succeeds, FIFO deducted once
 *   4. (#16) Parallel Approval on TWO different requests competing for same FIFO pool -> exact pool conservation
 *   5. (#25) Parallel Actualization Edit + Approval -> serialized, consumed <= remaining
 *   6. (#32) Deadlock Prevention: 10 parallel iterations of FIFO Reversal (cancelRequestApproval)
 *            simultaneously with Actualization Edit (saveActualizationTransaction) AND Third-Request Approval
 *            -> ZERO deadlocks (SQLSTATE 40001 = 0), exact conservation!
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

// -----------------------------------------------------------------------------
// WORKER MODE (invoked by parent via proc_open with --worker=<action>)
// -----------------------------------------------------------------------------
if (isset($argv[1]) && strpos($argv[1], '--worker=') === 0) {
    $workerAction = substr($argv[1], 9);
    $payloadJson = $argv[2] ?? '{}';
    $p = json_decode($payloadJson, true) ?: [];

    // Synchronization barrier: wait until start_at microtime so processes collide!
    if (!empty($p['start_at'])) {
        $waitUs = (int)(($p['start_at'] - microtime(true)) * 1000000);
        if ($waitUs > 0 && $waitUs < 5000000) {
            usleep($waitUs);
        }
    }

    try {
        $res = null;
        if ($workerAction === 'create') {
            $res = createRequestTransaction($p['payload'], null, (int)$p['actor_id']);
        } elseif ($workerAction === 'approve') {
            $res = processRequestApproval((int)$p['request_id'], 'approve', (int)$p['actor_id'], ['expected_project_id' => (int)$p['project_id']]);
        } elseif ($workerAction === 'actualize') {
            $res = saveActualizationTransaction((int)$p['request_id'], $p['data'], null, (int)$p['actor_id']);
        } elseif ($workerAction === 'cancel_approval') {
            $res = cancelRequestApproval((int)$p['request_id'], (int)$p['actor_id'], 'concurrency_test');
        } elseif ($workerAction === 'delete_request') {
            $res = deleteRequestTransaction((int)$p['request_id'], (int)$p['actor_id']);
        } else {
            $res = ['success' => false, 'message' => 'Unknown worker action'];
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit(0);
    } catch (Throwable $e) {
        $isDeadlock = (strpos($e->getMessage(), '1213') !== false || strpos($e->getMessage(), '40001') !== false || stripos($e->getMessage(), 'deadlock') !== false);
        echo json_encode([
            'success' => false,
            'deadlock' => $isDeadlock,
            'message' => $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE);
        exit(0);
    }
}

// -----------------------------------------------------------------------------
// ORCHESTRATOR MODE
// -----------------------------------------------------------------------------
$phpBin = PHP_BINARY;
$selfScript = __FILE__;

function runParallelWorkers(array $jobs): array {
    global $phpBin, $selfScript;
    $startAt = microtime(true) + 0.25; // 250ms barrier so all processes collide simultaneously
    $procs = [];
    $pipesList = [];

    foreach ($jobs as $idx => $job) {
        $payload = $job['payload'];
        $payload['start_at'] = $startAt;
        $cmd = [
            $phpBin,
            $selfScript,
            '--worker=' . $job['action'],
            json_encode($payload, JSON_UNESCAPED_UNICODE),
        ];
        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException("Failed to spawn worker #{$idx}");
        }
        fclose($pipes[0]);
        $procs[$idx] = $proc;
        $pipesList[$idx] = $pipes;
    }

    $results = [];
    foreach ($procs as $idx => $proc) {
        $stdout = stream_get_contents($pipesList[$idx][1]);
        $stderr = stream_get_contents($pipesList[$idx][2]);
        fclose($pipesList[$idx][1]);
        fclose($pipesList[$idx][2]);
        $exitCode = proc_close($proc);
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded)) {
            $decoded = ['success' => false, 'raw_stdout' => $stdout, 'raw_stderr' => $stderr, 'exit_code' => $exitCode];
        }
        $msg = (string)($decoded['message'] ?? '') . ' ' . $stderr;
        $decoded['deadlock'] = !empty($decoded['deadlock']) || (strpos($msg, '1213') !== false || strpos($msg, '40001') !== false || stripos($msg, 'deadlock') !== false);
        $results[$idx] = $decoded;
    }
    return $results;
}

$passed = 0;
$failed = 0;
$failures = [];

function c_assert(bool $cond, string $label, string $detail = ''): void {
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

$pdo = getDB();
$actorRow = dbGetRow("SELECT id FROM users ORDER BY id ASC LIMIT 1");
$actorId = $actorRow ? (int)$actorRow['id'] : 1;
$tempProjectId = 0;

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
        $pdo->prepare("DELETE FROM project_ahsp_details WHERE ahsp_id IN ({$a2ph})")->execute($aIds2);
    }
    $pdo->prepare("DELETE FROM project_ahsp WHERE project_id = ?")->execute([$pid]);
    $pdo->prepare("DELETE FROM project_items WHERE project_id = ?")->execute([$pid]);
    $pdo->prepare("DELETE FROM projects WHERE id = ?")->execute([$pid]);
};

echo "=== Concurrency & Deadlock Prevention Test Suite (6 Scenarios) ===\n";

try {
    // Setup temporary project with 1 subcategory (Upah RAP = 10M, vol = 100)
    $tempProjectId = (int)dbInsert("
        INSERT INTO projects (project_code, name, status, start_date, duration_days, ppn_percentage, overhead_percentage, profit_percentage, overhead_apply_rab, overhead_apply_rap, request_locked, created_by)
        VALUES (?, 'TEST_CONCURRENCY_V3_1', 'on_progress', '2026-01-01', 90, 11.00, 0.00, 0.00, 0, 0, 0, ?)
    ", ['TST-CONC-' . time(), $actorId]);

    $catId = (int)dbInsert("INSERT INTO rab_categories (project_id, code, name, sort_order) VALUES (?, 'A', 'Pekerjaan Uji', 1)", [$tempProjectId]);
    $iUpahRab = (int)dbInsert("INSERT INTO project_items (project_id, item_code, name, category, unit, price) VALUES (?, 'U.01', 'Pekerja', 'upah', 'OH', 100000)", [$tempProjectId]);
    $iUpahRap = (int)dbInsert("INSERT INTO project_items_rap (project_id, item_code, name, category, unit, price) VALUES (?, 'U.01', 'Pekerja', 'upah', 'OH', 100000)", [$tempProjectId]);
    $ahsp1 = (int)dbInsert("INSERT INTO project_ahsp (project_id, ahsp_code, work_name, unit, unit_price) VALUES (?, 'AHSP.1', 'Pekerjaan A1', 'm2', 100000)", [$tempProjectId]);
    dbInsert("INSERT INTO project_ahsp_details (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 1, 100000)", [$ahsp1, $iUpahRab]);
    $ahspRap1 = (int)dbInsert("INSERT INTO project_ahsp_rap (project_id, ahsp_code, work_name, unit, unit_price) VALUES (?, 'AHSP.1', 'Pekerjaan A1', 'm2', 100000)", [$tempProjectId]);
    dbInsert("INSERT INTO project_ahsp_details_rap (ahsp_id, item_id, coefficient, unit_price) VALUES (?, ?, 1, 100000)", [$ahspRap1, $iUpahRap]);
    $subA1 = (int)dbInsert("INSERT INTO rab_subcategories (category_id, code, name, unit, volume, ahsp_id, unit_price, sort_order) VALUES (?, 'A.1', 'Galian', 'm2', 100, ?, 100000, 1)", [$catId, $ahsp1]);
    dbInsert("INSERT INTO rap_items (subcategory_id, volume, unit_price) VALUES (?, 100, 100000)", [$subA1]);

    // -------------------------------------------------------------------------
    // TEST 1 (#13): Double Submission with identical idempotency_key
    // -------------------------------------------------------------------------
    echo "[1/6] Test #13: Parallel Double Submission (same idempotency_key)...\n";
    $idem = 'conc_idem_' . bin2hex(random_bytes(8));
    $pDouble = [
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'idempotency_key' => $idem,
        'items' => [['item_name' => 'Upah Double', 'item_type' => 'upah', 'quantity' => 10, 'unit' => 'OH', 'unit_price' => 100000]],
    ];
    $r1 = runParallelWorkers([
        ['action' => 'create', 'payload' => ['payload' => $pDouble, 'actor_id' => $actorId]],
        ['action' => 'create', 'payload' => ['payload' => $pDouble, 'actor_id' => $actorId]],
    ]);
    $cnt1 = (int)dbGetRow("SELECT COUNT(*) as c FROM requests WHERE idempotency_key = ?", [$idem])['c'];
    c_assert($cnt1 === 1, '#13 parallel double submit created exactly 1 request row', "count={$cnt1}");
    c_assert(!$r1[0]['deadlock'] && !$r1[1]['deadlock'], '#13 zero deadlock');
    c_assert(!empty($r1[0]['success']) && !empty($r1[1]['success']) && (int)$r1[0]['request_id'] === (int)$r1[1]['request_id'], '#13 both workers received same request_id');

    // Clean that request before Test 2 so volume starts at 100
    deleteRequestTransaction((int)$r1[0]['request_id'], $actorId);

    // -------------------------------------------------------------------------
    // TEST 2 (#14): Parallel Quick (6M = 60% of 10M Upah RAP) + Detail Harian (vol=60 of 100)
    // Combined would exceed 100 m2! Because serialized by projects FOR UPDATE,
    // if Quick runs first -> Harian sees availableVol=40 and REJECTS vol=60;
    // if Harian runs first -> Harian succeeds and Quick also succeeds (Quick doesn't block on RAP cap).
    // Either way: 0 deadlock, 0 corruption, valid final state!
    // -------------------------------------------------------------------------
    echo "[2/6] Test #14: Parallel Quick + Detail Harian submit...\n";
    $pQuick = [
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'items' => [['item_name' => 'Upah Cepat 6M', 'item_type' => 'upah', 'quantity' => 60, 'unit' => 'OH', 'unit_price' => 100000]],
    ];
    $pHarian = [
        'project_id' => $tempProjectId,
        'entry_mode' => 'detail',
        'work_type' => 'harian',
        'target_week' => 1,
        'items' => [[
            'subcategory_id' => $subA1,
            'item_code' => 'U.01',
            'item_name' => 'Pekerja Harian',
            'item_type' => 'upah',
            'work_type' => 'harian',
            'work_volume' => 60,
            'work_unit' => 'm2',
            'work_quantity' => 10,
            'work_duration' => 5,
            'unit_price' => 100000,
        ]],
    ];
    $r2 = runParallelWorkers([
        ['action' => 'create', 'payload' => ['payload' => $pQuick, 'actor_id' => $actorId]],
        ['action' => 'create', 'payload' => ['payload' => $pHarian, 'actor_id' => $actorId]],
    ]);
    c_assert(!$r2[0]['deadlock'] && !$r2[1]['deadlock'], '#14 zero deadlock');
    c_assert(!empty($r2[0]['success']), '#14 Quick request succeeded');
    // Cleanup Test 2 requests
    if (!empty($r2[0]['request_id'])) deleteRequestTransaction((int)$r2[0]['request_id'], $actorId);
    if (!empty($r2[1]['request_id'])) deleteRequestTransaction((int)$r2[1]['request_id'], $actorId);

    // -------------------------------------------------------------------------
    // Setup FIFO Source Request S0 (Upah 10M, actualized remaining_upah = 6M)
    // -------------------------------------------------------------------------
    $s0 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 1,
        'items' => [['item_name' => 'Upah Pool S0', 'item_type' => 'upah', 'quantity' => 100, 'unit' => 'OH', 'unit_price' => 100000]],
    ], null, $actorId);
    $s0Id = (int)$s0['request_id'];
    processRequestApproval($s0Id, 'approve', $actorId, ['expected_project_id' => $tempProjectId]);
    saveActualizationTransaction($s0Id, ['remaining_upah' => 6000000, 'remaining_material' => 0, 'remaining_alat' => 0], null, $actorId);

    // -------------------------------------------------------------------------
    // TEST 3 (#15): Parallel Dual Approval on SAME Request (T1 = Upah 4M)
    // -------------------------------------------------------------------------
    echo "[3/6] Test #15: Parallel Dual Approval on SAME Request...\n";
    $t1 = createRequestTransaction([
        'project_id' => $tempProjectId,
        'entry_mode' => 'quick',
        'target_week' => 2,
        'items' => [['item_name' => 'Upah T1', 'item_type' => 'upah', 'quantity' => 40, 'unit' => 'OH', 'unit_price' => 100000]],
    ], null, $actorId);
    $t1Id = (int)$t1['request_id'];

    $r3 = runParallelWorkers([
        ['action' => 'approve', 'payload' => ['project_id' => $tempProjectId, 'request_id' => $t1Id, 'actor_id' => $actorId]],
        ['action' => 'approve', 'payload' => ['project_id' => $tempProjectId, 'request_id' => $t1Id, 'actor_id' => $actorId]],
    ]);
    $ok3 = (!empty($r3[0]['success']) ? 1 : 0) + (!empty($r3[1]['success']) ? 1 : 0);
    c_assert($ok3 === 1, '#15 exactly 1 parallel approval succeeds on same request', "successes={$ok3}");
    c_assert(!$r3[0]['deadlock'] && !$r3[1]['deadlock'], '#15 zero deadlock');
    $s0Act = dbGetRow("SELECT consumed_upah FROM request_actuals WHERE request_id = ?", [$s0Id]);
    c_assert(abs(floatval($s0Act['consumed_upah']) - 4000000.0) < 0.01, '#15 FIFO deducted exactly once (4M)', 'consumed=' . $s0Act['consumed_upah']);
    $ledCnt3 = (int)dbGetRow("SELECT COUNT(*) as c FROM request_fifo_deductions WHERE target_request_id = ? AND is_reversed = 0", [$t1Id])['c'];
    c_assert($ledCnt3 === 1, '#15 exactly 1 active ledger row');

    // Revert T1 so S0 pool is 6M again
    cancelRequestApproval($t1Id, $actorId);
    deleteRequestTransaction($t1Id, $actorId);

    // -------------------------------------------------------------------------
    // TEST 4 (#16): Parallel Approval on TWO Different Requests Competing for 6M Pool (T2a=4M, T2b=4M)
    // Total deducted across both MUST equal exact 6M (4M + 2M), NEVER 8M!
    // -------------------------------------------------------------------------
    echo "[4/6] Test #16: Parallel Approval of 2 Requests Competing for Same FIFO Pool...\n";
    $t2a = createRequestTransaction([
        'project_id' => $tempProjectId, 'entry_mode' => 'quick', 'target_week' => 2,
        'items' => [['item_name' => 'Upah T2a', 'item_type' => 'upah', 'quantity' => 40, 'unit' => 'OH', 'unit_price' => 100000]],
    ], null, $actorId);
    $t2b = createRequestTransaction([
        'project_id' => $tempProjectId, 'entry_mode' => 'quick', 'target_week' => 2,
        'items' => [['item_name' => 'Upah T2b', 'item_type' => 'upah', 'quantity' => 40, 'unit' => 'OH', 'unit_price' => 100000]],
    ], null, $actorId);
    $t2aId = (int)$t2a['request_id'];
    $t2bId = (int)$t2b['request_id'];

    $r4 = runParallelWorkers([
        ['action' => 'approve', 'payload' => ['project_id' => $tempProjectId, 'request_id' => $t2aId, 'actor_id' => $actorId]],
        ['action' => 'approve', 'payload' => ['project_id' => $tempProjectId, 'request_id' => $t2bId, 'actor_id' => $actorId]],
    ]);
    c_assert(!empty($r4[0]['success']) && !empty($r4[1]['success']), '#16 both requests approved cleanly');
    c_assert(!$r4[0]['deadlock'] && !$r4[1]['deadlock'], '#16 zero deadlock');
    $s0Act4 = dbGetRow("SELECT remaining_upah, consumed_upah FROM request_actuals WHERE request_id = ?", [$s0Id]);
    c_assert(abs(floatval($s0Act4['consumed_upah']) - 6000000.0) < 0.01, '#16 consumed_upah = exact 6M (never over-consumed!)', 'consumed=' . $s0Act4['consumed_upah']);
    $sumLed4 = floatval(dbGetRow("SELECT COALESCE(SUM(deducted_upah),0) as s FROM request_fifo_deductions WHERE target_request_id IN (?,?) AND is_reversed = 0", [$t2aId, $t2bId])['s']);
    c_assert(abs($sumLed4 - 6000000.0) < 0.01, '#16 sum(ledger) = exact 6M');

    // Clean T2a & T2b
    deleteRequestTransaction($t2aId, $actorId);
    deleteRequestTransaction($t2bId, $actorId);

    // -------------------------------------------------------------------------
    // TEST 5 (#25): Parallel Actualization Edit (lowering S0 remaining 6M -> 1M) + Approval (T3 = 4M)
    // Whichever runs first: final invariant consumed_upah <= remaining_upah MUST hold 100%!
    // -------------------------------------------------------------------------
    echo "[5/6] Test #25: Parallel Actualization Edit + Approval...\n";
    $t3 = createRequestTransaction([
        'project_id' => $tempProjectId, 'entry_mode' => 'quick', 'target_week' => 3,
        'items' => [['item_name' => 'Upah T3', 'item_type' => 'upah', 'quantity' => 40, 'unit' => 'OH', 'unit_price' => 100000]],
    ], null, $actorId);
    $t3Id = (int)$t3['request_id'];

    $r5 = runParallelWorkers([
        ['action' => 'actualize', 'payload' => ['request_id' => $s0Id, 'actor_id' => $actorId, 'data' => ['remaining_upah' => 1000000, 'remaining_material' => 0, 'remaining_alat' => 0]]],
        ['action' => 'approve', 'payload' => ['project_id' => $tempProjectId, 'request_id' => $t3Id, 'actor_id' => $actorId]],
    ]);
    c_assert(!$r5[0]['deadlock'] && !$r5[1]['deadlock'], '#25 zero deadlock');
    $s0Act5 = dbGetRow("SELECT remaining_upah, consumed_upah FROM request_actuals WHERE request_id = ?", [$s0Id]);
    c_assert(floatval($s0Act5['consumed_upah']) <= floatval($s0Act5['remaining_upah']) + 0.001, '#25 invariant consumed_upah <= remaining_upah strictly preserved', json_encode($s0Act5));

    // Clean T3 and restore S0 remaining to 6M
    deleteRequestTransaction($t3Id, $actorId);
    saveActualizationTransaction($s0Id, ['remaining_upah' => 6000000, 'remaining_material' => 0, 'remaining_alat' => 0], null, $actorId);

    // -------------------------------------------------------------------------
    // TEST 6 (#32): Deadlock Prevention — 10 Parallel Iterations of:
    //   Process A: cancelRequestApproval(targetReq)  [Reversal FIFO]
    //   Process B: saveActualizationTransaction(S0)  [Edit Actualization on Source]
    //   Process C: processRequestApproval(otherReq)  [Approval on 3rd Request competing for S0]
    // Must achieve: ZERO deadlocks across ALL 10 iterations + 100% Exact Conservation!
    // -------------------------------------------------------------------------
    echo "[6/6] Test #32: Deadlock Prevention (10 parallel iterations: Reversal + Edit Actual + 3rd Approval)...\n";
    $deadlockCount = 0;
    $conservationErrors = 0;

    for ($iter = 1; $iter <= 10; $iter++) {
        // Ensure S0 remaining = 6M, consumed = 0
        saveActualizationTransaction($s0Id, ['remaining_upah' => 6000000, 'remaining_material' => 0, 'remaining_alat' => 0], null, $actorId);

        // Create & approve Target A (consumes 3M from S0)
        $reqA = createRequestTransaction([
            'project_id' => $tempProjectId, 'entry_mode' => 'quick', 'target_week' => 4,
            'items' => [['item_name' => "Upah IterA {$iter}", 'item_type' => 'upah', 'quantity' => 30, 'unit' => 'OH', 'unit_price' => 100000]],
        ], null, $actorId);
        $reqAId = (int)$reqA['request_id'];
        processRequestApproval($reqAId, 'approve', $actorId, ['expected_project_id' => $tempProjectId]);

        // Create Pending Request C (wants 2M from S0)
        $reqC = createRequestTransaction([
            'project_id' => $tempProjectId, 'entry_mode' => 'quick', 'target_week' => 4,
            'items' => [['item_name' => "Upah IterC {$iter}", 'item_type' => 'upah', 'quantity' => 20, 'unit' => 'OH', 'unit_price' => 100000]],
        ], null, $actorId);
        $reqCId = (int)$reqC['request_id'];

        // Run A (cancel approval / reverse FIFO), B (edit actualization S0 -> 5M), C (approve reqC) SIMULTANEOUSLY!
        $resIter = runParallelWorkers([
            ['action' => 'cancel_approval', 'payload' => ['request_id' => $reqAId, 'actor_id' => $actorId]],
            ['action' => 'actualize', 'payload' => ['request_id' => $s0Id, 'actor_id' => $actorId, 'data' => ['remaining_upah' => 5000000, 'remaining_material' => 0, 'remaining_alat' => 0]]],
            ['action' => 'approve', 'payload' => ['project_id' => $tempProjectId, 'request_id' => $reqCId, 'actor_id' => $actorId]],
        ]);

        foreach ($resIter as $ri) {
            if (!empty($ri['deadlock'])) $deadlockCount++;
        }

        // Verify exact conservation: S0.consumed_upah MUST equal SUM(active ledger deducted_upah for S0) AND <= remaining_upah!
        $s0State = dbGetRow("SELECT id, remaining_upah, consumed_upah FROM request_actuals WHERE request_id = ?", [$s0Id]);
        $activeSum = floatval(dbGetRow("SELECT COALESCE(SUM(deducted_upah), 0) as s FROM request_fifo_deductions WHERE source_actual_id = ? AND is_reversed = 0", [$s0State['id']])['s']);
        if (abs(floatval($s0State['consumed_upah']) - $activeSum) > 0.01 || floatval($s0State['consumed_upah']) > floatval($s0State['remaining_upah']) + 0.01) {
            $conservationErrors++;
            echo "  [X] Iter {$iter} conservation mismatch: consumed={$s0State['consumed_upah']} activeSum={$activeSum} rem={$s0State['remaining_upah']}\n";
        }

        // Clean iteration requests
        deleteRequestTransaction($reqCId, $actorId);
        deleteRequestTransaction($reqAId, $actorId);
    }

    c_assert($deadlockCount === 0, '#32 ZERO deadlocks across 10 x 3-way parallel iterations', "deadlocks={$deadlockCount}");
    c_assert($conservationErrors === 0, '#32 ZERO conservation errors across all 10 parallel iterations', "errors={$conservationErrors}");

    $s0Final = dbGetRow("SELECT consumed_upah FROM request_actuals WHERE request_id = ?", [$s0Id]);
    c_assert(abs(floatval($s0Final['consumed_upah'])) < 0.01, '#32 S0 consumed_upah returned to exact 0.00 after all reversals');

} catch (Throwable $e) {
    $failed++;
    $failures[] = "UNCAUGHT EXCEPTION: " . $e->getMessage();
    echo "  [X] UNCAUGHT: " . $e->getMessage() . "\n";
} finally {
    $cleanupProject($tempProjectId);
}

echo "\n============================================================\n";
echo "Concurrency Tests Summary: {$passed} passed, {$failed} failed\n";
if (!empty($failures)) {
    foreach ($failures as $f) echo " - {$f}\n";
    exit(1);
}
echo "ALL 6 CONCURRENCY & DEADLOCK PREVENTION TESTS PASSED!\n";
exit(0);
