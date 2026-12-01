<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Hr\Attendance;
use App\Models\Hr\Employee;
use App\Models\User;
use App\Services\Hr\AttendanceService;
use App\Services\Hr\HrException;
use App\Services\Hr\WorkCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Rekap absensi untuk HR: harian (siapa hadir/terlambat/belum absen) dan bulanan per karyawan + koreksi manual. */
class AttendanceController extends Controller
{
    use NormalizesTimes;

    public function index(Request $request, WorkCalendar $calendar)
    {
        $view = $request->get('view') === 'month' ? 'month' : 'day';
        $employees = Employee::with('user', 'schedule')->where('is_active', true)->get()
            ->filter(fn ($e) => $e->user?->is_active)->sortBy(fn ($e) => $e->user->name)->values();

        if ($view === 'day') {
            try {
                $date = CarbonImmutable::parse($request->get('date', now()->toDateString()))->startOfDay();
            } catch (\Throwable) {
                $date = CarbonImmutable::today();
            }
            $rows = Attendance::with('office')->whereDate('date', $date->toDateString())->get()->keyBy('user_id');

            return view('hr.attendance.day', [
                'date' => $date, 'employees' => $employees, 'rows' => $rows, 'calendar' => $calendar,
                'isHoliday' => $calendar->isHoliday($date),
            ]);
        }

        try {
            $month = CarbonImmutable::createFromFormat('Y-m-d', $request->get('month', now()->format('Y-m')) . '-01')->startOfDay();
        } catch (\Throwable) {
            $month = CarbonImmutable::today()->startOfMonth();
        }
        $rows = Attendance::whereDate('date', '>=', $month->toDateString())->whereDate('date', '<=', $month->endOfMonth()->toDateString())->get()->groupBy('user_id');
        $recap = $employees->map(function (Employee $e) use ($rows, $calendar, $month) {
            $r = $rows[$e->user_id] ?? collect();
            $upTo = $month->endOfMonth()->min(CarbonImmutable::today());

            return [
                'employee' => $e,
                'work_days' => $upTo->gte($month) ? count($calendar->workDays($e->schedule, $month, $upTo, $e)) : 0,
                'present' => $r->whereIn('status', ['present', 'duty'])->count(),
                'late' => $r->where('late_minutes', '>', 0)->count(),
                'late_minutes' => $r->sum('late_minutes'),
                'leave' => $r->whereIn('status', ['leave', 'sick', 'permit'])->count(),
                'absent' => $r->where('status', 'absent')->count(),
                'no_checkout' => $r->whereNotNull('check_in_at')->whereNull('check_out_at')->filter(fn ($x) => $x->date->lt(CarbonImmutable::today()))->count(),
            ];
        });

        if ($request->get('export') === 'csv') {
            return response()->streamDownload(function () use ($recap) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Nama', 'No. Karyawan', 'Jabatan', 'Hari kerja', 'Hadir', 'Terlambat (kali)', 'Terlambat (menit)', 'Cuti/Izin/Sakit', 'Alpa', 'Tanpa absen pulang']);
                foreach ($recap as $r) {
                    fputcsv($out, [$r['employee']->user->name, $r['employee']->employee_number, $r['employee']->position, $r['work_days'], $r['present'],
                        $r['late'], $r['late_minutes'], $r['leave'], $r['absent'], $r['no_checkout']]);
                }
                fclose($out);
            }, 'rekap-absensi-' . $month->format('Y-m') . '.csv', ['Content-Type' => 'text/csv']);
        }

        return view('hr.attendance.month', ['month' => $month, 'recap' => $recap]);
    }

    /** Riwayat absensi satu karyawan dalam sebulan. */
    public function show(Request $request, User $user)
    {
        try {
            $month = CarbonImmutable::createFromFormat('Y-m-d', $request->get('month', now()->format('Y-m')) . '-01')->startOfDay();
        } catch (\Throwable) {
            $month = CarbonImmutable::today()->startOfMonth();
        }
        $rows = Attendance::with('office', 'editor', 'leaveRequest.type')->where('user_id', $user->id)
            ->whereDate('date', '>=', $month->toDateString())->whereDate('date', '<=', $month->endOfMonth()->toDateString())->orderBy('date')->get();

        return view('hr.attendance.show', ['user' => $user->load('employee.schedule'), 'month' => $month, 'rows' => $rows]);
    }

    public function save(Request $request, AttendanceService $service)
    {
        $this->normalizeTimes($request, ['check_in', 'check_out']);
        $data = $request->validate([
            'user_id' => 'required|exists:users,id', 'date' => 'required|date|before_or_equal:today',
            'status' => ['required', Rule::in(array_keys(Attendance::STATUS_LABELS))],
            'check_in' => 'nullable|date_format:H:i', 'check_out' => 'nullable|date_format:H:i', 'note' => 'required|string|max:500',
        ], $this->timeMessages(), $this->timeAttributes());
        try {
            $service->saveManual($request->user(), User::findOrFail($data['user_id']), $data['date'], $data);
        } catch (HrException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Absensi disimpan.');
    }
}
