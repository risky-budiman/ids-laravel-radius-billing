<?php

namespace App\Services\Finance;

use App\Models\ActivityLog;
use App\Models\BankAccount;
use App\Models\BankMutation;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\Gateway;
use App\Models\GatewayFeeRule;
use App\Models\GatewayTransaction;
use App\Models\Invoice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sinkron saldo payment gateway dengan Kas & Bank:
 *  - pembayaran invoice masuk gross ke rekening gateway (InvoiceService::markAsPaid), lalu BIAYA transaksinya dicatat
 *    (Dr 5109 Beban Payment Gateway / Cr Saldo Gateway) dari biaya asli callback (Xendit) atau tabel tarif per metode;
 *  - TARIK SALDO ke rekening bank = transfer (Dr bank / Cr saldo gateway) + biaya tarik (Dr 5109 / Cr saldo gateway);
 *  - PENYESUAIAN: saldo aplikasi disamakan dengan saldo asli di dashboard/API gateway lewat satu transaksi.
 */
class GatewayLedgerService
{
    public const PROVIDERS = ['midtrans' => 'MIDTRANS', 'xendit' => 'XENDIT', 'duitku' => 'DUITKU'];

    /** Rekening gateway di Kas & Bank, dipastikan bertaut akun aset "Saldo Gateway …" (dulu tanpa akun → jatuh ke 1102). */
    public function account(string $provider): BankAccount
    {
        $name = self::PROVIDERS[$provider] ?? strtoupper($provider);
        $account = BankAccount::firstOrCreate(['bank_name' => $name],
            ['account_name' => 'Gateway ' . $name, 'type' => 'payment_gateway', 'is_active' => true, 'balance' => 0]);
        if (! $account->chart_of_account_id && ($coa = $this->coaFor($name))) {
            DB::transaction(function () use ($account, $coa, $name) {
                $account->update(['chart_of_account_id' => $coa]);
                $this->moveLegacyBalance($account->fresh(), $coa, $name);
            });
        }

        return $account;
    }

    /**
     * Rekening gateway yang dulu tanpa akun: semua jurnalnya jatuh ke 1102 Bank BCA. Saat pertama ditautkan, saldonya
     * dipindah sekali (Dr Saldo Gateway / Cr 1102) agar saldo akun = saldo rekening dan 1102 tidak lagi menggelembung.
     */
    private function moveLegacyBalance(BankAccount $account, int $coa, string $name): void
    {
        $balance = round((float) $account->balance, 2);
        $fallback = ChartOfAccount::where('code', '1102')->value('id');
        $ref = 'GW-LINK-' . $name;
        if (abs($balance) < 0.01 || ! $fallback || $fallback === $coa || \App\Models\Journal::where('reference', $ref)->exists()) {
            return;
        }
        $journal = \App\Models\Journal::create(['date' => now()->toDateString(), 'reference' => $ref,
            'description' => "Pindah saldo rekening {$name} dari 1102 (jurnal lama tanpa akun gateway) ke Saldo Gateway {$name}", 'created_by' => system_user_id()]);
        \App\Models\JournalItem::create(['journal_id' => $journal->id, 'account_id' => $coa, 'debit' => max(0, $balance), 'credit' => max(0, -$balance)]);
        \App\Models\JournalItem::create(['journal_id' => $journal->id, 'account_id' => $fallback, 'debit' => max(0, -$balance), 'credit' => max(0, $balance)]);
        ActivityLog::log('gateway_linked', "Rekening {$name} ditautkan ke akun Saldo Gateway; saldo Rp " . number_format($balance, 0, ',', '.') . ' dipindah dari 1102.');
    }

    private function coaFor(string $name): ?int
    {
        $label = 'Saldo Gateway ' . $name;
        if ($id = ChartOfAccount::where('name', $label)->value('id')) {
            return $id;
        }
        $used = ChartOfAccount::pluck('code')->map(fn ($c) => (string) $c)->all();
        $code = collect(range(1110, 1199))->map(fn ($c) => (string) $c)->first(fn ($c) => ! in_array($c, $used, true));
        if (! $code) {
            return null;
        }
        $parent = ChartOfAccount::where('code', '1001')->value('id') ?? ChartOfAccount::where('code', '1000')->value('id');

        return ChartOfAccount::create(['code' => $code, 'name' => $label, 'type' => 'asset', 'parent_id' => $parent, 'is_active' => true])->id;
    }

    /** Kode metode bayar dari payload callback. */
    public static function methodFromPayload(string $provider, array $p): ?string
    {
        return match ($provider) {
            'midtrans' => ($p['payment_type'] ?? null) === 'bank_transfer'
                ? 'bank_transfer:' . strtolower((string) ($p['va_numbers'][0]['bank'] ?? (isset($p['permata_va_number']) ? 'permata' : 'lain')))
                : (($p['payment_type'] ?? null) === 'cstore' ? 'cstore:' . strtolower((string) ($p['store'] ?? '')) : ($p['payment_type'] ?? null)),
            'xendit' => trim(strtolower(($p['payment_method'] ?? '') . ':' . ($p['payment_channel'] ?? $p['bank_code'] ?? '')), ':') ?: null,
            'duitku' => $p['paymentCode'] ?? $p['paymentMethod'] ?? null,
            default => null,
        };
    }

    /** Biaya asli dari callback (hanya bila gateway mengirimnya). */
    public static function actualFeeFromPayload(string $provider, array $p): ?float
    {
        if ($provider === 'xendit' && isset($p['fees_paid_amount']) && is_numeric($p['fees_paid_amount'])) {
            return (float) $p['fees_paid_amount'];
        }

        return null;
    }

    public function ruleFor(string $provider, ?string $method): ?GatewayFeeRule
    {
        $rules = GatewayFeeRule::where('provider', $provider)->where('is_active', true)->get();

        if ($method) {
            // mis. bank_transfer:bca → bank_transfer → *
            foreach ([$method, explode(':', $method)[0]] as $m) {
                if ($rule = $rules->firstWhere('method', $m)) {
                    return $rule;
                }
            }
        }

        return $rules->firstWhere('method', '*');
    }

    /**
     * Setelah invoice lunas lewat gateway: catat pembayaran & biayanya. Idempoten per (gateway, order id).
     */
    public function recordPayment(Invoice $invoice, string $provider, ?string $method, float $gross, ?float $actualFee, string $externalId, ?CarbonImmutable $at = null): void
    {
        if (GatewayTransaction::where('provider', $provider)->where('type', 'payment')->where('external_id', $externalId)->exists()) {
            return;
        }
        $at ??= CarbonImmutable::now();
        $rule = $actualFee === null ? $this->ruleFor($provider, $method) : null;
        $fee = $actualFee ?? $rule?->feeFor($gross);
        $source = $actualFee !== null ? 'actual' : ($rule ? 'rule' : 'none');

        DB::transaction(function () use ($invoice, $provider, $method, $gross, $fee, $source, $externalId, $at) {
            GatewayTransaction::create(['provider' => $provider, 'type' => 'payment', 'external_id' => $externalId, 'invoice_id' => $invoice->id,
                'payment_method' => $method, 'amount' => $gross, 'fee_source' => $source, 'occurred_at' => $at,
                'note' => $source === 'none' ? 'Tarif metode ini belum diatur — biaya belum dicatat' : null]);
            if ($fee > 0) {
                $trx = $this->expense($this->account($provider), $fee, "Biaya {$this->label($provider)} {$invoice->invoice_number}" . ($method ? " ({$method})" : ''), $at, null);
                GatewayTransaction::create(['provider' => $provider, 'type' => 'fee', 'external_id' => $externalId, 'invoice_id' => $invoice->id,
                    'payment_method' => $method, 'amount' => $fee, 'fee_source' => $source, 'bank_transaction_id' => $trx->id, 'occurred_at' => $at]);
            }
        });
    }

    /**
     * Tarik saldo gateway ke rekening bank: $received masuk ke bank, $fee biaya tarik. Saldo gateway berkurang keduanya.
     */
    public function withdraw(string $provider, BankAccount $to, float $received, float $fee, string $date, ?string $reference, ?User $by, ?BankMutation $mutation = null, ?\Illuminate\Support\Collection $payments = null): GatewayTransaction
    {
        if ($received <= 0 || $fee < 0) {
            throw new \InvalidArgumentException('Nominal tidak valid.');
        }
        $gateway = $this->account($provider);
        if ($to->id === $gateway->id || $to->type === 'payment_gateway') {
            throw new \InvalidArgumentException('Rekening tujuan harus rekening bank/kas, bukan rekening gateway.');
        }
        $at = CarbonImmutable::parse($date);
        $ext = $reference ?: ($mutation ? 'MUT-' . $mutation->id : null);
        if ($ext && GatewayTransaction::where('provider', $provider)->where('type', 'withdrawal')->where('external_id', $ext)->exists()) {
            throw new \InvalidArgumentException("Penarikan dengan referensi {$ext} sudah dicatat.");
        }

        return DB::transaction(function () use ($provider, $to, $received, $fee, $at, $ext, $by, $mutation, $gateway, $payments) {
            [$out] = BankTransaction::transfer($gateway, $to, $received, $at, "Tarik saldo {$this->label($provider)} ke {$to->bank_name}" . ($ext ? " ({$ext})" : ''),
                "Settlement {$this->label($provider)}" . ($ext ? " ({$ext})" : ''), $by?->id, $ext);
            $row = GatewayTransaction::create(['provider' => $provider, 'type' => 'withdrawal', 'external_id' => $ext, 'amount' => $received,
                'bank_transaction_id' => $out->id, 'bank_mutation_id' => $mutation?->id, 'occurred_at' => $at, 'created_by' => $by?->id,
                'note' => 'Ke ' . $to->bank_name]);
            if ($fee > 0) {
                $trx = $this->expense($gateway, $fee, "Biaya tarik saldo {$this->label($provider)}" . ($ext ? " ({$ext})" : ''), $at, $by);
                GatewayTransaction::create(['provider' => $provider, 'type' => 'withdrawal_fee', 'external_id' => $ext, 'amount' => $fee,
                    'bank_transaction_id' => $trx->id, 'occurred_at' => $at, 'created_by' => $by?->id]);
            }
            // Pembayaran yang ikut dicairkan: dari pencocokan nominal / laporan payout, atau dicari dari nominal form
            $settled = $payments ?? $this->matchPayout($provider, $received + $fee);
            if ($settled) {
                GatewayTransaction::whereIn('id', $settled->pluck('id'))->update(['payout_id' => $row->id]);
                $row->update(['note' => 'Ke ' . $to->bank_name . ' · ' . $settled->count() . ' pembayaran']);
            }
            ActivityLog::log('gateway_withdrawal', "Tarik saldo {$this->label($provider)} ke {$to->bank_name}: diterima Rp " . number_format($received, 0, ',', '.')
                . ', biaya Rp ' . number_format($fee, 0, ',', '.'));

            return $row;
        });
    }

    /**
     * Samakan saldo aplikasi dengan saldo asli gateway. Selisih lebih (aplikasi > asli) dibebankan ke $accountId
     * (bawaan 5109); selisih kurang dicatat sebagai pendapatan $accountId (bawaan 4199).
     */
    public function adjust(string $provider, float $actualBalance, string $date, ?int $accountId, ?string $note, ?User $by): ?GatewayTransaction
    {
        $gateway = $this->account($provider);
        $diff = round((float) $gateway->balance - $actualBalance, 2);
        if (abs($diff) < 1) {
            return null;
        }
        $at = CarbonImmutable::parse($date);
        $type = $diff > 0 ? 'withdrawal' : 'deposit';
        $accountId ??= ChartOfAccount::where('code', $diff > 0 ? '5109' : '4199')->value('id');
        $trx = BankTransaction::create(['bank_account_id' => $gateway->id, 'chart_of_account_id' => $accountId, 'type' => $type, 'amount' => abs($diff),
            'description' => "Penyesuaian saldo {$this->label($provider)} ke saldo asli Rp " . number_format($actualBalance, 0, ',', '.') . ($note ? " — {$note}" : ''),
            'transaction_date' => $at, 'status' => 'completed', 'created_by' => $by?->id]);
        ActivityLog::log('gateway_adjusted', "Saldo {$this->label($provider)} disesuaikan " . ($diff > 0 ? '−' : '+') . 'Rp ' . number_format(abs($diff), 0, ',', '.')
            . ' menjadi Rp ' . number_format($actualBalance, 0, ',', '.'));

        return GatewayTransaction::create(['provider' => $provider, 'type' => 'adjustment', 'amount' => -$diff, 'bank_transaction_id' => $trx->id,
            'occurred_at' => $at, 'created_by' => $by?->id, 'note' => $note]);
    }

    /** Nominal bersih satu pembayaran: gross − biaya (termasuk koreksi biaya dari laporan payout). */
    public function netOf(GatewayTransaction $payment): float
    {
        $fees = GatewayTransaction::where('provider', $payment->provider)->where('external_id', $payment->external_id)
            ->whereIn('type', ['fee', 'fee_adjustment'])->sum('amount');

        return round($payment->amount - (float) $fees, 2);
    }

    /** Pembayaran yang belum ikut dicairkan, urut waktu. */
    public function unsettled(string $provider): \Illuminate\Support\Collection
    {
        return GatewayTransaction::where('provider', $provider)->where('type', 'payment')->whereNull('payout_id')
            ->orderBy('occurred_at')->orderBy('id')->limit(1000)->get();
    }

    /**
     * Cari sekelompok pembayaran berurutan (belum dicairkan) yang total bersihnya PERSIS sama dengan nominal payout.
     * Midtrans mencairkan per tanggal transaksi, jadi yang dicari adalah rentang berurutan; paling awal diutamakan.
     */
    public function matchPayout(string $provider, float $amount): ?\Illuminate\Support\Collection
    {
        $rows = $this->unsettled($provider)->values();
        $nets = $rows->map(fn ($r) => $this->netOf($r))->all();
        $n = count($nets);
        for ($i = 0; $i < $n; $i++) {
            $sum = 0.0;
            for ($j = $i; $j < $n; $j++) {
                $sum = round($sum + $nets[$j], 2);
                if (abs($sum - $amount) < 0.5) {
                    return $rows->slice($i, $j - $i + 1)->values();
                }
                if ($sum > $amount + 0.5) {
                    break;
                }
            }
        }

        return null;
    }

    /**
     * Ganti biaya estimasi (tarif) dengan biaya asli dari laporan payout. Selisih dicatat sekali per pembayaran
     * (lebih → 5109 bertambah, kurang → 5109 berkurang). Mengembalikan selisih yang dicatat (0 bila sudah sama).
     */
    public function correctFee(GatewayTransaction $payment, float $actualFee, ?User $by): float
    {
        if (GatewayTransaction::where('provider', $payment->provider)->where('type', 'fee_adjustment')->where('external_id', $payment->external_id)->exists()) {
            return 0.0;
        }
        $recorded = (float) GatewayTransaction::where('provider', $payment->provider)->where('external_id', $payment->external_id)->where('type', 'fee')->sum('amount');
        $diff = round($actualFee - $recorded, 2);
        if (abs($diff) < 1) {
            return 0.0;
        }

        return DB::transaction(function () use ($payment, $diff, $by, $actualFee) {
            $gateway = $this->account($payment->provider);
            $trx = BankTransaction::create(['bank_account_id' => $gateway->id, 'chart_of_account_id' => ChartOfAccount::where('code', '5109')->value('id'),
                'type' => $diff > 0 ? 'withdrawal' : 'deposit', 'amount' => abs($diff), 'transaction_date' => now(), 'status' => 'completed', 'created_by' => $by?->id,
                'description' => "Koreksi biaya {$this->label($payment->provider)} {$payment->external_id}: asli Rp " . number_format($actualFee, 0, ',', '.')]);
            GatewayTransaction::create(['provider' => $payment->provider, 'type' => 'fee_adjustment', 'external_id' => $payment->external_id,
                'invoice_id' => $payment->invoice_id, 'payment_method' => $payment->payment_method, 'amount' => $diff, 'fee_source' => 'actual',
                'bank_transaction_id' => $trx->id, 'occurred_at' => now(), 'created_by' => $by?->id, 'note' => 'Dari laporan payout']);
            $payment->update(['fee_source' => 'actual', 'note' => null]);

            return $diff;
        });
    }

    /** Saldo asli Xendit lewat API (GET /balance). Null bila kunci belum diatur / gagal. */
    public function liveBalance(string $provider): ?float
    {
        if ($provider !== 'xendit') {
            return null;
        }
        $key = Gateway::where('provider', 'xendit')->where('is_active', true)->first()?->credentials['secret_key'] ?? null;
        if (! $key) {
            return null;
        }
        try {
            $res = Http::withBasicAuth($key, '')->timeout(10)->get('https://api.xendit.co/balance');

            return $res->successful() && is_numeric($res->json('balance')) ? (float) $res->json('balance') : null;
        } catch (\Throwable $e) {
            Log::warning('Saldo Xendit gagal dibaca: ' . $e->getMessage());

            return null;
        }
    }

    /** Gateway yang namanya disebut di keterangan mutasi bank (dana settlement), mis. "MIDTRANS SETTLEMENT". */
    public static function providerInText(string $text): ?string
    {
        $upper = strtoupper($text);
        foreach (self::PROVIDERS as $key => $name) {
            if (str_contains($upper, $name)) {
                return $key;
            }
        }

        return null;
    }

    public function label(string $provider): string
    {
        return self::PROVIDERS[$provider] ?? strtoupper($provider);
    }

    private function expense(BankAccount $gateway, float $amount, string $description, CarbonImmutable $at, ?User $by): BankTransaction
    {
        return BankTransaction::create(['bank_account_id' => $gateway->id, 'chart_of_account_id' => ChartOfAccount::where('code', '5109')->value('id'),
            'type' => 'withdrawal', 'amount' => $amount, 'description' => $description, 'transaction_date' => $at, 'status' => 'completed',
            'created_by' => $by?->id]);
    }
}
