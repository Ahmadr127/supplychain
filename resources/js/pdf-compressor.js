/**
 * PDF Compressor — modul publik
 *
 * Kompresi PDF di browser memakai Ghostscript WebAssembly
 * (@okathira/ghostpdl-wasm, lisensi AGPL-3.0-or-later).
 * Seluruh proses berjalan di klien; tidak ada file yang dikirim ke server
 * untuk dikompres.
 *
 * Modul ini di-bundle oleh Vite (lihat vite.config.js) sehingga worker dan
 * gs.wasm tersedia sebagai aset lokal aplikasi.
 *
 * Pemakaian sederhana dari Blade:
 *
 *   <input type="file" name="file" accept=".pdf" onchange="compressPdf(this)">
 *
 * Atau dengan preset dan elemen status sendiri:
 *
 *   onchange="compressPdf(this, { preset: 'high', statusEl: '#status' })"
 */

// Worker dibuat dari Blob (`?worker&inline`) sehingga selalu same-origin
// dengan halaman. Script Web Worker wajib same-origin; pada `npm run dev`
// Vite menyajikan aset dari port berbeda sehingga worker berbasis URL ditolak.
import PdfCompressorWorker from './pdf-compressor-worker.js?worker&inline';
import { compressPdfBytes } from './pdf-gs-core.js';

const MB = 1024 * 1024;

/** Batas ukuran file yang diterima backend (2 MB). */
export const MAX_FILE_SIZE = 2 * MB;

export const PRESET_LABELS = {
    balanced: 'Seimbang',
    high: 'Kompresi tinggi',
};

let worker = null;
let workerBroken = false;
let sequence = 0;
const pending = new Map();

function getWorker() {
    if (worker) {
        return worker;
    }

    worker = new PdfCompressorWorker();

    worker.addEventListener('message', (event) => {
        const { id } = event.data || {};
        const job = pending.get(id);
        if (!job) {
            return;
        }
        pending.delete(id);
        if (event.data.ok) {
            job.resolve(event.data);
        } else {
            job.reject(new Error(event.data.error || 'Kompresi gagal.'));
        }
    });

    worker.addEventListener('error', (event) => {
        const error = new Error(
            event.message || 'Web Worker kompresi PDF gagal dimuat.'
        );
        pending.forEach((job) => job.reject(error));
        pending.clear();
        // Worker tidak bisa dipakai -> pakai fallback main thread berikutnya.
        workerBroken = true;
        try {
            worker.terminate();
        } catch (_) {
            /* abaikan */
        }
        worker = null;
    });

    return worker;
}

/** Format ukuran file: "5.00 MB" / "845.3 KB". */
export function formatFileSize(bytes) {
    if (!Number.isFinite(bytes) || bytes < 0) {
        return '-';
    }
    if (bytes >= MB) {
        return `${(bytes / MB).toFixed(2)} MB`;
    }
    if (bytes >= 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }
    return `${bytes} B`;
}

/** Kirim satu file ke worker, kembalikan hasil kompresi. */
function compressInWorker(file, preset) {
    return new Promise((resolve, reject) => {
        const id = ++sequence;
        pending.set(id, { resolve, reject });

        let w;
        try {
            w = getWorker();
        } catch (err) {
            pending.delete(id);
            reject(err);
            return;
        }

        file.arrayBuffer()
            .then((buffer) => {
                w.postMessage({ id, buffer, preset }, [buffer]);
            })
            .catch((err) => {
                pending.delete(id);
                reject(err);
            });
    });
}

/**
 * Kompres di main thread. Hanya dipakai sebagai fallback bila Web Worker
 * tidak tersedia (mis. aset dev disajikan dari origin lain). Halaman bisa
 * terasa berhenti sesaat, tetapi fitur tetap berjalan.
 */
async function compressOnMainThread(file, preset) {
    const inputBytes = new Uint8Array(await file.arrayBuffer());
    const result = await compressPdfBytes(inputBytes, preset);
    return {
        buffer: result.bytes.buffer.slice(
            result.bytes.byteOffset,
            result.bytes.byteOffset + result.bytes.byteLength
        ),
        pagesBefore: result.pagesBefore,
        pagesAfter: result.pagesAfter,
    };
}

/**
 * Jalankan kompresi: utamakan Web Worker, jatuh ke main thread bila gagal.
 */
async function runCompression(file, preset) {
    if (!workerBroken) {
        try {
            return await compressInWorker(file, preset);
        } catch (err) {
            // Worker gagal dimuat/berjalan -> pakai main thread.
            console.warn(
                'Web Worker kompresi PDF tidak tersedia, memakai main thread:',
                err?.message || err
            );
            workerBroken = true;
        }
    }
    return compressOnMainThread(file, preset);
}

/**
 * Kompres satu file PDF.
 *
 * @param {File} file
 * @param {{preset?: 'balanced'|'high'}} [options]
 * @returns {Promise<{
 *   ok: boolean,              // true bila file hasil kompresi dipakai
 *   file: File,               // file final (hasil kompresi atau file asli)
 *   usedOriginal: boolean,    // true bila yang dipakai file asli
 *   originalSize: number,
 *   compressedSize: number,
 *   savings: number,          // persentase 0..100
 *   status: 'compressed'|'no-reduction'|'failed'|'not-pdf',
 *   message: string
 * }>}
 */
export async function compressFile(file, options = {}) {
    const preset = options.preset === 'high' ? 'high' : 'balanced';
    const originalSize = file.size;

    const fallback = (status, message) => ({
        ok: false,
        file,
        usedOriginal: true,
        originalSize,
        compressedSize: originalSize,
        savings: 0,
        status,
        message,
    });

    const isPdf =
        file.type === 'application/pdf' ||
        /\.pdf$/i.test(file.name || '');

    if (!isPdf) {
        return fallback('not-pdf', 'File bukan PDF.');
    }

    let result;
    try {
        result = await runCompression(file, preset);
    } catch (err) {
        return fallback('failed', 'Kompresi gagal.');
    }

    const compressedSize = result.buffer.byteLength;

    // Tidak ada pengurangan ukuran -> pakai file asli.
    if (compressedSize >= originalSize) {
        return {
            ok: false,
            file,
            usedOriginal: true,
            originalSize,
            compressedSize,
            savings: 0,
            status: 'no-reduction',
            message: 'Tidak ada pengurangan ukuran.',
        };
    }

    const compressedFile = new File([result.buffer], file.name, {
        type: 'application/pdf',
        lastModified: Date.now(),
    });

    const savings = Math.round((1 - compressedSize / originalSize) * 100);

    return {
        ok: true,
        file: compressedFile,
        usedOriginal: false,
        originalSize,
        compressedSize,
        savings,
        status: 'compressed',
        message: 'Kompresi berhasil.',
        pages: result.pagesAfter,
    };
}

/**
 * Ganti isi <input type="file"> dengan file hasil kompresi.
 * Memakai DataTransfer supaya file tetap terkirim lewat multipart/form-data
 * seperti upload biasa (tanpa base64, tanpa mengubah Content-Type).
 *
 * @param {HTMLInputElement} input
 * @param {File|File[]} files  satu file atau daftar file
 */
export function replaceInputFile(input, files) {
    const list = (Array.isArray(files) ? files : [files]).filter(
        (f) => f instanceof File
    );

    const dt = new DataTransfer();
    list.forEach((f) => dt.items.add(f));
    input.files = dt.files;
}

function renderStatus(el, state) {
    if (!el) {
        return;
    }

    const colors = {
        processing: 'text-gray-600',
        success: 'text-green-700',
        warning: 'text-amber-700',
        error: 'text-red-600',
    };

    const icons = {
        processing: 'fa-spinner fa-spin',
        success: 'fa-check-circle',
        warning: 'fa-info-circle',
        error: 'fa-exclamation-triangle',
    };

    const color = colors[state.kind] || 'text-gray-600';
    const icon = icons[state.kind] || 'fa-info-circle';

    // Ringkas dalam satu baris: "Compressed 550.6 KB → 83.5 KB (85%)"
    let detail = '';
    if (state.originalSize != null) {
        detail =
            state.savings > 0
                ? ` <span class="font-semibold">${formatFileSize(state.originalSize)} → ${formatFileSize(state.compressedSize)} (${state.savings}%)</span>`
                : ` <span class="font-medium">${formatFileSize(state.originalSize)}</span>`;
    }

    el.className = `item-files-status text-[10px] leading-tight ${color} mt-0.5`;
    el.innerHTML =
        `<div class="flex items-start gap-1 min-w-0">` +
        `<i class="fas ${icon} mt-[2px] text-[9px] shrink-0"></i>` +
        `<div class="min-w-0 truncate">${state.message}${detail}</div>` +
        `</div>`;
}

function resolveStatusElement(input, explicit) {
    if (explicit) {
        return typeof explicit === 'string'
            ? document.querySelector(explicit)
            : explicit;
    }
    const scope = input.closest('[data-pdf-compressor-scope]') || document;
    return scope.querySelector('[data-pdf-compressor-status]');
}

/**
 * Handler siap pakai untuk atribut onchange pada <input type="file">.
 *
 * @param {HTMLInputElement} input
 * @param {{preset?: string, statusEl?: Element|string}} [options]
 */
export async function compressPdf(input, options = {}) {
    const statusEl = resolveStatusElement(input, options.statusEl);
    let files = Array.from(input.files || []);

    // Input tanpa atribut `multiple` hanya mengirim satu file. Batasi agar
    // status yang ditampilkan sesuai dengan yang benar-benar dikirim.
    if (!input.multiple && files.length > 1) {
        files = files.slice(0, 1);
    }

    if (files.length === 0) {
        renderStatus(statusEl, { kind: 'processing', message: '' });
        if (statusEl) statusEl.innerHTML = '';
        return null;
    }

    // Simpan file asli: kalau kompresi gagal, file inilah yang tetap dikirim.
    const originalFiles = files.slice();
    const preset = options.preset === 'high' ? 'high' : 'balanced';

    renderStatus(statusEl, {
        kind: 'processing',
        message: 'Sedang mengompres...',
    });

    const results = [];
    const finalFiles = [];
    let hasFailure = false;

    for (let i = 0; i < files.length; i++) {
        const file = files[i];

        if (files.length > 1) {
            renderStatus(statusEl, {
                kind: 'processing',
                message: `Sedang mengompres... (${i + 1}/${files.length})`,
            });
        }

        // File besar tetap dicoba dikompres: hasil kompresi justru sering
        // membuat file >2 MB lolos validasi backend (max:2048).
        const result = await compressFile(file, { preset });
        results.push(result);
        finalFiles.push(result.file);
        if (result.status === 'failed') {
            hasFailure = true;
        }
    }

    // Kembalikan file ke input: hasil kompresi bila lebih kecil, selain itu
    // file asli (termasuk saat kompresi gagal). Bila gagal mengganti, file
    // asli tetap terpasang di input sehingga upload tidak ikut gagal.
    try {
        replaceInputFile(input, finalFiles);
    } catch (err) {
        console.error('Gagal memasang file hasil kompresi:', err);
        replaceInputFile(input, originalFiles);
        if (statusEl) {
            statusEl.className = 'item-files-status text-xs text-red-600 mt-1';
            statusEl.textContent =
                'Kompresi gagal dipasang. File asli akan dikirim.';
        }
        return results;
    }

    // Ringkas status untuk ditampilkan.
    if (files.length === 1) {
        const r = results[0];
        const kind =
            r.status === 'compressed'
                ? 'success'
                : r.status === 'no-reduction'
                  ? 'warning'
                  : 'error';

        renderStatus(statusEl, {
            kind,
            message: r.message,
            originalSize: r.originalSize,
            compressedSize: r.compressedSize,
            savings: r.savings,
        });
    } else {
        const totalOriginal = results.reduce(
            (sum, r) => sum + (r.originalSize || 0),
            0
        );
        const totalFinal = finalFiles.reduce((sum, f) => sum + f.size, 0);
        const savings =
            totalOriginal > 0
                ? Math.round((1 - totalFinal / totalOriginal) * 100)
                : 0;

        renderStatus(statusEl, {
            kind: hasFailure ? 'error' : savings > 0 ? 'success' : 'warning',
            message: hasFailure
                ? 'Sebagian file gagal dikompres (memakai file asli).'
                : savings > 0
                  ? 'Kompresi berhasil.'
                  : 'Tidak ada pengurangan ukuran.',
            originalSize: totalOriginal,
            compressedSize: totalFinal,
            savings: savings > 0 ? savings : 0,
        });
    }

    return results;
}

// Diekspos ke window supaya bisa dipanggil langsung dari atribut onchange
// di Blade: onchange="compressPdf(this)".
if (typeof window !== 'undefined') {
    window.compressPdf = compressPdf;
    window.PDFCompressor = { compressFile, compressPdf, formatFileSize };
}
