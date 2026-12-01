<?php

use App\Services\Finance\GatewayLedgerService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rekening gateway yang sudah ada (MIDTRANS/XENDIT/DUITKU) tanpa akun COA ditautkan ke akun "Saldo Gateway …" saat
 * deploy; saldo lamanya dipindah sekali dari 1102 (jurnal GW-LINK-…). Jurnal & transaksi lama tidak diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bank_accounts') || ! Schema::hasTable('chart_of_accounts')) {
            return;
        }
        $service = app(GatewayLedgerService::class);
        foreach (GatewayLedgerService::PROVIDERS as $key => $name) {
            if (DB::table('bank_accounts')->where('bank_name', $name)->whereNull('chart_of_account_id')->exists()) {
                $service->account($key);
            }
        }
    }

    public function down(): void
    {
        // Tidak dibalik otomatis: jurnal GW-LINK-… bisa dihapus manual bila perlu.
    }
};
