<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sinkronisasi user dua arah dengan SSO (POST /api/sync/reconcile).
 *
 * Aturan baku (lihat /sso/integration-guide):
 * - `role` TIDAK pernah disinkronkan: role dikelola lokal oleh supplychain.
 * - `password` hanya SSO -> client (hash bcrypt ditarik dari snapshot SSO).
 * - `organization_unit` hanya SSO -> client; saat push hanya kode yang dikenal SSO.
 */
class SsoSyncCommand extends Command
{
    protected $signature = 'sso:sync {--limit=100 : Jumlah maksimum user lokal yang dipush per siklus}';

    protected $description = 'Sinkronisasi user dua arah dengan SSO (POST /api/sync/reconcile)';

    /**
     * Kode/nama unit organisasi yang dikenal SSO (huruf besar).
     * Supplychain punya 61 departemen; hanya yang ada di SSO yang dipush.
     */
    protected const SSO_UNIT_IDENTIFIERS = [
        'MUTU', 'PENMED', 'SDM', 'DIR', 'PTASP', 'PELMED', 'KEU', 'IT',
        'AKPAJ', 'LEGAL', 'DIVKEP', 'SEKR', 'UMUM', 'MARK',
    ];

    /** Alias kode/nama departemen supplychain -> identifier SSO. */
    protected const SSO_UNIT_ALIASES = [
        'KEUANGAN' => 'KEU',
        'DIREKTUR' => 'DIR',
        'SEKRETARIAT' => 'SEKR',
        'SEKRETARIA' => 'SEKR',
        'DIVISI KEPERAWATAN' => 'DIVKEP',
        'DEPARTEMEN KEUANGAN' => 'KEU',
        'DEPARTEMEN IT' => 'IT',
    ];

    public function handle(): int
    {
        if (! config('services.sso.sync_enabled')) {
            $this->components->warn('SSO_SYNC_ENABLED=false, sinkronisasi dilewati.');

            return self::SUCCESS;
        }

        $base = rtrim((string) config('services.sso.base_url'), '/');
        $clientId = (string) config('services.sso.client_id');
        $clientSecret = (string) config('services.sso.client_secret');

        if ($base === '' || $clientId === '' || $clientSecret === '') {
            $this->components->error('Konfigurasi SSO belum lengkap (SSO_BASE_URL/SSO_CLIENT_ID/SSO_CLIENT_SECRET).');

            return self::FAILURE;
        }

        $token = $this->getAccessToken($base, $clientId, $clientSecret);

        if (! $token) {
            $this->components->error('Gagal mengambil token client_credentials dari SSO.');

            return self::FAILURE;
        }

        $cursor = Cache::get('sso_sync_cursor');
        $last = Cache::get('sso_sync_last_at');

        $locals = User::withTrashed()
            ->with(['role', 'departments'])
            ->when($last, fn ($q) => $q->where(fn ($w) => $w->where('updated_at', '>=', $last)->orWhereNull('sso_id')))
            ->orderBy('updated_at')
            ->limit((int) $this->option('limit'))
            ->get();

        $push = $locals->map(fn (User $user) => $this->mapLocalUser($user))->values()->all();

        $response = Http::withToken($token)->acceptJson()->asJson()->post($base . '/api/sync/reconcile', [
            'cursor' => $cursor,
            'limit' => (int) $this->option('limit'),
            'push' => $push,
        ]);

        if ($response->status() === 401) {
            Cache::forget('sso_sync_token');
            $token = $this->getAccessToken($base, $clientId, $clientSecret, true);
            if ($token) {
                $response = Http::withToken($token)->acceptJson()->asJson()->post($base . '/api/sync/reconcile', [
                    'cursor' => $cursor,
                    'limit' => (int) $this->option('limit'),
                    'push' => $push,
                ]);
            }
        }

        if (! $response->successful()) {
            $this->components->error('Sync gagal: HTTP ' . $response->status() . ' ' . $response->body());
            Log::warning('sso:sync gagal', ['status' => $response->status(), 'body' => $response->body()]);

            return self::FAILURE;
        }

        $body = $response->json();
        $results = $body['results'] ?? [];
        $conflicts = 0;
        $failedAt = [];
        $deferred = [];

        foreach ($results as $index => $result) {
            $local = $locals[$index] ?? null;
            $status = $result['status'] ?? null;

            if ($status === 'conflict') {
                $conflicts++;
                Log::warning('sso:sync konflik', ['index' => $index, 'result' => $result]);

                // Konflik sudah tercatat di SSO (satu baris per client+user, di-dedupe
                // di server). JANGAN ubah data lokal maupun sso_sync_version di sini:
                // keputusan ada di admin SSO. Setelah diputuskan, versi server naik
                // dan snapshot hasil resolusi ikut ditarik pada siklus berikutnya.
                //
                // User yang konflik juga DIKECUALIKAN dari pull di bawah: kalau tidak,
                // snapshot server akan menimpa perubahan lokal yang justru sedang
                // dipersengketakan sebelum admin memutuskan.
                if ($local && $local->sso_id) {
                    $deferred[(int) $local->sso_id] = true;
                }
                continue;
            }

            if ($status !== 'succeeded' || ! $local || ! is_array($result['data'] ?? null)) {
                if ($status === 'failed') {
                    Log::warning('sso:sync item gagal', ['index' => $index, 'result' => $result]);
                    if ($local) {
                        $failedAt[] = $local->updated_at;
                    }
                }
                continue;
            }

            // Terapkan snapshot hasil push agar data lokal sama dengan SSO.
            $snapshot = $result['data'];
            if (! $this->applyRemoteUser($snapshot)) {
                // Fallback: minimal simpan marker sinkronisasi.
                // Jangan sentuh `updated_at`: bila tersentuh, user ini masuk lagi ke
                // jendela push siklus berikutnya dan terkirim terus sebagai "unchanged".
                $local->timestamps = false;
                $local->forceFill([
                    'sso_id' => $snapshot['sso_id'] ?? $local->sso_id,
                    'sso_sync_version' => $snapshot['sync_version'] ?? $local->sso_sync_version,
                    'sso_synced_at' => now(),
                ])->saveQuietly();
                $local->timestamps = true;
            }
        }

        $applied = 0;
        foreach (($body['data'] ?? []) as $remote) {
            // User yang push-nya berkonflik tidak boleh ditimpa snapshot server
            // sebelum admin memutuskan resolusi di SSO.
            if (isset($deferred[(int) ($remote['sso_id'] ?? 0)])) {
                continue;
            }

            if ($this->applyRemoteUser($remote)) {
                $applied++;
            }
        }

        if (! empty($body['meta']['next_cursor'])) {
            Cache::put('sso_sync_cursor', $body['meta']['next_cursor']);
        }

        // Jendela push berikutnya: normalnya now-2mnt, tapi bila ada item gagal,
        // mundur ke updated_at item gagal tertua agar dicoba lagi (tidak hilang).
        $nextLast = now()->subMinutes(2);
        $failedAt = array_filter($failedAt);
        if ($failedAt !== []) {
            $oldest = min($failedAt);
            $candidate = Carbon::parse($oldest)->subMinute();
            if ($candidate->lt($nextLast)) {
                $nextLast = $candidate;
            }
        }
        Cache::put('sso_sync_last_at', $nextLast->toIso8601String());

        $this->components->info(sprintf(
            'SSO sync selesai. push=%d, pull_diterapkan=%d, konflik=%d, gagal=%d, has_more=%s',
            count($push),
            $applied,
            $conflicts,
            count($failedAt),
            ! empty($body['meta']['has_more']) ? 'ya' : 'tidak'
        ));

        return self::SUCCESS;
    }

    protected function getAccessToken(string $base, string $clientId, string $clientSecret, bool $force = false): ?string
    {
        if ($force) {
            Cache::forget('sso_sync_token');
        }

        $cached = Cache::get('sso_sync_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::asForm()->acceptJson()->post($base . '/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'scope' => '',
        ]);

        if (! $response->successful()) {
            Log::warning('sso:sync gagal ambil token', ['status' => $response->status(), 'body' => $response->body()]);

            return null;
        }

        $token = $response->json('access_token');
        if (is_string($token) && $token !== '') {
            Cache::put('sso_sync_token', $token, 3300);

            return $token;
        }

        return null;
    }

    protected function mapLocalUser(User $user): array
    {
        $primary = $user->departments->firstWhere('pivot.is_primary', true) ?? $user->departments->first();

        return [
            'sso_id' => $user->sso_id,
            'base_version' => $user->sso_sync_version,
            'deleted' => $user->trashed(),
            'data' => [
                'name' => $user->name,
                'nik' => $user->nik,
                'username' => $user->username,
                'email' => $user->email,
                // Password sengaja tidak dipush: SSO = source of truth untuk password.
                // Role sengaja tidak dipush: role dikelola lokal oleh supplychain.
                // Hanya unit yang dikenal SSO yang dipush (departemen lokal lain tidak dikenal).
                'organization_unit' => $this->mapOrganizationUnitForSso($primary?->code, $primary?->name),
            ],
        ];
    }

    /**
     * Petakan departemen supplychain ke identifier yang dikenal SSO; null bila tidak dikenal.
     * Mengirim kode yang tidak dikenal SSO hanya membuat item gagal/diabaikan.
     */
    protected function mapOrganizationUnitForSso(?string $code, ?string $name = null): ?string
    {
        foreach ([$code, $name] as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $needle = strtoupper(trim($candidate));

            if (isset(self::SSO_UNIT_ALIASES[$needle])) {
                return self::SSO_UNIT_ALIASES[$needle];
            }

            if (in_array($needle, self::SSO_UNIT_IDENTIFIERS, true)) {
                return $needle;
            }
        }

        return null;
    }

    protected function applyRemoteUser(array $remote): bool
    {
        $ssoId = $remote['sso_id'] ?? null;
        if (! $ssoId) {
            return false;
        }

        $local = User::withTrashed()->where('sso_id', $ssoId)->first();
        $local ??= ! empty($remote['nik']) ? User::withTrashed()->where('nik', $remote['nik'])->first() : null;
        $local ??= ! empty($remote['email']) ? User::withTrashed()->where('email', $remote['email'])->first() : null;

        $remoteVersion = (int) ($remote['sync_version'] ?? 0);
        if ($local && $local->sso_sync_version !== null && (int) $local->sso_sync_version >= $remoteVersion && $local->sso_id === $ssoId) {
            // Tetap proses status deleted/restore jika snapshot sama-versi tapi status berbeda.
            if (empty($remote['deleted_at']) === ! $local->trashed()) {
                return false;
            }
        }

        $attributes = [
            'sso_id' => $ssoId,
            'sso_sync_version' => $remote['sync_version'] ?? null,
            'sso_synced_at' => now(),
            'name' => $remote['name'] ?? $local?->name,
            'nik' => $remote['nik'] ?? $local?->nik,
            'username' => $remote['username'] ?? $local?->username ?? ($remote['nik'] ?? ('sso_' . $ssoId)),
            'email' => $remote['email'] ?? $local?->email ?? (Str::slug($remote['nik'] ?? ('sso-' . $ssoId)) . '@sso.local'),
        ];

        $password = $remote['password'] ?? null;
        if (is_string($password) && $password !== '') {
            $attributes['password'] = $password;
        }

        // Role TIDAK diambil dari SSO: role dikelola lokal oleh supplychain.
        // User baru mendapat role default lokal; user lama mempertahankan role-nya.

        if (! $local) {
            if (! empty($remote['deleted_at'])) {
                return false;
            }

            // Cegah bentrok unique (username/email) bila ada user lokal yang belum
            // ter-link (sso_id NULL). Adopsi baris itu; kalau ternyata milik user
            // SSO lain, buat username unik agar tidak melempar UniqueConstraintViolation.
            $conflict = User::withTrashed()->where('username', $attributes['username'])->first();
            $conflict ??= ! empty($attributes['email']) ? User::withTrashed()->where('email', $attributes['email'])->first() : null;

            if ($conflict && (empty($conflict->sso_id) || (int) $conflict->sso_id === (int) $ssoId)) {
                $local = $conflict;
                $local->fill($attributes);
                if ($local->trashed()) {
                    $local->restore();
                }
                // Role user lama dipertahankan; hanya user tanpa role yang diberi default.
                if (empty($local->role_id)) {
                    $local->role_id = $this->defaultRoleId();
                }
                $local->saveQuietly();
                $this->syncPrimaryDepartment($local, $remote);

                return true;
            }

            if ($conflict) {
                $attributes['username'] = $attributes['username'] . '_sso_' . $ssoId;
            }

            $attributes['password'] = $attributes['password'] ?? bcrypt(Str::random(32));
            $attributes['role_id'] = $this->defaultRoleId();
            $local = User::create($attributes);
            $this->syncPrimaryDepartment($local, $remote);

            return true;
        }

        $local->fill($attributes);

        if (! empty($remote['deleted_at'])) {
            if (! $local->trashed()) {
                $local->saveQuietly();
                $local->delete();
            } else {
                $local->saveQuietly();
            }
        } else {
            if ($local->trashed()) {
                $local->restore();
            }
            $local->saveQuietly();
        }

        $this->syncPrimaryDepartment($local, $remote);

        return true;
    }

    protected function syncPrimaryDepartment(User $user, array $remote): void
    {
        $code = $remote['organization_unit']['code'] ?? null;
        if (! $code) {
            return;
        }

        $department = Department::whereRaw('LOWER(code) = ?', [strtolower(trim((string) $code))])->first();
        if (! $department) {
            Log::info('sso:sync department tidak ditemukan, dilewati', ['code' => $code, 'user_id' => $user->id]);

            return;
        }

        $currentPrimary = $user->departments()->wherePivot('is_primary', true)->first();
        if ($currentPrimary && (int) $currentPrimary->id === (int) $department->id) {
            return;
        }

        $user->departments()->syncWithoutDetaching([
            $department->id => [
                'is_primary' => true,
                'is_manager' => $currentPrimary?->pivot?->is_manager ?? false,
                'start_date' => $currentPrimary?->pivot?->start_date ?? now()->toDateString(),
            ],
        ]);

        // Pastikan hanya satu primary.
        $otherPrimaryIds = $user->departments()
            ->wherePivot('is_primary', true)
            ->where('departments.id', '!=', $department->id)
            ->pluck('departments.id');

        foreach ($otherPrimaryIds as $otherId) {
            $user->departments()->updateExistingPivot($otherId, ['is_primary' => false]);
        }
    }

    protected function defaultRoleName(): ?string
    {
        $name = config('services.sso.default_role');

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * Role default lokal untuk user baru hasil pull dari SSO.
     * Role user lama tidak pernah diubah oleh sinkronisasi.
     */
    protected function defaultRoleId(): ?int
    {
        $name = $this->defaultRoleName();

        if (! $name) {
            return null;
        }

        $role = Role::whereRaw('LOWER(name) = ?', [strtolower($name)])->first()
            ?? Role::whereRaw('LOWER(display_name) = ?', [strtolower($name)])->first();

        return $role ? (int) $role->id : null;
    }
}
