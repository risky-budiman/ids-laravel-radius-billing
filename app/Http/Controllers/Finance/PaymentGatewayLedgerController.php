<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\GatewayFeeRule;
use App\Models\GatewayTransaction;
use App\Services\Finance\GatewayLedgerService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Keuangan › Payment Gateway: saldo aplikasi vs saldo asli, tarif biaya, tarik saldo ke bank, penyesuaian, pemetaan Moota. */
class PaymentGatewayLedgerController extends Controller
{
    public function index(Request $request, GatewayLedgerService $ledger)
    {
        $provider = array_key_exists($request->get('gateway'), GatewayLedgerService::PROVIDERS) ? $request->get('gateway') : 'midtrans';
        $summaries = collect(GatewayLedgerService::PROVIDERS)->map(function ($name, $key) {
            $acc = BankAccount::where('bank_name', $name)->first();
            $tx = GatewayTransaction::where('provider', $key);

            return [
                'key' => $key, 'name' => $name, 'account' => $acc, 'balance' => (float) ($acc?->balance ?? 0),
                'fees_month' => (float) (clone $tx)->whereIn('type', ['fee', 'withdrawal_fee'])->where('occurred_at', '>=', now()->startOfMonth())->sum('amount'),
                'no_rule' => (clone $tx)->where('type', 'payment')->where('fee_source', 'none')->count(),
            ];
        });
        $rules = GatewayFeeRule::where('provider', $provider)->orderBy('method')->get();
        $methodsWithoutRule = GatewayTransaction::where('provider', $provider)->where('type', 'payment')->whereNotNull('payment_method')
            ->select('payment_method')->distinct()->pluck('payment_method')->diff($rules->pluck('method'))->values();

        return view('finance.gateways', [
            'provider' => $provider,
            'summaries' => $summaries,
            'live' => $request->boolean('check') ? $ledger->liveBalance($provider) : null,
            'rules' => $rules,
            'methodsWithoutRule' => $methodsWithoutRule,
            'ledgerRows' => GatewayTransaction::with('invoice')->where('provider', $provider)->latest('occurred_at')->latest('id')->paginate(30)->withQueryString(),
            'banks' => BankAccount::where('is_active', true)->where('type', '!=', 'payment_gateway')->orderBy('bank_name')->get(),
            'adjustAccounts' => ChartOfAccount::whereIn('type', ['expense', 'income'])->where('is_active', true)->doesntHave('children')->orderBy('code')->get(),
            'allBanks' => BankAccount::orderBy('bank_name')->get(),
        ]);
    }

    public function saveRule(Request $request)
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(array_keys(GatewayLedgerService::PROVIDERS))],
            'method' => 'required|string|max:60', 'label' => 'nullable|string|max:100',
            'percent' => 'required|numeric|min:0|max:100', 'fixed' => 'required|numeric|min:0',
        ]);
        GatewayFeeRule::updateOrCreate(['provider' => $data['provider'], 'method' => trim($data['method'])],
            ['label' => $data['label'] ?? null, 'percent' => $data['percent'], 'fixed' => $data['fixed'], 'is_active' => $request->boolean('is_active', true)]);

        return back()->with('success', 'Tarif disimpan. Berlaku untuk pembayaran berikutnya.');
    }

    public function deleteRule(GatewayFeeRule $rule)
    {
        $rule->delete();

        return back()->with('success', 'Tarif dihapus.');
    }

    public function withdraw(Request $request, GatewayLedgerService $ledger)
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(array_keys(GatewayLedgerService::PROVIDERS))],
            'bank_account_id' => 'required|exists:bank_accounts,id', 'received' => 'required|numeric|min:1', 'fee' => 'nullable|numeric|min:0',
            'date' => 'required|date|before_or_equal:today', 'reference' => 'nullable|string|max:100',
        ]);
        try {
            $ledger->withdraw($data['provider'], BankAccount::findOrFail($data['bank_account_id']), (float) $data['received'], (float) ($data['fee'] ?? 0),
                $data['date'], $data['reference'] ?? null, $request->user());
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Penarikan saldo dicatat: rekening bank bertambah, saldo gateway berkurang (termasuk biaya tarik).');
    }

    public function adjust(Request $request, GatewayLedgerService $ledger)
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(array_keys(GatewayLedgerService::PROVIDERS))],
            'actual_balance' => 'required|numeric|min:0', 'date' => 'required|date|before_or_equal:today',
            'account_id' => 'nullable|exists:chart_of_accounts,id', 'note' => 'nullable|string|max:200',
        ]);
        $row = $ledger->adjust($data['provider'], (float) $data['actual_balance'], $data['date'], isset($data['account_id']) ? (int) $data['account_id'] : null,
            $data['note'] ?? null, $request->user());

        return back()->with('success', $row ? 'Saldo disesuaikan ke saldo asli gateway.' : 'Saldo aplikasi sudah sama dengan saldo asli.');
    }

    public function mapMoota(Request $request)
    {
        $data = $request->validate(['bank_account_id' => 'required|exists:bank_accounts,id', 'moota_bank_id' => 'nullable|string|max:100']);
        BankAccount::whereKey($data['bank_account_id'])->update(['moota_bank_id' => $data['moota_bank_id'] ?: null]);

        return back()->with('success', 'Pemetaan rekening Moota disimpan.');
    }
}
