<?php

namespace App\Services\Hr;

use App\Models\ActivityLog;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\Hr\EmployeeLoan;
use App\Models\Hr\EmployeeLoanPayment;
use App\Models\Hr\PayrollRun;
use App\Models\User;
use App\Notifications\HrNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pinjaman karyawan: pengajuan → persetujuan HR (nominal, cicilan, bulan mulai) → pencairan dari kas/bank
 * (Dr Piutang Karyawan / Cr Kas-Bank) → cicilan dipotong dari gaji setiap bulan (masuk jurnal gaji, Cr Piutang
 * Karyawan) atau dibayar tunai (Dr Kas-Bank / Cr Piutang Karyawan) → lunas otomatis saat sisa 0.
 */
class LoanService
{
    use PostsJournals;

    public const MAX_TENOR = 36;

    /** Karyawan mengajukan sendiri, atau HR mencatat atas nama karyawan ($by). */
    public function request(User $employee, float $amount, int $tenor, string $reason, ?User $by = null): EmployeeLoan
    {
        if (! $employee->employee || ! $employee->employee->is_active) {
            throw new HrException('Data kepegawaian ' . ($by ? $employee->name : 'Anda') . ' belum diatur atau nonaktif.');
        }
        if ($amount < 10000) {
            throw new HrException('Nominal pinjaman minimal Rp10.000.');
        }
        if ($tenor < 1 || $tenor > self::MAX_TENOR) {
            throw new HrException('Lama cicilan 1–' . self::MAX_TENOR . ' bulan.');
        }
        if (EmployeeLoan::where('user_id', $employee->id)->whereIn('status', ['pending', 'approved'])->exists()) {
            throw new HrException('Masih ada pengajuan pinjaman yang menunggu persetujuan / pencairan.');
        }

        $loan = EmployeeLoan::create([
            'loan_number' => $this->nextNumber(), 'user_id' => $employee->id, 'amount' => round($amount), 'requested_tenor' => $tenor,
            'installment' => self::installmentFor($amount, $tenor), 'reason' => $reason, 'status' => 'pending',
            'requested_by' => ($by ?? $employee)->id,
        ]);
        User::whereIn('role', [User::ROLE_HR, User::ROLE_ADMINISTRATOR])->where('is_active', true)->whereKeyNot($employee->id)->get()
            ->each(fn (User $u) => $u->notify(new HrNotification("Pengajuan pinjaman: {$employee->name}",
                'Rp ' . number_format($loan->amount, 0, ',', '.') . " · {$tenor} bulan — {$reason}", route('hr.loans.show', $loan))));

        return $loan;
    }

    /** Cicilan dibulatkan ke atas ke ribuan (cicilan terakhir menyesuaikan sisa). */
    public static function installmentFor(float $amount, int $tenor): float
    {
        return (float) (ceil($amount / max(1, $tenor) / 1000) * 1000);
    }

    public function approve(User $reviewer, EmployeeLoan $loan, float $amount, float $installment, string $startPeriod, ?string $note = null): EmployeeLoan
    {
        $this->guard($reviewer, $loan, ['pending']);
        if ($amount < 10000 || $installment < 1000 || $installment > $amount) {
            throw new HrException('Nominal atau cicilan tidak valid (cicilan minimal Rp1.000 dan tidak melebihi pokok).');
        }
        if ((int) ceil($amount / $installment) > self::MAX_TENOR) {
            throw new HrException('Dengan cicilan itu pinjaman baru lunas lebih dari ' . self::MAX_TENOR . ' bulan. Naikkan cicilannya.');
        }
        $loan->update(['amount' => round($amount), 'installment' => round($installment), 'start_period' => $startPeriod, 'status' => 'approved',
            'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note]);
        $loan->user->notify(new HrNotification('Pinjaman disetujui', "{$loan->loan_number}: Rp " . number_format($loan->amount, 0, ',', '.')
            . ', cicilan Rp ' . number_format($loan->installment, 0, ',', '.') . '/bulan mulai gaji ' . self::periodLabel($startPeriod) . '. Menunggu pencairan.', route('my-loans.index')));

        return $loan;
    }

    public function reject(User $reviewer, EmployeeLoan $loan, string $note): EmployeeLoan
    {
        $this->guard($reviewer, $loan, ['pending']);
        $loan->update(['status' => 'rejected', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note]);
        $loan->user->notify(new HrNotification('Pinjaman ditolak', "{$loan->loan_number} — {$note}", route('my-loans.index')));

        return $loan;
    }

    /** Dibatalkan sebelum dicairkan: pemohon (saat menunggu) atau HR. */
    public function cancel(User $actor, EmployeeLoan $loan): EmployeeLoan
    {
        $ok = ($loan->status === 'pending' && ($actor->id === $loan->user_id || $actor->isHrManager()))
            || ($loan->status === 'approved' && $actor->isHrManager());
        if (! $ok) {
            throw new HrException('Pinjaman ini tidak bisa dibatalkan.');
        }
        $loan->update(['status' => 'canceled']);

        return $loan;
    }

    public function disburse(EmployeeLoan $loan, BankAccount $bank, string $date, User $by): EmployeeLoan
    {
        if ($loan->status !== 'approved') {
            throw new HrException('Hanya pinjaman yang sudah disetujui yang bisa dicairkan.');
        }
        $date = CarbonImmutable::parse($date)->startOfDay();
        $this->assertOpen($date);
        if ((float) $bank->balance < $loan->amount) {
            throw new HrException('Saldo ' . $bank->bank_name . ' tidak cukup untuk mencairkan Rp ' . number_format($loan->amount, 0, ',', '.') . '.');
        }
        [$receivable, $bankCoa] = [$this->receivable(), $this->bankCoa($bank)];

        return DB::transaction(function () use ($loan, $bank, $date, $by, $receivable, $bankCoa) {
            $trx = $this->bankTransaction($bank, 'withdrawal', $loan->amount, $receivable, $loan->loan_number,
                "Pencairan pinjaman karyawan {$loan->loan_number} — {$loan->user->name}", $date, $by);
            $journal = $this->journal($date, 'LOAN-' . $loan->loan_number, "Pencairan pinjaman {$loan->loan_number} — {$loan->user->name}",
                [[$receivable, $loan->amount], [$bankCoa, -$loan->amount]], $by);
            $loan->update(['status' => 'active', 'disbursed_at' => $date->toDateString(), 'disbursed_by' => $by->id, 'bank_account_id' => $bank->id,
                'journal_id' => $journal->id, 'bank_transaction_id' => $trx->id]);
            $loan->user->notify(new HrNotification('Pinjaman dicairkan', "{$loan->loan_number}: Rp " . number_format($loan->amount, 0, ',', '.')
                . ' dari ' . $bank->bank_name . '. Cicilan dipotong dari gaji mulai ' . self::periodLabel($loan->start_period) . '.', route('my-loans.index')));
            ActivityLog::log('loan_disbursed', "Mencairkan pinjaman {$loan->loan_number} {$loan->user->name} Rp " . number_format($loan->amount, 0, ',', '.') . " dari {$bank->bank_name}", $loan);

            return $loan;
        });
    }

    /** Pembayaran di luar gaji (tunai / transfer karyawan ke rekening perusahaan). */
    public function recordPayment(EmployeeLoan $loan, float $amount, BankAccount $bank, string $date, ?string $note, User $by): EmployeeLoanPayment
    {
        if ($loan->status !== 'active') {
            throw new HrException('Pembayaran hanya untuk pinjaman yang sedang berjalan.');
        }
        $amount = round($amount);
        $remaining = $loan->remaining();
        if ($amount < 1 || $amount > $remaining) {
            throw new HrException('Nominal pembayaran harus antara Rp1 dan sisa pinjaman Rp ' . number_format($remaining, 0, ',', '.') . '.');
        }
        if ($this->hasDraftDeduction($loan)) {
            throw new HrException('Ada draf penggajian yang sudah memuat cicilan pinjaman ini. Catat pembayaran setelah gaji itu disetujui, atau hitung ulang drafnya setelah ini.');
        }
        $date = CarbonImmutable::parse($date)->startOfDay();
        $this->assertOpen($date);
        [$receivable, $bankCoa] = [$this->receivable(), $this->bankCoa($bank)];

        return DB::transaction(function () use ($loan, $amount, $bank, $date, $note, $by, $receivable, $bankCoa) {
            $trx = $this->bankTransaction($bank, 'deposit', $amount, $receivable, $loan->loan_number,
                "Pembayaran pinjaman {$loan->loan_number} — {$loan->user->name}", $date, $by);
            $journal = $this->journal($date, 'LOAN-PAY-' . $loan->loan_number . '-' . $trx->id, "Pembayaran pinjaman {$loan->loan_number} — {$loan->user->name}",
                [[$bankCoa, $amount], [$receivable, -$amount]], $by);
            $payment = $loan->payments()->create(['date' => $date->toDateString(), 'amount' => $amount, 'method' => 'cash', 'bank_account_id' => $bank->id,
                'journal_id' => $journal->id, 'bank_transaction_id' => $trx->id, 'note' => $note, 'created_by' => $by->id]);
            $this->settle($loan->fresh());
            ActivityLog::log('loan_payment', "Pembayaran pinjaman {$loan->loan_number} {$loan->user->name} Rp " . number_format($amount, 0, ',', '.'), $loan);

            return $payment;
        });
    }

    /** Ubah cicilan (mis. karyawan minta diperkecil) atau tunda potongan gaji sementara. */
    public function updateTerms(EmployeeLoan $loan, float $installment, bool $paused): EmployeeLoan
    {
        if (! in_array($loan->status, ['approved', 'active'], true)) {
            throw new HrException('Hanya pinjaman yang disetujui / berjalan yang bisa diubah.');
        }
        $installment = round($installment);
        if ($installment < 1000) {
            throw new HrException('Cicilan minimal Rp1.000.');
        }
        $loan->update(['installment' => $installment, 'is_paused' => $paused]);

        return $loan;
    }

    // ---------------------------------------------------------------- Penggajian

    /**
     * Potongan cicilan untuk slip gaji bulan $period (draf). Nominal = min(cicilan, sisa); total dibatasi $maxTotal
     * (gaji bersih yang tersedia) agar gaji tidak minus.
     *
     * Bulan terakhir bekerja ($settleAll): seluruh sisa ditagih sekaligus (tetap dibatasi gaji bersih).
     *
     * @return array<int, array{loan: EmployeeLoan, amount: float, seq: int, remaining_after: float, reduced: bool, settle: bool}>
     */
    public function payrollDeductions(int $userId, string $period, float $maxTotal, bool $settleAll = false): array
    {
        $out = [];
        $budget = max(0, $maxTotal);
        $loans = EmployeeLoan::with('payments')->where('user_id', $userId)->where('status', 'active')
            ->when(! $settleAll, fn ($q) => $q->where('is_paused', false)->where('start_period', '<=', $period))
            ->orderBy('disbursed_at')->orderBy('id')->get();
        foreach ($loans as $loan) {
            if ($loan->payments->where('method', 'payroll')->where('period', $period)->isNotEmpty()) {
                continue;
            }
            $remaining = $loan->remaining();
            $due = $settleAll ? $remaining : min($loan->installment, $remaining);
            $amount = min($due, $budget);
            if ($amount <= 0) {
                continue;
            }
            $budget -= $amount;
            $out[] = ['loan' => $loan, 'amount' => $amount, 'seq' => $loan->payments->where('method', 'payroll')->count() + 1,
                'remaining_after' => $remaining - $amount, 'reduced' => $amount < $due, 'settle' => $settleAll];
        }

        return $out;
    }

    /**
     * Sebelum gaji disetujui: potongan pinjaman di slip tidak boleh melebihi sisa pinjaman saat ini — mis. draf bulan
     * lain disetujui lebih dulu atau ada pembayaran tunai setelah draf dihitung. Bila terjadi, draf harus dihitung ulang.
     */
    public function assertPayrollDeductionsValid(PayrollRun $run): void
    {
        $lines = \App\Models\Hr\PayslipItem::whereIn('payslip_id', $run->payslips()->pluck('id'))->where('type', 'deduction')
            ->where('code', 'like', 'loan_%')->get()->groupBy('code');
        foreach ($lines as $code => $items) {
            $loan = EmployeeLoan::find((int) substr($code, 5));
            $remaining = $loan && $loan->status === 'active' ? $loan->remaining() : 0;
            if ($items->sum('amount') > $remaining + 0.01) {
                throw new HrException('Potongan pinjaman ' . ($loan?->loan_number ?? $code) . ' di draf ini (Rp ' . number_format($items->sum('amount'), 0, ',', '.')
                    . ') melebihi sisanya sekarang (Rp ' . number_format($remaining, 0, ',', '.') . '). Klik Hitung ulang dulu.');
            }
        }
    }

    /** Saat gaji disetujui: potongan cicilan di slip dicatat sebagai pembayaran (jurnalnya = jurnal gaji). */
    public function postPayroll(PayrollRun $run, User $by): void
    {
        foreach ($run->payslips()->with('items')->get() as $slip) {
            foreach ($slip->items->where('type', 'deduction') as $item) {
                if (! preg_match('/^loan_(\d+)$/', $item->code, $m) || ! ($loan = EmployeeLoan::find($m[1]))) {
                    continue;
                }
                $loan->payments()->create(['date' => $run->month()->endOfMonth()->min(CarbonImmutable::today())->toDateString(), 'amount' => $item->amount,
                    'method' => 'payroll', 'period' => $run->period, 'payslip_id' => $slip->id, 'payroll_run_id' => $run->id,
                    'journal_id' => $run->accrual_journal_id, 'note' => 'Potong gaji ' . $run->label(), 'created_by' => $by->id]);
                $this->settle($loan->fresh());
            }
        }
    }

    /** Gaji dikembalikan ke draf: pembayaran dari gaji itu dibatalkan; pinjaman yang sempat lunas berjalan lagi. */
    public function unpostPayroll(PayrollRun $run): void
    {
        $loanIds = EmployeeLoanPayment::where('payroll_run_id', $run->id)->pluck('employee_loan_id')->unique();
        EmployeeLoanPayment::where('payroll_run_id', $run->id)->delete();
        EmployeeLoan::whereIn('id', $loanIds)->where('status', 'paid_off')->update(['status' => 'active', 'paid_off_at' => null]);
    }

    // ---------------------------------------------------------------- Rencana cicilan

    /**
     * Rencana cicilan berikutnya sampai lunas (perkiraan, mulai bulan potongan berikutnya).
     *
     * @return array<int, array{period: string, label: string, amount: float, remaining: float}>
     */
    public function schedule(EmployeeLoan $loan): array
    {
        $remaining = $loan->status === 'approved' ? $loan->amount : $loan->remaining();
        if ($remaining <= 0 || ! $loan->start_period || $loan->installment <= 0) {
            return [];
        }
        $lastPaid = $loan->payments()->where('method', 'payroll')->max('period');
        $next = max($loan->start_period, $lastPaid ? self::addMonths($lastPaid, 1) : $loan->start_period, now()->format('Y-m'));
        $rows = [];
        while ($remaining > 0 && count($rows) < 120) {
            $amount = min($loan->installment, $remaining);
            $remaining = round($remaining - $amount, 2);
            $rows[] = ['period' => $next, 'label' => self::periodLabel($next), 'amount' => $amount, 'remaining' => $remaining];
            $next = self::addMonths($next, 1);
        }

        return $rows;
    }

    public static function periodLabel(?string $period): string
    {
        return $period ? CarbonImmutable::createFromFormat('Y-m-d', $period . '-01')->locale('id')->translatedFormat('F Y') : '—';
    }

    public static function addMonths(string $period, int $n): string
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $period . '-01')->addMonthsNoOverflow($n)->format('Y-m');
    }

    // ------------------------------------------------------------------

    private function settle(EmployeeLoan $loan): void
    {
        if ($loan->status === 'active' && $loan->remaining() <= 0) {
            $loan->update(['status' => 'paid_off', 'paid_off_at' => now()->toDateString()]);
            $loan->user?->notify(new HrNotification('Pinjaman lunas', "{$loan->loan_number} Rp " . number_format($loan->amount, 0, ',', '.') . ' sudah lunas.', route('my-loans.index')));
        }
    }

    private function hasDraftDeduction(EmployeeLoan $loan): bool
    {
        return \App\Models\Hr\PayslipItem::where('code', 'loan_' . $loan->id)
            ->whereHas('payslip', fn ($q) => $q->whereHas('run', fn ($r) => $r->where('status', 'draft')))->exists();
    }

    private function guard(User $reviewer, EmployeeLoan $loan, array $statuses): void
    {
        if (! in_array($loan->status, $statuses, true)) {
            throw new HrException('Pinjaman ini sudah diputuskan.');
        }
        if ($reviewer->id === $loan->user_id && ! $reviewer->isAdministrator()) {
            throw new HrException('Pinjaman Anda sendiri harus diputuskan oleh HR lain atau administrator.');
        }
    }

    private function assertOpen(CarbonImmutable $date): void
    {
        if ($date->gt(CarbonImmutable::today())) {
            throw new HrException('Tanggal tidak boleh di masa depan.');
        }
        if (is_accounting_locked($date)) {
            throw new HrException('Periode akuntansi ' . $date->locale('id')->translatedFormat('F Y') . ' sudah ditutup.');
        }
    }

    private function receivable(): int
    {
        return HrSettings::account('hr_acc_employee_receivable') ?? throw new HrException('Akun Piutang Karyawan belum diatur di Pengaturan HR.');
    }

    private function bankCoa(BankAccount $bank): int
    {
        return $bank->chart_of_account_id ?: (ChartOfAccount::where('code', '1102')->value('id') ?? throw new HrException("Rekening {$bank->bank_name} belum terhubung ke akun COA."));
    }

    private function bankTransaction(BankAccount $bank, string $type, float $amount, int $coa, string $ref, string $desc, CarbonImmutable $date, User $by): BankTransaction
    {
        $trx = new BankTransaction(['bank_account_id' => $bank->id, 'chart_of_account_id' => $coa, 'type' => $type, 'amount' => $amount,
            'reference_number' => $ref, 'description' => $desc, 'transaction_date' => $date, 'status' => 'completed', 'created_by' => $by->id]);
        $trx->skipAutoJournal = true;
        $trx->save();

        return $trx;
    }

    private function nextNumber(): string
    {
        $prefix = 'PJ-' . now()->format('Ym') . '-';
        $last = EmployeeLoan::where('loan_number', 'like', $prefix . '%')->orderByDesc('loan_number')->value('loan_number');

        return $prefix . str_pad((string) ((int) substr((string) $last, -4) + 1), 4, '0', STR_PAD_LEFT);
    }
}
