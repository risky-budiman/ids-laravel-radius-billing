<?php

namespace App\Models\Hr;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class LeaveType extends Model
{
    use LogsActivity;

    public const ATTENDANCE_STATUSES = ['leave' => 'Cuti', 'sick' => 'Sakit', 'permit' => 'Izin', 'duty' => 'Dinas luar (dihitung hadir)'];

    protected $fillable = ['name', 'code', 'attendance_status', 'is_paid', 'annual_quota', 'requires_attachment', 'is_active'];

    protected $casts = ['is_paid' => 'boolean', 'requires_attachment' => 'boolean', 'is_active' => 'boolean', 'annual_quota' => 'integer'];
}
