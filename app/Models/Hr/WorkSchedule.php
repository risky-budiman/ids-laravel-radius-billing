<?php

namespace App\Models\Hr;

use App\Traits\LogsActivity;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class WorkSchedule extends Model
{
    use LogsActivity;

    public const DAY_LABELS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    protected $fillable = ['name', 'check_in', 'check_out', 'late_tolerance', 'work_days'];

    protected $casts = ['work_days' => 'array', 'late_tolerance' => 'integer'];

    public function isWorkDay(CarbonInterface $date): bool
    {
        return in_array($date->dayOfWeekIso, array_map('intval', $this->work_days ?? []), true);
    }

    public function daysLabel(): string
    {
        return collect($this->work_days ?? [])->sort()->map(fn ($d) => self::DAY_LABELS[(int) $d] ?? $d)->implode(', ');
    }
}
