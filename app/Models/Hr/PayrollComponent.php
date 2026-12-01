<?php

namespace App\Models\Hr;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class PayrollComponent extends Model
{
    use LogsActivity;

    public const CALCULATIONS = ['fixed' => 'Tetap per bulan', 'per_day' => 'Per hari hadir'];

    protected $fillable = ['name', 'type', 'calculation', 'is_taxable', 'in_overtime_base', 'is_active'];

    protected $casts = ['is_taxable' => 'boolean', 'in_overtime_base' => 'boolean', 'is_active' => 'boolean'];
}
