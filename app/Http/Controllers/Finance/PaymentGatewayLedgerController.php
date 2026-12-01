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
                'unsettled' => (clone $tx)->where('type', 'payment')->whereNull('payout_id')->count(),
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

    /** Unggah Laporan Payout → pratinjau pemetaan kolom & pencocokan sebelum diterapkan. */
    public function importPreview(Request $request, \App\Services\Finance\GatewayPayoutImport $import)
    {
        $data = $request->validate(['provider' => ['required', Rule::in(array_keys(GatewayLedgerService::PROVIDERS))],
            'file' => 'required|file|mimes:csv,txt,xlsx,xls|max:10240']);
        $ext = in_array($e = strtolower($request->file('file')->getClientOriginalExtension()), ['xlsx', 'xls'], true) ? $e : 'csv';
        $path = $request->file('file')->storeAs('gateway-imports', \Illuminate\Support\Str::random(24) . '.' . $ext, 'local');
        $sheet = $import->read(\Illuminate\Support\Facades\Storage::disk('local')->path($path));
        if (! $sheet['headers']) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($path);

            return back()->with('error', 'Kolom Order ID tidak ditemukan di file. Pastikan ini Laporan Payout/Settlement dari dashboard gateway.');
        }
        $map = $import->autoMap($sheet['headers']);
        $orderIds = collect($sheet['rows'])->map(fn ($r) => trim((string) ($r[$map['order_id']] ?? '')))->filter();
        $known = GatewayTransaction::where('provider', $data['provider'])->where('type', 'payment')->whereIn('external_id', $orderIds)->get();

        return view('finance.gateway-import', [
            'provider' => $data['provider'], 'path' => $path, 'headers' => $sheet['headers'], 'map' => $map,
            'sample' => array_slice($sheet['rows'], 0, 8), 'total' => $orderIds->count(),
            'matched' => $known->count(), 'unsettled' => $known->whereNull('payout_id')->count(),
            'banks' => BankAccount::where('is_active', true)->where('type', '!=', 'payment_gateway')->orderBy('bank_name')->get(),
        ]);
    }

    public function importApply(Request $request, \App\Services\Finance\GatewayPayoutImport $import)
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(array_keys(GatewayLedgerService::PROVIDERS))], 'path' => 'required|string|starts_with:gateway-imports/',
            'map' => 'required|array', 'map.order_id' => 'required|integer|min:0', 'map.gross' => 'nullable|integer|min:0', 'map.net' => 'nullable|integer|min:0',
            'map.fee' => 'nullable|integer|min:0', 'record_payout' => 'boolean', 'bank_account_id' => 'nullable|required_if:record_payout,1|exists:bank_accounts,id',
            'payout_date' => 'nullable|date|before_or_equal:today',
        ]);
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($disk->exists($data['path']) && ! str_contains($data['path'], '..'), 404);
        $map = collect($data['map'])->map(fn ($v) => $v === null || $v === '' ? null : (int) $v)->all();
        $sheet = $import->read($disk->path($data['path']));
        $r = $import->apply($data['provider'], $sheet['rows'], $map,
            $request->boolean('record_payout') ? BankAccount::find($data['bank_account_id']) : null, $data['payout_date'] ?? null, $request->user());
        $disk->delete($data['path']);
        \App\Models\ActivityLog::log('gateway_payout_import', strtoupper($data['provider']) . ": {$r['matched']}/{$r['rows']} baris cocok, {$r['corrected']} biaya dikoreksi (Rp "
            . number_format($r['fee_diff'], 0, ',', '.') . '), payout Rp ' . number_format($r['payout'], 0, ',', '.'));

        return redirect()->route('gateways.index', ['gateway' => $data['provider']])->with('success',
            "Laporan diterapkan: {$r['matched']} dari {$r['rows']} transaksi dikenali; {$r['corrected']} biaya dikoreksi ke biaya asli (selisih Rp " . number_format($r['fee_diff'], 0, ',', '.') . ')'
            . ($r['payout_count'] ? "; payout Rp " . number_format($r['payout'], 0, ',', '.') . " ({$r['payout_count']} pembayaran) dicatat." : '.')
            . ($r['not_found'] ? ' ' . count($r['not_found']) . ' order tidak ada di aplikasi (mis. sebelum sinkron aktif): ' . implode(', ', array_slice($r['not_found'], 0, 5)) . (count($r['not_found']) > 5 ? ', …' : '') : ''));
    }

    public function mapMoota(Request $request)
    {
        $data = $request->validate(['bank_account_id' => 'required|exists:bank_accounts,id', 'moota_bank_id' => 'nullable|string|max:100']);
        BankAccount::whereKey($data['bank_account_id'])->update(['moota_bank_id' => $data['moota_bank_id'] ?: null]);

        return back()->with('success', 'Pemetaan rekening Moota disimpan.');
    }
}
