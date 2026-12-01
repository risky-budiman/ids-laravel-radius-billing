<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Rekap Absensi Bulanan</h2>
            <p class="page-subtitle">{{ $month->locale('id')->translatedFormat('F Y') }} · hari kerja dihitung sampai hari ini.</p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')
        <div class="flex flex-wrap items-center justify-between gap-3">
            @include('hr.attendance._tabs', ['active' => 'month'])
            <form method="GET" class="flex gap-2">
                <input type="hidden" name="view" value="month">
                <input type="month" name="month" value="{{ $month->format('Y-m') }}" class="input w-auto">
                <button class="btn-secondary btn-sm">Lihat</button>
                <button name="export" value="csv" class="btn-ghost btn-sm">Unduh CSV</button>
            </form>
        </div>

        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Karyawan</th><th class="text-right">Hari kerja</th><th class="text-right">Hadir</th><th class="text-right">Terlambat</th><th class="text-right">Cuti/izin/sakit</th><th class="text-right">Alpa</th><th class="text-right">Tanpa absen pulang</th></tr></thead>
                    <tbody>
                        @forelse($recap as $r)
                            <tr>
                                <td><a href="{{ route('hr.attendance.show', ['user' => $r['employee']->user, 'month' => $month->format('Y-m')]) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $r['employee']->user->name }}</a>
                                    <span class="block text-xs text-surface-500">{{ $r['employee']->position }}</span></td>
                                <td class="text-right">{{ $r['work_days'] }}</td>
                                <td class="text-right">{{ $r['present'] }}</td>
                                <td class="text-right">{{ $r['late'] }}@if($r['late_minutes'])<span class="block text-xs text-surface-500">{{ $r['late_minutes'] }} mnt</span>@endif</td>
                                <td class="text-right">{{ $r['leave'] }}</td>
                                <td class="text-right {{ $r['absent'] ? 'text-rose-600 font-semibold' : '' }}">{{ $r['absent'] }}</td>
                                <td class="text-right">{{ $r['no_checkout'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-8 text-center text-sm text-surface-500">Belum ada karyawan aktif.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
