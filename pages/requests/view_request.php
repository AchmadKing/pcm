<?php
/**
 * View Request Details
 * PCC - Project Cost Control System
 */

// IMPORTANT: Process all logic that may redirect BEFORE including header.php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../config/database.php';

requireLogin();

$requestId = $_GET['id'] ?? null;

if (!$requestId) {
    header('Location: index.php');
    exit;
}

// Get request with project info
$request = dbGetRow("
    SELECT req.*, p.name as project_name, p.id as project_id,
           u.full_name as created_by_name,
           ua.full_name as approved_by_name, ua.role as approved_by_role,
           upm.full_name as pm_approved_by_name, upm.role as pm_approved_by_role
    FROM requests req
    LEFT JOIN projects p ON req.project_id = p.id
    LEFT JOIN users u ON req.created_by = u.id
    LEFT JOIN users ua ON req.approved_by = ua.id
    LEFT JOIN users upm ON req.pm_approved_by = upm.id
    WHERE req.id = ?
", [$requestId]);

if (!$request) {
    setFlash('error', 'Pengajuan tidak ditemukan!');
    header('Location: index.php');
    exit;
}

// Check access - creator or users with requests.view and project access
$canView = false;
if (hasPermission('projects.edit')) {
    $canView = true;
} elseif ($request['created_by'] == getCurrentUserId()) {
    $canView = true;
} elseif (hasPermission('requests.view') && canAccessProject($request['project_id'])) {
    $canView = true;
}

if (!$canView) {
    setFlash('error', 'Anda tidak memiliki akses ke pengajuan ini!');
    header('Location: index.php');
    exit;
}

// Handle Delete Request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_request') {
    requireCsrfToken();

    if (!hasPermission('requests.delete')) {
        setFlash('error', 'Anda tidak memiliki hak akses untuk menghapus pengajuan!');
        header('Location: view_request.php?id=' . $requestId);
        exit;
    }
    
    if (!canAccessProject($request['project_id'])) {
        setFlash('error', 'Anda tidak memiliki akses ke proyek pengajuan ini!');
        header('Location: view_request.php?id=' . $requestId);
        exit;
    }
    
    $delRes = deleteRequestTransaction(intval($requestId), (int)getCurrentUserId());
    if (!empty($delRes['success'])) {
        setFlash('success', $delRes['message'] ?? ('Pengajuan ' . ($request['request_number'] ?: 'REQ-' . $request['id']) . ' berhasil dihapus.'));
        header('Location: index.php');
        exit;
    }
    setFlash('error', $delRes['message'] ?? 'Gagal menghapus pengajuan.');
    header('Location: view_request.php?id=' . $requestId);
    exit;
}

$isNonRab = ($request['request_type'] ?? 'rab') === 'non_rab';
$isMixed = ($request['request_type'] ?? 'rab') === 'mixed';
$reqTypeStr = (string)($request['request_type'] ?? 'rab');
$nonRabCategories = getNonRabCategories();

$items = dbGetAll("
    SELECT reqi.*, rs.code, rs.name as subcategory_name
    FROM request_items reqi
    LEFT JOIN rab_subcategories rs ON reqi.subcategory_id = rs.id
    WHERE reqi.request_id = ?
    ORDER BY CASE WHEN reqi.subcategory_id IS NULL THEN 1 ELSE 0 END, rs.code, reqi.id ASC
", [$requestId]);

$detailDirectItems = [];
$globalDirectItems = [];
$directItems = [];
$nonRabItems = [];
$totalAmount = 0;
$subtotalDirect = 0;
$subtotalNonRab = 0;

foreach ($items as $it) {
    $lineTotal = getRequestItemTotal($it);
    $totalAmount += $lineTotal;
    $scope = classifyRequestItem($it, $reqTypeStr);
    if ($scope === 'detail_rap') {
        $detailDirectItems[] = $it;
        $directItems[] = $it;
        $subtotalDirect += $lineTotal;
    } elseif ($scope === 'global_rap') {
        $globalDirectItems[] = $it;
        $directItems[] = $it;
        $subtotalDirect += $lineTotal;
    } else {
        $nonRabItems[] = $it;
        $subtotalNonRab += $lineTotal;
    }
}

$hasDetailDirect = !empty($detailDirectItems);
$hasAnyDirect = !empty($directItems);

// Get request attachments
$requestAttachments = dbGetAll("SELECT * FROM request_attachments WHERE request_id = ? ORDER BY uploaded_at", [$requestId]);

// Get actualization data if approved & has Direct Cost
$actualData = null;
$actualAttachments = [];
$catTotals = ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0];
$pekerjaan = [];

if ($hasAnyDirect) {
    if ($request['status'] === 'approved') {
        $actualData = dbGetRow("SELECT ra.*, u.full_name as created_by_name FROM request_actuals ra LEFT JOIN users u ON ra.created_by = u.id WHERE ra.request_id = ?", [$requestId]);
        if ($actualData) {
            $actualAttachments = dbGetAll("SELECT * FROM request_actual_attachments WHERE request_actual_id = ? ORDER BY created_at", [$actualData['id']]);
        }
    }

    // Authoritative Direct Cost totals per component (excludes Non-RAB 100%)
    $directNeedInfo = computeRequestDirectNeedCents(getDB(), intval($request['project_id']), intval($requestId), $reqTypeStr);
    $catTotals = [
        'upah' => round(($directNeedInfo['need_cents']['upah'] ?? 0) / 100, 2),
        'material' => round(($directNeedInfo['need_cents']['material'] ?? 0) / 100, 2),
        'alat' => round(($directNeedInfo['need_cents']['alat'] ?? 0) / 100, 2),
    ];

    // Distinct subcategories (only present on detail_rap items)
    $allSubcatIds = [];
    foreach ($detailDirectItems as $ri) {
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
        $pekerjaan = dbGetAll("
            SELECT DISTINCT rs.id, rs.code, rs.name, rc.code as category_code, rc.name as category_name
            FROM rab_subcategories rs
            JOIN rab_categories rc ON rs.category_id = rc.id
            WHERE rs.id IN ($placeholders)
            ORDER BY rc.sort_order, rc.code, rs.sort_order, rs.code
        ", $ids);
    }
}

// Determine back/return URL
$returnUrl = $_GET['return_url'] ?? '';
if (empty($returnUrl) && !empty($_SERVER['HTTP_REFERER'])) {
    $refUrl = $_SERVER['HTTP_REFERER'];
    $refHost = parse_url($refUrl, PHP_URL_HOST);
    $currHost = $_SERVER['HTTP_HOST'] ?? '';
    if (explode(':', (string)$refHost)[0] === explode(':', (string)$currHost)[0]) {
        $refPath = parse_url($refUrl, PHP_URL_PATH);
        $currPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($refPath !== $currPath && strpos($refPath, 'actualization.php') === false) {
            $returnUrl = $refUrl;
        }
    }
}
if (empty($returnUrl)) {
    if (!empty($request['project_id'])) {
        $tab = ($request['status'] === 'approved') ? 'actualization' : 'requests';
        $returnUrl = $baseUrl . '/pages/projects/view.php?id=' . $request['project_id'] . '&tab=' . $tab;
    } else {
        $returnUrl = 'index.php';
    }
}

// NOW include header (after all possible redirects)
$pageTitle = 'Detail Pengajuan';
require_once __DIR__ . '/../../includes/header.php';
?>

<!-- Page Title -->
<div class="row">
    <div class="col-12">
        <div class="page-title-box d-sm-flex align-items-center justify-content-between">
            <h4 class="mb-sm-0"><?= sanitize($request['request_number']) ?></h4>
            <div class="page-title-right">
                <ol class="breadcrumb m-0">
                    <li class="breadcrumb-item"><a href="<?= $baseUrl ?>">PCC</a></li>
                    <li class="breadcrumb-item"><a href="index.php">Pengajuan</a></li>
                    <li class="breadcrumb-item active">Detail</li>
                </ol>
            </div>
        </div>
    </div>
</div>

<!-- Status Bar -->
<div class="row mb-3">
    <div class="col-12">
        <div class="card bg-light">
            <div class="card-body py-2">
                <div class="d-flex justify-content-between align-items-center">
                    <div class="d-flex align-items-center gap-2">
                        <span>Status:</span> <?= getDetailedStatusBadge($request) ?>
                        <?php if ($isMixed): ?>
                        <span class="badge bg-primary text-white ms-2"><i class="mdi mdi-layers-outline"></i> RAB + Non-RAB</span>
                        <?php elseif ($isNonRab): ?>
                        <span class="badge text-white ms-2" style="background-color: #6f42c1;"><i class="mdi mdi-receipt"></i> Biaya Lain-Lain</span>
                        <?php endif; ?>
                        <span class="ms-3">Proyek: <strong><?= sanitize($request['project_name']) ?></strong></span>
                    </div>
                    <div class="d-flex gap-2">
                        <?php if (canApproveRequest($request)): ?>
                        <a href="approval.php?id=<?= $requestId ?>" class="btn btn-sm btn-success">
                            <i class="mdi <?= $request['status'] === 'pm_approved' ? 'mdi-check-all' : 'mdi-check' ?>"></i> 
                            <?= $request['status'] === 'pm_approved' ? 'Final Approve' : 'Review & Approve' ?>
                        </a>
                        <?php endif; ?>
                        <?php if ($request['status'] === 'rejected' && hasPermission('requests.create') && canAccessProject($request['project_id'])): ?>
                        <a href="create.php?project_id=<?= $request['project_id'] ?>&resubmit_id=<?= $requestId ?>&return_url=<?= urlencode($returnUrl) ?>" class="btn btn-sm btn-warning">
                            <i class="mdi mdi-refresh"></i> Ajukan Ulang
                        </a>
                        <?php endif; ?>
                        <?php if (hasPermission('requests.delete')): ?>
                        <button type="button" class="btn btn-sm btn-danger" onclick="confirmDeleteRequest(<?= $requestId ?>, '<?= addslashes(sanitize($request['request_number'] ?: 'REQ-' . $requestId)) ?>')">
                            <i class="mdi mdi-delete"></i> Hapus Pengajuan
                        </button>
                        <?php endif; ?>
                        <a href="<?= htmlspecialchars($returnUrl) ?>" class="btn btn-sm btn-outline-dark btn-back" data-fallback="<?= htmlspecialchars($returnUrl) ?>">
                            <i class="mdi mdi-arrow-left"></i> Kembali
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($request['status'] === 'rejected' && hasPermission('requests.create') && canAccessProject($request['project_id'])): ?>
<div class="row mb-3">
    <div class="col-12">
        <div class="alert alert-warning border-warning d-flex align-items-center justify-content-between py-2 mb-0">
            <div>
                <i class="mdi mdi-alert-circle-outline fs-5 me-2 text-warning align-middle"></i>
                <span>Pengajuan ini berstatus <strong>Rejected</strong>. Anda dapat mengajukan ulang dengan memuat seluruh item dan lampiran yang sama secara otomatis.</span>
            </div>
            <a href="create.php?project_id=<?= $request['project_id'] ?>&resubmit_id=<?= $requestId ?>&return_url=<?= urlencode($returnUrl) ?>" class="btn btn-sm btn-warning text-nowrap ms-3">
                <i class="mdi mdi-refresh"></i> Ajukan Ulang Sekarang
            </a>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="row">
    <!-- Request Info -->
    <div class="col-lg-4">
        <div class="card">
            <div class="card-body">
                <h5 class="header-title mb-3">Informasi Pengajuan</h5>
                <table class="table table-sm mb-0">
                    <tr><th>No. Request</th><td><?= sanitize($request['request_number']) ?></td></tr>
                    <tr><th>Jenis Pengajuan</th><td>
                        <span class="badge <?= !$hasAnyDirect ? 'text-white' : 'bg-primary' ?>" <?= !$hasAnyDirect ? 'style="background-color: #6f42c1;"' : '' ?>><?= !$hasAnyDirect ? 'Biaya Lain-Lain / Non-RAB' : ($isMixed ? 'RAB + Non-RAB' : 'Direct Cost (RAB/RAP)') ?></span>
                        <?php if ($hasDetailDirect): ?>
                            <?php if (($request['work_type'] ?? 'borongan') === 'harian'): ?>
                            <span class="badge bg-warning text-dark ms-1"><i class="mdi mdi-calendar-clock"></i> Harian</span>
                            <?php else: ?>
                            <span class="badge bg-info ms-1"><i class="mdi mdi-hammer-wrench"></i> Borongan</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td></tr>
                    <?php if ($isNonRab): ?>
                    <tr><th>Tgl Nota / Kwitansi</th><td><strong><?= !empty($request['request_date']) ? formatDate($request['request_date']) : '-' ?></strong></td></tr>
                    <?php endif; ?>
                    <tr><th>Tanggal Input</th><td><?= formatDateTime($request['created_at'], true) ?></td></tr>
                    <tr><th>Minggu Ke</th><td><?= $request['target_week'] ?? $request['week_number'] ?? '-' ?></td></tr>
                    <tr><th>Dibuat Oleh</th><td><?= sanitize($request['created_by_name']) ?></td></tr>
                    <?php if ($request['description']): ?>
                    <tr><th>Keterangan</th><td><?= sanitize($request['description']) ?></td></tr>
                    <?php endif; ?>
                </table>
                
                <?php if ($request['status'] !== 'pending'): ?>
                <hr>
                <h6 class="text-muted">Status Approval</h6>
                <table class="table table-sm mb-0">
                    <tr><th>Status</th><td><?= getStatusBadge($request['status']) ?></td></tr>
                    
                    <!-- PM Review Info -->
                    <?php if ($request['pm_approved_by_name']): ?>
                    <tr><th>PM Reviewer</th><td><?= sanitize($request['pm_approved_by_name']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($request['pm_approved_at']): ?>
                    <tr><th>Waktu Review PM</th><td><?= formatDateTime($request['pm_approved_at'], true) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($request['pm_notes']): ?>
                    <tr><th>Catatan PM</th><td><?= sanitize($request['pm_notes']) ?></td></tr>
                    <?php endif; ?>
                    
                    <!-- Admin Final Approval Info -->
                    <?php if ($request['approved_by_name']): ?>
                    <tr><th>Diproses Admin</th><td><?= sanitize($request['approved_by_name']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($request['approved_at']): ?>
                    <tr><th>Waktu Final Approval</th><td><?= formatDateTime($request['approved_at'], true) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($request['admin_notes']): ?>
                    <tr><th>Catatan Admin</th><td><?= sanitize($request['admin_notes']) ?></td></tr>
                    <?php endif; ?>
                    
                    <!-- Rejection Reason if any -->
                    <?php if ($request['rejection_reason']): ?>
                    <tr><th>Alasan Penolakan</th><td><?= sanitize($request['rejection_reason']) ?></td></tr>
                    <?php endif; ?>
                </table>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- PDF Export Card -->
        <div class="card border-danger">
            <div class="card-body">
                <h6 class="header-title mb-3 text-danger"><i class="mdi mdi-file-pdf-box"></i> Ekspor Laporan PDF</h6>
                <form action="export_request_pdf.php" method="GET" target="_blank">
                    <input type="hidden" name="id" value="<?= $requestId ?>">
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="include_receipts" value="1" id="includeReceipts" checked>
                        <label class="form-check-label" for="includeReceipts" style="cursor: pointer;">
                            Sertakan Nota / Lampiran
                        </label>
                    </div>
                    <button type="submit" class="btn btn-danger w-100">
                        <i class="mdi mdi-download"></i> Unduh Laporan PDF
                    </button>
                </form>
            </div>
        </div>
        
        <!-- Total Card -->
        <div class="card border-primary">
            <div class="card-body text-center">
                <h6 class="text-muted">Total Pengajuan</h6>
                <h3 class="text-primary"><?= formatRupiah($totalAmount) ?></h3>
            </div>
        </div>
        
        <!-- Pekerjaan Card (Direct Cost Only) -->
        <?php if (!$isNonRab && !empty($pekerjaan)): ?>
        <div class="card border-info">
            <div class="card-body">
                <h6 class="header-title mb-2"><i class="mdi mdi-briefcase-outline"></i> Pekerjaan Terkait</h6>
                <ul class="list-unstyled mb-0">
                    <?php foreach ($pekerjaan as $pek): ?>
                    <li class="mb-1">
                        <code><?= sanitize($pek['code']) ?></code>
                        <?= sanitize($pek['name']) ?>
                        <br><small class="text-muted"><?= sanitize($pek['category_code']) ?>. <?= sanitize($pek['category_name']) ?></small>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
        <?php endif; ?>

        <!-- Request Attachments Card -->
        <?php if (!empty($requestAttachments)): ?>
        <div class="card border-secondary mb-3">
            <div class="card-body">
                <h6 class="header-title mb-3"><i class="mdi mdi-paperclip text-info"></i> Lampiran Nota Pengajuan (<?= count($requestAttachments) ?>)</h6>
                <div class="row g-2">
                    <?php foreach ($requestAttachments as $att): 
                        $isImg = in_array($att['file_type'], ['image/jpeg', 'image/png', 'image/jpg', 'image/webp']);
                        $fileUrl = $baseUrl . '/uploads/receipts/' . $att['filename'];
                        $fileSize = !empty($att['file_size']) ? (round($att['file_size'] / 1024, 1) . ' KB') : '';
                    ?>
                    <div class="col-12">
                        <div class="border rounded p-2 d-flex align-items-center bg-light">
                            <?php if ($isImg): ?>
                            <div class="me-2 position-relative" style="width: 48px; height: 48px; cursor: pointer;" onclick="openViewModal('<?= $fileUrl ?>', '<?= sanitize($att['original_name']) ?>', '<?= $fileSize ?>', true)">
                                <img src="<?= $fileUrl ?>" style="width: 48px; height: 48px; object-fit: cover;" class="rounded border" alt="<?= sanitize($att['original_name']) ?>">
                            </div>
                            <?php else: ?>
                            <div class="me-2 d-flex align-items-center justify-content-center rounded bg-soft-danger text-danger border border-danger" style="width: 48px; height: 48px; cursor: pointer;" onclick="openViewModal('<?= $fileUrl ?>', '<?= sanitize($att['original_name']) ?>', '<?= $fileSize ?>', false)">
                                <i class="mdi mdi-file-pdf-box fs-3"></i>
                            </div>
                            <?php endif; ?>
                            <div class="flex-grow-1 text-truncate">
                                <div class="fw-semibold text-dark text-truncate small" title="<?= sanitize($att['original_name']) ?>">
                                    <?= sanitize($att['original_name']) ?>
                                </div>
                                <div class="text-muted" style="font-size: 0.75rem;">
                                    <?php if ($fileSize): ?><span class="badge bg-light text-dark border me-1"><?= $fileSize ?></span><?php endif; ?>
                                    <span class="badge bg-soft-info text-info"><?= strtoupper(pathinfo($att['filename'], PATHINFO_EXTENSION)) ?></span>
                                </div>
                            </div>
                            <div class="ms-2">
                                <?php if ($isImg): ?>
                                <button type="button" class="btn btn-outline-primary btn-sm py-1 px-2" onclick="openViewModal('<?= $fileUrl ?>', '<?= sanitize($att['original_name']) ?>', '<?= $fileSize ?>', true)" title="Preview Gambar">
                                    <i class="mdi mdi-eye"></i>
                                </button>
                                <?php else: ?>
                                <a href="<?= $fileUrl ?>" target="_blank" class="btn btn-outline-danger btn-sm py-1 px-2" title="Buka PDF">
                                    <i class="mdi mdi-open-in-new"></i>
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
    
    <!-- Items List -->
    <div class="col-lg-8">
        <?php if (!empty($directItems)): ?>
        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="header-title mb-0"><i class="mdi mdi-calculator text-primary"></i> Daftar Item Biaya Langsung (RAP)</h5>
                    <?php if ($hasDetailDirect): ?>
                    <span class="badge <?= ($request['work_type'] ?? 'borongan') === 'harian' ? 'bg-warning text-dark' : 'bg-info' ?>">
                        Metode <?= ($request['work_type'] ?? 'borongan') === 'harian' ? 'Harian' : 'Borongan' ?>
                    </span>
                    <?php endif; ?>
                </div>
                <div class="table-responsive">
                    <?php if ($hasDetailDirect && ($request['work_type'] ?? 'borongan') === 'harian'): ?>
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr>
                                <th width="90">Kode</th>
                                <th>Uraian</th>
                                <th width="110" class="text-end">Vol. Pek.</th>
                                <th width="100" class="text-center">Jml Tenaga</th>
                                <th width="90" class="text-center">Durasi</th>
                                <th width="70" class="text-center">Satuan</th>
                                <th width="120" class="text-end">Tarif Satuan</th>
                                <th width="140" class="text-end">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($directItems as $item): ?>
                            <tr>
                                <td>
                                    <code><?= sanitize($item['item_code'] ?: ($item['code'] ?? '-')) ?></code>
                                    <?php if (!empty($item['code']) && !empty($item['item_code'])): ?>
                                    <br><span class="badge bg-soft-primary text-primary border border-primary-subtle" style="font-size:0.7rem;"><i class="mdi mdi-briefcase-outline"></i> <?= sanitize($item['code']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= sanitize($item['item_name']) ?></strong>
                                    <?php if (!empty($item['subcategory_name'])): ?>
                                    <div class="text-muted small mt-1" style="font-size: 0.75rem;"><i class="mdi mdi-arrow-right-bottom text-primary"></i> <?= sanitize($item['code'] ? $item['code'] . ' - ' : '') ?><?= sanitize($item['subcategory_name']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($item['notes']): ?>
                                    <small class="text-muted d-block mt-1"><?= sanitize($item['notes']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <?= formatVolume($item['work_volume']) ?> <?= sanitize($item['work_unit'] ?: "m'") ?>
                                </td>
                                <td class="text-center">
                                    <?= formatVolume($item['work_quantity']) ?> <small class="text-muted"><?= sanitize($item['work_quantity_unit'] ?: 'orang') ?></small>
                                </td>
                                <td class="text-center">
                                    <?php if (($item['item_type'] ?? '') === 'material'): ?>
                                    <span class="text-muted">-</span>
                                    <?php else: ?>
                                    <?= formatVolume($item['work_duration']) ?> <small class="text-muted"><?= sanitize($item['work_duration_unit'] ?: 'Hr') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-light text-dark border"><?= sanitize($item['unit'] ?: ($item['work_billing_unit'] ?: 'OH')) ?></span>
                                </td>
                                <td class="text-end"><?= formatRupiah($item['unit_price'], false) ?></td>
                                <td class="text-end"><strong><?= formatRupiah(getRequestItemTotal($item), false) ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="table-primary">
                                <td colspan="7" class="text-end"><strong>SUBTOTAL BIAYA LANGSUNG (RAP)</strong></td>
                                <td class="text-end"><strong><?= formatRupiah($subtotalDirect, false) ?></strong></td>
                            </tr>
                        </tfoot>
                    </table>
                    <?php else: ?>
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr>
                                <th width="105">Kode / Tipe</th>
                                <th>Uraian</th>
                                <th width="60">Satuan</th>
                                <th width="100" class="text-end">Volume</th>
                                <th width="130" class="text-end">Harga</th>
                                <th width="150" class="text-end">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $viewTypeBadges = [
                                'upah' => ['label' => 'Upah', 'cls' => 'bg-primary'],
                                'material' => ['label' => 'Material', 'cls' => 'bg-success'],
                                'alat' => ['label' => 'Alat', 'cls' => 'bg-warning text-dark'],
                            ];
                            foreach ($directItems as $item):
                                $hasCodeVal = !empty($item['item_code']) || !empty($item['code']);
                                $iTypeLow = strtolower(trim((string)($item['item_type'] ?? '')));
                                $tb = $viewTypeBadges[$iTypeLow] ?? null;
                            ?>
                            <tr>
                                <td>
                                    <?php if ($hasCodeVal): ?>
                                    <code><?= sanitize($item['item_code'] ?: ($item['code'] ?? '-')) ?></code>
                                    <?php if (!empty($item['code']) && !empty($item['item_code'])): ?>
                                     <br><span class="badge bg-soft-primary text-primary border border-primary-subtle" style="font-size:0.7rem;"><i class="mdi mdi-briefcase-outline"></i> <?= sanitize($item['code']) ?></span>
                                    <?php endif; ?>
                                    <?php elseif ($tb): ?>
                                    <span class="badge <?= $tb['cls'] ?>"><?= $tb['label'] ?></span>
                                    <?php else: ?>
                                    <code>-</code>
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
                                <td><?= sanitize($item['unit']) ?></td>
                                <td class="text-end"><?= formatVolume(getRequestItemEffectiveQty($item)) ?></td>
                                <td class="text-end"><?= formatRupiah($item['unit_price'], false) ?></td>
                                <td class="text-end"><strong><?= formatRupiah(getRequestItemTotal($item), false) ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="table-primary">
                                <td colspan="5" class="text-end"><strong>SUBTOTAL BIAYA LANGSUNG (RAP)</strong></td>
                                <td class="text-end"><strong><?= formatRupiah($subtotalDirect, false) ?></strong></td>
                            </tr>
                        </tfoot>
                    </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($nonRabItems)): ?>
        <div class="card mb-3">
            <div class="card-body">
                <h5 class="header-title mb-3" style="color: #6f42c1;"><i class="mdi mdi-receipt"></i> Daftar Item Biaya Non-RAB</h5>
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr>
                                <th width="40" class="text-center">No</th>
                                <th>Nama Biaya / Uraian</th>
                                <th width="60">Satuan</th>
                                <th width="90" class="text-end">Volume</th>
                                <th width="130" class="text-end">Harga Satuan</th>
                                <th width="140" class="text-end">Jumlah</th>
                                <th width="80" class="text-center">Nota</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $no = 1;
                            foreach ($nonRabItems as $item): 
                                $subtotal = getRequestItemTotal($item);
                            ?>
                            <tr>
                                <td class="text-center"><?= $no++ ?></td>
                                <td>
                                    <strong><?= sanitize($item['item_name']) ?></strong>
                                    <?php if ($item['notes']): ?>
                                    <small class="text-muted d-block mt-1"><?= sanitize($item['notes']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= sanitize($item['unit'] ?: 'ls') ?></td>
                                <td class="text-end"><?= formatVolume(getRequestItemEffectiveQty($item)) ?></td>
                                <td class="text-end"><?= formatRupiah($item['unit_price'], false) ?></td>
                                <td class="text-end"><strong><?= formatRupiah($subtotal, false) ?></strong></td>
                                <td class="text-center">
                                    <?php if (!empty($item['receipt_file'])): 
                                        $fileUrl = $baseUrl . '/uploads/receipts/' . $item['receipt_file'];
                                        $ext = strtolower(pathinfo($item['receipt_file'], PATHINFO_EXTENSION));
                                    ?>
                                        <?php if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])): ?>
                                        <a href="<?= $fileUrl ?>" target="_blank" class="btn btn-sm btn-outline-primary py-0 px-2" title="Lihat Foto Nota">
                                            <i class="mdi mdi-image"></i>
                                        </a>
                                        <?php else: ?>
                                        <a href="<?= $fileUrl ?>" target="_blank" class="btn btn-sm btn-outline-danger py-0 px-2" title="Lihat Dokumen Nota">
                                            <i class="mdi mdi-file-pdf-box"></i>
                                        </a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="table-primary">
                                <td colspan="5" class="text-end"><strong>SUBTOTAL BIAYA NON-RAB</strong></td>
                                <td class="text-end"><strong><?= formatRupiah($subtotalNonRab, false) ?></strong></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($directItems) && !empty($nonRabItems)): ?>
        <div class="card bg-light border-primary mb-3">
            <div class="card-body py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <span class="text-muted me-3">Subtotal RAP: <strong><?= formatRupiah($subtotalDirect) ?></strong></span>
                    <span class="text-muted">Subtotal Non-RAB: <strong><?= formatRupiah($subtotalNonRab) ?></strong></span>
                </div>
                <div>
                    <span class="fs-6 text-muted me-2">Grand Total Pengajuan:</span>
                    <span class="fs-5 fw-bold text-primary font-monospace"><?= formatRupiah($totalAmount) ?></span>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($request['status'] === 'approved'): ?>
<!-- Actualization Section -->
<div class="row mt-3">
    <div class="col-12">
        <?php if (!$hasAnyDirect): ?>
        <div class="card border-purple" style="border-color: #6f42c1;">
            <div class="card-header text-white py-2" style="background-color: #6f42c1;">
                <h6 class="mb-0"><i class="mdi mdi-check-decagram"></i> Realisasi Biaya Lain-Lain</h6>
            </div>
            <div class="card-body">
                <p class="mb-1">Pengajuan Biaya Lain-Lain ini telah <strong>Disetujui</strong> dan nilai sebesar <strong><?= formatRupiah($totalAmount) ?></strong> telah tercatat pada <strong>Realisasi Biaya Proyek</strong>.</p>
                <small class="text-muted">Biaya Lain-Lain / Non-RAB tidak melalui proses potongan sisa anggaran upah/material/alat (FIFO) maupun weekly progress RAB.</small>
            </div>
        </div>
        <?php elseif ($actualData): ?>
        <div class="card border-success">
            <div class="card-header bg-success text-white py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0"><i class="mdi mdi-clipboard-check"></i> Laporan Aktual</h6>
                <a href="<?= $baseUrl ?>/pages/requests/actualization.php?id=<?= $requestId ?>&return_url=<?= urlencode($returnUrl) ?>" class="btn btn-sm btn-light py-0">
                    <i class="mdi mdi-pencil"></i> Edit
                </a>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm mb-3">
                        <thead class="table-light">
                            <tr>
                                <th>Kategori</th>
                                <th class="text-end">Pengajuan</th>
                                <th class="text-end">Sisa Anggaran</th>
                                <th class="text-end">Aktual</th>
                                <th>Catatan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><span class="badge bg-primary">Upah</span></td>
                                <td class="text-end"><?= formatRupiah($catTotals['upah']) ?></td>
                                <td class="text-end text-danger"><?= formatRupiah($actualData['remaining_upah']) ?></td>
                                <td class="text-end text-success"><strong><?= formatRupiah($catTotals['upah'] - $actualData['remaining_upah']) ?></strong></td>
                                <td><small><?= sanitize($actualData['notes_upah'] ?: '-') ?></small></td>
                            </tr>
                            <tr>
                                <td><span class="badge bg-success">Material</span></td>
                                <td class="text-end"><?= formatRupiah($catTotals['material']) ?></td>
                                <td class="text-end text-danger"><?= formatRupiah($actualData['remaining_material']) ?></td>
                                <td class="text-end text-success"><strong><?= formatRupiah($catTotals['material'] - $actualData['remaining_material']) ?></strong></td>
                                <td><small><?= sanitize($actualData['notes_material'] ?: '-') ?></small></td>
                            </tr>
                            <tr>
                                <td><span class="badge bg-warning text-dark">Alat</span></td>
                                <td class="text-end"><?= formatRupiah($catTotals['alat']) ?></td>
                                <td class="text-end text-danger"><?= formatRupiah($actualData['remaining_alat']) ?></td>
                                <td class="text-end text-success"><strong><?= formatRupiah($catTotals['alat'] - $actualData['remaining_alat']) ?></strong></td>
                                <td><small><?= sanitize($actualData['notes_alat'] ?: '-') ?></small></td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <?php 
                            $totalRemaining = floatval($actualData['remaining_upah']) + floatval($actualData['remaining_material']) + floatval($actualData['remaining_alat']);
                            $directCatSum = $catTotals['upah'] + $catTotals['material'] + $catTotals['alat'];
                            $totalAktual = max(0, $directCatSum - $totalRemaining);
                            ?>
                            <tr class="table-dark">
                                <th>TOTAL DIRECT COST</th>
                                <th class="text-end"><?= formatRupiah($directCatSum) ?></th>
                                <th class="text-end text-danger"><?= formatRupiah($totalRemaining) ?></th>
                                <th class="text-end text-success"><?= formatRupiah($totalAktual) ?></th>
                                <th></th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                
                <?php if (!empty($actualAttachments)): ?>
                <h6 class="mt-3 mb-2"><i class="mdi mdi-camera text-info"></i> Lampiran Nota / Bukti Transaksi Aktual (<?= count($actualAttachments) ?>)</h6>
                <div class="row g-2">
                    <?php foreach ($actualAttachments as $att): 
                        $isImg = in_array($att['file_type'], ['image/jpeg', 'image/png', 'image/jpg', 'image/webp']);
                        $fileUrl = $baseUrl . '/uploads/actuals/' . $att['filename'];
                        $fileSize = !empty($att['file_size']) ? (round($att['file_size'] / 1024, 1) . ' KB') : '';
                    ?>
                    <div class="col-md-6 col-lg-4">
                        <div class="border rounded p-2 d-flex align-items-center bg-light">
                            <?php if ($isImg): ?>
                            <div class="me-2 position-relative" style="width: 48px; height: 48px; cursor: pointer;" onclick="openViewModal('<?= $fileUrl ?>', '<?= sanitize($att['original_name']) ?>', '<?= $fileSize ?>', true)">
                                <img src="<?= $fileUrl ?>" style="width: 48px; height: 48px; object-fit: cover;" class="rounded border" alt="<?= sanitize($att['original_name']) ?>">
                            </div>
                            <?php else: ?>
                            <div class="me-2 d-flex align-items-center justify-content-center rounded bg-soft-danger text-danger border border-danger" style="width: 48px; height: 48px; cursor: pointer;" onclick="openViewModal('<?= $fileUrl ?>', '<?= sanitize($att['original_name']) ?>', '<?= $fileSize ?>', false)">
                                <i class="mdi mdi-file-pdf-box fs-3"></i>
                            </div>
                            <?php endif; ?>
                            <div class="flex-grow-1 overflow-hidden">
                                <div class="text-truncate fw-semibold small" title="<?= sanitize($att['original_name']) ?>">
                                    <?= sanitize($att['original_name']) ?>
                                </div>
                                <span class="text-muted" style="font-size: 0.75rem;"><?= $fileSize ?></span>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-primary ms-2 py-0 px-2" onclick="openViewModal('<?= $fileUrl ?>', '<?= sanitize($att['original_name']) ?>', '<?= $fileSize ?>', <?= $isImg ? 'true' : 'false' ?>)" title="Lihat">
                                <i class="mdi mdi-eye"></i>
                            </button>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                
                <div class="mt-2">
                    <small class="text-muted">Diaktualisasi oleh: <?= sanitize($actualData['created_by_name']) ?> pada <?= formatDateTime($actualData['created_at'], true) ?></small>
                </div>
            </div>
        </div>
        <?php else: ?>
        <div class="card border-warning">
            <div class="card-body py-3 text-center">
                <i class="mdi mdi-alert-circle-outline text-warning" style="font-size: 2rem;"></i>
                <p class="mt-2 mb-2">Pengajuan ini belum memiliki laporan aktual.</p>
                <a href="<?= $baseUrl ?>/pages/requests/actualization.php?id=<?= $requestId ?>&return_url=<?= urlencode($returnUrl) ?>" class="btn btn-success btn-sm">
                    <i class="mdi mdi-pencil-box-outline"></i> Buat Laporan Aktual
                </a>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<!-- Modal Preview Lampiran -->
<div class="modal fade" id="viewAttachmentModal" tabindex="-1" aria-labelledby="viewAttachmentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white py-2">
                <h5 class="modal-title fs-6 d-flex align-items-center" id="viewAttachmentModalLabel">
                    <i class="mdi mdi-eye me-2"></i> <span id="viewModalFileName">Preview Dokumen</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center p-3 bg-light" style="min-height: 250px; display: flex; align-items: center; justify-content: center;">
                <div id="viewModalContent" class="w-100"></div>
            </div>
            <div class="modal-footer py-2 d-flex justify-content-between">
                <span class="text-muted small" id="viewModalFileSize"></span>
                <div>
                    <a href="#" id="viewModalOpenNewTab" target="_blank" class="btn btn-outline-primary btn-sm me-1">
                        <i class="mdi mdi-open-in-new"></i> Buka Ukuran Penuh
                    </a>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function openViewModal(fileUrl, fileName, fileSize, isImage) {
    document.getElementById('viewModalFileName').textContent = fileName;
    document.getElementById('viewModalFileSize').textContent = fileSize ? ('Ukuran: ' + fileSize) : '';
    document.getElementById('viewModalOpenNewTab').href = fileUrl;
    
    var container = document.getElementById('viewModalContent');
    if (isImage) {
        container.innerHTML = '<img src="' + fileUrl + '" class="img-fluid rounded shadow-sm" style="max-height: 70vh; object-fit: contain;" alt="' + fileName + '">';
    } else {
        container.innerHTML = '<div class="py-4 text-center">' +
            '<i class="mdi mdi-file-pdf-box text-danger" style="font-size: 5rem;"></i>' +
            '<h5 class="mt-3">' + fileName + '</h5>' +
            '<a href="' + fileUrl + '" target="_blank" class="btn btn-danger btn-sm mt-2">' +
            '<i class="mdi mdi-open-in-new"></i> Buka Dokumen PDF di Tab Baru</a></div>';
    }
    
    var modal = new bootstrap.Modal(document.getElementById('viewAttachmentModal'));
    modal.show();
}

function confirmDeleteRequest(reqId, reqNumber) {
    confirmDelete(function() {
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = 'view_request.php?id=' + reqId;
        
        var actInput = document.createElement('input');
        actInput.type = 'hidden';
        actInput.name = 'action';
        actInput.value = 'delete_request';
        form.appendChild(actInput);

        var csrfInput = document.createElement('input');
        csrfInput.type = 'hidden';
        csrfInput.name = 'csrf_token';
        csrfInput.value = '<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8') ?>';
        form.appendChild(csrfInput);
        
        document.body.appendChild(form);
        form.submit();
    }, {
        title: 'Hapus Pengajuan Dana',
        message: 'Apakah Anda yakin ingin menghapus pengajuan <strong>' + (reqNumber || ('REQ-' + reqId)) + '</strong>?<br><small class="text-danger">Seluruh rincian item, data aktual, dan lampiran terkait akan ikut terhapus permanen.</small>',
        buttonText: 'Ya, Hapus Pengajuan',
        buttonClass: 'btn-danger'
    });
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
