<?php
/**
 * Tab Actualization POST & AJAX Handlers
 * PCC - Project Cost Control System
 *
 * Delegates actualization persistence to unified saveActualizationTransaction()
 * (CSRF, Unified Lock Order, Direct-Only Upper Bounds, Active FIFO Ledger Lower Bounds,
 * finfo MIME validation, and allocation cache invalidation).
 */

if (!isset($projectId) || !$projectId) {
    $projectId = intval($_POST['project_id'] ?? $_GET['id'] ?? 0);
}

if (!$projectId) {
    return;
}

requireLogin();

if (!canAccessProject($projectId)) {
    if (isAjaxRequest()) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki akses ke proyek ini.']);
        exit;
    }
    setFlash('error', 'Anda tidak memiliki akses ke proyek ini.');
    header("Location: view.php?id={$projectId}&tab=actualization");
    exit;
}

// 1. AJAX GET: Retrieve actualization data for modal
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_actualization_data') {
    header('Content-Type: application/json');
    $reqId = intval($_GET['request_id'] ?? 0);

    if (!$reqId) {
        echo json_encode(['success' => false, 'message' => 'ID pengajuan tidak valid.']);
        exit;
    }

    $request = dbGetRow("
        SELECT req.*, p.name as project_name, u.full_name as created_by_name
        FROM requests req
        LEFT JOIN projects p ON req.project_id = p.id
        LEFT JOIN users u ON req.created_by = u.id
        WHERE req.id = ? AND req.project_id = ? AND req.status = 'approved'
    ", [$reqId, $projectId]);

    if (!$request) {
        echo json_encode(['success' => false, 'message' => 'Pengajuan tidak ditemukan atau belum disetujui.']);
        exit;
    }

    // Permission check: creator or approver/admin
    $canEdit = (hasPermission('requests.approve') || hasPermission('projects.edit') || $request['created_by'] == getCurrentUserId());

    // Authoritative Direct Cost totals per component (strictly excludes Non-RAB!)
    $directNeed = computeRequestDirectNeedCents(getDB(), intval($projectId), $reqId, (string)($request['request_type'] ?? 'rab'));
    $totalUpah = round(($directNeed['need_cents']['upah'] ?? 0) / 100, 2);
    $totalMaterial = round(($directNeed['need_cents']['material'] ?? 0) / 100, 2);
    $totalAlat = round(($directNeed['need_cents']['alat'] ?? 0) / 100, 2);

    // Existing actualization
    $existingActual = dbGetRow("SELECT * FROM request_actuals WHERE request_id = ?", [$reqId]);
    $stagedAttachments = [];

    if ($existingActual) {
        $existingAttachments = dbGetAll("
            SELECT * FROM request_actual_attachments 
            WHERE request_actual_id = ? 
            ORDER BY created_at ASC
        ", [$existingActual['id']]);

        $baseUrl = getBaseUrl();
        foreach ($existingAttachments as $att) {
            $ext = strtolower(pathinfo($att['original_name'] ?: $att['filename'], PATHINFO_EXTENSION));
            $nameWithoutExt = pathinfo($att['original_name'] ?: $att['filename'], PATHINFO_FILENAME);
            $isImg = in_array($att['file_type'], ['image/jpeg', 'image/png', 'image/jpg', 'image/webp']) || in_array($ext, ['jpg', 'jpeg', 'png', 'webp']);
            $isPdf = $att['file_type'] === 'application/pdf' || $ext === 'pdf';

            $stagedAttachments[] = [
                'id' => 'existing_' . $att['id'],
                'attachment_id' => intval($att['id']),
                'filename' => $att['filename'],
                'customName' => $nameWithoutExt,
                'originalName' => $att['original_name'] ?: $att['filename'],
                'extension' => $ext,
                'fileType' => $att['file_type'],
                'fileSize' => intval($att['file_size']),
                'fileSizeFormatted' => !empty($att['file_size']) ? (round($att['file_size'] / 1024, 1) . ' KB') : '',
                'isImage' => $isImg,
                'isPdf' => $isPdf,
                'previewUrl' => $baseUrl . '/uploads/actuals/' . $att['filename'],
                'isExisting' => true
            ];
        }
    }

    echo json_encode([
        'success' => true,
        'can_edit' => $canEdit,
        'request' => [
            'id' => $request['id'],
            'request_number' => $request['request_number'],
            'request_type' => $request['request_type'],
            'target_week' => $request['target_week'] ?? $request['week_number'],
            'created_by_name' => $request['created_by_name'],
            'description' => $request['description']
        ],
        'totals' => [
            'upah' => $totalUpah,
            'material' => $totalMaterial,
            'alat' => $totalAlat,
            'grand_total' => $totalUpah + $totalMaterial + $totalAlat
        ],
        'actual' => $existingActual ?: null,
        'attachments' => $stagedAttachments
    ]);
    exit;
}

// 2. AJAX POST: Delete single attachment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_actual_attachment_tab') {
    header('Content-Type: application/json');
    requireCsrfToken(true);

    $attId = intval($_POST['attachment_id'] ?? 0);
    $reqId = intval($_POST['request_id'] ?? 0);

    if (!$attId || !$reqId) {
        echo json_encode(['success' => false, 'message' => 'Parameter tidak lengkap.']);
        exit;
    }

    $request = dbGetRow("SELECT * FROM requests WHERE id = ? AND project_id = ? AND status = 'approved'", [$reqId, $projectId]);
    if (!$request) {
        echo json_encode(['success' => false, 'message' => 'Pengajuan tidak valid.']);
        exit;
    }

    if (!hasPermission('requests.approve') && !hasPermission('projects.edit') && $request['created_by'] != getCurrentUserId()) {
        echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki hak akses untuk menghapus lampiran.']);
        exit;
    }

    $existingActual = dbGetRow("SELECT * FROM request_actuals WHERE request_id = ?", [$reqId]);
    if ($existingActual) {
        $att = dbGetRow("SELECT * FROM request_actual_attachments WHERE id = ? AND request_actual_id = ?", [$attId, $existingActual['id']]);
        if ($att) {
            $actualDir = __DIR__ . '/../../../uploads/actuals/';
            safeUnlinkUploadFile($actualDir . $att['filename'], [$actualDir]);
            dbExecute("DELETE FROM request_actual_attachments WHERE id = ?", [$attId]);
            echo json_encode(['success' => true]);
            exit;
        }
    }

    echo json_encode(['success' => false, 'message' => 'Lampiran tidak ditemukan.']);
    exit;
}

// 3. POST: Save Actualization Report (Form / AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_actualization_tab') {
    $isAjax = isAjaxRequest();
    if ($isAjax) {
        header('Content-Type: application/json');
    }
    requireCsrfToken($isAjax);

    $reqId = intval($_POST['request_id'] ?? 0);
    if (!$reqId) {
        $msg = 'ID pengajuan tidak valid.';
        if ($isAjax) {
            echo json_encode(['success' => false, 'message' => $msg]);
            exit;
        }
        setFlash('error', $msg);
        header("Location: view.php?id={$projectId}&tab=actualization");
        exit;
    }

    $request = dbGetRow("
        SELECT req.* FROM requests req 
        WHERE req.id = ? AND req.project_id = ? AND req.status = 'approved'
    ", [$reqId, $projectId]);

    if (!$request) {
        $msg = 'Pengajuan tidak ditemukan pada proyek ini atau belum disetujui.';
        if ($isAjax) {
            echo json_encode(['success' => false, 'message' => $msg]);
            exit;
        }
        setFlash('error', $msg);
        header("Location: view.php?id={$projectId}&tab=actualization");
        exit;
    }

    if (!hasPermission('requests.approve') && !hasPermission('projects.edit') && $request['created_by'] != getCurrentUserId()) {
        $msg = 'Anda tidak memiliki hak akses untuk mengisi laporan aktual ini.';
        if ($isAjax) {
            echo json_encode(['success' => false, 'message' => $msg]);
            exit;
        }
        setFlash('error', $msg);
        header("Location: view.php?id={$projectId}&tab=actualization");
        exit;
    }

    $res = saveActualizationTransaction(
        $reqId,
        [
            'expected_project_id' => $projectId,
            'remaining_upah' => $_POST['remaining_upah'] ?? 0,
            'remaining_material' => $_POST['remaining_material'] ?? 0,
            'remaining_alat' => $_POST['remaining_alat'] ?? 0,
            'notes_upah' => $_POST['notes_upah'] ?? '',
            'notes_material' => $_POST['notes_material'] ?? '',
            'notes_alat' => $_POST['notes_alat'] ?? '',
            'deleted_attachment_ids' => $_POST['delete_attachments'] ?? [],
            'existing_attachments' => $_POST['existing_attachments'] ?? [],
            'attachment_custom_names' => $_POST['attachment_names'] ?? [],
        ],
        $_FILES['attachments'] ?? null,
        (int)getCurrentUserId()
    );

    if (!empty($res['success'])) {
        $okMsg = 'Laporan aktualisasi pengajuan ' . sanitize($request['request_number']) . ' berhasil disimpan!';
        if ($isAjax) {
            echo json_encode(['success' => true, 'message' => $okMsg]);
            exit;
        }
        setFlash('success', $okMsg);
        header("Location: view.php?id={$projectId}&tab=actualization");
        exit;
    }

    $errMsg = $res['message'] ?? 'Gagal menyimpan laporan aktual.';
    if ($isAjax) {
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlash('error', 'Gagal menyimpan laporan aktual: ' . $errMsg);
    header("Location: view.php?id={$projectId}&tab=actualization");
    exit;
}
