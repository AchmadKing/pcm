<?php
/**
 * Request Transactional Services Module
 * PCC / PCM — Quick Request & Detail (RAP) Dual-Mode Integration (V3.1)
 *
 * Exclusive Responsibilities (ALL financial write operations use unified lock order):
 *   Lock Order:
 *     1. projects                : WHERE id = :project_id FOR UPDATE
 *     2. requests                : WHERE id IN (...) ORDER BY id ASC FOR UPDATE
 *     3. rab_subcategories       : WHERE id IN (...) ORDER BY id ASC FOR UPDATE (Harian submit only)
 *     4. request_actuals         : WHERE ... ORDER BY id ASC FOR UPDATE (single table, NO JOIN)
 *     5. request_fifo_deductions : WHERE ... ORDER BY id ASC FOR UPDATE (single table, NO JOIN)
 *
 * Functions:
 *   - validateQuickRequestItems()
 *   - validateAndStoreRequestAttachments()
 *   - createRequestTransaction()
 *   - computeRequestFifoProjection()
 *   - processRequestApproval()
 *   - reverseFifoDeductionsForRequest()
 *   - cancelRequestApproval()
 *   - saveActualizationTransaction()
 *   - deleteRequestTransaction()
 *   - recordFinancialAnomaly()
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/allocation_engine.php';

/**
 * Thrown when FIFO reversal cannot satisfy exact conservation (consumed_c < sum_deducted_c).
 * Caller MUST roll back the entire transaction and call recordFinancialAnomaly() AFTER rollback.
 */
class FifoReversalConservationException extends RuntimeException {
    /** @var array */
    public $anomalyPayload;

    public function __construct(string $message, array $anomalyPayload = []) {
        parent::__construct($message);
        $this->anomalyPayload = $anomalyPayload;
    }
}

// =============================================================================
// 1. ANOMALY PERSISTENCE & SAFE FILE UTILITIES
// =============================================================================

/**
 * Persist a financial anomaly OUTSIDE any rolled-back transaction (fresh PDO connection)
 * and write a structured log entry to PHP error_log for manual admin audit.
 *
 * @param array $data Keys: project_id, request_id, source_actual_id, anomaly_type, component,
 *                    expected_amount, actual_amount, details, actor_user_id
 * @return void
 */
function recordFinancialAnomaly(array $data): void {
    $logPayload = [
        'timestamp' => date('c'),
        'anomaly_type' => (string)($data['anomaly_type'] ?? 'unknown_anomaly'),
        'project_id' => isset($data['project_id']) ? (int)$data['project_id'] : null,
        'request_id' => isset($data['request_id']) ? (int)$data['request_id'] : null,
        'source_actual_id' => isset($data['source_actual_id']) ? (int)$data['source_actual_id'] : null,
        'component' => isset($data['component']) ? (string)$data['component'] : null,
        'expected_amount' => isset($data['expected_amount']) ? round((float)$data['expected_amount'], 2) : null,
        'actual_amount' => isset($data['actual_amount']) ? round((float)$data['actual_amount'], 2) : null,
        'actor_user_id' => isset($data['actor_user_id']) ? (int)$data['actor_user_id'] : null,
        'details' => $data['details'] ?? [],
    ];
    error_log('[PCM_FINANCIAL_ANOMALY] ' . json_encode($logPayload, JSON_UNESCAPED_UNICODE));

    try {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $logPdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $stmt = $logPdo->prepare("
            INSERT INTO financial_anomaly_logs (
                project_id, request_id, source_actual_id, anomaly_type, component,
                expected_amount, actual_amount, details_json, audit_status, actor_user_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open', ?)
        ");
        $stmt->execute([
            $logPayload['project_id'],
            $logPayload['request_id'],
            $logPayload['source_actual_id'],
            $logPayload['anomaly_type'],
            $logPayload['component'],
            $logPayload['expected_amount'],
            $logPayload['actual_amount'],
            json_encode($logPayload['details'], JSON_UNESCAPED_UNICODE),
            $logPayload['actor_user_id'],
        ]);
    } catch (Throwable $e) {
        error_log('[PCM_FINANCIAL_ANOMALY_DB_ERROR] ' . $e->getMessage());
    }
}

/**
 * Safely delete a file ONLY if its realpath resides strictly inside one of the whitelisted upload roots.
 */
function safeUnlinkUploadFile(string $filepath, array $allowedRoots): bool {
    if ($filepath === '' || !file_exists($filepath)) {
        return false;
    }
    $realTarget = realpath($filepath);
    if ($realTarget === false) {
        return false;
    }
    $normTarget = str_replace('\\', '/', $realTarget);
    foreach ($allowedRoots as $root) {
        $realRoot = realpath($root);
        if ($realRoot === false) continue;
        $normRoot = rtrim(str_replace('\\', '/', $realRoot), '/') . '/';
        if (stripos($normTarget, $normRoot) === 0) {
            return @unlink($realTarget);
        }
    }
    return false;
}

/**
 * Normalize PHP $_FILES array (single or multi-file) into a clean list of file descriptors.
 */
function normalizeUploadedFilesArray(?array $filesInput): array {
    if (empty($filesInput) || !isset($filesInput['name'])) {
        return [];
    }
    $normalized = [];
    if (is_array($filesInput['name'])) {
        $count = count($filesInput['name']);
        for ($i = 0; $i < $count; $i++) {
            if (($filesInput['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $normalized[] = [
                'name' => (string)($filesInput['name'][$i] ?? ''),
                'tmp_name' => (string)($filesInput['tmp_name'][$i] ?? ''),
                'error' => (int)($filesInput['error'][$i] ?? UPLOAD_ERR_NO_FILE),
                'size' => (int)($filesInput['size'][$i] ?? 0),
                'index' => $i,
            ];
        }
    } else {
        if (($filesInput['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $normalized[] = [
                'name' => (string)($filesInput['name'] ?? ''),
                'tmp_name' => (string)($filesInput['tmp_name'] ?? ''),
                'error' => (int)($filesInput['error'] ?? UPLOAD_ERR_NO_FILE),
                'size' => (int)($filesInput['size'] ?? 0),
                'index' => 0,
            ];
        }
    }
    return $normalized;
}

/**
 * Validate and store uploaded receipt/actualization files with server-side finfo MIME + magic-byte checks.
 *
 * Limits (Section 13.2):
 *   - Max 20 files, max 5 MB per file, max 30 MB total
 *   - Whitelist extensions: jpg, jpeg, png, webp, pdf
 *   - Strict MIME check via finfo(FILEINFO_MIME_TYPE) + getimagesize() / `%PDF-` signature
 *
 * @param array $filesInput Raw $_FILES['receipt_files'] or pre-normalized array
 * @param int $ownerId Request ID or Request Actual ID
 * @param string $uploadSubdir 'receipts' or 'actuals'
 * @param string $prefix 'req' or 'act'
 * @param array $customNames Optional array of custom names indexed by file position
 * @param bool $allowNonUploadedForTest If true (CLI test mode), permits rename/copy of local temp file
 * @return array ['stored' => [...], 'created_paths' => [...]]
 * @throws RuntimeException on validation failure (cleans up already-moved files automatically)
 */
function validateAndStoreRequestAttachments(
    ?array $filesInput,
    int $ownerId,
    string $uploadSubdir = 'receipts',
    string $prefix = 'req',
    array $customNames = [],
    bool $allowNonUploadedForTest = false
): array {
    $fileList = (isset($filesInput['name'])) ? normalizeUploadedFilesArray($filesInput) : ($filesInput ?? []);
    if (empty($fileList)) {
        return ['stored' => [], 'created_paths' => []];
    }

    $maxFiles = 20;
    $maxPerFile = 5 * 1024 * 1024;
    $maxTotal = 30 * 1024 * 1024;
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
    $allowedMimesByExt = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
    ];

    if (count($fileList) > $maxFiles) {
        throw new RuntimeException("Jumlah lampiran melebihi batas maksimal ({$maxFiles} file).");
    }

    $uploadDir = __DIR__ . '/../uploads/' . $uploadSubdir . '/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $totalSize = 0;
    $validated = [];
    $finfo = function_exists('finfo_open') ? @finfo_open(FILEINFO_MIME_TYPE) : false;

    try {
        foreach ($fileList as $pos => $f) {
            $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            if ($err !== UPLOAD_ERR_OK) {
                throw new RuntimeException("Gagal mengunggah file '" . basename((string)$f['name']) . "' (kode error {$err}).");
            }
            $tmpName = (string)($f['tmp_name'] ?? '');
            if ($tmpName === '' || !file_exists($tmpName)) {
                throw new RuntimeException("File sementara upload tidak ditemukan.");
            }
            if (!$allowNonUploadedForTest && !is_uploaded_file($tmpName)) {
                throw new RuntimeException("Sumber upload file tidak valid.");
            }

            $size = (int)filesize($tmpName);
            if ($size <= 0 || $size > $maxPerFile) {
                throw new RuntimeException("Ukuran file '" . basename((string)$f['name']) . "' tidak valid atau melebihi 5 MB.");
            }
            $totalSize += $size;
            if ($totalSize > $maxTotal) {
                throw new RuntimeException("Total ukuran seluruh lampiran melebihi batas 30 MB.");
            }

            $rawName = basename((string)($f['name'] ?? 'file'));
            $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExts, true)) {
                throw new RuntimeException("Ekstensi file '{$ext}' tidak diizinkan. Gunakan JPG, PNG, WEBP, atau PDF.");
            }

            // Server-side MIME check via finfo (NEVER trust client $_FILES['type'])
            $detectedMime = $finfo ? (string)@finfo_file($finfo, $tmpName) : '';
            if ($detectedMime === '' || !in_array($detectedMime, $allowedMimesByExt[$ext], true)) {
                throw new RuntimeException("Isi file '{$rawName}' tidak sesuai tipe {$ext} yang diizinkan (terdeteksi: {$detectedMime}).");
            }

            // Magic-byte / structural cross-check
            if ($ext === 'pdf') {
                $fh = @fopen($tmpName, 'rb');
                $header = $fh ? fread($fh, 5) : '';
                if ($fh) fclose($fh);
                if ($header !== '%PDF-') {
                    throw new RuntimeException("File PDF '{$rawName}' rusak atau bukan dokumen PDF yang valid.");
                }
            } else {
                $imgInfo = @getimagesize($tmpName);
                if ($imgInfo === false) {
                    throw new RuntimeException("File gambar '{$rawName}' rusak atau tidak valid.");
                }
            }

            // Sanitize original_name
            $customBase = isset($customNames[$pos]) ? trim((string)$customNames[$pos]) : '';
            if ($customBase !== '') {
                $safeBase = preg_replace('/[^\p{L}\p{N}\s._-]/u', '', basename($customBase));
                $safeBase = trim((string)$safeBase);
                $displayOrigName = ($safeBase !== '' ? $safeBase : 'lampiran') . '.' . $ext;
            } else {
                $safeRaw = preg_replace('/[^\p{L}\p{N}\s._-]/u', '', $rawName);
                $displayOrigName = $safeRaw !== '' ? $safeRaw : ('lampiran.' . $ext);
            }
            if (mb_strlen($displayOrigName, 'UTF-8') > 200) {
                $displayOrigName = mb_substr($displayOrigName, 0, 190, 'UTF-8') . '.' . $ext;
            }

            $validated[] = [
                'tmp_name' => $tmpName,
                'ext' => $ext,
                'mime' => $detectedMime,
                'size' => $size,
                'original_name' => $displayOrigName,
            ];
        }
    } finally {
        if ($finfo) {
            @finfo_close($finfo);
        }
    }

    $stored = [];
    $createdPaths = [];
    $ts = time();

    try {
        foreach ($validated as $idx => $v) {
            $rand = bin2hex(random_bytes(4));
            $newFilename = "{$prefix}_{$ownerId}_{$ts}_{$idx}_{$rand}.{$v['ext']}";
            $destPath = $uploadDir . $newFilename;

            $moved = $allowNonUploadedForTest
                ? @copy($v['tmp_name'], $destPath)
                : @move_uploaded_file($v['tmp_name'], $destPath);

            if (!$moved) {
                throw new RuntimeException("Gagal menyimpan file lampiran '{$v['original_name']}' ke server.");
            }
            $createdPaths[] = $destPath;
            $stored[] = [
                'filename' => $newFilename,
                'original_name' => $v['original_name'],
                'file_type' => $v['mime'],
                'file_size' => $v['size'],
                'path' => $destPath,
            ];
        }
    } catch (Throwable $e) {
        foreach ($createdPaths as $cp) {
            safeUnlinkUploadFile($cp, [$uploadDir]);
        }
        throw $e;
    }

    return ['stored' => $stored, 'created_paths' => $createdPaths];
}

// =============================================================================
// 2. QUICK REQUEST SERVER-SIDE PAYLOAD VALIDATION (SECTION 13.1)
// =============================================================================

/**
 * Strictly validate Quick Request items server-side (guards MariaDB non-strict DECIMAL clamping).
 * Always recalculates line_total = round(qty * unit_price, 2) on backend.
 *
 * @param array $rawItems
 * @return array ['items' => [...], 'has_direct' => bool, 'has_non_rab' => bool, 'request_type' => string, 'grand_total' => float]
 * @throws RuntimeException
 */
function validateQuickRequestItems(array $rawItems): array {
    $count = count($rawItems);
    if ($count < 1 || $count > 200) {
        throw new RuntimeException('Jumlah baris item pengajuan harus antara 1 sampai 200 baris.');
    }

    $allowedTypes = ['upah', 'material', 'alat', 'non_rab'];
    $validated = [];
    $hasDirect = false;
    $hasNonRab = false;
    $grandTotal = 0.0;

    foreach ($rawItems as $idx => $row) {
        $rowNum = $idx + 1;
        if (!is_array($row)) {
            throw new RuntimeException("Format data baris #{$rowNum} tidak valid.");
        }

        // Item name: strip control chars, 1..200 chars
        $rawName = preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)($row['item_name'] ?? ''));
        $itemName = trim((string)$rawName);
        $nameLen = mb_strlen($itemName, 'UTF-8');
        if ($nameLen < 1 || $nameLen > 200) {
            throw new RuntimeException("Baris #{$rowNum}: Nama item wajib diisi (maksimal 200 karakter).");
        }

        // Item type: strict whitelist
        $itemType = strtolower(trim((string)($row['item_type'] ?? '')));
        if ($itemType === 'lain-lain' || $itemType === 'lain_lain') {
            $itemType = 'non_rab';
        }
        if (!in_array($itemType, $allowedTypes, true)) {
            throw new RuntimeException("Baris #{$rowNum}: Tipe item tidak valid. Pilih Upah, Material, Alat, atau Lain-lain.");
        }

        // Quantity: numeric finite, 0.0001..999,999,999.9999
        $rawQty = $row['quantity'] ?? null;
        if ($rawQty === null || $rawQty === '' || !is_numeric($rawQty)) {
            throw new RuntimeException("Baris #{$rowNum}: Kuantitas wajib berupa angka valid.");
        }
        $qty = (float)$rawQty;
        if (!is_finite($qty) || $qty < 0.0001 || $qty > 999999999.9999) {
            throw new RuntimeException("Baris #{$rowNum}: Kuantitas harus antara 0,0001 hingga 999.999.999,9999.");
        }
        $qty = round($qty, 4);

        // Unit: default 'ls', max 50 chars
        $rawUnit = preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)($row['unit'] ?? ''));
        $unit = trim((string)$rawUnit);
        if ($unit === '') {
            $unit = 'ls';
        }
        if (mb_strlen($unit, 'UTF-8') > 50) {
            throw new RuntimeException("Baris #{$rowNum}: Satuan maksimal 50 karakter.");
        }

        // Unit price: numeric finite, 0.01..99,999,999,999.99
        $rawPrice = $row['unit_price'] ?? null;
        if ($rawPrice === null || $rawPrice === '' || !is_numeric($rawPrice)) {
            throw new RuntimeException("Baris #{$rowNum}: Harga satuan wajib berupa angka valid.");
        }
        $unitPrice = (float)$rawPrice;
        if (!is_finite($unitPrice) || $unitPrice < 0.01 || $unitPrice > 99999999999.99) {
            throw new RuntimeException("Baris #{$rowNum}: Harga satuan harus antara Rp 0,01 hingga Rp 99.999.999.999,99.");
        }
        $unitPrice = round($unitPrice, 2);

        // Backend recalculated line total
        $lineTotal = round($qty * $unitPrice, 2);
        if (!is_finite($lineTotal) || $lineTotal > 999999999999.99) {
            throw new RuntimeException("Baris #{$rowNum}: Total harga melebihi batas sistem (Rp 999.999.999.999,99).");
        }
        $grandTotal = round($grandTotal + $lineTotal, 2);
        if (!is_finite($grandTotal) || $grandTotal > 9999999999999.99) {
            throw new RuntimeException("Total keseluruhan pengajuan melebihi batas sistem.");
        }

        // Notes: max 1000 chars
        $notes = trim((string)($row['notes'] ?? ''));
        if (mb_strlen($notes, 'UTF-8') > 1000) {
            throw new RuntimeException("Baris #{$rowNum}: Catatan maksimal 1000 karakter.");
        }

        $scope = ($itemType === 'non_rab') ? 'non_rab' : 'global_rap';
        if ($scope === 'non_rab') {
            $hasNonRab = true;
        } else {
            $hasDirect = true;
        }

        $validated[] = [
            'item_name' => $itemName,
            'item_type' => $itemType,
            'allocation_scope' => $scope,
            'quantity' => $qty,
            'unit' => $unit,
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'notes' => $notes,
        ];
    }

    if ($hasDirect && $hasNonRab) {
        $requestType = 'mixed';
    } elseif ($hasNonRab) {
        $requestType = 'non_rab';
    } else {
        $requestType = 'rab';
    }

    return [
        'items' => $validated,
        'has_direct' => $hasDirect,
        'has_non_rab' => $hasNonRab,
        'request_type' => $requestType,
        'grand_total' => $grandTotal,
    ];
}

// =============================================================================
// 3. CREATE REQUEST TRANSACTION (QUICK + DETAIL + RESUBMIT + IDEMPOTENCY)
// =============================================================================

/**
 * Generate next sequential request number inside a project-locked transaction.
 */
function generateNextRequestNumberLocked(PDO $pdo, int $projectId): string {
    $stmt = $pdo->prepare("SELECT request_number FROM requests WHERE project_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$projectId]);
    $lastNum = $stmt->fetchColumn();
    $nextSeq = 1;
    if ($lastNum && preg_match('/-(\d+)$/', (string)$lastNum, $m)) {
        $nextSeq = intval($m[1]) + 1;
    } else {
        $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM requests WHERE project_id = ?");
        $cntStmt->execute([$projectId]);
        $nextSeq = ((int)$cntStmt->fetchColumn()) + 1;
    }
    // Guarantee uniqueness even if numbering gaps exist
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $candidate = sprintf('REQ-%d-%04d', $projectId, $nextSeq + $attempt);
        $chk = $pdo->prepare("SELECT id FROM requests WHERE project_id = ? AND request_number = ? LIMIT 1");
        $chk->execute([$projectId, $candidate]);
        if (!$chk->fetchColumn()) {
            return $candidate;
        }
    }
    return sprintf('REQ-%d-%s', $projectId, strtoupper(bin2hex(random_bytes(3))));
}

/**
 * Create a Quick or Detail request atomically with unified lock order, idempotency,
 * server-side validation, IDOR protection on resubmit attachments, and Harian volume re-check.
 *
 * Lock order:
 *   1. projects (WHERE id = :project_id FOR UPDATE)
 *   2. requests (WHERE id = :resubmit_id FOR UPDATE, if resubmitting)
 *   3. rab_subcategories (WHERE id IN (...) ORDER BY id ASC FOR UPDATE, if Detail Harian)
 *
 * @param array $payload
 * @param array|null $files $_FILES['receipt_files']
 * @param int $actorUserId
 * @param PDO|null $pdo
 * @param bool $allowNonUploadedForTest
 * @return array ['success' => bool, 'request_id' => int, 'request_number' => string, 'duplicate' => bool, 'message' => string]
 */
function createRequestTransaction(
    array $payload,
    ?array $files,
    int $actorUserId,
    ?PDO $pdo = null,
    bool $allowNonUploadedForTest = false
): array {
    $conn = $pdo ?? getDB();
    $projectId = (int)($payload['project_id'] ?? 0);
    if ($projectId <= 0) {
        return ['success' => false, 'message' => 'Proyek tidak valid.'];
    }

    $entryMode = strtolower(trim((string)($payload['entry_mode'] ?? 'detail')));
    if (!in_array($entryMode, ['quick', 'detail'], true)) {
        return ['success' => false, 'message' => 'Mode pengajuan tidak valid.'];
    }

    $description = trim((string)($payload['description'] ?? ''));
    if (mb_strlen($description, 'UTF-8') > 2000) {
        return ['success' => false, 'message' => 'Keterangan pengajuan maksimal 2000 karakter.'];
    }

    $targetWeek = (int)($payload['target_week'] ?? ($payload['week_number'] ?? 1));
    if ($targetWeek < 1) {
        return ['success' => false, 'message' => 'Minggu target tidak valid (minimal 1).'];
    }

    $idempotencyKey = trim((string)($payload['idempotency_key'] ?? ''));
    if ($idempotencyKey === '') {
        $idempotencyKey = null;
    } elseif (strlen($idempotencyKey) > 64 || !preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $idempotencyKey)) {
        return ['success' => false, 'message' => 'Format idempotency key tidak valid.'];
    }

    $resubmitId = (int)($payload['resubmit_id'] ?? 0);
    $existingAttachmentIds = [];
    $existingAttachmentCustomNames = [];
    if (!empty($payload['existing_attachments'])) {
        $rawEx = is_string($payload['existing_attachments'])
            ? json_decode($payload['existing_attachments'], true)
            : $payload['existing_attachments'];
        if (is_array($rawEx)) {
            foreach ($rawEx as $entry) {
                if (is_array($entry)) {
                    $iv = (int)($entry['attachment_id'] ?? 0);
                    if ($iv > 0) {
                        $existingAttachmentIds[] = $iv;
                        if (!empty($entry['custom_name'])) {
                            $existingAttachmentCustomNames[$iv] = trim((string)$entry['custom_name']);
                        }
                    }
                } else {
                    $iv = (int)$entry;
                    if ($iv > 0) $existingAttachmentIds[] = $iv;
                }
            }
            $existingAttachmentIds = array_values(array_unique($existingAttachmentIds));
        }
    }
    $customNames = [];
    if (!empty($payload['attachment_custom_names'])) {
        $rawCn = is_string($payload['attachment_custom_names'])
            ? json_decode($payload['attachment_custom_names'], true)
            : $payload['attachment_custom_names'];
        if (is_array($rawCn)) $customNames = $rawCn;
    }

    // Pre-parse raw items JSON with size guard (<= 512 KB)
    $rawItemsInput = $payload['items'] ?? [];
    if (is_string($rawItemsInput)) {
        if (strlen($rawItemsInput) > 512 * 1024) {
            return ['success' => false, 'message' => 'Ukuran payload item melebihi batas 512 KB.'];
        }
        $decoded = json_decode($rawItemsInput, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return ['success' => false, 'message' => 'Format JSON item pengajuan tidak valid.'];
        }
        $rawItemsInput = $decoded;
    }
    if (!is_array($rawItemsInput)) {
        return ['success' => false, 'message' => 'Daftar item pengajuan tidak valid.'];
    }

    // Validate items before opening transaction
    $quickValidated = null;
    $detailItems = [];
    $detailNonRabItems = [];
    $workType = 'borongan';
    $requestType = 'rab';
    $nonRabCategory = null;

    try {
        if ($entryMode === 'quick') {
            $quickValidated = validateQuickRequestItems($rawItemsInput);
            $requestType = $quickValidated['request_type'];
            $workType = 'borongan';
            $nonRabCategory = $quickValidated['has_non_rab'] ? 'lainnya' : null;
        } else {
            // Detail Mode (Borongan / Harian / Non-RAB / Mixed)
            $workType = strtolower(trim((string)($payload['work_type'] ?? 'borongan')));
            if (!in_array($workType, ['borongan', 'harian'], true)) {
                $workType = 'borongan';
            }

            $rawNonRabInput = $payload['non_rab_items'] ?? [];
            if (is_string($rawNonRabInput)) {
                if (strlen($rawNonRabInput) > 512 * 1024) {
                    throw new RuntimeException('Ukuran payload item Non-RAB melebihi batas 512 KB.');
                }
                $decNr = json_decode($rawNonRabInput, true);
                $rawNonRabInput = (json_last_error() === JSON_ERROR_NONE && is_array($decNr)) ? $decNr : [];
            }

            if (empty($rawItemsInput) && empty($rawNonRabInput)) {
                throw new RuntimeException('Minimal harus ada 1 item dalam pengajuan.');
            }
            if ((count($rawItemsInput) + count($rawNonRabInput)) > 200) {
                throw new RuntimeException('Jumlah baris item melebihi batas 200 baris.');
            }

            foreach ($rawItemsInput as $idx => $it) {
                if (!is_array($it)) continue;
                $itemName = trim((string)($it['item_name'] ?? ($it['name'] ?? '')));
                if ($itemName === '' || mb_strlen($itemName, 'UTF-8') > 200) {
                    throw new RuntimeException("Item detail #" . ($idx + 1) . ": Nama item tidak valid.");
                }
                $iWorkType = strtolower(trim((string)($it['work_type'] ?? $workType)));
                if (!in_array($iWorkType, ['borongan', 'harian'], true)) $iWorkType = $workType;

                $iType = strtolower(trim((string)($it['item_type'] ?? ($it['category'] ?? 'material'))));
                if (!in_array($iType, ['upah', 'material', 'alat'], true)) {
                    $iType = 'material';
                }

                $unitPrice = round((float)($it['unit_price'] ?? 0), 2);
                if (!is_finite($unitPrice) || $unitPrice < 0.01 || $unitPrice > 99999999999.99) {
                    throw new RuntimeException("Item detail #" . ($idx + 1) . ": Harga satuan tidak valid.");
                }

                if ($iWorkType === 'harian') {
                    $workVol = round((float)($it['work_volume'] ?? 0), 4);
                    $workQty = round((float)($it['work_quantity'] ?? 0), 4);
                    $workDur = round((float)($it['work_duration'] ?? 1), 2);
                    $workDurUnit = trim((string)($it['work_duration_unit'] ?? 'Hr'));
                    $workQtyUnit = trim((string)($it['work_quantity_unit'] ?? 'orang'));
                    $workBillUnit = trim((string)($it['work_billing_unit'] ?? 'OH'));
                    if ($iType === 'material') {
                        if ($workDur <= 0) $workDur = 1.0;
                        if ($workDurUnit === '' || $workDurUnit === 'Hr' || $workDurUnit === 'Kali') $workDurUnit = '-';
                        if ($workQtyUnit === '') $workQtyUnit = trim((string)($it['unit'] ?? '')) ?: 'ls';
                        if ($workBillUnit === '') $workBillUnit = trim((string)($it['unit'] ?? '')) ?: 'ls';
                    }
                    if ($workVol <= 0 || $workQty <= 0 || $workDur <= 0) {
                        throw new RuntimeException("Item Harian #" . ($idx + 1) . ": Volume, jumlah tenaga/qty, dan durasi wajib > 0.");
                    }
                    $qty = 0.0;
                    $lineTotal = round($workQty * $workDur * $unitPrice, 2);
                } else {
                    $rawQtyVal = (isset($it['quantity']) && $it['quantity'] !== '' && $it['quantity'] !== null)
                        ? $it['quantity']
                        : ($it['coefficient'] ?? 0);
                    $qty = round((float)$rawQtyVal, 4);
                    if (!is_finite($qty) || $qty < 0.0001 || $qty > 999999999.9999) {
                        throw new RuntimeException("Item Borongan #" . ($idx + 1) . ": Kuantitas tidak valid.");
                    }
                    $workVol = null;
                    $workQty = null;
                    $workDur = null;
                    $workDurUnit = 'Hr';
                    $workQtyUnit = null;
                    $workBillUnit = null;
                    $lineTotal = round($qty * $unitPrice, 2);
                }
                if ($lineTotal > 999999999999.99) {
                    throw new RuntimeException("Item detail #" . ($idx + 1) . ": Total harga melebihi batas sistem.");
                }

                $subcatId = isset($it['subcategory_id']) && intval($it['subcategory_id']) > 0 ? intval($it['subcategory_id']) : null;
                $subcatDetailsStr = null;
                if (!empty($it['subcat_details'])) {
                    $subcatDetailsStr = is_string($it['subcat_details'])
                        ? $it['subcat_details']
                        : json_encode($it['subcat_details'], JSON_UNESCAPED_UNICODE);
                }
                if ($subcatId === null && !hasValidSubcatDetails($subcatDetailsStr)) {
                    throw new RuntimeException("Item detail #" . ($idx + 1) . ": Subkategori pekerjaan RAP wajib dipilih.");
                }

                $detailItems[] = [
                    'subcategory_id' => $subcatId,
                    'subcat_details' => $subcatDetailsStr,
                    'category_id' => isset($it['category_id']) && intval($it['category_id']) > 0 ? intval($it['category_id']) : null,
                    'item_name' => $itemName,
                    'item_code' => isset($it['item_code']) && trim((string)$it['item_code']) !== '' ? trim((string)$it['item_code']) : null,
                    'item_type' => $iType,
                    'allocation_scope' => 'detail_rap',
                    'work_type' => $iWorkType,
                    'work_volume' => $workVol,
                    'work_unit' => $it['work_unit'] ?? null,
                    'work_quantity' => $workQty,
                    'work_quantity_unit' => $workQtyUnit,
                    'work_duration' => $workDur,
                    'work_duration_unit' => $workDurUnit,
                    'work_billing_unit' => $workBillUnit,
                    'unit' => ($iWorkType === 'harian' && !empty($workBillUnit)) ? $workBillUnit : (trim((string)($it['unit'] ?? '')) ?: 'ls'),
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'notes' => mb_substr(trim((string)($it['notes'] ?? '')), 0, 1000, 'UTF-8'),
                ];
            }

            foreach ($rawNonRabInput as $idx => $nr) {
                if (!is_array($nr)) continue;
                $nrName = trim((string)($nr['item_name'] ?? ($nr['name'] ?? '')));
                $nrQty = round((float)($nr['quantity'] ?? 0), 4);
                $nrPrice = round((float)($nr['unit_price'] ?? 0), 2);
                if ($nrName === '' || $nrQty < 0.0001 || $nrPrice < 0.01) {
                    throw new RuntimeException("Item Non-RAB #" . ($idx + 1) . ": Nama, kuantitas, dan harga satuan wajib valid.");
                }
                if (round($nrQty * $nrPrice, 2) > 999999999999.99) {
                    throw new RuntimeException("Item Non-RAB #" . ($idx + 1) . ": Total harga melebihi batas sistem.");
                }
                $detailNonRabItems[] = [
                    'item_name' => mb_substr($nrName, 0, 200, 'UTF-8'),
                    'item_type' => 'non_rab',
                    'allocation_scope' => 'non_rab',
                    'unit' => mb_substr(trim((string)($nr['unit'] ?? '')) ?: 'ls', 0, 50, 'UTF-8'),
                    'quantity' => $nrQty,
                    'unit_price' => $nrPrice,
                    'notes' => mb_substr(trim((string)($nr['notes'] ?? '')), 0, 1000, 'UTF-8'),
                ];
            }

            if (!empty($detailItems) && !empty($detailNonRabItems)) {
                $requestType = 'mixed';
                $nonRabCategory = $payload['non_rab_category'] ?? 'lainnya';
            } elseif (!empty($detailNonRabItems)) {
                $requestType = 'non_rab';
                $nonRabCategory = $payload['non_rab_category'] ?? 'lainnya';
            } else {
                $requestType = 'rab';
                $nonRabCategory = null;
            }
        }
    } catch (Throwable $e) {
        return ['success' => false, 'message' => $e->getMessage()];
    }

    $createdFiles = [];
    $receiptUploadDir = __DIR__ . '/../uploads/receipts/';
    $legacyUploadDir = __DIR__ . '/../uploads/requests/';
    if (!is_dir($receiptUploadDir)) {
        mkdir($receiptUploadDir, 0755, true);
    }

    $startedTx = false;
    try {
        if (!$conn->inTransaction()) {
            $conn->beginTransaction();
            $startedTx = true;
        }

        // LOCK 1: projects FOR UPDATE
        $pStmt = $conn->prepare("SELECT * FROM projects WHERE id = ? FOR UPDATE");
        $pStmt->execute([$projectId]);
        $project = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$project) {
            throw new RuntimeException('Proyek tidak ditemukan.');
        }
        if (($project['status'] ?? '') !== 'on_progress') {
            throw new RuntimeException('Pengajuan hanya dapat dibuat untuk proyek berstatus On Progress.');
        }
        if (!empty($project['request_locked'])) {
            throw new RuntimeException('Pengajuan pada proyek ini sedang dikunci oleh Admin.');
        }

        // Validate target_week against project weekly ranges if configured
        if (!empty($project['start_date']) && !empty($project['duration_days']) && function_exists('generateWeeklyRanges')) {
            $ranges = generateWeeklyRanges($project['start_date'], (int)$project['duration_days']);
            if (!empty($ranges)) {
                $maxWeek = count($ranges);
                if ($targetWeek > $maxWeek) {
                    throw new RuntimeException("Minggu target ({$targetWeek}) melebihi durasi proyek ({$maxWeek} minggu).");
                }
            }
        }

        // Idempotency check INSIDE project lock
        if ($idempotencyKey !== null) {
            $idemStmt = $conn->prepare("SELECT id, request_number FROM requests WHERE idempotency_key = ? LIMIT 1");
            $idemStmt->execute([$idempotencyKey]);
            $existingIdem = $idemStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingIdem) {
                if ($startedTx) $conn->commit();
                return [
                    'success' => true,
                    'duplicate' => true,
                    'request_id' => (int)$existingIdem['id'],
                    'request_number' => (string)$existingIdem['request_number'],
                    'message' => 'Pengajuan sudah tercatat sebelumnya (' . $existingIdem['request_number'] . ').',
                ];
            }
        }

        // LOCK 2 (if resubmit): requests FOR UPDATE + IDOR validation
        $resubmitAttachmentsToCopy = [];
        if ($resubmitId > 0) {
            $rStmt = $conn->prepare("SELECT * FROM requests WHERE id = ? FOR UPDATE");
            $rStmt->execute([$resubmitId]);
            $resubmitReq = $rStmt->fetch(PDO::FETCH_ASSOC);
            if (!$resubmitReq || (int)$resubmitReq['project_id'] !== $projectId) {
                throw new RuntimeException('Pengajuan asal untuk ajukan ulang tidak ditemukan pada proyek ini.');
            }
            if (($resubmitReq['status'] ?? '') !== 'rejected') {
                throw new RuntimeException('Hanya pengajuan berstatus ditolak yang dapat diajukan ulang.');
            }
            if (!empty($existingAttachmentIds)) {
                $inPh = implode(',', array_fill(0, count($existingAttachmentIds), '?'));
                $attStmt = $conn->prepare("SELECT * FROM request_attachments WHERE id IN ({$inPh}) AND request_id = ?");
                $attStmt->execute(array_merge($existingAttachmentIds, [$resubmitId]));
                $foundAtts = $attStmt->fetchAll(PDO::FETCH_ASSOC);
                if (count($foundAtts) !== count($existingAttachmentIds)) {
                    throw new RuntimeException('Terdapat lampiran lama yang tidak valid atau bukan milik pengajuan ini.');
                }
                $resubmitAttachmentsToCopy = $foundAtts;
            }
        } elseif (!empty($existingAttachmentIds)) {
            throw new RuntimeException('Lampiran lama hanya diperbolehkan saat mengajukan ulang pengajuan ditolak.');
        }

        // LOCK 3 (if Detail Harian): rab_subcategories ORDER BY id ASC FOR UPDATE + recalculate availableVol inside TX!
        if ($entryMode === 'detail' && $workType === 'harian' && !empty($detailItems)) {
            $harianVolBySubComp = [];
            $subIdsToLock = [];
                foreach ($detailItems as $di) {
                if ($di['work_type'] === 'harian' && !empty($di['subcategory_id'])) {
                    $sid = (int)$di['subcategory_id'];
                    $comp = $di['item_type'];
                    $subIdsToLock[$sid] = $sid;
                    // Anti double-counting: multiple harian worker roles on same subcat share max work_volume
                    $harianVolBySubComp[$sid][$comp] = max($harianVolBySubComp[$sid][$comp] ?? 0.0, floatval($di['work_volume']));
                }
            }
            if (!empty($subIdsToLock)) {
                sort($subIdsToLock);
                $inPh = implode(',', array_fill(0, count($subIdsToLock), '?'));
                // Pure single-table lock on rab_subcategories (NO JOIN ... FOR UPDATE!)
                $lockSubStmt = $conn->prepare("
                    SELECT id, category_id, code, name, volume AS rab_vol
                    FROM rab_subcategories
                    WHERE id IN ({$inPh})
                    ORDER BY id ASC
                    FOR UPDATE
                ");
                $lockSubStmt->execute($subIdsToLock);
                $rawLockedSubs = $lockSubStmt->fetchAll(PDO::FETCH_ASSOC);

                // Non-locking ownership check against project categories & rap_items volume read
                $projCatsStmt = $conn->prepare("SELECT id FROM rab_categories WHERE project_id = ?");
                $projCatsStmt->execute([$projectId]);
                $projCatSet = array_flip(array_map('intval', $projCatsStmt->fetchAll(PDO::FETCH_COLUMN)));

                $rapVolStmt = $conn->prepare("SELECT subcategory_id, volume FROM rap_items WHERE subcategory_id IN ({$inPh})");
                $rapVolStmt->execute($subIdsToLock);
                $rapVolMap = [];
                foreach ($rapVolStmt->fetchAll(PDO::FETCH_ASSOC) as $rv) {
                    $rapVolMap[(int)$rv['subcategory_id']] = $rv['volume'];
                }

                $lockedSubs = [];
                foreach ($rawLockedSubs as $ls) {
                    if (!isset($projCatSet[(int)$ls['category_id']])) continue;
                    $sid = (int)$ls['id'];
                    $ls['rap_vol'] = $rapVolMap[$sid] ?? null;
                    $lockedSubs[$sid] = $ls;
                }

                // Recalculate Quick consumption ratios fresh inside TX
                $quickRatios = getProjectQuickConsumptionRatios($projectId, ['pending', 'pm_approved', 'approved'], $resubmitId ?: null, true, $conn);

                // Used Harian volume from active requests (pending/pm_approved/approved)
                $usedHStmt = $conn->prepare("
                    SELECT reqi.subcategory_id, COALESCE(SUM(reqi.work_volume), 0) AS used_vol
                    FROM request_items reqi
                    JOIN requests req ON reqi.request_id = req.id
                    WHERE req.project_id = ? AND req.status IN ('pending','pm_approved','approved')
                      AND reqi.work_type = 'harian' AND reqi.subcategory_id IN ({$inPh})
                      " . ($resubmitId > 0 ? "AND req.id != " . intval($resubmitId) : "") . "
                    GROUP BY reqi.subcategory_id
                ");
                $usedHStmt->execute(array_merge([$projectId], $subIdsToLock));
                $usedHarianMap = [];
                foreach ($usedHStmt->fetchAll(PDO::FETCH_ASSOC) as $uh) {
                    $usedHarianMap[(int)$uh['subcategory_id']] = floatval($uh['used_vol']);
                }

                // Max Borongan-consumed equivalent volume per subcategory (via rapQtyMap)
                $rapQtyMap = function_exists('batchGetSubcatRapItemQtyMap') ? batchGetSubcatRapItemQtyMap($projectId) : [];
                $usedBStmt = $conn->prepare("
                    SELECT reqi.subcategory_id, reqi.item_code, COALESCE(SUM(reqi.quantity), 0) AS used_qty
                    FROM request_items reqi
                    JOIN requests req ON reqi.request_id = req.id
                    WHERE req.project_id = ? AND req.status IN ('pending','pm_approved','approved')
                      AND COALESCE(reqi.work_type, 'borongan') = 'borongan'
                      AND reqi.subcategory_id IN ({$inPh})
                      AND reqi.item_code IS NOT NULL AND reqi.item_code != ''
                      " . ($resubmitId > 0 ? "AND req.id != " . intval($resubmitId) : "") . "
                    GROUP BY reqi.subcategory_id, reqi.item_code
                ");
                $usedBStmt->execute(array_merge([$projectId], $subIdsToLock));
                $maxBoronganVolMap = [];
                foreach ($usedBStmt->fetchAll(PDO::FETCH_ASSOC) as $ub) {
                    $sid = (int)$ub['subcategory_id'];
                    $code = (string)$ub['item_code'];
                    $rapVol = isset($lockedSubs[$sid]['rap_vol']) && $lockedSubs[$sid]['rap_vol'] !== null
                        ? floatval($lockedSubs[$sid]['rap_vol'])
                        : floatval($lockedSubs[$sid]['rab_vol'] ?? 0);
                    $rapItemQty = floatval($rapQtyMap[$code][$sid] ?? 0);
                    if ($rapItemQty > 0 && $rapVol > 0) {
                        $eqVol = (floatval($ub['used_qty']) / $rapItemQty) * $rapVol;
                        $maxBoronganVolMap[$sid] = max($maxBoronganVolMap[$sid] ?? 0.0, $eqVol);
                    }
                }

                foreach ($harianVolBySubComp as $sid => $compVols) {
                    if (!isset($lockedSubs[$sid])) {
                        throw new RuntimeException("Subkategori pekerjaan ID {$sid} tidak ditemukan pada proyek ini.");
                    }
                    $rapVol = (isset($lockedSubs[$sid]['rap_vol']) && $lockedSubs[$sid]['rap_vol'] !== null)
                        ? floatval($lockedSubs[$sid]['rap_vol'])
                        : floatval($lockedSubs[$sid]['rab_vol'] ?? 0);
                    $maxBVol = floatval($maxBoronganVolMap[$sid] ?? 0.0);
                    $usedHVol = floatval($usedHarianMap[$sid] ?? 0.0);

                    foreach ($compVols as $comp => $reqVol) {
                        $rEff = floatval($quickRatios[$sid][$comp]['eff'] ?? 0.0);
                        $quickUsedVol = $rapVol * $rEff;
                        $availVol = max(0.0, $rapVol - $maxBVol - $usedHVol - $quickUsedVol);
                        if ($reqVol > $availVol + 0.0001) {
                            throw new RuntimeException(
                                "Volume Harian untuk pekerjaan {$lockedSubs[$sid]['code']} ({$lockedSubs[$sid]['name']}) " .
                                "melebihi sisa volume tersedia (" . number_format($availVol, 4, ',', '.') . ")."
                            );
                        }
                    }
                }
            }
        }

        // Generate unique request number and insert request header
        $requestNumber = generateNextRequestNumberLocked($conn, $projectId);
        $reqDate = !empty($payload['request_date']) ? $payload['request_date'] : date('Y-m-d');

        $insReq = $conn->prepare("
            INSERT INTO requests (
                project_id, request_type, entry_mode, idempotency_key, work_type, non_rab_category,
                request_number, request_date, week_number, target_week, description, status, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)
        ");
        $insReq->execute([
            $projectId,
            $requestType,
            $entryMode,
            $idempotencyKey,
            $workType,
            $nonRabCategory,
            $requestNumber,
            $reqDate,
            $targetWeek,
            $targetWeek,
            $description !== '' ? $description : null,
            $actorUserId,
        ]);
        $newReqId = (int)$conn->lastInsertId();

        // Insert items (never touching STORED GENERATED `total_price`)
        if ($entryMode === 'quick') {
            $insItem = $conn->prepare("
                INSERT INTO request_items (
                    request_id, subcategory_id, subcat_details, category_id,
                    item_name, item_code, item_type, allocation_scope, work_type,
                    unit, quantity, unit_price, notes
                ) VALUES (?, NULL, NULL, NULL, ?, NULL, ?, ?, 'borongan', ?, ?, ?, ?)
            ");
            foreach ($quickValidated['items'] as $it) {
                $insItem->execute([
                    $newReqId,
                    $it['item_name'],
                    $it['item_type'],
                    $it['allocation_scope'],
                    $it['unit'],
                    $it['quantity'],
                    $it['unit_price'],
                    $it['notes'] !== '' ? $it['notes'] : null,
                ]);
            }
        } else {
            $insDetail = $conn->prepare("
                INSERT INTO request_items (
                    request_id, subcategory_id, subcat_details, category_id,
                    item_name, item_code, item_type, allocation_scope, work_type,
                    work_volume, work_unit, work_quantity, work_quantity_unit,
                    work_duration, work_duration_unit, work_billing_unit,
                    unit, quantity, unit_price, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, 'detail_rap', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($detailItems as $di) {
                $insDetail->execute([
                    $newReqId,
                    $di['subcategory_id'],
                    $di['subcat_details'],
                    $di['category_id'],
                    $di['item_name'],
                    $di['item_code'],
                    $di['item_type'],
                    $di['work_type'],
                    $di['work_volume'],
                    $di['work_unit'],
                    $di['work_quantity'],
                    $di['work_quantity_unit'],
                    $di['work_duration'],
                    $di['work_duration_unit'],
                    $di['work_billing_unit'],
                    $di['unit'],
                    $di['quantity'],
                    $di['unit_price'],
                    $di['notes'] !== '' ? $di['notes'] : null,
                ]);
            }

            if (!empty($detailNonRabItems)) {
                $insNr = $conn->prepare("
                    INSERT INTO request_items (
                        request_id, subcategory_id, subcat_details, category_id,
                        item_name, item_code, item_type, allocation_scope, work_type,
                        unit, quantity, unit_price, notes
                    ) VALUES (?, NULL, NULL, NULL, ?, NULL, 'non_rab', 'non_rab', 'borongan', ?, ?, ?, ?)
                ");
                foreach ($detailNonRabItems as $nr) {
                    $insNr->execute([
                        $newReqId,
                        $nr['item_name'],
                        $nr['unit'],
                        $nr['quantity'],
                        $nr['unit_price'],
                        $nr['notes'] !== '' ? $nr['notes'] : null,
                    ]);
                }
            }
        }

        // Copy retained resubmit attachments (already IDOR-validated!)
        $insAtt = $conn->prepare("
            INSERT INTO request_attachments (request_id, filename, original_name, file_type, file_size)
            VALUES (?, ?, ?, ?, ?)
        ");
        foreach ($resubmitAttachmentsToCopy as $idx => $oldAtt) {
            $src = file_exists($receiptUploadDir . $oldAtt['filename'])
                ? ($receiptUploadDir . $oldAtt['filename'])
                : (file_exists($legacyUploadDir . $oldAtt['filename']) ? ($legacyUploadDir . $oldAtt['filename']) : null);
            $newFilename = $oldAtt['filename'];
            if ($src !== null) {
                $ext = strtolower(pathinfo($oldAtt['filename'], PATHINFO_EXTENSION));
                $newFilename = 'req_' . $newReqId . '_' . time() . '_old' . $idx . '_' . bin2hex(random_bytes(3)) . ($ext ? '.' . $ext : '');
                $dest = $receiptUploadDir . $newFilename;
                if (@copy($src, $dest)) {
                    $createdFiles[] = $dest;
                } else {
                    $newFilename = $oldAtt['filename'];
                }
            }
            $finalOrigName = $oldAtt['original_name'];
            $oldAttId = (int)$oldAtt['id'];
            if (!empty($existingAttachmentCustomNames[$oldAttId])) {
                $cName = preg_replace('/[^\p{L}\p{N}\s._-]/u', '', basename($existingAttachmentCustomNames[$oldAttId]));
                $cName = trim((string)$cName);
                $extOld = strtolower(pathinfo($oldAtt['original_name'] ?: $oldAtt['filename'], PATHINFO_EXTENSION));
                if ($cName !== '') {
                    $cExt = strtolower(pathinfo($cName, PATHINFO_EXTENSION));
                    $finalOrigName = ($extOld !== '' && $cExt !== $extOld) ? ($cName . '.' . $extOld) : $cName;
                }
            }
            $insAtt->execute([$newReqId, $newFilename, $finalOrigName, $oldAtt['file_type'], $oldAtt['file_size']]);
        }

        // Store newly uploaded attachments with server-side finfo MIME checks
        $uploadRes = validateAndStoreRequestAttachments($files, $newReqId, 'receipts', 'req', $customNames, $allowNonUploadedForTest);
        $createdFiles = array_merge($createdFiles, $uploadRes['created_paths']);
        foreach ($uploadRes['stored'] as $st) {
            $insAtt->execute([$newReqId, $st['filename'], $st['original_name'], $st['file_type'], $st['file_size']]);
        }

        if ($startedTx) {
            $conn->commit();
        }
        invalidateProjectAllocationCache($projectId);

        return [
            'success' => true,
            'duplicate' => false,
            'request_id' => $newReqId,
            'request_number' => $requestNumber,
            'request_type' => $requestType,
            'entry_mode' => $entryMode,
            'message' => "Pengajuan {$requestNumber} berhasil dibuat dan menunggu persetujuan.",
        ];
    } catch (PDOException $pe) {
        if ($startedTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        foreach ($createdFiles as $cp) {
            safeUnlinkUploadFile($cp, [$receiptUploadDir]);
        }
        // Handle race on UNIQUE uq_requests_idempotency_key cleanly
        if ($pe->getCode() === '23000' && $idempotencyKey !== null) {
            $idemStmt = $conn->prepare("SELECT id, request_number FROM requests WHERE idempotency_key = ? LIMIT 1");
            $idemStmt->execute([$idempotencyKey]);
            $existingIdem = $idemStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingIdem) {
                return [
                    'success' => true,
                    'duplicate' => true,
                    'request_id' => (int)$existingIdem['id'],
                    'request_number' => (string)$existingIdem['request_number'],
                    'message' => 'Pengajuan sudah tercatat sebelumnya (' . $existingIdem['request_number'] . ').',
                ];
            }
        }
        return ['success' => false, 'message' => 'Kesalahan database saat menyimpan pengajuan: ' . $pe->getMessage()];
    } catch (Throwable $e) {
        if ($startedTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        foreach ($createdFiles as $cp) {
            safeUnlinkUploadFile($cp, [$receiptUploadDir]);
        }
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

// =============================================================================
// 4. STRICT SAME-COMPONENT FIFO PROJECTION & APPROVAL TRANSACTION
// =============================================================================

/**
 * Helper: Calculate Direct Cost need per component (in integer cents) for a request.
 * Excludes Non-RAB 100%; includes both detail_rap and global_rap!
 */
function computeRequestDirectNeedCents(PDO $conn, int $projectId, int $requestId, string $requestType): array {
    $stmt = $conn->prepare("
        SELECT reqi.id, reqi.subcategory_id, reqi.subcat_details, reqi.item_code, reqi.item_type,
               reqi.allocation_scope, reqi.work_type, reqi.quantity, reqi.work_quantity, reqi.work_duration,
               reqi.unit_price, pi.category AS pi_category
        FROM request_items reqi
        LEFT JOIN project_items pi ON pi.item_code = reqi.item_code AND pi.project_id = ?
        WHERE reqi.request_id = ?
        ORDER BY reqi.id ASC
    ");
    $stmt->execute([$projectId, $requestId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $needC = ['upah' => 0, 'material' => 0, 'alat' => 0];
    $nonRabC = 0;

    foreach ($items as $it) {
        $scope = classifyRequestItem($it, $requestType);
        $total = function_exists('getRequestItemTotal')
            ? getRequestItemTotal($it)
            : (
                (($it['work_type'] ?? 'borongan') === 'harian')
                    ? (floatval($it['work_quantity'] ?? 0) * floatval($it['work_duration'] ?? 1) * floatval($it['unit_price'] ?? 0))
                    : (floatval($it['quantity'] ?? 0) * floatval($it['unit_price'] ?? 0))
            );
        $amtC = max(0, (int)round($total * 100));

        if ($scope === 'non_rab') {
            $nonRabC += $amtC;
            continue;
        }
        if ($scope === 'ambiguous') {
            continue;
        }

        $comp = strtolower(trim((string)($it['item_type'] ?? '')));
        if (!in_array($comp, ['upah', 'material', 'alat'], true)) {
            $comp = strtolower(trim((string)($it['pi_category'] ?? '')));
        }
        if (!in_array($comp, ['upah', 'material', 'alat'], true)) {
            $comp = 'material';
        }
        $needC[$comp] += $amtC;
    }

    return [
        'need_cents' => $needC,
        'direct_total_cents' => $needC['upah'] + $needC['material'] + $needC['alat'],
        'non_rab_total_cents' => $nonRabC,
    ];
}

/**
 * Read-only Strict Same-Component FIFO projection for Approval UI (matches processRequestApproval 100%).
 *
 * @param int $projectId
 * @param int $requestId
 * @param PDO|null $pdo
 * @return array
 */
function computeRequestFifoProjection(int $projectId, int $requestId, ?PDO $pdo = null): array {
    $conn = $pdo ?? getDB();
    $reqStmt = $conn->prepare("SELECT id, project_id, request_type, status FROM requests WHERE id = ? AND project_id = ?");
    $reqStmt->execute([$requestId, $projectId]);
    $req = $reqStmt->fetch(PDO::FETCH_ASSOC);
    if (!$req) {
        return [
            'direct_by_comp' => ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0],
            'avail_pool' => ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0],
            'deduction_by_comp' => ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0],
            'direct_total' => 0.0,
            'non_rab_total' => 0.0,
            'gross_total' => 0.0,
            'deduction_total' => 0.0,
            'nett_transfer' => 0.0,
        ];
    }

    $needs = computeRequestDirectNeedCents($conn, $projectId, $requestId, (string)($req['request_type'] ?? 'rab'));
    $needC = $needs['need_cents'];

    // If already approved, report actual recorded active ledger deductions!
    if (($req['status'] ?? '') === 'approved') {
        $ledStmt = $conn->prepare("
            SELECT COALESCE(SUM(deducted_upah), 0) AS du,
                   COALESCE(SUM(deducted_material), 0) AS dm,
                   COALESCE(SUM(deducted_alat), 0) AS da
            FROM request_fifo_deductions
            WHERE target_request_id = ? AND is_reversed = 0
        ");
        $ledStmt->execute([$requestId]);
        $led = $ledStmt->fetch(PDO::FETCH_ASSOC);
        $dedC = [
            'upah' => (int)round(floatval($led['du'] ?? 0) * 100),
            'material' => (int)round(floatval($led['dm'] ?? 0) * 100),
            'alat' => (int)round(floatval($led['da'] ?? 0) * 100),
        ];
        $availC = $dedC;
    } else {
        $poolStmt = $conn->prepare("
            SELECT ra.remaining_upah, ra.consumed_upah,
                   ra.remaining_material, ra.consumed_material,
                   ra.remaining_alat, ra.consumed_alat
            FROM request_actuals ra
            JOIN requests r ON ra.request_id = r.id
            WHERE r.project_id = ? AND r.status = 'approved' AND r.is_actualized = 1 AND r.id != ?
            ORDER BY ra.created_at ASC, ra.id ASC
        ");
        $poolStmt->execute([$projectId, $requestId]);
        $availC = ['upah' => 0, 'material' => 0, 'alat' => 0];
        foreach ($poolStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            foreach (['upah', 'material', 'alat'] as $c) {
                $availC[$c] += max(0, (int)round((floatval($sr['remaining_' . $c]) - floatval($sr['consumed_' . $c])) * 100));
            }
        }
        $dedC = [
            'upah' => min($needC['upah'], $availC['upah']),
            'material' => min($needC['material'], $availC['material']),
            'alat' => min($needC['alat'], $availC['alat']),
        ];
    }

    $dedTotalC = $dedC['upah'] + $dedC['material'] + $dedC['alat'];
    $grossTotalC = $needs['direct_total_cents'] + $needs['non_rab_total_cents'];
    $nettTotalC = max(0, $grossTotalC - $dedTotalC);

    return [
        'direct_by_comp' => ['upah' => round($needC['upah'] / 100, 2), 'material' => round($needC['material'] / 100, 2), 'alat' => round($needC['alat'] / 100, 2)],
        'avail_pool' => ['upah' => round($availC['upah'] / 100, 2), 'material' => round($availC['material'] / 100, 2), 'alat' => round($availC['alat'] / 100, 2)],
        'deduction_by_comp' => ['upah' => round($dedC['upah'] / 100, 2), 'material' => round($dedC['material'] / 100, 2), 'alat' => round($dedC['alat'] / 100, 2)],
        'direct_total' => round($needs['direct_total_cents'] / 100, 2),
        'non_rab_total' => round($needs['non_rab_total_cents'] / 100, 2),
        'gross_total' => round($grossTotalC / 100, 2),
        'deduction_total' => round($dedTotalC / 100, 2),
        'nett_transfer' => round($nettTotalC / 100, 2),
    ];
}

/**
 * Unified Approval / PM-Approval / Reject handler called by BOTH:
 *   - pages/requests/approval.php
 *   - pages/projects/tabs/approval_handlers.php
 *
 * Enforces:
 *   - Unified Multi-Request Lock Order (NO JOIN ... FOR UPDATE):
 *       1. projects FOR UPDATE
 *       2. requests WHERE id IN (target, ...sources) ORDER BY id ASC FOR UPDATE
 *       3. request_actuals WHERE request_id IN (...sources) ORDER BY id ASC FOR UPDATE
 *       4. request_fifo_deductions WHERE target_request_id = ? AND is_reversed = 0 ORDER BY id ASC FOR UPDATE
 *   - Strict Same-Component FIFO (Upah->Upah, Material->Material, Alat->Alat), 0 Non-RAB deduction
 *   - 3-layer anti double-deduction
 *
 * @param int $requestId
 * @param string $action 'pm_approve' | 'approve' | 'reject'
 * @param int $actorUserId
 * @param array $options ['notes' => string, 'expected_project_id' => int|null, 'can_final_approve' => bool]
 * @param PDO|null $pdo
 * @return array
 */
function processRequestApproval(
    int $requestId,
    string $action,
    int $actorUserId,
    array $options = [],
    ?PDO $pdo = null
): array {
    $conn = $pdo ?? getDB();
    $action = strtolower(trim($action));
    if (!in_array($action, ['pm_approve', 'approve', 'reject'], true)) {
        return ['success' => false, 'message' => 'Aksi persetujuan tidak valid.'];
    }

    $notes = trim((string)($options['notes'] ?? ''));
    $expectedProjectId = isset($options['expected_project_id']) ? (int)$options['expected_project_id'] : null;

    // Non-locking discovery of project_id first (needed to acquire Lock 1 = projects BEFORE Lock 2 = requests!)
    $preStmt = $conn->prepare("SELECT project_id FROM requests WHERE id = ?");
    $preStmt->execute([$requestId]);
    $projectId = (int)$preStmt->fetchColumn();
    if ($projectId <= 0) {
        return ['success' => false, 'message' => 'Pengajuan tidak ditemukan.'];
    }
    if ($expectedProjectId !== null && $expectedProjectId > 0 && $projectId !== $expectedProjectId) {
        return ['success' => false, 'message' => 'Pengajuan tidak ditemukan pada proyek ini.'];
    }

    $startedTx = false;
    try {
        if (!$conn->inTransaction()) {
            $conn->beginTransaction();
            $startedTx = true;
        }

        // LOCK 1: projects FOR UPDATE
        $pStmt = $conn->prepare("SELECT id, name FROM projects WHERE id = ? FOR UPDATE");
        $pStmt->execute([$projectId]);
        $projectRow = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$projectRow) {
            throw new RuntimeException('Proyek tidak ditemukan.');
        }
        $projectName = (string)($projectRow['name'] ?? '');

        // Non-locking MVCC discovery of eligible FIFO source request_ids for this project (when approving)
        $allReqIdsToLock = [$requestId];
        if ($action === 'approve') {
            $srcReqStmt = $conn->prepare("
                SELECT id FROM requests
                WHERE project_id = ? AND status = 'approved' AND is_actualized = 1 AND id != ?
                ORDER BY id ASC
            ");
            $srcReqStmt->execute([$projectId, $requestId]);
            foreach ($srcReqStmt->fetchAll(PDO::FETCH_COLUMN) as $srid) {
                $allReqIdsToLock[] = (int)$srid;
            }
            $allReqIdsToLock = array_values(array_unique($allReqIdsToLock));
            sort($allReqIdsToLock);
        }

        // LOCK 2: requests (ALL target + source requests together in ORDER BY id ASC FOR UPDATE!)
        $reqPh = implode(',', array_fill(0, count($allReqIdsToLock), '?'));
        $lockReqStmt = $conn->prepare("SELECT * FROM requests WHERE id IN ({$reqPh}) ORDER BY id ASC FOR UPDATE");
        $lockReqStmt->execute($allReqIdsToLock);
        $lockedRequests = [];
        foreach ($lockReqStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
            $lockedRequests[(int)$lr['id']] = $lr;
        }

        $targetReq = $lockedRequests[$requestId] ?? null;
        if (!$targetReq || (int)$targetReq['project_id'] !== $projectId) {
            throw new RuntimeException('Pengajuan tidak ditemukan.');
        }
        $currentStatus = (string)$targetReq['status'];
        $reqNumber = (string)($targetReq['request_number'] ?? ('REQ#' . $requestId));

        if ($action === 'pm_approve') {
            if ($currentStatus !== 'pending') {
                throw new RuntimeException("Pengajuan {$reqNumber} tidak berstatus menunggu review PM (status saat ini: {$currentStatus}).");
            }
            $upd = $conn->prepare("
                UPDATE requests
                SET status = 'pm_approved', pm_approved_by = ?, pm_approved_at = NOW(), pm_notes = ?
                WHERE id = ? AND status = 'pending'
            ");
            $upd->execute([$actorUserId, $notes !== '' ? $notes : null, $requestId]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException("Gagal memperbarui status PM approval pada pengajuan {$reqNumber}.");
            }
            if ($startedTx) $conn->commit();
            invalidateProjectAllocationCache($projectId);

            return [
                'success' => true,
                'action' => 'pm_approve',
                'request_id' => $requestId,
                'request_number' => $reqNumber,
                'deduction_total' => 0.0,
                'deduction_by_comp' => ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0],
                'message' => "Pengajuan {$reqNumber} disetujui PM dan diteruskan ke Admin untuk persetujuan final.",
            ];
        }

        if ($action === 'reject') {
            if (!in_array($currentStatus, ['pending', 'pm_approved'], true)) {
                throw new RuntimeException("Pengajuan {$reqNumber} tidak dapat ditolak karena status saat ini adalah '{$currentStatus}'.");
            }
            if ($notes === '') {
                throw new RuntimeException('Alasan penolakan wajib diisi.');
            }
            $upd = $conn->prepare("
                UPDATE requests
                SET status = 'rejected', rejection_reason = ?, admin_notes = ?, approved_by = ?, approved_at = NOW()
                WHERE id = ? AND status IN ('pending', 'pm_approved')
            ");
            $upd->execute([$notes, $notes, $actorUserId, $requestId]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException("Gagal menolak pengajuan {$reqNumber}.");
            }
            if ($startedTx) $conn->commit();
            invalidateProjectAllocationCache($projectId);

            return [
                'success' => true,
                'action' => 'reject',
                'request_id' => $requestId,
                'request_number' => $reqNumber,
                'deduction_total' => 0.0,
                'deduction_by_comp' => ['upah' => 0.0, 'material' => 0.0, 'alat' => 0.0],
                'message' => "Pengajuan {$reqNumber} telah ditolak.",
            ];
        }

        // ACTION === 'approve' (Final Approval + Strict Same-Component FIFO)
        if (!in_array($currentStatus, ['pending', 'pm_approved'], true)) {
            throw new RuntimeException("Pengajuan {$reqNumber} sudah diproses sebelumnya (status: {$currentStatus}).");
        }

        // Compute Direct Cost needs per component (excludes Non-RAB 100%)
        $needs = computeRequestDirectNeedCents($conn, $projectId, $requestId, (string)($targetReq['request_type'] ?? 'rab'));
        $needC = $needs['need_cents'];
        $totalNeedC = $needs['direct_total_cents'];

        // Verify eligible source requests from already-locked requests map
        $eligibleSourceReqIds = [];
        foreach ($lockedRequests as $rid => $lr) {
            if ($rid !== $requestId && ($lr['status'] ?? '') === 'approved' && (int)($lr['is_actualized'] ?? 0) === 1) {
                $eligibleSourceReqIds[] = $rid;
            }
        }
        sort($eligibleSourceReqIds);

        // LOCK 3: request_actuals (single table, NO JOIN, ORDER BY id ASC FOR UPDATE) BEFORE request_fifo_deductions!
        $lockedActualRows = [];
        if ($totalNeedC > 0 && !empty($eligibleSourceReqIds)) {
            $srcPh = implode(',', array_fill(0, count($eligibleSourceReqIds), '?'));
            $actStmt = $conn->prepare("
                SELECT id, request_id, remaining_upah, remaining_material, remaining_alat,
                       consumed_upah, consumed_material, consumed_alat, created_at
                FROM request_actuals
                WHERE request_id IN ({$srcPh})
                ORDER BY id ASC
                FOR UPDATE
            ");
            $actStmt->execute($eligibleSourceReqIds);
            $lockedActualRows = $actStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // LOCK 4: request_fifo_deductions (single table, ORDER BY id ASC FOR UPDATE) -> Anti Double Deduction!
        $chkLedStmt = $conn->prepare("
            SELECT id FROM request_fifo_deductions
            WHERE target_request_id = ? AND is_reversed = 0
            ORDER BY id ASC
            FOR UPDATE
        ");
        $chkLedStmt->execute([$requestId]);
        $existingActiveLedgers = $chkLedStmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($existingActiveLedgers)) {
            throw new RuntimeException("Terdeteksi ledger FIFO aktif pada pengajuan {$reqNumber}; transaksi dibatalkan untuk mencegah potongan ganda.");
        }

        // Determine effective target_week (preserving existing or accepting admin override for legacy empty target_week)
        $effectiveTargetWeek = (int)($targetReq['target_week'] ?? 0);
        $optTargetWeek = isset($options['target_week']) ? (int)$options['target_week'] : 0;
        if ($effectiveTargetWeek <= 0) {
            if ($optTargetWeek > 0) {
                $effectiveTargetWeek = $optTargetWeek;
            } elseif (($targetReq['request_type'] ?? 'rab') === 'non_rab') {
                $effectiveTargetWeek = 1;
            } else {
                throw new RuntimeException("Pengajuan {$reqNumber} belum memiliki minggu target.");
            }
        }

        // Update request status to 'approved'
        $updReq = $conn->prepare("
            UPDATE requests
            SET status = 'approved', approved_by = ?, approved_at = NOW(), admin_notes = ?,
                target_week = ?, week_number = ?
            WHERE id = ? AND status IN ('pending', 'pm_approved')
        ");
        $updReq->execute([$actorUserId, $notes !== '' ? $notes : null, $effectiveTargetWeek, $effectiveTargetWeek, $requestId]);
        if ($updReq->rowCount() !== 1) {
            throw new RuntimeException("Pengajuan {$reqNumber} gagal disetujui karena status berubah secara paralel.");
        }

        // Execute Strict Same-Component FIFO in PHP memory (sorted by created_at ASC, id ASC)
        $deductedByCompTotalC = ['upah' => 0, 'material' => 0, 'alat' => 0];
        $ledgerInsertedCount = 0;

        if ($totalNeedC > 0 && !empty($lockedActualRows)) {
            usort($lockedActualRows, function ($a, $b) {
                $cmp = strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''));
                if ($cmp !== 0) return $cmp;
                return ((int)$a['id']) <=> ((int)$b['id']);
            });

            $sourceDeductions = [];
            foreach (['upah', 'material', 'alat'] as $c) {
                $remNeed = $needC[$c];
                if ($remNeed <= 0) continue;

                foreach ($lockedActualRows as $ar) {
                    if ($remNeed <= 0) break;
                    $aid = (int)$ar['id'];
                    // Read-only availability guard (safe for 18 legacy over_consumed rows)
                    $availC = max(0, (int)round((floatval($ar['remaining_' . $c]) - floatval($ar['consumed_' . $c])) * 100));
                    if ($availC <= 0) continue;

                    $takeC = min($remNeed, $availC);
                    if ($takeC > 0) {
                        if (!isset($sourceDeductions[$aid])) {
                            $sourceDeductions[$aid] = ['upah' => 0, 'material' => 0, 'alat' => 0];
                        }
                        $sourceDeductions[$aid][$c] += $takeC;
                        $deductedByCompTotalC[$c] += $takeC;
                        $remNeed -= $takeC;
                    }
                }
            }

            // Persist mutations in deterministic actualId ASC order
            ksort($sourceDeductions);
            $updAct = $conn->prepare("
                UPDATE request_actuals
                SET consumed_upah = consumed_upah + ?,
                    consumed_material = consumed_material + ?,
                    consumed_alat = consumed_alat + ?
                WHERE id = ?
            ");
            $insLed = $conn->prepare("
                INSERT INTO request_fifo_deductions (
                    target_request_id, source_actual_id,
                    deducted_upah, deducted_material, deducted_alat, deducted_total,
                    is_reversed, active_flag, created_by
                ) VALUES (?, ?, ?, ?, ?, ?, 0, 1, ?)
            ");

            foreach ($sourceDeductions as $aid => $d) {
                $sumC = $d['upah'] + $d['material'] + $d['alat'];
                if ($sumC <= 0) continue;

                $du = round($d['upah'] / 100, 2);
                $dm = round($d['material'] / 100, 2);
                $da = round($d['alat'] / 100, 2);
                $dt = round($sumC / 100, 2);

                $updAct->execute([$du, $dm, $da, $aid]);
                $insLed->execute([$requestId, $aid, $du, $dm, $da, $dt, $actorUserId]);
                $ledgerInsertedCount++;
            }
        }

        if ($startedTx) {
            $conn->commit();
        }
        invalidateProjectAllocationCache($projectId);

        $dedTotal = round(($deductedByCompTotalC['upah'] + $deductedByCompTotalC['material'] + $deductedByCompTotalC['alat']) / 100, 2);
        $dedMsg = $dedTotal > 0 ? (' (dipotong sisa anggaran FIFO Rp ' . number_format($dedTotal, 0, ',', '.') . ')') : '';

        return [
            'success' => true,
            'action' => 'approve',
            'request_id' => $requestId,
            'request_number' => $reqNumber,
            'project_id' => $projectId,
            'project_name' => $projectName,
            'request_type' => (string)($targetReq['request_type'] ?? 'rab'),
            'deduction_total' => $dedTotal,
            'deduction_by_comp' => [
                'upah' => round($deductedByCompTotalC['upah'] / 100, 2),
                'material' => round($deductedByCompTotalC['material'] / 100, 2),
                'alat' => round($deductedByCompTotalC['alat'] / 100, 2),
            ],
            'ledger_rows' => $ledgerInsertedCount,
            'message' => "Pengajuan {$reqNumber} berhasil disetujui dan tercatat di realisasi!{$dedMsg}",
        ];
    } catch (Throwable $e) {
        if ($startedTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

// =============================================================================
// 5. FIFO REVERSAL (UNIFIED LOCK ORDER + EXACT CONSERVATION, NO GREATEST(0,...))
// =============================================================================

/**
 * Reverse all active FIFO deductions consumed by `$targetRequestId`.
 * MUST be called inside an active transaction AFTER caller has locked:
 *   1. projects (WHERE id = $projectId FOR UPDATE)
 *   2. requests (WHERE id IN (...) ORDER BY id ASC FOR UPDATE)
 *
 * Guarantees:
 *   - Lock Order: ALWAYS locks `request_actuals` (ORDER BY id ASC) BEFORE `request_fifo_deductions` (ORDER BY id ASC)
 *   - Exact Conservation: NEVER uses GREATEST(0, consumed - deducted). Pre-validates ALL components across ALL sources;
 *     if ANY single component has consumed_c < sum_deducted_c, throws FifoReversalConservationException BEFORE
 *     modifying ANY row (caller MUST rollBack & call recordFinancialAnomaly()!).
 *   - Anti Double-Reversal & Idempotency: conditional `WHERE id = ? AND is_reversed = 0` + `rowCount() === 1`,
 *     and guarded `WHERE consumed_upah >= ? AND consumed_material >= ? AND consumed_alat >= ?` + `rowCount() === 1`.
 *
 * @param PDO $pdo
 * @param int $projectId
 * @param int $targetRequestId
 * @param int $actorUserId
 * @param string $reason
 * @param array $prelockedActuals Optional map [actual_id => row] already locked FOR UPDATE in id ASC order
 * @param array $prelockedLedgers Optional list of active ledger rows for $targetRequestId already locked FOR UPDATE
 * @param string $targetRequestNumber Optional request number for diagnostics
 * @return array ['reversed_count' => int, 'reversed_total' => float, 'already_reversed' => bool]
 * @throws FifoReversalConservationException
 */
function reverseFifoDeductionsForRequest(
    PDO $pdo,
    int $projectId,
    int $targetRequestId,
    int $actorUserId,
    string $reason = 'approval_cancelled',
    array $prelockedActuals = [],
    array $prelockedLedgers = [],
    string $targetRequestNumber = ''
): array {
    $lockedActuals = $prelockedActuals;
    $lockedLedgers = $prelockedLedgers;

    if (empty($lockedActuals) && empty($lockedLedgers)) {
        // Non-locking MVCC discovery (ZERO row locks)
        $discStmt = $pdo->prepare("
            SELECT DISTINCT source_actual_id
            FROM request_fifo_deductions
            WHERE target_request_id = ? AND is_reversed = 0
            ORDER BY source_actual_id ASC
        ");
        $discStmt->execute([$targetRequestId]);
        $srcIds = array_map('intval', $discStmt->fetchAll(PDO::FETCH_COLUMN));

        // LOCK 3: request_actuals FIRST (single table, ORDER BY id ASC FOR UPDATE)
        if (!empty($srcIds)) {
            $ph = implode(',', array_fill(0, count($srcIds), '?'));
            $actStmt = $pdo->prepare("
                SELECT id, request_id, remaining_upah, remaining_material, remaining_alat,
                       consumed_upah, consumed_material, consumed_alat
                FROM request_actuals
                WHERE id IN ({$ph})
                ORDER BY id ASC
                FOR UPDATE
            ");
            $actStmt->execute($srcIds);
            foreach ($actStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                $lockedActuals[(int)$ar['id']] = $ar;
            }
        }

        // LOCK 4: request_fifo_deductions SECOND (single table, ORDER BY id ASC FOR UPDATE)
        $ledStmt = $pdo->prepare("
            SELECT * FROM request_fifo_deductions
            WHERE target_request_id = ? AND is_reversed = 0
            ORDER BY id ASC
            FOR UPDATE
        ");
        $ledStmt->execute([$targetRequestId]);
        $lockedLedgers = $ledStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Idempotent fast-path: no active ledger rows -> nothing to reverse
    if (empty($lockedLedgers)) {
        return ['reversed_count' => 0, 'reversed_total' => 0.0, 'already_reversed' => true];
    }

    // Step 1: Aggregate exact reversal requirements in integer cents & verify lock completeness
    $reqRevCents = [];
    $totalRevCents = 0;

    foreach ($lockedLedgers as $led) {
        $srcId = (int)$led['source_actual_id'];
        if (!isset($lockedActuals[$srcId])) {
            throw new FifoReversalConservationException(
                "Sumber aktualisasi ID #{$srcId} tidak ditemukan atau tidak terkunci saat reversal FIFO.",
                [
                    'project_id' => $projectId,
                    'request_id' => $targetRequestId,
                    'source_actual_id' => $srcId,
                    'anomaly_type' => 'fifo_reversal_missing_source_actual',
                    'component' => null,
                    'expected_amount' => round(floatval($led['deducted_total']), 2),
                    'actual_amount' => 0.0,
                    'actor_user_id' => $actorUserId,
                    'details' => [
                        'request_number' => $targetRequestNumber,
                        'ledger_id' => (int)$led['id'],
                        'reason' => $reason,
                    ],
                ]
            );
        }

        $duC = (int)round(floatval($led['deducted_upah']) * 100);
        $dmC = (int)round(floatval($led['deducted_material']) * 100);
        $daC = (int)round(floatval($led['deducted_alat']) * 100);
        $dtC = (int)round(floatval($led['deducted_total']) * 100);
        if (($duC + $dmC + $daC) !== $dtC) {
            throw new FifoReversalConservationException(
                "Integritas baris ledger FIFO #{$led['id']} rusak (jumlah komponen tidak sama dengan deducted_total).",
                [
                    'project_id' => $projectId,
                    'request_id' => $targetRequestId,
                    'source_actual_id' => $srcId,
                    'anomaly_type' => 'fifo_ledger_row_corruption',
                    'component' => null,
                    'expected_amount' => round($dtC / 100, 2),
                    'actual_amount' => round(($duC + $dmC + $daC) / 100, 2),
                    'actor_user_id' => $actorUserId,
                    'details' => ['request_number' => $targetRequestNumber, 'ledger_id' => (int)$led['id']],
                ]
            );
        }

        if (!isset($reqRevCents[$srcId])) {
            $reqRevCents[$srcId] = ['upah' => 0, 'material' => 0, 'alat' => 0];
        }
        $reqRevCents[$srcId]['upah'] += $duC;
        $reqRevCents[$srcId]['material'] += $dmC;
        $reqRevCents[$srcId]['alat'] += $daC;
        $totalRevCents += $dtC;
    }

    ksort($reqRevCents);

    // Step 2: STRICT EXACT CONSERVATION PRE-VALIDATION across ALL sources & ALL 3 components
    // If ANY single component fails (even while other components pass), abort BEFORE mutating any row!
    foreach ($reqRevCents as $srcId => $needC) {
        $actual = $lockedActuals[$srcId];
        foreach (['upah', 'material', 'alat'] as $c) {
            if ($needC[$c] <= 0) continue;
            $curConsumedC = (int)round(floatval($actual['consumed_' . $c]) * 100);
            if ($curConsumedC < $needC[$c]) {
                $deficitC = $needC[$c] - $curConsumedC;
                $expRp = round($needC[$c] / 100, 2);
                $actRp = round($curConsumedC / 100, 2);
                $defRp = round($deficitC / 100, 2);
                $reqLabel = $targetRequestNumber !== '' ? $targetRequestNumber : ("REQ#" . $targetRequestId);

                throw new FifoReversalConservationException(
                    "Reversal FIFO dibatalkan (audit manual diperlukan): saldo consumed_{$c} pada sumber aktualisasi #{$srcId} " .
                    "(Rp " . number_format($actRp, 2, ',', '.') . ") lebih kecil daripada nominal ledger " .
                    "(Rp " . number_format($expRp, 2, ',', '.') . ") untuk pengajuan {$reqLabel}.",
                    [
                        'project_id' => $projectId,
                        'request_id' => $targetRequestId,
                        'source_actual_id' => $srcId,
                        'anomaly_type' => 'fifo_reversal_insufficient_consumed',
                        'component' => $c,
                        'expected_amount' => $expRp,
                        'actual_amount' => $actRp,
                        'actor_user_id' => $actorUserId,
                        'details' => [
                            'request_number' => $reqLabel,
                            'source_request_id' => (int)($actual['request_id'] ?? 0),
                            'source_actual_id' => $srcId,
                            'component' => $c,
                            'consumed_cents' => $curConsumedC,
                            'ledger_deducted_cents' => $needC[$c],
                            'deficit_cents' => $deficitC,
                            'deficit_amount' => $defRp,
                            'reason' => $reason,
                        ],
                    ]
                );
            }
        }
    }

    // Step 3: Atomic Mutation (only reached if 100% sources & components passed exact conservation!)
    $updLed = $pdo->prepare("
        UPDATE request_fifo_deductions
        SET is_reversed = 1, active_flag = NULL, reversed_at = NOW(), reversed_by = ?, reversal_reason = ?
        WHERE id = ? AND is_reversed = 0
    ");
    $reversedCount = 0;
    foreach ($lockedLedgers as $led) {
        $updLed->execute([$actorUserId ?: null, $reason, (int)$led['id']]);
        if ($updLed->rowCount() !== 1) {
            throw new FifoReversalConservationException(
                "Double-reversal terdeteksi pada ledger FIFO #{$led['id']}; transaksi di-rollback.",
                [
                    'project_id' => $projectId,
                    'request_id' => $targetRequestId,
                    'source_actual_id' => (int)$led['source_actual_id'],
                    'anomaly_type' => 'fifo_double_reversal_prevented',
                    'component' => null,
                    'expected_amount' => round(floatval($led['deducted_total']), 2),
                    'actual_amount' => 0.0,
                    'actor_user_id' => $actorUserId,
                    'details' => ['ledger_id' => (int)$led['id'], 'reason' => $reason],
                ]
            );
        }
        $reversedCount++;
    }

    // Exact subtraction WITHOUT GREATEST(0, ...) + guarded WHERE clause!
    $updAct = $pdo->prepare("
        UPDATE request_actuals
        SET consumed_upah = consumed_upah - ?,
            consumed_material = consumed_material - ?,
            consumed_alat = consumed_alat - ?
        WHERE id = ?
          AND consumed_upah >= ?
          AND consumed_material >= ?
          AND consumed_alat >= ?
    ");
    foreach ($reqRevCents as $srcId => $needC) {
        $du = round($needC['upah'] / 100, 2);
        $dm = round($needC['material'] / 100, 2);
        $da = round($needC['alat'] / 100, 2);
        $updAct->execute([$du, $dm, $da, $srcId, $du, $dm, $da]);
        if ($updAct->rowCount() !== 1) {
            throw new FifoReversalConservationException(
                "Guard exact conservation gagal saat mengurangi consumed_* pada sumber aktualisasi #{$srcId}; transaksi di-rollback.",
                [
                    'project_id' => $projectId,
                    'request_id' => $targetRequestId,
                    'source_actual_id' => $srcId,
                    'anomaly_type' => 'fifo_reversal_insufficient_consumed',
                    'component' => 'guard_where',
                    'expected_amount' => round(($needC['upah'] + $needC['material'] + $needC['alat']) / 100, 2),
                    'actual_amount' => null,
                    'actor_user_id' => $actorUserId,
                    'details' => ['request_number' => $targetRequestNumber, 'need_cents' => $needC, 'reason' => $reason],
                ]
            );
        }
    }

    return [
        'reversed_count' => $reversedCount,
        'reversed_total' => round($totalRevCents / 100, 2),
        'already_reversed' => false,
    ];
}

/**
 * Shared helper for cancelRequestApproval() & deleteRequestTransaction():
 * Acquires locks strictly in unified multi-request order WITHOUT JOIN ... FOR UPDATE:
 *   1. projects FOR UPDATE
 *   2. requests IN (target, ...sources, ...downstream) ORDER BY id ASC FOR UPDATE
 *   3. request_actuals IN (ownActual, ...sourceActuals) ORDER BY id ASC FOR UPDATE
 *   4. request_fifo_deductions (target OR ownActual) ORDER BY id ASC FOR UPDATE
 */
function acquireUnifiedReversalLocks(PDO $conn, int $projectId, int $requestId): array {
    // LOCK 1: projects
    $pStmt = $conn->prepare("SELECT id FROM projects WHERE id = ? FOR UPDATE");
    $pStmt->execute([$projectId]);
    if (!$pStmt->fetch(PDO::FETCH_ASSOC)) {
        throw new RuntimeException('Proyek tidak ditemukan.');
    }

    // Non-locking MVCC discovery of ownActualId, sourceActualIds, sourceRequestIds, downstreamTargetReqIds
    $ownActStmt = $conn->prepare("SELECT id FROM request_actuals WHERE request_id = ? ORDER BY id ASC");
    $ownActStmt->execute([$requestId]);
    $ownActualIds = array_map('intval', $ownActStmt->fetchAll(PDO::FETCH_COLUMN));

    $srcLedStmt = $conn->prepare("
        SELECT DISTINCT f.source_actual_id, ra.request_id AS source_request_id
        FROM request_fifo_deductions f
        LEFT JOIN request_actuals ra ON f.source_actual_id = ra.id
        WHERE f.target_request_id = ? AND f.is_reversed = 0
    ");
    $srcLedStmt->execute([$requestId]);
    $sourceActualIds = [];
    $allReqIds = [$requestId];
    foreach ($srcLedStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sourceActualIds[] = (int)$row['source_actual_id'];
        if (!empty($row['source_request_id'])) {
            $allReqIds[] = (int)$row['source_request_id'];
        }
    }

    if (!empty($ownActualIds)) {
        $ownPh = implode(',', array_fill(0, count($ownActualIds), '?'));
        $dnStmt = $conn->prepare("
            SELECT DISTINCT target_request_id
            FROM request_fifo_deductions
            WHERE source_actual_id IN ({$ownPh}) AND is_reversed = 0
        ");
        $dnStmt->execute($ownActualIds);
        foreach ($dnStmt->fetchAll(PDO::FETCH_COLUMN) as $dnReqId) {
            $allReqIds[] = (int)$dnReqId;
        }
    }

    $allReqIds = array_values(array_unique($allReqIds));
    sort($allReqIds);
    $allActualIds = array_values(array_unique(array_merge($ownActualIds, $sourceActualIds)));
    sort($allActualIds);

    // LOCK 2: requests (single table, ORDER BY id ASC FOR UPDATE)
    $reqPh = implode(',', array_fill(0, count($allReqIds), '?'));
    $lockReqStmt = $conn->prepare("SELECT * FROM requests WHERE id IN ({$reqPh}) ORDER BY id ASC FOR UPDATE");
    $lockReqStmt->execute($allReqIds);
    $lockedRequests = [];
    foreach ($lockReqStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
        $lockedRequests[(int)$lr['id']] = $lr;
    }

    // LOCK 3: request_actuals (single table, NO JOIN, ORDER BY id ASC FOR UPDATE)
    $lockedActuals = [];
    if (!empty($allActualIds)) {
        $actPh = implode(',', array_fill(0, count($allActualIds), '?'));
        $lockActStmt = $conn->prepare("
            SELECT id, request_id, remaining_upah, remaining_material, remaining_alat,
                   consumed_upah, consumed_material, consumed_alat
            FROM request_actuals
            WHERE id IN ({$actPh})
            ORDER BY id ASC
            FOR UPDATE
        ");
        $lockActStmt->execute($allActualIds);
        foreach ($lockActStmt->fetchAll(PDO::FETCH_ASSOC) as $la) {
            $lockedActuals[(int)$la['id']] = $la;
        }
    }

    // LOCK 4: request_fifo_deductions (single table, NO JOIN, ORDER BY id ASC FOR UPDATE)
    $ledParams = [$requestId];
    $ledWhere = "target_request_id = ?";
    if (!empty($ownActualIds)) {
        $ownPh = implode(',', array_fill(0, count($ownActualIds), '?'));
        $ledWhere = "(target_request_id = ? OR source_actual_id IN ({$ownPh}))";
        $ledParams = array_merge([$requestId], $ownActualIds);
    }
    $lockLedStmt = $conn->prepare("
        SELECT * FROM request_fifo_deductions
        WHERE {$ledWhere} AND is_reversed = 0
        ORDER BY id ASC
        FOR UPDATE
    ");
    $lockLedStmt->execute($ledParams);
    $allLockedLedgers = $lockLedStmt->fetchAll(PDO::FETCH_ASSOC);

    $targetLedgers = [];
    $downstreamLedgers = [];
    $ownSet = array_flip($ownActualIds);
    foreach ($allLockedLedgers as $led) {
        if ((int)$led['target_request_id'] === $requestId) {
            $targetLedgers[] = $led;
        }
        if (isset($ownSet[(int)$led['source_actual_id']])) {
            $downstreamLedgers[] = $led;
        }
    }

    return [
        'locked_requests' => $lockedRequests,
        'locked_actuals' => $lockedActuals,
        'own_actual_ids' => $ownActualIds,
        'target_ledgers' => $targetLedgers,
        'downstream_ledgers' => $downstreamLedgers,
    ];
}

/**
 * Cancel approval of an approved request atomically with unified lock order & exact FIFO reversal.
 */
function cancelRequestApproval(
    int $requestId,
    int $actorUserId,
    string $reason = 'approval_cancelled',
    ?PDO $pdo = null
): array {
    $conn = $pdo ?? getDB();
    $preStmt = $conn->prepare("SELECT project_id FROM requests WHERE id = ?");
    $preStmt->execute([$requestId]);
    $projectId = (int)$preStmt->fetchColumn();
    if ($projectId <= 0) {
        return ['success' => false, 'message' => 'Pengajuan tidak ditemukan.'];
    }

    $startedTx = false;
    try {
        if (!$conn->inTransaction()) {
            $conn->beginTransaction();
            $startedTx = true;
        }

        $locks = acquireUnifiedReversalLocks($conn, $projectId, $requestId);
        $targetReq = $locks['locked_requests'][$requestId] ?? null;
        if (!$targetReq || (int)$targetReq['project_id'] !== $projectId) {
            throw new RuntimeException('Pengajuan tidak ditemukan.');
        }
        $reqNum = (string)($targetReq['request_number'] ?? ('REQ#' . $requestId));
        if (($targetReq['status'] ?? '') !== 'approved') {
            throw new RuntimeException("Pengajuan {$reqNum} tidak berstatus disetujui (status saat ini: {$targetReq['status']}).");
        }

        // Block if this request's own actualization is currently consumed by active downstream FIFO ledger
        if (!empty($locks['downstream_ledgers'])) {
            $dnNums = [];
            foreach ($locks['downstream_ledgers'] as $dl) {
                $dnId = (int)$dl['target_request_id'];
                $dnNums[] = $locks['locked_requests'][$dnId]['request_number'] ?? ('REQ#' . $dnId);
            }
            $dnNums = array_values(array_unique($dnNums));
            throw new RuntimeException(
                "Persetujuan {$reqNum} tidak dapat dibatalkan karena sisa aktualisasinya sedang digunakan oleh potongan FIFO pengajuan: " .
                implode(', ', $dnNums) . "."
            );
        }

        // Exact conservation FIFO reversal
        $revRes = reverseFifoDeductionsForRequest(
            $conn,
            $projectId,
            $requestId,
            $actorUserId,
            $reason,
            $locks['locked_actuals'],
            $locks['target_ledgers'],
            $reqNum
        );

        // Revert status to pending
        $upd = $conn->prepare("
            UPDATE requests
            SET status = 'pending', approved_by = NULL, approved_at = NULL
            WHERE id = ? AND status = 'approved'
        ");
        $upd->execute([$requestId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("Gagal membatalkan status persetujuan {$reqNum}.");
        }

        if ($startedTx) {
            $conn->commit();
        }
        invalidateProjectAllocationCache($projectId);

        return [
            'success' => true,
            'request_id' => $requestId,
            'request_number' => $reqNum,
            'reversed_count' => $revRes['reversed_count'],
            'reversed_total' => $revRes['reversed_total'],
            'message' => "Persetujuan pengajuan {$reqNum} berhasil dibatalkan.",
        ];
    } catch (FifoReversalConservationException $fe) {
        if ($startedTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        recordFinancialAnomaly($fe->anomalyPayload);
        return [
            'success' => false,
            'error_code' => 'FIFO_REVERSAL_INSUFFICIENT_CONSUMED',
            'anomaly' => $fe->anomalyPayload,
            'message' => $fe->getMessage(),
        ];
    } catch (Throwable $e) {
        if ($startedTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Delete a request atomically with unified lock order, downstream FIFO protection,
 * exact-conservation FIFO reversal, safe physical attachment cleanup, and cache invalidation.
 */
function deleteRequestTransaction(
    int $requestId,
    int $actorUserId = 0,
    ?PDO $pdo = null
): array {
    $conn = $pdo ?? getDB();
    $preStmt = $conn->prepare("SELECT project_id FROM requests WHERE id = ?");
    $preStmt->execute([$requestId]);
    $projectId = (int)$preStmt->fetchColumn();
    if ($projectId <= 0) {
        return ['success' => false, 'message' => 'Pengajuan tidak ditemukan.'];
    }

    $receiptDir = __DIR__ . '/../uploads/receipts/';
    $legacyDir = __DIR__ . '/../uploads/requests/';
    $actualDir = __DIR__ . '/../uploads/actuals/';
    $filesToDeleteAfterCommit = [];

    $startedTx = false;
    try {
        if (!$conn->inTransaction()) {
            $conn->beginTransaction();
            $startedTx = true;
        }

        $locks = acquireUnifiedReversalLocks($conn, $projectId, $requestId);
        $targetReq = $locks['locked_requests'][$requestId] ?? null;
        if (!$targetReq || (int)$targetReq['project_id'] !== $projectId) {
            throw new RuntimeException('Pengajuan tidak ditemukan.');
        }
        $reqNum = (string)($targetReq['request_number'] ?? ('REQ#' . $requestId));

        // Reject deletion if this request's actualization is actively used by downstream FIFO ledgers!
        if (!empty($locks['downstream_ledgers'])) {
            $dnNums = [];
            foreach ($locks['downstream_ledgers'] as $dl) {
                $dnId = (int)$dl['target_request_id'];
                $dnNums[] = $locks['locked_requests'][$dnId]['request_number'] ?? ('REQ#' . $dnId);
            }
            $dnNums = array_values(array_unique($dnNums));
            throw new RuntimeException(
                "Pengajuan {$reqNum} tidak dapat dihapus karena sisa aktualisasinya masih digunakan oleh potongan FIFO pengajuan: " .
                implode(', ', $dnNums) . "."
            );
        }

        // Exact conservation FIFO reversal BEFORE deleting rows
        $revRes = reverseFifoDeductionsForRequest(
            $conn,
            $projectId,
            $requestId,
            $actorUserId,
            'request_deleted',
            $locks['locked_actuals'],
            $locks['target_ledgers'],
            $reqNum
        );

        // Collect physical attachment paths to delete AFTER commit
        $raStmt = $conn->prepare("SELECT filename FROM request_attachments WHERE request_id = ?");
        $raStmt->execute([$requestId]);
        foreach ($raStmt->fetchAll(PDO::FETCH_COLUMN) as $fn) {
            if ($fn) {
                $filesToDeleteAfterCommit[] = ['file' => $receiptDir . $fn, 'roots' => [$receiptDir]];
                $filesToDeleteAfterCommit[] = ['file' => $legacyDir . $fn, 'roots' => [$legacyDir]];
            }
        }

        if (!empty($locks['own_actual_ids'])) {
            $ownPh = implode(',', array_fill(0, count($locks['own_actual_ids']), '?'));
            $aaStmt = $conn->prepare("SELECT filename FROM request_actual_attachments WHERE request_actual_id IN ({$ownPh})");
            $aaStmt->execute($locks['own_actual_ids']);
            foreach ($aaStmt->fetchAll(PDO::FETCH_COLUMN) as $fn) {
                if ($fn) {
                    $filesToDeleteAfterCommit[] = ['file' => $actualDir . $fn, 'roots' => [$actualDir]];
                }
            }
            $conn->prepare("DELETE FROM request_actual_attachments WHERE request_actual_id IN ({$ownPh})")->execute($locks['own_actual_ids']);
        }

        $conn->prepare("DELETE FROM request_actuals WHERE request_id = ?")->execute([$requestId]);
        $conn->prepare("DELETE FROM request_attachments WHERE request_id = ?")->execute([$requestId]);
        $conn->prepare("DELETE FROM request_items WHERE request_id = ?")->execute([$requestId]);
        $delReq = $conn->prepare("DELETE FROM requests WHERE id = ?");
        $delReq->execute([$requestId]);
        if ($delReq->rowCount() !== 1) {
            throw new RuntimeException("Gagal menghapus pengajuan {$reqNum}.");
        }

        if ($startedTx) {
            $conn->commit();
        }

        // Safely remove physical files AFTER commit
        foreach ($filesToDeleteAfterCommit as $fEntry) {
            safeUnlinkUploadFile($fEntry['file'], $fEntry['roots']);
        }
        invalidateProjectAllocationCache($projectId);

        return [
            'success' => true,
            'request_id' => $requestId,
            'request_number' => $reqNum,
            'reversed_count' => $revRes['reversed_count'],
            'reversed_total' => $revRes['reversed_total'],
            'message' => "Pengajuan {$reqNum} berhasil dihapus.",
        ];
    } catch (FifoReversalConservationException $fe) {
        if ($startedTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        recordFinancialAnomaly($fe->anomalyPayload);
        return [
            'success' => false,
            'error_code' => 'FIFO_REVERSAL_INSUFFICIENT_CONSUMED',
            'anomaly' => $fe->anomalyPayload,
            'message' => $fe->getMessage(),
        ];
    } catch (Throwable $e) {
        if ($startedTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

// =============================================================================
// 6. SAVE ACTUALIZATION TRANSACTION (STRICT UPPER & ACTIVE-LEDGER LOWER BOUNDS)
// =============================================================================

/**
 * Save or update actualization (remaining_upah/material/alat + attachments) in ONE atomic transaction.
 *
 * Lock Order:
 *   1. projects FOR UPDATE
 *   2. requests FOR UPDATE
 *   3. request_actuals (WHERE request_id = ? ORDER BY id ASC FOR UPDATE)
 *   4. request_fifo_deductions (WHERE source_actual_id = ? AND is_reversed = 0 ORDER BY id ASC FOR UPDATE)
 *
 * Validations:
 *   - Upper bound per component strictly <= Direct Cost total of that component (excludes Non-RAB!)
 *   - Lower bound per component strictly >= M_c = max(L_c, min(existing.consumed_c, existing.remaining_c))
 *     where L_c = sum of active FIFO ledger deductions referencing this source_actual_id.
 *     Rejects with explicit minimum floor and downstream request numbers!
 */
function saveActualizationTransaction(
    int $requestId,
    array $data,
    ?array $files,
    int $actorUserId,
    ?PDO $pdo = null,
    bool $allowNonUploadedForTest = false
): array {
    $conn = $pdo ?? getDB();
    $preStmt = $conn->prepare("SELECT project_id FROM requests WHERE id = ?");
    $preStmt->execute([$requestId]);
    $projectId = (int)$preStmt->fetchColumn();
    if ($projectId <= 0) {
        return ['success' => false, 'message' => 'Pengajuan tidak ditemukan.'];
    }
    if (isset($data['expected_project_id']) && (int)$data['expected_project_id'] > 0 && (int)$data['expected_project_id'] !== $projectId) {
        return ['success' => false, 'message' => 'Pengajuan tidak ditemukan pada proyek ini.'];
    }

    $parseNum = function ($val): float {
        if (is_int($val) || is_float($val)) return (float)$val;
        if (function_exists('parseNumber')) return floatval(parseNumber($val));
        return floatval(str_replace(',', '.', str_replace('.', '', (string)$val)));
    };

    $remUpah = round(max(0.0, $parseNum($data['remaining_upah'] ?? 0)), 2);
    $remMat  = round(max(0.0, $parseNum($data['remaining_material'] ?? 0)), 2);
    $remAlat = round(max(0.0, $parseNum($data['remaining_alat'] ?? 0)), 2);

    $newRemCents = [
        'upah' => (int)round($remUpah * 100),
        'material' => (int)round($remMat * 100),
        'alat' => (int)round($remAlat * 100),
    ];

    $notesUpah = mb_substr(trim((string)($data['notes_upah'] ?? '')), 0, 1000, 'UTF-8');
    $notesMat  = mb_substr(trim((string)($data['notes_material'] ?? '')), 0, 1000, 'UTF-8');
    $notesAlat = mb_substr(trim((string)($data['notes_alat'] ?? '')), 0, 1000, 'UTF-8');
    $deletedAttIds = [];
    if (!empty($data['deleted_attachment_ids'])) {
        $rawDel = is_string($data['deleted_attachment_ids'])
            ? json_decode($data['deleted_attachment_ids'], true)
            : $data['deleted_attachment_ids'];
        if (is_array($rawDel)) {
            foreach ($rawDel as $did) {
                if ((int)$did > 0) $deletedAttIds[] = (int)$did;
            }
        }
    }
    $customNames = is_array($data['attachment_custom_names'] ?? null) ? $data['attachment_custom_names'] : [];

    $actualUploadDir = __DIR__ . '/../uploads/actuals/';
    $createdFiles = [];
    $filesToDeleteAfterCommit = [];

    $startedTx = false;
    try {
        if (!$conn->inTransaction()) {
            $conn->beginTransaction();
            $startedTx = true;
        }

        // LOCK 1: projects FOR UPDATE
        $pStmt = $conn->prepare("SELECT id FROM projects WHERE id = ? FOR UPDATE");
        $pStmt->execute([$projectId]);
        if (!$pStmt->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Proyek tidak ditemukan.');
        }

        // LOCK 2: requests FOR UPDATE
        $rStmt = $conn->prepare("SELECT * FROM requests WHERE id = ? FOR UPDATE");
        $rStmt->execute([$requestId]);
        $req = $rStmt->fetch(PDO::FETCH_ASSOC);
        if (!$req || (int)$req['project_id'] !== $projectId) {
            throw new RuntimeException('Pengajuan tidak ditemukan pada proyek ini.');
        }
        if (($req['status'] ?? '') !== 'approved') {
            throw new RuntimeException('Laporan aktual hanya dapat diisi untuk pengajuan yang sudah disetujui.');
        }

        // Compute Direct Cost upper bounds strictly per component (excludes Non-RAB 100%)
        $needs = computeRequestDirectNeedCents($conn, $projectId, $requestId, (string)($req['request_type'] ?? 'rab'));
        $directCents = $needs['need_cents'];
        if ($needs['direct_total_cents'] <= 0) {
            throw new RuntimeException('Pengajuan ini tidak memiliki item Direct Cost (Upah/Material/Alat) untuk diaktualisasi.');
        }

        $compLabels = ['upah' => 'Upah', 'material' => 'Material', 'alat' => 'Alat'];
        foreach (['upah', 'material', 'alat'] as $c) {
            if ($newRemCents[$c] > $directCents[$c]) {
                throw new RuntimeException(
                    "Sisa {$compLabels[$c]} (Rp " . number_format($newRemCents[$c] / 100, 0, ',', '.') . ") " .
                    "tidak boleh melebihi total pengajuan Direct Cost {$compLabels[$c]} " .
                    "(Rp " . number_format($directCents[$c] / 100, 0, ',', '.') . ")."
                );
            }
        }

        // LOCK 3: request_actuals (ORDER BY id ASC FOR UPDATE)
        $aStmt = $conn->prepare("SELECT * FROM request_actuals WHERE request_id = ? ORDER BY id ASC FOR UPDATE");
        $aStmt->execute([$requestId]);
        $existingActual = $aStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingActual) {
            $actualId = (int)$existingActual['id'];

            // LOCK 4: request_fifo_deductions (single table, ORDER BY id ASC FOR UPDATE)
            $lStmt = $conn->prepare("
                SELECT * FROM request_fifo_deductions
                WHERE source_actual_id = ? AND is_reversed = 0
                ORDER BY id ASC
                FOR UPDATE
            ");
            $lStmt->execute([$actualId]);
            $activeLedgers = $lStmt->fetchAll(PDO::FETCH_ASSOC);

            $ledgerSumC = ['upah' => 0, 'material' => 0, 'alat' => 0];
            $downstreamReqIds = [];
            foreach ($activeLedgers as $led) {
                $ledgerSumC['upah'] += (int)round(floatval($led['deducted_upah']) * 100);
                $ledgerSumC['material'] += (int)round(floatval($led['deducted_material']) * 100);
                $ledgerSumC['alat'] += (int)round(floatval($led['deducted_alat']) * 100);
                $downstreamReqIds[] = (int)$led['target_request_id'];
            }

            $downstreamNumbers = [];
            if (!empty($downstreamReqIds)) {
                $downstreamReqIds = array_values(array_unique($downstreamReqIds));
                $dnPh = implode(',', array_fill(0, count($downstreamReqIds), '?'));
                $dnStmt = $conn->prepare("SELECT request_number FROM requests WHERE id IN ({$dnPh}) ORDER BY id ASC");
                $dnStmt->execute($downstreamReqIds);
                $downstreamNumbers = $dnStmt->fetchAll(PDO::FETCH_COLUMN);
            }

            // Validate minimum remaining floor M_c = max(L_c, min(existing.consumed_c, existing.remaining_c))
            foreach (['upah', 'material', 'alat'] as $c) {
                $exConC = (int)round(floatval($existingActual['consumed_' . $c]) * 100);
                $exRemC = (int)round(floatval($existingActual['remaining_' . $c]) * 100);
                $minFloorC = max($ledgerSumC[$c], min($exConC, $exRemC));

                if ($newRemCents[$c] < $minFloorC) {
                    $dnInfo = !empty($downstreamNumbers)
                        ? (' (telah memotong pengajuan: ' . implode(', ', $downstreamNumbers) . ')')
                        : '';
                    throw new RuntimeException(
                        "Sisa {$compLabels[$c]} tidak boleh diturunkan di bawah batas minimum terpakai FIFO sebesar " .
                        "Rp " . number_format($minFloorC / 100, 0, ',', '.') . "{$dnInfo}."
                    );
                }
            }

            $updAct = $conn->prepare("
                UPDATE request_actuals
                SET remaining_upah = ?, remaining_material = ?, remaining_alat = ?,
                    notes_upah = ?, notes_material = ?, notes_alat = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $updAct->execute([$remUpah, $remMat, $remAlat, $notesUpah, $notesMat, $notesAlat, $actualId]);
        } else {
            $insAct = $conn->prepare("
                INSERT INTO request_actuals (
                    request_id, remaining_upah, remaining_material, remaining_alat,
                    consumed_upah, consumed_material, consumed_alat,
                    notes_upah, notes_material, notes_alat, created_by
                ) VALUES (?, ?, ?, ?, 0.00, 0.00, 0.00, ?, ?, ?, ?)
            ");
            $insAct->execute([$requestId, $remUpah, $remMat, $remAlat, $notesUpah, $notesMat, $notesAlat, $actorUserId]);
            $actualId = (int)$conn->lastInsertId();
        }

        // Delete requested attachments (strictly scoped to this $actualId)
        if (!empty($deletedAttIds)) {
            $delPh = implode(',', array_fill(0, count($deletedAttIds), '?'));
            $fStmt = $conn->prepare("SELECT id, filename FROM request_actual_attachments WHERE id IN ({$delPh}) AND request_actual_id = ?");
            $fStmt->execute(array_merge($deletedAttIds, [$actualId]));
            foreach ($fStmt->fetchAll(PDO::FETCH_ASSOC) as $da) {
                $filesToDeleteAfterCommit[] = $actualUploadDir . $da['filename'];
            }
            $conn->prepare("DELETE FROM request_actual_attachments WHERE id IN ({$delPh}) AND request_actual_id = ?")
                ->execute(array_merge($deletedAttIds, [$actualId]));
        }

        // Rename existing attachments if provided (strictly scoped to this $actualId)
        if (!empty($data['existing_attachments'])) {
            $exList = is_string($data['existing_attachments'])
                ? json_decode($data['existing_attachments'], true)
                : $data['existing_attachments'];
            if (is_array($exList)) {
                $selEx = $conn->prepare("SELECT id, filename, original_name FROM request_actual_attachments WHERE id = ? AND request_actual_id = ?");
                $updEx = $conn->prepare("UPDATE request_actual_attachments SET original_name = ? WHERE id = ? AND request_actual_id = ?");
                foreach ($exList as $exAtt) {
                    if (!is_array($exAtt)) continue;
                    $exAttId = (int)($exAtt['attachment_id'] ?? 0);
                    $exCustom = trim((string)($exAtt['custom_name'] ?? ''));
                    if ($exAttId <= 0 || $exCustom === '') continue;
                    $selEx->execute([$exAttId, $actualId]);
                    $attRow = $selEx->fetch(PDO::FETCH_ASSOC);
                    if (!$attRow) continue;
                    $origExt = strtolower(pathinfo((string)($attRow['original_name'] ?: $attRow['filename']), PATHINFO_EXTENSION));
                    $cleanName = preg_replace('/[\\\\\/:\*\?"<>\|]/', '_', basename($exCustom));
                    $cleanName = mb_substr($cleanName, 0, 180, 'UTF-8');
                    $customExt = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
                    $finalName = ($origExt !== '' && $customExt !== $origExt) ? ($cleanName . '.' . $origExt) : $cleanName;
                    $updEx->execute([$finalName, $exAttId, $actualId]);
                }
            }
        }

        // Store new attachments (finfo MIME validated)
        $uploadRes = validateAndStoreRequestAttachments($files, $actualId, 'actuals', 'act', $customNames, $allowNonUploadedForTest);
        $createdFiles = array_merge($createdFiles, $uploadRes['created_paths']);
        if (!empty($uploadRes['stored'])) {
            $insAtt = $conn->prepare("
                INSERT INTO request_actual_attachments (request_actual_id, filename, original_name, file_type, file_size)
                VALUES (?, ?, ?, ?, ?)
            ");
            foreach ($uploadRes['stored'] as $st) {
                $insAtt->execute([$actualId, $st['filename'], $st['original_name'], $st['file_type'], $st['file_size']]);
            }
        }

        $conn->prepare("UPDATE requests SET is_actualized = 1 WHERE id = ?")->execute([$requestId]);

        if ($startedTx) {
            $conn->commit();
        }
        foreach ($filesToDeleteAfterCommit as $fp) {
            safeUnlinkUploadFile($fp, [$actualUploadDir]);
        }
        invalidateProjectAllocationCache($projectId);

        return [
            'success' => true,
            'request_id' => $requestId,
            'actual_id' => $actualId,
            'message' => 'Laporan aktualisasi berhasil disimpan.',
        ];
    } catch (Throwable $e) {
        if ($startedTx && $conn->inTransaction()) {
            $conn->rollBack();
        }
        foreach ($createdFiles as $cp) {
            safeUnlinkUploadFile($cp, [$actualUploadDir]);
        }
        return ['success' => false, 'message' => $e->getMessage()];
    }
}
