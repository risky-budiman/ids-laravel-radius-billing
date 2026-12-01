<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Akun untuk jurnal penggajian. Akun sejenis yang sudah ada (dicek dari kata kunci nama, mis. "Beban Gaji") dipakai,
 * bukan diduplikasi; yang belum ada dibuat dengan kode pilihan atau kode kosong berikutnya di rentangnya.
 * Akun yang dipakai disimpan di setting hr_acc_* dan bisa diganti di Kepegawaian › Pengaturan.
 */
return new class extends Migration
{
    private const CREATED_KEY = 'coa_created_by_2026_12_01';

    /** [setting, kode pilihan, nama, tipe, induk, kata kunci, rentang kode kosong] */
    private const ACCOUNTS = [
        ['hr_acc_salary_expense', '5102', 'Beban Gaji', 'expense', '5000', ['gaji'], [5112, 5199]],
        ['hr_acc_bpjs_expense', '5121', 'Beban BPJS Perusahaan', 'expense', '5000', ['bpjs'], [5112, 5199]],
        ['hr_acc_salary_payable', '2106', 'Utang Gaji', 'liability', '2000', ['utang gaji', 'hutang gaji'], [2106, 2199]],
        ['hr_acc_bpjs_payable', '2107', 'Utang BPJS', 'liability', '2000', ['bpjs'], [2106, 2199]],
        ['hr_acc_pph21_payable', '2108', 'Utang PPh 21', 'liability', '2000', ['pph 21', 'pph21', 'pph pasal 21'], [2106, 2199]],
        ['hr_acc_employee_receivable', '1107', 'Piutang Karyawan (Kasbon)', 'asset', '1000', ['piutang karyawan', 'kasbon'], [1107, 1199]],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('chart_of_accounts') || ! Schema::hasTable('settings')) {
            return;
        }
        $created = [];
        foreach (self::ACCOUNTS as [$key, $code, $name, $type, $parentCode, $keywords, $range]) {
            if (DB::table('settings')->where('key', $key)->exists()) {
                continue;
            }
            $id = DB::table('chart_of_accounts')->where('type', $type)->get(['id', 'name'])
                ->first(fn ($a) => collect($keywords)->contains(fn ($k) => str_contains(mb_strtolower((string) $a->name), $k)))?->id;
            if (! $id) {
                $free = $this->freeCode($code, $range);
                if (! $free) {
                    continue;
                }
                $id = DB::table('chart_of_accounts')->insertGetId([
                    'code' => $free, 'name' => $name, 'type' => $type,
                    'parent_id' => DB::table('chart_of_accounts')->where('code', $parentCode)->value('id'),
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $created[] = $id;
            }
            DB::table('settings')->insert(['key' => $key, 'value' => (string) $id, 'type' => 'string', 'created_at' => now(), 'updated_at' => now()]);
        }
        if ($created) {
            DB::table('settings')->updateOrInsert(['key' => self::CREATED_KEY], ['value' => json_encode($created)]);
        }
        // get_setting() membaca cache 'app_settings' (rememberForever): tanpa ini akun baru tidak terbaca sampai cache dibersihkan
        \Illuminate\Support\Facades\Cache::forget('app_settings');
    }

    private function freeCode(string $preferred, array $range): ?string
    {
        $used = DB::table('chart_of_accounts')->pluck('code')->map(fn ($c) => (string) $c)->all();
        if (! in_array($preferred, $used, true)) {
            return $preferred;
        }
        for ($i = $range[0]; $i <= $range[1]; $i++) {
            if (! in_array((string) $i, $used, true)) {
                return (string) $i;
            }
        }

        return null;
    }

    public function down(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }
        $ids = json_decode((string) DB::table('settings')->where('key', self::CREATED_KEY)->value('value'), true) ?: [];
        foreach ($ids as $id) {
            if (! DB::table('journal_items')->where('account_id', $id)->exists()) {
                DB::table('chart_of_accounts')->where('id', $id)->delete();
            }
        }
        DB::table('settings')->whereIn('key', array_merge([self::CREATED_KEY], array_column(self::ACCOUNTS, 0)))->delete();
        \Illuminate\Support\Facades\Cache::forget('app_settings');
    }
};
