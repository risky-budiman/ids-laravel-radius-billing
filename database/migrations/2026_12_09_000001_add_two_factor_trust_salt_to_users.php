<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Percayai perangkat ini": cookie perangkat tepercaya ditandatangani dengan salt per akun ini. Salt diganti
 * (Cabut semua perangkat tepercaya / Reset sesi) → semua cookie lama tidak berlaku.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('two_factor_trust_salt', 64)->nullable()->after('two_factor_last_step');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('two_factor_trust_salt');
        });
    }
};
