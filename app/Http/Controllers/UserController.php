<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): Response
    {
        Gate::authorize('manage-users');

        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        $users = User::query()
            ->orderByDesc('role')
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'role' => $u->role,
                'is_active' => $u->is_active,
                'last_login_at' => $u->last_login_at?->timezone($tz)->format('H:i, d M Y') ?? 'Belum pernah',
            ]);

        return Inertia::render('Users/Index', [
            'users' => $users,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-users');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9._-]+$/', 'unique:users,username'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_TEKNISI])],
            'is_active' => ['required', 'boolean'],
        ]);

        $user = User::create($data);

        $this->audit->record(
            actor: $request->user(),
            action: 'create_user',
            targetType: 'user',
            targetLabel: "{$user->name} ({$user->email})",
            afterState: ['role' => $user->role, 'is_active' => $user->is_active],
        );

        return back()->with('success', "Pengguna \"{$user->name}\" berhasil dibuat.");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9._-]+$/', Rule::unique('users', 'username')->ignore($user->id)],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', Password::min(8)],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_TEKNISI])],
            'is_active' => ['required', 'boolean'],
        ]);

        // Enforce business rule FR-02: at least 1 active Admin must always exist.
        if ($user->isAdmin() && $user->is_active && ($data['role'] !== User::ROLE_ADMIN || ! $data['is_active'])) {
            $otherActiveAdmins = User::query()
                ->where('role', User::ROLE_ADMIN)
                ->where('is_active', true)
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherActiveAdmins === 0) {
                return back()->with('error', 'Minimal 1 akun Admin aktif harus selalu tersedia.');
            }
        }

        $before = ['name' => $user->name, 'role' => $user->role, 'is_active' => $user->is_active];
        $update = [
            'name' => $data['name'],
            'username' => $data['username'],
            'email' => $data['email'],
            'role' => $data['role'],
            'is_active' => $data['is_active'],
        ];
        if (filled($data['password'])) {
            $update['password'] = $data['password'];
        }

        $user->update($update);

        $this->audit->record(
            actor: $request->user(),
            action: 'update_user',
            targetType: 'user',
            targetLabel: "{$user->name} ({$user->email})",
            beforeState: $before,
            afterState: ['name' => $user->name, 'role' => $user->role, 'is_active' => $user->is_active],
        );

        return back()->with('success', "Pengguna \"{$user->name}\" berhasil diperbarui.");
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage-users');

        if ($request->user()->id === $user->id) {
            return back()->with('error', 'Anda tidak dapat menghapus akun yang sedang digunakan.');
        }

        if ($user->isAdmin() && $user->is_active) {
            $otherActiveAdmins = User::query()
                ->where('role', User::ROLE_ADMIN)
                ->where('is_active', true)
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherActiveAdmins === 0) {
                return back()->with('error', 'Minimal 1 akun Admin aktif harus selalu tersedia.');
            }
        }

        $label = "{$user->name} ({$user->email})";
        $user->delete();

        $this->audit->record(
            actor: $request->user(),
            action: 'delete_user',
            targetType: 'user',
            targetLabel: $label,
        );

        return back()->with('success', "Pengguna \"{$label}\" berhasil dihapus.");
    }
}
