<?php
/**
 * Tab Approval POST Handlers
 * PCC - Project Cost Control System
 *
 * Delegates all approval / PM-approval / rejection logic to unified
 * processRequestApproval() in includes/request_service.php (Strict Same-Component FIFO,
 * Unified Multi-Request Lock Order, CSRF protection).
 */

if (!isset($projectId) || !$projectId) {
    $projectId = intval($_POST['project_id'] ?? $_GET['id'] ?? 0);
}

if (!$projectId) {
    return;
}

// Security: Require Login, CSRF, Permission & Project Access
requireLogin();
requireCsrfToken();

if (!hasPermission('requests.approve')) {
    setFlash('error', 'Anda tidak memiliki hak akses untuk menyetujui pengajuan.');
    header("Location: view.php?id={$projectId}&tab=approval");
    exit;
}

if (!canAccessProject($projectId)) {
    setFlash('error', 'Anda tidak memiliki akses ke proyek ini.');
    header("Location: view.php?id={$projectId}&tab=approval");
    exit;
}

$action = $_POST['action'] ?? '';
$reqId = intval($_POST['request_id'] ?? 0);
$notes = trim($_POST['notes'] ?? '');
$targetWeek = isset($_POST['target_week']) && $_POST['target_week'] !== '' ? intval($_POST['target_week']) : null;

if (!$reqId) {
    setFlash('error', 'ID pengajuan tidak valid.');
    header("Location: view.php?id={$projectId}&tab=approval");
    exit;
}

$isAdmin = hasPermission('projects.edit');
$svcAction = null;
if ($action === 'approve_request_tab') {
    $svcAction = $isAdmin ? 'approve' : 'pm_approve';
} elseif ($action === 'reject_request_tab') {
    $svcAction = 'reject';
}

if ($svcAction === null) {
    setFlash('error', 'Aksi approval tidak valid.');
    header("Location: view.php?id={$projectId}&tab=approval");
    exit;
}

$result = processRequestApproval($reqId, $svcAction, (int)getCurrentUserId(), [
    'notes' => $notes,
    'expected_project_id' => $projectId,
    'target_week' => $targetWeek,
]);

if (!empty($result['success'])) {
    setFlash('success', $result['message']);
    header("Location: view.php?id={$projectId}&tab=approval");
    exit;
}

setFlash('error', $result['message'] ?? 'Terjadi kesalahan saat memproses approval.');
header("Location: view.php?id={$projectId}&tab=approval&req_id={$reqId}");
exit;
