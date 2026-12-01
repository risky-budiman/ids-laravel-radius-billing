<?php

namespace App\Models\Hr;

use Illuminate\Database\Eloquent\Model;

class PayslipItem extends Model
{
    protected $fillable = ['payslip_id', 'type', 'code', 'label', 'amount', 'is_taxable', 'is_manual', 'sort'];

    protected $casts = ['amount' => 'float', 'is_taxable' => 'boolean', 'is_manual' => 'boolean'];

    public function payslip()
    {
        return $this->belongsTo(Payslip::class);
    }
}
