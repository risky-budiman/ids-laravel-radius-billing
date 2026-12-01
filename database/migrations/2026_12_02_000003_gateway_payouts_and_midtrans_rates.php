<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - gateway_transactions.payout_id: pembayaran yang sudah ikut dicairkan (payout) ke bank — dasar deteksi payout dari
 *   nominal dan impor Laporan Payout.
 * - Tarif bawaan Midtrans (midtrans.com/pricing, Des 2026). Harga yang di halaman itu "belum termasuk PPN" sudah
 *   ditambah PPN 11% (contoh resmi: VA Rp4.000 + PPN = Rp4.440). Sesuaikan dengan kontrak; tidak menimpa tarif yang
 *   sudah diisi admin.
 */
return new class extends Migration
{
    private const MIDTRANS = [
        ['qris', 'QRIS (0,7%, termasuk PPN)', 0.7, 0],
        ['gopay', 'GoPay (2%, termasuk PPN)', 2, 0],
        ['shopeepay', 'ShopeePay (2% di halaman EN, 1,5% di halaman ID — cek kontrak)', 2, 0],
        ['bank_transfer', 'Virtual Account semua bank (Rp4.000 + PPN 11%)', 0, 4440],
        ['echannel', 'Mandiri Bill (Rp4.000 + PPN 11%)', 0, 4440],
        ['credit_card', 'Kartu kredit/debit (2,9% + Rp2.000, + PPN 11%)', 3.219, 2220],
        ['cstore', 'Indomaret / Alfamart (Rp5.000, termasuk pajak)', 0, 5000],
        ['akulaku', 'Akulaku PayLater (1,7% + PPN 11%)', 1.887, 0],
        ['kredivo', 'Kredivo (2% + PPN 11%)', 2.22, 0],
    ];

    public function up(): void
    {
        if (Schema::hasTable('gateway_transactions') && ! Schema::hasColumn('gateway_transactions', 'payout_id')) {
            Schema::table('gateway_transactions', function (Blueprint $t) {
                $t->foreignId('payout_id')->nullable()->after('bank_mutation_id');   // baris 'withdrawal' yang mencairkannya
                $t->index(['provider', 'type', 'payout_id']);
            });
        }
        if (Schema::hasTable('gateway_fee_rules')) {
            foreach (self::MIDTRANS as [$method, $label, $percent, $fixed]) {
                DB::table('gateway_fee_rules')->insertOrIgnore(['provider' => 'midtrans', 'method' => $method, 'label' => $label,
                    'percent' => $percent, 'fixed' => $fixed, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('gateway_transactions', 'payout_id')) {
            Schema::table('gateway_transactions', function (Blueprint $t) {
                $t->dropIndex(['provider', 'type', 'payout_id']);
                $t->dropColumn('payout_id');
            });
        }
    }
};
