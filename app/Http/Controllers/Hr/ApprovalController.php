<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Hr\LeaveRequest;
use App\Models\Hr\OvertimeRequest;
use App\Services\Hr\HrException;
use App\Services\Hr\LeaveService;
use Illuminate\Http\Request;

/** Persetujuan HR untuk cuti/izin/sakit/dinas dan lembur. */
class ApprovalController extends Controller
{
    public function index(Request $request)
    {
        $status = in_array($request->get('status'), ['pending', 'approved', 'rejected', 'all'], true) ? $request->get('status') : 'pending';
        $filter = fn ($q) => $status === 'all' ? $q : $q->where('status', $status);

        return view('hr.approvals', [
            'status' => $status,
            'leaves' => $filter(LeaveRequest::with('user', 'type', 'reviewer'))->latest()->paginate(25, ['*'], 'leaves_page')->withQueryString(),
            'overtime' => $filter(OvertimeRequest::with('user', 'reviewer'))->latest()->paginate(25, ['*'], 'ot_page')->withQueryString(),
            'pendingLeaves' => LeaveRequest::where('status', 'pending')->count(),
            'pendingOvertime' => OvertimeRequest::where('status', 'pending')->count(),
        ]);
    }

    public function approveLeave(Request $request, LeaveRequest $leave, LeaveService $service)
    {
        return $this->run(fn () => $service->approve($request->user(), $leave, $request->input('note')), 'Pengajuan disetujui; absensinya sudah diisi.');
    }

    public function rejectLeave(Request $request, LeaveRequest $leave, LeaveService $service)
    {
        $note = $request->validate(['note' => 'required|string|max:500'])['note'];

        return $this->run(fn () => $service->reject($request->user(), $leave, $note), 'Pengajuan ditolak.');
    }

    public function cancelLeave(Request $request, LeaveRequest $leave, LeaveService $service)
    {
        return $this->run(fn () => $service->cancel($request->user(), $leave), 'Pengajuan dibatalkan.');
    }

    public function approveOvertime(Request $request, OvertimeRequest $overtime, LeaveService $service)
    {
        $data = $request->validate(['minutes' => 'nullable|integer|min:1', 'note' => 'nullable|string|max:500']);

        return $this->run(fn () => $service->approveOvertime($request->user(), $overtime, isset($data['minutes']) ? (int) $data['minutes'] : null, $data['note'] ?? null), 'Lembur disetujui.');
    }

    public function rejectOvertime(Request $request, OvertimeRequest $overtime, LeaveService $service)
    {
        $note = $request->validate(['note' => 'required|string|max:500'])['note'];

        return $this->run(fn () => $service->rejectOvertime($request->user(), $overtime, $note), 'Lembur ditolak.');
    }

    public function cancelOvertime(Request $request, OvertimeRequest $overtime, LeaveService $service)
    {
        return $this->run(fn () => $service->cancelOvertime($request->user(), $overtime), 'Lembur dibatalkan.');
    }

    private function run(callable $action, string $message)
    {
        try {
            $action();
        } catch (HrException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }
}
