<?php

namespace App\Models\Scopes;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Akun ber-role Sales hanya melihat pelanggan referalnya sendiri (customers.sales_id). Keputusan pemilik 02/12:
 * dulu sales bisa melihat & mencari HP, alamat dan NIK semua pelanggan.
 *
 * Dipasang sebagai global scope agar berlaku di semua jalur sekaligus: daftar, peta, detail & edit (route
 * binding), pencarian, tiket, dashboard dan API aplikasi staf. Hanya aktif selama permintaan dari akun Sales;
 * staf lain yang ditandai "juga sales", job antrean, scheduler dan portal pelanggan tidak terpengaruh.
 * Kode yang harus melihat seluruh tabel (mis. mencari ID pelanggan yang masih kosong) memakai
 * withoutGlobalScope(SalesCustomerScope::class).
 */
class SalesCustomerScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if ($user = self::salesUser()) {
            $builder->where($model->qualifyColumn('sales_id'), $user->getKey());
        }
    }

    /** Pengguna Sales yang sedang login, atau null bila scope tidak berlaku. */
    public static function salesUser(): ?User
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }
        $user = auth()->user();

        return $user instanceof User && $user->isSalesOnly() ? $user : null;
    }
}
