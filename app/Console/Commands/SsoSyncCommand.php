<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SsoSyncCommand extends Command
{
    protected $signature = 'sso:sync {--limit=100 : Jumlah maksimum user lokal yang dipush per siklus}';

    protected $description = 'Sinkronisasi user dua arah dengan SSO (POST /api/sync/reconcile)';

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
            ->when($last, fn ($q) => $q->where('updated_at', '>=', $last))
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

        foreach ($results as $index => $result) {
            $local = $locals[$index] ?? null;
            $status = $result['status'] ?? null;

            if ($status === 'conflict') {
                $conflicts++;
                Log::warning('sso:sync konflik', ['index' => $index, 'result' => $result]);
                continue;
            }

            if ($status !== 'succeeded' || ! $local || ! is_array($result['data'] ?? null)) {
                if ($status === 'failed') {
                    Log::warning('sso:sync item gagal', ['index' => $index, 'result' => $result]);
                }
                continue;
            }

            // Terapkan snapshot hasil push (termasuk password/role dari SSO) agar tidak
            // hanya menandai versi sebagai up-to-date tanpa menyimpan datanya.
            $snapshot = $result['data'];
            if (! $this->applyRemoteUser($snapshot)) {
                // Fallback: minimal simpan marker sinkronisasi.
                $local->forceFill([
                    'sso_id' => $snapshot['sso_id'] ?? $local->sso_id,
                    'sso_sync_version' => $snapshot['sync_version'] ?? $local->sso_sync_version,
                    'sso_synced_at' => now(),
                ])->saveQuietly();
            }
        }

        $applied = 0;
        foreach (($body['data'] ?? []) as $remote) {
            if ($this->applyRemoteUser($remote)) {
                $applied++;
            }
        }

        if (! empty($body['meta']['next_cursor'])) {
            Cache::put('sso_sync_cursor', $body['meta']['next_cursor']);
        }
        Cache::put('sso_sync_last_at', now()->subMinutes(2)->toIso8601String());

        $this->components->info(sprintf(
            'SSO sync selesai. push=%d, pull_diterapkan=%d, konflik=%d, has_more=%s',
            count($push),
            $applied,
            $conflicts,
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
                // Password sengaja tidak dipush (SSO = source of truth untuk password).
                // Password ditarik dari SSO lewat pull/snapshot.
                'role' => $user->role?->name ?: $this->defaultRoleName(),
                // Pemetaan sederhana: kirim code departemen primary sebagai organization_unit.
                'organization_unit' => $primary?->code,
            ],
        ];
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

        $roleId = $this->resolveRoleId($remote['role']['name'] ?? null, $local?->role_id);
        if ($roleId) {
            $attributes['role_id'] = $roleId;
        }

        if (! $local) {
            if (! empty($remote['deleted_at'])) {
                return false;
            }

            $attributes['password'] = $attributes['password'] ?? bcrypt(Str::random(32));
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

        $department = Department::where('code', $code)->first();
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

    protected function resolveRoleId(?string $remoteRoleName, $fallbackRoleId = null): ?int
    {
        $candidates = [];

        if (is_string($remoteRoleName) && trim($remoteRoleName) !== '') {
            $candidates[] = trim($remoteRoleName);
        }

        $default = $this->defaultRoleName();
        if ($default) {
            $candidates[] = $default;
        }

        foreach (array_unique($candidates) as $name) {
            $role = Role::whereRaw('LOWER(name) = ?', [strtolower($name)])->first()
                ?? Role::whereRaw('LOWER(display_name) = ?', [strtolower($name)])->first();
            if ($role) {
                return (int) $role->id;
            }
        }

        return $fallbackRoleId ? (int) $fallbackRoleId : null;
    }
}
