<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\RouteAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hak akses API admin = hak akses halaman web yang setara (`admin.can:customers.index`). Jadi aplikasi staf
 * mengikuti aturan yang sama dengan web: role bawaan, hak role baru (finance, supervisor, manajemen lihat saja),
 * penanda "juga sales", dan pengecualian di "Hak Akses per Role". Dipasang setelah `admin.role` (staf aktif).
 */
class AdminApiCan
{
    public function handle(Request $request, Closure $next, string $routeName): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! RouteAccess::allows($user, $routeName)) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk fitur ini.'], 403);
        }

        return $next($request);
    }
}
