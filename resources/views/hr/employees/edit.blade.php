@php use App\Models\Hr\Employee; $v = fn ($f, $d = null) => old($f, $employee->{$f} ?? $d); @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Data Kepegawaian: {{ $user->name }}</h2>
            <p class="page-subtitle">{{ $user->email }} · rekening gaji diambil dari profil staf ({{ $user->bank_name ?: 'bank belum diisi' }} {{ $user->bank_account_number }})</p>
        </div>
    </x-slot>

    <form method="POST" action="{{ route('hr.employees.update', $user) }}" class="max-w-5xl space-y-6">
        @csrf @method('PUT')
        @include('hr._flash')
        @if($activeLoans->isNotEmpty())
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
                Masih ada pinjaman berjalan: @foreach($activeLoans as $l)<a href="{{ route('hr.loans.show', $l) }}" class="underline">{{ $l->loan_number }}</a> sisa {{ rupiah($l->remaining()) }}@if(! $loop->last), @endif @endforeach.
                Bila diisi <b>tanggal berhenti</b>, seluruh sisa ditagih di gaji bulan terakhir (sebatas gaji bersihnya); kekurangannya dibayar tunai.
            </div>
        @endif

        <div class="card">
            <div class="card-header"><h3 class="card-title">Identitas & status kerja</h3></div>
            <div class="card-body grid gap-4 md:grid-cols-3">
                <div><label class="label">No. karyawan</label><input name="employee_number" value="{{ $v('employee_number') }}" class="input"></div>
                <div><label class="label">NIK (KTP)</label><input name="nik" value="{{ $v('nik') }}" class="input"></div>
                <div><label class="label">NPWP</label><input name="npwp" value="{{ $v('npwp') }}" class="input"></div>
                <div><label class="label">No. HP</label><input name="phone" value="{{ $v('phone') }}" class="input"></div>
                <div><label class="label">Jabatan</label><input name="position" value="{{ $v('position') }}" class="input"></div>
                <div><label class="label">Divisi</label><input name="department" value="{{ $v('department') }}" class="input"></div>
                <div><label class="label">Status kerja</label>
                    <select name="employment_type" class="input">@foreach(Employee::EMPLOYMENT_TYPES as $k => $l)<option value="{{ $k }}" @selected($v('employment_type') === $k)>{{ $l }}</option>@endforeach</select></div>
                <div><label class="label">Tanggal masuk</label><input type="date" name="join_date" value="{{ old('join_date', $employee->join_date?->toDateString()) }}" class="input"></div>
                <div><label class="label">Tanggal berhenti / habis kontrak</label><input type="date" name="end_date" value="{{ old('end_date', $employee->end_date?->toDateString()) }}" class="input"></div>
                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($v('is_active', true))> Karyawan aktif (wajib absen)</label>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">Absensi</h3></div>
            <div class="card-body grid gap-4 md:grid-cols-2">
                <div><label class="label">Jadwal kerja</label>
                    <select name="work_schedule_id" class="input"><option value="">— Senin–Jumat (bawaan) —</option>
                        @foreach($schedules as $s)<option value="{{ $s->id }}" @selected($v('work_schedule_id') == $s->id)>{{ $s->name }} ({{ substr($s->check_in, 0, 5) }}–{{ substr($s->check_out, 0, 5) }}, {{ $s->daysLabel() }})</option>@endforeach
                    </select></div>
                <div><label class="label">Mode absen</label>
                    <select name="attendance_mode" class="input">@foreach(Employee::ATTENDANCE_MODES as $k => $l)<option value="{{ $k }}" @selected($v('attendance_mode') === $k)>{{ $l }}</option>@endforeach</select>
                    <p class="help-text">Lapangan (teknisi/sales): lokasi tetap dicatat tetapi tidak harus di radius kantor.</p></div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">Gaji & tunjangan</h3></div>
            <div class="card-body space-y-4">
                <div class="grid gap-4 md:grid-cols-3">
                    <div><label class="label">Gaji pokok / bulan</label><input type="number" name="base_salary" min="0" step="1" value="{{ $v('base_salary', 0) }}" class="input" required></div>
                    <div><label class="label">Tarif lembur flat / jam</label><input type="number" name="overtime_rate" min="0" step="1" value="{{ $v('overtime_rate') }}" class="input"><p class="help-text">Hanya dipakai bila mode lembur "flat" di Pengaturan HR.</p></div>
                    <label class="flex items-center gap-2 text-sm"><input type="hidden" name="payroll_enabled" value="0"><input type="checkbox" name="payroll_enabled" value="1" @checked($v('payroll_enabled', true))> Ikut penggajian</label>
                </div>
                <div class="grid gap-4 md:grid-cols-3">
                    @foreach($components as $c)
                        <div>
                            <label class="label">{{ $c->name }} <span class="text-xs font-normal text-surface-500">({{ $c->type === 'deduction' ? 'potongan / bulan' : \App\Models\Hr\PayrollComponent::CALCULATIONS[$c->calculation] }})</span></label>
                            <input type="number" min="0" step="1" name="components[{{ $c->id }}]" value="{{ old('components.' . $c->id, $amounts[$c->id] ?? '') }}" class="input" placeholder="0">
                        </div>
                    @endforeach
                </div>
                <p class="help-text">Komponen baru (mis. tunjangan lain) ditambahkan di Pengaturan HR › Komponen gaji.</p>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">BPJS & pajak</h3></div>
            <div class="card-body grid gap-4 md:grid-cols-3">
                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="bpjs_kesehatan" value="0"><input type="checkbox" name="bpjs_kesehatan" value="1" @checked($v('bpjs_kesehatan'))> Peserta BPJS Kesehatan</label>
                <label class="flex items-center gap-2 text-sm"><input type="hidden" name="bpjs_ketenagakerjaan" value="0"><input type="checkbox" name="bpjs_ketenagakerjaan" value="1" @checked($v('bpjs_ketenagakerjaan'))> Peserta BPJS Ketenagakerjaan (JHT, JP, JKK, JKM)</label>
                <div><label class="label">Dasar upah BPJS</label><input type="number" min="0" step="1" name="bpjs_wage" value="{{ $v('bpjs_wage') }}" class="input"><p class="help-text">Kosong = gaji pokok + tunjangan tetap.</p></div>
                <div><label class="label">Status PTKP</label>
                    <select name="ptkp_status" class="input">@foreach(Employee::PTKP as $p)<option value="{{ $p }}" @selected($v('ptkp_status', 'TK/0') === $p)>{{ $p }}</option>@endforeach</select>
                    <p class="help-text">TK = tidak kawin, K = kawin; angka = tanggungan (maks. 3).</p></div>
                <div class="md:col-span-2"><label class="label">Catatan</label><textarea name="notes" rows="2" class="input">{{ $v('notes') }}</textarea></div>
            </div>
        </div>

        <div class="flex gap-2">
            <button class="btn-primary">Simpan</button>
            <a href="{{ route('hr.employees.index') }}" class="btn-secondary">Kembali</a>
        </div>
    </form>
</x-app-layout>
