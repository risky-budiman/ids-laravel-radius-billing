<?php

namespace App\Services\Hr;

use App\Models\ActivityLog;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\Hr\Attendance;
use App\Models\Hr\Employee;
use App\Models\Hr\OvertimeRequest;
use App\Models\Hr\PayrollRun;
use App\Models\Hr\Payslip;
use App\Models\Hr\PayslipItem;
use App\Models\Journal;
use App\Models\JournalItem;
use App\Models\SalesWithdrawal;
use App\Models\User;
use App\Notifications\HrNotification;
use App\Services\SalesCommissionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Penggajian bulanan: Draf (hitung & koreksi manual) → Disetujui (jurnal akrual) → Dibayar (jurnal kas/bank).
 *
 * Jurnal saat disetujui (tanggal = akhir bulan gaji, atau hari ini bila bulan belum berakhir):
 *   Dr Beban Gaji (pendapatan − potongan absensi, tanpa komisi) · Dr Utang Insentif Sales 2105 (komisi) · Dr Beban BPJS Perusahaan
 *   Cr Utang BPJS (pegawai + perusahaan) · Cr Utang PPh 21 · Cr Piutang Karyawan (kasbon/potongan lain) · Cr Utang Gaji (gaji bersih)
 * Jurnal saat dibayar: Dr Utang Gaji / Cr Kas-Bank; saldo rekening ikut berkurang (mutasi kas "Pembayaran gaji").
 */
class PayrollService
{
    use PostsJournals;

    /** Potongan yang mengurangi beban gaji (bukan piutang). */
    private const ATTENDANCE_DEDUCTIONS = ['late', 'absent'];

    public function __construct(private WorkCalendar $calendar, private SalesCommissionService $commissions, private LoanService $loans)
    {
    }

    public function createRun(string $period, User $by): PayrollRun
    {
        $month = CarbonImmutable::createFromFormat('Y-m-d', $period . '-01')->startOfDay();
        if ($month->gt(now()->startOfMonth())) {
            throw new HrException('Penggajian bulan yang belum berjalan belum bisa dibuat.');
        }
        if (PayrollRun::where('period', $period)->exists()) {
            throw new HrException('Penggajian ' . $month->locale('id')->translatedFormat('F Y') . ' sudah ada.');
        }
        $run = PayrollRun::create(['period' => $period, 'status' => 'draft', 'created_by' => $by->id]);
        $this->generate($run);

        return $run;
    }

    /** Hitung ulang semua slip draf. Baris manual yang ditambahkan HR dipertahankan. */
    public function generate(PayrollRun $run): PayrollRun
    {
        $this->assertDraft($run);

        return DB::transaction(function () use ($run) {
            $month = $run->month();
            $manual = $run->payslips()->with(['items' => fn ($q) => $q->where('is_manual', true)])->get()
                ->mapWithKeys(fn (Payslip $s) => [$s->user_id => $s->items]);
            PayslipItem::whereIn('payslip_id', $run->payslips()->pluck('id'))->delete();
            $run->payslips()->delete();

            $employees = Employee::with(['user', 'schedule', 'components' => fn ($q) => $q->where('is_active', true)])
                ->where('payroll_enabled', true)->get()
                ->filter(fn (Employee $e) => $e->user && (! $e->join_date || $e->join_date->lte($month->endOfMonth()))
                    && (! $e->end_date || $e->end_date->gte($month)));

            foreach ($employees as $e) {
                $calc = $this->calculate($e, $month, $run, ($manual[$e->user_id] ?? collect())->all());
                if (! $calc) {
                    continue;
                }
                $slip = $run->payslips()->create($calc['slip']);
                foreach ($calc['items'] as $i => $item) {
                    $slip->items()->create($item + ['sort' => $i]);
                }
            }
            $this->refreshTotals($run);

            return $run;
        });
    }

    /**
     * Hitung satu slip. Mengembalikan null bila karyawan tidak punya hari kerja di bulan itu.
     *
     * @param  array<int, PayslipItem>  $manualItems
     * @return array{slip: array, items: array<int, array>}|null
     */
    public function calculate(Employee $e, CarbonImmutable $month, PayrollRun $run, array $manualItems = []): ?array
    {
        $from = $month->startOfMonth();
        $to = $month->endOfMonth();
        $schedule = $e->schedule;
        $allDays = count($this->calendar->workDays($schedule, $from, $to));
        $empDays = count($this->calendar->workDays($schedule, $from, $to, $e));
        if ($empDays === 0) {
            return null;
        }
        $prorate = $allDays > 0 ? $empDays / $allDays : 1;

        $rows = Attendance::with('leaveRequest.type')->where('user_id', $e->user_id)
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())->get();
        $present = $rows->whereIn('status', ['present', 'duty'])->count();
        $absent = $rows->where('status', 'absent')->count();
        $unpaidLeave = $rows->filter(fn ($r) => in_array($r->status, ['leave', 'sick', 'permit'], true) && $r->leaveRequest?->type && ! $r->leaveRequest->type->is_paid)->count();
        $paidLeave = $rows->whereIn('status', ['leave', 'sick', 'permit'])->count() - $unpaidLeave;
        $lateRows = $rows->where('late_minutes', '>', 0);

        $items = [];
        $add = function (string $type, string $code, string $label, float $amount, bool $taxable = true, bool $manual = false) use (&$items) {
            $amount = round($amount);
            if ($amount != 0 || $code === 'base') {
                $items[] = ['type' => $type, 'code' => $code, 'label' => $label, 'amount' => $amount, 'is_taxable' => $taxable, 'is_manual' => $manual];
            }
        };

        // ---- Pendapatan
        $base = $e->base_salary * $prorate;
        $add('earning', 'base', 'Gaji pokok' . ($prorate < 1 ? " ({$empDays}/{$allDays} hari kerja)" : ''), $base);
        $fixedForBase = 0.0;   // tunjangan tetap yang ikut dasar lembur, potongan alpa & BPJS
        foreach ($e->components as $c) {
            $amt = (float) $c->pivot->amount;
            if ($c->type === 'earning') {
                if ($c->calculation === 'per_day') {
                    $add('earning', 'comp_' . $c->id, "{$c->name} ({$present} hari × " . number_format($amt, 0, ',', '.') . ')', $amt * $present, $c->is_taxable);
                } else {
                    $add('earning', 'comp_' . $c->id, $c->name, $amt * $prorate, $c->is_taxable);
                    if ($c->in_overtime_base) {
                        $fixedForBase += $amt;
                    }
                }
            }
        }
        $wage = $e->base_salary + $fixedForBase;   // upah sebulan penuh

        // Lembur (hanya yang disetujui di bulan ini)
        $overtime = OvertimeRequest::where('user_id', $e->user_id)->where('status', 'approved')
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())->get();
        $otMinutes = (int) $overtime->sum(fn ($o) => $o->paidMinutes());
        if ($otMinutes > 0) {
            $add('earning', 'overtime', 'Lembur (' . rtrim(rtrim(number_format($otMinutes / 60, 2, ',', '.'), '0'), ',') . ' jam)',
                $overtime->sum(fn ($o) => $this->overtimePay($e, $o, $wage)));
        }

        // Komisi sales yang belum dicairkan
        $commission = 0.0;
        if (HrSettings::bool('hr_include_sales_commission') && $e->user->isSales()) {
            $commission = max(0, round((float) $this->commissions->getSalesBalance($e->user_id)));
            $add('earning', 'commission', 'Komisi sales (saldo belum dicairkan)', $commission);
        }

        foreach ($manualItems as $m) {
            if ($m->type === 'earning') {
                $add('earning', $m->code, $m->label, $m->amount, $m->is_taxable, true);
            }
        }

        // ---- Potongan absensi
        $lateMode = HrSettings::get('hr_late_deduction_mode');
        $lateAmount = HrSettings::float('hr_late_deduction_amount');
        if ($lateMode === 'per_occurrence' && $lateRows->count()) {
            $add('deduction', 'late', "Potongan terlambat ({$lateRows->count()}× )", $lateRows->count() * $lateAmount, false);
        } elseif ($lateMode === 'per_minute' && $lateRows->sum('late_minutes')) {
            $add('deduction', 'late', 'Potongan terlambat (' . $lateRows->sum('late_minutes') . ' menit)', $lateRows->sum('late_minutes') * $lateAmount, false);
        }
        $unpaidDays = $absent + $unpaidLeave;
        if (HrSettings::bool('hr_absent_deduction') && $unpaidDays > 0 && $allDays > 0) {
            $label = 'Potongan ' . collect([$absent ? "alpa {$absent} hari" : null, $unpaidLeave ? "izin tidak dibayar {$unpaidLeave} hari" : null])->filter()->implode(', ');
            $add('deduction', 'absent', $label, min($wage * $prorate, $wage / $allDays * $unpaidDays), false);
        }

        // ---- BPJS
        $bpjsWage = $e->bpjs_wage ?: $wage;
        $co = [];
        if ($e->bpjs_kesehatan) {
            $w = min($bpjsWage, HrSettings::float('hr_bpjs_kes_cap'));
            $add('deduction', 'bpjs_kes', 'BPJS Kesehatan (' . $this->pct('hr_bpjs_kes_employee') . ')', $w * HrSettings::float('hr_bpjs_kes_employee') / 100, false);
            $co['co_bpjs_kes'] = ['BPJS Kesehatan (' . $this->pct('hr_bpjs_kes_company') . ')', $w * HrSettings::float('hr_bpjs_kes_company') / 100];
        }
        if ($e->bpjs_ketenagakerjaan) {
            $jpWage = min($bpjsWage, HrSettings::float('hr_bpjs_jp_cap'));
            $add('deduction', 'bpjs_jht', 'BPJS JHT (' . $this->pct('hr_bpjs_jht_employee') . ')', $bpjsWage * HrSettings::float('hr_bpjs_jht_employee') / 100, false);
            $add('deduction', 'bpjs_jp', 'BPJS JP (' . $this->pct('hr_bpjs_jp_employee') . ')', $jpWage * HrSettings::float('hr_bpjs_jp_employee') / 100, false);
            $co['co_jht'] = ['BPJS JHT (' . $this->pct('hr_bpjs_jht_company') . ')', $bpjsWage * HrSettings::float('hr_bpjs_jht_company') / 100];
            $co['co_jp'] = ['BPJS JP (' . $this->pct('hr_bpjs_jp_company') . ')', $jpWage * HrSettings::float('hr_bpjs_jp_company') / 100];
            $co['co_jkk'] = ['BPJS JKK (' . $this->pct('hr_bpjs_jkk') . ')', $bpjsWage * HrSettings::float('hr_bpjs_jkk') / 100];
            $co['co_jkm'] = ['BPJS JKM (' . $this->pct('hr_bpjs_jkm') . ')', $bpjsWage * HrSettings::float('hr_bpjs_jkm') / 100];
        }

        // ---- Potongan lain (komponen & manual)
        foreach ($e->components as $c) {
            if ($c->type === 'deduction') {
                $add('deduction', 'comp_' . $c->id, $c->name, (float) $c->pivot->amount, false);
            }
        }
        foreach ($manualItems as $m) {
            if ($m->type === 'deduction') {
                $add('deduction', $m->code, $m->label, $m->amount, false, true);
            }
        }

        // ---- PPh 21
        $col = collect($items);
        $taxableEarnings = $col->where('type', 'earning')->where('is_taxable', true)->sum('amount');
        $attendanceDed = $col->where('type', 'deduction')->whereIn('code', self::ATTENDANCE_DEDUCTIONS)->sum('amount');
        $taxablePremiums = round(($co['co_bpjs_kes'][1] ?? 0) + ($co['co_jkk'][1] ?? 0) + ($co['co_jkm'][1] ?? 0));
        $taxGross = max(0, $taxableEarnings - $attendanceDed + $taxablePremiums);
        $pph = 0.0;
        $ptkp = in_array($e->ptkp_status, Employee::PTKP, true) ? $e->ptkp_status : 'TK/0';
        $pphNote = null;
        if (HrSettings::bool('hr_pph21_enabled')) {
            $lastMonth = $month->month === 12 || ($e->end_date && $e->end_date->between($from, $to));
            if ($lastMonth) {
                $prev = Payslip::where('user_id', $e->user_id)->whereHas('run', fn ($q) => $q->whereIn('status', ['approved', 'paid'])
                    ->where('period', 'like', $month->year . '-%')->whereKeyNot($run->id))->get();
                $pensionNow = $col->whereIn('code', ['bpjs_jht', 'bpjs_jp'])->sum('amount');
                $pensionPrev = PayslipItem::whereIn('payslip_id', $prev->pluck('id'))->whereIn('code', ['bpjs_jht', 'bpjs_jp'])->sum('amount');
                $annual = Pph21Calculator::annual($ptkp, $prev->sum('tax_gross') + $taxGross, $pensionPrev + $pensionNow, $prev->count() + 1);
                $pph = $annual['tax'] - $prev->sum('pph21');
                $pphNote = 'PPh 21 ' . ($month->month === 12 ? 'Desember' : 'bulan terakhir') . ' (setahun Rp ' . number_format($annual['tax'], 0, ',', '.') . ' − dipotong Rp ' . number_format($prev->sum('pph21'), 0, ',', '.') . ')';
            } else {
                $pph = Pph21Calculator::monthly($ptkp, $taxGross);
                $pphNote = 'PPh 21 (TER ' . (Pph21Calculator::CATEGORY[$ptkp] ?? 'A') . ' ' . str_replace('.', ',', (string) Pph21Calculator::terRate($ptkp, $taxGross)) . '%)';
            }
            if ($pph != 0) {
                $add('deduction', 'pph21', $pphNote, $pph, false);
            }
        }

        // ---- Cicilan pinjaman karyawan (setelah PPh; dibatasi gaji bersih yang tersisa agar tidak minus)
        $col = collect($items);
        $netSoFar = $col->where('type', 'earning')->sum('amount') - $col->where('type', 'deduction')->sum('amount');
        // Bulan terakhir bekerja: seluruh sisa pinjaman ditagih (pelunasan saat berhenti)
        $leaving = $e->end_date && $e->end_date->between($from, $to);
        foreach ($this->loans->payrollDeductions($e->user_id, $month->format('Y-m'), $netSoFar, $leaving) as $d) {
            $add('deduction', 'loan_' . $d['loan']->id, ($d['settle'] ? "Pelunasan pinjaman {$d['loan']->loan_number} (berhenti kerja)" : "Cicilan pinjaman {$d['loan']->loan_number} ke-{$d['seq']}")
                . ' (sisa setelah ini Rp ' . number_format($d['remaining_after'], 0, ',', '.') . ')' . ($d['reduced'] ? ' — dikurangi, gaji tidak cukup' : ''), $d['amount'], false);
        }

        foreach ($co as $code => [$label, $amt]) {
            $add('company', $code, $label, $amt, false);
        }

        $col = collect($items);
        $earnings = $col->where('type', 'earning')->sum('amount');
        $deductions = $col->where('type', 'deduction')->sum('amount');

        return [
            'slip' => [
                'user_id' => $e->user_id, 'employee_id' => $e->id, 'employee_name' => $e->user->name, 'position' => $e->position,
                'ptkp_status' => $ptkp, 'base_salary' => $e->base_salary, 'total_earnings' => $earnings, 'total_deductions' => $deductions,
                'tax_gross' => $taxGross, 'pph21' => round($pph), 'company_contributions' => $col->where('type', 'company')->sum('amount'),
                'commission' => $commission, 'net_pay' => $earnings - $deductions,
                'summary' => [
                    'work_days' => $allDays, 'employed_days' => $empDays, 'present' => $present, 'paid_leave' => $paidLeave,
                    'unpaid_leave' => $unpaidLeave, 'absent' => $absent, 'late_count' => $lateRows->count(),
                    'late_minutes' => (int) $lateRows->sum('late_minutes'), 'overtime_minutes' => $otMinutes,
                ],
            ],
            'items' => $items,
        ];
    }

    /** Upah lembur satu pengajuan: Kepmenakertrans 102/2004 (1/173 upah sebulan) atau tarif flat per jam. */
    public function overtimePay(Employee $e, OvertimeRequest $o, float $wage): float
    {
        $hours = $o->paidMinutes() / 60;
        if (HrSettings::get('hr_overtime_mode') === 'flat') {
            return $hours * ($e->overtime_rate ?: HrSettings::float('hr_overtime_flat_rate'));
        }
        $hourly = $wage / 173;
        if ($this->calendar->isWorkDay($e->schedule, $o->date)) {
            // Hari kerja: jam pertama 1,5×, jam berikutnya 2×
            return $hourly * (min($hours, 1) * 1.5 + max(0, $hours - 1) * 2);
        }
        // Hari istirahat/libur: 7 jam pertama (6 hari kerja) atau 8 jam (5 hari kerja) 2×, jam berikutnya 3×, selanjutnya 4×
        $first = count($e->schedule?->work_days ?? [1, 2, 3, 4, 5]) >= 6 ? 7 : 8;

        return $hourly * (min($hours, $first) * 2 + min(max(0, $hours - $first), 1) * 3 + max(0, $hours - $first - 1) * 4);
    }

    // ---------------------------------------------------------------- Koreksi manual

    public function addManualItem(Payslip $slip, string $type, string $label, float $amount, bool $taxable): void
    {
        $this->assertDraft($slip->run);
        if (! in_array($type, ['earning', 'deduction'], true) || $amount <= 0) {
            throw new HrException('Jenis atau nominal tidak valid.');
        }
        $slip->items()->create(['type' => $type, 'code' => 'manual_' . substr(md5(uniqid('', true)), 0, 8), 'label' => $label, 'amount' => round($amount),
            'is_taxable' => $type === 'earning' && $taxable, 'is_manual' => true, 'sort' => 900]);
        $this->recalculateSlip($slip);
    }

    public function removeManualItem(Payslip $slip, PayslipItem $item): void
    {
        $this->assertDraft($slip->run);
        if ($item->payslip_id !== $slip->id || ! $item->is_manual) {
            throw new HrException('Hanya baris manual yang bisa dihapus.');
        }
        $item->delete();
        $this->recalculateSlip($slip);
    }

    /** Hitung ulang satu slip (mis. setelah baris manual berubah) dengan data karyawan terbaru. */
    public function recalculateSlip(Payslip $slip): void
    {
        $run = $slip->run;
        $e = Employee::with(['user', 'schedule', 'components' => fn ($q) => $q->where('is_active', true)])->find($slip->employee_id);
        if (! $e) {
            return;
        }
        DB::transaction(function () use ($slip, $run, $e) {
            $manual = $slip->items()->where('is_manual', true)->get()->all();
            $calc = $this->calculate($e, $run->month(), $run, $manual);
            $slip->items()->delete();
            if (! $calc) {
                $slip->delete();
            } else {
                $slip->update($calc['slip']);
                foreach ($calc['items'] as $i => $item) {
                    $slip->items()->create($item + ['sort' => $i]);
                }
            }
            $this->refreshTotals($run);
        });
    }

    // ---------------------------------------------------------------- Persetujuan & pembayaran

    public function approve(PayrollRun $run, User $by): PayrollRun
    {
        $this->assertDraft($run);
        $run->load('payslips.items', 'payslips.user');
        if ($run->payslips->isEmpty()) {
            throw new HrException('Belum ada slip gaji di penggajian ini.');
        }
        $date = $run->month()->endOfMonth()->min(CarbonImmutable::today());
        if (is_accounting_locked($date)) {
            throw new HrException('Periode akuntansi ' . $date->locale('id')->translatedFormat('F Y') . ' sudah ditutup. Buka tutup buku dulu.');
        }
        $acc = $this->accounts();
        $this->loans->assertPayrollDeductionsValid($run);

        return DB::transaction(function () use ($run, $by, $date, $acc) {
            $items = $run->payslips->flatMap->items;
            $earnings = $items->where('type', 'earning')->sum('amount');
            $commission = $items->where('type', 'earning')->where('code', 'commission')->sum('amount');
            $attendance = $items->where('type', 'deduction')->whereIn('code', self::ATTENDANCE_DEDUCTIONS)->sum('amount');
            $bpjsEmployee = $items->where('type', 'deduction')->whereIn('code', ['bpjs_kes', 'bpjs_jht', 'bpjs_jp'])->sum('amount');
            $pph = $items->where('type', 'deduction')->where('code', 'pph21')->sum('amount');
            $other = $items->where('type', 'deduction')->sum('amount') - $attendance - $bpjsEmployee - $pph;
            $company = $items->where('type', 'company')->sum('amount');
            $net = $run->payslips->sum('net_pay');

            $lines = [
                [$acc['hr_acc_salary_expense'], $earnings - $commission - $attendance],
                [$acc['commission_payable'], $commission],
                [$acc['hr_acc_bpjs_expense'], $company],
                [$acc['hr_acc_bpjs_payable'], -($bpjsEmployee + $company)],
                [$acc['hr_acc_pph21_payable'], -$pph],
                [$acc['hr_acc_employee_receivable'], -$other],
                [$acc['hr_acc_salary_payable'], -$net],
            ];
            $journal = $this->journal($date, 'PAYROLL-' . $run->period, 'Gaji karyawan ' . $run->label() . ' (' . $run->payslips->count() . ' orang)', $lines, $by);

            // Komisi yang ikut dibayar: catat sebagai pencairan agar saldo komisi berkurang (jurnalnya sudah di atas)
            foreach ($run->payslips->where('commission', '>', 0) as $slip) {
                SalesWithdrawal::create([
                    'sales_id' => $slip->user_id, 'amount' => $slip->commission, 'status' => 'paid', 'payment_method' => 'payroll',
                    'reference_number' => 'PAYROLL-' . $run->period, 'admin_notes' => 'Dibayar bersama gaji ' . $run->label(),
                    'processed_at' => now(), 'processed_by' => $by->id,
                ]);
            }
            OvertimeRequest::whereIn('user_id', $run->payslips->pluck('user_id'))->where('status', 'approved')
                ->whereDate('date', '>=', $run->month()->toDateString())->whereDate('date', '<=', $run->month()->endOfMonth()->toDateString())
                ->get()->each(fn ($o) => $o->update(['payslip_id' => $run->payslips->firstWhere('user_id', $o->user_id)?->id]));

            $run->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), 'accrual_journal_id' => $journal->id]);
            $this->loans->postPayroll($run, $by);   // cicilan pinjaman di slip → pembayaran pinjaman
            $run->payslips->each(fn (Payslip $s) => $s->user?->notify(new HrNotification('Slip gaji ' . $run->label(),
                'Gaji bersih Rp ' . number_format($s->net_pay, 0, ',', '.'), route('my-payslips.show', $s))));
            ActivityLog::log('payroll_approved', 'Menyetujui gaji ' . $run->label() . ': ' . $run->payslips->count() . ' karyawan, bersih Rp ' . number_format($net, 0, ',', '.'), $run);

            return $run;
        });
    }

    /** Kembalikan ke draf (hanya sebelum dibayar): jurnal akrual & pencairan komisinya dihapus. */
    public function reopen(PayrollRun $run, User $by): PayrollRun
    {
        if ($run->status !== 'approved') {
            throw new HrException('Hanya penggajian berstatus Disetujui yang bisa dikembalikan ke draf.');
        }
        $journal = Journal::find($run->accrual_journal_id);
        if ($journal && is_accounting_locked($journal->date)) {
            throw new HrException('Jurnal gaji ada di periode yang sudah ditutup.');
        }

        return DB::transaction(function () use ($run, $by, $journal) {
            if ($journal) {
                JournalItem::where('journal_id', $journal->id)->delete();
                $journal->delete();
            }
            SalesWithdrawal::where('payment_method', 'payroll')->where('reference_number', 'PAYROLL-' . $run->period)->delete();
            $this->loans->unpostPayroll($run);
            OvertimeRequest::whereIn('payslip_id', $run->payslips()->pluck('id'))->update(['payslip_id' => null]);
            $run->update(['status' => 'draft', 'approved_by' => null, 'approved_at' => null, 'accrual_journal_id' => null]);
            ActivityLog::log('payroll_reopened', 'Mengembalikan gaji ' . $run->label() . ' ke draf.', $run);

            return $run;
        });
    }

    public function pay(PayrollRun $run, BankAccount $bank, string $date, User $by): PayrollRun
    {
        if ($run->status !== 'approved') {
            throw new HrException('Penggajian harus disetujui sebelum dibayar.');
        }
        $date = CarbonImmutable::parse($date);
        if (is_accounting_locked($date)) {
            throw new HrException('Periode akuntansi tanggal bayar sudah ditutup.');
        }
        $acc = $this->accounts();
        $bankCoa = $bank->chart_of_account_id ?: ChartOfAccount::where('code', '1102')->value('id');
        if (! $bankCoa) {
            throw new HrException('Rekening ' . $bank->bank_name . ' belum terhubung ke akun COA.');
        }

        $net = (float) $run->payslips()->sum('net_pay');
        if ((float) $bank->balance < $net) {
            throw new HrException('Saldo ' . $bank->bank_name . ' (Rp ' . number_format((float) $bank->balance, 0, ',', '.') . ') tidak cukup untuk gaji bersih Rp '
                . number_format($net, 0, ',', '.') . '. Pilih rekening lain atau catat dana masuk dulu.');
        }

        return DB::transaction(function () use ($run, $bank, $date, $by, $acc, $bankCoa, $net) {
            $trx = new BankTransaction([
                'bank_account_id' => $bank->id, 'chart_of_account_id' => $acc['hr_acc_salary_payable'], 'type' => 'withdrawal', 'amount' => $net,
                'reference_number' => 'PAYROLL-' . $run->period, 'description' => 'Pembayaran gaji ' . $run->label(),
                'transaction_date' => $date, 'status' => 'completed', 'created_by' => $by->id,
            ]);
            $trx->skipAutoJournal = true;
            $trx->save();
            $journal = $this->journal($date, 'PAYROLL-PAY-' . $run->period, 'Pembayaran gaji ' . $run->label() . ' via ' . $bank->bank_name,
                [[$acc['hr_acc_salary_payable'], $net], [$bankCoa, -$net]], $by);

            $run->update(['status' => 'paid', 'paid_by' => $by->id, 'paid_at' => $date->toDateString(), 'bank_account_id' => $bank->id,
                'payment_journal_id' => $journal->id, 'bank_transaction_id' => $trx->id]);
            ActivityLog::log('payroll_paid', 'Membayar gaji ' . $run->label() . ' Rp ' . number_format($net, 0, ',', '.') . ' dari ' . $bank->bank_name, $run);

            return $run;
        });
    }

    public function deleteDraft(PayrollRun $run): void
    {
        $this->assertDraft($run);
        $run->delete();
    }

    // ------------------------------------------------------------------

    private function refreshTotals(PayrollRun $run): void
    {
        $slips = $run->payslips()->get();
        $run->update([
            'total_gross' => $slips->sum('total_earnings'), 'total_net' => $slips->sum('net_pay'),
            'total_company_cost' => $slips->sum('total_earnings') + $slips->sum('company_contributions')
                - PayslipItem::whereIn('payslip_id', $slips->pluck('id'))->whereIn('code', self::ATTENDANCE_DEDUCTIONS)->sum('amount'),
        ]);
    }

    private function assertDraft(PayrollRun $run): void
    {
        if ($run->status !== 'draft') {
            throw new HrException('Penggajian ' . $run->label() . ' sudah ' . strtolower(PayrollRun::STATUS_LABELS[$run->status] ?? $run->status) . ' dan tidak bisa diubah.');
        }
    }

    /** @return array<string, int> */
    private function accounts(): array
    {
        $acc = [];
        foreach (array_keys(HrSettings::ACCOUNT_KEYS) as $key) {
            $acc[$key] = HrSettings::account($key) ?? throw new HrException('Akun "' . HrSettings::ACCOUNT_KEYS[$key] . '" belum diatur di Kepegawaian › Pengaturan.');
        }
        $acc['commission_payable'] = ChartOfAccount::where('code', '2105')->value('id') ?? $acc['hr_acc_salary_payable'];

        return $acc;
    }

    private function pct(string $key): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format(HrSettings::float($key), 2, '.', ''), '0'), '.')) . '%';
    }
}
