{{-- Form koreksi/isi manual satu hari. Variabel: $userId, $dateValue, $row (Attendance|null) --}}
<form method="POST" action="{{ route('hr.attendance.save') }}" class="grid gap-2 sm:grid-cols-6 items-end text-sm">
    @csrf
    <input type="hidden" name="user_id" value="{{ $userId }}">
    <div><label class="label">Tanggal</label><input type="date" name="date" value="{{ $dateValue }}" max="{{ now()->toDateString() }}" class="input" required></div>
    <div><label class="label">Status</label>
        <select name="status" class="input">@foreach(\App\Models\Hr\Attendance::STATUS_LABELS as $k => $l)<option value="{{ $k }}" @selected(($row?->status ?? 'present') === $k)>{{ $l }}</option>@endforeach</select></div>
    <div><label class="label">Masuk</label><input type="time" name="check_in" value="{{ $row?->check_in_at?->format('H:i') }}" class="input"></div>
    <div><label class="label">Pulang</label><input type="time" name="check_out" value="{{ $row?->check_out_at?->format('H:i') }}" class="input"></div>
    <div><label class="label">Alasan koreksi</label><input name="note" value="" class="input" required placeholder="mis. lupa absen, HP rusak"></div>
    <div><button class="btn-primary btn-sm w-full">Simpan</button></div>
</form>
