<?php

namespace App\Rules;

use App\Models\ChartOfAccount;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Tolak akun induk (header, mis. 5000 BEBAN / PENGELUARAN) pada input transaksi kas/bank & jurnal manual.
 * Mutasi di akun induk membuat laporan tidak konsisten (lihat docs/accounting.md › Akun induk).
 */
class PostableAccount implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $account = ChartOfAccount::find($value);
        if ($account && $account->isHeader()) {
            $fail("Akun {$account->code} – {$account->name} adalah akun induk (header). Pilih akun rincian di bawahnya.");
        }
    }
}
