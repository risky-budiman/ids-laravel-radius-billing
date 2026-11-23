<?php

namespace App\Services;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Denda keterlambatan otomatis (fitur opsional, bawaan nonaktif). Dijalankan oleh billing harian (00:01):
 * invoice langganan yang belum dibayar N hari setelah jatuh tempo dikenai denda SATU KALI (flat atau persen
 * dari tagihan). Hanya invoice yang jatuh temponya sejak fitur diaktifkan — tunggakan lama tidak didenda.
 */
class LateFeeService
{
    public function __construct(private AccountingService $accounting)
    {
    }

    /** Invoice yang akan dikenai denda pada run berikutnya (tanpa melihat sakelar). */
    public function candidates(): Builder
    {
        $cfg = OptionalFeatures::lateFee();
        $cutoff = now()->subDays($cfg['after_days'])->toDateString();

        return Invoice::query()->recurringBill()
            ->where('status', 'unpaid')
            ->where('late_fee', 0)
            ->whereDate('due_date', '<', $cutoff)
            ->when($cfg['since'], fn ($q, $since) => $q->whereDate('due_date', '>=', $since))
            ->whereHas('customer');
    }

    /** Besar denda untuk satu invoice (dibulatkan ke rupiah). */
    public function feeFor(Invoice $invoice): float
    {
        $cfg = OptionalFeatures::lateFee();
        if ($cfg['value'] <= 0) {
            return 0.0;
        }
        // Persen dari tagihan invoice ini sendiri: tunggakan gabungan (carried_over_amount) tidak ikut,
        // karena tunggakan itu bisa sudah didenda di invoice asalnya (hindari denda ganda)
        $base = max(0, (float) $invoice->amount - (float) $invoice->carried_over_amount);
        $fee = $cfg['type'] === 'percent'
            ? ($base * min($cfg['value'], OptionalFeatures::LATE_FEE_MAX_PERCENT) / 100)
            : $cfg['value'];

        return round(max(0, $fee));
    }

    /** @return int jumlah invoice yang dikenai denda */
    public function apply(bool $dryRun = false, ?callable $log = null): int
    {
        if (! OptionalFeatures::enabled(OptionalFeatures::LATE_FEE)) {
            return 0;
        }

        $count = 0;
        foreach ($this->candidates()->with('customer')->get() as $invoice) {
            $fee = $this->feeFor($invoice);
            if ($fee <= 0) {
                continue;
            }
            if ($dryRun) {
                $log && $log("Dry-run: denda Rp " . number_format($fee, 0, ',', '.') . " untuk {$invoice->invoice_number}");
                $count++;

                continue;
            }

            $applied = DB::transaction(function () use ($invoice, $fee) {
                // Kunci & periksa ulang: dibayar/sudah didenda di antara pencarian dan penulisan → lewati
                $fresh = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
                if (! $fresh || $fresh->status !== 'unpaid' || (float) $fresh->late_fee > 0) {
                    return false;
                }
                $fresh->forceFill([
                    'late_fee' => $fee,
                    'late_fee_applied_at' => now(),
                    'amount' => round((float) $fresh->amount + $fee, 2),
                    // Link bayar lama memakai nominal lama → dibuat ulang saat dibuka
                    'payment_url' => null,
                    'payment_token' => null,
                    'payment_method' => null,
                    'notes' => trim(($fresh->notes ? $fresh->notes . PHP_EOL : '') . 'Denda keterlambatan Rp ' . number_format($fee, 0, ',', '.')
                        . ' (' . now()->format('d/m/Y') . ').'),
                ])->save();
                $this->accounting->recordLateFee($fresh, $fee);

                return true;
            });

            if ($applied) {
                $count++;
                Log::info("Denda keterlambatan Rp {$fee} ditambahkan ke {$invoice->invoice_number}");
                $log && $log("Denda Rp " . number_format($fee, 0, ',', '.') . " ditambahkan ke {$invoice->invoice_number}");
            }
        }

        return $count;
    }
}
