@php use App\Models\Hr\Attendance; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Rekap Absensi</h2>
            <p class="page-subtitle">{{ $date->locale('id')->translatedFormat('l, d F Y') }}{{ $isHoliday ? ' · hari libur' : '' }}</p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')
        <div class="flex flex-wrap items-center justify-between gap-3">
            @include('hr.attendance._tabs', ['active' => 'day'])
            <form method="GET" class="flex gap-2"><input type="date" name="date" value="{{ $date->toDateString() }}" class="input w-auto"><button class="btn-secondary btn-sm">Lihat</button></form>
        </div>

        @php
            $counts = ['present' => 0, 'late' => 0, 'leave' => 0, 'absent' => 0, 'none' => 0];
            foreach ($employees as $e) {
                $r = $rows[$e->user_id] ?? null;
                if (! $r) { if ($calendar->isWorkDay($e->schedule, $date) && $e->employedOn($date)) $counts['none']++; continue; }
                if (in_array($r->status, ['present', 'duty'])) { $counts['present']++; if ($r->late_minutes) $counts['late']++; }
                elseif ($r->status === 'absent') $counts['absent']++;
                elseif ($r->status !== 'off') $counts['leave']++;
            }
        @endphp
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-5">
            @foreach(['present' => 'Hadir', 'late' => 'Terlambat', 'leave' => 'Cuti/izin/sakit', 'absent' => 'Alpa', 'none' => 'Belum absen'] as $k => $l)
                <div class="card"><div class="card-body"><p class="text-xs text-surface-500">{{ $l }}</p><p class="text-2xl font-semibold">{{ $counts[$k] }}</p></div></div>
            @endforeach
        </div>

        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Karyawan</th><th>Status</th><th>Masuk</th><th>Pulang</th><th>Lokasi</th><th>Foto</th><th></th></tr></thead>
                        @forelse($employees as $e)
                            @php $r = $rows[$e->user_id] ?? null; $workDay = $calendar->isWorkDay($e->schedule, $date) && $e->employedOn($date); @endphp
                            <tbody x-data="{ edit: false }">
                            <tr class="align-top">
                                <td><a href="{{ route('hr.attendance.show', $e->user) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $e->user->name }}</a><span class="block text-xs text-surface-500">{{ $e->position }}</span></td>
                                <td>
                                    @if($r)<span class="{{ Attendance::STATUS_TONES[$r->status] ?? 'badge-gray' }}">{{ $r->statusLabel() }}</span>
                                    @elseif($workDay)<span class="badge-gray">Belum absen</span>
                                    @else<span class="text-xs text-surface-500">Bukan hari kerja</span>@endif
                                    @if($r?->edited_by)<span class="block text-xs text-surface-500">dikoreksi</span>@endif
                                </td>
                                <td>{{ $r?->check_in_at?->format('H:i') ?? '—' }}@if($r?->late_minutes)<span class="block text-xs text-amber-600">telat {{ $r->late_minutes }} mnt</span>@endif</td>
                                <td>{{ $r?->check_out_at?->format('H:i') ?? '—' }}@if($r?->early_minutes)<span class="block text-xs text-amber-600">cepat {{ $r->early_minutes }} mnt</span>@endif</td>
                                <td class="text-xs">
                                    @if($r?->check_in_lat)
                                        <a href="https://www.google.com/maps?q={{ $r->check_in_lat }},{{ $r->check_in_lng }}" target="_blank" rel="noopener" class="text-primary-600 hover:underline">{{ $r->office?->name ?? 'Luar kantor' }}</a>
                                        @if($r->check_in_distance !== null)<span class="block text-surface-500">±{{ $r->check_in_distance }} m · {{ $r->source }}</span>@endif
                                    @else <span class="text-surface-500">{{ $r?->source === 'manual' ? 'manual' : '—' }}</span> @endif
                                </td>
                                <td class="whitespace-nowrap">
                                    @if($r?->check_in_photo)<a href="{{ route('hr.files.attendance', [$r, 'in']) }}" target="_blank"><img src="{{ route('hr.files.attendance', [$r, 'in']) }}" class="inline h-10 w-10 rounded object-cover" alt="Masuk" loading="lazy"></a>@endif
                                    @if($r?->check_out_photo)<a href="{{ route('hr.files.attendance', [$r, 'out']) }}" target="_blank"><img src="{{ route('hr.files.attendance', [$r, 'out']) }}" class="inline h-10 w-10 rounded object-cover" alt="Pulang" loading="lazy"></a>@endif
                                </td>
                                <td><button type="button" class="btn-ghost btn-sm" @click="edit = !edit">Ubah</button></td>
                            </tr>
                            <tr x-cloak x-show="edit">
                                <td colspan="7" class="bg-surface-50 dark:bg-surface-800/50">
                                    @include('hr.attendance._manual', ['userId' => $e->user_id, 'dateValue' => $date->toDateString(), 'row' => $r])
                                </td>
                            </tr>
                            </tbody>
                        @empty
                            <tbody><tr><td colspan="7" class="py-8 text-center text-sm text-surface-500">Belum ada karyawan aktif. Atur di Data Karyawan.</td></tr></tbody>
                        @endforelse
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
