<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kirim ulang otomatis pesan WhatsApp yang gagal (whatsapp:retry-failed). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('whatsapp_logs', 'provider')) {
                $table->string('provider', 30)->nullable()->after('status');   // dulu diisi kode tapi kolomnya tidak ada
            }
            $table->unsignedTinyInteger('attempts')->default(0)->after('error_reason');
            $table->timestamp('next_retry_at')->nullable()->after('attempts');
            $table->index(['status', 'next_retry_at']);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table) {
            $table->dropIndex(['status', 'next_retry_at']);
            $table->dropColumn(['attempts', 'next_retry_at']);
        });
    }
};
