<?php

namespace App\Services;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Gabung invoice (fitur opsional, bawaan nonaktif): saat invoice langganan baru terbit, tunggakan langganan
 * lama pelanggan yang belum dibayar dipindah ke invoice baru, sehingga pelanggan cukup membayar satu tagihan.
 *
 * - Invoice lama berstatus `merged` (merged_into_invoice_id → invoice baru); piutang & jurnal BILL-nya tetap.
 * - Invoice baru: amount += tunggakan, carried_over_amount = tunggakan, jatuh tempo = yang paling awal
 *   (waktu isolir tidak mundur karena penggabungan).
 * - Invoice baru dibayar → semua tunggakan ikut lunas (satu mutasi kas & satu jurnal pembayaran).
 * - Tunggakan lama dibayar terpisah (mis. lewat link lama) → dilepas dulu dari gabungan (detach).
 */
class InvoiceMergeService
{
    /** @return int jumlah invoice lama yang digabung */
    public function mergeInto(Invoice $invoice): int
    {
        if (! OptionalFeatures::enabled(OptionalFeatures::MERGE_INVOICE)) {
            return 0;
        }

        return DB::transaction(function () use ($invoice) {
            $target = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
            if (! $target || $target->status !== 'unpaid') {
                return 0;
            }
            $olds = Invoice::query()->recurringBill()
                ->where('customer_id', $target->customer_id)
                ->where('status', 'unpaid')
                ->whereKeyNot($target->id)
                ->whereNull('merged_into_invoice_id')
                ->orderBy('due_date')
                ->lockForUpdate()
                ->get();
            if ($olds->isEmpty()) {
                return 0;
            }

            $carried = round((float) $olds->sum(fn ($i) => (float) $i->amount), 2);
            Invoice::whereKey($olds->modelKeys())->update([
                'status' => Invoice::STATUS_MERGED,
                'merged_into_invoice_id' => $target->id,
                'payment_url' => null, 'payment_token' => null, 'payment_method' => null,
            ]);

            $earliest = $olds->pluck('due_date')->filter()->min();
            $target->forceFill([
                'amount' => round((float) $target->amount + $carried, 2),
                'carried_over_amount' => round((float) $target->carried_over_amount + $carried, 2),
                'due_date' => $earliest && (! $target->due_date || $earliest->lt($target->due_date)) ? $earliest : $target->due_date,
                'payment_url' => null, 'payment_token' => null, 'payment_method' => null,
                'notes' => trim(($target->notes ? $target->notes . PHP_EOL : '') . 'Termasuk tunggakan: '
                    . $olds->pluck('invoice_number')->implode(', ') . ' (Rp ' . number_format($carried, 0, ',', '.') . ').'),
            ])->save();

            Log::info("Gabung invoice: {$olds->count()} tunggakan (Rp {$carried}) digabung ke {$target->invoice_number}");

            return $olds->count();
        });
    }

    /**
     * Lepas invoice lama dari gabungan (dibayar terpisah / dipulihkan). Nominal tunggakan dikurangi dari
     * invoice penampung. Dipanggil di dalam transaksi pembayaran.
     */
    public function detach(Invoice $old): Invoice
    {
        if ($old->status !== Invoice::STATUS_MERGED || ! $old->merged_into_invoice_id) {
            return $old;
        }
        $target = Invoice::whereKey($old->merged_into_invoice_id)->lockForUpdate()->first();
        if ($target && $target->status === 'unpaid') {
            $target->forceFill([
                'amount' => round(max(0, (float) $target->amount - (float) $old->amount), 2),
                'carried_over_amount' => round(max(0, (float) $target->carried_over_amount - (float) $old->amount), 2),
                'payment_url' => null, 'payment_token' => null, 'payment_method' => null,
                'notes' => trim(($target->notes ? $target->notes . PHP_EOL : '') . "Tunggakan {$old->invoice_number} dibayar terpisah; dikeluarkan dari tagihan ini."),
            ])->save();
        }
        $old->forceFill(['status' => 'unpaid', 'merged_into_invoice_id' => null])->save();

        return $old->fresh();
    }

    /** Invoice penampung lunas → semua tunggakan di dalamnya ikut lunas. */
    public function settleMerged(Invoice $target): void
    {
        Invoice::where('merged_into_invoice_id', $target->id)
            ->where('status', Invoice::STATUS_MERGED)
            ->update(['status' => 'paid', 'paid_at' => now()]);
    }
}
