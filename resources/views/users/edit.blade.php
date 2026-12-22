@extends('layouts.app')

@section('title', 'Edit User')

@section('content')
<div class="space-y-6">
    <div class="bg-white shadow-sm sm:rounded-lg">
        <div class="p-6 bg-white border-b border-gray-200">
            <div class="flex justify-between items-center mb-6">
                <h2 class="text-2xl font-bold text-gray-900">Edit User: {{ $user->name }}</h2>
                <a href="{{ route('users.index') }}" class="bg-gray-500 hover:bg-gray-700 text-white font-bold py-2 px-4 rounded">
                    Kembali
                </a>
            </div>

            <form action="{{ route('users.update', $user) }}" method="POST">
                @csrf
                @method('PUT')
                @include('users._form')
            </form>
        </div>
    </div>

    {{-- Reset password (admin) lewat SSO --}}
    <div class="bg-white shadow-sm sm:rounded-lg">
        <div class="p-6 bg-white border-b border-gray-200">
            <h3 class="text-lg font-bold text-gray-900">Reset Password (Admin)</h3>
            <p class="text-sm text-gray-500 mt-1">
                Password disimpan di <strong>Main SSO</strong>. Reset ini memanggil
                <code class="font-mono text-xs bg-gray-100 px-1 rounded">POST /api/sync/password/reset</code>
                dan membutuhkan flag <code class="font-mono text-xs bg-gray-100 px-1 rounded">can_reset_passwords</code>
                aktif untuk client ini di Main SSO.
            </p>

            @if(! $user->sso_id)
                <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    <i class="fas fa-triangle-exclamation mr-1"></i>
                    Akun belum tertaut ke SSO (<code class="font-mono">sso_id</code> kosong). Jalankan
                    <code class="font-mono">php artisan sso:sync</code> terlebih dahulu, lalu muat ulang halaman ini.
                </div>
            @else
                <form action="{{ route('users.password.reset', $user) }}" method="POST" class="mt-4">
                    @csrf
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <label for="reset_password" class="block text-sm font-medium text-gray-700">Password Baru</label>
                            <input type="password" name="password" id="reset_password" required autocomplete="new-password"
                                   placeholder="Minimal 6 karakter"
                                   class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-green-500 focus:border-green-500 sm:text-sm">
                            @error('password')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label for="reset_password_confirmation" class="block text-sm font-medium text-gray-700">Konfirmasi Password Baru</label>
                            <input type="password" name="password_confirmation" id="reset_password_confirmation" required autocomplete="new-password"
                                   class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-green-500 focus:border-green-500 sm:text-sm">
                        </div>
                        <div class="md:col-span-2 flex justify-end">
                            <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white font-bold py-2 px-4 rounded">
                                Reset Password
                            </button>
                        </div>
                    </div>
                </form>
            @endif
        </div>
    </div>
</div>
@endsection
