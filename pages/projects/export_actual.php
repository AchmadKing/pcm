<?php
/**
 * Export Realisasi (Actualization) to CSV
 * PCC - Project Cost Control System
 */

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../config/database.php';

requireLogin();
requirePermission('reports.view');

$projectId = $_GET['id'] ?? null;

if (!$projectId || !canAccessProject($projectId)) {
    setFlash('error', 'Anda tidak memiliki akses ke proyek ini!');
    header('Location: index.php');
    exit;
}

// Get project
$project = dbGetRow("SELECT * FROM projects WHERE id = ?", [$projectId]);

if (!$project) {
    setFlash('error', 'Proyek tidak ditemukan!');
    header('Location: index.php');
    exit;
}

$targetType = $_GET['target'] ?? 'rap';
if (!in_array($targetType, ['rap', 'rab'])) {
    $targetType = 'rap';
}
$isRabTarget = ($targetType === 'rab');
$targetLabel = $isRabTarget ? 'RAB' : 'RAP';

$overheadPct = getProjectOverheadProfitPct($project, $targetType);
$regionName = $project['region_name'] ?? '-';

// Weekly progress setup
$weeklyRanges = [];
$showWeeklyColumns = false;
$hasWeeklyHistory = dbGetRow("SELECT 1 FROM requests WHERE project_id = ? AND status = 'approved' LIMIT 1", [$projectId]) ? true : false;
if ($project['status'] !== 'draft' || $hasWeeklyHistory) {
    if (!empty($project['start_date']) && !empty($project['duration_days'])) {
        $weeklyRanges = generateWeeklyRanges($project['start_date'], $project['duration_days']);
        $showWeeklyColumns = !empty($weeklyRanges);
    }
}

// Synchronize and load progress & actual spending data
$syncedProgress = syncProjectWeeklyProgress($projectId, true);
$batchActualSpending = $syncedProgress['spending'];
$batchActualBreakdown = $syncedProgress['breakdown'];
$weeklyData = [];
if ($showWeeklyColumns) {
    foreach ($syncedProgress['weekly'] as $sId => $wks) {
        foreach ($wks as $wNum => $wInfo) {
            $weeklyData[$sId][$wNum] = floatval($wInfo['total']);
        }
    }
}
$actualizationAdjustments = [];

// Batch-load all data needed (instead of per-subcategory queries)
$rapItemBreakdowns = batchGetRapItemBreakdowns($projectId);
$rabAhspBreakdownMap = batchGetAhspComponentBreakdowns($projectId);

// Get categories
$categories = dbGetAll("
    SELECT rc.id, rc.code, rc.name, rc.sort_order
    FROM rab_categories rc
    WHERE rc.project_id = ?
    ORDER BY rc.sort_order, rc.code
", [$projectId]);

// Set Headers for CSV
$filename = 'REALISASI_' . $targetLabel . '_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $project['name']) . '_' . date('Ymd') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$output = fopen('php://output', 'w');
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM

// File headers
fputcsv($output, ['LAPORAN REALISASI ANGGARAN & FISIK (TARGET ' . $targetLabel . ')'], ';');
fputcsv($output, [''], ';');
fputcsv($output, ['NAMA KEGIATAN', ':', $project['activity_name'] ?? '-'], ';');
fputcsv($output, ['PEKERJAAN', ':', $project['work_description'] ?? '-'], ';');
fputcsv($output, ['SUMBER DANA', ':', $project['funding_source'] ?? '-'], ';');
fputcsv($output, ['TAHUN ANGGARAN', ':', $project['budget_year']], ';');
fputcsv($output, ['NO. dan TGL KONTRAK', ':', ($project['contract_number'] ?? '-') . ' TANGGAL ' . ($project['contract_date'] ? formatDate($project['contract_date']) : '-')], ';');
fputcsv($output, ['PENYEDIA JASA', ':', $project['service_provider'] ?? '-'], ';');
fputcsv($output, ['KONS. PENGAWAS', ':', $project['supervisor_consultant'] ?? '-'], ';');
fputcsv($output, ['JANGKA WAKTU PELAKSANAAN', ':', ($project['duration_days'] ?? 0) . ' HARI'], ';');
fputcsv($output, ['WILAYAH', ':', $regionName], ';');
fputcsv($output, [''], ';');

// Setup column headers
$csvHeaders = [
    'No', 
    'URAIAN PEKERJAAN', 
    'SAT', 
    $targetLabel . ' TARGET (Rp)', 
    'REALISASI UPAH (Rp)', 
    'REALISASI MATERIAL (Rp)', 
    'REALISASI ALAT (Rp)', 
    'REALISASI TOTAL (Rp)', 
    'SELISIH (Rp)', 
    'PROGRESS (%)'
];

if ($showWeeklyColumns) {
    foreach ($weeklyRanges as $week) {
        $csvHeaders[] = 'Mgg ' . $week['week_number'] . ' (Rp)';
        $csvHeaders[] = 'Mgg ' . $week['week_number'] . ' (%)';
    }
}

fputcsv($output, $csvHeaders, ';');

// Totals variables
$grandTargetTotal = 0;
$grandActualUpah = 0;
$grandActualMaterial = 0;
$grandActualAlat = 0;
$grandActualTotal = 0;
$grandSelisih = 0;
$weeklyGrandTotals = [];

$catNum = 0;
foreach ($categories as $cat) {
    $catNum++;
    $catId = $cat['id'];
    
    // Subcategories
    $subcats = dbGetAll("
        SELECT rs.id, rs.code, rs.name, rs.unit, rs.volume as rab_volume,
               rs.ahsp_id,
               rap.volume as rap_volume,
               pa.ahsp_code
        FROM rab_subcategories rs
        LEFT JOIN rap_items rap ON rs.id = rap.subcategory_id
        LEFT JOIN project_ahsp pa ON rs.ahsp_id = pa.id
        WHERE rs.category_id = ?
        ORDER BY rs.sort_order, rs.code
    ", [$catId]);
    
    if (empty($subcats)) continue;
    
    // Print Category row
    $catRow = [$cat['code'], strtoupper($cat['name']), '', '', '', '', '', '', '', ''];
    if ($showWeeklyColumns) {
        foreach ($weeklyRanges as $week) {
            $catRow[] = '';
            $catRow[] = '';
        }
    }
    fputcsv($output, $catRow, ';');
    
    $catTargetTotal = 0;
    $catActualUpah = 0;
    $catActualMaterial = 0;
    $catActualAlat = 0;
    $catActualTotal = 0;
    $catSelisih = 0;
    $catWeeklyTotals = [];
    
    $itemNum = 0;
    foreach ($subcats as $sub) {
        $itemNum++;
        
        if ($isRabTarget) {
            $volume = floatval($sub['rab_volume']);
            $rabComponents = ($sub['ahsp_id'] && isset($rabAhspBreakdownMap[$sub['ahsp_id']])) 
                ? $rabAhspBreakdownMap[$sub['ahsp_id']] 
                : ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0, 'total' => 0.0];
            
            $baseUnitPrice = floatval($rabComponents['total'] ?? 0.0);
            $unitPriceWithOverhead = $baseUnitPrice * (1 + ($overheadPct / 100));
            $subTargetTotal = $volume * $unitPriceWithOverhead;
        } else {
            $volume = (isset($sub['rap_volume']) && $sub['rap_volume'] !== null) 
                ? floatval($sub['rap_volume']) 
                : floatval($sub['rab_volume']);
            
            $rapComponents = $rapItemBreakdowns[$sub['id']] ?? ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0, 'total' => 0.0];
            $baseUnitPrice = floatval($rapComponents['total'] ?? 0.0);
            
            $unitPriceWithOverhead = $baseUnitPrice * (1 + ($overheadPct / 100));
            $subTargetTotal = $volume * $unitPriceWithOverhead;
        }
        
        // Use pre-loaded actual spending
        $subActualTotal = $batchActualSpending[$sub['id']] ?? 0.0;
        
        // Use pre-loaded actual breakdown
        $breakdown = $batchActualBreakdown[$sub['id']] ?? ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0];
        $subActualUpah = $breakdown['upah'];
        $subActualMaterial = $breakdown['material'];
        $subActualAlat = $breakdown['alat'];
        
        // Adjust for actualization deduction
        $adjTotal = $actualizationAdjustments[$sub['id']] ?? 0;
        if ($adjTotal > 0) {
            $subActualSum = $subActualUpah + $subActualMaterial + $subActualAlat;
            if ($subActualSum > 0) {
                $subActualUpah -= $adjTotal * ($subActualUpah / $subActualSum);
                $subActualMaterial -= $adjTotal * ($subActualMaterial / $subActualSum);
                $subActualAlat -= $adjTotal * ($subActualAlat / $subActualSum);
            }
            $subActualTotal -= $adjTotal;
        }
        
        $subProgress = $subTargetTotal > 0 ? ($subActualTotal / $subTargetTotal) * 100 : 0;
        $subSelisih = $subTargetTotal - $subActualTotal;
        
        // Accumulate category totals
        $catTargetTotal += $subTargetTotal;
        $catActualUpah += $subActualUpah;
        $catActualMaterial += $subActualMaterial;
        $catActualAlat += $subActualAlat;
        $catActualTotal += $subActualTotal;
        $catSelisih += $subSelisih;
        
        // Prepare subcategory row
        $subcatRow = [
            $itemNum,
            $sub['name'],
            $sub['unit'],
            number_format($subTargetTotal, 2, ',', '.'),
            number_format($subActualUpah, 2, ',', '.'),
            number_format($subActualMaterial, 2, ',', '.'),
            number_format($subActualAlat, 2, ',', '.'),
            number_format($subActualTotal, 2, ',', '.'),
            number_format($subSelisih, 2, ',', '.'),
            number_format($subProgress, 1, ',', '.') . '%'
        ];
        
        if ($showWeeklyColumns) {
            foreach ($weeklyRanges as $week) {
                $weekNum = $week['week_number'];
                $weekRealization = $weeklyData[$sub['id']][$weekNum] ?? 0;
                $weekBobot = $subTargetTotal > 0 ? ($weekRealization / $subTargetTotal) * 100 : 0;
                
                $subcatRow[] = number_format($weekRealization, 2, ',', '.');
                $subcatRow[] = number_format($weekBobot, 2, ',', '.') . '%';
                
                if (!isset($catWeeklyTotals[$weekNum])) {
                    $catWeeklyTotals[$weekNum] = 0;
                }
                $catWeeklyTotals[$weekNum] += $weekRealization;
            }
        }
        
        fputcsv($output, $subcatRow, ';');
    }
    
    // Category Totals Row
    $catTotalRow = [
        '',
        'Jumlah Total ' . $cat['code'],
        '',
        number_format($catTargetTotal, 2, ',', '.'),
        number_format($catActualUpah, 2, ',', '.'),
        number_format($catActualMaterial, 2, ',', '.'),
        number_format($catActualAlat, 2, ',', '.'),
        number_format($catActualTotal, 2, ',', '.'),
        number_format($catSelisih, 2, ',', '.'),
        '' // Progress category average is not direct sum
    ];
    
    if ($showWeeklyColumns) {
        foreach ($weeklyRanges as $week) {
            $weekNum = $week['week_number'];
            $weekTotal = $catWeeklyTotals[$weekNum] ?? 0;
            $catWeekBobot = $catTargetTotal > 0 ? ($weekTotal / $catTargetTotal) * 100 : 0;
            $catTotalRow[] = number_format($weekTotal, 2, ',', '.');
            $catTotalRow[] = $catWeekBobot > 0 ? number_format($catWeekBobot, 2, ',', '.') . '%' : '-';
            
            if (!isset($weeklyGrandTotals[$weekNum])) {
                $weeklyGrandTotals[$weekNum] = 0;
            }
            $weeklyGrandTotals[$weekNum] += $weekTotal;
        }
    }
    
    fputcsv($output, $catTotalRow, ';');
    fputcsv($output, [''], ';'); // empty separator row
    
    // Accumulate grand totals
    $grandTargetTotal += $catTargetTotal;
    $grandActualUpah += $catActualUpah;
    $grandActualMaterial += $catActualMaterial;
    $grandActualAlat += $catActualAlat;
    $grandActualTotal += $catActualTotal;
    $grandSelisih += $catSelisih;
}

// Append neutral "Realisasi Tanpa Pagu RAP" row ONLY when unallocated_overbudget.total > 0 (T_proj = 0)
$unallocOver = $syncedProgress['unallocated_overbudget'] ?? ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0, 'total' => 0.0];
$unallocWeekly = $syncedProgress['unallocated_weekly'] ?? [];
if (floatval($unallocOver['total'] ?? 0.0) > 0.004) {
    $uUpah = floatval($unallocOver['upah'] ?? 0.0);
    $uMat = floatval($unallocOver['material'] ?? 0.0);
    $uAlat = floatval($unallocOver['alat'] ?? 0.0);
    $uTot = floatval($unallocOver['total'] ?? 0.0);

    $unallocRow = [
        '-',
        'Realisasi Tanpa Pagu RAP',
        'ls',
        '0,00',
        number_format($uUpah, 2, ',', '.'),
        number_format($uMat, 2, ',', '.'),
        number_format($uAlat, 2, ',', '.'),
        number_format($uTot, 2, ',', '.'),
        number_format(-$uTot, 2, ',', '.'),
        '-'
    ];
    if ($showWeeklyColumns) {
        foreach ($weeklyRanges as $week) {
            $weekNum = $week['week_number'];
            $wVal = floatval($unallocWeekly[$weekNum]['total'] ?? 0.0);
            $unallocRow[] = number_format($wVal, 2, ',', '.');
            $unallocRow[] = '-';
            if (!isset($weeklyGrandTotals[$weekNum])) {
                $weeklyGrandTotals[$weekNum] = 0;
            }
            $weeklyGrandTotals[$weekNum] += $wVal;
        }
    }
    fputcsv($output, $unallocRow, ';');
    fputcsv($output, [''], ';');

    $grandActualUpah += $uUpah;
    $grandActualMaterial += $uMat;
    $grandActualAlat += $uAlat;
    $grandActualTotal += $uTot;
    $grandSelisih -= $uTot;
}

// Automatically append "Lain-Lain" category at the bottom if there are approved Non-RAB transactions
$nonRabTx = getProjectNonRabTransactions($projectId);
if (!empty($nonRabTx)) {
    $lastCatCode = !empty($categories) ? trim(end($categories)['code']) : '';
    if (preg_match('/^[A-Z]$/i', $lastCatCode)) {
        $nonRabCatCode = chr(ord(strtoupper($lastCatCode)) + 1);
    } elseif (is_numeric($lastCatCode)) {
        $nonRabCatCode = (string)(intval($lastCatCode) + 1);
    } else {
        $nonRabCatCode = 'L';
    }

    fputcsv($output, ['', $nonRabCatCode . '. LAIN-LAIN', '', '', '', '', '', '', '', ''], ';');

    $nrItemNum = 0;
    $nrCatTotal = 0;
    $nrCatWeeklyTotals = [];

    foreach ($nonRabTx as $tx) {
        $nrItemNum++;
        $txAmount = floatval($tx['total_amount'] ?? $tx['total_price'] ?? 0);
        $txWeek = intval($tx['target_week'] ?: ($tx['week_number'] ?: 1));

        $subcatRow = [
            $nonRabCatCode . '.' . $nrItemNum,
            $tx['item_name'] . (!empty($tx['notes']) ? ' (' . $tx['notes'] . ')' : ''),
            $tx['unit'] ?: 'ls',
            '0,00',
            '0,00',
            '0,00',
            '0,00',
            number_format($txAmount, 2, ',', '.'),
            number_format(-$txAmount, 2, ',', '.'),
            '-'
        ];

        if ($showWeeklyColumns) {
            foreach ($weeklyRanges as $week) {
                $weekNum = $week['week_number'];
                $isTargetWeek = ($weekNum === $txWeek);
                $wAmount = $isTargetWeek ? $txAmount : 0;
                $subcatRow[] = number_format($wAmount, 2, ',', '.');
                $subcatRow[] = '-';

                if (!isset($nrCatWeeklyTotals[$weekNum])) {
                    $nrCatWeeklyTotals[$weekNum] = 0;
                }
                if ($isTargetWeek) {
                    $nrCatWeeklyTotals[$weekNum] += $txAmount;
                }
            }
        }

        fputcsv($output, $subcatRow, ';');
        $nrCatTotal += $txAmount;
    }

    $catTotalRow = [
        '',
        'Jumlah Total ' . $nonRabCatCode,
        '',
        '0,00',
        '0,00',
        '0,00',
        '0,00',
        number_format($nrCatTotal, 2, ',', '.'),
        number_format(-$nrCatTotal, 2, ',', '.'),
        '-'
    ];

    if ($showWeeklyColumns) {
        foreach ($weeklyRanges as $week) {
            $weekNum = $week['week_number'];
            $wTotal = $nrCatWeeklyTotals[$weekNum] ?? 0;
            $catTotalRow[] = number_format($wTotal, 2, ',', '.');
            $catTotalRow[] = '-';

            if (!isset($weeklyGrandTotals[$weekNum])) {
                $weeklyGrandTotals[$weekNum] = 0;
            }
            $weeklyGrandTotals[$weekNum] += $wTotal;
        }
    }

    fputcsv($output, $catTotalRow, ';');
    fputcsv($output, [''], ';');

    $grandActualTotal += $nrCatTotal;
    $grandSelisih -= $nrCatTotal;
}

// Grand Totals Row
$grandProgress = $grandTargetTotal > 0 ? ($grandActualTotal / $grandTargetTotal) * 100 : 0;
$grandTotalRow = [
    '',
    'JUMLAH TOTAL (' . $targetLabel . ')',
    '',
    number_format($grandTargetTotal, 2, ',', '.'),
    number_format($grandActualUpah, 2, ',', '.'),
    number_format($grandActualMaterial, 2, ',', '.'),
    number_format($grandActualAlat, 2, ',', '.'),
    number_format($grandActualTotal, 2, ',', '.'),
    number_format($grandSelisih, 2, ',', '.'),
    number_format($grandProgress, 1, ',', '.') . '%'
];

if ($showWeeklyColumns) {
    foreach ($weeklyRanges as $week) {
        $weekNum = $week['week_number'];
        $weekGrand = $weeklyGrandTotals[$weekNum] ?? 0;
        $grandWeekBobot = $grandTargetTotal > 0 ? ($weekGrand / $grandTargetTotal) * 100 : 0;
        $grandTotalRow[] = number_format($weekGrand, 2, ',', '.');
        $grandTotalRow[] = $grandWeekBobot > 0 ? number_format($grandWeekBobot, 2, ',', '.') . '%' : '-';
    }
}

fputcsv($output, $grandTotalRow, ';');

// PPN & Rounding (aligned with computeProjectFinancialSummary)
$ppnPct = floatval($project['ppn_percentage'] ?? 11);
$ppnTarget = round($grandTargetTotal * ($ppnPct / 100), 2);
$ppnActual = round($grandActualTotal * ($ppnPct / 100), 2);
$totalTargetWithPpn = round($grandTargetTotal + $ppnTarget, 2);
$totalActualWithPpn = round($grandActualTotal + $ppnActual, 2);
$totalTargetRounded = ceil($totalTargetWithPpn / 10) * 10;
$totalActualRounded = ceil($totalActualWithPpn / 10) * 10;

fputcsv($output, ['', 'PPN ' . number_format($ppnPct, 0) . '%', '', number_format($ppnTarget, 2, ',', '.'), '', '', '', number_format($ppnActual, 2, ',', '.'), number_format($ppnTarget - $ppnActual, 2, ',', '.'), ''], ';');
fputcsv($output, ['', 'JUMLAH TOTAL DIBULATKAN', '', number_format($totalTargetRounded, 2, ',', '.'), '', '', '', number_format($totalActualRounded, 2, ',', '.'), number_format($totalTargetRounded - $totalActualRounded, 2, ',', '.'), ''], ';');

fclose($output);
exit;
