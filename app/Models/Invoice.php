<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use LogsActivity;
    protected $fillable = [
        'customer_id',
        'invoice_number',
        'billing_period',
        'period_start',
        'period_end',
        'amount',
        'subtotal',
        'discount_type',
        'discount_value',
        'discount_amount',
        'tax_id',
        'tax_amount',
        'late_fee',
        'late_fee_applied_at',
        'carried_over_amount',
        'merged_into_invoice_id',
        'status',
        'payment_url',
        'payment_token',
        'payment_method',
        'due_date',
        'notes',
        'paid_at',
        'written_off_at',
        'written_off_by',
        'write_off_reason',
    ];

    protected $casts = [
        'due_date' => 'date',
        'paid_at' => 'datetime',
        'written_off_at' => 'datetime',
        'period_start' => 'date',
        'period_end' => 'date',
        'amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'late_fee' => 'decimal:2',
        'late_fee_applied_at' => 'datetime',
        'carried_over_amount' => 'decimal:2',
    ];

    /** Invoice yang tunggakannya dipindah ke invoice lain (fitur opsional Gabung invoice). */
    public const STATUS_MERGED = 'merged';

    /** Invoice baru yang menampung tunggakan ini (status merged). */
    public function mergedInto()
    {
        return $this->belongsTo(self::class, 'merged_into_invoice_id');
    }

    /** Tunggakan lama yang digabung ke invoice ini. */
    public function mergedInvoices()
    {
        return $this->hasMany(self::class, 'merged_into_invoice_id');
    }

    /** Label status untuk tampilan & API (aplikasi lama cukup membaca ini tanpa mengenal semua status). */
    public function statusLabel(): string
    {
        return match (true) {
            $this->status === 'paid' => 'Lunas',
            $this->status === 'written_off' => 'Dihapus buku',
            $this->status === self::STATUS_MERGED => 'Digabung',
            $this->due_date && $this->due_date->lt(now()->startOfDay()) => 'Terlambat',
            default => 'Belum bayar',
        };
    }

    /** Field tambahan untuk API (denda, tunggakan gabungan, invoice penampung). */
    public function apiExtras(): array
    {
        return [
            'status_label' => $this->statusLabel(),
            'late_fee' => (float) $this->late_fee,
            'carried_over_amount' => (float) $this->carried_over_amount,
            'merged_into' => $this->merged_into_invoice_id ? [
                'id' => $this->merged_into_invoice_id,
                'invoice_number' => $this->mergedInto?->invoice_number,
            ] : null,
        ];
    }

    /** Nominal tagihan milik invoice ini sendiri (tanpa tunggakan gabungan). */
    public function ownAmount(): float
    {
        return round((float) $this->amount - (float) $this->carried_over_amount, 2);
    }

    /**
     * Tagihan langganan (bulanan/renewal) — bukan pembelian booster (INV-BOOST-*) dan bukan
     * biaya instalasi (INV-INST*, ditangani customer:check-grace-period).
     */
    public function scopeRecurringBill($query)
    {
        return $query->where('invoice_number', 'not like', 'INV-BOOST-%')
            ->where('invoice_number', 'not like', 'INV-INST%');
    }

    /** Tagihan langganan yang belum dibayar dan sudah lewat jatuh tempo. */
    public function scopeOverdueRecurring($query, $today = null)
    {
        return $query->recurringBill()
            ->where('status', 'unpaid')
            ->whereDate('due_date', '<', ($today ?? now())->toDateString());
    }

    /** Masa tenggang isolir: berapa hari setelah jatuh tempo pelanggan baru diisolir (Pengaturan Isolir). */
    public const MAX_GRACE_DAYS = 60;

    public static function graceDays(): int
    {
        return max(0, min(self::MAX_GRACE_DAYS, (int) get_setting('isolir_grace_days', 0)));
    }

    /**
     * Tagihan langganan yang sudah lewat jatuh tempo DAN masa tenggang -> dasar isolir.
     * Masa tenggang 0: diisolir sehari setelah jatuh tempo (perilaku sebelumnya).
     */
    public function scopeSuspendableRecurring($query, $today = null)
    {
        $cutoff = \Carbon\Carbon::parse($today ?? now())->subDays(self::graceDays());

        return $query->recurringBill()
            ->where('status', 'unpaid')
            ->whereDate('due_date', '<', $cutoff->toDateString());
    }

    /** Pengingat WhatsApp yang sudah dikirim untuk invoice ini. */
    public function reminders()
    {
        return $this->hasMany(InvoiceReminder::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function tax()
    {
        return $this->belongsTo(Tax::class);
    }

    /**
     * Generate a guaranteed unique, collision-proof invoice number
     */
    public static function generateUniqueInvoiceNumber(string $prefix = 'INV'): string
    {
        do {
            $number = $prefix . '-' . date('Ymd') . '-' . strtoupper(\Illuminate\Support\Str::random(6));
        } while (static::where('invoice_number', $number)->exists());

        return $number;
    }

    protected static function booted()
    {
        static::creating(function ($invoice) {
            if (empty($invoice->invoice_number)) {
                $invoice->invoice_number = static::generateUniqueInvoiceNumber();
            } else {
                // Auto-resolve collision if number already exists
                while (static::where('invoice_number', $invoice->invoice_number)->exists()) {
                    $prefix = str_starts_with($invoice->invoice_number, 'INV-INST-') ? 'INV-INST' : 'INV';
                    $invoice->invoice_number = static::generateUniqueInvoiceNumber($prefix);
                }
            }
        });

        static::deleted(function ($invoice) {
            // Tunggakan yang digabung ke invoice ini kembali menjadi invoice belum dibayar
            static::where('merged_into_invoice_id', $invoice->id)
                ->update(['status' => 'unpaid', 'merged_into_invoice_id' => null]);

            // Remove associated accrual & payment journals to prevent inflated balances
            \App\Models\Journal::where('reference', 'BILL-' . $invoice->invoice_number)->delete();
            \App\Models\Journal::where('reference', 'FEE-' . $invoice->invoice_number)->delete();
            \App\Models\Journal::whereIn('reference', [
                'PAY-' . $invoice->invoice_number,
                'REV-' . $invoice->invoice_number
            ])->delete();
            
            // Remove associated bank transaction if exists
            \App\Models\BankTransaction::where('description', 'like', '%[Pembayaran Invoice] ' . $invoice->invoice_number . '%')->get()->each->delete();
        });
    }
}
