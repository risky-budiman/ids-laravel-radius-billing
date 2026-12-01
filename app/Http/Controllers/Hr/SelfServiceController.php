<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Hr\Attendance;
use App\Models\Hr\LeaveRequest;
use App\Models\Hr\LeaveType;
use App\Models\Hr\OfficeLocation;
use App\Models\Hr\OvertimeRequest;
use App\Models\Hr\Payslip;
use App\Services\Hr\AttendanceService;
use App\Services\Hr\HrException;
use App\Services\Hr\HrSettings;
use App\Services\Hr\LeaveService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Halaman karyawan sendiri: absen masuk/pulang, riwayat absensi, cuti/izin, lembur dan slip gaji. */
class SelfServiceController extends Controller
{
    use NormalizesTimes;

    public function attendance(Request $request, AttendanceService $service)
    {
        $user = $request->user();
        $month = $this->month($request);
        $rows = Attendance::where('user_id', $user->id)->whereDate('date', '>=', $month->toDateString())
            ->whereDate('date', '<=', $month->endOfMonth()->toDateString())->orderByDesc('date')->get();

        return view('hr.self.attendance', [
            'employee' => $user->employee?->load('schedule'),
            'today' => $service->today($user),
            'open' => $service->openShift($user),
            'rows' => $rows,
            'month' => $month,
            'offices' => OfficeLocation::where('is_active', true)->get(),
            'selfieRequired' => HrSettings::bool('hr_selfie_required'),
        ]);
    }

    public function checkIn(Request $request, AttendanceService $service)
    {
        return $this->punch($request, fn ($loc, $photo) => $service->checkIn($request->user(), $loc, $photo, 'web'), 'Absen masuk tercatat pukul ');
    }

    public function checkOut(Request $request, AttendanceService $service)
    {
        return $this->punch($request, fn ($loc, $photo) => $service->checkOut($request->user(), $loc, $photo, 'web'), 'Absen pulang tercatat pukul ');
    }

    private function punch(Request $request, callable $action, string $message)
    {
        $request->validate(['lat' => 'nullable|numeric', 'lng' => 'nullable|numeric', 'accuracy' => 'nullable|numeric', 'photo' => 'nullable|string|max:6000000']);
        try {
            $row = $action($request->only(['lat', 'lng', 'accuracy']), $request->input('photo') ?: null);
        } catch (HrException $e) {
            return back()->with('error', $e->getMessage());
        }
        $time = ($row->check_out_at ?? $row->check_in_at)->format('H:i');

        return back()->with('success', $message . $time . ($row->late_minutes && ! $row->check_out_at ? " (terlambat {$row->late_minutes} menit)" : '') . '.');
    }

    public function leaves(Request $request, LeaveService $service)
    {
        $user = $request->user();
        $types = LeaveType::where('is_active', true)->orderBy('id')->get();

        return view('hr.self.leaves', [
            'employee' => $user->employee,
            'types' => $types,
            'quotas' => $types->mapWithKeys(fn ($t) => [$t->id => $service->remainingQuota($user, $t, now()->year)]),
            'requests' => LeaveRequest::with('type', 'reviewer')->where('user_id', $user->id)->latest()->paginate(20),
        ]);
    }

    public function storeLeave(Request $request, LeaveService $service)
    {
        $data = $request->validate([
            'leave_type_id' => 'required|integer', 'start_date' => 'required|date', 'end_date' => 'nullable|date',
            'reason' => 'required|string|max:1000', 'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);
        try {
            $req = $service->submit($request->user(), $data, $request->file('attachment'));
        } catch (HrException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', "Pengajuan {$req->type->name} ({$req->days} hari kerja) terkirim dan menunggu persetujuan HR.");
    }

    public function cancelLeave(Request $request, LeaveRequest $leave, LeaveService $service)
    {
        abort_unless($leave->user_id === $request->user()->id, 403);
        try {
            $service->cancel($request->user(), $leave);
        } catch (HrException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan dibatalkan.');
    }

    public function overtime(Request $request)
    {
        return view('hr.self.overtime', [
            'employee' => $request->user()->employee,
            'requests' => OvertimeRequest::with('reviewer')->where('user_id', $request->user()->id)->latest('date')->latest('id')->paginate(20),
        ]);
    }

    public function storeOvertime(Request $request, LeaveService $service)
    {
        $this->normalizeTimes($request, ['start_time', 'end_time']);
        $data = $request->validate([
            'date' => 'required|date', 'start_time' => 'required|date_format:H:i', 'end_time' => 'required|date_format:H:i', 'reason' => 'required|string|max:1000',
        ], $this->timeMessages(), $this->timeAttributes());
        try {
            $service->submitOvertime($request->user(), $data);
        } catch (HrException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan lembur terkirim dan menunggu persetujuan HR.');
    }

    public function cancelOvertime(Request $request, OvertimeRequest $overtime, LeaveService $service)
    {
        abort_unless($overtime->user_id === $request->user()->id, 403);
        try {
            $service->cancelOvertime($request->user(), $overtime);
        } catch (HrException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan lembur dibatalkan.');
    }

    public function loans(Request $request, \App\Services\Hr\LoanService $service)
    {
        $loans = \App\Models\Hr\EmployeeLoan::with('payments')->where('user_id', $request->user()->id)->latest()->get();

        return view('hr.self.loans', [
            'employee' => $request->user()->employee,
            'loans' => $loans,
            'schedules' => $loans->mapWithKeys(fn ($l) => [$l->id => $service->schedule($l)]),
            'maxTenor' => \App\Services\Hr\LoanService::MAX_TENOR,
        ]);
    }

    public function storeLoan(Request $request, \App\Services\Hr\LoanService $service)
    {
        $data = $request->validate(['amount' => 'required|numeric|min:10000', 'tenor' => 'required|integer|min:1|max:' . \App\Services\Hr\LoanService::MAX_TENOR,
            'reason' => 'required|string|max:1000']);
        try {
            $loan = $service->request($request->user(), (float) $data['amount'], (int) $data['tenor'], $data['reason']);
        } catch (HrException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', "Pengajuan pinjaman {$loan->loan_number} terkirim, menunggu persetujuan HR.");
    }

    public function cancelLoan(Request $request, \App\Models\Hr\EmployeeLoan $loan, \App\Services\Hr\LoanService $service)
    {
        abort_unless($loan->user_id === $request->user()->id, 403);
        try {
            $service->cancel($request->user(), $loan);
        } catch (HrException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan pinjaman dibatalkan.');
    }

    public function payslips(Request $request)
    {
        return view('hr.self.payslips', [
            'payslips' => Payslip::with('run')->where('user_id', $request->user()->id)
                ->whereHas('run', fn ($q) => $q->whereIn('status', ['approved', 'paid']))
                ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
                ->orderByDesc('payroll_runs.period')->select('payslips.*')->paginate(24),
        ]);
    }

    /** Slip gaji siap cetak: pemiliknya (setelah disetujui) atau HR. */
    public function showPayslip(Request $request, Payslip $payslip)
    {
        $user = $request->user();
        $payslip->load('run', 'items', 'employee');
        $isOwner = $payslip->user_id === $user->id && in_array($payslip->run->status, ['approved', 'paid'], true);
        abort_unless($isOwner || \App\Support\RouteAccess::allows($user, 'hr.payroll.index'), 403);

        return view('hr.payslip', ['slip' => $payslip, 'company' => get_setting('company_name', config('app.name'))]);
    }

    /** Foto absen & lampiran cuti disimpan privat: hanya pemilik dan HR yang bisa membuka. */
    public function attendancePhoto(Request $request, Attendance $attendance, string $kind)
    {
        $this->authorizeFile($request, $attendance->user_id);
        $path = $kind === 'out' ? $attendance->check_out_photo : $attendance->check_in_photo;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    public function leaveAttachment(Request $request, LeaveRequest $leave)
    {
        $this->authorizeFile($request, $leave->user_id);
        abort_unless($leave->attachment && Storage::disk('local')->exists($leave->attachment), 404);

        return Storage::disk('local')->response($leave->attachment);
    }

    private function authorizeFile(Request $request, int $ownerId): void
    {
        $user = $request->user();
        abort_unless($user->id === $ownerId || \App\Support\RouteAccess::allows($user, 'hr.attendance.index'), 403);
    }

    private function month(Request $request): CarbonImmutable
    {
        try {
            return $request->filled('month') ? CarbonImmutable::createFromFormat('Y-m-d', $request->get('month') . '-01')->startOfDay() : now()->toImmutable()->startOfMonth();
        } catch (\Throwable) {
            return now()->toImmutable()->startOfMonth();
        }
    }
}
