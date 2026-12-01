<?php

namespace App\Services\Finance;

use App\Models\ActivityLog;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\JournalItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Memindahkan baris jurnal yang terlanjur tercatat di akun induk Pendapatan/Beban (mis. 5000) ke akun rinciannya.
 * Hanya akun baris jurnal yang diganti (nominal, tanggal & pasangan jurnal tetap), jadi total laba rugi dan neraca
 * tidak berubah — aman juga untuk periode yang sudah tutup buku. Kategori transaksi Kas & Bank sumbernya ikut
 * dipindah agar edit di kemudian hari memakai akun yang sama.
 */
class HeaderReclassService
{
    /**
     * Saran akun dari kata kunci keterangan (SOP docs/accounting.md): [kode, kata kunci nama akun cadangan, kata kunci keterangan].
     */
    private const EXPENSE_RULES = [
        ['5101', ['bandwidth'], ['bandwidth', 'upstream', 'transit', 'isp ', 'internet kantor']],
        ['5102', ['gaji'], ['gaji', 'honor', 'thr', 'lembur', 'upah', 'bonus karyawan']],
        ['5103', ['listrik'], ['listrik', 'pln', 'token']],
        ['5104', ['sewa'], ['sewa', 'kontrakan', 'tiang']],
        ['5109', ['gateway'], ['midtrans', 'xendit', 'duitku', 'tripay', 'payment gateway']],
        ['5107', ['admin bank'], ['admin bank', 'biaya admin', 'adm bank']],
        ['5108', ['transfer'], ['biaya transfer', 'bi-fast', 'bifast', 'transfer antar']],
        ['5116', ['material'], ['kabel', 'konektor', 'connector', 'material', 'ongkir', 'ongkos kirim', 'aksesoris', 'splitter', 'patch', 'pipa', 'klem', 'isolasi', 'tray']],
        ['5119', ['atk', 'administrasi'], ['atk', 'kwitansi', 'materai', 'meterai', 'fotokopi', 'fotocopy', 'cetak', 'print', 'kertas', 'tinta', 'map']],
        ['5120', ['software'], ['whatsapp', 'software', 'langganan', 'domain', 'hosting', 'vps', 'aplikasi', 'lisensi', 'google', 'zoom']],
        ['5106', ['maintenance'], ['splic', 'perbaikan', 'maintenance', 'service ac', 'servis ac', 'perangkat', 'ganti modem', 'olt', 'router']],
        ['5105', ['operasional'], ['bbm', 'bensin', 'solar', 'pertalite', 'pertamax', 'parkir', 'tol', 'makan', 'uang jalan', 'service motor', 'servis motor',
            'kendaraan', 'operasional', 'saldo', 'top up', 'topup', 'pulsa', 'paket data', 'kuota']],
    ];

    private const INCOME_RULES = [
        ['4104', ['denda'], ['denda', 'telat']],
        ['4102', ['instalasi'], ['instalasi', 'pasang baru', 'psb']],
        ['4103', ['voucher', 'hotspot'], ['voucher', 'hotspot']],
        ['4199', ['lain'], ['bunga', 'jasa giro', 'lain', 'refund', 'cashback', 'selisih']],
    ];

    /** Baris jurnal di akun induk Pendapatan/Beban, lengkap dengan sumber & saran akun. */
    public function lines(): Collection
    {
        $headers = ChartOfAccount::whereIn('type', array_merge(ChartOfAccount::INCOME_TYPES, ChartOfAccount::EXPENSE_TYPES))->has('children')->get()->keyBy('id');
        if ($headers->isEmpty()) {
            return collect();
        }
        $items = JournalItem::with('journal')->whereIn('account_id', $headers->keys())->get()
            ->sortBy(fn ($i) => [$i->journal?->date?->format('Y-m-d'), $i->id])->values();
        $trxIds = $items->map(fn ($i) => $this->trxId($i))->filter()->unique();
        $trx = BankTransaction::with('bankAccount')->whereIn('id', $trxIds)->get()->keyBy('id');

        return $items->map(function (JournalItem $i) use ($headers, $trx) {
            $header = $headers[$i->account_id];
            $t = ($id = $this->trxId($i)) ? ($trx[$id] ?? null) : null;
            $text = trim(($t?->description ?? '') . ' ' . ($i->journal?->description ?? ''));
            $isExpense = in_array($header->type, ChartOfAccount::EXPENSE_TYPES, true);

            return [
                'item' => $i, 'header' => $header, 'trx' => $t, 'text' => $text,
                'amount' => $isExpense ? (float) $i->debit - (float) $i->credit : (float) $i->credit - (float) $i->debit,
                'locked' => $i->journal && is_accounting_locked($i->journal->date),
                'suggestion' => $this->suggest($text, $isExpense),
            ];
        });
    }

    /** Akun rincian yang boleh dipilih untuk baris di akun induk tertentu (tipe sama, bukan akun induk). */
    public function targets(ChartOfAccount $header): Collection
    {
        $types = in_array($header->type, ChartOfAccount::EXPENSE_TYPES, true) ? ChartOfAccount::EXPENSE_TYPES : ChartOfAccount::INCOME_TYPES;

        return ChartOfAccount::whereIn('type', $types)->where('is_active', true)->doesntHave('children')->orderBy('code')->get();
    }

    /**
     * @param  array<int|string, int|string|null>  $moves  [journal_item_id => account_id]
     * @return int jumlah baris yang dipindah
     */
    public function apply(array $moves, User $by): int
    {
        $moves = array_filter($moves);
        if (! $moves) {
            return 0;
        }

        return DB::transaction(function () use ($moves, $by) {
            $done = [];
            $items = JournalItem::with('journal')->whereIn('id', array_keys($moves))->lockForUpdate()->get();
            foreach ($items as $item) {
                $header = ChartOfAccount::find($item->account_id);
                $target = ChartOfAccount::find($moves[$item->id]);
                if (! $header || ! $header->isHeader() || ! $target || $target->isHeader()) {
                    continue;   // sudah dipindah orang lain / pilihan tidak valid
                }
                $sameGroup = in_array($header->type, ChartOfAccount::EXPENSE_TYPES, true) === in_array($target->type, ChartOfAccount::EXPENSE_TYPES, true)
                    && in_array($target->type, array_merge(ChartOfAccount::INCOME_TYPES, ChartOfAccount::EXPENSE_TYPES), true);
                if (! $sameGroup) {
                    continue;
                }
                $item->update(['account_id' => $target->id]);
                if (($id = $this->trxId($item)) && ($t = BankTransaction::find($id)) && (int) $t->chart_of_account_id === (int) $header->id) {
                    $t->update(['chart_of_account_id' => $target->id]);
                }
                $done[] = ($item->journal?->reference ?? 'J-' . $item->journal_id) . " {$header->code}→{$target->code} Rp " . number_format(abs((float) $item->debit - (float) $item->credit), 0, ',', '.');
            }
            if ($done) {
                ActivityLog::log('header_reclass', 'Memindahkan ' . count($done) . ' baris jurnal dari akun induk ke akun rincian: ' . implode('; ', $done));
            }

            return count($done);
        });
    }

    public function suggest(string $text, bool $expense): ?int
    {
        $text = ' ' . mb_strtolower($text) . ' ';
        foreach ($expense ? self::EXPENSE_RULES : self::INCOME_RULES as [$code, $nameKeys, $words]) {
            foreach ($words as $w) {
                if (str_contains($text, $w)) {
                    return $this->accountFor($code, $nameKeys, $expense);
                }
            }
        }

        return null;
    }

    private function accountFor(string $code, array $nameKeys, bool $expense): ?int
    {
        $types = $expense ? ChartOfAccount::EXPENSE_TYPES : ChartOfAccount::INCOME_TYPES;
        $byCode = ChartOfAccount::where('code', $code)->whereIn('type', $types)->doesntHave('children')->value('id');
        if ($byCode) {
            return $byCode;
        }

        return ChartOfAccount::whereIn('type', $types)->doesntHave('children')->get(['id', 'name'])
            ->first(fn ($a) => collect($nameKeys)->contains(fn ($k) => str_contains(mb_strtolower($a->name), $k)))?->id;
    }

    private function trxId(JournalItem $i): ?int
    {
        $ref = (string) $i->journal?->reference;

        return preg_match('/^TRX-(\d+)$/', $ref, $m) ? (int) $m[1] : null;
    }
}
