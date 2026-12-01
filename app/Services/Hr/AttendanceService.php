<?php

namespace App\Services\Hr;

use App\Models\ActivityLog;
use App\Models\Hr\Attendance;
use App\Models\Hr\Employee;
use App\Models\Hr\LeaveRequest;
use App\Models\Hr\OfficeLocation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Absen masuk/pulang dari aplikasi & web (jam server, lokasi GPS, radius kantor, foto selfie), koreksi manual HR,
 * dan penandaan Alpa otomatis. Foto disimpan di disk privat dan hanya bisa dibuka pemiliknya & HR.
 */
class AttendanceService
{
    /** Akurasi GPS terburuk yang masih diterima (meter). */
    public const MAX_ACCURACY = 300;

    public function __construct(private WorkCalendar $calendar)
    {
    }

    public function employeeOf(User $user): Employee
    {
        $employee = $user->employee;
        if (! $employee || ! $employee->is_active) {
            throw new HrException('Data kepegawaian Anda belum diatur atau nonaktif. Hubungi HR.');
        }

        return $employee;
    }

    public function today(User $user): ?Attendance
    {
        return Attendance::where('user_id', $user->id)->whereDate('date', now()->toDateString())->first();
    }

    /**
     * Absensi yang masih menunggu absen pulang: hari ini, atau — untuk jadwal shift malam (jam pulang lebih awal dari
     * jam masuk, mis. 22:00–06:00) — absen masuk kemarin yang belum ditutup, paling lama 20 jam lalu.
     */
    public function openShift(User $user): ?Attendance
    {
        $today = $this->today($user);
        if ($today?->check_in_at) {
            return $today->check_out_at ? null : $today;
        }
        if (! $this->isOvernight($user->employee?->schedule)) {
            return null;
        }
        $yesterday = Attendance::where('user_id', $user->id)->whereDate('date', now()->subDay()->toDateString())
            ->whereNotNull('check_in_at')->whereNull('check_out_at')->first();

        return $yesterday && $yesterday->check_in_at->gt(now()->subHours(20)) ? $yesterday : null;
    }

    /** Shift malam: jam pulang ≤ jam masuk (pulang keesokan harinya). */
    public function isOvernight(?\App\Models\Hr\WorkSchedule $schedule): bool
    {
        return $schedule !== null && substr((string) $schedule->check_out, 0, 5) <= substr((string) $schedule->check_in, 0, 5);
    }

    /** Batas jam pulang terjadwal untuk absensi tanggal $date (hari berikutnya bila shift malam). */
    private function scheduledEnd(\App\Models\Hr\WorkSchedule $schedule, CarbonImmutable $date): CarbonImmutable
    {
        $end = CarbonImmutable::parse($date->toDateString() . ' ' . $schedule->check_out);

        return $this->isOvernight($schedule) ? $end->addDay() : $end;
    }

    /**
     * @param  array{lat: float|string|null, lng: float|string|null, accuracy?: int|float|string|null, mocked?: bool|string|null}  $loc
     */
    public function checkIn(User $user, array $loc, UploadedFile|string|null $photo, string $source): Attendance
    {
        $employee = $this->employeeOf($user);
        $now = CarbonImmutable::now();
        [$lat, $lng, $accuracy] = $this->validLocation($loc);
        [$office, $distance] = $this->checkGeofence($employee, $lat, $lng);
        $this->requirePhoto($photo);

        return DB::transaction(function () use ($user, $employee, $now, $lat, $lng, $accuracy, $office, $distance, $photo, $source) {
            $row = Attendance::where('user_id', $user->id)->whereDate('date', $now->toDateString())->lockForUpdate()->first();
            if ($row?->check_in_at) {
                throw new HrException('Anda sudah absen masuk hari ini pukul ' . $row->check_in_at->format('H:i') . '.');
            }
            if (! $row && $this->openShift($user)) {
                throw new HrException('Shift malam Anda sejak kemarin belum ditutup. Absen pulang dulu.');
            }
            if ($row && ! in_array($row->status, ['absent', 'duty'], true)) {
                throw new HrException('Hari ini Anda tercatat ' . $row->statusLabel() . '. Absen tidak diperlukan.');
            }

            $schedule = $employee->schedule;
            $late = 0;
            if ($schedule && $this->calendar->isWorkDay($schedule, $now)) {
                $start = CarbonImmutable::parse($now->toDateString() . ' ' . $schedule->check_in);
                $diff = (int) floor($start->diffInMinutes($now, false));
                $late = $diff > (int) $schedule->late_tolerance ? $diff : 0;
            }

            $row ??= new Attendance(['user_id' => $user->id, 'date' => $now->toDateString()]);
            $row->fill([
                'status' => $row->status === 'duty' ? 'duty' : 'present',
                'check_in_at' => $now, 'check_in_lat' => $lat, 'check_in_lng' => $lng, 'check_in_accuracy' => $accuracy,
                'check_in_distance' => $distance, 'office_location_id' => $office?->id, 'source' => $source, 'late_minutes' => $late,
                'check_in_photo' => $this->storePhoto($photo, $user, $now, 'in'),
            ])->save();

            return $row;
        });
    }

    public function checkOut(User $user, array $loc, UploadedFile|string|null $photo, string $source): Attendance
    {
        $employee = $this->employeeOf($user);
        $now = CarbonImmutable::now();
        [$lat, $lng] = $this->validLocation($loc);
        $this->checkGeofence($employee, $lat, $lng);
        $this->requirePhoto($photo);

        $row = $this->openShift($user);
        if (! $row) {
            $today = $this->today($user);
            throw new HrException($today?->check_out_at
                ? 'Anda sudah absen pulang pukul ' . $today->check_out_at->format('H:i') . '.'
                : 'Anda belum absen masuk hari ini.');
        }

        $early = 0;
        $schedule = $employee->schedule;
        $shiftDate = $row->date->toImmutable();
        if ($schedule && $this->calendar->isWorkDay($schedule, $shiftDate)) {
            $end = $this->scheduledEnd($schedule, $shiftDate);
            $early = $now->lt($end) ? (int) ceil($now->diffInMinutes($end)) : 0;
        }
        $row->update([
            'check_out_at' => $now, 'check_out_lat' => $lat, 'check_out_lng' => $lng, 'early_minutes' => $early,
            'check_out_photo' => $this->storePhoto($photo, $user, $now, 'out'),
        ]);

        return $row;
    }

    /** Koreksi / input manual oleh HR (status, jam masuk & pulang, catatan). Dicatat di Log Aktivitas. */
    public function saveManual(User $editor, User $user, string $date, array $data): Attendance
    {
        $date = CarbonImmutable::parse($date)->startOfDay();
        $employee = $user->employee;
        $row = Attendance::where('user_id', $user->id)->whereDate('date', $date->toDateString())->first()
            ?? new Attendance(['user_id' => $user->id, 'date' => $date->toDateString()]);
        $old = $row->exists ? $row->only(['status', 'check_in_at', 'check_out_at', 'note']) : null;

        $in = ! empty($data['check_in']) ? CarbonImmutable::parse($date->toDateString() . ' ' . $data['check_in']) : null;
        $out = ! empty($data['check_out']) ? CarbonImmutable::parse($date->toDateString() . ' ' . $data['check_out']) : null;
        $schedule = $employee?->schedule;
        if ($in && $out && $out->lte($in)) {
            if (! $this->isOvernight($schedule)) {
                throw new HrException('Jam pulang tidak boleh lebih awal dari jam masuk.');
            }
            $out = $out->addDay();   // shift malam: pulang keesokan harinya
        }
        $status = $data['status'];
        $late = $early = 0;
        if (in_array($status, ['present', 'duty'], true) && $schedule && $this->calendar->isWorkDay($schedule, $date)) {
            if ($in) {
                $diff = (int) floor(CarbonImmutable::parse($date->toDateString() . ' ' . $schedule->check_in)->diffInMinutes($in, false));
                $late = $diff > (int) $schedule->late_tolerance ? $diff : 0;
            }
            if ($out) {
                $end = $this->scheduledEnd($schedule, $date);
                $early = $out->lt($end) ? (int) ceil($out->diffInMinutes($end)) : 0;
            }
        }
        $row->fill([
            'status' => $status,
            'check_in_at' => in_array($status, ['present', 'duty'], true) ? $in : null,
            'check_out_at' => in_array($status, ['present', 'duty'], true) ? $out : null,
            'late_minutes' => $late, 'early_minutes' => $early, 'note' => $data['note'] ?? null,
            'edited_by' => $editor->id, 'source' => $row->exists ? $row->source : 'manual',
        ])->save();

        ActivityLog::log('attendance_manual', ($old ? 'Mengoreksi' : 'Mengisi') . " absensi {$user->name} " . $date->format('d/m/Y')
            . ': ' . $row->statusLabel() . ($in ? ' ' . $in->format('H:i') : '') . ($out ? '–' . $out->format('H:i') : '')
            . (! empty($data['note']) ? ' · ' . $data['note'] : ''), $user, ['old' => $old]);

        return $row;
    }

    /**
     * Tandai Alpa untuk karyawan aktif yang tidak absen & tidak cuti pada hari kerjanya.
     *
     * @return int jumlah baris Alpa yang dibuat
     */
    public function markAbsent(CarbonImmutable $date): int
    {
        $count = 0;
        Employee::with('schedule', 'user')->where('is_active', true)->get()
            ->each(function (Employee $e) use ($date, &$count) {
                if (! $e->user?->is_active || ! $e->employedOn($date) || ! $this->calendar->isWorkDay($e->schedule, $date)) {
                    return;
                }
                $exists = Attendance::where('user_id', $e->user_id)->whereDate('date', $date->toDateString())->exists();
                $onLeave = LeaveRequest::where('user_id', $e->user_id)->where('status', 'approved')
                    ->whereDate('start_date', '<=', $date->toDateString())->whereDate('end_date', '>=', $date->toDateString())->exists();
                if (! $exists && ! $onLeave) {
                    Attendance::create(['user_id' => $e->user_id, 'date' => $date->toDateString(), 'status' => 'absent', 'source' => 'system',
                        'note' => 'Otomatis: tidak ada absen masuk']);
                    $count++;
                }
            });

        return $count;
    }

    // ------------------------------------------------------------------

    private function validLocation(array $loc): array
    {
        $lat = isset($loc['lat']) && $loc['lat'] !== '' ? (float) $loc['lat'] : null;
        $lng = isset($loc['lng']) && $loc['lng'] !== '' ? (float) $loc['lng'] : null;
        if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) {
            throw new HrException('Lokasi tidak terbaca. Aktifkan GPS / izin lokasi lalu coba lagi.');
        }
        if (filter_var($loc['mocked'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new HrException('Terdeteksi lokasi palsu (mock location). Matikan aplikasi pengubah lokasi lalu coba lagi.');
        }
        $accuracy = isset($loc['accuracy']) && $loc['accuracy'] !== '' ? (int) round((float) $loc['accuracy']) : null;
        if ($accuracy !== null && $accuracy > self::MAX_ACCURACY) {
            throw new HrException("Akurasi GPS terlalu rendah (±{$accuracy} m). Pindah ke tempat terbuka lalu coba lagi.");
        }

        return [$lat, $lng, $accuracy];
    }

    /** @return array{0: ?OfficeLocation, 1: ?int} kantor terdekat & jaraknya */
    private function checkGeofence(Employee $employee, float $lat, float $lng): array
    {
        $offices = OfficeLocation::where('is_active', true)->get();
        if ($offices->isEmpty()) {
            return [null, null];
        }
        $nearest = $offices->map(fn ($o) => [$o, $o->distanceTo($lat, $lng)])->sortBy(1)->first();
        [$office, $distance] = $nearest;
        if ($employee->attendance_mode === 'office' && $distance > $office->radius) {
            throw new HrException("Anda berada ±{$distance} m dari {$office->name} (batas {$office->radius} m). Absen harus dilakukan di kantor.");
        }

        return [$distance <= $office->radius ? $office : null, $distance];
    }

    private function requirePhoto(UploadedFile|string|null $photo): void
    {
        if (HrSettings::bool('hr_selfie_required') && ! $photo) {
            throw new HrException('Foto selfie wajib diambil saat absen.');
        }
    }

    private function storePhoto(UploadedFile|string|null $photo, User $user, CarbonImmutable $at, string $kind): ?string
    {
        if (! $photo) {
            return null;
        }
        $path = 'attendance/' . $at->format('Y/m') . "/{$user->id}-" . $at->format('Ymd-His') . "-{$kind}.jpg";
        if ($photo instanceof UploadedFile) {
            Storage::disk('local')->putFileAs(dirname($path), $photo, basename($path));

            return $path;
        }
        // data URL dari kamera browser: data:image/jpeg;base64,....
        if (! preg_match('#^data:image/(jpe?g|png|webp);base64,#', $photo)) {
            throw new HrException('Format foto tidak dikenali.');
        }
        $bin = base64_decode(substr($photo, strpos($photo, ',') + 1), true);
        if ($bin === false || strlen($bin) > 4 * 1024 * 1024 || @getimagesizefromstring($bin) === false) {
            throw new HrException('Foto tidak valid atau lebih dari 4 MB.');
        }
        Storage::disk('local')->put($path, $bin);

        return $path;
    }
}
