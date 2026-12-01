<?php

namespace App\Console\Commands;

use App\Models\BankTransaction;
use App\Models\Journal;
use App\Services\AccountingService;
use Illuminate\Console\Command;

/**
 * Memulihkan jurnal TRX-… yang hilang karena transaksi Kas & Bank di periode tutup buku pernah diedit (sebelum v1.11.2
 * jurnal lamanya terhapus lalu gagal dibuat ulang — log: "Attempted to record bank transaction journal in locked period").
 * Jurnal dibuat ulang dengan data transaksi saat ini (tanggal, nominal, akun kategori), walau periodenya terkunci.
 * Bawaan hanya laporan; --apply untuk menyimpan.
 */
class RejournalBankTransactions extends Command
{
    protected $signature = 'finance:rejournal {ids?* : ID transaksi (angka di TRX-…)}
        {--from-log : Ambil ID dari peringatan "locked period" di storage/logs/laravel*.log}
        {--apply : Simpan jurnal (tanpa ini hanya menampilkan rencana)}';

    protected $description = 'Buat ulang jurnal TRX-… yang hilang untuk transaksi Kas & Bank';

    public function handle(AccountingService $accounting): int
    {
        $ids = collect($this->argument('ids'))->map(fn ($v) => (int) preg_replace('/\D/', '', (string) $v))->filter();
        if ($this->option('from-log')) {
            foreach (glob(storage_path('logs/laravel*.log')) ?: [] as $file) {
                preg_match_all('/locked period: TRX-(\d+)/', (string) file_get_contents($file), $m);
                $ids = $ids->merge(array_map('intval', $m[1]));
            }
        }
        $ids = $ids->unique()->sort()->values();
        if ($ids->isEmpty()) {
            $this->warn('Tidak ada ID transaksi. Contoh: php artisan finance:rejournal 657 1149 --apply, atau --from-log.');

            return self::SUCCESS;
        }

        $rows = [];
        $todo = [];
        foreach ($ids as $id) {
            $trx = BankTransaction::with('bankAccount', 'category')->find($id);
            $status = match (true) {
                ! $trx => 'transaksi tidak ada (sudah dihapus)',
                Journal::where('reference', 'TRX-' . $id)->exists() => 'jurnal sudah ada — dilewati',
                default => 'JURNAL HILANG → dibuat ulang',
            };
            if ($trx && str_starts_with($status, 'JURNAL')) {
                $todo[] = $trx;
            }
            $rows[] = ['TRX-' . $id, $trx?->transaction_date?->format('Y-m-d') ?? '-', $trx ? number_format((float) $trx->amount, 0, ',', '.') : '-',
                $trx?->category ? $trx->category->code . ' ' . $trx->category->name : '-', mb_substr((string) $trx?->description, 0, 40), $status];
        }
        $this->table(['Transaksi', 'Tanggal', 'Nominal', 'Akun kategori', 'Keterangan', 'Status'], $rows);

        if (! $todo) {
            $this->info('Tidak ada jurnal yang perlu dibuat ulang.');

            return self::SUCCESS;
        }
        if (! $this->option('apply')) {
            $this->warn(count($todo) . ' jurnal akan dibuat ulang. Jalankan lagi dengan --apply untuk menyimpan.');

            return self::SUCCESS;
        }

        $GLOBALS['bypass_accounting_lock'] = true;   // jurnal dikembalikan ke periode aslinya walau sudah tutup buku
        try {
            $done = 0;
            foreach ($todo as $trx) {
                if ($accounting->recordBankTransaction($trx)) {
                    $done++;
                } else {
                    $this->error("TRX-{$trx->id}: gagal dibuat (cek akun kategori / akun bank).");
                }
            }
        } finally {
            unset($GLOBALS['bypass_accounting_lock']);
        }
        \App\Models\ActivityLog::log('journals_rebuilt', "Jurnal Kas & Bank yang hilang dibuat ulang: {$done} transaksi (" . collect($todo)->map(fn ($t) => 'TRX-' . $t->id)->implode(', ') . ').');
        $this->info("{$done} jurnal dibuat ulang.");

        return self::SUCCESS;
    }
}
