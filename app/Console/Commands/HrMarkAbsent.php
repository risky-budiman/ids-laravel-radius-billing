<?php

namespace App\Console\Commands;

use App\Services\Hr\AttendanceService;
use App\Services\Hr\HrSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Dijadwalkan 23:55: karyawan aktif yang tidak absen & tidak cuti pada hari kerjanya ditandai Alpa. */
class HrMarkAbsent extends Command
{
    protected $signature = 'hr:mark-absent {--date= : Tanggal (Y-m-d), bawaan hari ini} {--force : Jalankan walau "Alpa otomatis" dimatikan}';

    protected $description = 'Tandai Alpa untuk karyawan yang tidak absen di hari kerjanya';

    public function handle(AttendanceService $service): int
    {
        if (! HrSettings::bool('hr_auto_absent') && ! $this->option('force')) {
            $this->info('Alpa otomatis dimatikan di Pengaturan HR.');

            return self::SUCCESS;
        }
        $date = $this->option('date') ? CarbonImmutable::parse($this->option('date'))->startOfDay() : CarbonImmutable::today();
        if ($date->gt(CarbonImmutable::today())) {
            $this->error('Tanggal belum berjalan.');

            return self::FAILURE;
        }
        $n = $service->markAbsent($date);
        $this->info("{$n} karyawan ditandai Alpa untuk " . $date->toDateString() . '.');

        return self::SUCCESS;
    }
}
