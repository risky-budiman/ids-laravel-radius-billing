<?php

namespace App\Models\Hr;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class Attendance extends Model
{
    public const STATUS_LABELS = [
        'present' => 'Hadir', 'leave' => 'Cuti', 'sick' => 'Sakit', 'permit' => 'Izin', 'duty' => 'Dinas luar', 'absent' => 'Alpa', 'off' => 'Libur',
    ];

    public const STATUS_TONES = [
        'present' => 'badge-success', 'leave' => 'badge-info', 'sick' => 'badge-warning', 'permit' => 'badge-warning',
        'duty' => 'badge-primary', 'absent' => 'badge-danger', 'off' => 'badge-gray',
    ];

    protected $fillable = [
        'user_id', 'date', 'status', 'check_in_at', 'check_out_at', 'check_in_lat', 'check_in_lng', 'check_out_lat', 'check_out_lng',
        'check_in_accuracy', 'check_in_distance', 'office_location_id', 'check_in_photo', 'check_out_photo', 'source', 'late_minutes',
        'early_minutes', 'leave_request_id', 'note', 'edited_by',
    ];

    protected $casts = [
        'date' => 'date', 'check_in_at' => 'datetime', 'check_out_at' => 'datetime', 'late_minutes' => 'integer', 'early_minutes' => 'integer',
        'check_in_lat' => 'float', 'check_in_lng' => 'float', 'check_out_lat' => 'float', 'check_out_lng' => 'float',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function office()
    {
        return $this->belongsTo(OfficeLocation::class, 'office_location_id');
    }

    public function leaveRequest()
    {
        return $this->belongsTo(LeaveRequest::class);
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }
}
