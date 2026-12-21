<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pemulihan role pengguna dari peta CSV hasil dump prod pre-SSO.
 *
 * Latar belakang: sebelum kontrak sinkronisasi diperbaiki, `role` ikut
 * disinkronkan dari SSO sehingga role lokal banyak yang tertimpa. Command ini
 * mengembalikan role lokal berdasarkan pemetaan `username -> nama role`
 * (bukan `role_id` mentah, jadi aman walau id role berbeda antar lingkungan).
 *
 * Pencocokan user memakai username lebih dulu. Bila username sudah tertimpa
 * nilai SSO (username termasuk field tersinkron), dipakai cadangan: NIK, lalu
 * email — masing-masing hanya dipakai bila hasilnya unik.
 *
 * Sifat: idempotent, satu transaksi, dan berhenti tanpa mengubah data bila ada
 * nama role yang tidak dikenal.
 */
class SsoRestoreRolesCommand extends Command
{
    protected $signature = 'sso:restore-roles
                            {--file= : Path file CSV peta role (kolom: username,role_name,nik,nip,email)}
                            {--dry-run : Tampilkan rencana tanpa mengubah data}
                            {--force : Lewati konfirmasi}';

    protected $description = 'Pulihkan role pengguna lokal dari peta CSV (username -> nama role)';

    public function handle(): int
    {
        $path = (string) ($this->option('file') ?: $this->defaultMapPath());

        if ($path === '' || ! is_file($path)) {
            $this->components->error('File peta role tidak ditemukan: '.($path === '' ? '(tidak ada kandidat)' : $path));
            $this->line('  Kandidat yang dicari: database/data/sso-restore-roles.csv, storage/app/sso-restore-roles.csv');
            $this->line('  Atau sebutkan path-nya lewat --file=/path/ke/restore_roles_<client>.csv.');

            return self::FAILURE;
        }

        $rows = $this->readMap($path);

        if ($rows === null) {
            return self::FAILURE;
        }

        // Validasi nama role SEBELUM mengubah apa pun (semua-atau-tidak sama sekali).
        $roleIds = Role::pluck('id', 'name')->all();
        $unknown = [];

        foreach ($rows as $row) {
            if ($row['role_name'] !== '' && ! array_key_exists($row['role_name'], $roleIds)) {
                $unknown[$row['role_name']] = true;
            }
        }

        if ($unknown !== []) {
            $this->components->error('Role berikut tidak ditemukan di tabel roles: '.implode(', ', array_keys($unknown)));

            return self::FAILURE;
        }

        [$targets, $unresolved] = $this->resolveTargets($rows);

        $planned = [];
        $noRole = 0;

        foreach ($targets as $userId => $target) {
            $user = $target['user'];
            $roleNames = $target['role_names'];
            $targetId = $roleNames === [] ? null : $roleIds[$roleNames[0]];

            if ((int) $user->role_id === (int) $targetId && ($user->role_id === null) === ($targetId === null)) {
                continue; // sudah sesuai
            }

            if ($targetId === null) {
                $noRole++;
            }

            $planned[] = [
                'user' => $user,
                'target_id' => $targetId,
                'target_name' => $roleNames === [] ? '(tanpa role)' : implode(', ', $roleNames),
                'current' => $user->role?->name ?? '(tanpa role)',
                'matched_by' => $target['matched_by'],
            ];
        }

        $table = array_map(fn ($p) => [
            $p['user']->id,
            $p['user']->username,
            $p['current'],
            $p['target_name'],
            $p['matched_by'],
        ], $planned);

        if ($table !== []) {
            $this->table(['ID', 'Username', 'Role Sekarang', 'Role Target', 'Cocok Via'], $table);
        }

        $this->info(sprintf(
            'Peta: %d baris | user terpetakan: %d | perlu diubah: %d | sudah sesuai: %d | jadi tanpa role: %d | tidak ditemukan: %d',
            count($rows),
            count($targets),
            count($planned),
            count($targets) - count($planned),
            $noRole,
            count($unresolved),
        ));

        if ($unresolved !== []) {
            $this->warn('Baris peta yang tidak bisa dipetakan ke user lokal:');
            foreach (array_slice($unresolved, 0, 20) as $u) {
                $this->line('  - '.$u);
            }
            if (count($unresolved) > 20) {
                $this->line('  ... dan '.(count($unresolved) - 20).' lainnya');
            }
        }

        if ($planned === []) {
            $this->info('Tidak ada yang perlu diubah.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info('[DRY-RUN] Tidak ada data yang diubah.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Terapkan pemulihan role di atas?', false)) {
            $this->warn('Dibatalkan.');

            return self::SUCCESS;
        }

        // Satu transaksi: semua berhasil atau tidak sama sekali.
        DB::transaction(function () use ($planned) {
            foreach ($planned as $p) {
                // Query builder: melewati observer/audit dan tidak menyentuh kolom lain.
                DB::table('users')
                    ->where('id', $p['user']->id)
                    ->update(['role_id' => $p['target_id'], 'updated_at' => now()]);
            }
        });

        $this->components->info(count($planned).' user dipulihkan role-nya.');

        return self::SUCCESS;
    }

    /**
     * Path default peta role: cari di lokasi yang ikut ter-commit lebih dulu,
     * lalu fallback ke storage/app.
     */
    protected function defaultMapPath(): string
    {
        $candidates = [
            base_path('database/data/sso-restore-roles.csv'),
            storage_path('app/sso-restore-roles.csv'),
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return $candidates[0];
    }

    /**
     * Petakan baris CSV ke user lokal.
     *
     * @param  list<array{username: string, role_name: string, nik: string, nip: string, email: string}>  $rows
     * @return array{0: array<int, array{user: User, role_names: list<string>, matched_by: string}>, 1: list<string>}
     */
    protected function resolveTargets(array $rows): array
    {
        $usernames = array_values(array_unique(array_filter(array_column($rows, 'username'))));
        $byUsername = User::withTrashed()->with('role')
            ->whereIn('username', $usernames)
            ->get()
            ->keyBy('username');

        $byNik = [];
        $niks = array_values(array_unique(array_filter(array_column($rows, 'nik'))));
        if ($niks !== []) {
            foreach (User::withTrashed()->with('role')->whereIn('nik', $niks)->get() as $u) {
                $byNik[$u->nik][] = $u;
            }
        }

        $byEmail = [];
        $emails = array_values(array_unique(array_map('mb_strtolower', array_filter(array_column($rows, 'email')))));
        if ($emails !== []) {
            foreach (User::withTrashed()->with('role')->get() as $u) {
                $key = mb_strtolower((string) $u->email);
                if ($key !== '' && in_array($key, $emails, true)) {
                    $byEmail[$key][] = $u;
                }
            }
        }

        $targets = [];
        $unresolved = [];

        foreach ($rows as $row) {
            $user = $byUsername->get($row['username']);
            $matchedBy = 'username';

            if (! $user && $row['nik'] !== '' && isset($byNik[$row['nik']]) && count($byNik[$row['nik']]) === 1) {
                $user = $byNik[$row['nik']][0];
                $matchedBy = 'nik';
            }

            if (! $user && $row['email'] !== '') {
                $key = mb_strtolower($row['email']);
                if (isset($byEmail[$key]) && count($byEmail[$key]) === 1) {
                    $user = $byEmail[$key][0];
                    $matchedBy = 'email';
                }
            }

            if (! $user) {
                $unresolved[] = sprintf(
                    '%s (role=%s, nik=%s)',
                    $row['username'],
                    $row['role_name'] === '' ? '(tanpa role)' : $row['role_name'],
                    $row['nik'] === '' ? '-' : $row['nik'],
                );

                continue;
            }

            $id = $user->id;
            if (! isset($targets[$id])) {
                $targets[$id] = ['user' => $user, 'role_names' => [], 'matched_by' => $matchedBy];
            }
            if ($row['role_name'] !== '' && ! in_array($row['role_name'], $targets[$id]['role_names'], true)) {
                $targets[$id]['role_names'][] = $row['role_name'];
            }
        }

        return [$targets, $unresolved];
    }

    /**
     * Baca CSV peta role: username,role_name,nik,nip,email.
     *
     * @return list<array{username: string, role_name: string, nik: string, nip: string, email: string}>|null
     */
    protected function readMap(string $path): ?array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            $this->components->error("Gagal membuka file: {$path}");

            return null;
        }

        $rows = [];
        $line = 0;

        while (($row = fgetcsv($handle)) !== false) {
            $line++;

            if ($line === 1 && isset($row[0]) && strtolower(trim((string) $row[0])) === 'username') {
                continue; // header
            }

            $username = trim((string) ($row[0] ?? ''));

            if ($username === '') {
                continue;
            }

            $rows[] = [
                'username' => $username,
                'role_name' => trim((string) ($row[1] ?? '')),
                'nik' => trim((string) ($row[2] ?? '')),
                'nip' => trim((string) ($row[3] ?? '')),
                'email' => trim((string) ($row[4] ?? '')),
            ];
        }

        fclose($handle);

        if ($rows === []) {
            $this->components->error("File peta role kosong atau formatnya salah: {$path}");

            return null;
        }

        return $rows;
    }
}
