<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keputusan pemilik 02/12: pemantauan OLT/ONU/router (noc:monitor) tiap 15 menit. Hanya diisi bila belum pernah diatur;
 * pilihan yang sudah disimpan di Integrasi › Bot NOC (termasuk "nonaktif" = 0) tidak diubah.
 */
return new class extends Migration
{
    private const KEY = 'noc_monitor_interval';
    private const MARK = 'noc_monitor_interval_default_set';

    public function up(): void
    {
        if (! Schema::hasTable('settings') || DB::table('settings')->where('key', self::KEY)->exists()) {
            return;
        }
        $now = now();
        DB::table('settings')->insert([
            ['key' => self::KEY, 'value' => '15', 'type' => 'string', 'created_at' => $now, 'updated_at' => $now],
            ['key' => self::MARK, 'value' => '1', 'type' => 'string', 'created_at' => $now, 'updated_at' => $now],
        ]);
        Cache::forget('app_settings');
    }

    public function down(): void
    {
        if (! Schema::hasTable('settings') || ! DB::table('settings')->where('key', self::MARK)->exists()) {
            return;
        }
        DB::table('settings')->whereIn('key', [self::KEY, self::MARK])->delete();
        Cache::forget('app_settings');
    }
};
