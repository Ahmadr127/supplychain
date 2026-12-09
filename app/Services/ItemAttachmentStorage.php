<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * Resolusi disk untuk file lampiran item (`approval_request_item_files`).
 *
 * Lampiran baru disimpan ke disk `local` — `storage/app/private/approval_items_tmp`.
 * Lampiran lama bisa berada di disk `public` — `storage/app/public/approval_items`.
 * Karena itu pembacaan mencoba `local` lebih dulu, lalu fallback ke `public`,
 * supaya file baru maupun lama tetap bisa dilihat/diunduh.
 */
class ItemAttachmentStorage
{
    /** Urutan disk yang dicek saat mencari file. */
    private const DISKS = ['local', 'public'];

    /**
     * Cari disk yang benar-benar memiliki file pada path tersebut.
     */
    public static function find(string $path): ?FilesystemAdapter
    {
        foreach (self::DISKS as $name) {
            /** @var FilesystemAdapter $disk */
            $disk = Storage::disk($name);

            if ($disk->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    /**
     * Hapus file dari semua disk yang memilikinya.
     *
     * Dipakai saat lampiran lama diganti agar tidak menyisakan file yatim,
     * baik yang tersimpan di `local` maupun `public`.
     */
    public static function delete(string $path): void
    {
        foreach (self::DISKS as $name) {
            /** @var FilesystemAdapter $disk */
            $disk = Storage::disk($name);

            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        }
    }
}
