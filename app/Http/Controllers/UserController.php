<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Department;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use App\Services\SsoPasswordService;

class UserController extends Controller
{
    public function __construct(protected SsoPasswordService $passwords)
    {
    }

    public function index(Request $request)
    {
        $query = User::with('role', 'departments');

        // Search filter
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->whereRaw('LOWER(name) LIKE ?', ["%".strtolower($search)."%"])
                  ->orWhereRaw('LOWER(nik) LIKE ?', ["%".strtolower($search)."%"])
                  ->orWhereRaw('LOWER(username) LIKE ?', ["%".strtolower($search)."%"])
                  ->orWhereRaw('LOWER(email) LIKE ?', ["%".strtolower($search)."%"]);
            });
        }

        // Role filter
        if ($request->filled('role_id')) {
            $query->where('role_id', $request->role_id);
        }

        // Date range filter
        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', $request->date_to);
        }

        $users = $query->latest()->paginate(10)->withQueryString();
        $roles = Role::all();
        
        return view('users.index', compact('users', 'roles'));
    }

    public function create()
    {
        $roles = Role::all();
        $departments = Department::active()->orderBy('name')->get();
        return view('users.create', compact('roles', 'departments'));
    }

    public function store(Request $request)
    {
        // User yang pernah dihapus (soft delete) dipulihkan bila dibuat ulang,
        // bukan gagal validasi "username/email/nik has already been taken".
        $trashedUser = null;
        if ($request->filled('username')) {
            $trashedUser = User::onlyTrashed()->where('username', $request->username)->first();
        }
        if (! $trashedUser && $request->filled('email')) {
            $trashedUser = User::onlyTrashed()->where('email', $request->email)->first();
        }
        if (! $trashedUser && $request->filled('nik')) {
            $trashedUser = User::onlyTrashed()->where('nik', $request->nik)->first();
        }

        $validator = Validator::make($request->all(), [
            'name'          => 'required|string|max:255',
            'nik'           => ['nullable', 'string', 'max:50', \Illuminate\Validation\Rule::unique('users', 'nik')->ignore($trashedUser?->id)],
            'username'      => ['required', 'string', 'max:255', \Illuminate\Validation\Rule::unique('users', 'username')->ignore($trashedUser?->id)],
            'email'         => ['required', 'string', 'email', 'max:255', \Illuminate\Validation\Rule::unique('users', 'email')->ignore($trashedUser?->id)],
            'role_id'       => 'required|exists:roles,id',
            'department_id' => 'nullable|exists:departments,id',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        // Password TIDAK ditetapkan admin di sini (K2): SSO = source of truth
        // password. Baris diberi hash acak yang tidak dapat dipakai login; admin
        // menetapkan password awal lewat reset password SSO setelah akun tertaut.
        $data = [
            'name'     => $request->name,
            'nik'      => $request->nik,
            'username' => $request->username,
            'email'    => $request->email,
            'password' => Hash::make(Str::random(48)),
            'role_id'  => $request->role_id,
        ];

        if ($trashedUser) {
            $trashedUser->restore();
            $trashedUser->update($data);
            $user = $trashedUser;
        } else {
            $user = User::create($data);
        }

        // Attach departemen ke pivot table jika dipilih
        if ($request->filled('department_id')) {
            $pivot = [
                'is_primary'  => true,
                'is_manager'  => false,
                'start_date'  => now()->toDateString(),
            ];
            if ($trashedUser) {
                $user->departments()->syncWithoutDetaching([$request->department_id => $pivot]);
            } else {
                $user->departments()->attach($request->department_id, $pivot);
            }
        }

        return redirect()->route('users.index')->with('success', $trashedUser ? 'User yang sebelumnya dihapus telah dipulihkan dan diperbarui!' : 'User berhasil dibuat!');
    }

    public function edit(User $user)
    {
        $roles = Role::all();
        $departments = Department::active()->orderBy('name')->get();
        return view('users.edit', compact('user', 'roles', 'departments'));
    }

    public function update(Request $request, User $user)
    {
        $validator = Validator::make($request->all(), [
            'name'          => 'required|string|max:255',
            'nik'           => 'nullable|string|max:50|unique:users,nik,' . $user->id,
            'username'      => 'required|string|max:255|unique:users,username,' . $user->id,
            'email'         => 'required|string|email|max:255|unique:users,email,' . $user->id,
            'role_id'       => 'required|exists:roles,id',
            'department_id' => 'nullable|exists:departments,id',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        // Password TIDAK disunting di sini (K2). Perubahan password lewat SSO:
        // user sendiri dari halaman Profil, admin lewat aksi reset password.
        $data = [
            'name'     => $request->name,
            'nik'      => $request->nik,
            'username' => $request->username,
            'email'    => $request->email,
            'role_id'  => $request->role_id,
        ];

        $user->update($data);

        // Sync departemen di pivot table
        if ($request->filled('department_id')) {
            // Ganti semua entri lama dengan departemen baru sebagai primary
            $user->departments()->sync([
                $request->department_id => [
                    'is_primary' => true,
                    'is_manager' => false,
                    'start_date' => now()->toDateString(),
                ],
            ]);
        } else {
            // Jika tidak dipilih, lepas semua departemen
            $user->departments()->detach();
        }

        return redirect()->route('users.index')->with('success', 'User berhasil diperbarui!');
    }

    public function destroy(User $user)
    {
        // Mencegah user menghapus dirinya sendiri
        if ($user->id === auth()->id()) {
            return redirect()->route('users.index')->with('error', 'Tidak dapat menghapus akun sendiri!');
        }

        $user->delete();
        return redirect()->route('users.index')->with('success', 'User berhasil dihapus!');
    }

    /**
     * Reset password user oleh admin lewat SSO (tanpa password lama).
     *
     * Butuh flag `can_reset_passwords` aktif pada client di Main SSO.
     */
    public function resetPassword(Request $request, User $user)
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'password.required' => 'Password baru wajib diisi.',
            'password.min' => 'Password baru minimal 6 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak sama.',
        ]);

        $result = $this->passwords->reset($user, $data['password']);

        if (! $result['ok']) {
            $errors = $result['errors'] ?? [];
            if (empty($errors)) {
                $errors = ['password' => [$result['message'] ?? 'Gagal reset password.']];
            }

            return back()->withErrors($errors)->withInput();
        }

        return redirect()->route('users.edit', $user)
            ->with('success', 'Password berhasil direset di SSO.');
    }
}
