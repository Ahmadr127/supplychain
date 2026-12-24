<?php

namespace App\Console\Commands;

use App\Models\ApprovalRequestItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Bersihkan item lama yang ditandai needs_ts = true tetapi TS-nya tidak pernah
 * diisi, sementara item tersebut sudah melewati fase approval (in_purchasing,
 * approved, rejected, cancelled, in_release).
 *
 * Item seperti ini muncul di antrean Technical Support (karena filter antrean
 * hanya melihat needs_ts = true), padahal statusnya tidak akan pernah di-resume
 * oleh WorkflowService::completeTechnicalSupport() (hanya memproses status
 * 'pending' / 'on progress').
 *
 * Perbaikan: set needs_ts = false. Status item, riwayat step, ts_status, dan
 * ts_category_id TIDAK diubah.
 */
class CleanupLegacyTechnicalSupport extends Command
{
    protected $signature = 'approval:ts-legacy-cleanup
                            {--dry-run : Tampilkan daftar item tanpa mengubah data}
                            {--force : Lewati konfirmasi}';

    protected $description = 'Bersihkan item TS lama (needs_ts=true tapi sudah lewat fase approval) agar tidak muncul di antrean Technical Support';

    /** Status yang masih bisa dilanjutkan oleh alur TS. Jangan disentuh. */
    private const ACTIVE_STATUSES = ['pending', 'on progress'];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // Kandidat: needs_ts = true, TS belum selesai, tapi status sudah tidak aktif.
        $items = ApprovalRequestItem::with(['approvalRequest', 'tsCategory'])
            ->where('needs_ts', true)
            ->whereNotIn('status', self::ACTIVE_STATUSES)
            ->where(function ($q) {
                $q->whereNull('ts_status')
                    ->orWhere('ts_status', '!=', 'done')
                    ->orWhereNull('ts_specification')
                    ->orWhereRaw("trim(coalesce(ts_specification, '')) = ''");
            })
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            $this->info('Tidak ada item TS lama yang perlu dibersihkan.');
            return self::SUCCESS;
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '') . "Ditemukan {$items->count()} item TS lama:");

        $this->table(
            ['Item ID', 'No. Pengajuan', 'Status', 'TS Status', 'Kategori TS', 'Spesifikasi'],
            $items->map(fn (ApprovalRequestItem $item) => [
                $item->id,
                $item->approvalRequest?->request_number ?? '-',
                $item->status,
                $item->ts_status ?? 'null',
                $item->tsCategory?->name ?? '-',
                filled($item->ts_specification) ? 'ada' : 'kosong',
            ])->all()
        );

        $this->line('Tindakan: set needs_ts = false (status item, step, dan data TS lain tidak diubah).');

        if ($dryRun) {
            $this->warn('Dry run: tidak ada data yang diubah.');
            return self::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm('Lanjutkan pembersihan?', true)) {
            $this->info('Dibatalkan.');
            return self::SUCCESS;
        }

        $ids = $items->pluck('id')->all();

        DB::transaction(function () use ($ids) {
            ApprovalRequestItem::whereIn('id', $ids)->update(['needs_ts' => false]);
        });

        Log::info('approval:ts-legacy-cleanup', [
            'item_ids' => $ids,
            'count'    => count($ids),
            'user_id'  => auth()->id(),
        ]);

        $this->info('Selesai. ' . count($ids) . ' item ditandai needs_ts = false.');

        return self::SUCCESS;
    }
}
