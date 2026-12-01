<?php

namespace App\Services\Hr;

use App\Models\Hr\Attendance;
use App\Models\Hr\LeaveRequest;
use App\Models\Hr\LeaveType;
use App\Models\Hr\OvertimeRequest;
use App\Models\User;
use App\Notifications\HrNotification;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Pengajuan cuti/izin/sakit/dinas & lembur oleh karyawan; disetujui atau ditolak HR (atau administrator). */
class LeaveService
{
    public function __construct(private WorkCalendar $calendar, private AttendanceService $attendance)
    {
    }

    /** Hari kerja dalam rentang tanggal sesuai jadwal karyawan (tanpa hari libur). */
    public function workingDays(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->calendar->workDays($user->employee?->schedule, $start, $end);
    }

    /** Sisa kuota tahun itu (null = tanpa kuota). Pengajuan yang masih menunggu ikut mengurangi. */
    public function remainingQuota(User $user, LeaveType $type, int $year, ?int $exceptId = null): ?int
    {
        if ($type->annual_quota === null) {
            return null;
        }
        $used = LeaveRequest::where('user_id', $user->id)->where('leave_type_id', $type->id)->whereIn('status', ['pending', 'approved'])
            ->whereYear('start_date', $year)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->sum('days');

        return max(0, $type->annual_quota - (int) $used);
    }

    public function submit(User $user, array $data, ?UploadedFile $attachment): LeaveRequest
    {
        $this->attendance->employeeOf($user);
        $type = LeaveType::where('is_active', true)->find($data['leave_type_id']) ?? throw new HrException('Jenis cuti/izin tidak ditemukan.');
        $start = CarbonImmutable::parse($data['start_date'])->startOfDay();
        $end = CarbonImmutable::parse($data['end_date'] ?? $data['start_date'])->startOfDay();
        if ($end->lt($start)) {
            throw new HrException('Tanggal selesai tidak boleh sebelum tanggal mulai.');
        }
        if ($start->lt(now()->startOfDay()->subDays(30))) {
            throw new HrException('Pengajuan untuk lebih dari 30 hari yang lalu harus dicatat HR langsung di Rekap Absensi.');
        }
        if ($start->diffInDays($end) > 92) {
            throw new HrException('Rentang pengajuan paling lama 3 bulan.');
        }
        $days = count($this->workingDays($user, $start, $end));
        if ($days === 0) {
            throw new HrException('Tidak ada hari kerja di rentang tanggal itu.');
        }
        if ($type->requires_attachment && ! $attachment) {
            throw new HrException("Pengajuan {$type->name} wajib melampirkan bukti (surat dokter / dokumen).");
        }
        $overlap = LeaveRequest::where('user_id', $user->id)->whereIn('status', ['pending', 'approved'])
            ->whereDate('start_date', '<=', $end->toDateString())->whereDate('end_date', '>=', $start->toDateString())->exists();
        if ($overlap) {
            throw new HrException('Sudah ada pengajuan lain (menunggu/disetujui) di tanggal tersebut.');
        }
        $remaining = $this->remainingQuota($user, $type, $start->year);
        if ($remaining !== null && $days > $remaining) {
            throw new HrException("Sisa kuota {$type->name} Anda {$remaining} hari, pengajuan ini {$days} hari kerja.");
        }

        $req = LeaveRequest::create([
            'user_id' => $user->id, 'leave_type_id' => $type->id, 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(),
            'days' => $days, 'reason' => $data['reason'], 'status' => 'pending',
            'attachment' => $attachment ? $attachment->store('leave-attachments/' . $start->format('Y'), 'local') : null,
        ]);
        $this->notifyManagers($user, "Pengajuan {$type->name}: {$user->name}", $req->periodLabel() . " ({$days} hari kerja) — {$data['reason']}");

        return $req;
    }

    public function approve(User $reviewer, LeaveRequest $req, ?string $note = null): LeaveRequest
    {
        $this->guardReviewer($reviewer, $req->user_id, $req->status);

        return DB::transaction(function () use ($reviewer, $req, $note) {
            $req->load('type', 'user.employee.schedule');
            $remaining = $this->remainingQuota($req->user, $req->type, $req->start_date->year, $req->id);
            if ($remaining !== null && $req->days > $remaining) {
                throw new HrException("Sisa kuota {$req->type->name} {$req->user->name} tinggal {$remaining} hari.");
            }
            $req->update(['status' => 'approved', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note]);

            foreach ($this->workingDays($req->user, $req->start_date->toImmutable(), $req->end_date->toImmutable()) as $day) {
                $row = Attendance::where('user_id', $req->user_id)->whereDate('date', $day)->first();
                if ($row?->check_in_at && $req->type->attendance_status !== 'duty') {
                    continue;   // sudah hadir di hari itu: absensi asli dipertahankan
                }
                $row ??= new Attendance(['user_id' => $req->user_id, 'date' => $day, 'source' => 'system']);
                $row->fill(['status' => $req->type->attendance_status, 'leave_request_id' => $req->id, 'note' => $req->type->name])->save();
            }
            $req->user->notify(new HrNotification("{$req->type->name} disetujui", $req->periodLabel() . ($note ? " — {$note}" : ''), route('my-leaves.index')));

            return $req;
        });
    }

    public function reject(User $reviewer, LeaveRequest $req, string $note): LeaveRequest
    {
        $this->guardReviewer($reviewer, $req->user_id, $req->status);
        $req->update(['status' => 'rejected', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note]);
        $req->user->notify(new HrNotification("{$req->type->name} ditolak", $req->periodLabel() . " — {$note}", route('my-leaves.index')));

        return $req;
    }

    /** Pemohon membatalkan pengajuan yang menunggu; HR bisa membatalkan yang sudah disetujui (absensinya dihapus). */
    public function cancel(User $actor, LeaveRequest $req): LeaveRequest
    {
        $isOwner = $actor->id === $req->user_id;
        if ($req->status === 'pending' && ($isOwner || $actor->isHrManager())) {
            $req->update(['status' => 'canceled']);

            return $req;
        }
        if ($req->status === 'approved' && $actor->isHrManager()) {
            DB::transaction(function () use ($req, $actor) {
                Attendance::where('leave_request_id', $req->id)->whereNull('check_in_at')->delete();
                Attendance::where('leave_request_id', $req->id)->update(['leave_request_id' => null, 'status' => 'present']);
                $req->update(['status' => 'canceled', 'review_note' => trim(($req->review_note ? $req->review_note . ' · ' : '') . 'Dibatalkan oleh ' . $actor->name)]);
            });

            return $req;
        }
        throw new HrException('Pengajuan ini tidak bisa dibatalkan.');
    }

    // ---------------------------------------------------------------- Lembur

    public function submitOvertime(User $user, array $data): OvertimeRequest
    {
        $this->attendance->employeeOf($user);
        $date = CarbonImmutable::parse($data['date'])->startOfDay();
        if ($date->lt(now()->startOfDay()->subDays(30)) || $date->gt(now()->startOfDay()->addDays(30))) {
            throw new HrException('Tanggal lembur harus dalam 30 hari terakhir atau 30 hari ke depan.');
        }
        $start = CarbonImmutable::parse($date->toDateString() . ' ' . $data['start_time']);
        $end = CarbonImmutable::parse($date->toDateString() . ' ' . $data['end_time']);
        if ($end->lte($start)) {
            $end = $end->addDay();   // lewat tengah malam
        }
        $minutes = (int) $start->diffInMinutes($end);
        if ($minutes < 15 || $minutes > 14 * 60) {
            throw new HrException('Durasi lembur harus antara 15 menit dan 14 jam.');
        }
        $dup = OvertimeRequest::where('user_id', $user->id)->whereDate('date', $date->toDateString())->whereIn('status', ['pending', 'approved'])
            ->where('start_time', $start->format('H:i:s'))->exists();
        if ($dup) {
            throw new HrException('Lembur di tanggal & jam mulai yang sama sudah diajukan.');
        }
        $req = OvertimeRequest::create([
            'user_id' => $user->id, 'date' => $date->toDateString(), 'start_time' => $start->format('H:i:s'), 'end_time' => $end->format('H:i:s'),
            'minutes' => $minutes, 'reason' => $data['reason'], 'status' => 'pending',
        ]);
        $this->notifyManagers($user, "Pengajuan lembur: {$user->name}", $date->locale('id')->translatedFormat('d M Y') . ' ' . $start->format('H:i') . '–' . $end->format('H:i') . " — {$data['reason']}");

        return $req;
    }

    public function approveOvertime(User $reviewer, OvertimeRequest $req, ?int $minutes = null, ?string $note = null): OvertimeRequest
    {
        $this->guardReviewer($reviewer, $req->user_id, $req->status);
        if ($minutes !== null && ($minutes < 1 || $minutes > $req->minutes)) {
            throw new HrException('Menit yang disetujui harus antara 1 dan ' . $req->minutes . '.');
        }
        $req->update(['status' => 'approved', 'approved_minutes' => $minutes, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note]);
        $req->user->notify(new HrNotification('Lembur disetujui', $req->date->locale('id')->translatedFormat('d M Y') . ' · ' . $req->paidMinutes() . ' menit', route('my-overtime.index')));

        return $req;
    }

    public function rejectOvertime(User $reviewer, OvertimeRequest $req, string $note): OvertimeRequest
    {
        $this->guardReviewer($reviewer, $req->user_id, $req->status);
        $req->update(['status' => 'rejected', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note]);
        $req->user->notify(new HrNotification('Lembur ditolak', $req->date->locale('id')->translatedFormat('d M Y') . " — {$note}", route('my-overtime.index')));

        return $req;
    }

    public function cancelOvertime(User $actor, OvertimeRequest $req): OvertimeRequest
    {
        if ($req->payslip_id) {
            throw new HrException('Lembur ini sudah masuk slip gaji.');
        }
        if (($req->status === 'pending' && ($actor->id === $req->user_id || $actor->isHrManager())) || ($req->status === 'approved' && $actor->isHrManager())) {
            $req->update(['status' => 'canceled']);

            return $req;
        }
        throw new HrException('Pengajuan lembur ini tidak bisa dibatalkan.');
    }

    // ------------------------------------------------------------------

    /** Hanya pengajuan yang menunggu; HR tidak boleh memutuskan pengajuannya sendiri (administrator boleh). */
    private function guardReviewer(User $reviewer, int $ownerId, string $status): void
    {
        if ($status !== 'pending') {
            throw new HrException('Pengajuan ini sudah diputuskan.');
        }
        if ($reviewer->id === $ownerId && ! $reviewer->isAdministrator()) {
            throw new HrException('Pengajuan Anda sendiri harus diputuskan oleh HR lain atau administrator.');
        }
    }

    private function notifyManagers(User $requester, string $subject, string $message): void
    {
        User::whereIn('role', [User::ROLE_HR, User::ROLE_ADMINISTRATOR])->where('is_active', true)->whereKeyNot($requester->id)->get()
            ->each(fn (User $u) => $u->notify(new HrNotification($subject, $message, route('hr.approvals.index'))));
    }
}
