<?php

namespace App\Models\Hr;

use App\Models\User;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class OvertimeRequest extends Model
{
    use LogsActivity;

    protected $fillable = ['user_id', 'date', 'start_time', 'end_time', 'minutes', 'approved_minutes', 'reason', 'status', 'reviewed_by', 'reviewed_at', 'review_note', 'payslip_id'];

    protected $casts = ['date' => 'date', 'reviewed_at' => 'datetime', 'minutes' => 'integer', 'approved_minutes' => 'integer'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Menit yang dibayar: yang disetujui HR, atau yang diajukan bila HR tidak mengubahnya. */
    public function paidMinutes(): int
    {
        return (int) ($this->approved_minutes ?? $this->minutes);
    }

    public function activityIdentifier(): string
    {
        return ($this->user?->name ?? '#' . $this->user_id) . ' · lembur ' . $this->date?->format('d/m/Y') . ' (' . $this->minutes . ' menit)';
    }
}
