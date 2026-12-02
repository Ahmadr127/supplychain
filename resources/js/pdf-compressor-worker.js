/**
 * PDF Compressor — Web Worker
 *
 * Menjalankan Ghostscript (WebAssembly) di dalam Web Worker supaya halaman
 * tidak freeze saat mengompres PDF.
 *
 * Library : @okathira/ghostpdl-wasm (GhostPDL/Ghostscript 10.x, Emscripten build)
 * Lisensi : AGPL-3.0-or-later
 *
 * Protokol pesan:
 *   masuk  : { id, buffer (ArrayBuffer), preset }
 *   keluar : { id, ok: true, buffer, pagesBefore, pagesAfter }
 *          | { id, ok: false, error }
 */

import { compressPdfBytes } from './pdf-gs-core.js';

self.onmessage = async (event) => {
    const { id, buffer, preset } = event.data || {};

    if (!id) {
        return;
    }

    try {
        const result = await compressPdfBytes(new Uint8Array(buffer), preset);

        // Salin ke buffer baru agar bisa dipindahkan (transferable).
        const outBuffer = result.bytes.buffer.slice(
            result.bytes.byteOffset,
            result.bytes.byteOffset + result.bytes.byteLength
        );

        self.postMessage(
            {
                id,
                ok: true,
                buffer: outBuffer,
                pagesBefore: result.pagesBefore,
                pagesAfter: result.pagesAfter,
            },
            [outBuffer]
        );
    } catch (err) {
        self.postMessage({
            id,
            ok: false,
            error: err?.message || 'Kompresi gagal.',
        });
    }
};
