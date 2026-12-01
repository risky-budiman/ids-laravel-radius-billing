<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Buku besar payment gateway: pembayaran masuk, biaya, penarikan ke bank, penyesuaian saldo. */
class GatewayTransaction extends Model
{
    public const TYPE_LABELS = [
        'payment' => 'Pembayaran masuk', 'fee' => 'Biaya transaksi', 'withdrawal' => 'Tarik ke bank',
        'withdrawal_fee' => 'Biaya tarik saldo', 'adjustment' => 'Penyesuaian saldo', 'fee_adjustment' => 'Koreksi biaya (laporan payout)',
    ];

    protected $fillable = [
        'provider', 'type', 'external_id', 'invoice_id', 'payment_method', 'amount', 'fee_source', 'bank_transaction_id',
        'bank_mutation_id', 'payout_id', 'note', 'occurred_at', 'created_by',
    ];

    protected $casts = ['amount' => 'float', 'occurred_at' => 'datetime'];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function bankTransaction()
    {
        return $this->belongsTo(BankTransaction::class);
    }
}
