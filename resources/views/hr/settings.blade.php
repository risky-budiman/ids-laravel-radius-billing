@php
    use App\Models\Hr\WorkSchedule;
    use App\Models\Hr\LeaveType;
    use App\Models\Hr\PayrollComponent;
    $tabs = ['rules' => 'Aturan & BPJS/PPh', 'schedules' => 'Jadwal kerja', 'offices' => 'Lokasi kantor', 'leave-types' => 'Jenis cuti/izin', 'components' => 'Komponen gaji', 'holidays' => 'Hari libur'];
    $chk = fn ($k) => ($values[$k] ?? '0') === '1';
@endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Pengaturan HR</h2>
            <p class="page-subtitle">Aturan absensi, potongan, lembur, BPJS, PPh 21, akun jurnal gaji, jadwal, lokasi kantor, jenis cuti dan komponen gaji.</p>
        </div>
    </x-slot>

    <div class="max-w-5xl space-y-6">
        @include('hr._flash')
        <div class="flex flex-wrap gap-2">
            @foreach($tabs as $k => $l)<a href="{{ route('hr.settings', ['tab' => $k]) }}" class="{{ $tab === $k ? 'btn-primary' : 'btn-secondary' }} btn-sm">{{ $l }}</a>@endforeach
        </div>

        @if($tab === 'rules')
            <form method="POST" action="{{ route('hr.settings.update') }}" class="space-y-6">
                @csrf @method('PUT')
                <div class="card">
                    <div class="card-header"><h3 class="card-title">Absensi & potongan</h3></div>
                    <div class="card-body grid gap-4 md:grid-cols-2">
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="hr_selfie_required" value="1" @checked($chk('hr_selfie_required'))> Foto selfie wajib saat absen</label>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="hr_auto_absent" value="1" @checked($chk('hr_auto_absent'))> Tandai Alpa otomatis (23:55) bila hari kerja tanpa absen & tanpa cuti</label>
                        <div><label class="label">Potongan terlambat</label>
                            <select name="hr_late_deduction_mode" class="input">
                                @foreach(['none' => 'Tidak dipotong', 'per_occurrence' => 'Per kali terlambat', 'per_minute' => 'Per menit terlambat'] as $k => $l)<option value="{{ $k }}" @selected($values['hr_late_deduction_mode'] === $k)>{{ $l }}</option>@endforeach
                            </select></div>
                        <div><label class="label">Nominal potongan terlambat (Rp)</label><input type="number" min="0" step="1" name="hr_late_deduction_amount" value="{{ $values['hr_late_deduction_amount'] }}" class="input"></div>
                        <label class="flex items-center gap-2 text-sm md:col-span-2"><input type="checkbox" name="hr_absent_deduction" value="1" @checked($chk('hr_absent_deduction'))> Potong gaji untuk hari Alpa & izin tidak dibayar: (gaji pokok + tunjangan tetap) ÷ hari kerja bulan itu × jumlah hari</label>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header"><h3 class="card-title">Lembur & komisi</h3></div>
                    <div class="card-body grid gap-4 md:grid-cols-2">
                        <div><label class="label">Perhitungan lembur</label>
                            <select name="hr_overtime_mode" class="input">
                                <option value="kepmen" @selected($values['hr_overtime_mode'] === 'kepmen')>Kepmenakertrans 102/2004 (1/173 upah; hari kerja 1,5× jam pertama lalu 2×; hari libur 2×/3×/4×)</option>
                                <option value="flat" @selected($values['hr_overtime_mode'] === 'flat')>Tarif flat per jam</option>
                            </select></div>
                        <div><label class="label">Tarif flat per jam (bawaan)</label><input type="number" min="0" step="1" name="hr_overtime_flat_rate" value="{{ $values['hr_overtime_flat_rate'] }}" class="input"><p class="help-text">Tarif di data karyawan lebih diutamakan.</p></div>
                        <label class="flex items-center gap-2 text-sm md:col-span-2"><input type="checkbox" name="hr_include_sales_commission" value="1" @checked($chk('hr_include_sales_commission'))> Bayarkan saldo komisi sales bersama gaji (saldo komisi berkurang otomatis saat gaji disetujui)</label>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header"><h3 class="card-title">BPJS (persen dari upah)</h3></div>
                    <div class="card-body grid gap-4 md:grid-cols-4">
                        @foreach([
                            'hr_bpjs_kes_company' => 'Kesehatan — perusahaan', 'hr_bpjs_kes_employee' => 'Kesehatan — karyawan', 'hr_bpjs_kes_cap' => 'Batas upah Kesehatan (Rp)',
                            'hr_bpjs_jht_company' => 'JHT — perusahaan', 'hr_bpjs_jht_employee' => 'JHT — karyawan',
                            'hr_bpjs_jp_company' => 'JP — perusahaan', 'hr_bpjs_jp_employee' => 'JP — karyawan', 'hr_bpjs_jp_cap' => 'Batas upah JP (Rp)',
                            'hr_bpjs_jkk' => 'JKK — perusahaan', 'hr_bpjs_jkm' => 'JKM — perusahaan',
                        ] as $k => $l)
                            <div><label class="label">{{ $l }}</label><input type="number" min="0" step="0.01" name="{{ $k }}" value="{{ $values[$k] }}" class="input" required></div>
                        @endforeach
                        <p class="help-text md:col-span-4">Batas upah JP diperbarui BPJS setiap Maret; JKK tergantung tingkat risiko usaha (0,24%–1,74%). Periksa nilainya setiap tahun.</p>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header"><h3 class="card-title">PPh 21 & akun jurnal</h3></div>
                    <div class="card-body grid gap-4 md:grid-cols-2">
                        <label class="flex items-center gap-2 text-sm md:col-span-2"><input type="checkbox" name="hr_pph21_enabled" value="1" @checked($chk('hr_pph21_enabled'))> Hitung & potong PPh 21 (TER PP 58/2023; Desember dihitung ulang setahun)</label>
                        @foreach(\App\Services\Hr\HrSettings::ACCOUNT_KEYS as $key => $label)
                            <div><label class="label">{{ $label }}</label>
                                <select name="accounts[{{ $key }}]" class="input">
                                    <option value="">— pilih akun —</option>
                                    @foreach($accounts as $a)<option value="{{ $a->id }}" @selected($accountValues[$key] == $a->id)>{{ $a->code }} · {{ $a->name }}</option>@endforeach
                                </select></div>
                        @endforeach
                        <p class="help-text md:col-span-2">Komisi sales yang ikut dibayar mendebit 2105 Hutang Insentif Sales (bebannya sudah dicatat saat komisi terbentuk).</p>
                    </div>
                </div>
                <button class="btn-primary">Simpan pengaturan</button>
            </form>

        @elseif($tab === 'schedules')
            @foreach($schedules->push(new WorkSchedule(['name' => '', 'check_in' => '08:00', 'check_out' => '17:00', 'late_tolerance' => 10, 'work_days' => [1, 2, 3, 4, 5]])) as $s)
                <div class="card">
                    <form method="POST" action="{{ $s->exists ? route('hr.settings.schedules.update', $s) : route('hr.settings.schedules.store') }}" class="card-body grid gap-3 md:grid-cols-4 items-end">
                        @csrf @if($s->exists) @method('PUT') @endif
                        <div class="md:col-span-4 text-sm font-semibold">{{ $s->exists ? $s->name : 'Jadwal baru' }}</div>
                        <div><label class="label">Nama</label><input name="name" value="{{ $s->name }}" class="input" required></div>
                        <div><label class="label">Jam masuk</label><input type="time" name="check_in" value="{{ substr($s->check_in, 0, 5) }}" class="input" required></div>
                        <div><label class="label">Jam pulang</label><input type="time" name="check_out" value="{{ substr($s->check_out, 0, 5) }}" class="input" required></div>
                        <div><label class="label">Toleransi telat (menit)</label><input type="number" min="0" max="240" name="late_tolerance" value="{{ $s->late_tolerance }}" class="input" required></div>
                        <div class="md:col-span-3 flex flex-wrap gap-3 text-sm">
                            @foreach(WorkSchedule::DAY_LABELS as $d => $l)<label class="flex items-center gap-1"><input type="checkbox" name="work_days[]" value="{{ $d }}" @checked(in_array($d, $s->work_days ?? []))> {{ $l }}</label>@endforeach
                        </div>
                        <div class="flex gap-2"><button class="btn-primary btn-sm">{{ $s->exists ? 'Simpan' : 'Tambah' }}</button></div>
                    </form>
                    @if($s->exists)
                        <form method="POST" action="{{ route('hr.settings.schedules.destroy', $s) }}" class="px-6 pb-4">@csrf @method('DELETE')<button class="btn-ghost btn-sm" onclick="return confirm('Hapus jadwal ini?')">Hapus jadwal</button></form>
                    @endif
                </div>
            @endforeach

        @elseif($tab === 'offices')
            <p class="text-sm text-surface-500">Karyawan bermode "Wajib di radius kantor" hanya bisa absen dalam radius salah satu lokasi aktif. Ambil koordinat dari Google Maps (klik kanan titik → salin angka).</p>
            @foreach($offices->push(new \App\Models\Hr\OfficeLocation(['radius' => 100, 'is_active' => true])) as $o)
                <div class="card">
                    <form method="POST" action="{{ $o->exists ? route('hr.settings.offices.update', $o) : route('hr.settings.offices.store') }}" class="card-body grid gap-3 md:grid-cols-6 items-end">
                        @csrf @if($o->exists) @method('PUT') @endif
                        <div class="md:col-span-2"><label class="label">{{ $o->exists ? 'Nama' : 'Lokasi baru' }}</label><input name="name" value="{{ $o->name }}" class="input" required></div>
                        <div><label class="label">Latitude</label><input name="latitude" value="{{ $o->latitude }}" class="input" required></div>
                        <div><label class="label">Longitude</label><input name="longitude" value="{{ $o->longitude }}" class="input" required></div>
                        <div><label class="label">Radius (m)</label><input type="number" min="10" max="5000" name="radius" value="{{ $o->radius }}" class="input" required></div>
                        <div class="flex items-center gap-2"><input type="hidden" name="is_active" value="0"><label class="flex items-center gap-1 text-sm"><input type="checkbox" name="is_active" value="1" @checked($o->is_active)> Aktif</label><button class="btn-primary btn-sm">{{ $o->exists ? 'Simpan' : 'Tambah' }}</button></div>
                    </form>
                    @if($o->exists)
                        <div class="px-6 pb-4 flex gap-2">
                            <a href="https://www.google.com/maps?q={{ $o->latitude }},{{ $o->longitude }}" target="_blank" rel="noopener" class="btn-ghost btn-sm">Lihat di peta</a>
                            <form method="POST" action="{{ route('hr.settings.offices.destroy', $o) }}">@csrf @method('DELETE')<button class="btn-ghost btn-sm" onclick="return confirm('Hapus lokasi ini?')">Hapus</button></form>
                        </div>
                    @endif
                </div>
            @endforeach

        @elseif($tab === 'leave-types')
            @foreach($leaveTypes->push(new LeaveType(['is_paid' => true, 'is_active' => true, 'attendance_status' => 'leave'])) as $t)
                <div class="card">
                    <form method="POST" action="{{ $t->exists ? route('hr.settings.leave-types.update', $t) : route('hr.settings.leave-types.store') }}" class="card-body grid gap-3 md:grid-cols-6 items-end">
                        @csrf @if($t->exists) @method('PUT') @endif
                        <div class="md:col-span-2"><label class="label">{{ $t->exists ? 'Nama' : 'Jenis baru' }}</label><input name="name" value="{{ $t->name }}" class="input" required></div>
                        <div><label class="label">Kode</label><input name="code" value="{{ $t->code }}" class="input" required maxlength="10"></div>
                        <div><label class="label">Dicatat sebagai</label><select name="attendance_status" class="input">@foreach(LeaveType::ATTENDANCE_STATUSES as $k => $l)<option value="{{ $k }}" @selected($t->attendance_status === $k)>{{ $l }}</option>@endforeach</select></div>
                        <div><label class="label">Kuota / tahun</label><input type="number" min="0" name="annual_quota" value="{{ $t->annual_quota }}" class="input" placeholder="tanpa kuota"></div>
                        <div><button class="btn-primary btn-sm w-full">{{ $t->exists ? 'Simpan' : 'Tambah' }}</button></div>
                        <div class="md:col-span-6 flex flex-wrap gap-4 text-sm">
                            <label class="flex items-center gap-1"><input type="checkbox" name="is_paid" value="1" @checked($t->is_paid)> Tetap dibayar</label>
                            <label class="flex items-center gap-1"><input type="checkbox" name="requires_attachment" value="1" @checked($t->requires_attachment)> Wajib lampiran</label>
                            <label class="flex items-center gap-1"><input type="checkbox" name="is_active" value="1" @checked($t->is_active)> Aktif</label>
                        </div>
                    </form>
                </div>
            @endforeach

        @elseif($tab === 'components')
            <p class="text-sm text-surface-500">Nominal per karyawan diisi di Data Karyawan. "Tetap" ikut diprorata bila karyawan masuk/berhenti di tengah bulan; "per hari hadir" dikali jumlah hari hadir.</p>
            @foreach($components->push(new PayrollComponent(['type' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true, 'is_active' => true])) as $c)
                <div class="card">
                    <form method="POST" action="{{ $c->exists ? route('hr.settings.components.update', $c) : route('hr.settings.components.store') }}" class="card-body grid gap-3 md:grid-cols-5 items-end">
                        @csrf @if($c->exists) @method('PUT') @endif
                        <div class="md:col-span-2"><label class="label">{{ $c->exists ? 'Nama' : 'Komponen baru' }}</label><input name="name" value="{{ $c->name }}" class="input" required></div>
                        <div><label class="label">Jenis</label><select name="type" class="input"><option value="earning" @selected($c->type === 'earning')>Pendapatan</option><option value="deduction" @selected($c->type === 'deduction')>Potongan</option></select></div>
                        <div><label class="label">Perhitungan</label><select name="calculation" class="input">@foreach(PayrollComponent::CALCULATIONS as $k => $l)<option value="{{ $k }}" @selected($c->calculation === $k)>{{ $l }}</option>@endforeach</select></div>
                        <div><button class="btn-primary btn-sm w-full">{{ $c->exists ? 'Simpan' : 'Tambah' }}</button></div>
                        <div class="md:col-span-5 flex flex-wrap gap-4 text-sm">
                            <label class="flex items-center gap-1"><input type="checkbox" name="is_taxable" value="1" @checked($c->is_taxable)> Objek PPh 21</label>
                            <label class="flex items-center gap-1"><input type="checkbox" name="in_overtime_base" value="1" @checked($c->in_overtime_base)> Tunjangan tetap (dasar lembur, potongan alpa & BPJS)</label>
                            <label class="flex items-center gap-1"><input type="checkbox" name="is_active" value="1" @checked($c->is_active)> Aktif</label>
                        </div>
                    </form>
                </div>
            @endforeach

        @elseif($tab === 'holidays')
            <div class="card">
                <form method="POST" action="{{ route('hr.settings.holidays.store') }}" class="card-body flex flex-wrap items-end gap-3">
                    @csrf
                    <div><label class="label">Tanggal</label><input type="date" name="date" class="input" required></div>
                    <div class="flex-1 min-w-[12rem]"><label class="label">Keterangan</label><input name="name" class="input" required placeholder="mis. Idul Fitri, cuti bersama"></div>
                    <button class="btn-primary">Tambah hari libur</button>
                </form>
            </div>
            <div class="card">
                <div class="card-header flex items-center justify-between"><h3 class="card-title">Hari libur {{ $year }}</h3>
                    <div class="flex gap-2"><a href="{{ route('hr.settings', ['tab' => 'holidays', 'year' => $year - 1]) }}" class="btn-ghost btn-sm">{{ $year - 1 }}</a><a href="{{ route('hr.settings', ['tab' => 'holidays', 'year' => $year + 1]) }}" class="btn-ghost btn-sm">{{ $year + 1 }}</a></div></div>
                <table class="table"><tbody>
                    @forelse($holidays as $h)
                        <tr><td class="whitespace-nowrap">{{ $h->date->locale('id')->translatedFormat('l, d F Y') }}</td><td>{{ $h->name }}</td>
                            <td class="w-10"><form method="POST" action="{{ route('hr.settings.holidays.destroy', $h) }}">@csrf @method('DELETE')<button class="btn-ghost btn-sm" title="Hapus">✕</button></form></td></tr>
                    @empty
                        <tr><td class="text-sm text-surface-500">Belum ada hari libur. Hari libur tidak dihitung hari kerja (tidak ditandai alpa, tidak memotong kuota cuti).</td></tr>
                    @endforelse
                </tbody></table>
            </div>
        @endif
    </div>
</x-app-layout>
