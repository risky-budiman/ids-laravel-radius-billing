<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\UserHistory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Aturan mengelola akun staf, dipakai bersama oleh halaman web Kelola Staf dan aplikasi staf (API),
 * agar keduanya selalu sama. Setiap aksi mengembalikan [berhasil?, pesan].
 */
class StaffAccountService
{
    /** "Juga sales" hanya untuk staf internal; mitra (pihak luar) & sales (sudah sales) tidak. */
    public static function canBeAlsoSales(?string $role): bool
    {
        return in_array($role, User::ALSO_SALES_ROLES, true);
    }

    /**
     * @param  array  $data  name, email, role, is_sales (bool), password (opsional), dan kolom komisi/rekening (opsional)
     * @return array{0: bool, 1: string}
     */
    public function update(User $user, array $data, User $by): array
    {
        // Role akun sendiri tidak bisa diubah; administrator aktif terakhir tidak bisa diturunkan
        $role = $user->id === $by->id ? $user->role : $data['role'];
        if ($role !== User::ROLE_ADMINISTRATOR && $user->isLastActiveAdministrator()) {
            return [false, 'Ini administrator aktif terakhir; role-nya tidak bisa diubah.'];
        }

        $fields = [
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $role,
            'is_sales' => ! empty($data['is_sales']) && self::canBeAlsoSales($role),
        ];
        foreach (['phone', 'commission_rate', 'commission_type', 'bank_name', 'bank_account_number', 'bank_account_name'] as $k) {
            if (array_key_exists($k, $data)) {
                $fields[$k] = $data[$k];
            }
        }
        if (array_key_exists('commission_type', $fields) && ! $fields['commission_type']) {
            $fields['commission_type'] = $user->commission_type ?: 'percentage';
        }
        if (! empty($data['password'])) {
            $fields['password'] = Hash::make($data['password']);
        }

        $oldRole = $user->role;
        $user->update($fields);
        if ($oldRole !== $role) {
            ActivityLog::log('user_role_changed', "Role akun {$user->name} diubah dari {$oldRole} menjadi {$role}.", $user);
        }

        return [true, 'Akun staf berhasil diperbarui.'];
    }

    /** @return array{0: bool, 1: string} */
    public function toggleStatus(User $user, User $by): array
    {
        if ($user->id === $by->id) {
            return [false, 'Anda tidak bisa menonaktifkan akun sendiri.'];
        }
        if ($user->isLastActiveAdministrator()) {
            return [false, 'Administrator aktif terakhir tidak bisa dinonaktifkan.'];
        }

        $user->update(['is_active' => ! $user->is_active]);

        return [true, "Akun {$user->name} " . ($user->is_active ? 'diaktifkan.' : 'dinonaktifkan; ia tidak bisa masuk lagi.')];
    }

    /** Keluarkan dari semua perangkat: sesi web, "Ingat saya", token aplikasi, dan perangkat tepercaya 2FA. */
    public function resetSessions(User $user, User $by): array
    {
        $user->sessions()->delete();
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        if (method_exists($user, 'tokens')) {
            $user->tokens()->delete();
        }
        if ($user->hasTwoFactor()) {
            app(TwoFactorService::class)->revokeTrustedDevices($user, 'Reset sesi oleh ' . $by->name);
        }

        return [true, "{$user->name} dikeluarkan dari semua perangkat."];
    }

    /** @return array{0: bool, 1: string} */
    public function destroy(User $user, User $by): array
    {
        if ($user->id === $by->id) {
            return [false, 'Anda tidak bisa menghapus akun sendiri.'];
        }
        if ($user->isLastActiveAdministrator()) {
            return [false, 'Administrator aktif terakhir tidak bisa dihapus.'];
        }

        // Akun yang punya riwayat (tiket, komisi, jurnal, log, pelanggan referal...) tidak dihapus permanen: nonaktifkan saja.
        if ($history = UserHistory::references($user)) {
            $detail = implode(', ', array_map(fn ($t, $n) => "{$t}: {$n}", array_keys($history), $history));

            return [false, "Akun {$user->name} punya riwayat ({$detail}). Nonaktifkan akun ini, jangan dihapus."];
        }

        $name = $user->name;
        $user->delete();
        ActivityLog::log('user_deleted', "Akun staf {$name} (tanpa riwayat) dihapus.");

        return [true, 'Akun dihapus.'];
    }
}
