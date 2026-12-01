@php use App\Models\Hr\LeaveRequest; $tabs = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'all' => 'Semua']; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Persetujuan Cuti, Izin & Lembur</h2>
            <p class="page-subtitle">Pengajuan dari halaman karyawan & aplikasi. Pengajuan sendiri harus diputuskan HR lain atau administrator.</p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')
        <div class="flex flex-wrap gap-2">
            @foreach($tabs as $key => $label)
                <a href="{{ route('hr.approvals.index', ['status' => $key]) }}" class="{{ $status === $key ? 'btn-primary' : 'btn-secondary' }} btn-sm">{{ $label }}@if($key === 'pending' && ($pendingLeaves + $pendingOvertime)) ({{ $pendingLeaves + $pendingOvertime }})@endif</a>
            @endforeach
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">Cuti, izin, sakit & dinas</h3></div>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Karyawan</th><th>Jenis & tanggal</th><th>Alasan</th><th>Status</th><th>Tindakan</th></tr></thead>
                    <tbody>
                        @forelse($leaves as $r)
                            <tr class="align-top">
                                <td><span class="font-medium">{{ $r->user?->name }}</span><span class="block text-xs text-surface-500">diajukan {{ $r->created_at->locale('id')->translatedFormat('d M H:i') }}</span></td>
                                <td class="text-sm"><span class="font-medium">{{ $r->type?->name }}</span>{{ $r->type && ! $r->type->is_paid ? ' (tidak dibayar)' : '' }}<span class="block">{{ $r->periodLabel() }} · {{ $r->days }} hari kerja</span></td>
                                <td class="text-xs max-w-xs">{{ $r->reason }}
                                    @if($r->attachment)<a href="{{ route('hr.files.leave', $r) }}" target="_blank" class="block text-primary-600 hover:underline">Lihat lampiran</a>@endif
                                    @if($r->review_note)<span class="block mt-1 text-surface-500">Catatan: {{ $r->review_note }}</span>@endif</td>
                                <td><span class="{{ LeaveRequest::STATUS_TONES[$r->status] ?? 'badge-gray' }}">{{ LeaveRequest::STATUS_LABELS[$r->status] ?? $r->status }}</span>
                                    @if($r->reviewer)<span class="block text-xs text-surface-500 mt-1">{{ $r->reviewer->name }}</span>@endif</td>
                                <td>
                                    @if($r->status === 'pending')
                                        <div class="flex flex-col gap-1">
                                            <form method="POST" action="{{ route('hr.leaves.approve', $r) }}">@csrf<button class="btn-primary btn-sm w-full">Setujui</button></form>
                                            <form method="POST" action="{{ route('hr.leaves.reject', $r) }}" onsubmit="const n = prompt('Alasan penolakan:'); if (!n) return false; this.note.value = n;">@csrf<input type="hidden" name="note"><button class="btn-ghost btn-sm w-full">Tolak</button></form>
                                        </div>
                                    @elseif($r->status === 'approved')
                                        <form method="POST" action="{{ route('hr.leaves.cancel', $r) }}">@csrf<button class="btn-ghost btn-sm" onclick="return confirm('Batalkan cuti/izin yang sudah disetujui? Absensi yang terisi otomatis akan dihapus.')">Batalkan</button></form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-8 text-center text-sm text-surface-500">Tidak ada pengajuan.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($leaves->hasPages())<div class="card-body">{{ $leaves->links() }}</div>@endif
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">Lembur</h3></div>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Karyawan</th><th>Tanggal & jam</th><th>Pekerjaan</th><th>Status</th><th>Tindakan</th></tr></thead>
                    <tbody>
                        @forelse($overtime as $r)
                            <tr class="align-top">
                                <td class="font-medium">{{ $r->user?->name }}</td>
                                <td class="text-sm whitespace-nowrap">{{ $r->date->locale('id')->translatedFormat('D, d M Y') }}<span class="block">{{ substr($r->start_time, 0, 5) }}–{{ substr($r->end_time, 0, 5) }} · {{ $r->minutes }} mnt</span></td>
                                <td class="text-xs max-w-xs">{{ $r->reason }}@if($r->review_note)<span class="block mt-1 text-surface-500">Catatan: {{ $r->review_note }}</span>@endif</td>
                                <td><span class="{{ LeaveRequest::STATUS_TONES[$r->status] ?? 'badge-gray' }}">{{ LeaveRequest::STATUS_LABELS[$r->status] ?? $r->status }}</span>
                                    @if($r->status === 'approved')<span class="block text-xs text-surface-500 mt-1">{{ $r->paidMinutes() }} mnt dibayar</span>@endif</td>
                                <td>
                                    @if($r->status === 'pending')
                                        <form method="POST" action="{{ route('hr.overtime.approve', $r) }}" class="flex gap-1 mb-1">@csrf
                                            <input type="number" name="minutes" min="1" max="{{ $r->minutes }}" value="{{ $r->minutes }}" class="input w-20" title="Menit disetujui">
                                            <button class="btn-primary btn-sm">Setujui</button></form>
                                        <form method="POST" action="{{ route('hr.overtime.reject', $r) }}" onsubmit="const n = prompt('Alasan penolakan:'); if (!n) return false; this.note.value = n;">@csrf<input type="hidden" name="note"><button class="btn-ghost btn-sm w-full">Tolak</button></form>
                                    @elseif($r->status === 'approved' && ! $r->payslip_id)
                                        <form method="POST" action="{{ route('hr.overtime.cancel', $r) }}">@csrf<button class="btn-ghost btn-sm" onclick="return confirm('Batalkan lembur yang sudah disetujui?')">Batalkan</button></form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-8 text-center text-sm text-surface-500">Tidak ada pengajuan lembur.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($overtime->hasPages())<div class="card-body">{{ $overtime->links() }}</div>@endif
        </div>
    </div>
</x-app-layout>
