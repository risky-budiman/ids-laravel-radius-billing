@php use App\Models\Hr\Attendance; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Absensi {{ $user->name }}</h2>
            <p class="page-subtitle">{{ $month->locale('id')->translatedFormat('F Y') }} · {{ $user->employee?->schedule?->name ?? 'jadwal bawaan Senin–Jumat' }}</p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('hr.attendance.index', ['view' => 'month', 'month' => $month->format('Y-m')]) }}" class="btn-secondary btn-sm">← Rekap bulanan</a>
            <form method="GET" class="flex gap-2"><input type="month" name="month" value="{{ $month->format('Y-m') }}" class="input w-auto"><button class="btn-secondary btn-sm">Lihat</button></form>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">Isi / koreksi manual</h3></div>
            <div class="card-body">
                @include('hr.attendance._manual', ['userId' => $user->id, 'dateValue' => now()->toDateString(), 'row' => null])
                <p class="help-text mt-2">Tanggal yang sudah ada datanya akan ditimpa. Setiap koreksi tercatat di Log Aktivitas.</p>
            </div>
        </div>

        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Tanggal</th><th>Status</th><th>Masuk</th><th>Pulang</th><th>Lokasi</th><th>Foto</th><th>Keterangan</th></tr></thead>
                    <tbody>
                        @forelse($rows as $r)
                            <tr class="align-top">
                                <td class="whitespace-nowrap">{{ $r->date->locale('id')->translatedFormat('D, d M') }}</td>
                                <td><span class="{{ Attendance::STATUS_TONES[$r->status] ?? 'badge-gray' }}">{{ $r->statusLabel() }}</span></td>
                                <td>{{ $r->check_in_at?->format('H:i') ?? '—' }}@if($r->late_minutes)<span class="block text-xs text-amber-600">telat {{ $r->late_minutes }} mnt</span>@endif</td>
                                <td>{{ $r->check_out_at?->format('H:i') ?? '—' }}@if($r->early_minutes)<span class="block text-xs text-amber-600">cepat {{ $r->early_minutes }} mnt</span>@endif</td>
                                <td class="text-xs">@if($r->check_in_lat)<a href="https://www.google.com/maps?q={{ $r->check_in_lat }},{{ $r->check_in_lng }}" target="_blank" rel="noopener" class="text-primary-600 hover:underline">{{ $r->office?->name ?? 'Luar kantor' }}</a>@if($r->check_in_distance !== null) · ±{{ $r->check_in_distance }} m @endif<span class="block text-surface-500">{{ $r->source }}</span>@else<span class="text-surface-500">{{ $r->source }}</span>@endif</td>
                                <td class="whitespace-nowrap">
                                    @if($r->check_in_photo)<a href="{{ route('hr.files.attendance', [$r, 'in']) }}" target="_blank" class="text-xs text-primary-600 hover:underline">masuk</a>@endif
                                    @if($r->check_out_photo)<a href="{{ route('hr.files.attendance', [$r, 'out']) }}" target="_blank" class="text-xs text-primary-600 hover:underline ml-1">pulang</a>@endif
                                </td>
                                <td class="text-xs">{{ $r->note }}@if($r->editor)<span class="block text-surface-500">dikoreksi {{ $r->editor->name }}</span>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-8 text-center text-sm text-surface-500">Belum ada data bulan ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
