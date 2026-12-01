<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Data Karyawan</h2>
            <p class="page-subtitle">Setiap akun staf (Kelola Staf) bisa diberi data kepegawaian: jabatan, jadwal & mode absen, gaji pokok, tunjangan, BPJS dan PTKP.</p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')
        <form method="GET" class="flex gap-2 max-w-md">
            <input type="search" name="q" value="{{ $q }}" placeholder="Cari nama / email" class="input">
            <button class="btn-secondary">Cari</button>
        </form>

        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Nama</th><th>Role</th><th>Jabatan</th><th>Jadwal & absen</th><th class="text-right">Gaji pokok</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @forelse($users as $u)
                            @php $e = $u->employee; @endphp
                            <tr>
                                <td><span class="font-medium">{{ $u->name }}</span><span class="block text-xs text-surface-500">{{ $e?->employee_number ?? $u->email }}</span></td>
                                <td class="text-sm">{{ $roles[$u->role] ?? $u->role }}</td>
                                <td class="text-sm">{{ $e?->position ?? '—' }}@if($e?->department)<span class="block text-xs text-surface-500">{{ $e->department }}</span>@endif</td>
                                <td class="text-xs">{{ $e?->schedule?->name ?? '—' }}@if($e)<span class="block text-surface-500">{{ \App\Models\Hr\Employee::ATTENDANCE_MODES[$e->attendance_mode] ?? '' }}</span>@endif</td>
                                <td class="text-right">{{ $e ? rupiah($e->base_salary) : '—' }}</td>
                                <td>
                                    @if(! $e)<span class="badge-gray">Belum diatur</span>
                                    @elseif(! $e->is_active || ! $u->is_active)<span class="badge-danger">Nonaktif</span>
                                    @else<span class="badge-success">Aktif</span>@if(! $e->payroll_enabled)<span class="block text-xs text-surface-500">tanpa penggajian</span>@endif
                                    @endif
                                </td>
                                <td class="whitespace-nowrap">
                                    <a href="{{ route('hr.employees.edit', $u) }}" class="btn-secondary btn-sm">{{ $e ? 'Ubah' : 'Atur' }}</a>
                                    @if($e)<a href="{{ route('hr.attendance.show', $u) }}" class="btn-ghost btn-sm">Absensi</a>@endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-8 text-center text-sm text-surface-500">Tidak ada staf.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($users->hasPages())<div class="card-body">{{ $users->links() }}</div>@endif
        </div>
    </div>
</x-app-layout>
