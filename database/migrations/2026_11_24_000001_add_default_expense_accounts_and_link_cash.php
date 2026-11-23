<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aman untuk server yang sudah berjalan — hanya menambah, tidak mengubah/menghapus data yang dipakai:
 *
 * 1. Akun beban yang dirujuk SOP input pengeluaran (docs/accounting.md) dibuat di bawah 5000 BILA BELUM ADA akun
 *    beban sejenis (dicek dari kata kunci nama, mis. 5116 "Belanja Material & Aksesoris" yang sudah dibuat manual
 *    di produksi tidak diduplikasi). Kode pilihan dipakai bila kosong; bila terpakai, kode kosong berikutnya 5112–5199.
 * 2. Rekening "KAS TUNAI" yang BELUM bertaut akun ditautkan ke 1101 Kas Tunai. Sebelumnya jurnalnya jatuh ke cadangan
 *    1102 Bank BCA. Tautan yang sudah diatur admin dan jurnal lama tidak diubah.
 */
return new class extends Migration
{
    /** Setting yang mencatat ID akun buatan migrasi ini (rollback hanya menghapus akun-akun ini) */
    private const CREATED_KEY = 'coa_created_by_2026_11_24';

    /** [kode pilihan, nama, kata kunci nama akun sejenis yang sudah ada] */
    private const ACCOUNTS = [
        ['5116', 'Belanja Material & Aksesoris', ['material']],
        ['5119', 'Beban Administrasi & ATK', ['atk', 'administrasi', 'alat tulis']],
        ['5120', 'Beban Langganan Software', ['software', 'aplikasi']],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('chart_of_accounts')) {
            return;
        }

        $parent = DB::table('chart_of_accounts')->where('code', '5000')->value('id');
        $created = [];
        $expenseNames = DB::table('chart_of_accounts')->where('type', 'expense')->pluck('name')
            ->map(fn ($n) => mb_strtolower((string) $n));

        foreach (self::ACCOUNTS as [$code, $name, $keywords]) {
            $exists = $expenseNames->contains(fn ($n) => $n === mb_strtolower($name)
                || collect($keywords)->contains(fn ($k) => str_contains($n, $k)));
            if ($exists) {
                continue;
            }
            $free = $this->freeCode($code);
            if (! $free) {
                continue;   // rentang 5112–5199 penuh: biarkan admin membuatnya manual
            }
            $created[] = DB::table('chart_of_accounts')->insertGetId([
                'code' => $free, 'name' => $name, 'type' => 'expense', 'parent_id' => $parent,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $expenseNames->push(mb_strtolower($name));
        }
        if ($created && Schema::hasTable('settings')) {
            DB::table('settings')->updateOrInsert(['key' => self::CREATED_KEY], ['value' => json_encode($created)]);
        }

        if (Schema::hasTable('bank_accounts')) {
            $cash = DB::table('chart_of_accounts')->where('code', '1101')->value('id');
            if ($cash) {
                DB::table('bank_accounts')->where('bank_name', 'KAS TUNAI')->whereNull('chart_of_account_id')
                    ->update(['chart_of_account_id' => $cash, 'updated_at' => now()]);
            }
        }
    }

    private function freeCode(string $preferred): ?string
    {
        $used = DB::table('chart_of_accounts')->pluck('code')->map(fn ($c) => (string) $c)->all();
        if (! in_array($preferred, $used, true)) {
            return $preferred;
        }
        for ($i = 5112; $i <= 5199; $i++) {
            if (! in_array((string) $i, $used, true)) {
                return (string) $i;
            }
        }

        return null;
    }

    /** Hanya menghapus akun yang DIBUAT migrasi ini dan belum pernah dipakai. Tautan KAS TUNAI dibiarkan (benar). */
    public function down(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }
        $ids = json_decode((string) DB::table('settings')->where('key', self::CREATED_KEY)->value('value'), true) ?: [];
        foreach ($ids as $id) {
            $used = DB::table('journal_items')->where('account_id', $id)->exists()
                || DB::table('chart_of_accounts')->where('parent_id', $id)->exists()
                || DB::table('bank_transactions')->where('chart_of_account_id', $id)->exists();
            if (! $used) {
                DB::table('chart_of_accounts')->where('id', $id)->delete();
            }
        }
        DB::table('settings')->where('key', self::CREATED_KEY)->delete();
    }
};
