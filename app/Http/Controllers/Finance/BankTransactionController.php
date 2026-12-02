<?php

namespace App\Http\Controllers\Finance;

use App\Services\Finance\CashChangeService;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BankTransactionController extends Controller
{
    public function transfer()
    {
        $accounts = BankAccount::where('is_active', true)->orderBy('bank_name')->get();
        return view('finance.bank-transactions.transfer', compact('accounts'));
    }

    public function processTransfer(Request $request)
    {
        $request->validate([
            'from_account_id' => 'required|exists:bank_accounts,id',
            'to_account_id' => 'required|exists:bank_accounts,id|different:from_account_id',
            'amount' => 'required|numeric|min:1',
            'transaction_date' => 'required|date',
            'description' => 'nullable|string',
        ]);

        $fromAccount = BankAccount::find($request->from_account_id);
        
        if ($fromAccount->balance < $request->amount) {
            return back()->with('error', 'Saldo tidak mencukupi untuk melakukan transfer ini.')->withInput();
        }

        BankTransaction::transfer($fromAccount, BankAccount::findOrFail($request->to_account_id), (float) $request->amount, $request->transaction_date,
            'Transfer Keluar: ' . ($request->description ?: 'Tanpa keterangan'), 'Transfer Masuk: ' . ($request->description ?: 'Tanpa keterangan'), auth()->id());

        return redirect()->route('bank-accounts.index')->with('success', 'Transfer saldo berhasil diproses.');
    }

    public function expense()
    {
        $accounts = BankAccount::where('is_active', true)->orderBy('bank_name')->get();
        $categories = ChartOfAccount::where('type', 'expense')
            ->postable()
            ->where('is_active', true)
            ->orderBy('code')
            ->get();
        return view('finance.bank-transactions.expense', compact('accounts', 'categories'));
    }

    public function processExpense(Request $request)
    {
        $request->validate([
            'bank_account_id' => 'required|exists:bank_accounts,id',
            'chart_of_account_id' => ['required', 'exists:chart_of_accounts,id', new \App\Rules\PostableAccount],
            'amount' => 'required|numeric|min:1',
            'transaction_date' => 'required|date',
            'description' => 'required|string|max:255',
            'reference_number' => 'nullable|string|max:255',
        ]);

        $account = BankAccount::find($request->bank_account_id);
        
        if ($account->balance < $request->amount) {
            return back()->with('error', 'Saldo tidak mencukupi untuk pengeluaran ini.')->withInput();
        }

        BankTransaction::create([
            'bank_account_id' => $request->bank_account_id,
            'chart_of_account_id' => $request->chart_of_account_id,
            'type' => 'withdrawal',
            'amount' => $request->amount,
            'description' => 'Pengeluaran: ' . $request->description,
            'reference_number' => $request->reference_number,
            'transaction_date' => $request->transaction_date,
            'created_by' => auth()->id(),
        ]);

        return redirect()->route('bank-accounts.index')->with('success', 'Pengeluaran berhasil dicatat.');
    }

    public function depositToCompany()
    {
        $user = auth()->user();
        // Kasir only sees their own accounts
        $myAccounts = BankAccount::where('user_id', $user->id)->where('is_active', true)->get();
        // Company accounts (where user_id is null)
        $companyAccounts = BankAccount::whereNull('user_id')->where('is_active', true)->get();
        
        return view('finance.bank-transactions.cashier-deposit', compact('myAccounts', 'companyAccounts'));
    }

    public function processDepositToCompany(Request $request)
    {
        $request->validate([
            'from_account_id' => 'required|exists:bank_accounts,id',
            'to_account_id' => 'required|exists:bank_accounts,id',
            'amount' => 'required|numeric|min:1',
            'transaction_date' => 'required|date',
            'description' => 'nullable|string',
        ]);

        $fromAccount = BankAccount::find($request->from_account_id);
        
        // Ensure the account belongs to the user
        if ($fromAccount->user_id !== auth()->id()) {
            abort(403);
        }

        if ($fromAccount->balance < $request->amount) {
            return back()->with('error', 'Saldo kasir tidak mencukupi untuk setoran ini.')->withInput();
        }

        BankTransaction::transfer($fromAccount, BankAccount::findOrFail($request->to_account_id), (float) $request->amount, $request->transaction_date,
            'Setoran Kasir ke Perusahaan: ' . ($request->description ?: 'Setoran rutin'), 'Terima Setoran dari Kasir: ' . auth()->user()->name, auth()->id());

        return redirect()->route('bank-accounts.index')->with('success', 'Setoran dana ke perusahaan berhasil diproses.');
    }

    public function income()
    {
        $user = auth()->user();
        $query = BankAccount::where('is_active', true);
        
        if (!$user->isAdministrator()) {
            $query->where('user_id', $user->id);
        }

        $accounts = $query->orderBy('bank_name')->get();
        $categories = ChartOfAccount::whereIn('type', ['income', 'equity'])
            ->postable()
            ->where('is_active', true)
            ->orderBy('code')
            ->get();
        
        return view('finance.bank-transactions.income', compact('accounts', 'categories'));
    }

    public function processIncome(Request $request)
    {
        $request->validate([
            'bank_account_id' => 'required|exists:bank_accounts,id',
            'chart_of_account_id' => ['required', 'exists:chart_of_accounts,id', new \App\Rules\PostableAccount],
            'amount' => 'required|numeric|min:0.01',
            'transaction_date' => 'required|date',
            'description' => 'required|string',
            'reference_number' => 'nullable|string',
        ]);

        $account = BankAccount::find($request->bank_account_id);
        
        // Safety check for non-admins
        if (!auth()->user()->isAdministrator() && $account->user_id !== auth()->id()) {
            abort(403);
        }

        DB::transaction(function () use ($request) {
            BankTransaction::create([
                'bank_account_id' => $request->bank_account_id,
                'chart_of_account_id' => $request->chart_of_account_id,
                'type' => 'deposit',
                'amount' => $request->amount,
                'description' => '[Pemasukan] ' . $request->description,
                'transaction_date' => $request->transaction_date,
                'reference_number' => $request->reference_number,
                'created_by' => auth()->id(),
            ]);
        });

        return redirect()->route('bank-accounts.index')->with('success', 'Pemasukan berhasil dicatat.');
    }

    public function edit(BankTransaction $bankTransaction, CashChangeService $changes)
    {
        abort_unless(CashChangeService::canChange(auth()->user()), 403, 'Hanya Administrator yang diperbolehkan mengedit transaksi.');

        if ($block = $changes->blockReason($bankTransaction)) {
            return back()->with('error', $block);
        }

        $accounts = BankAccount::where('is_active', true)->orderBy('bank_name')->get();
        $categories = ChartOfAccount::where('is_active', true)
            ->where(fn ($q) => $q->whereDoesntHave('children')->orWhere('id', $bankTransaction->chart_of_account_id))
            ->withCount('children')
            ->orderBy('code')
            ->get();

        return view('finance.bank-transactions.edit', [
            'bankTransaction' => $bankTransaction, 'accounts' => $accounts, 'categories' => $categories,
            'approval' => CashChangeService::approvalEnabled(), 'pending' => $changes->pendingFor($bankTransaction),
        ]);
    }

    public function update(Request $request, BankTransaction $bankTransaction, CashChangeService $changes)
    {
        abort_unless(CashChangeService::canChange(auth()->user()), 403, 'Hanya Administrator yang diperbolehkan mengedit transaksi.');
        $approval = CashChangeService::approvalEnabled();

        $data = $request->validate([
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'transaction_date' => 'required|date',
            'reference_number' => 'nullable|string|max:255',
            'chart_of_account_id' => ['nullable', 'exists:chart_of_accounts,id', new \App\Rules\PostableAccount],
            'reason' => [$approval ? 'required' : 'nullable', 'string', 'max:500'],
        ], [], ['reason' => 'alasan perubahan']);
        $reason = (string) ($data['reason'] ?? '');
        unset($data['reason']);

        if ($approval) {
            try {
                $changes->request($bankTransaction, 'edit', $data, $reason, auth()->user());
            } catch (\DomainException $e) {
                return back()->withInput()->with('error', $e->getMessage());
            }

            return redirect()->route('bank-accounts.show', $bankTransaction->bank_account_id)
                ->with('success', 'Perubahan diajukan. Saldo & jurnal baru berubah setelah disetujui administrator lain (Keuangan › Persetujuan Kas).');
        }

        if ($block = $changes->blockReason($bankTransaction, $data)) {
            return back()->withInput()->with('error', $block);
        }
        $changes->applyUpdate($bankTransaction, $data);

        return redirect()->route('bank-accounts.show', $bankTransaction->bank_account_id)
            ->with('success', 'Transaksi berhasil diperbarui dan saldo telah dikoreksi.');
    }

    public function destroy(Request $request, BankTransaction $bankTransaction, CashChangeService $changes)
    {
        abort_unless(CashChangeService::canChange(auth()->user()), 403, 'Hanya Administrator yang diperbolehkan menghapus transaksi.');

        if (CashChangeService::approvalEnabled()) {
            $reason = (string) $request->validate(['reason' => 'required|string|max:500'], [], ['reason' => 'alasan penghapusan'])['reason'];
            try {
                $changes->request($bankTransaction, 'delete', null, $reason, auth()->user());
            } catch (\DomainException $e) {
                return back()->with('error', $e->getMessage());
            }

            return redirect()->route('bank-accounts.show', $bankTransaction->bank_account_id)
                ->with('success', 'Penghapusan diajukan. Transaksi baru terhapus setelah disetujui administrator lain (Keuangan › Persetujuan Kas).');
        }

        if ($block = $changes->blockReason($bankTransaction, null, true)) {
            return back()->with('error', $block);
        }
        $accountName = $bankTransaction->bankAccount->bank_name;
        $changes->applyDelete($bankTransaction);

        return back()->with('success', "Transaksi pada rekening {$accountName} berhasil dihapus dan saldo telah dikoreksi.");
    }
}
