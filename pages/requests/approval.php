<?php
/**
 * Approval Center
 * PCC - Project Cost Control System
 */

// IMPORTANT: Process all logic that may redirect BEFORE including header.php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../config/database.php';

requireLogin();
requireAdminOrPM();

$requestId = $_GET['id'] ?? null;

// Project filter: persist across requests, refreshes, and page navigation via $_SESSION
if (isset($_GET['project_id'])) {
    $projectFilter = $_GET['project_id'];
    $_SESSION['approval_project_filter'] = $projectFilter;
} elseif (isset($_SESSION['approval_project_filter'])) {
    $projectFilter = $_SESSION['approval_project_filter'];
} else {
    $projectFilter = '';
}

// Handle approval/rejection
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken();

    $action = $_POST['action'] ?? '';
    $reqId = intval($_POST['request_id'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');
    $targetWeek = isset($_POST['target_week']) && $_POST['target_week'] !== '' ? intval($_POST['target_week']) : null;

    if (!$reqId) {
        setFlash('error', 'ID pengajuan tidak valid.');
        header('Location: approval.php');
        exit;
    }

    // Verify project access for non-admin approvers (PMs)
    $reqProjectRow = dbGetRow("SELECT project_id FROM requests WHERE id = ?", [$reqId]);
    if (!$reqProjectRow || !canAccessProject(intval($reqProjectRow['project_id']))) {
        setFlash('error', 'Anda tidak memiliki akses ke proyek pengajuan ini.');
        header('Location: approval.php');
        exit;
    }

    $isAdminPost = hasPermission('projects.edit');
    if ($action === 'approve') {
        $svcAction = $isAdminPost ? 'approve' : 'pm_approve';
    } elseif ($action === 'reject') {
        $svcAction = 'reject';
    } else {
        setFlash('error', 'Aksi approval tidak valid.');
        header('Location: approval.php');
        exit;
    }

    $res = processRequestApproval($reqId, $svcAction, (int)getCurrentUserId(), [
        'notes' => $notes,
        'target_week' => $targetWeek,
    ]);

    if (!empty($res['success'])) {
        setFlash('success', $res['message']);
        if ($svcAction === 'approve' && !empty($res['project_id'])) {
            $_SESSION['approved_project_id'] = $res['project_id'];
            $_SESSION['approved_project_name'] = $res['project_name'] ?? '';
        }
        header('Location: approval.php');
        exit;
    }

    setFlash('error', $res['message'] ?? 'Terjadi kesalahan saat memproses approval.');
    header('Location: approval.php?id=' . $reqId);
    exit;
}

// Get non-RAB category list
$nonRabCategories = getNonRabCategories();

// Get requests based on role
$isAdmin = hasPermission('projects.edit');
$where = $isAdmin ? "req.status IN ('pending', 'pm_approved')" : "req.status = 'pending'";
$params = [];
if ($projectFilter) {
    $where .= " AND req.project_id = ?";
    $params[] = $projectFilter;
}

$pendingRequests = dbGetAll("
    SELECT req.*, p.name as project_name, u.full_name as created_by_name,
        upm.full_name as pm_approved_by_name, upm.role as pm_approved_by_role,
        ua.full_name as approved_by_name, ua.role as approved_by_role,
        (SELECT COALESCE(SUM(" . sqlRequestItemTotalExpr('reqi') . "), 0) FROM request_items reqi WHERE reqi.request_id = req.id) as total_amount
    FROM requests req
    LEFT JOIN projects p ON req.project_id = p.id
    LEFT JOIN users u ON req.created_by = u.id
    LEFT JOIN users upm ON req.pm_approved_by = upm.id
    LEFT JOIN users ua ON req.approved_by = ua.id
    WHERE $where
    ORDER BY req.created_at ASC
", $params);

// Get projects for filter (active or having pending requests)
$projects = dbGetAll("
    SELECT DISTINCT p.id, p.name 
    FROM projects p
    WHERE p.status = 'on_progress' 
       OR p.id IN (SELECT project_id FROM requests WHERE status IN ('pending', 'pm_approved'))
    ORDER BY p.name
");

// If specific request selected, get details
$selectedRequest = null;
$selectedItems = [];
$selectedAttachments = [];
$selectedPekerjaan = [];
$harianSubcatStats = [];
$quickRatios = [];
$fifoProjection = null;
$projectFinSummary = null;
$nonRabBudgetStats = null;
if ($requestId) {
    $statusFilter = $isAdmin ? "req.status IN ('pending', 'pm_approved')" : "req.status = 'pending'";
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
        WHERE req.id = ? AND $statusFilter
    ", [$requestId]);
    
    if ($selectedRequest) {
        $projectId = intval($selectedRequest['project_id']);
        $isNonRabRequest = ($selectedRequest['request_type'] ?? 'rab') === 'non_rab';
        $selectedAttachments = dbGetAll("SELECT * FROM request_attachments WHERE request_id = ? ORDER BY uploaded_at ASC, id ASC", [$requestId]);
        $fifoProjection = computeRequestFifoProjection($projectId, intval($requestId));
        $projectFinSummary = computeProjectFinancialSummary($projectId);

        if ($isNonRabRequest) {
            // Non-RAB request items
            $selectedItems = dbGetAll("
                SELECT reqi.*
                FROM request_items reqi
                WHERE reqi.request_id = ?
                ORDER BY reqi.id ASC
            ", [$requestId]);
            
            $selectedPekerjaan = [];
        } else {
            // Direct Cost (RAB/RAP - Detail or Global) & Mixed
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
            ", [$projectId, $projectId, $projectId, $requestId]);

            // Quick consumption ratios for Qty/Vol sync on detail_rap items
            $quickRatios = getProjectQuickConsumptionRatios($projectId, ['pending', 'pm_approved', 'approved'], intval($requestId));
            
            // Get distinct pekerjaan (subcategories) for this request
            $reqItemsForPekerjaan = dbGetAll("SELECT subcat_details, subcategory_id FROM request_items WHERE request_id = ?", [$requestId]);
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
            $selectedPekerjaan = [];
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
            
            // If request is Harian, compute subcategory RAP benchmark & remaining physical volume (synced with Quick ratios)
            $harianSubcatStats = [];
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
                    ", [$subId, $requestId, $subId, $iType]);
                    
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
                    ", [$subId, $requestId]);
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

// Available remaining pool per component from Strict Same-Component FIFO projection
$availableRemaining = [
    'upah' => floatval($fifoProjection['avail_pool']['upah'] ?? 0),
    'material' => floatval($fifoProjection['avail_pool']['material'] ?? 0),
    'alat' => floatval($fifoProjection['avail_pool']['alat'] ?? 0),
    'total' => floatval($fifoProjection['avail_pool']['upah'] ?? 0) + floatval($fifoProjection['avail_pool']['material'] ?? 0) + floatval($fifoProjection['avail_pool']['alat'] ?? 0),
];

// Generate weekly ranges for selected request's project
$weeklyRanges = [];
if ($selectedRequest) {
    $projectInfo = dbGetRow("SELECT start_date, duration_days FROM projects WHERE id = ?", [$selectedRequest['project_id']]);
    if (!empty($projectInfo['start_date']) && !empty($projectInfo['duration_days'])) {
        $weeklyRanges = generateWeeklyRanges($projectInfo['start_date'], $projectInfo['duration_days']);
    }
}

// NOW include header (after all possible redirects)
$pageTitle = 'Approval Center';
require_once __DIR__ . '/../../includes/header.php';
?>

<?php
$returnUrl = $_GET['return_url'] ?? '';
if (empty($returnUrl) && !empty($_SERVER['HTTP_REFERER'])) {
    $refUrl = $_SERVER['HTTP_REFERER'];
    $refHost = parse_url($refUrl, PHP_URL_HOST);
    $currHost = $_SERVER['HTTP_HOST'] ?? '';
    if (explode(':', (string)$refHost)[0] === explode(':', (string)$currHost)[0]) {
        $refPath = parse_url($refUrl, PHP_URL_PATH);
        $currPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($refPath !== $currPath) {
            $returnUrl = $refUrl;
        }
    }
}
if (empty($returnUrl)) {
    if (!empty($projectId)) {
        $returnUrl = $baseUrl . '/pages/projects/view.php?id=' . $projectId . '&tab=approval';
    } else {
        $returnUrl = $baseUrl . '/pages/requests/index.php';
    }
}
?>

<!-- Page Title -->
<div class="row">
    <div class="col-12">
        <div class="page-title-box d-sm-flex align-items-center justify-content-between">
            <div class="d-flex align-items-center gap-2">
                <a href="<?= htmlspecialchars($returnUrl) ?>" class="btn btn-sm btn-outline-dark btn-back" data-fallback="<?= htmlspecialchars($returnUrl) ?>">
                    <i class="mdi mdi-arrow-left"></i> Kembali
                </a>
                <h4 class="mb-sm-0">Approval Center</h4>
            </div>
            <div class="page-title-right">
                <ol class="breadcrumb m-0">
                    <li class="breadcrumb-item"><a href="<?= $baseUrl ?>">PCC</a></li>
                    <li class="breadcrumb-item active">Approval</li>
                </ol>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <!-- Pending Requests List -->
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">Pengajuan Menunggu Review <span class="badge bg-warning"><?= count($pendingRequests) ?></span></h5>
            </div>
            <div class="card-body p-0">
                <div class="p-2">
                    <select class="form-select form-select-sm" onchange="window.location='?project_id='+encodeURIComponent(this.value)">
                        <option value="" <?= empty($projectFilter) ? 'selected' : '' ?>>Filter Proyek (Semua)</option>
                        <?php foreach ($projects as $p): ?>
                        <option value="<?= $p['id'] ?>" <?= $projectFilter == $p['id'] ? 'selected' : '' ?>>
                            <?= sanitize($p['name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <?php if (empty($pendingRequests)): ?>
                <div class="text-center py-4 text-muted">
                    <i class="mdi mdi-check-circle-outline display-4"></i>
                    <p class="mt-2">Tidak ada pengajuan pending</p>
                </div>
                <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($pendingRequests as $req): ?>
                    <a href="?id=<?= $req['id'] ?>" 
                       class="list-group-item list-group-item-action <?= $requestId == $req['id'] ? 'active' : '' ?>">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <strong><?= sanitize($req['request_number']) ?></strong>
                                <?php if ($req['status'] === 'pm_approved'): ?>
                                <span class="badge bg-info">PM Approved</span>
                                <?php endif; ?>
                                <?php if (($req['request_type'] ?? 'rab') === 'non_rab'): ?>
                                <br><span class="badge text-white" style="background-color: #6f42c1; font-size: 0.7rem;"><i class="mdi mdi-receipt"></i> Biaya Lain-Lain</span>
                                <?php endif; ?>
                                <br><small><?= sanitize($req['project_name']) ?></small>
                                <br><small class="text-muted"><?= formatDateTime($req['created_at']) ?></small>
                            </div>
                            <span class="badge bg-primary"><?= formatRupiah($req['total_amount'], false) ?></span>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- Request Details -->
    <div class="col-lg-8">
        <?php if ($selectedRequest): 
            $isNonRab = ($selectedRequest['request_type'] ?? 'rab') === 'non_rab';
            $isMixed = ($selectedRequest['request_type'] ?? 'rab') === 'mixed';
            $reqTypeStr = (string)($selectedRequest['request_type'] ?? 'rab');
            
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
        <div class="card">
            <div class="card-header <?= $selectedRequest['status'] === 'pm_approved' ? 'bg-info text-white' : ($isMixed ? 'bg-primary text-white' : ($isNonRab ? 'text-white' : 'bg-warning')) ?>" <?= $isNonRab && $selectedRequest['status'] !== 'pm_approved' ? 'style="background-color: #6f42c1;"' : '' ?>>
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 <?= ($isNonRab || $isMixed) && $selectedRequest['status'] !== 'pm_approved' ? 'text-white' : '' ?>"><?= sanitize($selectedRequest['request_number']) ?></h5>
                    <div class="d-flex gap-1 align-items-center">
                        <?php if ($isMixed): ?>
                        <span class="badge bg-light text-primary fw-bold"><i class="mdi mdi-layers-outline"></i> RAB + Non-RAB</span>
                        <?php elseif ($isNonRab): ?>
                        <span class="badge bg-light text-dark fw-bold"><i class="mdi mdi-receipt"></i> Biaya Lain-Lain</span>
                        <?php endif; ?>
                        <?php if ($hasDetailDirect): ?>
                            <?php if (($selectedRequest['work_type'] ?? 'borongan') === 'harian'): ?>
                            <span class="badge bg-warning text-dark fw-bold"><i class="mdi mdi-calendar-clock"></i> HARIAN</span>
                            <?php else: ?>
                            <span class="badge bg-light text-primary fw-bold"><i class="mdi mdi-hammer-wrench"></i> BORONGAN</span>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($selectedRequest['status'] === 'pm_approved'): ?>
                        <span class="badge bg-light text-info">PM Approved</span>
                        <?php endif; ?>
                        <span class="badge bg-dark"><?= sanitize($selectedRequest['project_name']) ?></span>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <div class="row mb-3">
                    <div class="col-md-3">
                        <small class="text-muted">Dibuat Oleh</small>
                        <p class="mb-0"><strong><?= sanitize($selectedRequest['created_by_name']) ?></strong></p>
                    </div>
                    <div class="col-md-3">
                        <small class="text-muted">Tanggal Input</small>
                        <p class="mb-0"><?= formatDateTime($selectedRequest['created_at'], true) ?></p>
                    </div>
                    <?php if ($isNonRab || $isMixed): ?>
                    <div class="col-md-3">
                        <small class="text-muted">Tgl Nota/Kwitansi</small>
                        <p class="mb-0"><strong><?= !empty($selectedRequest['request_date']) ? formatDate($selectedRequest['request_date']) : '-' ?></strong></p>
                    </div>
                    <?php endif; ?>
                    <div class="col-md-3">
                        <small class="text-muted">Minggu Ke</small>
                        <p class="mb-0"><?= $selectedRequest['target_week'] ?? $selectedRequest['week_number'] ?? '-' ?></p>
                    </div>
                </div>
                
                <?php if ($selectedRequest['description']): ?>
                <div class="alert alert-light mb-3"><strong>Keterangan:</strong> <?= sanitize($selectedRequest['description']) ?></div>
                <?php endif; ?>

                <?php if (!empty($selectedRequest['pm_approved_by_name'])): ?>
                <div class="alert alert-info py-2 mb-3">
                    <div class="d-flex align-items-center mb-1">
                        <i class="mdi mdi-account-check fs-5 me-2 text-info"></i>
                        <strong>Diverifikasi oleh PM: <?= sanitize($selectedRequest['pm_approved_by_name']) ?></strong>
                        <span class="ms-auto text-muted small"><?= !empty($selectedRequest['pm_approved_at']) ? formatDateTime($selectedRequest['pm_approved_at'], true) : '' ?></span>
                    </div>
                    <?php if (!empty($selectedRequest['pm_notes'])): ?>
                    <div class="small"><strong>Catatan PM:</strong> <?= nl2br(sanitize($selectedRequest['pm_notes'])) ?></div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php 
                $totalDetailDirect = 0;
                $totalGlobalDirect = 0;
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
                    <table class="table table-bordered table-sm align-middle">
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
                                <td colspan="6" class="text-end"><strong>Total Item RAP</strong></td>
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
                <!-- BORONGAN TABLE (8 COLUMNS, WITH QUICK QTY SYNC) -->
                <div class="table-responsive mb-4">
                    <table class="table table-bordered table-sm">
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
                                    <?php if ($item['notes']): ?>
                                    <small class="text-muted d-block mt-1"><?= sanitize($item['notes']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end"><?= formatVolume($itemQty) ?></td>
                                <td class="text-end"><?= formatRupiah($item['unit_price'], false) ?></td>
                                <td class="text-end"><?= formatRupiah($hargaLapangan, false) ?></td>
                                <td class="text-end">
                                    <?= formatRupiah($hargaRap, false) ?>
                                    <?php if ($item['rap_unit_price'] > 0): ?>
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
                                    <span class="text-success">+<?= formatRupiah($diff) ?> (HEMAT)</span>
                                    <?php elseif ($diff < 0): ?>
                                    <span class="text-danger"><?= formatRupiah($diff) ?> (LEBIH)</span>
                                    <?php else: ?>
                                    <span class="text-muted">= SAMA</span>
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
                    <table class="table table-bordered table-sm align-middle">
                        <thead class="table-light">
                            <tr>
                                <th width="40" class="text-center">No</th>
                                <th>Uraian / Nama Item</th>
                                <th width="95" class="text-center">Tipe</th>
                                <th width="90" class="text-end">Volume</th>
                                <th width="70" class="text-center">Satuan</th>
                                <th width="130" class="text-end">Harga Satuan</th>
                                <th width="150" class="text-end">Total</th>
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
                        <tfoot>
                            <tr class="table-light">
                                <td colspan="6" class="text-end"><strong>TOTAL BIAYA LANGSUNG</strong></td>
                                <td class="text-end"><strong><?= formatRupiah($totalGlobalDirect) ?></strong></td>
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
                        <h6 class="text-info mb-2 font-size-13"><i class="mdi mdi-finance me-1"></i> Ringkasan Pagu RAP Proyek (Excl. PPN)</h6>
                        <div class="row g-2 text-center small">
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

                <?php $totalReq = $totalDetailDirect + $totalGlobalDirect; ?>

                <!-- NON-RAB ITEMS -->
                <?php if (!empty($nonRabItems)): ?>
                <h6 class="mb-3" style="color: #6f42c1;"><i class="mdi mdi-receipt"></i> Rincian Pengeluaran Biaya Non-RAB</h6>
                <div class="table-responsive mb-3">
                    <table class="table table-bordered table-sm align-middle">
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
                        <tfoot>
                            <tr class="table-primary">
                                <td colspan="5" class="text-end"><strong>TOTAL BIAYA NON-RAB</strong></td>
                                <td class="text-end"><strong><?= formatRupiah($totalNonRab) ?></strong></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <?php endif; ?>

                <!-- REQUEST ATTACHMENTS PREVIEW -->
                <?php if (!empty($selectedAttachments)): ?>
                <div class="card border-secondary mb-3">
                    <div class="card-header bg-light py-2">
                        <h6 class="mb-0 font-size-13"><i class="mdi mdi-paperclip text-info me-1"></i> Lampiran Nota Pengajuan (<?= count($selectedAttachments) ?>)</h6>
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
                                    <div class="text-truncate small">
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

                <?php if ($hasAnyDirect && !empty($nonRabItems)): ?>
                <div class="card bg-light border-primary mb-3">
                    <div class="card-body py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <span class="text-muted me-3">Subtotal Biaya Langsung: <strong><?= formatRupiah($totalReq) ?></strong></span>
                            <span class="text-muted">Subtotal Non-RAB: <strong><?= formatRupiah($totalNonRab) ?></strong></span>
                        </div>
                        <div>
                            <span class="fs-6 text-muted me-2">Grand Total Pengajuan:</span>
                            <span class="fs-5 fw-bold text-primary font-monospace"><?= formatRupiah($totalReq + $totalNonRab) ?></span>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- STRICT SAME-COMPONENT FIFO PROJECTION -->
                <?php if ($fifoProjection && ($availableRemaining['total'] > 0 || $fifoProjection['deduction_total'] > 0)):
                    $dedTotal = floatval($fifoProjection['deduction_total']);
                    $nettTransfer = floatval($fifoProjection['nett_transfer']);
                    $grossTotalProj = floatval($fifoProjection['gross_total']);
                ?>
                <div class="card border border-success mb-3">
                    <div class="card-header bg-success bg-opacity-10 py-2 d-flex justify-content-between align-items-center">
                        <h6 class="mb-0 text-success"><i class="mdi mdi-cash-refund me-1"></i> Proyeksi Potongan Sisa Anggaran Lapangan (FIFO per Komponen)</h6>
                        <span class="badge bg-success">Potongan: <?= formatRupiah($dedTotal) ?></span>
                    </div>
                    <div class="card-body py-2">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-2 small">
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
                        <div class="d-flex justify-content-between align-items-center bg-dark text-white rounded p-2 px-3">
                            <div>
                                <small class="text-white-50 d-block">Total Pengajuan: <?= formatRupiah($grossTotalProj) ?> &minus; Potongan FIFO: <?= formatRupiah($dedTotal) ?></small>
                                <span class="fw-bold text-warning">NETT DANA DITRANSFER</span>
                            </div>
                            <span class="fs-5 fw-bold text-warning"><?= formatRupiah($nettTransfer) ?></span>
                        </div>
                        <small class="text-muted d-block mt-1"><i class="mdi mdi-information-outline"></i> Potongan FIFO berlaku khusus pada komponen yang sama (Upah &rarr; Upah, Material &rarr; Material, Alat &rarr; Alat). Biaya Non-RAB tidak dipotong FIFO.</small>
                    </div>
                </div>
                <?php endif; ?>
                
                <form method="POST" id="approvalForm">
                    <?= csrfField() ?>
                    <input type="hidden" name="request_id" value="<?= $selectedRequest['id'] ?>">
                    
                    <?php if (hasPermission('requests.approve')): ?>
                    <div class="mb-3">
                        <label class="form-label">Minggu Target</label>
                        <input type="text" class="form-control readonly-field" 
                               value="<?= $selectedRequest['target_week'] ? 'Minggu ke-' . $selectedRequest['target_week'] : 'Belum ditentukan' ?>" readonly>
                        <small class="text-muted">Minggu target ditentukan oleh pengaju saat membuat pengajuan.</small>
                    </div>
                    <?php endif; ?>
                    
                    <div class="mb-3">
                        <label class="form-label"><?= hasPermission('projects.edit') ? 'Catatan Admin' : 'Catatan PM' ?></label>
                        <textarea class="form-control" name="notes" rows="2" id="adminNotes"
                                  placeholder="Catatan (opsional untuk approve, wajib untuk reject)"></textarea>
                    </div>
                    
                    <div class="d-flex gap-2">
                        <button type="submit" name="action" value="reject" class="btn btn-danger" 
                                onclick="return validateReject()">
                            <i class="mdi mdi-close"></i> Reject
                        </button>
                        <?php if (!hasPermission('projects.edit') && hasPermission('requests.approve') && $selectedRequest['status'] === 'pending'): ?>
                        <button type="submit" name="action" value="approve" class="btn btn-info"
                                onclick="return confirm('Setujui pengajuan ini? Akan diteruskan ke Admin untuk approval final.')">
                            <i class="mdi mdi-check"></i> Approve (PM Review)
                        </button>
                        <?php elseif (hasPermission('projects.edit') && in_array($selectedRequest['status'], ['pm_approved', 'pending'])): ?>
                        <button type="submit" name="action" value="approve" class="btn btn-success"
                                onclick="return validateApprove('<?= $selectedRequest['status'] ?>')">
                            <i class="mdi mdi-check-all"></i> Final Approve
                        </button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
        
        <?php else: ?>
        <div class="card">
            <div class="card-body text-center py-5">
                <i class="mdi mdi-cursor-pointer display-4 text-muted"></i>
                <h5 class="mt-3">Pilih Pengajuan</h5>
                <p class="text-muted">Klik pengajuan di sebelah kiri untuk melihat detail dan melakukan approval.</p>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php
// Check if there's an approved project to show navigation modal
$approvedProjectId = $_SESSION['approved_project_id'] ?? null;
$approvedProjectName = $_SESSION['approved_project_name'] ?? '';
unset($_SESSION['approved_project_id'], $_SESSION['approved_project_name']);
?>

<!-- Approval Success Navigation Modal -->
<?php if ($approvedProjectId): ?>
<div class="modal fade" id="approvalSuccessModal" tabindex="-1" aria-labelledby="approvalSuccessModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="approvalSuccessModalLabel">
                    <i class="mdi mdi-check-circle-outline"></i> Approve Berhasil!
                </h5>
            </div>
            <div class="modal-body text-center py-4">
                <div class="mb-3">
                    <i class="mdi mdi-check-decagram text-success" style="font-size: 4rem;"></i>
                </div>
                <h5 class="mb-2">Pengajuan berhasil disetujui!</h5>
                <p class="text-muted mb-0">Realisasi telah masuk ke tabel mingguan proyek:</p>
                <p class="fw-bold"><?= sanitize($approvedProjectName) ?></p>
                <p class="text-muted">Anda ingin melihat tabel realisasi atau tetap di Approval Center?</p>
            </div>
            <div class="modal-footer justify-content-center">
                <a href="../projects/view.php?id=<?= $approvedProjectId ?>&tab=actual" class="btn btn-success btn-lg">
                    <i class="mdi mdi-table-eye"></i> Lihat Realisasi
                </a>
                <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">
                    <i class="mdi mdi-clipboard-check-outline"></i> Tetap di Approval
                </button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php 
ob_start();
?>
<script>
function submitApproveForm(weekText) {
    confirmAction(function() {
        var form = document.getElementById('approvalForm');
        var actionInput = document.createElement('input');
        actionInput.type = 'hidden';
        actionInput.name = 'action';
        actionInput.value = 'approve';
        form.appendChild(actionInput);
        form.submit();
    }, {
        title: 'Setujui Pengajuan',
        message: 'Yakin ingin menyetujui pengajuan ini?<br><br>Realisasi akan masuk ke <strong>' + weekText + '</strong> di tab Actual.',
        buttonText: 'Ya, Setujui',
        buttonClass: 'btn-success'
    });
}

function validateApprove(requestStatus) {
    var weekInfo = '<?= $selectedRequest['target_week'] ?? '' ?>';
    var weekText = weekInfo ? 'Minggu ke-' + weekInfo : '';
    
    if (requestStatus === 'pending') {
        // Show warning modal: request not yet verified by PM
        confirmAction(function() {
            // After user confirms warning, proceed to approval confirmation
            submitApproveForm(weekText);
        }, {
            title: '⚠️ Peringatan: Belum Diverifikasi PM',
            message: 'Pengajuan ini <strong>BELUM DIVERIFIKASI</strong> oleh Project Manager.<br><br>' +
                     'Apakah Anda yakin ingin langsung meng-approve tanpa menunggu verifikasi PM?',
            buttonText: 'Ya, Lanjutkan Approve',
            buttonClass: 'btn-warning'
        });
    } else {
        // pm_approved: proceed directly to approval confirmation
        submitApproveForm(weekText);
    }
    
    return false;
}

function validateReject() {
    var notes = document.getElementById('adminNotes').value.trim();
    if (!notes) {
        alert('Catatan wajib diisi untuk rejection!');
        document.getElementById('adminNotes').focus();
        return false;
    }
    
    // Use confirmAction modal
    confirmAction(function() {
        var form = document.getElementById('approvalForm');
        var actionInput = document.createElement('input');
        actionInput.type = 'hidden';
        actionInput.name = 'action';
        actionInput.value = 'reject';
        form.appendChild(actionInput);
        form.submit();
    }, {
        title: 'Tolak Pengajuan',
        message: 'Yakin ingin menolak pengajuan ini?<br><br>Catatan akan dikirim ke tim lapangan.',
        buttonText: 'Ya, Tolak',
        buttonClass: 'btn-danger'
    });
    
    return false;
}

// Auto-show approval success modal
<?php if ($approvedProjectId): ?>
$(document).ready(function() {
    var modal = new bootstrap.Modal(document.getElementById('approvalSuccessModal'));
    modal.show();
});
<?php endif; ?>
</script>
<?php
$extraScripts = ob_get_clean();
?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
