<?php

namespace App\Models\Hr;

use App\Models\User;
use App\Traits\LogsActivity;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    use LogsActivity;

    public const EMPLOYMENT_TYPES = ['permanent' => 'Tetap', 'contract' => 'Kontrak', 'probation' => 'Percobaan', 'daily' => 'Harian lepas'];

    public const ATTENDANCE_MODES = ['office' => 'Wajib di radius kantor', 'anywhere' => 'Bebas lokasi (lapangan)'];

    public const PTKP = ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3'];

    protected $fillable = [
        'user_id', 'employee_number', 'nik', 'npwp', 'phone', 'position', 'department', 'employment_type', 'join_date', 'end_date',
        'is_active', 'work_schedule_id', 'attendance_mode', 'base_salary', 'overtime_rate', 'ptkp_status', 'bpjs_kesehatan',
        'bpjs_ketenagakerjaan', 'bpjs_wage', 'payroll_enabled', 'notes',
    ];

    protected $casts = [
        'join_date' => 'date', 'end_date' => 'date', 'is_active' => 'boolean', 'base_salary' => 'float', 'overtime_rate' => 'float',
        'bpjs_kesehatan' => 'boolean', 'bpjs_ketenagakerjaan' => 'boolean', 'bpjs_wage' => 'float', 'payroll_enabled' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function schedule()
    {
        return $this->belongsTo(WorkSchedule::class, 'work_schedule_id');
    }

    public function components()
    {
        return $this->belongsToMany(PayrollComponent::class, 'employee_components')->withPivot('amount')->withTimestamps();
    }

    /** Masih bekerja pada tanggal itu (sudah bergabung & belum berhenti). */
    public function employedOn(CarbonInterface $date): bool
    {
        return (! $this->join_date || $this->join_date->lte($date)) && (! $this->end_date || $this->end_date->gte($date));
    }

    public function activityIdentifier(): string
    {
        return $this->user?->name ?? ('#' . $this->id);
    }
}
