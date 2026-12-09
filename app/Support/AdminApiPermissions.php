<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * Daftar hak akses untuk aplikasi staf (Admin-Portal): nama rute web yang dipakai middleware `admin.can:` pada
 * API admin, disaring dengan RouteAccess untuk pengguna ini. Aplikasi menampilkan menu & tombol berdasarkan
 * daftar ini, sehingga sama dengan sidebar & tombol web (termasuk pengecualian "Hak Akses per Role").
 */
class AdminApiPermissions
{
    /** @return list<string> semua nama rute web yang dipetakan ke endpoint API admin */
    public static function all(): array
    {
        $names = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/admin/')) {
                continue;
            }
            foreach ($route->gatherMiddleware() as $m) {
                if (is_string($m) && str_starts_with($m, 'admin.can:')) {
                    $names[substr($m, 10)] = true;
                }
            }
        }
        $names = array_keys($names);
        sort($names);

        return $names;
    }

    /** @return list<string> nama rute web yang boleh dibuka pengguna ini */
    public static function for(User $user): array
    {
        return array_values(array_filter(self::all(), fn ($name) => RouteAccess::allows($user, $name)));
    }
}
