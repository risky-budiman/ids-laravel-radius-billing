<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalItem;
use App\Services\AccountingService;
use Illuminate\Console\Command;

/**
 * Sebelum v1.12.2 transfer antar rekening (transfer biasa, setoran kasir, API) dijurnal per sisi ke akun bawaan:
 * sisi keluar Dr 5106 Beban Maintenance Jaringan, sisi masuk Cr 4103 Pendapatan Voucher/Hotspot — pendapatan & beban
 * menggelembung sebesar total transfer (laba bersih tetap). Perintah ini membuat ulang jurnalnya menjadi satu jurnal
 * Dr bank tujuan / Cr bank asal. Laba bersih & neraca tidak berubah, jadi juga dijalankan di periode tutup buku.
 *
 * --opening: "Saldo Awal" rekening yang dulu tercatat sebagai pendapatan 4103 dipindah ke modal 3100 (mengubah laba
 * periode itu — hanya bila disetujui keuangan).
 */
class FixTransferJournals extends Command
{
    protected $signature = 'finance:fix-transfer-journals {--apply : Simpan perubahan (tanpa ini hanya laporan)} {--opening : Sertakan Saldo Awal rekening (4103 → 3100 Modal)}';

    protected $description = 'Perbaiki jurnal transfer antar rekening (dan saldo awal) yang tercatat sebagai pendapatan/beban';

    public function handle(AccountingService $accounting): int
    {
        $apply = (bool) $this->option('apply');
        $fixed = 0;
        $total = 0.0;
        $rows = [];

        foreach (BankTransaction::with('bankAccount')->where('type', 'withdrawal')->whereNull('chart_of_account_id')->orderBy('id')->get() as $out) {
            $in = $out->transferPartner();
            if (! $in || $in->type !== 'deposit') {
                continue;
            }
            $banks = array_filter([$out->bankAccount?->chart_of_account_id, $in->bankAccount?->chart_of_account_id]);
            $journals = Journal::with('items')->whereIn('reference', ['TRX-' . $out->id, 'TRX-' . $in->id])->get();
            $wrong = $journals->flatMap->items->contains(fn ($i) => ! in_array($i->account_id, $banks, true));
            if (! $wrong && $journals->count() === 1) {
                continue;   // sudah benar
            }
            $rows[] = ['TRX-' . $out->id . '/' . $in->id, $out->transaction_date?->format('Y-m-d'), number_format((float) $out->amount, 0, ',', '.'),
                ($out->bankAccount?->bank_name ?? '?') . ' → ' . ($in->bankAccount?->bank_name ?? '?'), $journals->count() . ' jurnal lama'];
            $total += (float) $out->amount;
            if ($apply) {
                $this->rebuild($journals, fn () => $accounting->recordBankTransaction($out->fresh()));
                $fixed++;
            }
        }
        $this->info('Transfer antar rekening yang jurnalnya salah: ' . count($rows) . ' (total Rp ' . number_format($total, 0, ',', '.') . ' tercatat ganda sebagai pendapatan 4103 & beban 5106)');
        if ($rows) {
            $this->table(['Transaksi', 'Tanggal', 'Nominal', 'Rekening', 'Jurnal'], array_slice($rows, 0, 50));
        }

        $openingFixed = 0;
        $equity = ChartOfAccount::where('code', '3100')->value('id') ?? ChartOfAccount::where('type', 'equity')->doesntHave('children')->orderBy('code')->value('id');
        $openings = BankTransaction::where('type', 'deposit')->whereNull('chart_of_account_id')->whereNull('related_transaction_id')
            ->where('description', 'Saldo Awal')->get()->filter(fn ($t) => ! $t->transferPartner());
        if ($openings->isNotEmpty()) {
            $this->warn("Saldo Awal rekening tercatat sebagai pendapatan: {$openings->count()} transaksi, Rp " . number_format($openings->sum('amount'), 0, ',', '.')
                . ($this->option('opening') ? '' : ' — jalankan dengan --opening untuk memindahkannya ke modal 3100 (mengubah laba periode itu).'));
            if ($apply && $this->option('opening') && $equity) {
                foreach ($openings as $t) {
                    $journals = Journal::with('items')->where('reference', 'TRX-' . $t->id)->get();
                    $t->update(['chart_of_account_id' => $equity]);
                    $this->rebuild($journals, fn () => $accounting->recordBankTransaction($t->fresh()));
                    $openingFixed++;
                }
            }
        }

        if (! $apply) {
            $this->warn('Belum ada yang diubah. Jalankan dengan --apply untuk memperbaiki.');

            return self::SUCCESS;
        }
        ActivityLog::log('transfer_journals_fixed', "Jurnal transfer antar rekening diperbaiki: {$fixed} transfer (Rp " . number_format($total, 0, ',', '.')
            . ' tidak lagi tercatat sebagai pendapatan & beban)' . ($openingFixed ? "; {$openingFixed} saldo awal dipindah ke modal" : '') . '.');
        $this->info("Selesai: {$fixed} transfer diperbaiki" . ($openingFixed ? ", {$openingFixed} saldo awal dipindah ke modal" : '') . '.');

        return self::SUCCESS;
    }

    private function rebuild($journals, callable $create): void
    {
        $GLOBALS['bypass_accounting_lock'] = true;   // laba & neraca tetap, jadi periode tutup buku ikut dirapikan
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($journals, $create) {
                foreach ($journals as $j) {
                    JournalItem::where('journal_id', $j->id)->delete();
                    $j->delete();
                }
                $create();
            });
        } finally {
            unset($GLOBALS['bypass_accounting_lock']);
        }
    }
}
