<?php

namespace App\Http\Controllers\Api\v1\Admin;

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
use App\Support\RouteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Kepegawaian untuk aplikasi Admin Portal: absen masuk/pulang (GPS + selfie), riwayat, cuti/izin, lembur, slip gaji,
 * dan persetujuan untuk HR. Aturan sama persis dengan halaman web (layanan App\Services\Hr\*).
 */
class HrController extends Controller
{
    use \App\Http\Controllers\Hr\NormalizesTimes;

    /** Ringkasan untuk layar utama absensi aplikasi. */
    public function me(Request $request, AttendanceService $attendance, LeaveService $leaves): JsonResponse
    {
        $user = $request->user();
        $e = $user->employee?->load('schedule');
        $today = $attendance->today($user);
        $open = $attendance->openShift($user);
        $types = LeaveType::where('is_active', true)->orderBy('id')->get();

        return response()->json(['data' => [
            'employee' => $e ? [
                'number' => $e->employee_number, 'position' => $e->position, 'department' => $e->department, 'is_active' => $e->is_active,
                'attendance_mode' => $e->attendance_mode,
                'schedule' => $e->schedule ? ['name' => $e->schedule->name, 'check_in' => substr($e->schedule->check_in, 0, 5),
                    'check_out' => substr($e->schedule->check_out, 0, 5), 'late_tolerance' => $e->schedule->late_tolerance, 'work_days' => $e->schedule->work_days] : null,
            ] : null,
            // Shift malam yang belum ditutup sejak kemarin ditampilkan sebagai "hari ini" sampai absen pulang
            'today' => ($open ?? $today) ? $this->attendanceJson($open ?? $today) : null,
            'can_check_in' => ! $open && $e && $e->is_active && ! $today?->check_in_at && (! $today || in_array($today->status, ['absent', 'duty'], true)),
            'can_check_out' => (bool) $open,
            'selfie_required' => HrSettings::bool('hr_selfie_required'),
            'offices' => OfficeLocation::where('is_active', true)->get(['id', 'name', 'latitude', 'longitude', 'radius']),
            'leave_types' => $types->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'code' => $t->code, 'is_paid' => $t->is_paid,
                'requires_attachment' => $t->requires_attachment, 'remaining_quota' => $leaves->remainingQuota($user, $t, now()->year)]),
            'is_hr' => RouteAccess::allows($user, 'hr.approvals.index'),
            'server_time' => now()->toIso8601String(),
        ]]);
    }

    public function checkIn(Request $request, AttendanceService $service): JsonResponse
    {
        return $this->punch($request, fn ($loc, $photo) => $service->checkIn($request->user(), $loc, $photo, 'app'));
    }

    public function checkOut(Request $request, AttendanceService $service): JsonResponse
    {
        return $this->punch($request, fn ($loc, $photo) => $service->checkOut($request->user(), $loc, $photo, 'app'));
    }

    private function punch(Request $request, callable $action): JsonResponse
    {
        $request->validate([
            'latitude' => 'required|numeric', 'longitude' => 'required|numeric', 'accuracy' => 'nullable|numeric', 'is_mocked' => 'nullable|boolean',
            'photo' => 'nullable|image|max:4096',
        ]);
        try {
            $row = $action(['lat' => $request->input('latitude'), 'lng' => $request->input('longitude'), 'accuracy' => $request->input('accuracy'),
                'mocked' => $request->boolean('is_mocked')], $request->file('photo'));
        } catch (HrException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Absen tercatat.', 'data' => $this->attendanceJson($row)]);
    }

    public function attendance(Request $request): JsonResponse
    {
        $month = $this->month($request);
        $rows = Attendance::with('office')->where('user_id', $request->user()->id)->whereDate('date', '>=', $month->toDateString())
            ->whereDate('date', '<=', $month->endOfMonth()->toDateString())->orderByDesc('date')->get();

        return response()->json(['data' => $rows->map(fn ($r) => $this->attendanceJson($r))]);
    }

    // ---------------------------------------------------------------- Cuti / izin

    public function leaves(Request $request): JsonResponse
    {
        $rows = LeaveRequest::with('type', 'reviewer')->where('user_id', $request->user()->id)->latest()->paginate(20);

        return response()->json(['data' => collect($rows->items())->map(fn ($r) => $this->leaveJson($r)), 'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
    }

    public function storeLeave(Request $request, LeaveService $service): JsonResponse
    {
        $data = $request->validate([
            'leave_type_id' => 'required|integer', 'start_date' => 'required|date', 'end_date' => 'nullable|date',
            'reason' => 'required|string|max:1000', 'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        return $this->attempt(fn () => response()->json(['message' => 'Pengajuan terkirim, menunggu persetujuan HR.',
            'data' => $this->leaveJson($service->submit($request->user(), $data, $request->file('attachment'))->load('type'))], 201));
    }

    public function cancelLeave(Request $request, LeaveRequest $leave, LeaveService $service): JsonResponse
    {
        abort_unless($leave->user_id === $request->user()->id, 403);

        return $this->attempt(fn () => response()->json(['message' => 'Pengajuan dibatalkan.', 'data' => $this->leaveJson($service->cancel($request->user(), $leave))]));
    }

    // ---------------------------------------------------------------- Lembur

    public function overtime(Request $request): JsonResponse
    {
        $rows = OvertimeRequest::where('user_id', $request->user()->id)->latest('date')->latest('id')->paginate(20);

        return response()->json(['data' => collect($rows->items())->map(fn ($r) => $this->overtimeJson($r)), 'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
    }

    public function storeOvertime(Request $request, LeaveService $service): JsonResponse
    {
        $this->normalizeTimes($request, ['start_time', 'end_time']);
        $data = $request->validate(['date' => 'required|date', 'start_time' => 'required|date_format:H:i', 'end_time' => 'required|date_format:H:i', 'reason' => 'required|string|max:1000'],
            $this->timeMessages(), $this->timeAttributes());

        return $this->attempt(fn () => response()->json(['message' => 'Pengajuan lembur terkirim.', 'data' => $this->overtimeJson($service->submitOvertime($request->user(), $data))], 201));
    }

    public function cancelOvertime(Request $request, OvertimeRequest $overtime, LeaveService $service): JsonResponse
    {
        abort_unless($overtime->user_id === $request->user()->id, 403);

        return $this->attempt(fn () => response()->json(['message' => 'Pengajuan lembur dibatalkan.', 'data' => $this->overtimeJson($service->cancelOvertime($request->user(), $overtime))]));
    }

    // ---------------------------------------------------------------- Slip gaji

    public function payslips(Request $request): JsonResponse
    {
        $rows = Payslip::with('run')->where('user_id', $request->user()->id)->whereHas('run', fn ($q) => $q->whereIn('status', ['approved', 'paid']))
            ->get()->sortByDesc(fn ($s) => $s->run->period)->values();

        return response()->json(['data' => $rows->map(fn ($s) => [
            'id' => $s->id, 'period' => $s->run->period, 'label' => $s->run->label(), 'status' => $s->run->status,
            'total_earnings' => $s->total_earnings, 'total_deductions' => $s->total_deductions, 'net_pay' => $s->net_pay,
        ])]);
    }

    public function payslip(Request $request, Payslip $payslip): JsonResponse
    {
        $payslip->load('run', 'items');
        abort_unless($payslip->user_id === $request->user()->id && in_array($payslip->run->status, ['approved', 'paid'], true), 404);

        return response()->json(['data' => [
            'id' => $payslip->id, 'period' => $payslip->run->period, 'label' => $payslip->run->label(), 'status' => $payslip->run->status,
            'paid_at' => $payslip->run->paid_at?->toDateString(), 'employee_name' => $payslip->employee_name, 'position' => $payslip->position,
            'ptkp_status' => $payslip->ptkp_status, 'summary' => $payslip->summary,
            'items' => $payslip->items->map(fn ($i) => ['type' => $i->type, 'label' => $i->label, 'amount' => $i->amount]),
            'total_earnings' => $payslip->total_earnings, 'total_deductions' => $payslip->total_deductions, 'pph21' => $payslip->pph21, 'net_pay' => $payslip->net_pay,
            'print_url' => route('my-payslips.show', $payslip),
        ]]);
    }

    // ---------------------------------------------------------------- Pinjaman

    public function loans(Request $request, \App\Services\Hr\LoanService $service): JsonResponse
    {
        $loans = \App\Models\Hr\EmployeeLoan::with('payments')->where('user_id', $request->user()->id)->latest()->get();

        return response()->json(['data' => $loans->map(fn ($l) => $this->loanJson($l, $service))]);
    }

    public function storeLoan(Request $request, \App\Services\Hr\LoanService $service): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|numeric|min:10000', 'tenor' => 'required|integer|min:1|max:' . \App\Services\Hr\LoanService::MAX_TENOR,
            'reason' => 'required|string|max:1000']);

        return $this->attempt(fn () => response()->json(['message' => 'Pengajuan pinjaman terkirim, menunggu persetujuan HR.',
            'data' => $this->loanJson($service->request($request->user(), (float) $data['amount'], (int) $data['tenor'], $data['reason']), $service)], 201));
    }

    public function cancelLoan(Request $request, \App\Models\Hr\EmployeeLoan $loan, \App\Services\Hr\LoanService $service): JsonResponse
    {
        abort_unless($loan->user_id === $request->user()->id, 403);

        return $this->attempt(fn () => response()->json(['message' => 'Pengajuan pinjaman dibatalkan.', 'data' => $this->loanJson($service->cancel($request->user(), $loan), $service)]));
    }

    /** HR: setujui dengan nominal/cicilan/bulan mulai (bawaan = yang diajukan, mulai bulan ini) atau tolak. */
    public function decideLoan(Request $request, \App\Models\Hr\EmployeeLoan $loan, \App\Services\Hr\LoanService $service): JsonResponse
    {
        abort_unless(RouteAccess::allows($request->user(), 'hr.loans.approve'), 403);
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'note' => 'required_if:decision,reject|nullable|string|max:500',
            'amount' => 'nullable|numeric|min:10000', 'installment' => 'nullable|numeric|min:1000', 'start_period' => 'nullable|date_format:Y-m']);

        return $this->attempt(function () use ($service, $request, $loan, $data) {
            $r = $data['decision'] === 'approve'
                ? $service->approve($request->user(), $loan, (float) ($data['amount'] ?? $loan->amount), (float) ($data['installment'] ?? $loan->installment),
                    $data['start_period'] ?? now()->format('Y-m'), $data['note'] ?? null)
                : $service->reject($request->user(), $loan, $data['note']);

            return response()->json(['message' => $data['decision'] === 'approve' ? 'Disetujui. Pencairan dilakukan administrator di web.' : 'Ditolak.',
                'data' => $this->loanJson($r, $service)]);
        });
    }

    private function loanJson(\App\Models\Hr\EmployeeLoan $l, \App\Services\Hr\LoanService $service): array
    {
        $l->loadMissing('payments', 'user');

        return [
            'id' => $l->id, 'number' => $l->loan_number, 'employee' => $l->user?->name, 'amount' => $l->amount, 'installment' => $l->installment,
            'requested_tenor' => $l->requested_tenor, 'start_period' => $l->start_period, 'reason' => $l->reason, 'status' => $l->status,
            'status_label' => $l->statusLabel(), 'is_paused' => $l->is_paused, 'review_note' => $l->review_note,
            'paid' => $l->paidAmount(), 'remaining' => in_array($l->status, ['active', 'paid_off'], true) ? $l->remaining() : $l->amount,
            'disbursed_at' => $l->disbursed_at?->toDateString(), 'paid_off_at' => $l->paid_off_at?->toDateString(),
            'payments' => $l->payments->map(fn ($p) => ['date' => $p->date->toDateString(), 'amount' => $p->amount, 'method' => $p->method, 'period' => $p->period]),
            'schedule' => $service->schedule($l),
            'created_at' => $l->created_at?->toIso8601String(),
        ];
    }

    // ---------------------------------------------------------------- Persetujuan (HR)

    public function approvals(Request $request): JsonResponse
    {
        abort_unless(RouteAccess::allows($request->user(), 'hr.approvals.index'), 403);

        return response()->json(['data' => [
            'leaves' => LeaveRequest::with('user', 'type')->where('status', 'pending')->oldest()->get()->map(fn ($r) => $this->leaveJson($r) + ['employee' => $r->user?->name]),
            'overtime' => OvertimeRequest::with('user')->where('status', 'pending')->oldest()->get()->map(fn ($r) => $this->overtimeJson($r) + ['employee' => $r->user?->name]),
            'loans' => \App\Models\Hr\EmployeeLoan::with('user', 'payments')->where('status', 'pending')->oldest()->get()
                ->map(fn ($l) => $this->loanJson($l, app(\App\Services\Hr\LoanService::class))),
        ]]);
    }

    public function decideLeave(Request $request, LeaveRequest $leave, LeaveService $service): JsonResponse
    {
        abort_unless(RouteAccess::allows($request->user(), 'hr.leaves.approve'), 403);
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'note' => 'required_if:decision,reject|nullable|string|max:500']);

        return $this->attempt(function () use ($service, $request, $leave, $data) {
            $r = $data['decision'] === 'approve' ? $service->approve($request->user(), $leave, $data['note'] ?? null) : $service->reject($request->user(), $leave, $data['note']);

            return response()->json(['message' => $data['decision'] === 'approve' ? 'Disetujui.' : 'Ditolak.', 'data' => $this->leaveJson($r)]);
        });
    }

    public function decideOvertime(Request $request, OvertimeRequest $overtime, LeaveService $service): JsonResponse
    {
        abort_unless(RouteAccess::allows($request->user(), 'hr.overtime.approve'), 403);
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'minutes' => 'nullable|integer|min:1', 'note' => 'required_if:decision,reject|nullable|string|max:500']);

        return $this->attempt(function () use ($service, $request, $overtime, $data) {
            $r = $data['decision'] === 'approve'
                ? $service->approveOvertime($request->user(), $overtime, isset($data['minutes']) ? (int) $data['minutes'] : null, $data['note'] ?? null)
                : $service->rejectOvertime($request->user(), $overtime, $data['note']);

            return response()->json(['message' => $data['decision'] === 'approve' ? 'Disetujui.' : 'Ditolak.', 'data' => $this->overtimeJson($r)]);
        });
    }

    // ------------------------------------------------------------------

    private function attempt(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (HrException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function attendanceJson(Attendance $r): array
    {
        return [
            'date' => $r->date->toDateString(), 'status' => $r->status, 'status_label' => $r->statusLabel(),
            'check_in_at' => $r->check_in_at?->toIso8601String(), 'check_out_at' => $r->check_out_at?->toIso8601String(),
            'late_minutes' => $r->late_minutes, 'early_minutes' => $r->early_minutes, 'office' => $r->office?->name,
            'distance' => $r->check_in_distance, 'source' => $r->source, 'note' => $r->note,
        ];
    }

    private function leaveJson(LeaveRequest $r): array
    {
        return [
            'id' => $r->id, 'type' => $r->type?->name, 'leave_type_id' => $r->leave_type_id, 'start_date' => $r->start_date->toDateString(),
            'end_date' => $r->end_date->toDateString(), 'days' => $r->days, 'reason' => $r->reason, 'status' => $r->status,
            'status_label' => LeaveRequest::STATUS_LABELS[$r->status] ?? $r->status, 'review_note' => $r->review_note,
            'reviewer' => $r->reviewer?->name, 'has_attachment' => (bool) $r->attachment, 'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    private function overtimeJson(OvertimeRequest $r): array
    {
        return [
            'id' => $r->id, 'date' => $r->date->toDateString(), 'start_time' => substr($r->start_time, 0, 5), 'end_time' => substr($r->end_time, 0, 5),
            'minutes' => $r->minutes, 'approved_minutes' => $r->approved_minutes, 'reason' => $r->reason, 'status' => $r->status,
            'status_label' => LeaveRequest::STATUS_LABELS[$r->status] ?? $r->status, 'review_note' => $r->review_note, 'in_payslip' => (bool) $r->payslip_id,
        ];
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
