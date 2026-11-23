<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fitur opsional (Pengaturan › Fitur Opsional): denda keterlambatan, gabung invoice, dan kunci sesi RADIUS.
 * Hanya menambah kolom/tabel dengan nilai bawaan netral; semua fitur nonaktif sampai diaktifkan admin,
 * sehingga perilaku produksi tidak berubah saat update.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // Status baru `merged` (Gabung invoice); nilai lama tidak berubah
            $table->enum('status', ['unpaid', 'paid', 'overdue', 'written_off', 'merged'])->default('unpaid')->change();

            if (! Schema::hasColumn('invoices', 'late_fee')) {
                $table->decimal('late_fee', 15, 2)->default(0)->after('tax_amount');
                $table->timestamp('late_fee_applied_at')->nullable()->after('late_fee');
            }
            if (! Schema::hasColumn('invoices', 'carried_over_amount')) {
                $table->decimal('carried_over_amount', 15, 2)->default(0)->after('late_fee_applied_at');
                $table->unsignedBigInteger('merged_into_invoice_id')->nullable()->after('carried_over_amount')->index();
            }
        });

        if (! Schema::hasTable('radius_session_locks')) {
            Schema::create('radius_session_locks', function (Blueprint $table) {
                $table->id();
                $table->string('username')->unique();
                $table->timestamp('locked_until')->index();
                $table->string('reason')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        // Akun pendapatan denda & diskon penjualan (sudah ada di bagan akun standar; ditambahkan bila belum)
        $parent = DB::table('chart_of_accounts')->where('code', '4000')->value('id');
        foreach ([
            ['4104', 'Pendapatan Denda Keterlambatan'],
            ['4105', 'Diskon Penjualan (Contra Income)'],
        ] as [$code, $name]) {
            if (! DB::table('chart_of_accounts')->where('code', $code)->exists()) {
                DB::table('chart_of_accounts')->insert([
                    'code' => $code, 'name' => $name, 'type' => 'income', 'parent_id' => $parent,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('radius_session_locks');
        // Tunggakan tergabung dikembalikan menjadi belum dibayar sebelum status `merged` dihapus dari enum
        DB::table('invoices')->where('status', 'merged')->update(['status' => 'unpaid']);
        Schema::table('invoices', function (Blueprint $table) {
            $table->enum('status', ['unpaid', 'paid', 'overdue', 'written_off'])->default('unpaid')->change();
        });
        Schema::table('invoices', function (Blueprint $table) {
            foreach (['merged_into_invoice_id', 'carried_over_amount', 'late_fee_applied_at', 'late_fee'] as $col) {
                if (Schema::hasColumn('invoices', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
