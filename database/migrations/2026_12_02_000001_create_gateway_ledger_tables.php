<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinkron payment gateway: tarif biaya per metode bayar, buku besar transaksi gateway (pembayaran, biaya, penarikan,
 * penyesuaian) dan pemetaan rekening Moota → rekening Kas & Bank. Akun "Saldo Gateway …" dibuat saat dipakai
 * (App\Services\Finance\GatewayLedgerService::account()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_fee_rules', function (Blueprint $t) {
            $t->id();
            $t->string('provider', 20);                       // midtrans | xendit | duitku
            $t->string('method', 60);                         // kode metode dari callback, mis. qris, bank_transfer:bca, BC; '*' = semua
            $t->string('label')->nullable();
            $t->decimal('percent', 7, 3)->default(0);
            $t->decimal('fixed', 15, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['provider', 'method']);
        });

        Schema::create('gateway_transactions', function (Blueprint $t) {
            $t->id();
            $t->string('provider', 20);
            $t->string('type', 20);                           // payment | fee | withdrawal | withdrawal_fee | adjustment
            $t->string('external_id')->nullable();
            $t->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $t->string('payment_method', 60)->nullable();
            $t->decimal('amount', 15, 2);
            $t->string('fee_source', 12)->nullable();         // actual | rule | none
            $t->foreignId('bank_transaction_id')->nullable();
            $t->foreignId('bank_mutation_id')->nullable();
            $t->string('note')->nullable();
            $t->dateTime('occurred_at');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['provider', 'type', 'external_id']);
            $t->index(['provider', 'occurred_at']);
        });

        if (Schema::hasTable('bank_accounts') && ! Schema::hasColumn('bank_accounts', 'moota_bank_id')) {
            Schema::table('bank_accounts', function (Blueprint $t) {
                $t->string('moota_bank_id')->nullable()->after('account_number');   // bank_id Moota untuk rekening ini
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_transactions');
        Schema::dropIfExists('gateway_fee_rules');
        if (Schema::hasColumn('bank_accounts', 'moota_bank_id')) {
            Schema::table('bank_accounts', fn (Blueprint $t) => $t->dropColumn('moota_bank_id'));
        }
    }
};
