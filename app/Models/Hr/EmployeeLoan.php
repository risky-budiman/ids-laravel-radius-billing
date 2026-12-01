<?php

namespace App\Models\Hr;

use App\Models\BankAccount;
use App\Models\User;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class EmployeeLoan extends Model
{
    use LogsActivity;

    public const STATUS_LABELS = [
        'pending' => 'Menunggu persetujuan', 'approved' => 'Disetujui, belum dicairkan', 'active' => 'Berjalan',
        'paid_off' => 'Lunas', 'rejected' => 'Ditolak', 'canceled' => 'Dibatalkan',
    ];

    public const STATUS_TONES = [
        'pending' => 'badge-warning', 'approved' => 'badge-info', 'active' => 'badge-primary',
        'paid_off' => 'badge-success', 'rejected' => 'badge-danger', 'canceled' => 'badge-gray',
    ];

    protected $fillable = [
        'loan_number', 'user_id', 'amount', 'installment', 'requested_tenor', 'start_period', 'reason', 'status', 'is_paused',
        'requested_by', 'reviewed_by', 'reviewed_at', 'review_note', 'disbursed_at', 'disbursed_by', 'bank_account_id',
        'journal_id', 'bank_transaction_id', 'paid_off_at',
    ];

    protected $casts = [
        'amount' => 'float', 'installment' => 'float', 'is_paused' => 'boolean', 'reviewed_at' => 'datetime',
        'disbursed_at' => 'date', 'paid_off_at' => 'date', 'requested_tenor' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function payments()
    {
        return $this->hasMany(EmployeeLoanPayment::class)->orderBy('date')->orderBy('id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function paidAmount(): float
    {
        return round((float) ($this->relationLoaded('payments') ? $this->payments->sum('amount') : $this->payments()->sum('amount')), 2);
    }

    public function remaining(): float
    {
        return in_array($this->status, ['active', 'paid_off'], true) ? max(0, round($this->amount - $this->paidAmount(), 2)) : 0.0;
    }

    public function statusLabel(): string
    {
        return $this->status === 'active' && $this->is_paused ? 'Berjalan (potongan ditunda)' : (self::STATUS_LABELS[$this->status] ?? $this->status);
    }

    public function activityIdentifier(): string
    {
        return $this->loan_number . ' · ' . ($this->user?->name ?? '#' . $this->user_id) . ' · Rp ' . number_format($this->amount, 0, ',', '.');
    }
}
