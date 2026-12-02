<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pengajuan ubah/hapus transaksi Kas & Bank (fitur opsional Persetujuan kas). */
class BankTransactionChangeRequest extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';

    protected $fillable = ['bank_transaction_id', 'action', 'payload', 'snapshot', 'base_updated_at', 'reason', 'status',
        'requested_by', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected $casts = ['payload' => 'array', 'snapshot' => 'array', 'base_updated_at' => 'datetime', 'reviewed_at' => 'datetime'];

    public function transaction()
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopePending($q)
    {
        return $q->where('status', self::PENDING);
    }

    public function statusLabel(): string
    {
        return [self::PENDING => 'Menunggu', self::APPROVED => 'Disetujui', self::REJECTED => 'Ditolak', self::CANCELLED => 'Dibatalkan'][$this->status] ?? $this->status;
    }
}
