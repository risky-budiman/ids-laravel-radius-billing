@php use App\Models\Hr\LeaveRequest; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Lembur</h2>
            <p class="page-subtitle">Ajukan lembur (sebelum atau sesudah dikerjakan, paling lama 30 hari). Dibayar di gaji bulan itu setelah disetujui HR.</p>
        </div>
    </x-slot>

    <div class="max-w-5xl space-y-6">
        @include('hr._flash')

        @if($employee)
            <div class="card">
                <div class="card-header"><h3 class="card-title">Ajukan lembur</h3></div>
                <form method="POST" action="{{ route('my-overtime.store') }}" class="card-body grid gap-4 md:grid-cols-4">
                    @csrf
                    <div><label class="label">Tanggal</label><input type="date" name="date" value="{{ old('date', now()->toDateString()) }}" class="input" required></div>
                    <div><label class="label">Mulai</label><input type="time" name="start_time" value="{{ old('start_time', '17:00') }}" class="input" required></div>
                    <div><label class="label">Selesai</label><input type="time" name="end_time" value="{{ old('end_time', '19:00') }}" class="input" required></div>
                    <div class="md:col-span-4"><label class="label">Pekerjaan / alasan</label><textarea name="reason" rows="2" class="input" required maxlength="1000">{{ old('reason') }}</textarea></div>
                    <div><button class="btn-primary">Kirim pengajuan</button></div>
                </form>
            </div>
        @else
            <div class="card"><div class="card-body text-sm">Data kepegawaian Anda belum diatur HR.</div></div>
        @endif

        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Tanggal</th><th>Jam</th><th>Durasi</th><th>Alasan</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @forelse($requests as $r)
                            <tr class="align-top">
                                <td class="whitespace-nowrap">{{ $r->date->locale('id')->translatedFormat('D, d M Y') }}</td>
                                <td>{{ substr($r->start_time, 0, 5) }}–{{ substr($r->end_time, 0, 5) }}</td>
                                <td>{{ $r->minutes }} mnt @if($r->approved_minutes !== null && $r->approved_minutes != $r->minutes)<span class="block text-xs text-surface-500">disetujui {{ $r->approved_minutes }} mnt</span>@endif</td>
                                <td class="text-xs max-w-xs">{{ $r->reason }}@if($r->review_note)<span class="block mt-1 text-surface-500">Catatan HR: {{ $r->review_note }}</span>@endif</td>
                                <td><span class="{{ LeaveRequest::STATUS_TONES[$r->status] ?? 'badge-gray' }}">{{ LeaveRequest::STATUS_LABELS[$r->status] ?? $r->status }}</span>
                                    @if($r->payslip_id)<span class="block text-xs text-surface-500 mt-1">sudah di slip gaji</span>@endif</td>
                                <td>@if($r->status === 'pending')
                                        <form method="POST" action="{{ route('my-overtime.cancel', $r) }}">@csrf<button class="btn-ghost btn-sm" onclick="return confirm('Batalkan pengajuan lembur ini?')">Batalkan</button></form>
                                    @endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-8 text-center text-sm text-surface-500">Belum ada pengajuan lembur.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($requests->hasPages())<div class="card-body">{{ $requests->links() }}</div>@endif
        </div>
    </div>
</x-app-layout>
