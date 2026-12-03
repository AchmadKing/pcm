<?php
/**
 * Allocation Engine & Canonical Financial Computation Module
 * PCC / PCM — Quick Request & Detail (RAP) Dual-Mode Integration (V3.1)
 *
 * Exclusive Responsibilities:
 *   1. MECE 4-State Item Classification (PHP & MariaDB 10.4 SQL with 100% parity)
 *   2. Largest Remainder Method (Hamilton) in integer cents (1 Rp = 100 sen)
 *   3. Strict Same-Component Actualization (zero cross-component spillover)
 *   4. Two-Pass Allocation Engine (strict component cap R_{s,c} vs post-2.1 U_s)
 *   5. Qty & Volume Synchronization (anti repeated deduction on zero-RAP subcats)
 *   6. Canonical Financial Summary (Excl. PPN & Inc. PPN single source of truth)
 *   7. Request-local cache management & invalidation
 */

require_once __DIR__ . '/../config/database.php';

// =============================================================================
// 1. MECE 4-STATE ITEM CLASSIFICATION (PHP & MARIADB 10.4 SQL — 100% PARITY)
// =============================================================================

/**
 * Check if subcat_details is cleanly empty (NULL, empty/whitespace string, or valid empty JSON array []).
 * Matches sqlIsSubcatDetailsEmpty() 1-to-1.
 *
 * @param string|null $subcatDetails
 * @return bool
 */
function isSubcatDetailsEmpty($subcatDetails): bool {
    if ($subcatDetails === null) {
        return true;
    }
    $str = (string)$subcatDetails;
    if (trim($str) === '') {
        return true;
    }
    $decoded = json_decode($str, false);
    return (json_last_error() === JSON_ERROR_NONE && is_array($decoded) && count($decoded) === 0);
}

/**
 * Validate that subcat_details is a non-empty JSON array of objects containing at least one
 * strictly positive integer (or positive-digit string) `subcategory_id`.
 * Uses json_decode(..., false) so JSON object {"0":{"subcategory_id":203}} decodes as stdClass (NOT array).
 * Matches sqlValidSubcatDetailsCondition() on MariaDB 10.4 1-to-1.
 *
 * @param string|null $subcatDetails
 * @return bool
 */
function hasValidSubcatDetails($subcatDetails): bool {
    if ($subcatDetails === null || $subcatDetails === '') {
        return false;
    }
    $decoded = json_decode((string)$subcatDetails, false);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || empty($decoded)) {
        return false;
    }
    $limit = min(count($decoded), 1000);
    for ($idx = 0; $idx < $limit; $idx++) {
        $row = $decoded[$idx];
        if (!($row instanceof \stdClass) || !property_exists($row, 'subcategory_id')) {
            continue;
        }
        $sid = $row->subcategory_id;
        if (is_int($sid) && $sid > 0) {
            return true;
        }
        if (is_string($sid) && preg_match('/\A[1-9][0-9]*\z/', $sid) === 1) {
            return true;
        }
    }
    return false;
}

/**
 * Classify a single request_items row into one of 4 MECE states:
 *   'detail_rap' | 'global_rap' | 'non_rab' | 'ambiguous'
 *
 * Isomorphic 1-to-1 with sqlAllocationScopeExpr() on MariaDB 10.4.
 *
 * @param array $item Row containing allocation_scope, subcategory_id, subcat_details, item_code, item_type, (optional request_type)
 * @param string|null $requestType Parent request's request_type (falls back to $item['request_type'])
 * @return string
 */
function classifyRequestItem(array $item, ?string $requestType = null): string {
    // Priority 1: Explicit allocation_scope (authoritative post-migration & manual review)
    $scope = strtolower(trim((string)($item['allocation_scope'] ?? '')));
    if (in_array($scope, ['detail_rap', 'global_rap', 'non_rab'], true)) {
        return $scope;
    }

    $reqType = strtolower(trim((string)($requestType ?? ($item['request_type'] ?? ''))));
    $itemType = strtolower(trim((string)($item['item_type'] ?? '')));
    $itemCodeEmpty = trim((string)($item['item_code'] ?? '')) === '';

    $rawSubId = $item['subcategory_id'] ?? null;
    $hasInvalidSubId = ($rawSubId !== null && $rawSubId !== '' && intval($rawSubId) <= 0);
    $hasValidSubId = ($rawSubId !== null && $rawSubId !== '' && intval($rawSubId) > 0);

    $rawSubDetails = array_key_exists('subcat_details', $item) ? $item['subcat_details'] : null;
    $subDetailsEmpty = isSubcatDetailsEmpty($rawSubDetails);
    $subDetailsValid = hasValidSubcatDetails($rawSubDetails);
    $subDetailsInvalid = (!$subDetailsEmpty && !$subDetailsValid);

    // Priority 2: Quarantine unknown/corrupt/conflicting legacy rows as 'ambiguous'
    if (!in_array($reqType, ['rab', 'mixed', 'non_rab'], true)) {
        return 'ambiguous';
    }
    if ($hasInvalidSubId || $subDetailsInvalid) {
        return 'ambiguous';
    }

    // Priority 3: Unambiguous Non-RAB (must have no subcategory conflict)
    if ($reqType === 'non_rab' || $itemType === 'non_rab') {
        return ($hasValidSubId || $subDetailsValid) ? 'ambiguous' : 'non_rab';
    }

    $isDirectComp = in_array($itemType, ['upah', 'material', 'alat'], true);

    // Priority 4: Unambiguous Detail RAP
    if ($hasValidSubId || $subDetailsValid) {
        return $isDirectComp ? 'detail_rap' : 'ambiguous';
    }

    // Priority 5: Unambiguous Global RAP (requires empty item_code + valid direct component)
    if ($itemCodeEmpty && $isDirectComp) {
        return 'global_rap';
    }

    // Catch-all: orphan master code without subcategory or unknown item_type
    return 'ambiguous';
}

/**
 * Convenience helper: returns true iff item classifies as Non-RAB.
 *
 * @param array $item
 * @param string|null $requestType
 * @return bool
 */
function isRequestItemNonRab(array $item, ?string $requestType = null): bool {
    return classifyRequestItem($item, $requestType) === 'non_rab';
}

/**
 * Validate and sanitize SQL table alias.
 */
function sanitizeSqlTableAlias(string $alias, string $default): string {
    $alias = trim($alias);
    return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $alias) ? $alias : $default;
}

/**
 * MariaDB 10.4 SQL equivalent of isSubcatDetailsEmpty().
 */
function sqlIsSubcatDetailsEmpty(string $iAlias = 'reqi'): string {
    $i = sanitizeSqlTableAlias($iAlias, 'reqi');
    return "({$i}.subcat_details IS NULL OR TRIM({$i}.subcat_details) = '' OR (JSON_VALID({$i}.subcat_details) = 1 AND JSON_TYPE({$i}.subcat_details) = 'ARRAY' AND JSON_LENGTH({$i}.subcat_details) = 0))";
}

/**
 * MariaDB 10.4 SQL equivalent of hasValidSubcatDetails().
 * Uses native MariaDB 10.2–10.4 JSON functions + PCRE REGEXP (zero plugin dependencies).
 */
function sqlValidSubcatDetailsCondition(string $iAlias = 'reqi'): string {
    $i = sanitizeSqlTableAlias($iAlias, 'reqi');
    return "(
        {$i}.subcat_details IS NOT NULL
        AND {$i}.subcat_details != ''
        AND JSON_VALID({$i}.subcat_details) = 1
        AND JSON_TYPE({$i}.subcat_details) = 'ARRAY'
        AND JSON_LENGTH({$i}.subcat_details) > 0
        AND EXISTS (
            SELECT 1
            FROM (
                SELECT (d0.n + d1.n * 10 + d2.n * 100) AS idx
                FROM (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d0
                CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d1
                CROSS JOIN (SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d2
            ) seq
            WHERE seq.idx < LEAST(JSON_LENGTH({$i}.subcat_details), 1000)
              AND JSON_TYPE(JSON_EXTRACT({$i}.subcat_details, CONCAT('$[', seq.idx, ']'))) = 'OBJECT'
              AND JSON_TYPE(JSON_EXTRACT({$i}.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id'))) IN ('INTEGER', 'STRING')
              AND JSON_VALUE({$i}.subcat_details, CONCAT('$[', seq.idx, '].subcategory_id')) REGEXP '\\\\A[1-9][0-9]*\\\\z'
        )
    )";
}

/**
 * Canonical 4-state MariaDB 10.4 SQL CASE expression isomorphic 1-to-1 with classifyRequestItem().
 */
function sqlAllocationScopeExpr(string $rAlias = 'req', string $iAlias = 'reqi'): string {
    $r = sanitizeSqlTableAlias($rAlias, 'req');
    $i = sanitizeSqlTableAlias($iAlias, 'reqi');
    $e = sqlIsSubcatDetailsEmpty($i);
    $v = sqlValidSubcatDetailsCondition($i);
    return "(CASE
        WHEN {$i}.allocation_scope IN ('detail_rap', 'global_rap', 'non_rab') THEN {$i}.allocation_scope
        WHEN LOWER(TRIM(COALESCE({$r}.request_type, ''))) NOT IN ('rab', 'mixed', 'non_rab') THEN 'ambiguous'
        WHEN ({$i}.subcategory_id IS NOT NULL AND {$i}.subcategory_id <= 0) THEN 'ambiguous'
        WHEN NOT {$e} AND NOT {$v} THEN 'ambiguous'
        WHEN LOWER(TRIM(COALESCE({$r}.request_type, ''))) = 'non_rab'
          OR LOWER(TRIM(COALESCE({$i}.item_type, ''))) = 'non_rab' THEN
            CASE
                WHEN ({$i}.subcategory_id IS NOT NULL AND {$i}.subcategory_id > 0) OR {$v} THEN 'ambiguous'
                ELSE 'non_rab'
            END
        WHEN ({$i}.subcategory_id IS NOT NULL AND {$i}.subcategory_id > 0) OR {$v} THEN
            CASE
                WHEN LOWER(TRIM(COALESCE({$i}.item_type, ''))) IN ('upah', 'material', 'alat') THEN 'detail_rap'
                ELSE 'ambiguous'
            END
        WHEN ({$i}.item_code IS NULL OR TRIM({$i}.item_code) = '')
          AND LOWER(TRIM(COALESCE({$i}.item_type, ''))) IN ('upah', 'material', 'alat') THEN 'global_rap'
        ELSE 'ambiguous'
    END)";
}

function sqlNonRabItemCondition(string $rAlias = 'req', string $iAlias = 'reqi'): string {
    return '(' . sqlAllocationScopeExpr($rAlias, $iAlias) . " = 'non_rab')";
}

function sqlDirectCostItemCondition(string $rAlias = 'req', string $iAlias = 'reqi'): string {
    return '(' . sqlAllocationScopeExpr($rAlias, $iAlias) . " IN ('detail_rap', 'global_rap'))";
}

function sqlAmbiguousItemCondition(string $rAlias = 'req', string $iAlias = 'reqi'): string {
    return '(' . sqlAllocationScopeExpr($rAlias, $iAlias) . " = 'ambiguous')";
}

// =============================================================================
// 2. LARGEST REMAINDER METHOD (HAMILTON) IN INTEGER CENTS
// =============================================================================

/**
 * Distribute an integer amount (in cents) proportionally across ordered keys using the
 * Largest Remainder Method (Hamilton), with optional per-key caps and deterministic tie-breaking
 * strictly by input key order.
 *
 * Guarantees exact conservation:
 *   sum(result) === ($hasCaps ? min($amountCents, sum(positive caps)) : $amountCents)
 *   and for every key k: 0 <= result[k] <= cap[k] (when cap given).
 *
 * @param int $amountCents Non-negative integer cents to distribute
 * @param array $weightsByKey Ordered map [key => int|float positive weight]
 * @param array $capsByKey Optional map [key => int non-negative cap in cents]
 * @return array Map [key => int allocated cents] (preserves input key order)
 */
function distributeCentsLargestRemainder(int $amountCents, array $weightsByKey, array $capsByKey = []): array {
    $result = [];
    $orderedKeys = array_keys($weightsByKey);
    foreach ($orderedKeys as $k) {
        $result[$k] = 0;
    }
    if ($amountCents <= 0 || empty($orderedKeys)) {
        return $result;
    }

    $hasCaps = !empty($capsByKey);
    $remaining = $amountCents;

    // Track remaining capacity per key when capped
    $remCap = [];
    if ($hasCaps) {
        foreach ($orderedKeys as $k) {
            $remCap[$k] = max(0, (int)($capsByKey[$k] ?? 0));
        }
    }

    // Iterative distribution (terminates in <= count(keys) steps when capped, 1 step when uncapped)
    $maxLoops = count($orderedKeys) + 2;
    for ($iter = 0; $iter < $maxLoops && $remaining > 0; $iter++) {
        $activeKeys = [];
        $weightSum = 0.0;
        foreach ($orderedKeys as $k) {
            $w = (float)$weightsByKey[$k];
            if ($w <= 0.0) continue;
            if ($hasCaps && $remCap[$k] <= 0) continue;
            $activeKeys[] = $k;
            $weightSum += $w;
        }
        if (empty($activeKeys) || $weightSum <= 0.0) {
            break;
        }

        // If capped and total remaining cap <= remaining amount, fill all remaining caps directly
        if ($hasCaps) {
            $totalActiveCap = 0;
            foreach ($activeKeys as $k) {
                $totalActiveCap += $remCap[$k];
            }
            if ($totalActiveCap <= $remaining) {
                foreach ($activeKeys as $k) {
                    $result[$k] += $remCap[$k];
                    $remaining -= $remCap[$k];
                    $remCap[$k] = 0;
                }
                break;
            }
        }

        // Compute exact floor shares & fractional remainders
        $floors = [];
        $remainders = [];
        $allocatedThisRound = 0;
        $hitCap = false;

        foreach ($activeKeys as $pos => $k) {
            $exact = ($remaining * (float)$weightsByKey[$k]) / $weightSum;
            $fl = (int)floor($exact + 1e-12); // epsilon guards floating exact integers like 19.999999999999996
            if ($fl > $remaining) {
                $fl = $remaining;
            }
            if ($hasCaps && $fl >= $remCap[$k]) {
                // Clamp at cap and mark for next round redistribution
                $add = $remCap[$k];
                $result[$k] += $add;
                $allocatedThisRound += $add;
                $remCap[$k] = 0;
                $hitCap = true;
            } else {
                $floors[$k] = $fl;
                $remainders[$k] = ['rem' => max(0.0, $exact - $fl), 'pos' => $pos];
            }
        }

        if ($hitCap) {
            // Only commit capped keys in this round and re-run cleanly on remaining active keys
            $remaining -= $allocatedThisRound;
            continue;
        }

        // Commit floor shares
        $floorSum = 0;
        foreach ($floors as $k => $fl) {
            $result[$k] += $fl;
            $floorSum += $fl;
            if ($hasCaps) {
                $remCap[$k] -= $fl;
            }
        }
        $leftover = $remaining - $floorSum;

        // Distribute leftover cents by largest fractional remainder (tie-break by deterministic order `pos ASC`)
        if ($leftover > 0) {
            $ranked = array_keys($remainders);
            usort($ranked, function ($a, $b) use ($remainders) {
                $diff = $remainders[$b]['rem'] <=> $remainders[$a]['rem'];
                if (abs($remainders[$b]['rem'] - $remainders[$a]['rem']) < 1e-12) {
                    return $remainders[$a]['pos'] <=> $remainders[$b]['pos'];
                }
                return $diff;
            });

            foreach ($ranked as $k) {
                if ($leftover <= 0) break;
                if ($hasCaps && $remCap[$k] <= 0) continue;
                $result[$k] += 1;
                if ($hasCaps) {
                    $remCap[$k] -= 1;
                }
                $leftover -= 1;
            }
        }

        $remaining = $leftover;
        if ($remaining <= 0) {
            break;
        }
    }

    return $result;
}

// =============================================================================
// 3. TWO-PASS ALLOCATION ENGINE (PURE CORE + DB WRAPPER + CACHE)
// =============================================================================

/**
 * Internal cache store for allocation & summary results.
 */
function &_allocationEngineCache(): array {
    static $store = [
        'allocation' => [],
        'summary' => [],
    ];
    return $store;
}

/**
 * Invalidate in-memory allocation & financial summary cache after any mutating DB commit.
 *
 * @param int|null $projectId Specific project ID or null to flush all projects
 * @return void
 */
function invalidateProjectAllocationCache(?int $projectId = null): void {
    $store = &_allocationEngineCache();
    if ($projectId === null) {
        $store['allocation'] = [];
        $store['summary'] = [];
        return;
    }
    $prefix = $projectId . ':';
    foreach (array_keys($store['allocation']) as $k) {
        if (strpos($k, $prefix) === 0) {
            unset($store['allocation'][$k]);
        }
    }
    unset($store['summary'][$projectId]);
}

/**
 * Pure deterministic Two-Pass Allocation Engine (operates in integer cents).
 * Separated from DB queries so unit tests can directly prove Simulasi 7.3, Simulasi 7.4,
 * edge cases, and all 12 mathematical invariants with zero DB setup.
 *
 * @param array $subcategories Ordered list of ['id' => int, 'target_upah' => float, 'target_material' => float, 'target_alat' => float]
 * @param array $requests Ordered list (by id ASC) of request rows (id, request_number, request_type, status, target_week, week_number, is_actualized, remaining_upah, remaining_material, remaining_alat)
 * @param array $itemsByReq Map [request_id => list of request_item rows]
 * @param array $rapQtyMap Map [item_code => [subcategory_id => float rap_qty]] for Borongan sequential filling
 * @return array Structured allocation results in Rupiah (2 decimal places)
 */
function runTwoPassAllocationEngine(array $subcategories, array $requests, array $itemsByReq, array $rapQtyMap = []): array {
    $comps = ['upah', 'material', 'alat'];

    // Step 1: Deterministic subcategory targets in integer cents
    $orderedSubIds = [];
    $validSubcatMap = [];
    $T = [];            // $T[$s][$c] in cents (read-only)
    $Ts = [];           // $Ts[$s] = sum_c $T[$s][$c] in cents
    $TprojComp = ['upah' => 0, 'material' => 0, 'alat' => 0];
    $Tproj = 0;

    foreach ($subcategories as $sc) {
        $sid = (int)$sc['id'];
        if ($sid <= 0) continue;
        $orderedSubIds[] = $sid;
        $validSubcatMap[$sid] = true;
        $tu = max(0, (int)round(((float)($sc['target_upah'] ?? 0)) * 100));
        $tm = max(0, (int)round(((float)($sc['target_material'] ?? 0)) * 100));
        $ta = max(0, (int)round(((float)($sc['target_alat'] ?? 0)) * 100));
        $T[$sid] = ['upah' => $tu, 'material' => $tm, 'alat' => $ta];
        $Ts[$sid] = $tu + $tm + $ta;
        $TprojComp['upah'] += $tu;
        $TprojComp['material'] += $tm;
        $TprojComp['alat'] += $ta;
        $Tproj += $Ts[$sid];
    }

    // Output accumulators in integer cents
    $detailBreakdownC = [];
    $detailOverbudgetC = [];
    $quickWithinCapC = [];
    $quickOverbudgetC = [];
    $quickCrossAbsorbedC = [];
    $breakdownC = [];
    $spendingC = [];
    $weeklyC = [];
    $weeklyReqIds = [];

    foreach ($orderedSubIds as $sid) {
        $detailBreakdownC[$sid] = ['upah' => 0, 'material' => 0, 'alat' => 0];
        $detailOverbudgetC[$sid] = ['upah' => 0, 'material' => 0, 'alat' => 0];
        $quickWithinCapC[$sid] = ['upah' => 0, 'material' => 0, 'alat' => 0];
        $quickOverbudgetC[$sid] = ['upah' => 0, 'material' => 0, 'alat' => 0];
        $quickCrossAbsorbedC[$sid] = ['upah' => 0, 'material' => 0, 'alat' => 0];
        $breakdownC[$sid] = ['upah' => 0, 'material' => 0, 'alat' => 0];
        $spendingC[$sid] = 0;
    }

    $unallocatedByCompC = ['upah' => 0, 'material' => 0, 'alat' => 0];
    $unallocatedWeeklyC = [];
    $unallocatedWeeklyReqIds = [];
    $anomalies = [];

    $detailNetTotalC = 0;
    $quickNetTotalC = 0;
    $sameCompOverbudgetC = 0;
    $crossAbsorbedTotalC = 0;
    $projectOverbudgetC = 0;

    // Sort requests deterministically by id ASC
    usort($requests, function ($a, $b) {
        return ((int)$a['id']) <=> ((int)$b['id']);
    });

    // Step 2 & 3: Classify items (MECE), compute Gross & Strict Same-Component Actualization Netto
    $usedByItemSubcat = [];
    $quickRequestsQueue = []; // list of ['req_id', 'week', 'net_by_comp' => ['upah'=>int,...]]

    foreach ($requests as $req) {
        $reqId = (int)$req['id'];
        $reqNum = (string)($req['request_number'] ?? ('REQ#' . $reqId));
        $reqType = $req['request_type'] ?? 'rab';
        $reqStatus = strtolower(trim((string)($req['status'] ?? 'approved')));
        $targetWeek = (int)($req['target_week'] ?: ($req['week_number'] ?: 1));
        if ($targetWeek < 1) $targetWeek = 1;

        $reqItems = $itemsByReq[$reqId] ?? [];
        usort($reqItems, function ($a, $b) {
            return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
        });

        // Per-request gross accumulators in cents
        $reqDetailGrossC = []; // [$sid][$comp] => cents
        $reqGlobalGrossC = ['upah' => 0, 'material' => 0, 'alat' => 0];
        $reqCompGrossC = ['upah' => 0, 'material' => 0, 'alat' => 0];

        foreach ($reqItems as $item) {
            $scope = classifyRequestItem($item, $reqType);
            if ($scope === 'non_rab') {
                continue;
            }
            if ($scope === 'ambiguous') {
                $anomalies[] = [
                    'type' => 'ambiguous_item_classification',
                    'request_id' => $reqId,
                    'request_number' => $reqNum,
                    'item_id' => (int)($item['id'] ?? 0),
                    'item_name' => (string)($item['item_name'] ?? ''),
                ];
                continue;
            }

            // Determine component
            $comp = strtolower(trim((string)($item['item_type'] ?? '')));
            if (!in_array($comp, $comps, true)) {
                $comp = strtolower(trim((string)($item['pi_category'] ?? '')));
            }
            if (!in_array($comp, $comps, true)) {
                $comp = 'material';
            }

            if ($scope === 'global_rap') {
                $itemTotal = function_exists('getRequestItemTotal')
                    ? getRequestItemTotal($item)
                    : ((float)($item['quantity'] ?? 0) * (float)($item['unit_price'] ?? 0));
                $amtC = max(0, (int)round($itemTotal * 100));
                if ($amtC > 0) {
                    $reqGlobalGrossC[$comp] += $amtC;
                    $reqCompGrossC[$comp] += $amtC;
                }
                continue;
            }

            // scope === 'detail_rap'
            $itemWorkType = strtolower(trim((string)($item['work_type'] ?? 'borongan')));
            if ($itemWorkType === 'harian') {
                $subId = (int)($item['subcategory_id'] ?? 0);
                $itemTotal = function_exists('getRequestItemTotal')
                    ? getRequestItemTotal($item)
                    : ((float)($item['work_quantity'] ?? 0) * (float)($item['work_duration'] ?? 1) * (float)($item['unit_price'] ?? 0));
                $amtC = max(0, (int)round($itemTotal * 100));
                if ($amtC > 0) {
                    if ($subId > 0 && isset($validSubcatMap[$subId])) {
                        $reqDetailGrossC[$subId][$comp] = ($reqDetailGrossC[$subId][$comp] ?? 0) + $amtC;
                        $reqCompGrossC[$comp] += $amtC;
                    } else {
                        // Orphan detail_rap whose subcategory no longer exists -> preserve financially via global queue
                        $reqGlobalGrossC[$comp] += $amtC;
                        $reqCompGrossC[$comp] += $amtC;
                    }
                }
                continue;
            }

            // Borongan detail_rap (supports sequential filling across subcat_details)
            $itemQty = function_exists('getRequestItemEffectiveQty')
                ? getRequestItemEffectiveQty($item)
                : (float)($item['quantity'] ?? 0);
            $itemPrice = (float)($item['unit_price'] ?? 0);
            $itemTotalC = max(0, (int)round(($itemQty * $itemPrice) * 100));
            if ($itemTotalC <= 0) {
                continue;
            }

            $subcatDetails = hasValidSubcatDetails($item['subcat_details'] ?? null)
                ? json_decode((string)$item['subcat_details'], true)
                : null;

            if (!empty($subcatDetails) && is_array($subcatDetails)) {
                $remainingQty = $itemQty;
                $itemCode = (string)($item['item_code'] ?? '');
                $subQtyAlloc = [];
                $lastValidSubId = 0;

                foreach ($subcatDetails as $sd) {
                    if (!is_array($sd)) continue;
                    $subId = (int)($sd['subcategory_id'] ?? 0);
                    if (!isset($validSubcatMap[$subId])) continue;
                    $lastValidSubId = $subId;

                    if ($remainingQty <= 1e-9) continue;

                    if ($itemCode !== '' && isset($rapQtyMap[$itemCode][$subId])) {
                        $rapQty = (float)$rapQtyMap[$itemCode][$subId];
                    } else {
                        $rapQty = (float)($sd['rap_qty'] ?? 0);
                    }
                    $usedAlready = $usedByItemSubcat[$itemCode][$subId] ?? 0.0;
                    $actualSisa = max(0.0, $rapQty - $usedAlready);

                    $fillAmount = min($remainingQty, $actualSisa);
                    if ($fillAmount <= 1e-9) continue;

                    $subQtyAlloc[$subId] = ($subQtyAlloc[$subId] ?? 0.0) + $fillAmount;
                    $usedByItemSubcat[$itemCode][$subId] = $usedAlready + $fillAmount;
                    $remainingQty -= $fillAmount;
                }

                if ($remainingQty > 1e-9 && $lastValidSubId > 0) {
                    $subQtyAlloc[$lastValidSubId] = ($subQtyAlloc[$lastValidSubId] ?? 0.0) + $remainingQty;
                    $usedByItemSubcat[$itemCode][$lastValidSubId] = ($usedByItemSubcat[$itemCode][$lastValidSubId] ?? 0.0) + $remainingQty;
                }

                if (!empty($subQtyAlloc)) {
                    // Conserve exact integer cents of this item across its filled subcategories
                    $allocC = distributeCentsLargestRemainder($itemTotalC, $subQtyAlloc);
                    foreach ($allocC as $subId => $amtC) {
                        if ($amtC <= 0) continue;
                        $reqDetailGrossC[$subId][$comp] = ($reqDetailGrossC[$subId][$comp] ?? 0) + $amtC;
                        $reqCompGrossC[$comp] += $amtC;
                    }
                } else {
                    $reqGlobalGrossC[$comp] += $itemTotalC;
                    $reqCompGrossC[$comp] += $itemTotalC;
                }
            } else {
                $subId = (int)($item['subcategory_id'] ?? 0);
                if ($subId > 0 && isset($validSubcatMap[$subId])) {
                    $reqDetailGrossC[$subId][$comp] = ($reqDetailGrossC[$subId][$comp] ?? 0) + $itemTotalC;
                    $reqCompGrossC[$comp] += $itemTotalC;
                } else {
                    $reqGlobalGrossC[$comp] += $itemTotalC;
                    $reqCompGrossC[$comp] += $itemTotalC;
                }
            }
        }

        // Step 3: Strict Same-Component Actualization (ZERO cross-component spillover!)
        $isActualized = ($reqStatus === 'approved') && ((int)($req['is_actualized'] ?? 0) === 1);
        $compDeductionC = ['upah' => 0, 'material' => 0, 'alat' => 0];

        if ($isActualized) {
            foreach ($comps as $c) {
                $grossC = $reqCompGrossC[$c];
                $remC = max(0, (int)round(((float)($req['remaining_' . $c] ?? 0)) * 100));
                $dedC = min($grossC, $remC);
                $excessC = max(0, $remC - $grossC);

                $compDeductionC[$c] = $dedC;
                if ($excessC > 0) {
                    $anomalies[] = [
                        'type' => 'actualization_exceeds_component_gross',
                        'request_id' => $reqId,
                        'request_number' => $reqNum,
                        'component' => $c,
                        'gross_cents' => $grossC,
                        'remaining_cents' => $remC,
                        'excess_cents' => $excessC,
                        'gross' => round($grossC / 100, 2),
                        'remaining' => round($remC / 100, 2),
                        'excess' => round($excessC / 100, 2),
                    ];
                }
            }
        }

        // Distribute deduction $D_{r,c} strictly within component $c using Largest Remainder Method
        $reqGlobalNetC = ['upah' => 0, 'material' => 0, 'alat' => 0];
        foreach ($comps as $c) {
            $grossC = $reqCompGrossC[$c];
            if ($grossC <= 0) continue;

            // Ordered weights: detail subcategories (in canonical $orderedSubIds order) + '__global__'
            $weights = [];
            $caps = [];
            foreach ($orderedSubIds as $sid) {
                $g = (int)($reqDetailGrossC[$sid][$c] ?? 0);
                if ($g > 0) {
                    $weights['s:' . $sid] = $g;
                    $caps['s:' . $sid] = $g;
                }
            }
            if ($reqGlobalGrossC[$c] > 0) {
                $weights['__global__'] = $reqGlobalGrossC[$c];
                $caps['__global__'] = $reqGlobalGrossC[$c];
            }

            $dedMap = ($compDeductionC[$c] > 0)
                ? distributeCentsLargestRemainder($compDeductionC[$c], $weights, $caps)
                : [];

            // Step 4 (Pass 1): Commit detailNet directly to subcategory accumulators
            foreach ($orderedSubIds as $sid) {
                $g = (int)($reqDetailGrossC[$sid][$c] ?? 0);
                if ($g <= 0) continue;
                $netC = $g - (int)($dedMap['s:' . $sid] ?? 0);
                if ($netC <= 0) continue;

                $detailBreakdownC[$sid][$c] += $netC;
                $breakdownC[$sid][$c] += $netC;
                $spendingC[$sid] += $netC;
                $detailNetTotalC += $netC;

                if (!isset($weeklyC[$sid][$targetWeek])) {
                    $weeklyC[$sid][$targetWeek] = ['upah' => 0, 'material' => 0, 'alat' => 0, 'total' => 0];
                }
                $weeklyC[$sid][$targetWeek][$c] += $netC;
                $weeklyC[$sid][$targetWeek]['total'] += $netC;
                $weeklyReqIds[$sid][$targetWeek][$reqId] = true;
            }

            if ($reqGlobalGrossC[$c] > 0) {
                $gNetC = $reqGlobalGrossC[$c] - (int)($dedMap['__global__'] ?? 0);
                if ($gNetC > 0) {
                    $reqGlobalNetC[$c] = $gNetC;
                    $quickNetTotalC += $gNetC;
                }
            }
        }

        if (($reqGlobalNetC['upah'] + $reqGlobalNetC['material'] + $reqGlobalNetC['alat']) > 0) {
            $quickRequestsQueue[] = [
                'req_id' => $reqId,
                'week' => $targetWeek,
                'net' => $reqGlobalNetC,
            ];
        }
    }

    // Step 4 (continued): Initialize R_{s,c} and detail_overbudget[s][c] after Pass 1
    $R = []; // STRICT same-component remaining cap (ONLY modified in Sub-Phase 2.1!)
    foreach ($orderedSubIds as $sid) {
        $R[$sid] = ['upah' => 0, 'material' => 0, 'alat' => 0];
        foreach ($comps as $c) {
            $R[$sid][$c] = max(0, $T[$sid][$c] - $detailBreakdownC[$sid][$c]);
            $detailOverbudgetC[$sid][$c] = max(0, $detailBreakdownC[$sid][$c] - $T[$sid][$c]);
        }
    }

    // Step 8 fast-path check: Project has zero total RAP target (or 0 subcategories)
    if ($Tproj <= 0 || empty($orderedSubIds)) {
        foreach ($quickRequestsQueue as $qEntry) {
            $reqId = $qEntry['req_id'];
            $wk = $qEntry['week'];
            foreach ($comps as $c) {
                $amtC = $qEntry['net'][$c];
                if ($amtC <= 0) continue;
                $unallocatedByCompC[$c] += $amtC;
                if (!isset($unallocatedWeeklyC[$wk])) {
                    $unallocatedWeeklyC[$wk] = ['upah' => 0, 'material' => 0, 'alat' => 0, 'total' => 0];
                }
                $unallocatedWeeklyC[$wk][$c] += $amtC;
                $unallocatedWeeklyC[$wk]['total'] += $amtC;
                $unallocatedWeeklyReqIds[$wk][$reqId] = true;
            }
        }
    } else {
        // Step 5 — Pass 2, Sub-Phase 2.1: Strict Within-Cap Allocation Per Component
        $overflowQueueSameComp = [];
        $zeroTargetCompQueue = [];

        foreach ($quickRequestsQueue as $qEntry) {
            $reqId = $qEntry['req_id'];
            $wk = $qEntry['week'];

            foreach ($comps as $c) {
                $A = $qEntry['net'][$c];
                if ($A <= 0) continue;

                if ($TprojComp[$c] <= 0) {
                    $zeroTargetCompQueue[] = ['req_id' => $reqId, 'comp' => $c, 'week' => $wk, 'amount' => $A];
                    continue;
                }

                // Sum strictly same-component remaining cap S_c
                $weights = [];
                $caps = [];
                $Sc = 0;
                foreach ($orderedSubIds as $sid) {
                    if ($R[$sid][$c] > 0) {
                        $weights[$sid] = $R[$sid][$c];
                        $caps[$sid] = $R[$sid][$c];
                        $Sc += $R[$sid][$c];
                    }
                }

                $Afit = min($A, $Sc);
                if ($Afit > 0) {
                    $alloc = distributeCentsLargestRemainder($Afit, $weights, $caps);
                    foreach ($alloc as $sid => $valC) {
                        if ($valC <= 0) continue;
                        $R[$sid][$c] -= $valC; // ONLY R_{s,c} of same component is decremented!
                        $quickWithinCapC[$sid][$c] += $valC;
                        $breakdownC[$sid][$c] += $valC;
                        $spendingC[$sid] += $valC;
                        if (!isset($weeklyC[$sid][$wk])) {
                            $weeklyC[$sid][$wk] = ['upah' => 0, 'material' => 0, 'alat' => 0, 'total' => 0];
                        }
                        $weeklyC[$sid][$wk][$c] += $valC;
                        $weeklyC[$sid][$wk]['total'] += $valC;
                        $weeklyReqIds[$sid][$wk][$reqId] = true;
                    }
                }

                $Aovf = $A - $Afit;
                if ($Aovf > 0) {
                    $overflowQueueSameComp[] = ['req_id' => $reqId, 'comp' => $c, 'week' => $wk, 'amount' => $Aovf];
                }
            }
        }

        // Step 6 — Pass 2, Sub-Phase 2.2A: Same-Component Overflow (ZERO cross-component contamination!)
        foreach ($overflowQueueSameComp as $ovf) {
            $reqId = $ovf['req_id'];
            $c = $ovf['comp'];
            $wk = $ovf['week'];
            $Aovf = $ovf['amount'];

            $weights = [];
            foreach ($orderedSubIds as $sid) {
                if ($T[$sid][$c] > 0) {
                    $weights[$sid] = $T[$sid][$c];
                }
            }
            $alloc = distributeCentsLargestRemainder($Aovf, $weights);
            foreach ($alloc as $sid => $valC) {
                if ($valC <= 0) continue;
                // NOTE: NEVER touches R_{s,k} or U_s!
                $quickOverbudgetC[$sid][$c] += $valC;
                $breakdownC[$sid][$c] += $valC;
                $spendingC[$sid] += $valC;
                $sameCompOverbudgetC += $valC;
                if (!isset($weeklyC[$sid][$wk])) {
                    $weeklyC[$sid][$wk] = ['upah' => 0, 'material' => 0, 'alat' => 0, 'total' => 0];
                }
                $weeklyC[$sid][$wk][$c] += $valC;
                $weeklyC[$sid][$wk]['total'] += $valC;
                $weeklyReqIds[$sid][$wk][$reqId] = true;
            }
        }

        // Step 7 — Pass 2, Sub-Phase 2.2B: Components with T_{proj,c} = 0 (compute U_s ONCE after all 2.1!)
        if (!empty($zeroTargetCompQueue)) {
            $U = [];
            foreach ($orderedSubIds as $sid) {
                $U[$sid] = $R[$sid]['upah'] + $R[$sid]['material'] + $R[$sid]['alat'];
            }

            foreach ($zeroTargetCompQueue as $zItem) {
                $reqId = $zItem['req_id'];
                $c = $zItem['comp'];
                $wk = $zItem['week'];
                $A = $zItem['amount'];

                // Sub-step 2.2B.1: Absorb into free project capacity U_s
                $uWeights = [];
                $uCaps = [];
                $Su = 0;
                foreach ($orderedSubIds as $sid) {
                    if ($U[$sid] > 0) {
                        $uWeights[$sid] = $U[$sid];
                        $uCaps[$sid] = $U[$sid];
                        $Su += $U[$sid];
                    }
                }

                $Across = min($A, $Su);
                if ($Across > 0) {
                    $alloc = distributeCentsLargestRemainder($Across, $uWeights, $uCaps);
                    foreach ($alloc as $sid => $valC) {
                        if ($valC <= 0) continue;
                        $U[$sid] -= $valC; // Does NOT touch R_{s,k}!
                        $quickCrossAbsorbedC[$sid][$c] += $valC;
                        $quickOverbudgetC[$sid][$c] += $valC; // Overbudget for component c (absorbed by project slack)
                        $breakdownC[$sid][$c] += $valC;
                        $spendingC[$sid] += $valC;
                        $crossAbsorbedTotalC += $valC;
                        if (!isset($weeklyC[$sid][$wk])) {
                            $weeklyC[$sid][$wk] = ['upah' => 0, 'material' => 0, 'alat' => 0, 'total' => 0];
                        }
                        $weeklyC[$sid][$wk][$c] += $valC;
                        $weeklyC[$sid][$wk]['total'] += $valC;
                        $weeklyReqIds[$sid][$wk][$reqId] = true;
                    }
                }

                // Sub-step 2.2B.2: Excess beyond total project slack U_s -> project overbudget weighted by T_s
                $Arem = $A - $Across;
                if ($Arem > 0) {
                    $tWeights = [];
                    foreach ($orderedSubIds as $sid) {
                        if ($Ts[$sid] > 0) {
                            $tWeights[$sid] = $Ts[$sid];
                        }
                    }
                    $alloc = distributeCentsLargestRemainder($Arem, $tWeights);
                    foreach ($alloc as $sid => $valC) {
                        if ($valC <= 0) continue;
                        $quickOverbudgetC[$sid][$c] += $valC;
                        $breakdownC[$sid][$c] += $valC;
                        $spendingC[$sid] += $valC;
                        $projectOverbudgetC += $valC;
                        if (!isset($weeklyC[$sid][$wk])) {
                            $weeklyC[$sid][$wk] = ['upah' => 0, 'material' => 0, 'alat' => 0, 'total' => 0];
                        }
                        $weeklyC[$sid][$wk][$c] += $valC;
                        $weeklyC[$sid][$wk]['total'] += $valC;
                        $weeklyReqIds[$sid][$wk][$reqId] = true;
                    }
                }
            }
        }
    }

    // Step 9 & 10: Convert cents -> Rupiah & compute exact totals
    $toRp = function (int $cents): float {
        return round($cents / 100, 2);
    };

    $spending = [];
    $breakdown = [];
    $detailBreakdown = [];
    $detailOverbudget = [];
    $quickWithinCap = [];
    $quickOverbudget = [];
    $quickCrossAbsorbed = [];
    $weekly = [];
    $weeklyReqIdsOut = [];
    $targetsOut = [];

    $sumSpendingC = 0;
    $withinCapTotalC = 0;
    $quickOverbudgetTotalC = 0;
    $detailOverbudgetTotalC = 0;
    $directByCompC = ['upah' => 0, 'material' => 0, 'alat' => 0];

    foreach ($orderedSubIds as $sid) {
        $spending[$sid] = $toRp($spendingC[$sid]);
        $sumSpendingC += $spendingC[$sid];

        $breakdown[$sid] = [];
        $detailBreakdown[$sid] = [];
        $detailOverbudget[$sid] = [];
        $quickWithinCap[$sid] = [];
        $quickOverbudget[$sid] = [];
        $quickCrossAbsorbed[$sid] = [];
        $targetsOut[$sid] = ['total' => $toRp($Ts[$sid])];

        foreach ($comps as $c) {
            $breakdown[$sid][$c] = $toRp($breakdownC[$sid][$c]);
            $detailBreakdown[$sid][$c] = $toRp($detailBreakdownC[$sid][$c]);
            $detailOverbudget[$sid][$c] = $toRp($detailOverbudgetC[$sid][$c]);
            $quickWithinCap[$sid][$c] = $toRp($quickWithinCapC[$sid][$c]);
            $quickOverbudget[$sid][$c] = $toRp($quickOverbudgetC[$sid][$c]);
            $quickCrossAbsorbed[$sid][$c] = $toRp($quickCrossAbsorbedC[$sid][$c]);
            $targetsOut[$sid][$c] = $toRp($T[$sid][$c]);

            $withinCapTotalC += $quickWithinCapC[$sid][$c];
            $quickOverbudgetTotalC += $quickOverbudgetC[$sid][$c];
            $detailOverbudgetTotalC += $detailOverbudgetC[$sid][$c];
            $directByCompC[$c] += $breakdownC[$sid][$c];
        }

        if (!empty($weeklyC[$sid])) {
            ksort($weeklyC[$sid]);
            foreach ($weeklyC[$sid] as $wk => $wVals) {
                $weekly[$sid][$wk] = [
                    'upah' => $toRp($wVals['upah']),
                    'material' => $toRp($wVals['material']),
                    'alat' => $toRp($wVals['alat']),
                    'total' => $toRp($wVals['total']),
                ];
                $weeklyReqIdsOut[$sid][$wk] = array_map('intval', array_keys($weeklyReqIds[$sid][$wk] ?? []));
                sort($weeklyReqIdsOut[$sid][$wk]);
            }
        }
    }

    $unallocTotalC = $unallocatedByCompC['upah'] + $unallocatedByCompC['material'] + $unallocatedByCompC['alat'];
    foreach ($comps as $c) {
        $directByCompC[$c] += $unallocatedByCompC[$c];
    }

    $unallocWeeklyOut = [];
    $unallocWeeklyReqIdsOut = [];
    if (!empty($unallocatedWeeklyC)) {
        ksort($unallocatedWeeklyC);
        foreach ($unallocatedWeeklyC as $wk => $wVals) {
            $unallocWeeklyOut[$wk] = [
                'upah' => $toRp($wVals['upah']),
                'material' => $toRp($wVals['material']),
                'alat' => $toRp($wVals['alat']),
                'total' => $toRp($wVals['total']),
            ];
            $unallocWeeklyReqIdsOut[$wk] = array_map('intval', array_keys($unallocatedWeeklyReqIds[$wk] ?? []));
            sort($unallocWeeklyReqIdsOut[$wk]);
        }
    }

    $expectedDirectC = $detailNetTotalC + $quickNetTotalC;
    $actualDirectC = $sumSpendingC + $unallocTotalC;
    if ($expectedDirectC !== $actualDirectC) {
        $anomalies[] = [
            'type' => 'internal_conservation_mismatch',
            'expected_cents' => $expectedDirectC,
            'actual_cents' => $actualDirectC,
            'diff_cents' => $actualDirectC - $expectedDirectC,
        ];
    }

    return [
        'spending' => $spending,
        'breakdown' => $breakdown,
        'weekly' => $weekly,
        'weekly_req_ids' => $weeklyReqIdsOut,
        'detail_breakdown' => $detailBreakdown,
        'detail_overbudget' => $detailOverbudget,
        'quick_within_cap' => $quickWithinCap,
        'quick_overbudget' => $quickOverbudget,
        'quick_cross_absorbed' => $quickCrossAbsorbed,
        'unallocated_overbudget' => [
            'total' => $toRp($unallocTotalC),
            'upah' => $toRp($unallocatedByCompC['upah']),
            'material' => $toRp($unallocatedByCompC['material']),
            'alat' => $toRp($unallocatedByCompC['alat']),
            'by_component' => [
                'upah' => $toRp($unallocatedByCompC['upah']),
                'material' => $toRp($unallocatedByCompC['material']),
                'alat' => $toRp($unallocatedByCompC['alat']),
            ],
            'weekly' => $unallocWeeklyOut,
            'weekly_req_ids' => $unallocWeeklyReqIdsOut,
        ],
        'unallocated_weekly' => $unallocWeeklyOut,
        'unallocated_weekly_req_ids' => $unallocWeeklyReqIdsOut,
        'targets' => $targetsOut,
        'totals' => [
            'target_rap_total' => $toRp($Tproj),
            'target_rap_by_component' => [
                'upah' => $toRp($TprojComp['upah']),
                'material' => $toRp($TprojComp['material']),
                'alat' => $toRp($TprojComp['alat']),
            ],
            'detail_net_total' => $toRp($detailNetTotalC),
            'quick_net_total' => $toRp($quickNetTotalC),
            'grand_direct_excl_ppn' => $toRp($actualDirectC),
            'allocated_direct_total' => $toRp($sumSpendingC),
            'direct_by_component' => [
                'upah' => $toRp($directByCompC['upah']),
                'material' => $toRp($directByCompC['material']),
                'alat' => $toRp($directByCompC['alat']),
            ],
            'within_cap_total' => $toRp($withinCapTotalC),
            'quick_overbudget_total' => $toRp($quickOverbudgetTotalC),
            'same_comp_overbudget' => $toRp($sameCompOverbudgetC),
            'cross_absorbed_total' => $toRp($crossAbsorbedTotalC),
            'project_overbudget' => $toRp($projectOverbudgetC),
            'detail_overbudget_total' => $toRp($detailOverbudgetTotalC),
            'unallocated_overbudget_total' => $toRp($unallocTotalC),
        ],
        'anomalies' => $anomalies,
    ];
}

/**
 * Load project data from DB and run the Two-Pass Allocation Engine with request-local caching.
 *
 * @param int $projectId
 * @param array $statuses Request statuses to include (default ['approved'])
 * @param int|null $excludeRequestId Optional request ID to exclude (for resubmit)
 * @param string|null $startDate Optional filter start date (YYYY-MM-DD)
 * @param string|null $endDate Optional filter end date (YYYY-MM-DD)
 * @param bool $forceRefresh Bypass static cache
 * @param PDO|null $pdo Optional PDO connection (useful inside transactions / tests)
 * @return array
 */
function computeProjectAllocation(
    int $projectId,
    array $statuses = ['approved'],
    ?int $excludeRequestId = null,
    ?string $startDate = null,
    ?string $endDate = null,
    bool $forceRefresh = false,
    ?PDO $pdo = null
): array {
    $projectId = intval($projectId);
    if ($projectId <= 0) {
        return runTwoPassAllocationEngine([], [], [], []);
    }

    $normStatuses = array_values(array_unique(array_map('strtolower', $statuses)));
    sort($normStatuses);
    $cacheKey = $projectId . ':' . implode(',', $normStatuses) . ':' . ($excludeRequestId ?? '0') . ':' . ($startDate ?? '') . ':' . ($endDate ?? '');

    $store = &_allocationEngineCache();
    if (!$forceRefresh && $pdo === null && isset($store['allocation'][$cacheKey])) {
        return $store['allocation'][$cacheKey];
    }

    $conn = $pdo ?? getDB();

    $projStmt = $conn->prepare("SELECT * FROM projects WHERE id = ?");
    $projStmt->execute([$projectId]);
    $project = $projStmt->fetch(PDO::FETCH_ASSOC);
    if (!$project) {
        return runTwoPassAllocationEngine([], [], [], []);
    }

    $rapOverheadPct = function_exists('getProjectOverheadProfitPct')
        ? getProjectOverheadProfitPct($project, 'rap')
        : (!empty($project['overhead_apply_rap']) ? floatval($project['overhead_profit_percentage'] ?? 0) : 0.0);
    $ohMult = 1.0 + ($rapOverheadPct / 100.0);

    // Deterministic subcategory list
    $subStmt = $conn->prepare("
        SELECT rs.id, rs.volume AS rab_volume, rap.volume AS rap_volume
        FROM rab_subcategories rs
        JOIN rab_categories rc ON rs.category_id = rc.id
        LEFT JOIN rap_items rap ON rap.subcategory_id = rs.id
        WHERE rc.project_id = ?
        ORDER BY rc.sort_order ASC, rc.code ASC, rs.sort_order ASC, rs.code ASC, rs.id ASC
    ");
    $subStmt->execute([$projectId]);
    $subRows = $subStmt->fetchAll(PDO::FETCH_ASSOC);

    $rapBreakdowns = function_exists('batchGetRapItemBreakdowns')
        ? batchGetRapItemBreakdowns($projectId)
        : [];
    $rapQtyMap = function_exists('batchGetSubcatRapItemQtyMap')
        ? batchGetSubcatRapItemQtyMap($projectId)
        : [];

    $subcategories = [];
    foreach ($subRows as $sr) {
        $sid = (int)$sr['id'];
        $rapVol = (isset($sr['rap_volume']) && $sr['rap_volume'] !== null)
            ? floatval($sr['rap_volume'])
            : floatval($sr['rab_volume'] ?? 0);
        $bd = $rapBreakdowns[$sid] ?? ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0];
        $subcategories[] = [
            'id' => $sid,
            'target_upah' => max(0.0, floatval($bd['upah'] ?? 0.0) * $ohMult * $rapVol),
            'target_material' => max(0.0, floatval($bd['material'] ?? 0.0) * $ohMult * $rapVol),
            'target_alat' => max(0.0, floatval($bd['alat'] ?? 0.0) * $ohMult * $rapVol),
        ];
    }

    // Fetch matching requests in deterministic order r.id ASC
    if (empty($normStatuses)) {
        $result = runTwoPassAllocationEngine($subcategories, [], [], $rapQtyMap);
        if ($pdo === null) $store['allocation'][$cacheKey] = $result;
        return $result;
    }

    $stPlaceholders = implode(',', array_fill(0, count($normStatuses), '?'));
    $reqWhere = "r.project_id = ? AND r.status IN ({$stPlaceholders})";
    $reqParams = array_merge([$projectId], $normStatuses);

    if ($excludeRequestId !== null && $excludeRequestId > 0) {
        $reqWhere .= " AND r.id != ?";
        $reqParams[] = $excludeRequestId;
    }
    if ($startDate) {
        $reqWhere .= " AND DATE(COALESCE(r.request_date, r.created_at)) >= ?";
        $reqParams[] = $startDate;
    }
    if ($endDate) {
        $reqWhere .= " AND DATE(COALESCE(r.request_date, r.created_at)) <= ?";
        $reqParams[] = $endDate;
    }

    $reqStmt = $conn->prepare("
        SELECT r.id, r.request_number, r.request_type, r.status, r.target_week, r.week_number, r.is_actualized,
               ra.remaining_upah, ra.remaining_material, ra.remaining_alat
        FROM requests r
        LEFT JOIN request_actuals ra ON ra.request_id = r.id
        WHERE {$reqWhere}
        ORDER BY r.id ASC
    ");
    $reqStmt->execute($reqParams);
    $requests = $reqStmt->fetchAll(PDO::FETCH_ASSOC);

    $itemsByReq = [];
    if (!empty($requests)) {
        $reqIds = array_column($requests, 'id');
        $idPlaceholders = implode(',', array_fill(0, count($reqIds), '?'));
        $itemStmt = $conn->prepare("
            SELECT reqi.id, reqi.request_id, reqi.subcategory_id, reqi.subcat_details,
                   reqi.item_name, reqi.item_code, reqi.item_type, reqi.allocation_scope,
                   reqi.unit_price, reqi.quantity, reqi.work_type, reqi.work_quantity, reqi.work_duration,
                   pi.category AS pi_category
            FROM request_items reqi
            LEFT JOIN project_items pi ON pi.item_code = reqi.item_code AND pi.project_id = ?
            WHERE reqi.request_id IN ({$idPlaceholders})
            ORDER BY reqi.request_id ASC, reqi.id ASC
        ");
        $itemStmt->execute(array_merge([$projectId], $reqIds));
        foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $itemsByReq[(int)$it['request_id']][] = $it;
        }
    }

    $result = runTwoPassAllocationEngine($subcategories, $requests, $itemsByReq, $rapQtyMap);

    if ($pdo === null) {
        $store['allocation'][$cacheKey] = $result;
    }
    return $result;
}

// =============================================================================
// 4. QTY & VOLUME SYNCHRONIZATION (ANTI REPEATED DEDUCTION ON ZERO-RAP SUBCATS)
// =============================================================================

/**
 * Pure computation of Quick Request consumption ratios per subcategory & component from an
 * allocation engine result.
 *
 * Rules (Section 8.2):
 *   - Case 1 (T_{s,c} > 0):               r_raw = Q_{s,c} / T_{s,c}
 *   - Case 2 (T_{s,c} = 0, T_s > 0, Q>0): r_raw = Q_{s,c} / T_s
 *   - Case 3 (T_{s,c} = 0, T_s > 0, Q=0): r_raw = 0.0
 *   - Case 4 (T_s = 0, zero-RAP subcat):  r_raw = 0.0  (NEVER apply global project ratio!)
 *   - r_eff      = min(1.0, max(0.0, r_raw))
 *   - r_overflow = max(0.0, r_raw - 1.0)
 *
 * @param array $allocation Result from runTwoPassAllocationEngine() / computeProjectAllocation()
 * @return array [subcat_id => ['upah' => ['raw'=>float,'eff'=>float,'overflow'=>float,'allocated'=>float,'target'=>float], ...]]
 */
function computeQuickConsumptionRatiosFromAllocation(array $allocation): array {
    $comps = ['upah', 'material', 'alat'];
    $targets = $allocation['targets'] ?? [];
    $quickWithin = $allocation['quick_within_cap'] ?? [];
    $quickOver = $allocation['quick_overbudget'] ?? [];

    $ratios = [];
    foreach ($targets as $sid => $tInfo) {
        $Ts = floatval($tInfo['total'] ?? 0.0);
        $ratios[$sid] = [];
        foreach ($comps as $c) {
            $Tsc = floatval($tInfo[$c] ?? 0.0);
            $Qsc = floatval($quickWithin[$sid][$c] ?? 0.0) + floatval($quickOver[$sid][$c] ?? 0.0);

            if ($Ts <= 0.0) {
                // Case 4: Zero-RAP subcategory -> NEVER deduct physical capacity repeatedly
                $raw = 0.0;
            } elseif ($Tsc > 0.0) {
                // Case 1: Component has positive target RAP
                $raw = $Qsc / $Tsc;
            } elseif ($Qsc > 0.0) {
                // Case 2: Component target is 0, subcat total target > 0, absorbed quick cost > 0
                $raw = $Qsc / $Ts;
            } else {
                // Case 3
                $raw = 0.0;
            }

            $eff = min(1.0, max(0.0, $raw));
            $overflow = max(0.0, $raw - 1.0);

            $ratios[$sid][$c] = [
                'raw' => $raw,
                'eff' => $eff,
                'overflow' => $overflow,
                'allocated' => round($Qsc, 2),
                'target' => round($Tsc, 2),
            ];
        }
    }

    return $ratios;
}

/**
 * DB wrapper to fetch Quick Request consumption ratios for a project.
 *
 * @param int $projectId
 * @param array $statuses Active statuses to include (default pending + pm_approved + approved)
 * @param int|null $excludeRequestId
 * @param bool $forceRefresh
 * @param PDO|null $pdo
 * @return array
 */
function getProjectQuickConsumptionRatios(
    int $projectId,
    array $statuses = ['pending', 'pm_approved', 'approved'],
    ?int $excludeRequestId = null,
    bool $forceRefresh = false,
    ?PDO $pdo = null
): array {
    $alloc = computeProjectAllocation($projectId, $statuses, $excludeRequestId, null, null, $forceRefresh, $pdo);
    return computeQuickConsumptionRatiosFromAllocation($alloc);
}

// =============================================================================
// 5. CANONICAL PROJECT FINANCIAL SUMMARY (SINGLE SOURCE OF TRUTH FOR PPN)
// =============================================================================

/**
 * Compute canonical project financial summary with unambiguous Excl. PPN and Inc. PPN figures.
 * Used across view.php, actual.php, diagram.php, reports/dashboard.php, and all CSV/PDF exports.
 *
 * @param int $projectId
 * @param bool $forceRefresh
 * @param PDO|null $pdo
 * @return array|null
 */
function computeProjectFinancialSummary(int $projectId, bool $forceRefresh = false, ?PDO $pdo = null): ?array {
    $projectId = intval($projectId);
    if ($projectId <= 0) {
        return null;
    }

    $store = &_allocationEngineCache();
    if (!$forceRefresh && $pdo === null && isset($store['summary'][$projectId])) {
        return $store['summary'][$projectId];
    }

    $conn = $pdo ?? getDB();
    $projStmt = $conn->prepare("SELECT * FROM projects WHERE id = ?");
    $projStmt->execute([$projectId]);
    $project = $projStmt->fetch(PDO::FETCH_ASSOC);
    if (!$project) {
        return null;
    }

    $ppnPct = floatval($project['ppn_percentage'] ?? 11);
    $rabOverheadPct = function_exists('getProjectOverheadProfitPct')
        ? getProjectOverheadProfitPct($project, 'rab')
        : (!empty($project['overhead_apply_rab']) ? floatval($project['overhead_profit_percentage'] ?? 0) : 0.0);
    $rapOverheadPct = function_exists('getProjectOverheadProfitPct')
        ? getProjectOverheadProfitPct($project, 'rap')
        : (!empty($project['overhead_apply_rap']) ? floatval($project['overhead_profit_percentage'] ?? 0) : 0.0);

    $rabBreakdowns = function_exists('batchGetAhspComponentBreakdowns') ? batchGetAhspComponentBreakdowns($projectId) : [];
    $rapBreakdowns = function_exists('batchGetRapItemBreakdowns') ? batchGetRapItemBreakdowns($projectId) : [];

    $allocation = computeProjectAllocation($projectId, ['approved'], null, null, null, $forceRefresh, $pdo);
    $spendingMap = $allocation['spending'];

    $catStmt = $conn->prepare("SELECT * FROM rab_categories WHERE project_id = ? ORDER BY sort_order ASC, code ASC, id ASC");
    $catStmt->execute([$projectId]);
    $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

    $subStmt = $conn->prepare("
        SELECT rs.*, rap.volume AS rap_volume
        FROM rab_subcategories rs
        JOIN rab_categories rc ON rs.category_id = rc.id
        LEFT JOIN rap_items rap ON rap.subcategory_id = rs.id
        WHERE rc.project_id = ?
        ORDER BY rc.sort_order ASC, rc.code ASC, rs.sort_order ASC, rs.code ASC, rs.id ASC
    ");
    $subStmt->execute([$projectId]);
    $subsByCat = [];
    foreach ($subStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $subsByCat[(int)$s['category_id']][] = $s;
    }

    $categoryStats = [];
    $rabExclPpn = 0.0;
    $rapExclPpn = 0.0;
    $allocatedDirectExclPpn = 0.0;

    foreach ($categories as $cat) {
        $catId = (int)$cat['id'];
        $catRab = 0.0;
        $catRap = 0.0;
        $catActual = 0.0;

        foreach (($subsByCat[$catId] ?? []) as $sub) {
            $sid = (int)$sub['id'];
            $rabVol = floatval($sub['volume'] ?? 0);
            $rabBase = floatval($rabBreakdowns[$sub['ahsp_id']]['total'] ?? 0.0);
            $catRab += $rabVol * ($rabBase * (1 + ($rabOverheadPct / 100)));

            $rapVol = (isset($sub['rap_volume']) && $sub['rap_volume'] !== null) ? floatval($sub['rap_volume']) : $rabVol;
            $rapBase = floatval($rapBreakdowns[$sid]['total'] ?? 0.0);
            $catRap += $rapVol * ($rapBase * (1 + ($rapOverheadPct / 100)));

            $subAct = max(0.0, floatval($spendingMap[$sid] ?? 0.0));
            $catActual += $subAct;
        }

        $categoryStats[] = [
            'id' => $cat['id'],
            'code' => $cat['code'],
            'name' => $cat['name'],
            'rab_total' => $catRab,
            'rap_total' => $catRap,
            'actual_total' => $catActual,
        ];

        $rabExclPpn += $catRab;
        $rapExclPpn += $catRap;
        $allocatedDirectExclPpn += $catActual;
    }

    $unallocatedDirectExclPpn = floatval($allocation['unallocated_overbudget']['total'] ?? 0.0);
    $grandDirectExclPpn = round($allocatedDirectExclPpn + $unallocatedDirectExclPpn, 2);

    // Approved Non-RAB using canonical SQL condition
    $totExpr = function_exists('sqlRequestItemTotalExpr')
        ? sqlRequestItemTotalExpr('reqi')
        : "((CASE WHEN COALESCE(reqi.work_type, 'borongan') = 'harian' THEN COALESCE(reqi.work_quantity, 0) * COALESCE(reqi.work_duration, 1) ELSE COALESCE(reqi.quantity, 0) END) * COALESCE(reqi.unit_price, 0))";
    $nonRabCond = sqlNonRabItemCondition('req', 'reqi');
    $nrStmt = $conn->prepare("
        SELECT COALESCE(SUM({$totExpr}), 0) AS total_non_rab
        FROM requests req
        JOIN request_items reqi ON reqi.request_id = req.id
        WHERE req.project_id = ? AND req.status = 'approved' AND {$nonRabCond}
    ");
    $nrStmt->execute([$projectId]);
    $nonRabActualExclPpn = round(floatval($nrStmt->fetchColumn() ?? 0.0), 2);

    // Canonical PPN formulas (Section 6.3)
    $grandActualExclPpn = round($grandDirectExclPpn + $nonRabActualExclPpn, 2);
    $grandActualPpn = round($grandActualExclPpn * ($ppnPct / 100.0), 2);
    $grandActualIncPpn = round($grandActualExclPpn + $grandActualPpn, 2);
    $grandActualIncPpnRounded = ceil($grandActualIncPpn / 10) * 10;

    $rabPpn = round($rabExclPpn * ($ppnPct / 100.0), 2);
    $rabIncPpn = round($rabExclPpn + $rabPpn, 2);
    $rabIncPpnRounded = ceil($rabIncPpn / 10) * 10;

    $rapPpn = round($rapExclPpn * ($ppnPct / 100.0), 2);
    $rapIncPpn = round($rapExclPpn + $rapPpn, 2);
    $rapIncPpnRounded = ceil($rapIncPpn / 10) * 10;

    $summary = [
        'project' => $project,
        'project_id' => $projectId,
        'ppn_percentage' => $ppnPct,

        // Canonical keys (Section 6.3)
        'direct_actual_excl_ppn' => $grandDirectExclPpn,
        'allocated_direct_excl_ppn' => round($allocatedDirectExclPpn, 2),
        'unallocated_direct_excl_ppn' => round($unallocatedDirectExclPpn, 2),
        'non_rab_actual_excl_ppn' => $nonRabActualExclPpn,
        'grand_direct_excl_ppn' => $grandDirectExclPpn,
        'grand_actual_excl_ppn' => $grandActualExclPpn,
        'grand_actual_ppn' => $grandActualPpn,
        'grand_actual_inc_ppn' => $grandActualIncPpn,
        'grand_actual_inc_ppn_rounded' => $grandActualIncPpnRounded,

        'rab_excl_ppn' => $rabExclPpn,
        'rab_ppn' => $rabPpn,
        'rab_inc_ppn' => $rabIncPpn,
        'rab_inc_ppn_rounded' => $rabIncPpnRounded,

        'rap_excl_ppn' => $rapExclPpn,
        'rap_ppn' => $rapPpn,
        'rap_inc_ppn' => $rapIncPpn,
        'rap_inc_ppn_rounded' => $rapIncPpnRounded,

        // Apple-to-apple comparisons (Excl vs Excl, Inc vs Inc)
        'sisa_rap_excl_ppn' => $rapExclPpn - $grandDirectExclPpn,
        'sisa_rap_consolidated_excl_ppn' => $rapExclPpn - $grandActualExclPpn,
        'sisa_rap_inc_ppn_rounded' => $rapIncPpnRounded - $grandActualIncPpnRounded,
        'margin_direct_excl_ppn' => $rabExclPpn - $grandDirectExclPpn,
        'net_margin_excl_ppn' => $rabExclPpn - $grandActualExclPpn,
        'net_margin_inc_ppn_rounded' => $rabIncPpnRounded - $grandActualIncPpnRounded,

        'direct_by_component' => $allocation['totals']['direct_by_component'],
        'unallocated_overbudget' => $allocation['unallocated_overbudget'],
        'category_stats' => $categoryStats,
        'allocation' => $allocation,
    ];

    if ($pdo === null) {
        $store['summary'][$projectId] = $summary;
    }
    return $summary;
}
