<?php

namespace App\Models\Hr;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class Payslip extends Model
{
    protected $fillable = [
        'payroll_run_id', 'user_id', 'employee_id', 'employee_name', 'position', 'ptkp_status', 'base_salary', 'total_earnings',
        'total_deductions', 'tax_gross', 'pph21', 'company_contributions', 'commission', 'net_pay', 'summary',
    ];

    protected $casts = [
        'summary' => 'array', 'base_salary' => 'float', 'total_earnings' => 'float', 'total_deductions' => 'float', 'tax_gross' => 'float',
        'pph21' => 'float', 'company_contributions' => 'float', 'commission' => 'float', 'net_pay' => 'float',
    ];

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function items()
    {
        return $this->hasMany(PayslipItem::class)->orderBy('sort')->orderBy('id');
    }
}
