<?php
/**
 * Form Pengajuan Cepat (Quick Request)
 * Isolated partial included by pages/requests/create.php when $formMode === 'quick'.
 *
 * Rules:
 *   - ZERO category / subcategory selector
 *   - ZERO Master Data lookup
 *   - ZERO Borongan / Harian toggle
 *   - Empty item detail table initially + "Tambah Baris" button
 *   - Column "Tipe" (Upah / Material / Alat / Lain-lain) immediately right of "Nama Item"
 *   - Multi-file drag & drop receipt attachments (with resubmit preload)
 *   - CSRF token & UUID v4 idempotency_key
 */

$quickCancelUrl = !empty($_GET['return_url'])
    ? $_GET['return_url']
    : ('../projects/view.php?id=' . intval($projectId) . '&tab=requests');

$quickPreloadItems = [];
if (!empty($resubmitItems)) {
    foreach ($resubmitItems as $ri) {
        $iType = strtolower(trim((string)($ri['item_type'] ?? '')));
        if (!in_array($iType, ['upah', 'material', 'alat', 'non_rab'], true)) {
            $iType = 'non_rab';
        }
        $quickPreloadItems[] = [
            'item_name' => (string)($ri['item_name'] ?? ''),
            'item_type' => $iType,
            'quantity' => floatval($ri['coefficient'] ?? ($ri['quantity'] ?? 1)),
            'unit' => (string)($ri['unit'] ?? 'ls'),
            'unit_price' => floatval($ri['unit_price'] ?? 0),
            'notes' => (string)($ri['notes'] ?? ''),
        ];
    }
}

$quickDefaultWeek = !empty($resubmitReq)
    ? intval($resubmitReq['target_week'] ?? ($resubmitReq['week_number'] ?? 1))
    : 1;
$quickDefaultDesc = !empty($resubmitReq) ? (string)($resubmitReq['description'] ?? '') : '';
$quickIdempotencyKey = 'qk_' . bin2hex(random_bytes(16));
$quickCsrfToken = getCsrfToken();
?>

<style>
.quick-item-row td { vertical-align: middle; }
.quick-dropzone {
    border: 2px dashed #cbd5e1;
    border-radius: 10px;
    background: #f8fafc;
    padding: 22px 16px;
    text-align: center;
    cursor: pointer;
    transition: all 0.2s ease;
}
.quick-dropzone:hover, .quick-dropzone.dragover {
    border-color: #0d6efd;
    background: #eff6ff;
}
.quick-staged-card {
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 10px 12px;
    background: #fff;
}
.quick-grand-total-box {
    background: linear-gradient(135deg, #0ea5e9 0%, #2563eb 100%);
    color: #fff;
    border-radius: 10px;
    padding: 14px 20px;
}
.quick-note-wrap {
    position: relative;
    display: flex;
    align-items: center;
}
.quick-note-wrap input {
    padding-right: 26px;
}
.quick-note-expand-btn {
    position: absolute;
    right: 4px;
    top: 50%;
    transform: translateY(-50%);
    border: none;
    background: transparent;
    color: #64748b;
    padding: 0 4px;
    cursor: pointer;
}
.quick-note-expand-btn:hover { color: #0d6efd; }
</style>

<div class="row">
    <div class="col-12">
        <?php if (!empty($resubmitReq)): ?>
        <div class="alert alert-warning d-flex align-items-center mb-3">
            <i class="mdi mdi-refresh me-2" style="font-size: 1.4rem;"></i>
            <div>
                <strong>Mengajukan Ulang Pengajuan <?= sanitize($resubmitReq['request_number']) ?></strong>
                <?php if (!empty($resubmitReq['rejection_reason'])): ?>
                <div class="small mt-1">Alasan penolakan sebelumnya: <em><?= sanitize($resubmitReq['rejection_reason']) ?></em></div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <form id="quickRequestForm" novalidate>
            <input type="hidden" id="quick-project-id" value="<?= intval($projectId) ?>">
            <input type="hidden" id="quick-entry-mode" value="quick">
            <input type="hidden" id="quick-idempotency-key" value="<?= sanitize($quickIdempotencyKey) ?>">
            <input type="hidden" id="quick-resubmit-id" value="<?= intval($resubmitId) ?>">
            <input type="hidden" id="quick-csrf-token" value="<?= sanitize($quickCsrfToken) ?>">

            <!-- Card 1: Informasi Pengajuan Dana -->
            <div class="card mb-3">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0"><i class="mdi mdi-information-outline text-primary me-1"></i> Informasi Pengajuan Dana</h6>
                    <span class="badge bg-light text-dark border">Proyek: <?= sanitize($project['name']) ?></span>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Pengaju</label>
                            <input type="text" class="form-control form-control-sm bg-light" value="<?= sanitize(getCurrentUserName() ?: ($_SESSION['username'] ?? '-')) ?>" readonly>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold required" for="quick-target-week">Minggu Target</label>
                            <?php if (!empty($weeklyRanges)): ?>
                            <select class="form-select form-select-sm" id="quick-target-week" required>
                                <?php foreach ($weeklyRanges as $idx => $wr):
                                    $wkNum = $idx + 1;
                                    $label = "Minggu {$wkNum} (" . date('d M', strtotime($wr['start'])) . " - " . date('d M Y', strtotime($wr['end'])) . ")";
                                ?>
                                <option value="<?= $wkNum ?>" <?= $wkNum === $quickDefaultWeek ? 'selected' : '' ?>><?= sanitize($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php else: ?>
                            <input type="number" class="form-control form-control-sm" id="quick-target-week" min="1" step="1" value="<?= max(1, $quickDefaultWeek) ?>" required>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold" for="quick-description">Keterangan</label>
                            <input type="text" class="form-control form-control-sm" id="quick-description" maxlength="2000"
                                   placeholder="Opsional, misal: Pengajuan kebutuhan lapangan minggu ini"
                                   value="<?= sanitize($quickDefaultDesc) ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 2: Detail Item Pengajuan -->
            <div class="card mb-3">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0"><i class="mdi mdi-format-list-bulleted text-success me-1"></i> Detail Item Pengajuan</h6>
                    <button type="button" class="btn btn-sm btn-success" id="quick-btn-add-row">
                        <i class="mdi mdi-plus"></i> Tambah Baris
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm mb-0" id="quick-items-table">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width: 42px;">#</th>
                                    <th style="min-width: 220px;">Nama Item <span class="text-danger">*</span></th>
                                    <th style="width: 145px;">Tipe <span class="text-danger">*</span></th>
                                    <th class="text-end" style="width: 115px;">Kuantitas <span class="text-danger">*</span></th>
                                    <th style="width: 105px;">Satuan</th>
                                    <th class="text-end" style="width: 160px;">Harga Satuan (Rp) <span class="text-danger">*</span></th>
                                    <th class="text-end" style="width: 165px;">Total Harga (Rp)</th>
                                    <th style="min-width: 170px;">Catatan / Keterangan</th>
                                    <th class="text-center" style="width: 55px;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody id="quick-items-tbody">
                                <tr id="quick-empty-row">
                                    <td colspan="9" class="text-center text-muted py-4">
                                        <i class="mdi mdi-table-plus d-block mb-1" style="font-size: 1.8rem; opacity: 0.6;"></i>
                                        Belum ada item ditambahkan. Klik <strong>Tambah Baris</strong> untuk mulai mengisi pengajuan.
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="table-light fw-bold">
                                    <td colspan="6" class="text-end py-2">TOTAL PENGAJUAN</td>
                                    <td class="text-end py-2 text-primary" id="quick-grand-total-cell">Rp 0,00</td>
                                    <td colspan="2"></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <datalist id="quick-unit-suggestions">
                <option value="ls">
                <option value="bh">
                <option value="pcs">
                <option value="unit">
                <option value="sak">
                <option value="m'">
                <option value="m2">
                <option value="m3">
                <option value="kg">
                <option value="btg">
                <option value="lbr">
                <option value="set">
                <option value="OH">
                <option value="org">
                <option value="hari">
                <option value="jam">
                <option value="rit">
                <option value="truk">
            </datalist>

            <!-- Card 3: Lampiran Nota / Bukti Transaksi -->
            <div class="card mb-3">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0"><i class="mdi mdi-paperclip text-info me-1"></i> Lampiran Nota / Bukti Transaksi</h6>
                    <small class="text-muted">JPG, PNG, WEBP, PDF &bull; Maks 5 MB/file (maks 20 file)</small>
                </div>
                <div class="card-body">
                    <div class="quick-dropzone mb-3" id="quick-dropzone">
                        <i class="mdi mdi-cloud-upload-outline text-primary" style="font-size: 2rem;"></i>
                        <div class="fw-semibold mt-1">Klik atau tarik file nota ke sini</div>
                        <small class="text-muted">Mendukung banyak file sekaligus; Anda dapat mengubah nama atau mempratinjau sebelum kirim.</small>
                        <input type="file" id="quick-file-input" class="d-none" multiple accept=".jpg,.jpeg,.png,.webp,.pdf">
                    </div>
                    <div id="quick-staged-files-list" class="row g-2"></div>
                </div>
            </div>

            <!-- Action Footer -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div class="quick-grand-total-box flex-grow-1" style="max-width: 380px;">
                        <div class="small opacity-75">Total Pengajuan Dana</div>
                        <div class="fs-4 fw-bold" id="quick-grand-total-banner">Rp 0,00</div>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="<?= sanitize($quickCancelUrl) ?>" class="btn btn-outline-secondary">
                            <i class="mdi mdi-arrow-left"></i> Batal
                        </a>
                        <button type="submit" class="btn btn-primary px-4" id="quick-btn-submit">
                            <i class="mdi mdi-send"></i> Kirim Pengajuan
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Quick Note Modal Editor -->
<div class="modal fade" id="quickNoteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title"><i class="mdi mdi-note-edit-outline text-primary me-1"></i> Edit Catatan Item</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <textarea class="form-control" id="quick-note-modal-textarea" rows="4" maxlength="1000" placeholder="Tulis catatan atau keterangan detail item..."></textarea>
                <div class="text-end small text-muted mt-1"><span id="quick-note-char-count">0</span>/1000</div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-primary btn-sm" id="quick-note-modal-save">Simpan Catatan</button>
            </div>
        </div>
    </div>
</div>

<!-- Quick Attachment Preview Modal -->
<div class="modal fade" id="quickPreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title" id="quick-preview-title">Pratinjau Lampiran</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center" id="quick-preview-body" style="min-height: 260px;"></div>
        </div>
    </div>
</div>

<script>
(function() {
    var quickRows = [];
    var quickStagedFiles = [];
    var quickNextRowId = 1;
    var quickActiveNoteRowId = null;
    var quickIsSubmitting = false;

    var preloadItems = <?= json_encode($quickPreloadItems, JSON_UNESCAPED_UNICODE) ?>;
    var preloadAttachments = <?= json_encode($resubmitAttachments ?? [], JSON_UNESCAPED_UNICODE) ?>;

    function formatRp(num) {
        var n = isFinite(num) ? num : 0;
        return 'Rp ' + n.toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function escapeAttr(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function parsePriceInput(raw) {
        if (typeof raw === 'number') {
            return isFinite(raw) ? raw : 0;
        }
        var cleaned = String(raw == null ? '' : raw).replace(/[^0-9.,]/g, '');
        if (!cleaned) return 0;
        // Indonesian currency format: dots are thousand separators, comma is decimal separator
        cleaned = cleaned.replace(/\./g, '').replace(',', '.');
        var v = parseFloat(cleaned);
        return isFinite(v) ? v : 0;
    }

    function formatPriceNumberForInput(val) {
        if (val === null || val === undefined || val === '') return '';
        var num = (typeof val === 'number') ? val : parsePriceInput(val);
        if (!isFinite(num) || num <= 0) return '';
        var parts = num.toFixed(2).split('.');
        var intFormatted = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        var decPart = (parts[1] || '').replace(/0+$/, '');
        return decPart ? (intFormatted + ',' + decPart) : intFormatted;
    }

    function formatQuickPriceInputEl(el) {
        if (!el) return;
        var originalVal = el.value || '';
        var originalCursor = el.selectionStart;

        var digitsBeforeCursor = (originalCursor !== null)
            ? (originalVal.slice(0, originalCursor).match(/\d/g) || []).length
            : 0;
        var hadCommaBeforeCursor = (originalCursor !== null)
            ? originalVal.slice(0, originalCursor).indexOf(',') !== -1
            : false;

        var clean = originalVal.replace(/[^\d,]/g, '');
        var parts = clean.split(',');
        var intPart = parts[0];

        if (intPart.length > 1 && intPart.charAt(0) === '0') {
            intPart = intPart.replace(/^0+/, '') || '0';
        }

        var formattedInt = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        var formatted = formattedInt;
        if (parts.length > 1) {
            formatted = (formattedInt || '0') + ',' + parts[1].slice(0, 2);
        }

        if (el.value !== formatted) {
            el.value = formatted;
            if (originalCursor !== null) {
                var newCursor = formatted.length;
                var digitsCounted = 0;
                if (digitsBeforeCursor === 0) {
                    newCursor = (hadCommaBeforeCursor && formatted.indexOf(',') !== -1)
                        ? formatted.indexOf(',') + 1
                        : ((formatted.length > 0 && formatted.charAt(0) === '0') ? 1 : 0);
                } else {
                    for (var i = 0; i < formatted.length; i++) {
                        if (/\d/.test(formatted.charAt(i))) {
                            digitsCounted++;
                        }
                        if (digitsCounted === digitsBeforeCursor) {
                            newCursor = i + 1;
                            if (hadCommaBeforeCursor && formatted.charAt(i + 1) === ',') {
                                newCursor = i + 2;
                            }
                            break;
                        }
                    }
                }
                try { el.setSelectionRange(newCursor, newCursor); } catch (err) {}
            }
        }
    }

    function addQuickRow(initial) {
        var rowId = quickNextRowId++;
        var data = {
            id: rowId,
            item_name: initial && initial.item_name ? initial.item_name : '',
            item_type: initial && initial.item_type ? initial.item_type : '',
            quantity: initial && initial.quantity ? initial.quantity : '',
            unit: initial && initial.unit ? initial.unit : '',
            unit_price: (initial && initial.unit_price !== undefined && initial.unit_price !== null && initial.unit_price !== '')
                ? formatPriceNumberForInput(initial.unit_price)
                : '',
            notes: initial && initial.notes ? initial.notes : ''
        };
        quickRows.push(data);
        renderQuickTable();
        if (!initial) {
            var nameEl = document.querySelector('tr[data-qrow="' + rowId + '"] .quick-input-name');
            if (nameEl) nameEl.focus();
        }
    }

    function removeQuickRow(rowId) {
        quickRows = quickRows.filter(function(r) { return r.id !== rowId; });
        renderQuickTable();
    }

    function updateQuickTotals() {
        var grandTotal = 0;
        quickRows.forEach(function(r) {
            var qty = parseFloat(r.quantity);
            var price = parsePriceInput(r.unit_price);
            var lineTotal = (isFinite(qty) && qty > 0 && isFinite(price) && price > 0)
                ? Math.round(qty * price * 100) / 100
                : 0;
            grandTotal = Math.round((grandTotal + lineTotal) * 100) / 100;
            var cell = document.querySelector('tr[data-qrow="' + r.id + '"] .quick-line-total');
            if (cell) cell.textContent = formatRp(lineTotal);
        });
        var tc = document.getElementById('quick-grand-total-cell');
        var tb = document.getElementById('quick-grand-total-banner');
        if (tc) tc.textContent = formatRp(grandTotal);
        if (tb) tb.textContent = formatRp(grandTotal);
    }

    function renderQuickTable() {
        var tbody = document.getElementById('quick-items-tbody');
        if (!tbody) return;
        if (quickRows.length === 0) {
            tbody.innerHTML = '<tr id="quick-empty-row"><td colspan="9" class="text-center text-muted py-4">' +
                '<i class="mdi mdi-table-plus d-block mb-1" style="font-size: 1.8rem; opacity: 0.6;"></i>' +
                'Belum ada item ditambahkan. Klik <strong>Tambah Baris</strong> untuk mulai mengisi pengajuan.' +
                '</td></tr>';
            updateQuickTotals();
            return;
        }

        var html = '';
        quickRows.forEach(function(r, idx) {
            var qtyVal = r.quantity !== '' ? r.quantity : '';
            var priceVal = r.unit_price !== '' ? r.unit_price : '';
            html += '<tr class="quick-item-row" data-qrow="' + r.id + '">' +
                '<td class="text-center text-muted">' + (idx + 1) + '</td>' +
                '<td><input type="text" class="form-control form-control-sm quick-input-name" maxlength="200" placeholder="Contoh: Semen Portland / Upah Tukang" value="' + escapeAttr(r.item_name) + '" required></td>' +
                '<td>' +
                    '<select class="form-select form-select-sm quick-input-type" required>' +
                        '<option value="">-- Pilih Tipe --</option>' +
                        '<option value="upah"' + (r.item_type === 'upah' ? ' selected' : '') + '>Upah</option>' +
                        '<option value="material"' + (r.item_type === 'material' ? ' selected' : '') + '>Material</option>' +
                        '<option value="alat"' + (r.item_type === 'alat' ? ' selected' : '') + '>Alat</option>' +
                        '<option value="non_rab"' + (r.item_type === 'non_rab' ? ' selected' : '') + '>Lain-lain</option>' +
                    '</select>' +
                '</td>' +
                '<td><input type="number" class="form-control form-control-sm text-end quick-input-qty" min="0.0001" step="any" placeholder="0" value="' + escapeAttr(qtyVal) + '" required></td>' +
                '<td><input type="text" class="form-control form-control-sm quick-input-unit" list="quick-unit-suggestions" maxlength="50" placeholder="ls" value="' + escapeAttr(r.unit) + '"></td>' +
                '<td><input type="text" inputmode="decimal" autocomplete="off" class="form-control form-control-sm text-end quick-input-price" placeholder="0" value="' + escapeAttr(priceVal) + '" required></td>' +
                '<td class="text-end fw-semibold quick-line-total">Rp 0,00</td>' +
                '<td>' +
                    '<div class="quick-note-wrap">' +
                        '<input type="text" class="form-control form-control-sm quick-input-notes" maxlength="1000" placeholder="Catatan opsional..." value="' + escapeAttr(r.notes) + '">' +
                        '<button type="button" class="quick-note-expand-btn" title="Perluas catatan"><i class="mdi mdi-arrow-expand"></i></button>' +
                    '</div>' +
                '</td>' +
                '<td class="text-center">' +
                    '<button type="button" class="btn btn-sm btn-outline-danger py-0 px-1 quick-btn-remove-row" title="Hapus baris"><i class="mdi mdi-trash-can-outline"></i></button>' +
                '</td>' +
            '</tr>';
        });
        tbody.innerHTML = html;

        // Bind events per row
        tbody.querySelectorAll('tr[data-qrow]').forEach(function(tr) {
            var rid = parseInt(tr.getAttribute('data-qrow'), 10);
            var rowObj = quickRows.find(function(x) { return x.id === rid; });
            if (!rowObj) return;

            tr.querySelector('.quick-input-name').addEventListener('input', function(e) { rowObj.item_name = e.target.value; });
            tr.querySelector('.quick-input-type').addEventListener('change', function(e) { rowObj.item_type = e.target.value; });
            tr.querySelector('.quick-input-qty').addEventListener('input', function(e) { rowObj.quantity = e.target.value; updateQuickTotals(); });
            tr.querySelector('.quick-input-unit').addEventListener('input', function(e) { rowObj.unit = e.target.value; });
            var priceInput = tr.querySelector('.quick-input-price');
            priceInput.addEventListener('input', function(e) {
                formatQuickPriceInputEl(e.target);
                rowObj.unit_price = e.target.value;
                updateQuickTotals();
            });
            priceInput.addEventListener('keydown', function(e) {
                if (e.key === 'Backspace' && this.selectionStart === this.selectionEnd && this.selectionStart > 0) {
                    if (this.value.charAt(this.selectionStart - 1) === '.') {
                        e.preventDefault();
                        var pos = this.selectionStart;
                        this.value = this.value.slice(0, pos - 2) + this.value.slice(pos - 1);
                        try { this.setSelectionRange(pos - 2, pos - 2); } catch (err) {}
                        formatQuickPriceInputEl(this);
                        rowObj.unit_price = this.value;
                        updateQuickTotals();
                    }
                }
            });
            priceInput.addEventListener('blur', function(e) {
                if (e.target.value && e.target.value.slice(-1) === ',') {
                    e.target.value = e.target.value.slice(0, -1);
                    rowObj.unit_price = e.target.value;
                    updateQuickTotals();
                }
            });
            tr.querySelector('.quick-input-notes').addEventListener('input', function(e) { rowObj.notes = e.target.value; });
            tr.querySelector('.quick-btn-remove-row').addEventListener('click', function() { removeQuickRow(rid); });
            tr.querySelector('.quick-note-expand-btn').addEventListener('click', function() {
                quickActiveNoteRowId = rid;
                var ta = document.getElementById('quick-note-modal-textarea');
                var cc = document.getElementById('quick-note-char-count');
                ta.value = rowObj.notes || '';
                cc.textContent = String(ta.value.length);
                bootstrap.Modal.getOrCreateInstance(document.getElementById('quickNoteModal')).show();
            });
        });

        updateQuickTotals();
    }

    // Attachments Staging
    function addQuickFiles(fileList) {
        var allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
        var maxPerFile = 5 * 1024 * 1024;
        var maxFiles = 20;
        Array.prototype.forEach.call(fileList, function(file) {
            if (quickStagedFiles.length >= maxFiles) {
                alert('Maksimal ' + maxFiles + ' lampiran per pengajuan.');
                return;
            }
            var ext = (file.name.split('.').pop() || '').toLowerCase();
            if (allowedExts.indexOf(ext) === -1) {
                alert('File "' + file.name + '" ditolak. Hanya JPG, PNG, WEBP, dan PDF yang diizinkan.');
                return;
            }
            if (file.size > maxPerFile) {
                alert('File "' + file.name + '" melebihi ukuran maksimal 5 MB.');
                return;
            }
            var baseName = file.name.replace(/\.[^/.]+$/, '');
            var isImg = ['jpg', 'jpeg', 'png', 'webp'].indexOf(ext) !== -1;
            quickStagedFiles.push({
                uid: 'new_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8),
                isExisting: false,
                file: file,
                customName: baseName,
                extension: ext,
                isImage: isImg,
                isPdf: ext === 'pdf',
                fileSize: file.size,
                previewUrl: URL.createObjectURL(file)
            });
        });
        renderQuickAttachments();
    }

    function renderQuickAttachments() {
        var list = document.getElementById('quick-staged-files-list');
        if (!list) return;
        if (quickStagedFiles.length === 0) {
            list.innerHTML = '';
            return;
        }
        var html = '';
        quickStagedFiles.forEach(function(item) {
            var kb = item.fileSize ? (Math.round(item.fileSize / 102.4) / 10) + ' KB' : '';
            var iconHtml = item.isPdf
                ? '<i class="mdi mdi-file-pdf-box text-danger" style="font-size: 2rem;"></i>'
                : '<img src="' + escapeAttr(item.previewUrl) + '" alt="" style="width:42px;height:42px;object-fit:cover;border-radius:6px;">';
            html += '<div class="col-md-6" data-qfile="' + escapeAttr(item.uid) + '">' +
                '<div class="quick-staged-card d-flex align-items-center gap-2">' +
                    '<div class="flex-shrink-0">' + iconHtml + '</div>' +
                    '<div class="flex-grow-1 min-w-0">' +
                        '<div class="input-group input-group-sm">' +
                            '<input type="text" class="form-control quick-att-name" value="' + escapeAttr(item.customName) + '" maxlength="180">' +
                            '<span class="input-group-text">.' + escapeAttr(item.extension) + '</span>' +
                        '</div>' +
                        '<small class="text-muted">' + escapeAttr(kb) + (item.isExisting ? ' &bull; Lampiran sebelumnya' : '') + '</small>' +
                    '</div>' +
                    '<div class="d-flex gap-1 flex-shrink-0">' +
                        '<button type="button" class="btn btn-sm btn-outline-info py-0 px-1 quick-att-preview" title="Pratinjau"><i class="mdi mdi-eye"></i></button>' +
                        '<button type="button" class="btn btn-sm btn-outline-danger py-0 px-1 quick-att-remove" title="Hapus"><i class="mdi mdi-close"></i></button>' +
                    '</div>' +
                '</div>' +
            '</div>';
        });
        list.innerHTML = html;

        list.querySelectorAll('[data-qfile]').forEach(function(col) {
            var uid = col.getAttribute('data-qfile');
            var entry = quickStagedFiles.find(function(x) { return x.uid === uid; });
            if (!entry) return;
            col.querySelector('.quick-att-name').addEventListener('input', function(e) { entry.customName = e.target.value; });
            col.querySelector('.quick-att-remove').addEventListener('click', function() {
                if (!entry.isExisting && entry.previewUrl) {
                    try { URL.revokeObjectURL(entry.previewUrl); } catch (e) {}
                }
                quickStagedFiles = quickStagedFiles.filter(function(x) { return x.uid !== uid; });
                renderQuickAttachments();
            });
            col.querySelector('.quick-att-preview').addEventListener('click', function() {
                var titleEl = document.getElementById('quick-preview-title');
                var bodyEl = document.getElementById('quick-preview-body');
                titleEl.textContent = (entry.customName || 'Lampiran') + '.' + entry.extension;
                if (entry.isPdf) {
                    bodyEl.innerHTML = '<iframe src="' + escapeAttr(entry.previewUrl) + '" style="width:100%;height:70vh;border:none;"></iframe>';
                } else {
                    bodyEl.innerHTML = '<img src="' + escapeAttr(entry.previewUrl) + '" class="img-fluid rounded" style="max-height:70vh;">';
                }
                bootstrap.Modal.getOrCreateInstance(document.getElementById('quickPreviewModal')).show();
            });
        });
    }

    // Wire UI events
    document.getElementById('quick-btn-add-row').addEventListener('click', function() {
        addQuickRow(null);
    });

    var noteTa = document.getElementById('quick-note-modal-textarea');
    noteTa.addEventListener('input', function() {
        document.getElementById('quick-note-char-count').textContent = String(noteTa.value.length);
    });
    document.getElementById('quick-note-modal-save').addEventListener('click', function() {
        if (quickActiveNoteRowId !== null) {
            var r = quickRows.find(function(x) { return x.id === quickActiveNoteRowId; });
            if (r) {
                r.notes = noteTa.value;
                var inp = document.querySelector('tr[data-qrow="' + r.id + '"] .quick-input-notes');
                if (inp) inp.value = r.notes;
            }
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('quickNoteModal')).hide();
    });

    var dz = document.getElementById('quick-dropzone');
    var fi = document.getElementById('quick-file-input');
    dz.addEventListener('click', function() { fi.click(); });
    fi.addEventListener('change', function(e) {
        if (e.target.files && e.target.files.length) {
            addQuickFiles(e.target.files);
            fi.value = '';
        }
    });
    dz.addEventListener('dragover', function(e) { e.preventDefault(); dz.classList.add('dragover'); });
    dz.addEventListener('dragleave', function() { dz.classList.remove('dragover'); });
    dz.addEventListener('drop', function(e) {
        e.preventDefault();
        dz.classList.remove('dragover');
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
            addQuickFiles(e.dataTransfer.files);
        }
    });

    // Submit handler
    document.getElementById('quickRequestForm').addEventListener('submit', function(e) {
        e.preventDefault();
        if (quickIsSubmitting) return;

        var targetWeek = parseInt(document.getElementById('quick-target-week').value, 10);
        if (!targetWeek || targetWeek < 1) {
            alert('Minggu target wajib diisi.');
            return;
        }
        if (quickRows.length === 0) {
            alert('Tambahkan minimal satu baris item terlebih dahulu.');
            return;
        }

        var payloadItems = [];
        for (var i = 0; i < quickRows.length; i++) {
            var r = quickRows[i];
            var rowNo = i + 1;
            var name = String(r.item_name || '').trim();
            var type = String(r.item_type || '').trim();
            var qty = parseFloat(r.quantity);
            var price = parsePriceInput(r.unit_price);
            if (!name) { alert('Baris #' + rowNo + ': Nama item wajib diisi.'); return; }
            if (['upah', 'material', 'alat', 'non_rab'].indexOf(type) === -1) {
                alert('Baris #' + rowNo + ': Tipe item wajib dipilih (Upah, Material, Alat, atau Lain-lain).');
                return;
            }
            if (!isFinite(qty) || qty < 0.0001) { alert('Baris #' + rowNo + ': Kuantitas harus lebih dari 0.'); return; }
            if (!isFinite(price) || price < 0.01) { alert('Baris #' + rowNo + ': Harga satuan harus lebih dari 0.'); return; }

            payloadItems.push({
                item_name: name,
                item_type: type,
                quantity: qty,
                unit: String(r.unit || '').trim() || 'ls',
                unit_price: price,
                notes: String(r.notes || '').trim()
            });
        }

        quickIsSubmitting = true;
        var btn = document.getElementById('quick-btn-submit');
        var origBtnHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Mengirim...';

        var projectId = document.getElementById('quick-project-id').value;
        var formData = new FormData();
        formData.append('action', 'save_request');
        formData.append('entry_mode', 'quick');
        formData.append('project_id', projectId);
        formData.append('target_week', String(targetWeek));
        formData.append('description', document.getElementById('quick-description').value || '');
        formData.append('idempotency_key', document.getElementById('quick-idempotency-key').value);
        formData.append('resubmit_id', document.getElementById('quick-resubmit-id').value);
        formData.append('csrf_token', document.getElementById('quick-csrf-token').value);
        formData.append('items', JSON.stringify(payloadItems));

        var existingAtts = [];
        quickStagedFiles.forEach(function(st) {
            if (st.isExisting && st.attachment_id) {
                existingAtts.push({ attachment_id: st.attachment_id, custom_name: st.customName || '' });
            } else if (st.file) {
                formData.append('attachments[]', st.file);
                formData.append('attachment_names[]', st.customName || '');
            }
        });
        if (existingAtts.length > 0) {
            formData.append('existing_attachments', JSON.stringify(existingAtts));
        }

        fetch('create.php?project_id=' + encodeURIComponent(projectId), {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            body: formData
        })
        .then(function(resp) { return resp.json(); })
        .then(function(res) {
            if (res && res.success) {
                window.location.href = res.redirect || <?= json_encode($quickCancelUrl) ?>;
            } else {
                alert((res && res.message) ? res.message : 'Gagal mengirim pengajuan.');
                quickIsSubmitting = false;
                btn.disabled = false;
                btn.innerHTML = origBtnHtml;
            }
        })
        .catch(function() {
            alert('Terjadi kesalahan jaringan saat mengirim pengajuan. Silakan coba lagi.');
            quickIsSubmitting = false;
            btn.disabled = false;
            btn.innerHTML = origBtnHtml;
        });
    });

    // Preload resubmit items & attachments if resubmitting a rejected quick request
    if (Array.isArray(preloadItems) && preloadItems.length > 0) {
        preloadItems.forEach(function(pi) { addQuickRow(pi); });
    }
    if (Array.isArray(preloadAttachments) && preloadAttachments.length > 0) {
        preloadAttachments.forEach(function(pa) {
            quickStagedFiles.push({
                uid: pa.id || ('existing_' + pa.attachment_id),
                isExisting: true,
                attachment_id: pa.attachment_id,
                customName: pa.customName || '',
                extension: pa.extension || '',
                isImage: !!pa.isImage,
                isPdf: !!pa.isPdf,
                fileSize: pa.fileSize || 0,
                previewUrl: pa.previewUrl || ''
            });
        });
        renderQuickAttachments();
    }
})();
</script>
