<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /**
     * Daftar staf (akun portal pelanggan tidak ikut). "Terakhir aktif" dari sesi web terakhir, "terakhir masuk"
     * dari log login — dulu kolom ini memakai updated_at (waktu data akun diubah).
     */
    public function index(Request $request)
    {
        $staffRoles = array_keys(User::STAFF_ROLES);
        $onlineSince = now()->subMinutes((int) config('session.lifetime'))->getTimestamp();
        $role = in_array($request->get('role'), $staffRoles, true) ? $request->get('role') : null;
        $status = in_array($request->get('status'), ['active', 'inactive', 'no2fa'], true) ? $request->get('status') : null;
        $q = trim((string) $request->get('q'));

        $users = User::query()
            ->whereIn('role', $staffRoles)
            ->withCount(['sessions' => fn ($s) => $s->where('last_activity', '>=', $onlineSince)])
            ->withMax('sessions as last_seen', 'last_activity')
            ->addSelect(['last_login_at' => \App\Models\ActivityLog::select('created_at')->whereColumn('user_id', 'users.id')
                ->where('action', 'login')->latest('created_at')->limit(1)])
            ->when($role, fn ($w) => $w->where('role', $role))
            ->when($status === 'active', fn ($w) => $w->where('is_active', true))
            ->when($status === 'inactive', fn ($w) => $w->where('is_active', false))
            ->when($status === 'no2fa', fn ($w) => $w->whereNull('two_factor_confirmed_at'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', '%' . addcslashes($q, '%_\\') . '%')
                ->orWhere('email', 'like', '%' . addcslashes($q, '%_\\') . '%')))
            ->orderByDesc('is_active')
            ->orderByRaw('CASE role ' . collect($staffRoles)->map(fn ($r, $i) => "WHEN '{$r}' THEN {$i}")->implode(' ') . ' ELSE 99 END')
            ->orderBy('name')
            ->paginate(15)->withQueryString();

        $base = User::whereIn('role', $staffRoles);
        $stats = [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->where('is_active', true)->count(),
            'online' => (clone $base)->whereHas('sessions', fn ($s) => $s->where('last_activity', '>=', $onlineSince))->count(),
            'two_factor' => (clone $base)->where('is_active', true)->whereNotNull('two_factor_confirmed_at')->count(),
        ];
        $roleCounts = (clone $base)->selectRaw('role, COUNT(*) n')->groupBy('role')->pluck('n', 'role')->all();

        return view('users.index', compact('users', 'stats', 'roleCounts', 'role', 'status', 'q'));
    }

    public function create()
    {
        $roles = User::STAFF_ROLES;
        return view('users.create', compact('roles'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
            'role' => ['required', Rule::in(array_keys(User::STAFF_ROLES))],
            'commission_rate' => 'nullable|numeric|min:0',
            'commission_type' => 'nullable|in:percentage,fixed',
            'bank_name' => 'nullable|string',
            'bank_account_number' => 'nullable|string',
            'bank_account_name' => 'nullable|string',
            'is_sales' => 'nullable',
        ]);

        User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'commission_rate' => $request->commission_rate,
            'commission_type' => $request->commission_type ?: 'percentage',
            'bank_name' => $request->bank_name,
            'bank_account_number' => $request->bank_account_number,
            'bank_account_name' => $request->bank_account_name,
            'is_active' => true,
            'is_sales' => $request->has('is_sales') && self::canBeAlsoSales($request->role),
        ]);

        return redirect()->route('users.index')->with('success', "Akun staf {$request->name} dibuat. Sampaikan email & kata sandi awal kepadanya secara pribadi.");
    }

    public function edit(User $user)
    {
        // Daftar memuat Administrator: dulu tidak ada, sehingga menyimpan form administrator lain menurunkannya jadi Admin
        $roles = User::STAFF_ROLES;
        $user->loadCount(['sessions' => fn ($s) => $s->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->getTimestamp())]);
        $lastLogin = \App\Models\ActivityLog::where('user_id', $user->id)->where('action', 'login')->latest('created_at')->value('created_at');

        return view('users.edit', compact('user', 'roles', 'lastLogin'));
    }

    public function update(Request $request, User $user)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'password' => 'nullable|string|min:8|confirmed',
            'role' => ['required', Rule::in(array_keys(User::STAFF_ROLES))],
            'commission_rate' => 'nullable|numeric|min:0',
            'commission_type' => 'nullable|in:percentage,fixed',
            'bank_name' => 'nullable|string',
            'bank_account_number' => 'nullable|string',
            'bank_account_name' => 'nullable|string',
            'is_sales' => 'nullable',
        ]);

        [$ok, $message] = app(\App\Services\StaffAccountService::class)->update($user, [
            'name' => $request->name,
            'email' => $request->email,
            'role' => $request->role,
            'is_sales' => $request->has('is_sales'),
            'password' => $request->password,
            'commission_rate' => $request->commission_rate,
            'commission_type' => $request->commission_type,
            'bank_name' => $request->bank_name,
            'bank_account_number' => $request->bank_account_number,
            'bank_account_name' => $request->bank_account_name,
        ], auth()->user());
        if (! $ok) {
            return back()->withInput()->with('error', $message);
        }

        return redirect()->route('users.index')->with('success', 'Akun staf berhasil diperbarui.');
    }

    /** "Juga sales" hanya untuk staf internal; mitra (pihak luar) & sales (sudah sales) tidak. */
    private static function canBeAlsoSales(?string $role): bool
    {
        return \App\Services\StaffAccountService::canBeAlsoSales($role);
    }

    public function toggleStatus(User $user)
    {
        [$ok, $message] = app(\App\Services\StaffAccountService::class)->toggleStatus($user, auth()->user());

        return back()->with($ok ? 'success' : 'error', $message);
    }

    public function resetSessions(User $user)
    {
        [, $message] = app(\App\Services\StaffAccountService::class)->resetSessions($user, auth()->user());

        return back()->with('success', $message);
    }

    public function destroy(User $user)
    {
        [$ok, $message] = app(\App\Services\StaffAccountService::class)->destroy($user, auth()->user());

        return $ok ? redirect()->route('users.index')->with('success', $message) : back()->with('error', $message);
    }
}
