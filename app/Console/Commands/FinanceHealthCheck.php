<?php

namespace App\Console\Commands;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pemeriksaan kesehatan pembukuan — HANYA MEMBACA. Jalankan sebelum & sesudah deploy/perbaikan lalu bandingkan:
 * laba bersih & total neraca harus tetap, jurnal harus seimbang, saldo rekening harus sama dengan mutasinya.
 */
class FinanceHealthCheck extends Command
{
    protected $signature = 'finance:health-check {--json : Keluaran JSON (untuk dibandingkan)}';

    protected $description = 'Periksa keseimbangan jurnal, saldo rekening vs mutasi & jurnal, laba rugi, dan pola jurnal yang salah (hanya membaca)';

    public function handle(): int
    {
        $r = [];
        $sum = fn ($types) => (float) DB::table('journal_items')->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_items.account_id')
            ->whereIn('chart_of_accounts.type', $types)->selectRaw('COALESCE(SUM(journal_items.debit - journal_items.credit), 0) as v')->value('v');

        // 1. Keseimbangan jurnal
        $r['journals'] = Journal::count();
        $r['total_debit'] = round((float) DB::table('journal_items')->sum('debit'), 2);
        $r['total_credit'] = round((float) DB::table('journal_items')->sum('credit'), 2);
        $unbalanced = DB::table('journal_items')->select('journal_id', DB::raw('SUM(debit) - SUM(credit) as diff'))->groupBy('journal_id')
            ->havingRaw('ABS(SUM(debit) - SUM(credit)) >= 0.01')->get();
        $r['unbalanced_journals'] = $unbalanced->count();

        // 2. Laba rugi & neraca (semua periode)
        $income = -$sum(ChartOfAccount::INCOME_TYPES);
        $expense = $sum(ChartOfAccount::EXPENSE_TYPES);
        $r['income'] = round($income, 2);
        $r['expense'] = round($expense, 2);
        $r['net_profit'] = round($income - $expense, 2);
        $r['assets'] = round($sum(['asset']), 2);
        $r['liabilities'] = round(-$sum(['liability']), 2);
        $r['equity'] = round(-$sum(['equity']), 2);

        // 3. Saldo rekening vs mutasinya, dan vs saldo akun COA-nya
        $mutationMismatch = [];
        $coaMismatch = [];
        $byCoa = [];
        foreach (BankAccount::orderBy('bank_name')->get() as $a) {
            $net = (float) BankTransaction::where('bank_account_id', $a->id)->selectRaw("COALESCE(SUM(CASE WHEN type = 'deposit' THEN amount ELSE -amount END), 0) as v")->value('v');
            if (abs($net - (float) $a->balance) >= 0.01) {
                $mutationMismatch[] = "{$a->bank_name}: saldo " . $this->rp($a->balance) . ' vs mutasi ' . $this->rp($net);
            }
            if ($a->chart_of_account_id) {
                $byCoa[$a->chart_of_account_id] = ($byCoa[$a->chart_of_account_id] ?? 0) + (float) $a->balance;
            }
        }
        foreach ($byCoa as $coaId => $balance) {
            $acc = ChartOfAccount::find($coaId);
            $journal = (float) DB::table('journal_items')->where('account_id', $coaId)->selectRaw('COALESCE(SUM(debit - credit), 0) as v')->value('v');
            if (abs($journal - $balance) >= 1) {
                $coaMismatch[] = "{$acc?->code} {$acc?->name}: saldo rekening " . $this->rp($balance) . ' vs jurnal ' . $this->rp($journal) . ' (selisih ' . $this->rp($balance - $journal) . ')';
            }
        }
        $r['bank_balance_vs_mutations'] = $mutationMismatch;
        $r['bank_balance_vs_journal'] = $coaMismatch;
        $r['bank_accounts_without_coa'] = BankAccount::whereNull('chart_of_account_id')->pluck('bank_name')->all();

        // 4. Pola salah yang diketahui
        $transferWrong = 0;
        $transferAmount = 0.0;
        foreach (BankTransaction::where('type', 'withdrawal')->whereNull('chart_of_account_id')->get() as $out) {
            $in = $out->transferPartner();
            if (! $in) {
                continue;
            }
            $banks = array_filter([$out->bankAccount?->chart_of_account_id, $in->bankAccount?->chart_of_account_id]);
            $bad = DB::table('journal_items')->join('journals', 'journals.id', '=', 'journal_items.journal_id')
                ->whereIn('journals.reference', ['TRX-' . $out->id, 'TRX-' . $in->id])->whereNotIn('journal_items.account_id', $banks ?: [0])->exists();
            if ($bad) {
                $transferWrong++;
                $transferAmount += (float) $out->amount;
            }
        }
        $r['transfers_booked_as_income_expense'] = $transferWrong;
        $r['transfers_booked_amount'] = round($transferAmount, 2);
        $opening = BankTransaction::where('type', 'deposit')->whereNull('chart_of_account_id')->where('description', 'Saldo Awal')->whereNull('related_transaction_id')->get()
            ->filter(fn ($t) => ! $t->transferPartner());
        $r['opening_balances_as_income'] = $opening->count();
        $r['opening_balances_amount'] = round((float) $opening->sum('amount'), 2);
        $r['header_account_balance'] = ChartOfAccount::headerPostings()->map(fn ($p) => "{$p['code']}: " . $this->rp($p['amount']))->values()->all();
        $refs = Journal::where('reference', 'like', 'TRX-%')->pluck('reference')->flip();
        $r['bank_transactions_without_journal'] = BankTransaction::whereNotNull('chart_of_account_id')->get()
            ->filter(fn ($t) => ! isset($refs['TRX-' . $t->id]) && ! $this->journaledElsewhere($t))->count();

        if ($this->option('json')) {
            $this->line(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $this->info('== Jurnal');
        $this->line("Jurnal: {$r['journals']} · total debit " . $this->rp($r['total_debit']) . ' · total kredit ' . $this->rp($r['total_credit']));
        $this->line('Jurnal tidak seimbang: ' . $r['unbalanced_journals'] . ($r['unbalanced_journals'] ? ' ⚠' : ' ✓'));
        $this->info('== Laba rugi & neraca (semua periode)');
        $this->line('Pendapatan ' . $this->rp($r['income']) . ' · Beban ' . $this->rp($r['expense']) . ' · Laba bersih ' . $this->rp($r['net_profit']));
        $this->line('Aset ' . $this->rp($r['assets']) . ' · Kewajiban ' . $this->rp($r['liabilities']) . ' · Ekuitas (tanpa laba berjalan) ' . $this->rp($r['equity']));
        $this->info('== Rekening');
        $this->line('Saldo ≠ total mutasi: ' . (count($mutationMismatch) ?: '0 ✓'));
        foreach ($mutationMismatch as $m) {
            $this->warn('  ' . $m);
        }
        $this->line('Saldo ≠ saldo akun COA di jurnal: ' . (count($coaMismatch) ?: '0 ✓'));
        foreach ($coaMismatch as $m) {
            $this->warn('  ' . $m);
        }
        if ($r['bank_accounts_without_coa']) {
            $this->warn('Rekening tanpa akun COA (jurnal jatuh ke 1102): ' . implode(', ', $r['bank_accounts_without_coa']));
        }
        $this->info('== Pola salah yang diketahui');
        $this->line("Transfer tercatat sebagai pendapatan/beban: {$transferWrong} (" . $this->rp($transferAmount) . ')' . ($transferWrong ? ' → finance:fix-transfer-journals' : ' ✓'));
        $this->line("Saldo awal sebagai pendapatan: {$r['opening_balances_as_income']} (" . $this->rp($r['opening_balances_amount']) . ')' . ($r['opening_balances_as_income'] ? ' → finance:fix-transfer-journals --opening' : ' ✓'));
        $this->line('Saldo di akun induk: ' . ($r['header_account_balance'] ? implode(', ', $r['header_account_balance']) . ' → Pindahkan dari Akun Induk' : '0 ✓'));
        $this->line("Transaksi Kas & Bank berkategori tanpa jurnal: {$r['bank_transactions_without_journal']}" . ($r['bank_transactions_without_journal'] ? ' → finance:rejournal' : ' ✓'));

        return self::SUCCESS;
    }

    /** Transaksi yang jurnalnya memang dibuat di tempat lain (gaji, pinjaman). */
    private function journaledElsewhere(BankTransaction $t): bool
    {
        return \App\Models\Hr\PayrollRun::where('bank_transaction_id', $t->id)->exists()
            || \App\Models\Hr\EmployeeLoan::where('bank_transaction_id', $t->id)->exists()
            || \App\Models\Hr\EmployeeLoanPayment::where('bank_transaction_id', $t->id)->exists();
    }

    private function rp($v): string
    {
        return ($v < 0 ? '-' : '') . 'Rp ' . number_format(abs((float) $v), 0, ',', '.');
    }
}
