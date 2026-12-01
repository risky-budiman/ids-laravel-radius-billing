<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Hr\PayrollRun;
use App\Models\Hr\Payslip;
use App\Models\Hr\PayslipItem;
use App\Services\Hr\HrException;
use App\Services\Hr\PayrollService;
use Illuminate\Http\Request;

/** Penggajian bulanan: buat & hitung (HR), koreksi manual, setujui + jurnal, bayar dari kas/bank. */
class PayrollController extends Controller
{
    public function index()
    {
        return view('hr.payroll.index', [
            'runs' => PayrollRun::withCount('payslips')->orderByDesc('period')->paginate(24),
            'nextPeriod' => now()->format('Y-m'),
        ]);
    }

    public function store(Request $request, PayrollService $service)
    {
        $period = $request->validate(['period' => 'required|date_format:Y-m'])['period'];

        return $this->run(function () use ($service, $period, $request) {
            $run = $service->createRun($period, $request->user());

            return redirect()->route('hr.payroll.show', $run)->with('success', "Penggajian {$run->label()} dibuat: {$run->payslips()->count()} slip.");
        });
    }

    public function show(PayrollRun $run)
    {
        $run->load(['payslips' => fn ($q) => $q->orderBy('employee_name'), 'approver', 'payer', 'bankAccount']);

        return view('hr.payroll.show', [
            'run' => $run,
            'banks' => BankAccount::where('is_active', true)->orderBy('bank_name')->get(),
            'canFinalize' => \App\Support\RouteAccess::allows(request()->user(), 'hr.payroll.approve'),
        ]);
    }

    public function regenerate(PayrollRun $run, PayrollService $service)
    {
        return $this->run(fn () => $service->generate($run) ? back()->with('success', 'Semua slip dihitung ulang dari data absensi, lembur & karyawan terbaru.') : null);
    }

    public function slip(Payslip $payslip)
    {
        $payslip->load('run', 'items', 'employee');

        return view('hr.payroll.slip', ['slip' => $payslip]);
    }

    public function addItem(Request $request, Payslip $payslip, PayrollService $service)
    {
        $data = $request->validate(['type' => 'required|in:earning,deduction', 'label' => 'required|string|max:100', 'amount' => 'required|numeric|min:1', 'is_taxable' => 'boolean']);

        return $this->run(function () use ($service, $payslip, $data, $request) {
            $service->addManualItem($payslip, $data['type'], $data['label'], (float) $data['amount'], $request->boolean('is_taxable'));

            return back()->with('success', 'Baris ditambahkan dan slip dihitung ulang.');
        });
    }

    public function removeItem(Payslip $payslip, PayslipItem $item, PayrollService $service)
    {
        return $this->run(function () use ($service, $payslip, $item) {
            $service->removeManualItem($payslip, $item);

            return back()->with('success', 'Baris dihapus dan slip dihitung ulang.');
        });
    }

    public function approve(Request $request, PayrollRun $run, PayrollService $service)
    {
        return $this->run(function () use ($service, $run, $request) {
            $service->approve($run, $request->user());

            return back()->with('success', "Gaji {$run->label()} disetujui dan dijurnal. Karyawan sudah bisa melihat slipnya.");
        });
    }

    public function reopen(Request $request, PayrollRun $run, PayrollService $service)
    {
        return $this->run(function () use ($service, $run, $request) {
            $service->reopen($run, $request->user());

            return back()->with('success', "Gaji {$run->label()} dikembalikan ke draf; jurnalnya dihapus.");
        });
    }

    public function pay(Request $request, PayrollRun $run, PayrollService $service)
    {
        $data = $request->validate(['bank_account_id' => 'required|exists:bank_accounts,id', 'paid_at' => 'required|date|before_or_equal:today']);

        return $this->run(function () use ($service, $run, $data, $request) {
            $service->pay($run, BankAccount::findOrFail($data['bank_account_id']), $data['paid_at'], $request->user());

            return back()->with('success', "Gaji {$run->label()} ditandai dibayar dan dijurnal.");
        });
    }

    public function destroy(PayrollRun $run, PayrollService $service)
    {
        return $this->run(function () use ($service, $run) {
            $label = $run->label();
            $service->deleteDraft($run);

            return redirect()->route('hr.payroll.index')->with('success', "Draf gaji {$label} dihapus.");
        });
    }

    /** Rekap bank: daftar transfer gaji (nama, rekening, nominal) dalam CSV. */
    public function export(PayrollRun $run)
    {
        $run->load('payslips.user');

        return response()->streamDownload(function () use ($run) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Nama', 'Jabatan', 'Bank', 'No. Rekening', 'Atas Nama', 'Pendapatan', 'Potongan', 'PPh 21', 'Gaji Bersih']);
            foreach ($run->payslips->sortBy('employee_name') as $s) {
                fputcsv($out, [$s->employee_name, $s->position, $s->user?->bank_name, $s->user?->bank_account_number, $s->user?->bank_account_name,
                    $s->total_earnings, $s->total_deductions, $s->pph21, $s->net_pay]);
            }
            fclose($out);
        }, 'gaji-' . $run->period . '.csv', ['Content-Type' => 'text/csv']);
    }

    private function run(callable $action)
    {
        try {
            return $action();
        } catch (HrException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
