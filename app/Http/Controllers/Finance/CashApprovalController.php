<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\BankTransactionChangeRequest as ChangeRequest;
use App\Models\ChartOfAccount;
use App\Services\Finance\CashChangeService;
use Illuminate\Http\Request;

/** Keuangan › Persetujuan Kas: pengajuan ubah/hapus transaksi Kas & Bank (fitur opsional Persetujuan kas). */
class CashApprovalController extends Controller
{
    public function index(Request $request)
    {
        $pending = ChangeRequest::pending()->with(['requester', 'transaction.bankAccount'])->oldest()->get();
        $history = ChangeRequest::where('status', '!=', ChangeRequest::PENDING)->with(['requester', 'reviewer'])
            ->latest('reviewed_at')->paginate(20)->withQueryString();
        $coaIds = $pending->pluck('payload.chart_of_account_id')->filter()->unique();
        $coa = ChartOfAccount::whereIn('id', $coaIds)->get()->mapWithKeys(fn ($c) => [$c->id => "{$c->code} - {$c->name}"]);

        return view('finance.cash-approvals.index', [
            'pending' => $pending, 'history' => $history, 'coa' => $coa,
            'enabled' => CashChangeService::approvalEnabled(),
        ]);
    }

    public function approve(Request $request, ChangeRequest $changeRequest, CashChangeService $changes)
    {
        $note = $request->validate(['note' => 'nullable|string|max:500'])['note'] ?? null;
        try {
            $changes->approve($changeRequest, $request->user(), $note);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan disetujui; saldo & jurnal sudah dikoreksi.');
    }

    public function reject(Request $request, ChangeRequest $changeRequest, CashChangeService $changes)
    {
        $note = $request->validate(['note' => 'nullable|string|max:500'])['note'] ?? null;
        try {
            $changes->reject($changeRequest, $request->user(), $note);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan ditolak; transaksi tidak berubah.');
    }

    public function cancel(Request $request, ChangeRequest $changeRequest, CashChangeService $changes)
    {
        try {
            $changes->cancel($changeRequest, $request->user());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan dibatalkan.');
    }
}
