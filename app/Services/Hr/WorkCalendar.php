<?php

namespace App\Services\Hr;

use App\Models\Hr\Employee;
use App\Models\Hr\Holiday;
use App\Models\Hr\WorkSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;

/** Hari kerja karyawan: hari jadwal kerja, bukan hari libur nasional/perusahaan, dan dalam masa kerjanya. */
class WorkCalendar
{
    /** @var array<string, bool>|null */
    private ?array $holidays = null;

    public function isHoliday(CarbonInterface $date): bool
    {
        $this->holidays ??= Holiday::pluck('date')->mapWithKeys(fn ($d) => [$d->format('Y-m-d') => true])->all();

        return isset($this->holidays[$date->format('Y-m-d')]);
    }

    public function isWorkDay(?WorkSchedule $schedule, CarbonInterface $date): bool
    {
        // Tanpa jadwal: Senin–Jumat
        $isScheduled = $schedule ? $schedule->isWorkDay($date) : $date->dayOfWeekIso <= 5;

        return $isScheduled && ! $this->isHoliday($date);
    }

    /**
     * Daftar tanggal kerja (Y-m-d) dalam rentang. Bila karyawan diberikan, dibatasi masa kerjanya.
     *
     * @return array<int, string>
     */
    public function workDays(?WorkSchedule $schedule, CarbonInterface $from, CarbonInterface $to, ?Employee $employee = null): array
    {
        $days = [];
        foreach (CarbonPeriod::create($from->toDateString(), $to->toDateString()) as $d) {
            $d = CarbonImmutable::instance($d);
            if ($employee && ! $employee->employedOn($d)) {
                continue;
            }
            if ($this->isWorkDay($schedule, $d)) {
                $days[] = $d->toDateString();
            }
        }

        return $days;
    }
}
