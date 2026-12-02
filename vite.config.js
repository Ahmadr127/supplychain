import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                // PDF compressor (Ghostscript WASM) — di-bundle agar worker
                // dan gs.wasm tersedia sebagai aset lokal, bukan dari CDN.
                'resources/js/pdf-compressor.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
