@extends('layouts.app')

@section('title', 'Profil Saya')

@section('content')
<div class="max-w-7xl mx-auto py-6 sm:px-6 lg:px-8 space-y-6">
    <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
        <div class="p-6 bg-white border-b border-gray-200">
            <div class="flex justify-between items-start mb-6">
                <h2 class="text-2xl font-bold text-gray-900">Profil Pengguna</h2>
                @if($user->sso_id)
                    <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-semibold bg-teal-100 text-teal-800">
                        <i class="fas fa-link mr-1"></i> Tertaut SSO
                    </span>
                @else
                    <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-semibold bg-amber-100 text-amber-800">
                        <i class="fas fa-triangle-exclamation mr-1"></i> Belum tertaut SSO
                    </span>
                @endif
            </div>

            <div class="bg-gray-50 p-6 rounded-lg border border-gray-200">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <h4 class="text-sm font-medium text-gray-500">Nama Lengkap</h4>
                        <p class="mt-1 text-lg text-gray-900">{{ $user->name }}</p>
                    </div>
                    <div>
                        <h4 class="text-sm font-medium text-gray-500">NIK</h4>
                        <p class="mt-1 text-lg text-gray-900">{{ $user->nik ?: '-' }}</p>
                    </div>
                    <div>
                        <h4 class="text-sm font-medium text-gray-500">Username</h4>
                        <p class="mt-1 text-lg text-gray-900">{{ $user->username }}</p>
                    </div>
                    <div>
                        <h4 class="text-sm font-medium text-gray-500">Email</h4>
                        <p class="mt-1 text-lg text-gray-900">{{ $user->email }}</p>
                    </div>
                    <div>
                        <h4 class="text-sm font-medium text-gray-500">Role</h4>
                        <p class="mt-1 text-lg text-gray-900">{{ $user->role ? $user->role->display_name : '-' }}</p>
                    </div>
                    <div>
                        <h4 class="text-sm font-medium text-gray-500">Departemen Utama</h4>
                        @php
                            $primaryDept = $user->departments()->wherePivot('is_primary', true)->first();
                        @endphp
                        <p class="mt-1 text-lg text-gray-900">{{ $primaryDept ? $primaryDept->name : '-' }}</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Ubah password (diproses di SSO) --}}
    <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
        <div class="p-6 bg-white border-b border-gray-200">
            <h3 class="text-lg font-bold text-gray-900">Ubah Password</h3>
            <p class="text-sm text-gray-500 mt-1">
                Password dikelola di <strong>Main SSO</strong>. Perubahan di sini diteruskan ke SSO
                (<code class="font-mono text-xs bg-gray-100 px-1 rounded">POST /api/sync/password</code>)
                lalu hash baru ditarik kembali ke aplikasi ini.
            </p>

            @if(! $user->sso_id)
                <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    <i class="fas fa-triangle-exclamation mr-1"></i>
                    Akun Anda belum tertaut ke SSO. Minta admin menjalankan
                    <code class="font-mono">php artisan sso:sync</code> terlebih dahulu.
                </div>
            @else
                <form action="{{ route('profile.password.update') }}" method="POST" class="mt-4">
                    @csrf
                    @method('PUT')

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <label for="current_password" class="block text-sm font-medium text-gray-700">Password Lama</label>
                            <input type="password" name="current_password" id="current_password" required autocomplete="current-password"
                                   class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-green-500 focus:border-green-500 sm:text-sm">
                            @error('current_password')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="password" class="block text-sm font-medium text-gray-700">Password Baru</label>
                            <input type="password" name="password" id="password" required autocomplete="new-password"
                                   placeholder="Minimal 8 karakter"
                                   class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-green-500 focus:border-green-500 sm:text-sm">
                            @error('password')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="md:col-span-2">
                            <label for="password_confirmation" class="block text-sm font-medium text-gray-700">Konfirmasi Password Baru</label>
                            <input type="password" name="password_confirmation" id="password_confirmation" required autocomplete="new-password"
                                   class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-green-500 focus:border-green-500 sm:text-sm">
                        </div>

                        <div class="md:col-span-2 flex items-center justify-between gap-3">
                            <p class="text-xs text-gray-500">
                                Password lama diverifikasi oleh SSO. Bila salah, password tidak berubah.
                            </p>
                            <button type="submit" class="bg-green-600 hover:bg-green-700 text-white font-bold py-2 px-4 rounded">
                                Simpan Password
                            </button>
                        </div>
                    </div>
                </form>
            @endif
        </div>
    </div>
</div>
@endsection
