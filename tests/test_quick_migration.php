<?php
/**
 * Fase 1 Database & Migration Verification Suite (Scenarios #18, #27, #29, #34, #35 + CSRF)
 * Runs on an isolated temporary clone database (`pcm_db_test_mig`) restored from pre-migration backup
 * so `pcm_db` is never polluted by synthetic migration/Category-D/rollback tests.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$testDb = 'pcm_db_test_mig';
$backupFile = __DIR__ . '/../backup/pcm_db_pre_quick_v3_1_20261202.sql';
if (!file_exists($backupFile)) {
    fwrite(STDERR, "Backup file not found: {$backupFile}\n");
    exit(1);
}

$rootPdo = new PDO("mysql:host=" . DB_HOST . ";charset=utf8mb4", DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

function assertTrue($cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "ASSERTION FAILED: {$msg}\n");
        exit(1);
    }
    echo "  [PASS] {$msg}\n";
}

function runMysqlFile(string $db, string $sqlFile): int {
    $cmd = sprintf(
        'cmd /c ""C:\\xampp\\mysql\\bin\\mysql.exe" --host=%s --user=%s %s < "%s""',
        DB_HOST, DB_USER, $db, $sqlFile
    );
    exec($cmd, $out, $code);
    return $code;
}

function runPhpScript(string $cmdArgs, array &$output): int {
    $cmd = '"C:\\xampp\\php\\php.exe" ' . $cmdArgs . ' 2>&1';
    $output = [];
    exec($cmd, $output, $code);
    return $code;
}

try {
    echo "=== 1. Setting up isolated clone DB ({$testDb}) from pre-migration backup ===\n";
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $rootPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $code = runMysqlFile($testDb, $backupFile);
    assertTrue($code === 0, "Restored pre-migration backup into {$testDb}");

    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname={$testDb};charset=utf8mb4", DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // -------------------------------------------------------------------------
    // SCENARIO #27A: Simulated Interruption Mid-DDL (Stage 1) + Idempotent Recovery
    // -------------------------------------------------------------------------
    echo "\n=== 2. Scenario #27A: Mid-DDL Interruption & Idempotent Recovery ===\n";
    $ddlSql = file_get_contents(__DIR__ . '/../migrations/01_schema_quick_request_support.sql');
    $stmts = array_filter(array_map('trim', explode(';', $ddlSql)), function ($s) {
        $noComments = trim(preg_replace('/^\s*--.*$/m', '', $s));
        return $noComments !== '';
    });
    $stmts = array_values($stmts);
    // Execute only the first 2 DDL statements, simulating a crash mid-Stage-1!
    $pdo->exec($stmts[0]);
    $pdo->exec($stmts[1]);
    $hasFifoBefore = (int)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA='{$testDb}' AND TABLE_NAME='request_fifo_deductions'")->fetchColumn();
    assertTrue($hasFifoBefore === 0, "Partial Stage 1 simulated cleanly (stopped after 2nd DDL statement)");

    // Re-run full Stage 1 SQL -> must succeed idempotently!
    $code = runMysqlFile($testDb, __DIR__ . '/../migrations/01_schema_quick_request_support.sql');
    assertTrue($code === 0, "Re-running full 01_schema_quick_request_support.sql succeeded idempotently");
    $hasAllAfter = (int)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA='{$testDb}' AND TABLE_NAME IN ('request_fifo_deductions','migration_backfill_audit','financial_anomaly_logs')")->fetchColumn();
    assertTrue($hasAllAfter === 3, "All 3 new tables exist after Stage 1 recovery");

    // -------------------------------------------------------------------------
    // SCENARIO #27B: Simulated Error Mid-DML (Stage 2) + Atomic Rollback + Re-run Recovery
    // -------------------------------------------------------------------------
    echo "\n=== 3. Scenario #27B: Mid-DML Error -> Atomic Rollback & Recovery ===\n";
    $dmlSql = file_get_contents(__DIR__ . '/../migrations/02_backfill_allocation_scope.sql');
    // Inject a deliberate SQL error right before COMMIT to test atomic rollback of Step 1 + Step 2
    $brokenDml = str_replace('COMMIT;', 'INSERT INTO non_existent_table_boom VALUES (1); COMMIT;', $dmlSql);
    $tmpBrokenFile = sys_get_temp_dir() . '/broken_stage2.sql';
    file_put_contents($tmpBrokenFile, $brokenDml);
    $codeBroken = runMysqlFile($testDb, $tmpBrokenFile);
    @unlink($tmpBrokenFile);
    assertTrue($codeBroken !== 0, "Broken Stage 2 failed as expected");

    $auditAfterFail = (int)$pdo->query("SELECT COUNT(*) FROM migration_backfill_audit")->fetchColumn();
    $filledAfterFail = (int)$pdo->query("SELECT COUNT(*) FROM request_items WHERE allocation_scope IS NOT NULL")->fetchColumn();
    assertTrue($auditAfterFail === 0 && $filledAfterFail === 0, "Atomic DML rollback verified: 0 audit rows & 0 allocation_scope updated after mid-DML crash");

    // -------------------------------------------------------------------------
    // SCENARIO #35: Legacy Category C & D Unexpected Rows + Checkpoint 3 Blocking Gate
    // -------------------------------------------------------------------------
    echo "\n=== 4. Scenario #35: Category C & D (NEEDS_MANUAL_REVIEW) + Checkpoint 3 Gate ===\n";
    // Grab an existing project_id & user_id & subcategory_id from clone
    $projId = (int)$pdo->query("SELECT id FROM projects LIMIT 1")->fetchColumn();
    $userId = (int)$pdo->query("SELECT id FROM users LIMIT 1")->fetchColumn();
    $subId  = (int)$pdo->query("SELECT id FROM rab_subcategories LIMIT 1")->fetchColumn();

    // In clone DB, simulate legacy/corrupt request_type='' (non-strict enum) + conflicts + malformed JSON + unknown item_type!
    $pdo->prepare("INSERT INTO requests (project_id, request_number, request_type, request_date, status, created_by, week_number, target_week) VALUES (?, 'TEST-CATD-EMPTY', '', CURDATE(), 'pending', ?, 1, 1)")->execute([$projId, $userId]);
    $reqEmptyTypeId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO requests (project_id, request_number, request_type, request_date, status, created_by, week_number, target_week) VALUES (?, 'TEST-CATD-CONFLICT', 'non_rab', CURDATE(), 'pending', ?, 1, 1)")->execute([$projId, $userId]);
    $reqNonRabId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO requests (project_id, request_number, request_type, request_date, status, created_by, week_number, target_week) VALUES (?, 'TEST-CATD-RAB', 'rab', CURDATE(), 'pending', ?, 1, 1)")->execute([$projId, $userId]);
    $reqRabId = (int)$pdo->lastInsertId();

    $insItem = $pdo->prepare("INSERT INTO request_items (request_id, subcategory_id, subcat_details, item_code, item_name, item_type, quantity, unit, unit_price) VALUES (?, ?, ?, ?, ?, ?, 1, 'ls', 1000)");
    // D1: request_type = '' (empty/invalid enum)
    $insItem->execute([$reqEmptyTypeId, $subId, null, null, 'CatD Empty ReqType', 'material']);
    $idD1 = (int)$pdo->lastInsertId();
    // D2: conflict non_rab + subcategory_id > 0
    $insItem->execute([$reqNonRabId, $subId, null, null, 'CatD Conflict NonRab SubId', 'non_rab']);
    $idD2 = (int)$pdo->lastInsertId();
    // D3: rab + subcategory_id > 0 + unknown item_type 'misc'
    $insItem->execute([$reqRabId, $subId, null, null, 'CatD Unknown ItemType', 'misc']);
    $idD3 = (int)$pdo->lastInsertId();
    // D4: rab + malformed JSON subcat_details
    $insItem->execute([$reqRabId, null, '[{"subcategory_id":203', null, 'CatD Malformed JSON', 'material']);
    $idD4 = (int)$pdo->lastInsertId();
    // C1: rab + subcategory_id IS NULL + empty subcat_details + item_type='material' (Ambiguous legacy!)
    $insItem->execute([$reqRabId, null, null, 'M.ORPHAN', 'CatC Ambiguous Orphan', 'material']);
    $idC1 = (int)$pdo->lastInsertId();

    $tmpSnap = sys_get_temp_dir() . '/test_mig_snap.json';
    $out = [];
    $codeAudit = runPhpScript("migrations/00_audit_legacy_reconciliation.php --db={$testDb} --out=\"{$tmpSnap}\"", $out);
    assertTrue($codeAudit === 0, "Stage 0 audit passed with MECE check on DB containing Category C & D rows");
    $snap = json_decode(file_get_contents($tmpSnap), true);
    assertTrue($snap['category_counts']['C'] === 1, "Category C count === 1");
    assertTrue($snap['category_counts']['D'] === 4, "Category D count === 4");
    assertTrue($snap['category_counts']['A'] === 12 && $snap['category_counts']['B1'] === 650 && $snap['category_counts']['B2'] === 20, "Categories A=12, B1=650, B2=20 verified (Scenario #18)");

    // Execute Stage 2 backfill
    $code2 = runMysqlFile($testDb, __DIR__ . '/../migrations/02_backfill_allocation_scope.sql');
    assertTrue($code2 === 0, "Stage 2 backfill completed atomically");

    // Re-running Stage 2 a second time must be 100% idempotent (no duplicate audit rows!)
    $auditCountBeforeRerun = (int)$pdo->query("SELECT COUNT(*) FROM migration_backfill_audit")->fetchColumn();
    $code2b = runMysqlFile($testDb, __DIR__ . '/../migrations/02_backfill_allocation_scope.sql');
    $auditCountAfterRerun = (int)$pdo->query("SELECT COUNT(*) FROM migration_backfill_audit")->fetchColumn();
    assertTrue($code2b === 0 && $auditCountBeforeRerun === $auditCountAfterRerun, "Re-running Stage 2 is 100% idempotent ({$auditCountAfterRerun} audit rows)");

    // Verify NONE of C1, D1..D4 were auto-updated!
    $stillNull = (int)$pdo->query("SELECT COUNT(*) FROM request_items WHERE id IN ({$idC1},{$idD1},{$idD2},{$idD3},{$idD4}) AND allocation_scope IS NULL")->fetchColumn();
    assertTrue($stillNull === 5, "All 5 Category C/D rows remained allocation_scope IS NULL (zero silent auto-updates)");

    $manualLogged = (int)$pdo->query("SELECT COUNT(*) FROM migration_backfill_audit WHERE record_id IN ({$idC1},{$idD1},{$idD2},{$idD3},{$idD4}) AND rule_applied = 'NEEDS_MANUAL_REVIEW' AND new_value IS NULL")->fetchColumn();
    assertTrue($manualLogged === 5, "All 5 Category C/D rows logged as NEEDS_MANUAL_REVIEW in migration_backfill_audit");

    // Verify Checkpoint 3 BLOCKS Go-Live before manual decisions!
    $code3Blocked = runPhpScript("migrations/03_verify_reconciliation.php --db={$testDb} --snapshot=\"{$tmpSnap}\"", $out);
    assertTrue($code3Blocked !== 0, "Checkpoint 3 correctly BLOCKED Go-Live while 5 Category C/D rows lack manual decision");

    // Apply documented manual decisions by admin for all 5 rows
    $pdo->beginTransaction();
    $updScope = $pdo->prepare("UPDATE request_items SET allocation_scope = ? WHERE id = ?");
    $insManual = $pdo->prepare("INSERT INTO migration_backfill_audit (migration_name, table_name, record_id, category_code, old_value, new_value, rule_applied, notes, executed_by) VALUES ('manual_review_v3_1', 'request_items', ?, 'MANUAL', NULL, ?, 'manual_decision_by_admin', 'Verified ticket #TEST-35', ?)");
    foreach ([[$idC1,'detail_rap'],[$idD1,'detail_rap'],[$idD2,'non_rab'],[$idD3,'detail_rap'],[$idD4,'detail_rap']] as [$rid, $chosen]) {
        $updScope->execute([$chosen, $rid]);
        $insManual->execute([$rid, $chosen, $userId]);
    }
    $pdo->commit();

    // Verify Checkpoint 3 NOW PASSES 100% (including Scenarios #29 & #34 live MariaDB 10.4 parity!)
    $code3Pass = runPhpScript("migrations/03_verify_reconciliation.php --db={$testDb} --snapshot=\"{$tmpSnap}\"", $out);
    if ($code3Pass !== 0) {
        echo implode("\n", $out) . "\n";
    }
    assertTrue($code3Pass === 0, "Checkpoint 3 PASSED 100% after documented manual decisions (includes Scenarios #29 & #34 PHP vs MariaDB 10.4 SQL parity)");
    @unlink($tmpSnap);

    // -------------------------------------------------------------------------
    // Rollback Down-Script Verification
    // -------------------------------------------------------------------------
    echo "\n=== 5. Testing Rollback Down-Script ===\n";
    $codeRb = runMysqlFile($testDb, __DIR__ . '/../migrations/rollback_quick_request_and_integrity_support.sql');
    assertTrue($codeRb === 0, "rollback_quick_request_and_integrity_support.sql executed cleanly");
    $remTables = (int)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA='{$testDb}' AND TABLE_NAME IN ('request_fifo_deductions','migration_backfill_audit','financial_anomaly_logs')")->fetchColumn();
    $remCols = (int)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='{$testDb}' AND ((TABLE_NAME='requests' AND COLUMN_NAME IN ('entry_mode','idempotency_key')) OR (TABLE_NAME='request_items' AND COLUMN_NAME='allocation_scope'))")->fetchColumn();
    assertTrue($remTables === 0 && $remCols === 0, "All added tables & columns removed cleanly by rollback script");

    // -------------------------------------------------------------------------
    // CSRF Helpers Unit Verification
    // -------------------------------------------------------------------------
    echo "\n=== 6. Testing CSRF Helpers (includes/auth.php) ===\n";
    $_SESSION = [];
    $tok1 = generateCsrfToken();
    assertTrue(strlen($tok1) === 64 && ctype_xdigit($tok1), "generateCsrfToken() creates 64-char hex token");
    assertTrue(getCsrfToken() === $tok1, "getCsrfToken() returns existing session token");
    assertTrue(verifyCsrfToken($tok1) === true, "verifyCsrfToken() accepts valid token");
    assertTrue(verifyCsrfToken('invalid_token') === false, "verifyCsrfToken() rejects invalid token");
    assertTrue(verifyCsrfToken('') === false && verifyCsrfToken(null) === false, "verifyCsrfToken() rejects empty/null token");
    assertTrue(strpos(csrfField(), 'name="csrf_token"') !== false && strpos(csrfField(), $tok1) !== false, "csrfField() renders hidden input with token");

    echo "\n=== ALL FASE 1 TESTS PASSED 100% ===\n";
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    echo "Cleaned up temporary test database `{$testDb}`.\n";
}
