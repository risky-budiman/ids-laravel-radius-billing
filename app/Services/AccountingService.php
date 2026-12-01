<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalItem;
use Illuminate\Support\Facades\DB;

class AccountingService
{
    /**
     * Record a journal entry for an invoice generation (Cash Basis)
     * Debit: Piutang Pelanggan (1104)
     * Credit: Pendapatan Ditangguhkan (2102) — Revenue NOT yet recognized
     */
    public function recordInvoiceGenerated($invoice)
    {
        return DB::transaction(function () use ($invoice) {
            $debitAccountId = ChartOfAccount::where('code', '1104')->first()->id; // Piutang Pelanggan
            $creditAccountId = ChartOfAccount::where('code', '2102')->first()->id; // Pendapatan Ditangguhkan (bukan Pendapatan)
            $taxAccountId = $invoice->tax?->chart_of_account_id ?? ChartOfAccount::where('code', '2103')->first()?->id;

            $date = $invoice->created_at ?? now();
            if (is_accounting_locked($date)) {
                \Illuminate\Support\Facades\Log::warning("Attempted to record invoice journal in locked period: " . $invoice->invoice_number);
                return null;
            }

            $journal = Journal::create([
                'date' => $date,
                'reference' => 'BILL-' . $invoice->invoice_number,
                'description' => 'Penagihan Invoice ' . $invoice->invoice_number . ' - ' . $invoice->customer->name,
                'created_by' => system_user_id(),
            ]);

            // Debit: Piutang Pelanggan (Total Amount)
            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $debitAccountId,
                'debit' => $invoice->amount,
                'credit' => 0,
            ]);

            // Credit: Pendapatan Ditangguhkan (Total Amount including uncollected Tax)
            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $invoice->amount,
            ]);

            return $journal;
        });
    }

    /** Akun pendapatan (dibuat di bawah 4000 bila belum ada). */
    private function incomeAccountId(string $code, string $name): int
    {
        return ChartOfAccount::firstOrCreate(['code' => $code], [
            'name' => $name, 'type' => 'income', 'is_active' => true,
            'parent_id' => ChartOfAccount::where('code', '4000')->value('id'),
        ])->id;
    }

    /**
     * Denda keterlambatan ditambahkan ke invoice (fitur opsional): menambah piutang.
     * Debit: Piutang Pelanggan (1104) / Kredit: Pendapatan Ditangguhkan (2102) — diakui sebagai
     * Pendapatan Denda (4104) saat invoice dibayar (basis kas, sama seperti tagihan langganan).
     */
    public function recordLateFee($invoice, float $fee)
    {
        if ($fee <= 0 || is_accounting_locked(now())) {
            return null;
        }

        return DB::transaction(function () use ($invoice, $fee) {
            $journal = Journal::create([
                'date' => now(),
                'reference' => 'FEE-' . $invoice->invoice_number,
                'description' => 'Denda keterlambatan Invoice ' . $invoice->invoice_number . ' - ' . $invoice->customer->name,
                'created_by' => system_user_id(),
            ]);
            JournalItem::create(['journal_id' => $journal->id, 'account_id' => ChartOfAccount::where('code', '1104')->value('id'), 'debit' => $fee, 'credit' => 0]);
            JournalItem::create(['journal_id' => $journal->id, 'account_id' => ChartOfAccount::where('code', '2102')->value('id'), 'debit' => 0, 'credit' => $fee]);

            return $journal;
        });
    }

    /**
     * Record a journal entry for an invoice payment (Cash Basis Revenue & Tax Recognition)
     * Part 1 — Clear receivable:
     *   Debit: Bank (1102) / Linked Account
     *   Credit: Piutang Pelanggan (1104)
     * Part 2 — Recognize revenue & Tax Liability:
     *   Debit: Pendapatan Ditangguhkan (2102)
     *   Credit: Pendapatan Internet (4101) -> Subtotal
     *   Credit: Hutang Pajak / PPN (2103) -> Tax Amount
     */
    public function recordInvoicePayment($invoice, $bankAccount)
    {
        return DB::transaction(function () use ($invoice, $bankAccount) {
            // 1. Determine Accounts
            $bankAccountId = $bankAccount->chart_of_account_id ?? ChartOfAccount::where('code', '1102')->first()->id;
            $piutangAccountId = ChartOfAccount::where('code', '1104')->first()->id;
            $deferredAccountId = ChartOfAccount::where('code', '2102')->first()->id; // Pendapatan Ditangguhkan
            $revenueAccountId = ChartOfAccount::where('code', '4101')->first()->id;  // Pendapatan Internet
            $taxAccountId = $invoice->tax?->chart_of_account_id ?? ChartOfAccount::where('code', '2103')->first()?->id;

            $date = now();
            if (is_accounting_locked($date)) {
                \Illuminate\Support\Facades\Log::warning("Attempted to record payment journal in locked period: " . $invoice->invoice_number);
                return null;
            }

            // 2. Create Journal 1: Payment Receipt (Clear Receivable: Debit Bank, Credit Piutang)
            $journalPayment = Journal::create([
                'date' => now(),
                'reference' => 'PAY-' . $invoice->invoice_number,
                'description' => 'Pembayaran Invoice ' . $invoice->invoice_number . ' - ' . $invoice->customer->name,
                'created_by' => system_user_id(),
            ]);

            JournalItem::create([
                'journal_id' => $journalPayment->id,
                'account_id' => $bankAccountId,
                'debit' => $invoice->amount,
                'credit' => 0,
            ]);

            JournalItem::create([
                'journal_id' => $journalPayment->id,
                'account_id' => $piutangAccountId,
                'debit' => 0,
                'credit' => $invoice->amount,
            ]);

            // 3. Create Journal 2: Revenue Recognition (Debit Deferred Income, Credit Revenue & Tax)
            $journalRevenue = Journal::create([
                'date' => now(),
                'reference' => 'REV-' . $invoice->invoice_number,
                'description' => 'Pengakuan Pendapatan & PPN Invoice ' . $invoice->invoice_number . ' - ' . $invoice->customer->name,
                'created_by' => system_user_id(),
            ]);

            // Komponen invoice ini + tunggakan yang digabung ke dalamnya (fitur opsional Gabung invoice)
            $parts = collect([$invoice])->concat($invoice->mergedInvoices()->get());
            $amount = (float) $invoice->amount;
            $tax = (float) $parts->sum(fn ($i) => (float) $i->tax_amount);
            $fee = (float) $parts->sum(fn ($i) => (float) $i->late_fee);
            $discount = (float) $parts->sum(fn ($i) => (float) $i->discount_amount);
            $feeAccountId = $fee > 0 ? $this->incomeAccountId('4104', 'Pendapatan Denda Keterlambatan') : null;
            $discountAccountId = $discount > 0 ? $this->incomeAccountId('4105', 'Diskon Penjualan (Contra Income)') : null;
            if (! $taxAccountId) {
                $tax = 0.0;   // tanpa akun pajak, PPN ikut diakui sebagai pendapatan (seperti sebelumnya)
            }

            // Pendapatan kotor = nominal − PPN − denda + diskon. Diskon didebit ke 4105 (dulu tidak dicatat,
            // sehingga jurnal invoice berdiskon tidak seimbang: debit < kredit sebesar diskon).
            $revenue = round($amount - $tax - $fee + ($discountAccountId ? $discount : 0), 2);

            JournalItem::create([
                'journal_id' => $journalRevenue->id,
                'account_id' => $deferredAccountId,
                'debit' => $amount,
                'credit' => 0,
            ]);

            if ($discountAccountId) {
                JournalItem::create([
                    'journal_id' => $journalRevenue->id,
                    'account_id' => $discountAccountId,
                    'debit' => $discount,
                    'credit' => 0,
                ]);
            }

            JournalItem::create([
                'journal_id' => $journalRevenue->id,
                'account_id' => $revenueAccountId,
                'debit' => 0,
                'credit' => $revenue,
            ]);

            if ($tax > 0) {
                JournalItem::create([
                    'journal_id' => $journalRevenue->id,
                    'account_id' => $taxAccountId,
                    'debit' => 0,
                    'credit' => $tax,
                ]);
            }

            if ($fee > 0) {
                JournalItem::create([
                    'journal_id' => $journalRevenue->id,
                    'account_id' => $feeAccountId,
                    'debit' => 0,
                    'credit' => $fee,
                ]);
            }

            return $journalPayment;
        });
    }

    /**
     * Record a journal entry for installation fee payment
     */
    public function recordInstallationPayment($customer, $amount, $bankAccount)
    {
        return DB::transaction(function () use ($customer, $amount, $bankAccount) {
            $debitAccountId = $bankAccount->chart_of_account_id ?? ChartOfAccount::where('code', '1102')->first()->id;
            $creditAccountId = ChartOfAccount::where('code', '4102')->first()->id; // Pendapatan Instalasi
            
            $date = now();
            if (is_accounting_locked($date)) {
                \Illuminate\Support\Facades\Log::warning("Attempted to record installation journal in locked period: " . $customer->customer_code);
                return null;
            }

            $journal = Journal::create([
                'date' => now(),
                'reference' => 'INST-' . $customer->customer_code,
                'description' => 'Pembayaran Biaya Instalasi - ' . $customer->name,
                'created_by' => system_user_id(),
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $debitAccountId,
                'debit' => $amount,
                'credit' => 0,
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $amount,
            ]);

            return $journal;
        });
    }

    /**
     * Record a general bank transaction (income/expense)
     */
    public function recordBankTransaction($transaction)
    {
        if (is_accounting_locked($transaction->transaction_date)) {
            \Illuminate\Support\Facades\Log::warning("Attempted to record bank transaction journal in locked period: TRX-" . $transaction->id);
            return null;
        }

        return DB::transaction(function () use ($transaction) {
            $bankAccount = $transaction->bankAccount;
            $coaBank = $bankAccount->chart_of_account_id 
                ? ChartOfAccount::find($bankAccount->chart_of_account_id)
                : ChartOfAccount::where('code', '1102')->first();
            
            if (!$coaBank) {
                \Illuminate\Support\Facades\Log::error("Missing CoA for Bank Account (1102) during TRX-" . $transaction->id);
                return null;
            }
            
            $coaBankId = $coaBank->id;
            
            $isIncome = $transaction->type === 'income' || $transaction->type === 'deposit';
            
            // Transfer antar rekening sendiri: hanya sisi keluar yang dijurnal (Dr bank tujuan / Cr bank asal),
            // bukan pendapatan/beban (dulu kedua sisi jatuh ke akun bawaan 4103 & 5106)
            $partner = ! $transaction->chart_of_account_id && method_exists($transaction, 'transferPartner') ? $transaction->transferPartner() : null;
            if ($partner) {
                if ($isIncome) {
                    return null;
                }
                $partnerCoa = $partner->bankAccount?->chart_of_account_id ?: ChartOfAccount::where('code', '1102')->value('id');
                $journal = Journal::create(['date' => $transaction->transaction_date, 'reference' => 'TRX-' . $transaction->id,
                    'description' => $transaction->description, 'created_by' => $transaction->created_by ?? system_user_id()]);
                JournalItem::create(['journal_id' => $journal->id, 'account_id' => $partnerCoa, 'debit' => $transaction->amount, 'credit' => 0]);
                JournalItem::create(['journal_id' => $journal->id, 'account_id' => $coaBankId, 'debit' => 0, 'credit' => $transaction->amount]);

                return $journal;
            }

            // Determine Offset Account (Category)
            $offsetAccountId = $transaction->chart_of_account_id;
            if (!$offsetAccountId) {
                $code = $isIncome ? '4103' : '5106'; // Default Income / Expense
                $offsetAccount = ChartOfAccount::where('code', $code)->first();
                if (!$offsetAccount) {
                    \Illuminate\Support\Facades\Log::error("Missing default CoA ($code) during TRX-" . $transaction->id);
                    return null;
                }
                $offsetAccountId = $offsetAccount->id;
            }

            $journal = Journal::create([
                'date' => $transaction->transaction_date,
                'reference' => 'TRX-' . $transaction->id,
                'description' => $transaction->description,
                'created_by' => $transaction->created_by ?? system_user_id(),
            ]);

            if ($isIncome) {
                $debitAccountId = $coaBankId;
                $creditAccountId = $offsetAccountId;
            } else {
                $debitAccountId = $offsetAccountId;
                $creditAccountId = $coaBankId;
            }

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $debitAccountId,
                'debit' => $transaction->amount,
                'credit' => 0,
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $transaction->amount,
            ]);

            return $journal;
        });
    }
    /**
     * Record a journal entry for inventory stock-in (Purchase)
     * Debit: Persediaan Barang (1104)
     * Debit: PPN Masukan (1105) - if any
     * Credit: Kas Utama (1101)
     */
    /**
     * @param  string  $creditCode  2101 Hutang Vendor (pembelian kredit). Pembelian tunai/transfer TIDAK lewat sini:
     *                              dicatat sebagai transaksi Kas & Bank (saldo rekening ikut berkurang).
     */
    public function recordInventoryPurchase($movement, string $creditCode = '2101')
    {
        if ($movement->type !== 'in') return null;

        if (is_accounting_locked($movement->created_at)) {
            \Illuminate\Support\Facades\Log::warning("Attempted to record inventory purchase in locked period: MOV-" . $movement->id);
            return null;
        }

        return DB::transaction(function () use ($movement, $creditCode) {
            $inventoryAccountId = ChartOfAccount::where('code', '1105')->first()?->id; // Persediaan Barang
            $taxInputAccountId = ChartOfAccount::where('code', '1106')->first()?->id; // PPN Masukan
            $creditAccountId = ChartOfAccount::where('code', $creditCode)->first()?->id; // Hutang Vendor (bawaan)

            if (!$inventoryAccountId || !$creditAccountId) {
                \Illuminate\Support\Facades\Log::error("Missing CoA for Inventory Purchase (1105/{$creditCode})");
                return null;
            }

            if ($movement->total_amount <= 0) {
                return null;
            }

            $journal = Journal::create([
                'date' => $movement->created_at,
                'reference' => 'STOCK-IN-' . ($movement->reference ?? $movement->id),
                'description' => 'Pembelian/Masuk Barang: ' . $movement->item->name . ' (' . $movement->quantity . ' ' . $movement->item->unit . ')',
                'created_by' => $movement->user_id ?? system_user_id(),
            ]);

            // Debit: Persediaan Barang (Subtotal)
            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $inventoryAccountId,
                'debit' => $movement->subtotal,
                'credit' => 0,
            ]);

            // Debit: PPN Masukan (Tax Amount)
            if ($movement->tax_amount > 0 && $taxInputAccountId) {
                JournalItem::create([
                    'journal_id' => $journal->id,
                    'account_id' => $taxInputAccountId,
                    'debit' => $movement->tax_amount,
                    'credit' => 0,
                ]);
            }

            // Credit: Kas/Hutang (Total Amount)
            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $movement->total_amount,
            ]);

            return $journal;
        });
    }

    /**
     * Jurnal nilai persediaan untuk pemakaian / pengembalian / penyesuaian stok (nilai = jumlah × harga rata-rata).
     * Contoh: pemasangan modem Dr 1202 / Cr 1105; material Dr 5105 / Cr 1105; tarik perangkat Dr 1105 / Cr 1202.
     */
    public function recordInventoryValue($movement, string $debitCode, string $creditCode, float $value, string $description)
    {
        $value = round($value, 2);
        if ($value <= 0) {
            return null;
        }
        $date = $movement->created_at ?? now();
        if (is_accounting_locked($date)) {
            \Illuminate\Support\Facades\Log::warning("Inventory journal skipped (locked period): MOV-" . $movement->id);
            return null;
        }
        $debit = ChartOfAccount::where('code', $debitCode)->value('id');
        $credit = ChartOfAccount::where('code', $creditCode)->value('id');
        if (! $debit || ! $credit) {
            \Illuminate\Support\Facades\Log::error("Missing CoA {$debitCode}/{$creditCode} for inventory journal MOV-" . $movement->id);
            return null;
        }

        return DB::transaction(function () use ($movement, $debit, $credit, $value, $description, $date) {
            $journal = Journal::create([
                'date' => $date, 'reference' => 'INV-MOV-' . $movement->id, 'description' => $description,
                'created_by' => $movement->user_id ?? system_user_id(),
            ]);
            JournalItem::create(['journal_id' => $journal->id, 'account_id' => $debit, 'debit' => $value, 'credit' => 0]);
            JournalItem::create(['journal_id' => $journal->id, 'account_id' => $credit, 'debit' => 0, 'credit' => $value]);

            return $journal;
        });
    }

    /**
     * Record a journal entry for partner commission earn
     * Debit: Beban Komisi Mitra (5110)
     * Credit: Hutang Komisi Mitra (2104)
     */
    public function recordPartnerCommission($commission)
    {
        return DB::transaction(function () use ($commission) {
            $debitAccountId = ChartOfAccount::where('code', '5110')->first()?->id;
            $creditAccountId = ChartOfAccount::where('code', '2104')->first()?->id;

            if (!$debitAccountId || !$creditAccountId) {
                \Illuminate\Support\Facades\Log::error("Missing CoA for Partner Commission (5110/2104)");
                return null;
            }

            $date = $commission->created_at ?? now();
            if (is_accounting_locked($date)) {
                return null;
            }

            $journal = Journal::create([
                'date' => $date,
                'reference' => 'COMM-' . $commission->id,
                'description' => 'Komisi Mitra: ' . $commission->partner->name . ' - ' . $commission->customer->name . ' (Inv: ' . $commission->invoice->invoice_number . ')',
                'created_by' => system_user_id(),
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $debitAccountId,
                'debit' => $commission->amount,
                'credit' => 0,
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $commission->amount,
            ]);

            return $journal;
        });
    }

    /**
     * Record a journal entry for partner withdrawal payment
     * Debit: Hutang Komisi Mitra (2104)
     * Credit: Bank/Kas Account Linked to the withdrawal
     */
    public function recordPartnerWithdrawal($withdrawal, $bankAccount)
    {
        return DB::transaction(function () use ($withdrawal, $bankAccount) {
            $debitAccountId = ChartOfAccount::where('code', '2104')->first()?->id;
            $creditAccountId = $bankAccount->chart_of_account_id ?? ChartOfAccount::where('code', '1102')->first()->id;

            if (!$debitAccountId || !$creditAccountId) {
                \Illuminate\Support\Facades\Log::error("Missing CoA for Partner Withdrawal (2104/Bank)");
                return null;
            }

            $date = $withdrawal->payment_date ?? now();
            if (is_accounting_locked($date)) {
                return null;
            }

            $journal = Journal::create([
                'date' => $date,
                'reference' => 'WD-' . $withdrawal->id,
                'description' => 'Pencairan Komisi Mitra: ' . $withdrawal->partner->name . ' - Reff: ' . ($withdrawal->notes ?? $withdrawal->id),
                'created_by' => system_user_id(),
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $debitAccountId,
                'debit' => $withdrawal->amount,
                'credit' => 0,
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $withdrawal->amount,
            ]);

            return $journal;
        });
    }

    /**
     * Record a journal entry for sales commission earn
     * Debit: Beban Insentif Sales (5111)
     * Credit: Hutang Insentif Sales (2105)
     */
    public function recordSalesCommission($commission)
    {
        return DB::transaction(function () use ($commission) {
            $debitAccountId = ChartOfAccount::where('code', '5111')->first()?->id;
            $creditAccountId = ChartOfAccount::where('code', '2105')->first()?->id;

            if (!$debitAccountId || !$creditAccountId) {
                \Illuminate\Support\Facades\Log::error("Missing CoA for Sales Incentive (5111/2105)");
                return null;
            }

            $date = $commission->created_at ?? now();
            if (is_accounting_locked($date)) {
                return null;
            }

            $journal = Journal::create([
                'date' => $date,
                'reference' => 'SALE-COMM-' . $commission->id,
                'description' => 'Insentif Sales: ' . $commission->sales->name . ' - ' . $commission->customer->name . ' (Inv: ' . $commission->invoice->invoice_number . ')',
                'created_by' => system_user_id(),
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $debitAccountId,
                'debit' => $commission->commission_amount,
                'credit' => 0,
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $commission->commission_amount,
            ]);

            return $journal;
        });
    }

    /**
     * Record a journal entry for sales withdrawal payment
     * Debit: Hutang Insentif Sales (2105)
     * Credit: Bank/Kas Account
     */
    public function recordSalesWithdrawal($withdrawal, $bankAccount)
    {
        return DB::transaction(function () use ($withdrawal, $bankAccount) {
            $debitAccountId = ChartOfAccount::where('code', '2105')->first()?->id;
            $creditAccountId = $bankAccount->chart_of_account_id ?? ChartOfAccount::where('code', '1102')->first()->id;

            if (!$debitAccountId || !$creditAccountId) {
                \Illuminate\Support\Facades\Log::error("Missing CoA for Sales Withdrawal (2105/Bank)");
                return null;
            }

            $date = $withdrawal->processed_at ?? now();
            if (is_accounting_locked($date)) {
                return null;
            }

            $journal = Journal::create([
                'date' => $date,
                'reference' => 'SALE-WD-' . $withdrawal->id,
                'description' => 'Pencairan Insentif Sales: ' . $withdrawal->sales->name . ' - Reff: ' . ($withdrawal->reference_number ?? $withdrawal->id),
                'created_by' => system_user_id(),
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $debitAccountId,
                'debit' => $withdrawal->amount,
                'credit' => 0,
            ]);

            JournalItem::create([
                'journal_id' => $journal->id,
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $withdrawal->amount,
            ]);

            return $journal;
        });
    }

    /**
     * Satu-satunya perhitungan Laba Rugi: dipakai laporan Laba Rugi (web & API) dan dashboard supaya angkanya
     * selalu sama. Semua akun bertipe pendapatan/beban ikut — termasuk akun induk dan akun nonaktif yang masih
     * punya mutasi di periode itu (uangnya tetap nyata).
     *
     * @return array{income: \Illuminate\Support\Collection, expense: \Illuminate\Support\Collection, total_income: float, total_expense: float, net_profit: float}
     */
    public function profitLoss(string $startDate, string $endDate): array
    {
        $load = fn (array $types, bool $isExpense) => ChartOfAccount::whereIn('type', $types)
            ->with(['journalItems' => fn ($q) => $q->whereHas('journal', fn ($jq) => $jq->whereBetween('date', [$startDate, $endDate]))])
            ->orderBy('code')
            ->get()
            ->map(function ($account) use ($isExpense) {
                $debit = $account->journalItems->sum('debit');
                $credit = $account->journalItems->sum('credit');
                $account->period_balance = (float) ($isExpense ? $debit - $credit : $credit - $debit);

                return $account;
            })
            ->filter(fn ($a) => $a->journalItems->isNotEmpty() && $a->period_balance != 0)
            ->values();

        $income = $load(ChartOfAccount::INCOME_TYPES, false);
        $expense = $load(ChartOfAccount::EXPENSE_TYPES, true);
        $totalIncome = (float) $income->sum('period_balance');
        $totalExpense = (float) $expense->sum('period_balance');

        return [
            'income' => $income,
            'expense' => $expense,
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'net_profit' => $totalIncome - $totalExpense,
        ];
    }

    /**
     * Get a financial snapshot for a specific month/year
     */
    public function getFinancialSnapshot($month, $year)
    {
        $startDate = \Carbon\Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $endDate = \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        // 1. Laba bersih periode — perhitungan yang sama dengan laporan Laba Rugi & dashboard
        $netProfit = $this->profitLoss($startDate, $endDate)['net_profit'];

        // 2. Calculate Assets, Liabilities, Equity up to the end of period
        $accounts = ChartOfAccount::whereIn('type', ['asset', 'liability', 'equity'])->get();
        $totalAssets = 0;
        $totalLiabilities = 0;
        $totalEquity = 0;

        foreach ($accounts as $account) {
            $balance = JournalItem::whereHas('journal', function($q) use ($endDate) {
                $q->where('date', '<=', $endDate);
            })->where('account_id', $account->id)->get();

            if ($account->type === 'asset') {
                $totalAssets += ($balance->sum('debit') - $balance->sum('credit'));
            } elseif ($account->type === 'liability') {
                $totalLiabilities += ($balance->sum('credit') - $balance->sum('debit'));
            } elseif ($account->type === 'equity') {
                $totalEquity += ($balance->sum('credit') - $balance->sum('debit'));
            }
        }

        // Add cumulative retained/current earnings up to $endDate to Total Equity
        $cumIncome = JournalItem::whereHas('journal', function($q) use ($endDate) {
            $q->where('date', '<=', $endDate);
        })->whereHas('account', fn($q) => $q->whereIn('type', ['income', 'revenue']))->get();

        $cumExpense = JournalItem::whereHas('journal', function($q) use ($endDate) {
            $q->where('date', '<=', $endDate);
        })->whereHas('account', fn($q) => $q->whereIn('type', ['expense', 'cost_of_sales']))->get();

        $cumEarnings = ($cumIncome->sum('credit') - $cumIncome->sum('debit')) -
                       ($cumExpense->sum('debit') - $cumExpense->sum('credit'));

        $totalEquity += $cumEarnings;

        return [
            'net_profit' => (float) $netProfit,
            'total_assets' => (float) $totalAssets,
            'total_liabilities' => (float) $totalLiabilities,
            'total_equity' => (float) $totalEquity,
        ];
    }

    /**
     * Angka → kata (terbilang), mis. 1250000 → "satu juta dua ratus lima puluh ribu". Bagian sen diabaikan.
     * Hasil tanpa spasi di awal/ganda, sehingga ucfirst() di invoice benar-benar membuat huruf kapital.
     */
    public static function terbilang($nilai): string
    {
        $n = (int) floor(abs((float) $nilai));

        return $n === 0 ? 'nol' : trim(preg_replace('/\s+/', ' ', self::terbilangWords($n)));
    }

    private static function terbilangWords(int $n): string
    {
        $huruf = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];

        return match (true) {
            $n < 12 => ' ' . $huruf[$n],
            $n < 20 => self::terbilangWords($n - 10) . ' belas',
            $n < 100 => self::terbilangWords(intdiv($n, 10)) . ' puluh' . self::terbilangWords($n % 10),
            $n < 200 => ' seratus' . self::terbilangWords($n - 100),
            $n < 1000 => self::terbilangWords(intdiv($n, 100)) . ' ratus' . self::terbilangWords($n % 100),
            $n < 2000 => ' seribu' . self::terbilangWords($n - 1000),
            $n < 1000000 => self::terbilangWords(intdiv($n, 1000)) . ' ribu' . self::terbilangWords($n % 1000),
            $n < 1000000000 => self::terbilangWords(intdiv($n, 1000000)) . ' juta' . self::terbilangWords($n % 1000000),
            $n < 1000000000000 => self::terbilangWords(intdiv($n, 1000000000)) . ' milyar' . self::terbilangWords($n % 1000000000),
            default => self::terbilangWords(intdiv($n, 1000000000000)) . ' trilyun' . self::terbilangWords($n % 1000000000000),
        };
    }
}
