@php use App\Models\Hr\LeaveRequest; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Cuti & Izin</h2>
            <p class="page-subtitle">Ajukan cuti, izin, sakit atau dinas luar. Berlaku setelah disetujui HR; absensinya terisi otomatis.</p>
        </div>
    </x-slot>

    <div class="max-w-5xl space-y-6">
        @include('hr._flash')

        @if(! $employee)
            <div class="card"><div class="card-body text-sm">Data kepegawaian Anda belum diatur HR.</div></div>
        @else
            <div class="card">
                <div class="card-header"><h3 class="card-title">Ajukan baru</h3></div>
                <form method="POST" action="{{ route('my-leaves.store') }}" enctype="multipart/form-data" class="card-body grid gap-4 md:grid-cols-2">
                    @csrf
                    <div>
                        <label class="label">Jenis</label>
                        <select name="leave_type_id" class="input" required>
                            @foreach($types as $t)
                                <option value="{{ $t->id }}" @selected(old('leave_type_id') == $t->id)>{{ $t->name }}{{ $quotas[$t->id] !== null ? ' — sisa ' . $quotas[$t->id] . ' hari' : '' }}{{ $t->requires_attachment ? ' (wajib lampiran)' : '' }}{{ $t->is_paid ? '' : ' (tidak dibayar)' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div><label class="label">Mulai</label><input type="date" name="start_date" value="{{ old('start_date', now()->toDateString()) }}" class="input" required></div>
                        <div><label class="label">Sampai</label><input type="date" name="end_date" value="{{ old('end_date') }}" class="input"><p class="help-text">Kosongkan bila 1 hari.</p></div>
                    </div>
                    <div class="md:col-span-2"><label class="label">Alasan</label><textarea name="reason" rows="2" class="input" required maxlength="1000">{{ old('reason') }}</textarea></div>
                    <div><label class="label">Lampiran (surat dokter / dokumen)</label><input type="file" name="attachment" accept=".jpg,.jpeg,.png,.pdf" class="input"><p class="help-text">JPG, PNG atau PDF, maks. 5 MB.</p></div>
                    <div class="flex items-end"><button class="btn-primary">Kirim pengajuan</button></div>
                </form>
            </div>
        @endif

        <div class="card">
            <div class="card-header"><h3 class="card-title">Riwayat pengajuan</h3></div>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Jenis</th><th>Tanggal</th><th>Hari</th><th>Alasan</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @forelse($requests as $r)
                            <tr class="align-top">
                                <td class="font-medium">{{ $r->type?->name }}</td>
                                <td class="text-sm whitespace-nowrap">{{ $r->periodLabel() }}</td>
                                <td>{{ $r->days }}</td>
                                <td class="text-xs max-w-xs">{{ $r->reason }}
                                    @if($r->attachment)<a href="{{ route('hr.files.leave', $r) }}" target="_blank" class="block text-primary-600 hover:underline">Lihat lampiran</a>@endif
                                    @if($r->review_note)<span class="block mt-1 text-surface-500">Catatan HR: {{ $r->review_note }}</span>@endif
                                </td>
                                <td><span class="{{ LeaveRequest::STATUS_TONES[$r->status] ?? 'badge-gray' }}">{{ LeaveRequest::STATUS_LABELS[$r->status] ?? $r->status }}</span>
                                    @if($r->reviewer)<span class="block text-xs text-surface-500 mt-1">{{ $r->reviewer->name }}</span>@endif</td>
                                <td>
                                    @if($r->status === 'pending')
                                        <form method="POST" action="{{ route('my-leaves.cancel', $r) }}">@csrf<button class="btn-ghost btn-sm" onclick="return confirm('Batalkan pengajuan ini?')">Batalkan</button></form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-8 text-center text-sm text-surface-500">Belum ada pengajuan.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($requests->hasPages())<div class="card-body">{{ $requests->links() }}</div>@endif
        </div>
    </div>
</x-app-layout>
