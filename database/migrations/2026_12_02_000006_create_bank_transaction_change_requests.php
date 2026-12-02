<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Persetujuan kas (maker-checker): ubah/hapus transaksi Kas & Bank diajukan dulu, disetujui administrator lain. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_transaction_change_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bank_transaction_id')->index();   // tanpa FK: baris tetap ada setelah transaksinya dihapus
            $table->string('action', 10);                                 // edit | delete
            $table->json('payload')->nullable();                          // nilai baru (edit)
            $table->json('snapshot');                                     // nilai saat diajukan (tampilan & riwayat)
            $table->timestamp('base_updated_at')->nullable();             // transaksi berubah setelah diajukan → ditolak saat disetujui
            $table->text('reason');
            $table->string('status', 10)->default('pending');             // pending | approved | rejected | cancelled
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transaction_change_requests');
    }
};
