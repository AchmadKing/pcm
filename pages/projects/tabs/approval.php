<?php
/**
 * Tab Approval - Project Detail
 * PCC - Project Cost Control System
 * 
 * Separates Pending requests from Completed requests strictly for $projectId.
 * Left Panel: Pending requests awaiting approval.
 * Right Panel Normal: Completed requests history (Approved / Rejected).
 * Right Panel Selected: Full approval detail & action form with Strip/Minimize button.
 */

if (!isset($project) || !isset($projectId)) {
    die('Invalid access');
}

$isAdmin = hasPermission('projects.edit');
$canApproveGlobal = hasPermission('requests.approve');

// 1. Fetch Pending Requests for this project
$detailScopeSql = sqlAllocationScopeExpr('r', 'reqi_d');
$pendingRequestsList = dbGetAll("
    SELECT r.*, u.full_name as created_by_name,
           upm.full_name as pm_approved_by_name, upm.role as pm_approved_by_role,
           ua.full_name as approved_by_name, ua.role as approved_by_role,
           (SELECT COALESCE(SUM(" . sqlRequestItemTotalExpr('reqi') . "), 0) FROM request_items reqi WHERE reqi.request_id = r.id) as total_amount,
           EXISTS(SELECT 1 FROM request_items reqi_d WHERE reqi_d.request_id = r.id AND ({$detailScopeSql}) = 'detail_rap') as has_detail_rap
    FROM requests r
    LEFT JOIN users u ON r.created_by = u.id
    LEFT JOIN users upm ON r.pm_approved_by = upm.id
    LEFT JOIN users ua ON r.approved_by = ua.id
    WHERE r.project_id = ? AND r.status IN ('pending', 'pm_approved')
    ORDER BY r.created_at ASC
", [$projectId]);

// 2. Fetch Completed Requests for this project (Approved / Rejected)
$completedRequestsList = dbGetAll("
    SELECT r.*, u.full_name as created_by_name,
           upm.full_name as pm_approved_by_name, upm.role as pm_approved_by_role,
           ua.full_name as approved_by_name, ua.role as approved_by_role,
           (SELECT COALESCE(SUM(" . sqlRequestItemTotalExpr('reqi') . "), 0) FROM request_items reqi WHERE reqi.request_id = r.id) as total_amount
    FROM requests r
    LEFT JOIN users u ON r.created_by = u.id
    LEFT JOIN users upm ON r.pm_approved_by = upm.id
    LEFT JOIN users ua ON r.approved_by = ua.id
    WHERE r.project_id = ? AND r.status IN ('approved', 'rejected')
    ORDER BY r.created_at DESC
", [$projectId]);

// 3. Sisa Dana Lapangan Unconsumed (per component + total)
$sisaData = dbGetRow("
    SELECT 
        COALESCE(SUM(GREATEST(ra.remaining_upah - ra.consumed_upah, 0)), 0) as avail_upah,
        COALESCE(SUM(GREATEST(ra.remaining_material - ra.consumed_material, 0)), 0) as avail_material,
        COALESCE(SUM(GREATEST(ra.remaining_alat - ra.consumed_alat, 0)), 0) as avail_alat,
        COALESCE(SUM(
            GREATEST(ra.remaining_upah - ra.consumed_upah, 0) +
            GREATEST(ra.remaining_material - ra.consumed_material, 0) +
            GREATEST(ra.remaining_alat - ra.consumed_alat, 0)
        ), 0) as total_sisa
    FROM request_actuals ra
    JOIN requests r ON ra.request_id = r.id
    WHERE r.project_id = ? AND r.status = 'approved' AND r.is_actualized = 1
", [$projectId]);
$availableSisaLapangan = floatval($sisaData['total_sisa'] ?? 0);

// 4. Check if a pending request is selected
$selectedReqId = intval($_GET['req_id'] ?? 0);
$selectedRequest = null;
$selectedItems = [];
$selectedAttachments = [];
$selectedPekerjaan = [];
$harianSubcatStats = [];
$quickRatios = [];
$fifoProjection = null;
$projectFinSummary = null;
$nonRabCategories = getNonRabCategories();

if ($selectedReqId > 0) {
    $selectedRequest = dbGetRow("
        SELECT req.*, p.name as project_name, p.id as project_id, u.full_name as created_by_name,
               upm.full_name as pm_approved_by_name, upm.role as pm_approved_by_role,
               ua.full_name as approved_by_name, ua.role as approved_by_role,
               (SELECT COALESCE(SUM(" . sqlRequestItemTotalExpr('reqi') . "), 0) FROM request_items reqi WHERE reqi.request_id = req.id) as total_amount
        FROM requests req
        LEFT JOIN projects p ON req.project_id = p.id
        LEFT JOIN users u ON req.created_by = u.id
        LEFT JOIN users upm ON req.pm_approved_by = upm.id
        LEFT JOIN users ua ON req.approved_by = ua.id
        WHERE req.id = ? AND req.project_id = ? AND req.status IN ('pending', 'pm_approved')
    ", [$selectedReqId, $projectId]);

    if ($selectedRequest) {
        $isNonRabRequest = ($selectedRequest['request_type'] ?? 'rab') === 'non_rab';
        $selectedAttachments = dbGetAll("SELECT * FROM request_attachments WHERE request_id = ? ORDER BY uploaded_at ASC, id ASC", [$selectedReqId]);
        $fifoProjection = computeRequestFifoProjection(intval($projectId), $selectedReqId);
        $projectFinSummary = computeProjectFinancialSummary(intval($projectId));

        if ($isNonRabRequest) {
            $selectedItems = dbGetAll("
                SELECT reqi.*
                FROM request_items reqi
                WHERE reqi.request_id = ?
                ORDER BY reqi.id ASC
            ", [$selectedReqId]);
        } else {
            // Direct Cost (Detail & Global) + Mixed with RAP benchmark queries
            $selectedItems = dbGetAll("
                SELECT reqi.*, rs.code, rs.name as subcategory_name,
                    (SELECT d2.coefficient FROM project_ahsp_details_rap d2 
                     JOIN project_items_rap pir2 ON d2.item_id = pir2.id 
                     JOIN project_ahsp_rap par2 ON d2.ahsp_id = par2.id
                     JOIN project_ahsp pa2 ON par2.ahsp_code = pa2.ahsp_code AND par2.project_id = pa2.project_id
                     JOIN rab_subcategories rs2 ON rs2.ahsp_id = pa2.id
                     WHERE pir2.item_code = reqi.item_code 
                       AND pir2.project_id = ?
                       AND rs2.id = reqi.subcategory_id
                     LIMIT 1) as rap_coefficient,
                    (SELECT COALESCE(d2.unit_price, pir2.price) FROM project_ahsp_details_rap d2 
                     JOIN project_items_rap pir2 ON d2.item_id = pir2.id 
                     JOIN project_ahsp_rap par2 ON d2.ahsp_id = par2.id
                     JOIN project_ahsp pa2 ON par2.ahsp_code = pa2.ahsp_code AND par2.project_id = pa2.project_id
                     JOIN rab_subcategories rs2 ON rs2.ahsp_id = pa2.id
                     WHERE pir2.item_code = reqi.item_code 
                       AND pir2.project_id = ?
                       AND rs2.id = reqi.subcategory_id
                     LIMIT 1) as rap_unit_price,
                    rap.volume as rap_volume,
                    (SELECT COALESCE(d2.coefficient, 0) * COALESCE(rap.volume, 0) 
                     FROM project_ahsp_details_rap d2 
                     JOIN project_items_rap pir2 ON d2.item_id = pir2.id 
                     JOIN project_ahsp_rap par2 ON d2.ahsp_id = par2.id
                     JOIN project_ahsp pa2 ON par2.ahsp_code = pa2.ahsp_code AND par2.project_id = pa2.project_id
                     JOIN rab_subcategories rs2 ON rs2.ahsp_id = pa2.id
                     WHERE pir2.item_code = reqi.item_code 
                       AND pir2.project_id = ?
                       AND rs2.id = reqi.subcategory_id
                     LIMIT 1) as rap_qty,
                    (SELECT COALESCE(SUM(" . sqlRequestItemQtyExpr('reqi2') . "), 0) 
                     FROM request_items reqi2 
                     JOIN requests r ON reqi2.request_id = r.id 
                     WHERE reqi2.item_code = reqi.item_code 
                       AND reqi2.subcategory_id = reqi.subcategory_id
                       AND r.status = 'approved' 
                       AND r.id != req.id) as approved_qty
                FROM request_items reqi
                LEFT JOIN rab_subcategories rs ON reqi.subcategory_id = rs.id
                LEFT JOIN rap_items rap ON rap.subcategory_id = rs.id
                JOIN requests req ON reqi.request_id = req.id
                WHERE reqi.request_id = ?
                ORDER BY CASE WHEN reqi.subcategory_id IS NULL THEN 1 ELSE 0 END, rs.code, reqi.id ASC
            ", [$projectId, $projectId, $projectId, $selectedReqId]);

            $quickRatios = getProjectQuickConsumptionRatios(intval($projectId), ['pending', 'pm_approved', 'approved'], $selectedReqId);

            // Distinct subcategories
            $reqItemsForPekerjaan = dbGetAll("SELECT subcat_details, subcategory_id FROM request_items WHERE request_id = ?", [$selectedReqId]);
            $allSubcatIds = [];
            foreach ($reqItemsForPekerjaan as $ri) {
                $sd = json_decode($ri['subcat_details'] ?? '', true);
                if (!empty($sd) && is_array($sd)) {
                    foreach ($sd as $detail) {
                        if (!empty($detail['subcategory_id'])) {
                            $allSubcatIds[intval($detail['subcategory_id'])] = true;
                        }
                    }
                } elseif (!empty($ri['subcategory_id'])) {
                    $allSubcatIds[intval($ri['subcategory_id'])] = true;
                }
            }
            if (!empty($allSubcatIds)) {
                $ids = array_keys($allSubcatIds);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $selectedPekerjaan = dbGetAll("
                    SELECT DISTINCT rs.id, rs.code, rs.name, rc.code as category_code, rc.name as category_name
                    FROM rab_subcategories rs
                    JOIN rab_categories rc ON rs.category_id = rc.id
                    WHERE rs.id IN ($placeholders)
                    ORDER BY rc.sort_order, rc.code, rs.sort_order, rs.code
                ", $ids);
            }

            // Harian benchmark (synced with Quick consumption ratios)
            if (($selectedRequest['work_type'] ?? 'borongan') === 'harian') {
                foreach ($selectedItems as $si) {
                    $subId = intval($si['subcategory_id'] ?? 0);
                    $iType = trim($si['item_type'] ?? 'upah');
                    if (!$subId) continue;
                    $key = $subId . '_' . $iType;
                    if (isset($harianSubcatStats[$key])) continue;

                    $scRow = dbGetRow("
                        SELECT rs.id, rs.code, rs.name, rs.unit, COALESCE(ri.volume, rs.volume, 0) as subcat_volume
                        FROM rab_subcategories rs
                        LEFT JOIN rap_items ri ON ri.subcategory_id = rs.id
                        WHERE rs.id = ?
                    ", [$subId]);

                    $rapCostRow = dbGetRow("
                        SELECT SUM(d.coefficient * COALESCE(d.unit_price, pir.price)) as rap_unit_cost
                        FROM rab_subcategories rs
                        JOIN project_ahsp pa ON rs.ahsp_id = pa.id
                        JOIN project_ahsp_rap par ON par.ahsp_code = pa.ahsp_code AND par.project_id = pa.project_id
                        JOIN project_ahsp_details_rap d ON d.ahsp_id = par.id
                        JOIN project_items_rap pir ON d.item_id = pir.id
                        WHERE rs.id = ? AND pir.category = ?
                    ", [$subId, $iType]);

                    $rapUnitCost = floatval($rapCostRow['rap_unit_cost'] ?? 0);
                    $subcatVol = floatval($scRow['subcat_volume'] ?? 0);
                    $rapTotalCost = $rapUnitCost * $subcatVol;

                    $subcatTotalLapangan = 0;
                    $thisReqWorkVol = 0;
                    foreach ($selectedItems as $si2) {
                        if (intval($si2['subcategory_id'] ?? 0) === $subId && ($si2['item_type'] ?? 'upah') === $iType) {
                            $subcatTotalLapangan += getRequestItemTotal($si2);
                            if (!empty($si2['work_volume'])) {
                                $thisReqWorkVol = max($thisReqWorkVol, floatval($si2['work_volume']));
                            }
                        }
                    }

                    $boronganUsedItems = dbGetAll("
                        SELECT d.coefficient as ahsp_coef,
                               COALESCE((
                                   SELECT SUM(" . sqlRequestItemQtyExpr('reqi2') . ") 
                                   FROM request_items reqi2 
                                   JOIN requests r ON reqi2.request_id = r.id 
                                   WHERE reqi2.item_code = pir.item_code 
                                     AND reqi2.subcategory_id = ? 
                                     AND (reqi2.work_type = 'borongan' OR reqi2.work_type IS NULL)
                                     AND r.status IN ('pending', 'pm_approved', 'approved')
                                     AND r.id != ?
                               ), 0) as used_coef
                        FROM rab_subcategories rs
                        JOIN project_ahsp pa ON rs.ahsp_id = pa.id
                        JOIN project_ahsp_rap par ON par.ahsp_code = pa.ahsp_code AND par.project_id = pa.project_id
                        JOIN project_ahsp_details_rap d ON d.ahsp_id = par.id
                        JOIN project_items_rap pir ON d.item_id = pir.id
                        WHERE rs.id = ? AND pir.category = ?
                    ", [$subId, $selectedReqId, $subId, $iType]);

                    $maxBoronganVol = 0.0;
                    foreach ($boronganUsedItems as $bItem) {
                        $c = floatval($bItem['ahsp_coef']);
                        if ($c > 0) {
                            $v = floatval($bItem['used_coef']) / $c;
                            if ($v > $maxBoronganVol) $maxBoronganVol = $v;
                        }
                    }

                    $harianUsedRow = dbGetRow("
                        SELECT COALESCE(SUM(h_vol), 0) as used_vol FROM (
                            SELECT MAX(reqi.work_volume) as h_vol
                            FROM request_items reqi
                            JOIN requests r ON reqi.request_id = r.id
                            WHERE reqi.subcategory_id = ? 
                              AND reqi.work_type = 'harian'
                              AND reqi.work_volume IS NOT NULL
                              AND r.status IN ('pending', 'pm_approved', 'approved')
                              AND r.id != ?
                            GROUP BY r.id
                        ) t
                    ", [$subId, $selectedReqId]);
                    $usedHarianVol = floatval($harianUsedRow['used_vol'] ?? 0);
                    $quickRatioEff = floatval($quickRatios[$subId][$iType]['eff'] ?? 0.0);
                    $quickUsedVol = $subcatVol * $quickRatioEff;

                    $remainingVol = max(0, $subcatVol - $maxBoronganVol - $usedHarianVol - $quickUsedVol - $thisReqWorkVol);

                    $diff = $rapTotalCost - $subcatTotalLapangan;
                    $pct = $rapTotalCost > 0 ? ($diff / $rapTotalCost) * 100 : 0;

                    $harianSubcatStats[$key] = [
                        'subcat_code' => $scRow['code'] ?? '',
                        'subcat_name' => $scRow['name'] ?? '',
                        'subcat_unit' => $scRow['unit'] ?: "m'",
                        'subcat_volume' => $subcatVol,
                        'rap_unit_cost' => $rapUnitCost,
                        'rap_total_cost' => $rapTotalCost,
                        'subcat_total_lapangan' => $subcatTotalLapangan,
                        'diff' => $diff,
                        'pct' => $pct,
                        'remaining_vol' => $remainingVol
                    ];
                }
            }
        }
    }
}

// Generate weekly ranges for target week selector
$weeklyRanges = [];
if (!empty($project['start_date']) && !empty($project['duration_days'])) {
    $weeklyRanges = generateWeeklyRanges($project['start_date'], $project['duration_days']);
}
?>

<div class="row">
    <!-- Left Column: Pending Requests List -->
    <div class="col-lg-4 col-md-5 mb-3">
        <div class="card h-100 mb-0 shadow-sm">
            <div class="card-header py-2 d-flex justify-content-between align-items-center bg-light">
                <h6 class="mb-0 text-dark">
                    <i class="mdi mdi-clock-alert-outline text-warning me-1"></i> Pengajuan Pending
                </h6>
                <span class="badge bg-warning"><?= count($pendingRequestsList) ?></span>
            </div>
            <div class="card-body p-0" style="max-height: 700px; overflow-y: auto;">
                <?php if (empty($pendingRequestsList)): ?>
                <div class="text-center py-5 text-muted px-3">
                    <i class="mdi mdi-check-circle-outline text-success" style="font-size: 3rem;"></i>
                    <p class="mt-2 mb-0 fw-medium">Tidak ada pengajuan pending</p>
                    <small class="text-muted">Semua pengajuan dana untuk proyek ini sudah selesai direview.</small>
                </div>
                <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($pendingRequestsList as $pReq): 
                        $isSelected = ($selectedReqId == $pReq['id']);
                        $isNonRab = ($pReq['request_type'] ?? 'rab') === 'non_rab';
                        $isMixed = ($pReq['request_type'] ?? 'rab') === 'mixed';
                        $workType = $pReq['work_type'] ?? 'borongan';
                    ?>
                    <a href="?id=<?= $projectId ?>&tab=approval&req_id=<?= $pReq['id'] ?>" 
                       class="list-group-item list-group-item-action py-3 <?= $isSelected ? 'bg-primary-subtle border-start border-primary border-4' : '' ?>">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <strong class="text-primary"><?= sanitize($pReq['request_number'] ?: 'REQ-' . $pReq['id']) ?></strong>
                            <span class="badge <?= $pReq['status'] === 'pm_approved' ? 'bg-info' : 'bg-warning' ?>">
                                <?= $pReq['status'] === 'pm_approved' ? 'PM Approved' : 'Pending' ?>
                            </span>
                        </div>
                        <div class="d-flex flex-wrap gap-1 mb-2">
                            <?php if ($isMixed): ?>
                            <span class="badge bg-primary-subtle text-primary font-size-10">RAB + Non-RAB</span>
                            <?php elseif ($isNonRab): ?>
                            <span class="badge text-white font-size-10" style="background-color: #6f42c1;">Biaya Lain-Lain</span>
                            <?php else: ?>
                            <span class="badge bg-secondary-subtle text-secondary font-size-10">RAB</span>
                            <?php endif; ?>

                            <?php if (!empty($pReq['has_detail_rap'])): ?>
                                <?php if ($workType === 'harian'): ?>
                                <span class="badge bg-warning-subtle text-warning font-size-10">Harian</span>
                                <?php else: ?>
                                <span class="badge bg-info-subtle text-info font-size-10">Borongan</span>
                                <?php endif; ?>
                            <?php endif; ?>
                            
                            <span class="badge bg-light text-dark font-size-10">Mgg <?= $pReq['target_week'] ?? $pReq['week_number'] ?? '-' ?></span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center">
                            <small class="text-muted text-truncate" style="max-width: 140px;">
                                <i class="mdi mdi-account-outline"></i> <?= sanitize($pReq['created_by_name']) ?>
                            </small>
                            <span class="fw-bold text-dark font-size-13"><?= formatRupiah($pReq['total_amount']) ?></span>
                        </div>
                        <small class="text-muted d-block mt-1 font-size-11">
                            <i class="mdi mdi-calendar-outline"></i> <?= formatDateTime($pReq['created_at']) ?>
                        </small>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Right Column: Dual State (Normal: Completed List | Selected: Detail Pending) -->
    <div class="col-lg-8 col-md-7 mb-3">
        <?php if ($selectedRequest): 
            $isNonRab = ($selectedRequest['request_type'] ?? 'rab') === 'non_rab';
            $isMixed = ($selectedRequest['request_type'] ?? 'rab') === 'mixed';
            $reqTypeStr = (string)($selectedRequest['request_type'] ?? 'rab');
            $canApproveThis = canApproveRequest($selectedRequest);
            $detailDirectItems = [];
            $globalDirectItems = [];
            $nonRabItems = [];
            foreach ($selectedItems as $it) {
                $scope = classifyRequestItem($it, $reqTypeStr);
                if ($scope === 'detail_rap') {
                    $detailDirectItems[] = $it;
                } elseif ($scope === 'global_rap') {
                    $globalDirectItems[] = $it;
                } else {
                    $nonRabItems[] = $it;
                }
            }
            $hasDetailDirect = !empty($detailDirectItems);
            $hasGlobalDirect = !empty($globalDirectItems);
            $hasAnyDirect = $hasDetailDirect || $hasGlobalDirect;
            $directItems = $detailDirectItems;
        ?>
        <!-- STATE B: DETAIL PENGAJUAN PENDING TERPILIH -->
        <div class="card shadow-sm mb-0">
            <div class="card-header py-2 d-flex justify-content-between align-items-center <?= $selectedRequest['status'] === 'pm_approved' ? 'bg-info text-white' : 'bg-warning text-dark' ?>">
                <div class="d-flex align-items-center gap-2">
                    <h6 class="mb-0 fw-bold <?= $selectedRequest['status'] === 'pm_approved' ? 'text-white' : 'text-dark' ?>">
                        <i class="mdi mdi-file-document-edit-outline me-1"></i> Detail: <?= sanitize($selectedRequest['request_number']) ?>
                    </h6>
                    <span class="badge <?= $selectedRequest['status'] === 'pm_approved' ? 'bg-light text-info' : 'bg-dark text-white' ?>">
                        <?= $selectedRequest['status'] === 'pm_approved' ? 'PM Approved (Menunggu Admin)' : 'Pending Review' ?>
                    </span>
                </div>
                <!-- TOMBOL STRIP / MINIMIZE UNTUK KEMBALI KE RIWAYAT NORMAL -->
                <a href="?id=<?= $projectId ?>&tab=approval" class="btn btn-sm btn-light py-1 px-2 fw-medium shadow-sm" title="Tutup Detail dan Kembali ke Riwayat Selesai">
                    Tutup
                </a>
            </div>
            <div class="card-body">
                <!-- Meta Information -->
                <div class="row g-2 mb-3 bg-light p-2 rounded border">
                    <div class="col-md-3 col-6">
                        <small class="text-muted d-block font-size-11">Diajukan Oleh</small>
                        <strong><?= sanitize($selectedRequest['created_by_name']) ?></strong>
                    </div>
                    <div class="col-md-3 col-6">
                        <small class="text-muted d-block font-size-11">Tanggal Pengajuan</small>
                        <span><?= formatDateTime($selectedRequest['created_at'], true) ?></span>
                    </div>
                    <div class="col-md-3 col-6">
                        <small class="text-muted d-block font-size-11">Minggu Target</small>
                        <span class="badge bg-secondary">Minggu Ke-<?= $selectedRequest['target_week'] ?? $selectedRequest['week_number'] ?? '-' ?></span>
                    </div>
                    <div class="col-md-3 col-6">
                        <small class="text-muted d-block font-size-11">Tipe Pengajuan</small>
                        <?php if ($isMixed): ?>
                        <span class="badge bg-primary">RAB + Non-RAB</span>
                        <?php elseif ($isNonRab): ?>
                        <span class="badge text-white" style="background-color: #6f42c1;">Biaya Lain-Lain</span>
                        <?php elseif ($hasDetailDirect): ?>
                        <span class="badge bg-secondary"><?= strtoupper($selectedRequest['work_type'] ?? 'borongan') ?></span>
                        <?php else: ?>
                        <span class="badge bg-primary">Direct Cost (RAP)</span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($selectedRequest['description'])): ?>
                    <div class="col-12 mt-2 pt-2 border-top">
                        <small class="text-muted d-block font-size-11">Keterangan Pengajuan</small>
                        <p class="mb-0 font-size-13"><?= nl2br(sanitize($selectedRequest['description'])) ?></p>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- PM Verification Note (if any) -->
                <?php if (!empty($selectedRequest['pm_approved_by_name'])): ?>
                <div class="alert alert-info py-2 mb-3">
                    <div class="d-flex align-items-center mb-1">
                        <i class="mdi mdi-account-check fs-5 me-2 text-info"></i>
                        <strong>Diverifikasi oleh PM: <?= sanitize($selectedRequest['pm_approved_by_name']) ?></strong>
                        <span class="ms-auto text-muted small"><?= !empty($selectedRequest['pm_approved_at']) ? formatDateTime($selectedRequest['pm_approved_at'], true) : '' ?></span>
                    </div>
                    <?php if (!empty($selectedRequest['pm_notes'])): ?>
                    <div class="small mt-1 ps-4"><strong>Catatan PM:</strong> <?= nl2br(sanitize($selectedRequest['pm_notes'])) ?></div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- Sisa Dana Lapangan Alert (if any) -->
                <?php if ($availableSisaLapangan > 0 && $isAdmin): ?>
                <div class="alert alert-success py-2 mb-3">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <i class="mdi mdi-cash-refund text-success fs-5 me-1"></i>
                            <span class="fw-semibold">Tersedia Sisa Anggaran di Lapangan:</span>
                            <span class="badge bg-success font-size-12 ms-1"><?= formatRupiah($availableSisaLapangan) ?></span>
                        </div>
                        <small class="text-muted">
                            <?php if ($hasAnyDirect): ?>
                            Dipotong otomatis per komponen sama (Upah/Material/Alat, FIFO)
                            <?php else: ?>
                            Tidak memotong pengajuan ini (Biaya Lain-Lain / Non-RAB)
                            <?php endif; ?>
                        </small>
                    </div>
                </div>
                <?php endif; ?>

                <?php 
                $totalDetailDirect = 0;
                $totalGlobalDirect = 0;
                $totalDirect = 0;
                $totalRap = 0;
                $totalNonRab = 0;
                ?>

                <!-- 1A. DETAIL RAP ITEM ANALYSIS -->
                <?php if ($hasDetailDirect): ?>
                    <?php if (!empty($selectedPekerjaan)): ?>
                    <div class="alert alert-info mb-3">
                        <h6 class="alert-heading mb-2"><i class="mdi mdi-briefcase-outline"></i> Pekerjaan yang Diajukan (RAP)</h6>
                        <ol class="mb-0 ps-3">
                            <?php foreach ($selectedPekerjaan as $pek): ?>
                            <li class="mb-1"><strong><?= sanitize($pek['code']) ?></strong> - <?= sanitize($pek['name']) ?> <small class="text-muted">(<?= sanitize($pek['category_code']) ?>. <?= sanitize($pek['category_name']) ?>)</small></li>
                            <?php endforeach; ?>
                        </ol>
                    </div>
                    <?php endif; ?>

                    <h6 class="mb-3 text-primary"><i class="mdi mdi-calculator"></i> Analisis Item Biaya Langsung (RAP) <?= (($selectedRequest['work_type'] ?? 'borongan') === 'harian') ? '<span class="badge bg-warning text-dark ms-2">Metode Harian</span>' : '<span class="badge bg-info ms-2">Metode Borongan</span>' ?></h6>

                    <?php if (($selectedRequest['work_type'] ?? 'borongan') === 'harian'): ?>
                    <!-- HARIAN TABLE (10 COLUMNS) -->
                    <div class="table-responsive mb-4">
                        <table class="table table-bordered table-sm align-middle font-size-12">
                            <thead class="table-light">
                                <tr>
                                    <th>Kode</th>
                                    <th>Uraian</th>
                                    <th>Jenis Item</th>
                                    <th class="text-end">Vol.</th>
                                    <th class="text-center">Satuan</th>
                                    <th class="text-end">Harga Satuan</th>
                                    <th class="text-end">Total Lapangan</th>
                                    <th class="text-end">Harga RAP</th>
                                    <th class="text-center">Status Harga</th>
                                    <th class="text-center">Status Qty</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $harianRapSubcatsAdded = [];
                                $totalHarianRap = 0;
                                foreach ($detailDirectItems as $item): 
                                    $subId = intval($item['subcategory_id'] ?? 0);
                                    $iType = trim($item['item_type'] ?? 'upah');
                                    $statKey = $subId . '_' . $iType;
                                    $stat = $harianSubcatStats[$statKey] ?? null;
                                    
                                    $itemTotalLap = getRequestItemTotal($item);
                                    $totalDetailDirect += $itemTotalLap;
                                    
                                    $rapSubcatTotal = $stat ? $stat['rap_total_cost'] : 0;
                                    if (!isset($harianRapSubcatsAdded[$statKey])) {
                                        $totalHarianRap += $rapSubcatTotal;
                                        $harianRapSubcatsAdded[$statKey] = true;
                                    }
                                    
                                    $workVol = floatval($item['work_volume'] ?? 0);
                                    $workUnit = $item['work_unit'] ?: "m'";
                                    $satuan = $item['unit'] ?: ($item['work_billing_unit'] ?: 'OH');
                                ?>
                                <tr>
                                    <td>
                                        <code><?= sanitize($item['item_code'] ?? '-') ?></code>
                                        <?php if (!empty($item['code'])): ?>
                                        <br><span class="badge bg-soft-primary text-primary border border-primary-subtle" style="font-size:0.7rem;"><i class="mdi mdi-briefcase-outline"></i> <?= sanitize($item['code']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?= sanitize($item['item_name']) ?></strong>
                                        <?php if (!empty($item['subcategory_name'])): ?>
                                        <div class="text-muted small mt-1" style="font-size: 0.75rem;"><i class="mdi mdi-arrow-right-bottom text-primary"></i> <?= sanitize($item['code'] ? $item['code'] . ' - ' : '') ?><?= sanitize($item['subcategory_name']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($item['notes'])): ?>
                                        <small class="text-muted d-block mt-1"><?= sanitize($item['notes']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge bg-light text-dark border text-capitalize"><?= sanitize($item['item_type'] ?: 'upah') ?></span>
                                    </td>
                                    <td class="text-end">
                                        <?= formatVolume($workVol) ?> <?= sanitize($workUnit) ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-info-subtle text-info border"><?= sanitize($satuan) ?></span>
                                    </td>
                                    <td class="text-end">
                                        <?= formatRupiah($item['unit_price'], false) ?>
                                    </td>
                                    <td class="text-end fw-bold">
                                        <?= formatRupiah($itemTotalLap, false) ?>
                                    </td>
                                    <td class="text-end">
                                        <?= $rapSubcatTotal > 0 ? formatRupiah($rapSubcatTotal, false) : '-' ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($stat && $rapSubcatTotal > 0): ?>
                                            <?php if ($stat['diff'] < -0.01): ?>
                                                <span class="badge bg-danger">lebih mahal <?= number_format($stat['pct'], 2, ',', '.') ?>%</span>
                                            <?php elseif ($stat['diff'] > 0.01): ?>
                                                <span class="badge bg-success">hemat +<?= number_format($stat['pct'], 2, ',', '.') ?>%</span>
                                            <?php else: ?>
                                                <span class="badge bg-success">aman 0,00%</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($stat): ?>
                                            <?php if ($stat['remaining_vol'] <= 0): ?>
                                                <span class="badge bg-danger">0 <?= sanitize($stat['subcat_unit'] ?: 'unt') ?></span>
                                            <?php else: ?>
                                                <span class="badge bg-success"><?= formatVolume($stat['remaining_vol']) ?> <?= sanitize($stat['subcat_unit'] ?: 'unt') ?></span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr class="table-light">
                                    <td colspan="6" class="text-end"><strong>Total Pengajuan</strong></td>
                                    <td class="text-end"><strong><?= formatRupiah($totalDetailDirect) ?></strong></td>
                                    <td class="text-end"><strong><?= formatRupiah($totalHarianRap) ?></strong></td>
                                    <td colspan="2" class="text-center">
                                        <?php 
                                        $totalDiff = $totalHarianRap - $totalDetailDirect;
                                        $totalPct = $totalHarianRap > 0 ? ($totalDiff / $totalHarianRap) * 100 : 0;
                                        if ($totalHarianRap > 0):
                                            if ($totalDiff < -0.01): ?>
                                                <span class="text-danger fw-bold">Selisih: <?= formatRupiah($totalDiff) ?> (<?= number_format($totalPct, 2, ',', '.') ?>%)</span>
                                            <?php elseif ($totalDiff > 0.01): ?>
                                                <span class="text-success fw-bold">Selisih: +<?= formatRupiah($totalDiff) ?> (+<?= number_format($totalPct, 2, ',', '.') ?>%)</span>
                                            <?php else: ?>
                                                <span class="text-muted fw-bold">Selisih: 0 (0,00%)</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <?php else: ?>
                    <!-- BORONGAN TABLE (8 COLUMNS WITH QUICK QTY SYNC) -->
                    <div class="table-responsive mb-4">
                        <table class="table table-bordered table-sm align-middle font-size-12">
                            <thead class="table-light">
                                <tr>
                                    <th>Kode</th>
                                    <th>Uraian</th>
                                    <th class="text-end">Volume</th>
                                    <th class="text-end">Harga Satuan</th>
                                    <th class="text-end">Total Lapangan</th>
                                    <th class="text-end">Harga RAP</th>
                                    <th class="text-end">Selisih Harga</th>
                                    <th>Status Qty</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                foreach ($detailDirectItems as $item): 
                                    $itemQty = getRequestItemEffectiveQty($item);
                                    $hargaLapangan = getRequestItemTotal($item);
                                    $totalDetailDirect += $hargaLapangan;
                                    
                                    $hargaRap = ($item['rap_unit_price'] ?? 0) * $itemQty;
                                    $totalRap += $hargaRap;
                                    
                                    $subId = intval($item['subcategory_id'] ?? 0);
                                    $comp = strtolower(trim((string)($item['item_type'] ?? 'material')));
                                    if (!in_array($comp, ['upah', 'material', 'alat'], true)) $comp = 'material';
                                    $quickRatioEff = floatval($quickRatios[$subId][$comp]['eff'] ?? 0.0);
                                    $qtyRap = floatval($item['rap_qty'] ?? 0);
                                    $quickUsedQty = $qtyRap * $quickRatioEff;
                                    $remainingQty = max(0.0, $qtyRap - floatval($item['approved_qty'] ?? 0) - $quickUsedQty);
                                    $isOverQty = $itemQty > $remainingQty && $qtyRap > 0;
                                    $afterApproval = max(0.0, $remainingQty - $itemQty);
                                ?>
                                <tr class="<?= $isOverQty ? 'table-danger' : '' ?>">
                                    <td>
                                        <code><?= sanitize($item['item_code'] ?? '-') ?></code>
                                        <?php if (!empty($item['code'])): ?>
                                        <br><span class="badge bg-soft-primary text-primary border border-primary-subtle" style="font-size:0.7rem;"><i class="mdi mdi-briefcase-outline"></i> <?= sanitize($item['code']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= sanitize($item['item_name']) ?>
                                        <?php if (!empty($item['subcategory_name'])): ?>
                                        <div class="text-muted small mt-1" style="font-size: 0.75rem;"><i class="mdi mdi-arrow-right-bottom text-primary"></i> <?= sanitize($item['code'] ? $item['code'] . ' - ' : '') ?><?= sanitize($item['subcategory_name']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($item['notes'])): ?>
                                        <small class="text-muted d-block mt-1"><?= sanitize($item['notes']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end"><?= formatVolume($itemQty) ?></td>
                                    <td class="text-end"><?= formatRupiah($item['unit_price'], false) ?></td>
                                    <td class="text-end"><?= formatRupiah($hargaLapangan, false) ?></td>
                                    <td class="text-end">
                                        <?= formatRupiah($hargaRap, false) ?>
                                        <?php if (!empty($item['rap_unit_price']) && $item['rap_unit_price'] > 0): ?>
                                        <br><small class="text-muted">@<?= formatRupiah($item['rap_unit_price'], false) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <?php 
                                        $rapUnitPrice = floatval($item['rap_unit_price'] ?? 0);
                                        if ($rapUnitPrice > 0): 
                                            $selisihItem = $hargaLapangan - $hargaRap;
                                            if ($hargaLapangan > $hargaRap): ?>
                                                <div class="text-danger fw-bold">+<?= formatRupiah($selisihItem, false) ?></div>
                                            <?php elseif ($hargaLapangan < $hargaRap): ?>
                                                <div class="text-success fw-bold">-<?= formatRupiah(abs($selisihItem), false) ?></div>
                                            <?php else: ?>
                                                <div class="text-muted fw-semibold">0,00</div>
                                            <?php endif; ?>
                                            <?= getPriceComparisonLabel($hargaLapangan, $hargaRap, true) ?>
                                        <?php else: ?>
                                            <span class="badge bg-secondary" style="font-size: 0.68rem;">-</span>
                                            <br><small class="text-muted" style="font-size: 0.75rem;">Tidak ada RAP</small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($qtyRap > 0): ?>
                                            <?php if ($isOverQty): ?>
                                            <span class="badge bg-danger">⚠️ OVER QTY</span>
                                            <br><small class="text-danger">Proyeksi sisa: <?= formatVolume($remainingQty - $itemQty) ?></small>
                                            <?php else: ?>
                                            <span class="badge bg-success">OK</span>
                                            <br><small class="text-success">Proyeksi sisa: <?= formatVolume($afterApproval) ?></small>
                                            <?php endif; ?>
                                            <br><small class="text-muted">RAP: <?= formatVolume($qtyRap) ?> | Diajukan: <?= formatVolume($itemQty) ?></small>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">-</span>
                                            <br><small class="text-muted">Tidak ada data RAP</small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr class="table-light">
                                    <td colspan="4" class="text-end"><strong>Total Item RAP</strong></td>
                                    <td class="text-end"><strong><?= formatRupiah($totalDetailDirect) ?></strong></td>
                                    <td class="text-end"><strong><?= formatRupiah($totalRap) ?></strong></td>
                                    <td colspan="2">
                                        <?php 
                                        $diff = $totalRap - $totalDetailDirect;
                                        if ($diff > 0): ?>
                                        <span class="text-success fw-bold">+<?= formatRupiah($diff) ?> (HEMAT)</span>
                                        <?php elseif ($diff < 0): ?>
                                        <span class="text-danger fw-bold"><?= formatRupiah($diff) ?> (LEBIH)</span>
                                        <?php else: ?>
                                        <span class="text-muted fw-bold">= SAMA</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>

                <!-- 1B. GLOBAL DIRECT COST ITEMS (NO PRICE COMPARISON / NO PER-ITEM QTY STATUS) -->
                <?php if ($hasGlobalDirect): ?>
                <h6 class="mb-3 text-primary"><i class="mdi mdi-format-list-bulleted"></i> Rincian Item Biaya Langsung</h6>
                <div class="table-responsive mb-3">
                    <table class="table table-bordered table-sm align-middle font-size-12">
                        <thead class="table-light">
                            <tr>
                                <th width="40" class="text-center">No</th>
                                <th>Uraian / Nama Item</th>
                                <th width="90" class="text-center">Tipe</th>
                                <th width="85" class="text-end">Volume</th>
                                <th width="65" class="text-center">Satuan</th>
                                <th width="125" class="text-end">Harga Satuan</th>
                                <th width="140" class="text-end">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $gNo = 1;
                            $typeBadgeMap = [
                                'upah' => ['label' => 'Upah', 'cls' => 'bg-primary'],
                                'material' => ['label' => 'Material', 'cls' => 'bg-success'],
                                'alat' => ['label' => 'Alat', 'cls' => 'bg-warning text-dark'],
                            ];
                            foreach ($globalDirectItems as $item):
                                $gSub = getRequestItemTotal($item);
                                $totalGlobalDirect += $gSub;
                                $iType = strtolower(trim((string)($item['item_type'] ?? 'material')));
                                $tMeta = $typeBadgeMap[$iType] ?? ['label' => ucfirst($iType ?: 'Material'), 'cls' => 'bg-secondary'];
                            ?>
                            <tr>
                                <td class="text-center"><?= $gNo++ ?></td>
                                <td>
                                    <strong><?= sanitize($item['item_name']) ?></strong>
                                    <?php if (!empty($item['notes'])): ?>
                                    <small class="text-muted d-block mt-1"><?= sanitize($item['notes']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center"><span class="badge <?= $tMeta['cls'] ?>"><?= $tMeta['label'] ?></span></td>
                                <td class="text-end"><?= formatVolume(getRequestItemEffectiveQty($item)) ?></td>
                                <td class="text-center"><?= sanitize($item['unit'] ?: 'ls') ?></td>
                                <td class="text-end"><?= formatRupiah($item['unit_price'], false) ?></td>
                                <td class="text-end fw-bold"><?= formatRupiah($gSub, false) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr>
                                <td colspan="6" class="text-end"><strong>TOTAL BIAYA LANGSUNG</strong></td>
                                <td class="text-end fw-bold text-primary"><?= formatRupiah($totalGlobalDirect) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <?php if ($projectFinSummary):
                    $rapExclPpn = floatval($projectFinSummary['rap_excl_ppn'] ?? 0);
                    $currDirectActual = floatval($projectFinSummary['grand_direct_excl_ppn'] ?? 0);
                    $thisDirectVal = $totalDetailDirect + $totalGlobalDirect;
                    $projRemainingRap = $rapExclPpn - $currDirectActual - $thisDirectVal;
                ?>
                <div class="card border-info bg-light mb-3">
                    <div class="card-body py-2 px-3">
                        <h6 class="text-info mb-2 font-size-12"><i class="mdi mdi-finance me-1"></i> Ringkasan Pagu RAP Proyek (Excl. PPN)</h6>
                        <div class="row g-2 text-center font-size-12">
                            <div class="col-md-3 col-6">
                                <div class="text-muted">Total Pagu RAP</div>
                                <strong class="text-dark"><?= formatRupiah($rapExclPpn) ?></strong>
                            </div>
                            <div class="col-md-3 col-6">
                                <div class="text-muted">Realisasi Berjalan</div>
                                <strong class="text-primary"><?= formatRupiah($currDirectActual) ?></strong>
                            </div>
                            <div class="col-md-3 col-6">
                                <div class="text-muted">Nilai Pengajuan Ini</div>
                                <strong class="text-dark"><?= formatRupiah($thisDirectVal) ?></strong>
                            </div>
                            <div class="col-md-3 col-6">
                                <div class="text-muted">Proyeksi Sisa Pagu</div>
                                <strong class="<?= $projRemainingRap < 0 ? 'text-danger' : 'text-success' ?>">
                                    <?= formatRupiah($projRemainingRap) ?>
                                    <?php if ($projRemainingRap < 0): ?><span class="badge bg-danger ms-1">Overbudget</span><?php endif; ?>
                                </strong>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <?php $totalDirect = $totalDetailDirect + $totalGlobalDirect; ?>

                <!-- 2. NON-RAB ITEMS BREAKDOWN -->
                <?php if (!empty($nonRabItems)): ?>
                <h6 class="mb-3" style="color: #6f42c1;"><i class="mdi mdi-receipt"></i> Rincian Pengeluaran Biaya Non-RAB</h6>
                <div class="table-responsive mb-3">
                    <table class="table table-bordered table-sm align-middle font-size-12">
                        <thead class="table-light">
                            <tr>
                                <th width="40" class="text-center">No</th>
                                <th>Nama Biaya / Uraian</th>
                                <th width="90" class="text-end">Volume</th>
                                <th width="70">Satuan</th>
                                <th width="130" class="text-end">Harga Satuan</th>
                                <th width="150" class="text-end">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $no = 1;
                            foreach ($nonRabItems as $item): 
                                $subtotal = getRequestItemTotal($item);
                                $totalNonRab += $subtotal;
                            ?>
                            <tr>
                                <td class="text-center"><?= $no++ ?></td>
                                <td>
                                    <strong><?= sanitize($item['item_name']) ?></strong>
                                    <?php if (!empty($item['notes'])): ?>
                                    <br><small class="text-muted"><?= sanitize($item['notes']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end"><?= formatVolume(getRequestItemEffectiveQty($item)) ?></td>
                                <td><?= sanitize($item['unit'] ?: 'ls') ?></td>
                                <td class="text-end"><?= formatRupiah($item['unit_price'], false) ?></td>
                                <td class="text-end"><strong><?= formatRupiah($subtotal, false) ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr>
                                <td colspan="5" class="text-end"><strong>TOTAL BIAYA NON-RAB</strong></td>
                                <td class="text-end fw-bold" style="color: #6f42c1;"><?= formatRupiah($totalNonRab) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <?php endif; ?>

                <!-- REQUEST ATTACHMENTS PREVIEW -->
                <?php if (!empty($selectedAttachments)): ?>
                <div class="card border-secondary mb-3">
                    <div class="card-header bg-light py-2">
                        <h6 class="mb-0 font-size-12"><i class="mdi mdi-paperclip text-info me-1"></i> Lampiran Nota Pengajuan (<?= count($selectedAttachments) ?>)</h6>
                    </div>
                    <div class="card-body py-2">
                        <div class="row g-2">
                            <?php foreach ($selectedAttachments as $att):
                                $ext = strtolower(pathinfo($att['filename'], PATHINFO_EXTENSION));
                                $isImg = in_array($att['file_type'] ?? '', ['image/jpeg', 'image/png', 'image/jpg', 'image/webp'], true) || in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true);
                                $fileUrl = $baseUrl . '/uploads/receipts/' . rawurlencode($att['filename']);
                                $origLabel = $att['original_name'] ?: $att['filename'];
                            ?>
                            <div class="col-md-6">
                                <a href="<?= $fileUrl ?>" target="_blank" class="border rounded p-2 d-flex align-items-center bg-light text-decoration-none text-dark">
                                    <?php if ($isImg): ?>
                                    <img src="<?= $fileUrl ?>" style="width:40px;height:40px;object-fit:cover;" class="rounded border me-2" alt="<?= sanitize($origLabel) ?>">
                                    <?php else: ?>
                                    <i class="mdi mdi-file-pdf-box text-danger fs-3 me-2"></i>
                                    <?php endif; ?>
                                    <div class="text-truncate font-size-12">
                                        <div class="fw-semibold text-truncate"><?= sanitize($origLabel) ?></div>
                                        <small class="text-muted"><?= strtoupper($ext) ?></small>
                                    </div>
                                </a>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Subtotals summary bar -->
                <?php if ($hasAnyDirect && !empty($nonRabItems)): ?>
                <div class="alert alert-secondary d-flex justify-content-between align-items-center py-2 mb-3">
                    <div>
                        <span class="me-3">Subtotal Biaya Langsung: <strong><?= formatRupiah($totalDirect) ?></strong></span>
                        <span>Subtotal Non-RAB: <strong><?= formatRupiah($totalNonRab) ?></strong></span>
                    </div>
                    <div>
                        <span class="fs-6">Grand Total Pengajuan: <strong class="text-primary"><?= formatRupiah($totalDirect + $totalNonRab) ?></strong></span>
                    </div>
                </div>
                <?php endif; ?>

                <?php
                // Authoritative Strict Same-Component FIFO projection from computeRequestFifoProjection()
                $calculatedGrossTotal = $fifoProjection ? floatval($fifoProjection['gross_total']) : ($totalDirect + $totalNonRab);
                if ($calculatedGrossTotal <= 0 && !empty($selectedRequest['total_amount'])) {
                    $calculatedGrossTotal = floatval($selectedRequest['total_amount']);
                }
                $potonganSisa = ($isAdmin && $fifoProjection) ? floatval($fifoProjection['deduction_total']) : 0.0;
                $totalNettTransfer = max(0, $calculatedGrossTotal - $potonganSisa);
                $sisaSetelahnya = max(0, $availableSisaLapangan - $potonganSisa);
                ?>

                <!-- Grand Total & Strict Same-Component FIFO Calculation Box -->
                <?php if ($isAdmin && $fifoProjection && ($availableSisaLapangan > 0 || $potonganSisa > 0)): ?>
                <div class="card border border-warning shadow-sm mb-3">
                    <div class="card-header bg-dark text-white py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold"><i class="mdi mdi-calculator me-1 text-warning"></i> RINCIAN PERHITUNGAN NILAI PENGAJUAN (FIFO PER KOMPONEN)</span>
                        <span class="badge <?= $potonganSisa > 0 ? 'bg-warning text-dark' : 'bg-secondary' ?> font-size-10">
                            <i class="mdi mdi-information-outline"></i> <?= $potonganSisa > 0 ? 'Ada Pemotongan Sisa Lapangan' : 'Tidak Ada Potongan Komponen Cocok' ?>
                        </span>
                    </div>
                    <div class="card-body p-3 bg-light">
                        <div class="table-responsive mb-2">
                            <table class="table table-sm table-bordered mb-0 bg-white font-size-12">
                                <thead class="table-light">
                                    <tr>
                                        <th>Komponen</th>
                                        <th class="text-end">Sisa Pool Tersedia</th>
                                        <th class="text-end">Kebutuhan Pengajuan</th>
                                        <th class="text-end text-success">Potongan FIFO</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach (['upah' => 'Upah', 'material' => 'Material', 'alat' => 'Alat'] as $ck => $clbl): ?>
                                    <tr>
                                        <td><strong><?= $clbl ?></strong></td>
                                        <td class="text-end"><?= formatRupiah($fifoProjection['avail_pool'][$ck] ?? 0) ?></td>
                                        <td class="text-end"><?= formatRupiah($fifoProjection['direct_by_comp'][$ck] ?? 0) ?></td>
                                        <td class="text-end fw-bold text-success">- <?= formatRupiah($fifoProjection['deduction_by_comp'][$ck] ?? 0) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- 1. Total Pengajuan -->
                        <div class="d-flex justify-content-between align-items-center py-2 border-bottom">
                            <div>
                                <strong class="text-dark font-size-13">Total Nilai Pengajuan</strong>
                                <small class="text-muted d-block font-size-11">
                                    <?php if ($isMixed): ?>
                                    Direct Cost (<?= formatRupiah($totalDirect) ?>) + Biaya Lain-Lain (<?= formatRupiah($totalNonRab) ?>)
                                    <?php else: ?>
                                    Total akumulasi dari seluruh item yang diajukan pada rincian di atas
                                    <?php endif; ?>
                                </small>
                            </div>
                            <span class="fs-6 fw-bold text-dark"><?= formatRupiah($calculatedGrossTotal) ?></span>
                        </div>

                        <!-- 2. Potongan Sisa Lapangan -->
                        <div class="d-flex justify-content-between align-items-center py-2 border-bottom">
                            <div>
                                <span class="fw-bold text-success font-size-13"><i class="mdi mdi-minus-circle-outline me-1"></i> Potongan Sisa Anggaran Lapangan (FIFO)</span>
                                <small class="text-muted d-block font-size-11">
                                    Hanya memotong komponen yang sama (Upah &rarr; Upah, Material &rarr; Material, Alat &rarr; Alat)
                                </small>
                            </div>
                            <span class="fs-6 fw-bold text-success">- <?= formatRupiah($potonganSisa) ?></span>
                        </div>

                        <!-- 3. Total Nett Ditransfer -->
                        <div class="d-flex justify-content-between align-items-center p-3 mt-2 rounded bg-dark text-white">
                            <div>
                                <span class="fs-6 fw-bold text-warning text-uppercase d-block">TOTAL DANA DITRANSFER (NETT)</span>
                                <small class="text-white-50">Dana kas baru yang perlu dicairkan ke lapangan untuk pengajuan ini</small>
                            </div>
                            <div class="text-end">
                                <span class="fs-4 fw-bold text-warning"><?= formatRupiah($totalNettTransfer) ?></span>
                                <small class="d-block text-white-50 font-size-11 mt-1">
                                    Proyeksi total sisa pool lapangan setelah pengajuan ini: <strong class="<?= $sisaSetelahnya > 0 ? 'text-success' : 'text-white' ?>"><?= formatRupiah($sisaSetelahnya) ?></strong>
                                </small>
                            </div>
                        </div>
                    </div>
                </div>
                <?php else: ?>
                <div class="d-flex justify-content-between align-items-center p-3 rounded bg-dark text-white mb-3 shadow-sm">
                    <span class="fs-6 fw-bold text-uppercase">TOTAL NILAI PENGAJUAN</span>
                    <span class="fs-4 fw-bold text-warning"><?= formatRupiah($calculatedGrossTotal) ?></span>
                </div>
                <?php endif; ?>

                <!-- Approval / Rejection Action Form -->
                <div class="card border border-primary mt-3">
                    <div class="card-header bg-primary bg-opacity-10 py-2">
                        <h6 class="mb-0 text-primary"><i class="mdi mdi-checkbox-marked-circle-outline"></i> Tindakan Approval</h6>
                    </div>
                    <div class="card-body">
                        <?php if ($canApproveThis): ?>
                        <form method="POST" action="view.php?id=<?= $projectId ?>&tab=approval" id="tabApprovalForm">
                            <?= csrfField() ?>
                            <input type="hidden" name="project_id" value="<?= $projectId ?>">
                            <input type="hidden" name="request_id" value="<?= $selectedRequest['id'] ?>">

                            <?php if ($isAdmin && empty($selectedRequest['target_week'])): ?>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Pilih Minggu Target Realisasi <span class="text-danger">*</span></label>
                                <select class="form-select form-select-sm" name="target_week" required>
                                    <option value="">-- Pilih Minggu Target --</option>
                                    <?php foreach ($weeklyRanges as $wr): ?>
                                    <option value="<?= $wr['week_number'] ?>" <?= ($selectedRequest['target_week'] == $wr['week_number']) ? 'selected' : '' ?>>
                                        Minggu Ke-<?= $wr['week_number'] ?> (<?= formatDate($wr['start']) ?> s/d <?= formatDate($wr['end']) ?>)
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>

                            <div class="mb-3">
                                <label class="form-label small fw-bold">Catatan Approval / Penolakan (Opsional untuk Setuju, Wajib untuk Tolak)</label>
                                <textarea class="form-control form-control-sm" name="notes" id="tabApprovalNotes" rows="2" placeholder="Tuliskan catatan atau alasan penolakan..."></textarea>
                            </div>

                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <button type="submit" name="action" value="reject_request_tab" class="btn btn-outline-danger btn-sm" onclick="var n=document.getElementById('tabApprovalNotes'); if(!n.value.trim()){alert('Alasan penolakan wajib diisi!'); n.focus(); return false;} return confirm('Apakah Anda yakin ingin MENOLAK pengajuan dana ini?');">
                                    <i class="mdi mdi-close-circle"></i> Tolak Pengajuan
                                </button>
                                <div class="d-flex gap-2">
                                    <a href="?id=<?= $projectId ?>&tab=approval" class="btn btn-secondary btn-sm">
                                        Batal
                                    </a>
                                    <?php if ($isAdmin): ?>
                                    <button type="submit" name="action" value="approve_request_tab" class="btn btn-success btn-sm" onclick="return confirm('Apakah Anda yakin ingin MENYETUJUI (Final Approve) pengajuan ini? Realisasi mingguan akan langsung dicatat.');">
                                        <i class="mdi mdi-check-all"></i> Setujui Pengajuan (Admin)
                                    </button>
                                    <?php else: ?>
                                    <button type="submit" name="action" value="approve_request_tab" class="btn btn-info btn-sm text-white" onclick="return confirm('Apakah Anda yakin ingin MENYETUJUI (PM Review) pengajuan ini untuk diteruskan ke Admin?');">
                                        <i class="mdi mdi-check"></i> Setujui (PM Review)
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </form>
                        <?php else: ?>
                        <div class="alert alert-secondary mb-0 py-2">
                            <i class="mdi mdi-information text-info me-1"></i>
                            <?php if ($selectedRequest['status'] === 'pm_approved' && !$isAdmin): ?>
                            Pengajuan telah disetujui dalam tahap PM Review dan saat ini <strong>menunggu persetujuan final dari Admin</strong>.
                            <?php else: ?>
                            Anda tidak memiliki wewenang untuk menyetujui pengajuan pada tahap status ini.
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <?php else: ?>
        <!-- STATE A: NORMAL VIEW (RIWAYAT PENGAJUAN SELESAI / APPROVED & REJECTED) -->
        <div class="card shadow-sm mb-0">
            <div class="card-header py-2 bg-light d-flex justify-content-between align-items-center">
                <h6 class="mb-0 text-dark">
                    <i class="mdi mdi-history text-success me-1"></i> Riwayat Pengajuan Selesai
                </h6>
                <span class="badge bg-secondary"><?= count($completedRequestsList) ?> Selesai</span>
            </div>
            <div class="card-body">
                <?php if ($availableSisaLapangan > 0): ?>
                <div class="alert alert-success py-2 mb-3 d-flex justify-content-between align-items-center">
                    <div>
                        <i class="mdi mdi-cash-multiple text-success fs-5 me-1"></i>
                        <small>Total sisa dana di lapangan yang belum terpakai:</small>
                    </div>
                    <strong class="text-success ms-2"><?= formatRupiah($availableSisaLapangan) ?></strong>
                </div>
                <?php endif; ?>

                <?php if (empty($completedRequestsList)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="mdi mdi-clipboard-text-outline" style="font-size: 3rem;"></i>
                    <p class="mt-2 mb-0">Belum ada pengajuan yang telah disetujui atau ditolak pada proyek ini.</p>
                </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover table-sm font-size-12 mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>No. Pengajuan</th>
                                <th>Tanggal</th>
                                <th class="text-center">Minggu</th>
                                <th>Deskripsi</th>
                                <th class="text-end">Jumlah</th>
                                <th class="text-center">Status</th>
                                <th>Dibuat</th>
                                <th class="text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($completedRequestsList as $cReq): 
                                $isNonRab = ($cReq['request_type'] ?? 'rab') === 'non_rab';
                            ?>
                            <tr>
                                <td>
                                    <code><?= sanitize($cReq['request_number'] ?: 'REQ-' . $cReq['id']) ?></code>
                                    <?php if ($isNonRab): ?>
                                    <br><span class="badge text-white font-size-10" style="background-color: #6f42c1;">Biaya Lain-Lain</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= formatDateTime($cReq['created_at']) ?></td>
                                <td class="text-center"><?= $cReq['target_week'] ?? $cReq['week_number'] ?? '-' ?></td>
                                <td><?= sanitize($cReq['description'] ?: '-') ?></td>
                                <td class="text-end fw-bold"><?= formatRupiah($cReq['total_amount']) ?></td>
                                <td class="text-center"><?= getDetailedStatusBadge($cReq) ?></td>
                                <td><?= sanitize($cReq['created_by_name']) ?></td>
                                <td class="text-center">
                                    <div class="d-flex justify-content-center gap-1">
                                        <a href="<?= $baseUrl ?>/pages/requests/view_request.php?id=<?= $cReq['id'] ?>&return_url=<?= urlencode($_SERVER['REQUEST_URI'] ?? '') ?>" 
                                           class="btn btn-sm btn-outline-info py-0 px-2" title="Lihat Detail">
                                            <i class="mdi mdi-eye"></i>
                                        </a>
                                        <?php if ($cReq['status'] === 'rejected' && hasPermission('requests.create') && $project['status'] === 'on_progress'): ?>
                                        <a href="<?= $baseUrl ?>/pages/requests/create.php?project_id=<?= $projectId ?>&resubmit_id=<?= $cReq['id'] ?>&return_url=<?= urlencode($_SERVER['REQUEST_URI'] ?? '') ?>" 
                                           class="btn btn-sm btn-outline-warning py-0 px-2" title="Ajukan Ulang">
                                            <i class="mdi mdi-refresh"></i>
                                        </a>
                                        <?php endif; ?>
                                        <?php if (hasPermission('requests.delete')): ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" title="Hapus Pengajuan" onclick="confirmDeleteRequest(<?= $cReq['id'] ?>, '<?= addslashes(sanitize($cReq['request_number'] ?: 'REQ-' . $cReq['id'])) ?>')">
                                            <i class="mdi mdi-delete"></i>
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
