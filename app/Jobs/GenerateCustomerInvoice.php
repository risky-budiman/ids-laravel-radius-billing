<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\Invoice;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateCustomerInvoice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $customer;
    public $waDelay;
    public $timeout = 120; // 2 minutes max
    
    /**
     * Create a new job instance.
     */
    public function __construct(Customer $customer, int $waDelay = 0)
    {
        $this->customer = $customer;
        $this->waDelay = $waDelay;
    }

    /**
     * Execute the job.
     */
    public function handle(WhatsAppService $waService): void
    {
        $customer = $this->customer;
        
        // Double check condition in case things changed while in queue
        if (!in_array($customer->status, Customer::BILLABLE_STATUSES, true) || !$customer->billing_next_date || $customer->billing_next_date->toDateString() > now()->toDateString()) {
            return;
        }

        $nextDate = $customer->billing_next_date ?? now();

        if ($customer->billing_type === 'postpaid' && $customer->billing_method === 'cycle') {
            $startDate = $nextDate->copy()->startOfMonth()->subMonth()->startOfDay();
            $endDate = $nextDate->copy()->subDay()->endOfDay();

            // If activated during the billing period (first month), adjust start date and amount
            if ($customer->activated_at && $customer->activated_at->isBetween($startDate, $endDate)) {
                $startDate = $customer->activated_at->copy()->startOfDay();
                
                // Calculate prorata
                $daysInMonth = $startDate->daysInMonth;
                $usedDays = $endDate->day - $startDate->day + 1;
                $subtotal = ($usedDays / $daysInMonth) * $customer->package->price;
                $notes = 'Tagihan pemakaian proporsional (Prorata) periode ' . $startDate->format('d/m') . ' s/d ' . $endDate->format('d/m');
            } else {
                $subtotal = $customer->package->price;
                $notes = 'Tagihan pemakaian periode ' . $startDate->translatedFormat('F Y');
            }
        } elseif ($customer->billing_method === 'renewal') {
            // Perpanjangan 30 hari mulai dari akhir masa aktif sekarang; jatuh tempo = masa aktif habis.
            $startDate = ($customer->expired_at ?? $nextDate)->copy()->startOfDay();
            $endDate = $startDate->copy()->addDays(29)->endOfDay();
            $subtotal = $customer->package->price;
            $notes = 'Perpanjangan masa aktif ' . $startDate->format('d/m/Y') . ' s/d ' . $endDate->format('d/m/Y');
        } else {
            $startDate = $nextDate->copy();
            $endDate = $startDate->copy()->addMonth()->subDay();
            $subtotal = $customer->package->price;
            $notes = 'Tagihan otomatis skema ' . ucfirst($customer->billing_method);
        }

        // Fitur opsional "Stop tagihan isolir": pelanggan yang terisolir sejak sebelum periode ini dimulai
        // tidak ditagih untuk periode itu; jadwal tetap dimajukan supaya periode yang dilewati tidak ditagih
        // belakangan. Renewal dikecualikan (invoice renewal adalah cara pelanggan membuka isolirnya).
        if ($customer->billing_method !== 'renewal'
            && $customer->status === Customer::STATUS_SUSPENDED
            && \App\Services\OptionalFeatures::enabled(\App\Services\OptionalFeatures::SKIP_SUSPENDED)
            && $customer->suspended_at && $customer->suspended_at->lte($startDate)) {
            Log::info("Stop tagihan isolir: {$customer->username} terisolir sejak {$customer->suspended_at->toDateString()}; periode "
                . $startDate->toDateString() . ' s/d ' . $endDate->toDateString() . ' tidak ditagih.');
            \App\Models\ActivityLog::log('billing_skipped_suspended', "Tagihan periode {$startDate->format('d/m/Y')}–{$endDate->format('d/m/Y')} tidak diterbitkan: pelanggan terisolir sejak {$customer->suspended_at->format('d/m/Y')} (fitur Stop tagihan isolir).", $customer);
            $customer->syncBillingDates();

            return;
        }

        // Renewal: jadwal (expired_at) baru maju saat invoice DIBAYAR (InvoiceService::markAsPaid).
        // Memajukannya saat invoice terbit berarti masa aktif bertambah tanpa pembayaran.
        $isRenewal = $customer->billing_method === 'renewal';
        $dueDate = $isRenewal ? $startDate->copy() : ($customer->billing_due_date ?? $startDate->copy()->addDays(7));

        // Customer Discount Calculation
        $discountType = $customer->discount_type;
        $discountValue = (float) ($customer->discount_value ?? 0);
        $discountAmount = 0;

        if ($discountValue > 0) {
            if ($discountType === 'percentage') {
                $discountAmount = ($subtotal * $discountValue) / 100;
            } elseif ($discountType === 'fixed') {
                $discountAmount = min($discountValue, $subtotal);
            }
        }

        // Prevent duplicate invoice generation for the same customer & period
        $existingInvoice = Invoice::where('customer_id', $customer->id)
            ->whereDate('period_start', $startDate->toDateString())
            ->whereDate('period_end', $endDate->toDateString())
            ->first();

        if ($existingInvoice) {
            Log::info("Invoice for {$customer->username} period {$startDate->toDateString()} already exists (#{$existingInvoice->invoice_number}), skipping generation.");
            if (! $isRenewal) {
                $customer->syncBillingDates();
            }
            return;
        }

        // Subtotal after discount for tax calculation
        $subtotalAfterDiscount = max(0, $subtotal - $discountAmount);

        // Tax Calculation based on the subtotal after discount
        $tax = \App\Models\Tax::where('is_active', true)->first();
        $taxMode = \App\Models\Setting::where('key', 'tax_mode')->first()?->value ?? 'individual';
        $applyTax = ($taxMode === 'all') || ($taxMode === 'individual' && $customer->use_tax);

        $taxAmount = 0;
        if ($tax && $applyTax) {
            $taxAmount = ($subtotalAfterDiscount * $tax->rate) / 100;
        } else {
            $tax = null;
        }
        $totalAmount = $subtotalAfterDiscount + $taxAmount;

        $invoice = Invoice::create([
            'invoice_number' => Invoice::generateUniqueInvoiceNumber('INV'),
            'customer_id' => $customer->id,
            'billing_period' => '1 Month',
            'period_start' => $startDate,
            'period_end' => $endDate,
            'amount' => $totalAmount,
            'subtotal' => $subtotal,
            'discount_type' => $discountType,
            'discount_value' => $discountValue,
            'discount_amount' => $discountAmount,
            'tax_id' => $tax?->id,
            'tax_amount' => $taxAmount,
            'status' => 'unpaid',
            'due_date' => $dueDate,
            'notes' => $notes,
        ]);

        Log::info("Generated invoice {$invoice->invoice_number} for {$customer->username}");
        
        // Auto-Journal: Invoice Generated
        try {
            (new \App\Services\AccountingService())->recordInvoiceGenerated($invoice);
        } catch (\Exception $e) {
            Log::error("Auto-journal failed for BILL-{$invoice->invoice_number}: " . $e->getMessage());
        }

        // Fitur opsional "Gabung invoice": tunggakan lama dipindah ke invoice ini (jurnal BILL di atas hanya
        // mencatat tagihan baru; piutang tunggakan sudah tercatat di invoice lamanya)
        try {
            if (app(\App\Services\InvoiceMergeService::class)->mergeInto($invoice)) {
                $invoice->refresh();
            }
        } catch (\Throwable $e) {
            Log::error("Gabung invoice gagal untuk {$invoice->invoice_number}: " . $e->getMessage());
        }

        // Update next billing schedule (renewal: setelah dibayar, lihat di atas)
        if (! $isRenewal) {
            $customer->syncBillingDates();
        }

        // Send WhatsApp Notification via Queued Job with Anti-Ban Delay
        if (!empty($customer->phone)) {
            $job = \App\Jobs\SendInvoiceWhatsappJob::dispatch($invoice->id);
            if ($this->waDelay > 0) {
                $job->delay(now()->addSeconds($this->waDelay));
            }
        }
    }

    private function sendInvoiceNotification($customer, $invoice, $waService)
    {
        $template = \App\Models\WhatsappTemplate::where('type', 'invoice_generated')->first();
        
        if (!$template || !$template->is_active) {
            return; // Don't send if template is inactive or missing
        }

        $message = $template->message;
        $periode = $invoice->period_start ? ($invoice->period_start->format('d M') . ' - ' . $invoice->period_end->format('d M Y')) : now()->format('F Y');
        $paymentLink = url('/pay/' . $invoice->invoice_number);
        $customerId = $customer->customer_code ?: ($customer->username ? explode('@', $customer->username)[0] : (string)$customer->id);

        $replace = [
            '{id_pelanggan}' => $customerId,
            '{customer_code}' => $customerId,
            '{username}' => $customer->username,
            '{pppoe_username}' => $customer->username,
            '{name}' => $customer->name,
            '{periode}' => $periode,
            '{amount}' => number_format($invoice->amount, 0, ',', '.'),
            '{invoice_number}' => $invoice->invoice_number,
            '{due_date}' => $invoice->due_date ? $invoice->due_date->format('d-m-Y') : '-',
            '{payment_link}' => $paymentLink,
        ];

        $message = str_replace(array_keys($replace), array_values($replace), $message);
                  
        $waService->sendMessage($customer->phone, $message);
    }
}
