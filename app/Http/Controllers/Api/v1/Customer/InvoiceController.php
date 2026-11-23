<?php

namespace App\Http\Controllers\Api\v1\Customer;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Gateway;
use App\Services\PaymentGatewayService;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        $customer = $request->user();
        
        $query = $customer->invoices();

        if ($request->has('status')) {
            $query->where('status', $request->status);
        } else {
            // Tunggakan yang sudah digabung (fitur Gabung invoice) sudah terwakili di invoice penampungnya;
            // jangan tampil lagi sebagai tagihan terpisah
            $query->where('status', '!=', \App\Models\Invoice::STATUS_MERGED);
        }

        $invoices = $query->with('mergedInto:id,invoice_number')->orderBy('created_at', 'desc')->get()
            ->map(fn ($inv) => array_merge($inv->toArray(), $inv->apiExtras()));

        return response()->json([
            'invoices' => $invoices
        ]);
    }

    public function show(Request $request, $id)
    {
        $customer = $request->user();
        $invoice = $customer->invoices()->with('mergedInto:id,invoice_number')->findOrFail($id);

        // Get active gateways so client can choose
        $activeGateways = Gateway::where('type', 'payment')
            ->where('is_active', true)
            ->get()
            ->map(function ($gateway) {
                return [
                    'provider' => $gateway->provider,
                    'name' => strtoupper($gateway->provider),
                ];
            });

        return response()->json([
            'invoice' => array_merge($invoice->toArray(), $invoice->apiExtras()),
            'active_gateways' => $activeGateways
        ]);
    }

    public function pay(Request $request, $id, PaymentGatewayService $paymentService)
    {
        $request->validate([
            'gateway' => 'required|string',
        ]);

        $customer = $request->user();
        $merged = $customer->invoices()->where('status', \App\Models\Invoice::STATUS_MERGED)->with('mergedInto')->find($id);
        if ($merged) {
            return response()->json([
                'message' => 'Tagihan ini sudah digabung ke ' . ($merged->mergedInto?->invoice_number ?? 'tagihan berikutnya') . '. Silakan bayar tagihan tersebut.',
                'merged_into' => $merged->apiExtras()['merged_into'],
            ], 422);
        }
        $invoice = $customer->invoices()->where('status', 'unpaid')->findOrFail($id);

        try {
            $paymentUrl = $paymentService->createTransaction($invoice, $request->gateway);
            
            return response()->json([
                'message' => 'Transaksi berhasil dibuat',
                'payment_url' => $paymentUrl
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal membuat transaksi: ' . $e->getMessage()
            ], 400);
        }
    }
}
