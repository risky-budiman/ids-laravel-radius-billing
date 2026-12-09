<?php

namespace App\Services\Reports;

use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalItem;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Arus kas metode langsung dari jurnal akun Kas & Bank (1001 dan turunannya) — dipakai laporan web,
 * ekspor Excel dan API.
 *
 * Setiap baris kas diklasifikasikan per AKUN LAWAN dengan nominal akun lawan itu sendiri (jurnal yang
 * dipecah, mis. pendapatan + PPN, tidak terhitung ganda). Kode akun per aktivitas bisa diatur
 * (Pengaturan klasifikasi di laporan Cash Flow); kode yang terdaftar didahulukan, sisanya menurut
 * tipe akun: pendapatan -> operasional masuk, beban -> operasional keluar, ekuitas/kewajiban ->
 * pendanaan masuk. Yang tidak masuk mana pun tampil sebagai "lainnya" agar saldo tetap cocok.
 *
 * Bisa dibatasi ke satu rekening (pilihan seperti Rekening Koran): uang dari/ke rekening kas/bank lain
 * menjadi baris "Transfer antar rekening", sehingga saldo awal/akhir = saldo akun rekening itu.
 */
class CashFlowService
{
    /** Bawaan: pembayaran invoice dijurnal Dr Bank / Cr 1104 Piutang, jadi 1104 = penerimaan dari pelanggan. */
    public const DEFAULTS = [
        'cashflow_operating_in_codes' => '1103,1104,2102',
        'cashflow_operating_out_codes' => '1105,1106,2101,2103,2104,2105',
        'cashflow_investing_codes' => '1201,1202',
    ];

    public const LABELS = [
        'cashflow_operating_in_codes' => 'Operasional — kas masuk',
        'cashflow_operating_out_codes' => 'Operasional — kas keluar',
        'cashflow_investing_codes' => 'Investasi — kas keluar',
    ];

    /** @return array<string, list<string>> */
    public function codes(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = self::parse((string) get_setting($key, $default));
        }

        return $out;
    }

    /** @param array<string, string> $values */
    public function saveCodes(array $values): void
    {
        foreach (self::DEFAULTS as $key => $default) {
            $codes = self::parse($values[$key] ?? '');
            Setting::updateOrCreate(['key' => $key], ['value' => implode(',', $codes)]);
        }
        Cache::forget('app_settings');
    }

    public static function parse(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', $value)))));
    }

    /** Id akun Kas & Bank: 1001 dan turunannya. */
    public function cashAccountIds(): \Illuminate\Support\Collection
    {
        return ChartOfAccount::where('code', '1001')
            ->orWhere('parent_id', fn ($q) => $q->select('id')->from('chart_of_accounts')->where('code', '1001'))
            ->pluck('id');
    }

    /**
     * Pilihan rekening untuk laporan: rekening Kas & Bank (nama seperti di Rekening Koran) yang terhubung ke akun
     * kas, ditambah akun kas yang belum punya rekening. value: "b{id rekening}" atau "c{id akun}".
     *
     * @return \Illuminate\Support\Collection<int, array{value: string, label: string, account_id: int, shared: bool}>
     */
    public function accountOptions(): \Illuminate\Support\Collection
    {
        $cash = $this->cashAccountIds();
        $coas = ChartOfAccount::whereIn('id', $cash)->orderBy('code')->get()->keyBy('id');
        $banks = \App\Models\BankAccount::whereIn('chart_of_account_id', $cash)->orderBy('bank_name')->orderBy('account_name')->get();
        $perCoa = $banks->countBy('chart_of_account_id');

        $options = $banks->map(fn ($b) => [
            'value' => 'b' . $b->id,
            'label' => trim($b->bank_name . ' · ' . $b->account_name . ($b->account_number ? ' · No. ' . $b->account_number : ''))
                . ' (' . ($coas[$b->chart_of_account_id]->code ?? '') . ')',
            'account_id' => (int) $b->chart_of_account_id,
            'shared' => ($perCoa[$b->chart_of_account_id] ?? 0) > 1,
        ]);
        foreach ($coas as $coa) {
            if (! $banks->contains('chart_of_account_id', $coa->id) && ! $coa->isHeader()) {
                $options->push(['value' => 'c' . $coa->id, 'label' => "Akun {$coa->code} {$coa->name}", 'account_id' => (int) $coa->id, 'shared' => false]);
            }
        }

        return $options->values();
    }

    /** Pilihan dari parameter "account" (kosong/"all" = semua rekening). @return array{0: string, 1: string, 2: array<int>|null, 3: bool} */
    public function resolveAccount(?string $param): array
    {
        if ($param === null || $param === '' || $param === 'all') {
            return ['all', 'Semua rekening Kas & Bank (gabungan)', null, false];
        }
        $opt = $this->accountOptions()->firstWhere('value', $param);
        if (! $opt) {
            return ['all', 'Semua rekening Kas & Bank (gabungan)', null, false];
        }

        return [$opt['value'], $opt['label'], [$opt['account_id']], $opt['shared']];
    }

    /** @param array<int>|null $onlyAccounts akun kas yang dihitung; null = semua akun Kas & Bank */
    public function compute(string $startDate, string $endDate, ?array $onlyAccounts = null): array
    {
        $codes = $this->codes();
        $allCash = $this->cashAccountIds();
        $cashAccounts = $onlyAccounts === null ? $allCash : collect($onlyAccounts)->intersect($allCash)->values();

        $journals = Journal::whereBetween('date', [$startDate, $endDate])
            ->whereHas('items', fn ($q) => $q->whereIn('account_id', $cashAccounts))
            ->with('items.account')
            ->get();

        $operatingIn = $operatingOut = $investingOut = $financingIn = $otherIn = $otherOut = $transferIn = $transferOut = 0.0;

        foreach ($journals as $journal) {
            $cashItems = $journal->items->whereIn('account_id', $cashAccounts);
            $offsets = $journal->items->whereNotIn('account_id', $cashAccounts);
            $netCash = (float) $cashItems->sum('debit') - (float) $cashItems->sum('credit');
            if (abs($netCash) < 0.005 || $offsets->isEmpty()) {
                continue;   // transfer di antara rekening yang dihitung: tidak mengubah total kas
            }

            $classified = 0.0;
            foreach ($offsets as $offset) {
                $type = $offset->account?->type;
                $code = (string) $offset->account?->code;
                $otherCash = $allCash->contains($offset->account_id);   // rekening kas/bank di luar pilihan
                if ($netCash > 0) {   // kas masuk: sisi kredit akun lawan
                    $amount = (float) $offset->credit - (float) $offset->debit;
                    if ($otherCash) {
                        $transferIn += $amount;
                    } elseif (in_array($code, $codes['cashflow_operating_in_codes'], true) || ($type === 'income' && ! in_array($code, $codes['cashflow_investing_codes'], true))) {
                        $operatingIn += $amount;
                    } elseif ($type === 'equity' || $type === 'liability') {
                        $financingIn += $amount;
                    } else {
                        continue;
                    }
                } else {              // kas keluar: sisi debit akun lawan
                    $amount = (float) $offset->debit - (float) $offset->credit;
                    if ($otherCash) {
                        $transferOut += $amount;
                    } elseif (in_array($code, $codes['cashflow_investing_codes'], true)) {
                        $investingOut += $amount;
                    } elseif (in_array($code, $codes['cashflow_operating_out_codes'], true) || $type === 'expense') {
                        $operatingOut += $amount;
                    } else {
                        continue;
                    }
                }
                $classified += $amount;
            }

            $rest = abs($netCash) - $classified;
            if (abs($rest) >= 0.005) {
                $netCash > 0 ? $otherIn += $rest : $otherOut += $rest;
            }
        }

        $netOperating = $operatingIn - $operatingOut;
        $netInvesting = -$investingOut;
        $netFinancing = $financingIn;
        $netOther = $otherIn - $otherOut;
        $netTransfer = $transferIn - $transferOut;
        $netIncrease = $netOperating + $netInvesting + $netFinancing + $netOther + $netTransfer;

        $cashBalance = fn (string $op, string $date) => (float) JournalItem::whereIn('account_id', $cashAccounts)
            ->whereHas('journal', fn ($q) => $q->where('date', $op, $date))
            ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) AS bal')->value('bal');

        $openingCash = $cashBalance('<', $startDate);
        $closingCash = $cashBalance('<=', $endDate);

        return compact(
            'operatingIn', 'operatingOut', 'investingOut', 'financingIn', 'otherIn', 'otherOut',
            'transferIn', 'transferOut', 'netTransfer',
            'netOperating', 'netInvesting', 'netFinancing', 'netOther', 'netIncrease',
            'openingCash', 'closingCash'
        );
    }
}
