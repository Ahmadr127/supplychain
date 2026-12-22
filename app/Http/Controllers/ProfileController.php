<?php

namespace App\Http\Controllers;

use App\Services\SsoPasswordService;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function __construct(protected SsoPasswordService $passwords)
    {
    }

    public function index()
    {
        $user = auth()->user();
        return view('profile.index', compact('user'));
    }

    /**
     * Ubah password TERPUSAT lewat main-sso (K2).
     *
     * Client tidak pernah meng-hash password sendiri; password lama diverifikasi
     * oleh SSO dan hash baru ditarik kembali ke baris user lokal.
     */
    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'current_password.required' => 'Password lama wajib diisi.',
            'password.required' => 'Password baru wajib diisi.',
            'password.min' => 'Password baru minimal 6 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak sama.',
        ]);

        $result = $this->passwords->change(
            $request->user(),
            $data['current_password'],
            $data['password'],
        );

        if (! $result['ok']) {
            $errors = $result['errors'] ?? [];
            if (empty($errors)) {
                $errors = ['password' => [$result['message'] ?? 'Gagal mengubah password.']];
            }

            return back()->withErrors($errors)->withInput($request->only('current_password'));
        }

        return back()->with('success', $result['message'] ?? 'Password berhasil diubah.');
    }
}
