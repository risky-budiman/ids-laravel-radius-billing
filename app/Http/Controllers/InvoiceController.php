<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Customer;
use App\Models\Tax;
use App\Models\BankAccount;
use App\Models\InvoiceTemplate;
use App\Models\Journal;
use App\Models\BankTransaction;
use App\Models\ActivityLog;
use App\Services\PaymentGatewayService;
use App\Services\WhatsAppService;
use App\Services\AccountingService;
use App\Services\InvoiceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;

class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        $query = Invoice::with(['customer.package', 'mergedInto:id,invoice_number'])->orderBy('created_at', 'desc');

        if ($request->has('search')) {
            $search = $request->get('search');
            $query->where(function($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhereHas('customer', function($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->get('status'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('period_start', '>=', $request->get('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('period_end', '<=', $request->get('end_date'));
        }

        if ($request->filled('period')) {
            $periodParts = explode('-', $request->get('period'));
            if (count($periodParts) == 2) {
                $query->whereYear('created_at', $periodParts[0])
                      ->whereMonth('created_at', $periodParts[1]);
            }
        }

        $invoices = $query->paginate(10)->withQueryString();

        $bankAccounts = \App\Models\BankAccount::where('is_active', true)
            ->where('type', '!=', 'payment_gateway')
            ->get();

        $activeGateways = \App\Models\BankAccount::where('is_active', true)
            ->where('type', 'payment_gateway')
            ->get();

        $customers = \App\Models\Customer::where('is_active', true)->get();
        $taxes = \App\Models\Tax::where('is_active', true)->get();

        return view('invoices.index', compact('invoices', 'activeGateways', 'bankAccounts', 'customers', 'taxes'));
    }

    public function create()
    {
        $customers = \App\Models\Customer::where('is_active', true)->get();
        $taxes = \App\Models\Tax::where('is_active', true)->get();
        return view('invoices.create', compact('customers', 'taxes'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'amount' => 'required|numeric|min:0', // This is interpreted as Subtotal
            'tax_id' => 'nullable|exists:taxes,id',
            'due_date' => 'required|date',
            'billing_period' => 'nullable|string|max:255',
            'period_start' => 'required|date',
            'period_end' => 'required|date',
            'notes' => 'nullable|string',
        ]);
        
        $customer = \App\Models\Customer::find($validated['customer_id']);
        
        $subtotal = $validated['amount'];
        $taxAmount = 0;
        if ($request->filled('tax_id')) {
            $tax = \App\Models\Tax::find($request->tax_id);
            $taxAmount = ($subtotal * $tax->rate) / 100;
        }
        $totalAmount = $subtotal + $taxAmount;

        $invoice = Invoice::create([
            'invoice_number' => Invoice::generateUniqueInvoiceNumber('INV'),
            'billing_period' => $validated['billing_period'] ?? '1 Month',
            'period_start' => $validated['period_start'],
            'period_end' => $validated['period_end'],
            'customer_id' => $validated['customer_id'],
            'amount' => $totalAmount,
            'subtotal' => $subtotal,
            'tax_id' => $request->tax_id,
            'tax_amount' => $taxAmount,
            'status' => 'unpaid',
            'due_date' => $validated['due_date'],
            'notes' => $validated['notes'],
        ]);

        // Auto-Journal: Invoice Generated
        try {
            (new AccountingService())->recordInvoiceGenerated($invoice);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Auto-journal failed for BILL-{$invoice->invoice_number}: " . $e->getMessage());
        }

        return redirect()->route('invoices.index')->with('success', 'Invoice generated successfully.');
    }

    public function show(Invoice $invoice)
    {
        $invoice->loadMissing(['customer.package', 'tax']);

        // Check if there are custom templates available
        $templates = \App\Models\InvoiceTemplate::orderBy('format')->orderBy('name')->get();
        $defaultA4 = \App\Models\InvoiceTemplate::getDefault('A4');
        $defaultThermal = \App\Models\InvoiceTemplate::getDefault('Thermal');

        // Pre-render default templates if available
        $customA4Html = $defaultA4 ? $defaultA4->render($invoice) : null;
        $customThermalHtml = $defaultThermal ? $defaultThermal->render($invoice) : null;

        return view('invoices.show', compact('invoice', 'templates', 'customA4Html', 'customThermalHtml'));
    }
    
    public function edit(Invoice $invoice)
    {
        $customers = \App\Models\Customer::where('is_active', true)->get();
        return view('invoices.edit', compact('invoice', 'customers'));
    }

    // Editing not usually done, but marking as paid is a standard action
    public function update(Request $request, Invoice $invoice)
    {
        // Tunggakan yang sudah digabung: nominalnya ada di invoice penampung — ubah/bayar lewat invoice itu
        if ($invoice->status === Invoice::STATUS_MERGED && ! $request->has('mark_as_paid')) {
            return redirect()->back()->with('error', "Invoice {$invoice->invoice_number} sudah digabung ke "
                . ($invoice->mergedInto?->invoice_number ?? 'invoice lain') . '. Ubah atau batalkan lewat invoice penampungnya.');
        }

        if ($request->has('mark_as_paid')) {
            try {
                $bankAccountId = $request->input('bank_account_id');
                app(\App\Services\InvoiceService::class)->markAsPaid($invoice, $bankAccountId);
                return redirect()->route('invoices.index')->with('success', 'Invoice marked as paid and customer reactivated.');
            } catch (\Exception $e) {
                return redirect()->back()->with('error', 'Error processing payment: ' . $e->getMessage());
            }
        } elseif ($request->has('cancel_payment')) {
            $invoice->update([
                'status' => 'unpaid',
                'paid_at' => null,
            ]);
            // Tunggakan yang ikut lunas bersama invoice ini kembali tergabung (belum dibayar)
            Invoice::where('merged_into_invoice_id', $invoice->id)->where('status', 'paid')
                ->update(['status' => Invoice::STATUS_MERGED, 'paid_at' => null]);

            // Reverse the accounting journal for payment
            \App\Models\Journal::whereIn('reference', [
                'PAY-' . $invoice->invoice_number,
                'REV-' . $invoice->invoice_number
            ])->delete();
            
            // Reverse the bank transaction
            $tx = \App\Models\BankTransaction::where('description', 'like', '%[Pembayaran Invoice] ' . $invoice->invoice_number . '%')->first();
            if ($tx) $tx->delete();

            return redirect()->route('invoices.index')->with('success', 'Invoice payment cancelled (Reverted to unpaid and transactions reversed).');
        }
        
        // General update
        $validated = $request->validate([
            'billing_period' => 'nullable|string|max:255',
            'period_start' => 'required|date',
            'period_end' => 'required|date',
            'amount' => 'required|numeric|min:0',
            'due_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        $invoice->update($validated);
        
        return redirect()->route('invoices.index')->with('success', 'Invoice updated successfully.');
    }

    public function pay(Invoice $invoice, Request $request, PaymentGatewayService $paymentService)
    {
        try {
            $paymentUrl = $paymentService->createTransaction($invoice, $request->gateway);
            return redirect()->away($paymentUrl);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Payment Error: ' . $e->getMessage());
        }
    }

    public function sendWhatsApp(Invoice $invoice, WhatsAppService $waService)
    {
        $customer = $invoice->customer;
        
        if (!$customer || !$customer->phone) {
            return redirect()->back()->with('error', 'Nomor WhatsApp pelanggan tidak ditemukan.');
        }

        // 1. Generate Direct Payment URL for the portal
        $portalUrl = url('/pay/' . $invoice->invoice_number);

        // 2. Compose Message
        $message = "Halo *{$customer->name}*,\n\n" .
                  "Tagihan internet Anda untuk nomor *{$invoice->invoice_number}* sebesar *Rp " . number_format($invoice->amount, 0, ',', '.') . "* telah terbit.\n\n" .
                  "Silakan bayar melalui link portal resmi kami berikut ini:\n" .
                  "{$portalUrl}\n\n" .
                  "Terima kasih.";

        // 3. Send via Service
        if ($waService->sendMessage($customer->phone, $message)) {
            return redirect()->back()->with('success', 'Link pembayaran telah dikirim ke WhatsApp pelanggan.');
        }

        return redirect()->back()->with('error', 'Gagal mengirim pesan WhatsApp. Pastikan Gateway Fonnte aktif.');
    }

    public function generateAutomated()
    {
        try {
            Artisan::call('app:process-billing');
            $output = Artisan::output();
            
            return redirect()->back()->with('success', 'Automated billing processed: ' . $output);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Billing Error: ' . $e->getMessage());
        }
    }

    /**
     * Bulk delete selected invoices
     */
    public function bulkDelete(Request $request)
    {
        $request->validate(['ids' => 'required|array', 'ids.*' => 'integer']);

        $invoices = Invoice::whereIn('id', $request->ids)->get();
        $count = 0;

        DB::transaction(function () use ($invoices, &$count) {
            foreach ($invoices as $invoice) {
                // Ensure linked journals are cleaned up
                Journal::where('reference', 'BILL-' . $invoice->invoice_number)->delete();
                Journal::whereIn('reference', [
                    'PAY-' . $invoice->invoice_number,
                    'REV-' . $invoice->invoice_number
                ])->delete();

                // Ensure linked bank transactions are deleted and balance is corrected
                BankTransaction::where('description', 'like', '%[Pembayaran Invoice] ' . $invoice->invoice_number . '%')->get()->each->delete();

                $invoice->delete();
                $count++;
            }
        });

        if ($count > 0) {
            ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'deleted',
                'description' => "Bulk Deleted {$count} Invoices.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return redirect()->route('invoices.index')
            ->with('success', "{$count} invoice dan jurnal piutang terkait berhasil dihapus.");
    }

    /**
     * Bulk mark selected invoices as paid
     */
    public function bulkMarkPaid(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'bank_account_id' => 'required|exists:bank_accounts,id',
        ]);

        $invoiceService = app(\App\Services\InvoiceService::class);
        $invoices = Invoice::whereIn('id', $request->ids)->where('status', 'unpaid')->get();
        $count = 0;

        foreach ($invoices as $invoice) {
            try {
                $invoiceService->markAsPaid($invoice, $request->bank_account_id);
                $count++;
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error("Bulk pay failed for {$invoice->invoice_number}: " . $e->getMessage());
            }
        }

        return redirect()->route('invoices.index')
            ->with('success', "{$count} invoice berhasil ditandai lunas.");
    }

    /**
     * Bulk send WhatsApp notifications for selected invoices with anti-ban delay
     */
    public function bulkWhatsApp(Request $request)
    {
        $request->validate(['ids' => 'required|array', 'ids.*' => 'integer']);

        $invoices = Invoice::with('customer')->whereIn('id', $request->ids)->where('status', 'unpaid')->get();
        $dispatched = 0;
        $noPhone = 0;
        $accumulatedDelay = 0;

        foreach ($invoices as $invoice) {
            $customer = $invoice->customer;
            if (!$customer || empty($customer->phone)) {
                $noPhone++;
                continue;
            }

            $job = \App\Jobs\SendInvoiceWhatsappJob::dispatch($invoice->id);
            if ($accumulatedDelay > 0) {
                $job->delay(now()->addSeconds($accumulatedDelay));
            }

            $accumulatedDelay += \App\Services\WhatsAppService::getRandomDelay();
            $dispatched++;
        }

        $msg = "{$dispatched} notifikasi WhatsApp berhasil dimasukkan ke antrean dengan jeda interval aman.";
        if ($noPhone > 0) {
            $msg .= " ({$noPhone} invoice dilewati karena tanpa nomor HP).";
        }

        return redirect()->route('invoices.index')->with('success', $msg);
    }

    public function destroy(Invoice $invoice)
    {
        $invoice->delete();
        return redirect()->route('invoices.index')->with('success', 'Invoice deleted.');
    }
}
