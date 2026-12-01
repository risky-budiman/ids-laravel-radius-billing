<?php

namespace App\Models\Hr;

use App\Models\BankAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class EmployeeLoanPayment extends Model
{
    public const METHODS = ['payroll' => 'Potong gaji', 'cash' => 'Tunai / transfer'];

    protected $fillable = [
        'employee_loan_id', 'date', 'amount', 'method', 'period', 'payslip_id', 'payroll_run_id', 'bank_account_id',
        'journal_id', 'bank_transaction_id', 'note', 'created_by',
    ];

    protected $casts = ['date' => 'date', 'amount' => 'float'];

    public function loan()
    {
        return $this->belongsTo(EmployeeLoan::class, 'employee_loan_id');
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
