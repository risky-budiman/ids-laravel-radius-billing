<?php

namespace App\Services\Hr;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Pengaturan modul Kepegawaian (tabel settings, kunci hr_*). Nilai bawaan mengikuti aturan umum di Indonesia dan
 * bisa diubah di Kepegawaian › Pengaturan. Tarif BPJS & batas upah berubah dari waktu ke waktu — periksa setiap tahun.
 */
class HrSettings
{
    public const DEFAULTS = [
        // Absensi
        'hr_selfie_required' => '1',
        'hr_auto_absent' => '1',              // tandai Alpa otomatis bila hari kerja tanpa absen/cuti
        // Potongan
        'hr_late_deduction_mode' => 'none',   // none | per_occurrence | per_minute
        'hr_late_deduction_amount' => '0',
        'hr_absent_deduction' => '1',         // potong gaji per hari alpa / izin tidak dibayar (gaji pokok + tunjangan tetap ÷ hari kerja)
        // Lembur
        'hr_overtime_mode' => 'kepmen',       // kepmen (1/173 upah, 1,5x/2x) | flat (tarif per jam karyawan)
        'hr_overtime_flat_rate' => '0',
        // Komisi
        'hr_include_sales_commission' => '1', // saldo komisi sales dibayar bersama gaji
        // BPJS (persen)
        'hr_bpjs_kes_company' => '4',
        'hr_bpjs_kes_employee' => '1',
        'hr_bpjs_kes_cap' => '12000000',
        'hr_bpjs_jht_company' => '3.7',
        'hr_bpjs_jht_employee' => '2',
        'hr_bpjs_jp_company' => '2',
        'hr_bpjs_jp_employee' => '1',
        'hr_bpjs_jp_cap' => '11086300',   // berlaku iuran Maret 2026 (surat BPJS TK B/1226/022026)
        'hr_bpjs_jkk' => '0.24',
        'hr_bpjs_jkm' => '0.3',
        // PPh 21
        'hr_pph21_enabled' => '1',
    ];

    public static function get(string $key): string
    {
        return (string) get_setting($key, self::DEFAULTS[$key] ?? '');
    }

    public static function float(string $key): float
    {
        return (float) str_replace(',', '.', self::get($key));
    }

    public static function bool(string $key): bool
    {
        return self::get($key) === '1';
    }

    public static function set(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => (string) $value, 'type' => 'string']);
        }
        Cache::forget('app_settings');
    }

    /** ID akun COA untuk jurnal penggajian (diisi migrasi 2026_12_01_000002, bisa diganti di Pengaturan). */
    public static function account(string $key): ?int
    {
        $id = get_setting($key);

        return $id ? (int) $id : null;
    }

    public const ACCOUNT_KEYS = [
        'hr_acc_salary_expense' => 'Beban gaji & tunjangan',
        'hr_acc_bpjs_expense' => 'Beban BPJS perusahaan',
        'hr_acc_salary_payable' => 'Utang gaji',
        'hr_acc_bpjs_payable' => 'Utang BPJS',
        'hr_acc_pph21_payable' => 'Utang PPh 21',
        'hr_acc_employee_receivable' => 'Piutang karyawan (potongan kasbon & potongan lain)',
    ];
}
