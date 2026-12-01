<?php

namespace App\Models\Hr;

use App\Models\BankAccount;
use App\Models\User;
use App\Traits\LogsActivity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class PayrollRun extends Model
{
    use LogsActivity;

    public const STATUS_LABELS = ['draft' => 'Draf', 'approved' => 'Disetujui', 'paid' => 'Dibayar'];

    public const STATUS_TONES = ['draft' => 'badge-gray', 'approved' => 'badge-warning', 'paid' => 'badge-success'];

    protected $fillable = [
        'period', 'status', 'total_gross', 'total_net', 'total_company_cost', 'created_by', 'approved_by', 'approved_at', 'paid_by', 'paid_at',
        'bank_account_id', 'accrual_journal_id', 'payment_journal_id', 'bank_transaction_id', 'notes',
    ];

    protected $casts = ['approved_at' => 'datetime', 'paid_at' => 'date', 'total_gross' => 'float', 'total_net' => 'float', 'total_company_cost' => 'float'];

    public function payslips()
    {
        return $this->hasMany(Payslip::class);
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function month(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $this->period . '-01')->startOfDay();
    }

    public function label(): string
    {
        return $this->month()->locale('id')->translatedFormat('F Y');
    }

    public function activityIdentifier(): string
    {
        return 'Gaji ' . $this->label();
    }
}
