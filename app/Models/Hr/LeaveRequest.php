<?php

namespace App\Models\Hr;

use App\Models\User;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class LeaveRequest extends Model
{
    use LogsActivity;

    public const STATUS_LABELS = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'canceled' => 'Dibatalkan'];

    public const STATUS_TONES = ['pending' => 'badge-warning', 'approved' => 'badge-success', 'rejected' => 'badge-danger', 'canceled' => 'badge-gray'];

    protected $fillable = ['user_id', 'leave_type_id', 'start_date', 'end_date', 'days', 'reason', 'attachment', 'status', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'reviewed_at' => 'datetime', 'days' => 'integer'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function type()
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function periodLabel(): string
    {
        $s = $this->start_date->locale('id')->translatedFormat('d M Y');

        return $this->end_date->eq($this->start_date) ? $s : $s . ' – ' . $this->end_date->locale('id')->translatedFormat('d M Y');
    }

    public function activityIdentifier(): string
    {
        return ($this->user?->name ?? '#' . $this->user_id) . ' · ' . ($this->type?->name ?? '') . ' ' . $this->start_date?->format('d/m/Y')
            . ($this->end_date && ! $this->end_date->eq($this->start_date) ? '–' . $this->end_date->format('d/m/Y') : '');
    }
}
