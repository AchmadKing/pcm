<?php
/**
 * Modal Pemilihan Mode Pengajuan Dana (Pengajuan Cepat vs Pengajuan Detail)
 * Included in:
 *   - pages/projects/tabs/requests.php
 *   - pages/requests/index.php
 */
$modalCreateBaseUrl = (isset($baseUrl) ? rtrim($baseUrl, '/') : '') . '/pages/requests/create.php';
?>
<div class="modal fade" id="modalRequestModeSelect" tabindex="-1" aria-labelledby="modalRequestModeSelectLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-light border-bottom py-3">
                <div>
                    <h5 class="modal-title fw-semibold mb-0" id="modalRequestModeSelectLabel">
                        <i class="mdi mdi-clipboard-plus-outline text-primary me-1"></i> Pilih Cara Pengisian Pengajuan Dana
                    </h5>
                    <small class="text-muted">Pilih metode input yang paling sesuai. Kedua cara akan tersinkronisasi otomatis pada proyek yang sama.</small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <!-- Option 1: Pengajuan Cepat -->
                    <div class="col-md-6">
                        <a href="#" id="btnChooseQuickMode" class="text-decoration-none text-body d-block h-100">
                            <div class="card h-100 border-2 request-mode-card" style="border-color: #dbeafe; transition: all 0.2s ease;">
                                <div class="card-body d-flex flex-column p-4">
                                    <div class="d-flex align-items-center mb-3">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center me-3"
                                             style="width: 48px; height: 48px; background: #ecfdf5; color: #059669;">
                                            <i class="mdi mdi-lightning-bolt" style="font-size: 1.6rem;"></i>
                                        </div>
                                        <div>
                                            <h6 class="fw-bold mb-0 text-dark">Pengajuan Cepat</h6>
                                            <span class="badge bg-success-subtle text-success mt-1" style="font-size: 0.72rem;">Praktis &amp; Langsung Isi</span>
                                        </div>
                                    </div>
                                    <p class="text-muted small mb-3 flex-grow-1">
                                        Cocok untuk pengisian cepat tanpa perlu memilih kategori/pekerjaan RAP atau mencocokkan Master Data. Cukup tambah baris item, pilih tipe (<strong>Upah</strong>, <strong>Material</strong>, <strong>Alat</strong>, atau <strong>Lain-lain</strong>), masukkan jumlah &amp; harga, lalu unggah nota.
                                    </p>
                                    <div class="mt-auto pt-2 border-top d-flex align-items-center justify-content-between text-success fw-semibold small">
                                        <span>Mulai Pengajuan Cepat</span>
                                        <i class="mdi mdi-arrow-right"></i>
                                    </div>
                                </div>
                            </div>
                        </a>
                    </div>

                    <!-- Option 2: Pengajuan Detail -->
                    <div class="col-md-6">
                        <a href="#" id="btnChooseDetailMode" class="text-decoration-none text-body d-block h-100">
                            <div class="card h-100 border-2 request-mode-card" style="border-color: #dbeafe; transition: all 0.2s ease;">
                                <div class="card-body d-flex flex-column p-4">
                                    <div class="d-flex align-items-center mb-3">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center me-3"
                                             style="width: 48px; height: 48px; background: #eff6ff; color: #2563eb;">
                                            <i class="mdi mdi-file-document-edit-outline" style="font-size: 1.6rem;"></i>
                                        </div>
                                        <div>
                                            <h6 class="fw-bold mb-0 text-dark">Pengajuan Detail</h6>
                                            <span class="badge bg-primary-subtle text-primary mt-1" style="font-size: 0.72rem;">Berbasis Struktur RAP</span>
                                        </div>
                                    </div>
                                    <p class="text-muted small mb-3 flex-grow-1">
                                        Pengajuan lengkap berbasis kategori &amp; subkategori pekerjaan RAP/AHSP (Borongan / Harian), terhubung dengan Master Data, pemantauan sisa volume/kuantitas, perbandingan harga RAP, serta biaya Non-RAB.
                                    </p>
                                    <div class="mt-auto pt-2 border-top d-flex align-items-center justify-content-between text-primary fw-semibold small">
                                        <span>Mulai Pengajuan Detail</span>
                                        <i class="mdi mdi-arrow-right"></i>
                                    </div>
                                </div>
                            </div>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
.request-mode-card:hover {
    border-color: #3b82f6 !important;
    transform: translateY(-2px);
    box-shadow: 0 10px 24px rgba(15, 23, 42, 0.1);
}
</style>

<script>
function openRequestModeModal(projectId, returnUrl) {
    var baseCreateUrl = <?= json_encode($modalCreateBaseUrl) ?>;
    var buildUrl = function(mode) {
        var params = new URLSearchParams();
        params.set('mode', mode);
        if (projectId && parseInt(projectId, 10) > 0) {
            params.set('project_id', String(parseInt(projectId, 10)));
        }
        if (returnUrl) {
            params.set('return_url', returnUrl);
        }
        return baseCreateUrl + '?' + params.toString();
    };
    var quickBtn = document.getElementById('btnChooseQuickMode');
    var detailBtn = document.getElementById('btnChooseDetailMode');
    if (quickBtn) quickBtn.setAttribute('href', buildUrl('quick'));
    if (detailBtn) detailBtn.setAttribute('href', buildUrl('detail'));

    var modalEl = document.getElementById('modalRequestModeSelect');
    if (modalEl && typeof bootstrap !== 'undefined') {
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
    }
}
</script>
