<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Hr\Employee;
use App\Models\Hr\EmployeeLoan;
use App\Models\User;
use App\Services\Hr\HrException;
use App\Services\Hr\LoanService;
use Illuminate\Http\Request;

/** Pinjaman karyawan untuk HR: daftar, catat atas nama karyawan, setujui/tolak, cairkan, pembayaran, ubah cicilan. */
class LoanController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->get('status', 'open');
        $loans = EmployeeLoan::with('user', 'payments')
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['pending', 'approved', 'active']))
            ->when(! in_array($status, ['open', 'all'], true), fn ($q) => $q->where('status', $status))
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 WHEN 'active' THEN 2 ELSE 3 END")->latest()
            ->paginate(25)->withQueryString();
        $active = EmployeeLoan::with('payments')->where('status', 'active')->get();

        return view('hr.loans.index', [
            'loans' => $loans, 'status' => $status,
            'outstanding' => $active->sum(fn ($l) => $l->remaining()),
            'activeCount' => $active->count(),
            'pendingCount' => EmployeeLoan::whereIn('status', ['pending', 'approved'])->count(),
            'employees' => Employee::with('user')->where('is_active', true)->get()->filter(fn ($e) => $e->user)->sortBy(fn ($e) => $e->user->name),
        ]);
    }

    /** HR mencatat pinjaman atas nama karyawan (langsung masuk antrean persetujuan). */
    public function store(Request $request, LoanService $service)
    {
        $data = $request->validate(['user_id' => 'required|exists:users,id', 'amount' => 'required|numeric|min:10000',
            'tenor' => 'required|integer|min:1|max:' . LoanService::MAX_TENOR, 'reason' => 'required|string|max:1000']);

        return $this->run(function () use ($service, $data, $request) {
            $loan = $service->request(User::findOrFail($data['user_id']), (float) $data['amount'], (int) $data['tenor'], $data['reason'], $request->user());

            return redirect()->route('hr.loans.show', $loan)->with('success', "Pinjaman {$loan->loan_number} dicatat. Periksa & setujui di bawah.");
        });
    }

    public function show(EmployeeLoan $loan, LoanService $service)
    {
        $loan->load('user.employee', 'payments.bankAccount', 'payments.creator', 'reviewer', 'bankAccount');

        return view('hr.loans.show', [
            'loan' => $loan,
            'schedule' => $service->schedule($loan),
            'banks' => BankAccount::where('is_active', true)->orderBy('bank_name')->get(),
            'canFinance' => \App\Support\RouteAccess::allows(request()->user(), 'hr.loans.disburse'),
            'otherOpen' => EmployeeLoan::with('payments')->where('user_id', $loan->user_id)->whereKeyNot($loan->id)->where('status', 'active')->get(),
        ]);
    }

    public function approve(Request $request, EmployeeLoan $loan, LoanService $service)
    {
        $data = $request->validate(['amount' => 'required|numeric|min:10000', 'installment' => 'required|numeric|min:1000',
            'start_period' => 'required|date_format:Y-m', 'note' => 'nullable|string|max:500']);

        return $this->run(fn () => $service->approve($request->user(), $loan, (float) $data['amount'], (float) $data['installment'], $data['start_period'], $data['note'] ?? null)
            ? back()->with('success', 'Pinjaman disetujui. Langkah berikutnya: pencairan dana.') : null);
    }

    public function reject(Request $request, EmployeeLoan $loan, LoanService $service)
    {
        $note = $request->validate(['note' => 'required|string|max:500'])['note'];

        return $this->run(fn () => $service->reject($request->user(), $loan, $note) ? back()->with('success', 'Pinjaman ditolak.') : null);
    }

    public function cancel(Request $request, EmployeeLoan $loan, LoanService $service)
    {
        return $this->run(fn () => $service->cancel($request->user(), $loan) ? back()->with('success', 'Pinjaman dibatalkan.') : null);
    }

    public function terms(Request $request, EmployeeLoan $loan, LoanService $service)
    {
        $data = $request->validate(['installment' => 'required|numeric|min:1000']);

        return $this->run(fn () => $service->updateTerms($loan, (float) $data['installment'], $request->boolean('is_paused'))
            ? back()->with('success', 'Cicilan diperbarui; rencana cicilan dihitung ulang.') : null);
    }

    public function disburse(Request $request, EmployeeLoan $loan, LoanService $service)
    {
        $data = $request->validate(['bank_account_id' => 'required|exists:bank_accounts,id', 'date' => 'required|date|before_or_equal:today']);

        return $this->run(fn () => $service->disburse($loan, BankAccount::findOrFail($data['bank_account_id']), $data['date'], $request->user())
            ? back()->with('success', 'Pinjaman dicairkan dan dijurnal (Piutang Karyawan / Kas-Bank).') : null);
    }

    public function payment(Request $request, EmployeeLoan $loan, LoanService $service)
    {
        $data = $request->validate(['amount' => 'required|numeric|min:1', 'bank_account_id' => 'required|exists:bank_accounts,id',
            'date' => 'required|date|before_or_equal:today', 'note' => 'nullable|string|max:255']);

        return $this->run(fn () => $service->recordPayment($loan, (float) $data['amount'], BankAccount::findOrFail($data['bank_account_id']), $data['date'], $data['note'] ?? null, $request->user())
            ? back()->with('success', 'Pembayaran dicatat.' . ($loan->fresh()->status === 'paid_off' ? ' Pinjaman LUNAS.' : '')) : null);
    }

    private function run(callable $action)
    {
        try {
            return $action();
        } catch (HrException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
    }
}
