/**
 * Inti kompresi PDF dengan Ghostscript WebAssembly.
 *
 * Modul ini dipakai oleh dua jalur:
 *   1. Web Worker (pdf-compressor-worker.js) — jalur utama, halaman tidak freeze.
 *   2. Fallback di main thread — dipakai hanya bila Worker tidak bisa dibuat
 *      (misalnya saat `npm run dev` karena aset disajikan dari origin lain).
 *
 * Library : @okathira/ghostpdl-wasm (GhostPDL/Ghostscript 10.x)
 * Lisensi : AGPL-3.0-or-later
 */

import loadGhostscript from '@okathira/ghostpdl-wasm';
// `?url` membuat Vite menyediakan gs.wasm sebagai aset aplikasi (lokal),
// baik saat `npm run dev` maupun hasil `npm run build`.
import gsWasmUrl from '@okathira/ghostpdl-wasm/gs.wasm?url';

/**
 * Preset kompresi. Semuanya memakai -sDEVICE=pdfwrite sehingga PDF tetap
 * berupa PDF vektor: teks tetap bisa dipilih/dicari, orientasi dan jumlah
 * halaman dipertahankan. PDF tidak pernah diubah menjadi gambar.
 */
const PRESETS = {
    // Seimbang: kualitas gambar masih bagus, pengurangan ukuran signifikan.
    balanced: {
        pdfSettings: '/ebook',
        colorDpi: 150,
        grayDpi: 150,
        monoDpi: 300,
    },
    // Kompresi tinggi: gambar lebih agresif dikompres, teks tetap utuh.
    high: {
        pdfSettings: '/screen',
        colorDpi: 110,
        grayDpi: 110,
        monoDpi: 200,
    },
};

let gsPromise = null;

/** Muat Ghostscript sekali, lalu dipakai ulang untuk kompresi berikutnya. */
export function getGhostscript() {
    if (!gsPromise) {
        // URL absolut diperlukan: di dalam Web Worker, `fetch`/XHR tidak bisa
        // memakai path relatif. `gsWasmUrl` dari Vite berupa path absolut
        // (mis. "/build/assets/gs-xxxx.wasm"), di sini dilengkapi origin.
        const wasmUrl = new URL(gsWasmUrl, self.location.href).href;

        gsPromise = loadGhostscript({
            locateFile: (path) => (path.endsWith('.wasm') ? wasmUrl : path),
        });
    }
    return gsPromise;
}

/** Cek keberadaan file di MEMFS tanpa bergantung pada analyzePath(). */
function fsExists(gs, path) {
    try {
        gs.FS.stat(path);
        return true;
    } catch (_) {
        return false;
    }
}
/** Hitung jumlah halaman dari struktur PDF (untuk verifikasi). */
function countPages(bytes) {
    let text = '';
    const chunk = 0x8000;
    for (let i = 0; i < bytes.length; i += chunk) {
        text += String.fromCharCode.apply(
            null,
            bytes.subarray(i, Math.min(i + chunk, bytes.length))
        );
    }
    const matches = text.match(/\/Type\s*\/Page(?![s])/g);
    return matches ? matches.length : 0;
}

function buildArgs(preset, inputPath, outputPath) {
    const p = PRESETS[preset] || PRESETS.balanced;

    return [
        '-sDEVICE=pdfwrite',
        `-dPDFSETTINGS=${p.pdfSettings}`,
        '-dNOPAUSE',
        '-dBATCH',
        '-dQUIET',
        '-dSAFER',
        // Kompatibilitas luas (Acrobat 6+) tanpa mengubah isi dokumen.
        '-dCompatibilityLevel=1.5',
        // --- Teks & font: tetap vektor, tetap bisa dicari ---
        '-dCompressFonts=true',
        '-dSubsetFonts=true',
        '-dEmbedAllFonts=true',
        '-dCompressStreams=true',
        // --- Gambar: satu-satunya bagian yang benar-benar "dikompres" ---
        '-dAutoFilterColorImages=false',
        '-dAutoFilterGrayImages=false',
        '-dColorImageFilter=/DCTEncode',
        '-dGrayImageFilter=/DCTEncode',
        '-dDownsampleColorImages=true',
        '-dDownsampleGrayImages=true',
        '-dDownsampleMonoImages=true',
        `-dColorImageResolution=${p.colorDpi}`,
        `-dGrayImageResolution=${p.grayDpi}`,
        `-dMonoImageResolution=${p.monoDpi}`,
        '-dColorImageDownsampleType=/Bicubic',
        '-dGrayImageDownsampleType=/Bicubic',
        '-dMonoImageDownsampleType=/Subsample',
        '-dDetectDuplicateImages=true',
        // Jangan pernah memutar/mengubah orientasi halaman.
        '-dAutoRotatePages=/None',
        `-sOutputFile=${outputPath}`,
        inputPath,
    ];
}

/**
 * Kompres PDF di memori.
 *
 * @param {Uint8Array} inputBytes
 * @param {'balanced'|'high'} preset
 * @returns {Promise<{bytes: Uint8Array, pagesBefore: number, pagesAfter: number}>}
 */
export async function compressPdfBytes(inputBytes, preset = 'balanced') {
    const gs = await getGhostscript();

    // Nama unik agar aman bila beberapa kompresi berjalan berurutan.
    const tag = Math.random().toString(36).slice(2, 10);
    const inputPath = `/in-${tag}.pdf`;
    const outputPath = `/out-${tag}.pdf`;

    try {
        gs.FS.writeFile(inputPath, inputBytes);
        const pagesBefore = countPages(inputBytes);

        let exitCode;
        try {
            exitCode = gs.callMain(buildArgs(preset, inputPath, outputPath));
        } catch (err) {
            throw new Error(
                `Ghostscript gagal: ${err?.message || err}`
            );
        }

        if (exitCode !== 0) {
            throw new Error(`Ghostscript keluar dengan kode ${exitCode}.`);
        }

        if (!fsExists(gs, outputPath)) {
            throw new Error('Ghostscript tidak menghasilkan file output.');
        }

        const outputBytes = gs.FS.readFile(outputPath);

        // Pastikan hasilnya benar-benar PDF yang valid.
        const magic = String.fromCharCode.apply(null, outputBytes.subarray(0, 5));
        if (magic !== '%PDF-') {
            throw new Error('Hasil kompresi bukan file PDF yang valid.');
        }

        const pagesAfter = countPages(outputBytes);
        if (pagesBefore > 0 && pagesAfter !== pagesBefore) {
            throw new Error(
                `Jumlah halaman berubah (${pagesBefore} -> ${pagesAfter}).`
            );
        }

        // Salin keluar dari MEMFS sebelum dibersihkan.
        return {
            bytes: new Uint8Array(outputBytes),
            pagesBefore,
            pagesAfter,
        };
    } finally {
        try {
            if (fsExists(gs, inputPath)) gs.FS.unlink(inputPath);
            if (fsExists(gs, outputPath)) gs.FS.unlink(outputPath);
        } catch (_) {
            /* abaikan */
        }
    }
}
