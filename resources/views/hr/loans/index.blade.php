@php
    use App\Models\Hr\EmployeeLoan;
    $tabs = ['open' => 'Perlu tindakan & berjalan', 'pending' => 'Menunggu', 'active' => 'Berjalan', 'paid_off' => 'Lunas', 'all' => 'Semua'];
@endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Pinjaman Karyawan</h2>
            <p class="page-subtitle">Kasbon/pinjaman: disetujui HR → dicairkan dari kas/bank → dicicil otomatis lewat potongan gaji sampai lunas.</p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Sisa piutang karyawan</p><p class="text-lg font-semibold">{{ rupiah($outstanding) }}</p></div></div>
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Pinjaman berjalan</p><p class="text-2xl font-semibold">{{ $activeCount }}</p></div></div>
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Menunggu persetujuan / pencairan</p><p class="text-2xl font-semibold">{{ $pendingCount }}</p></div></div>
        </div>

        <div class="card" x-data="{ open: false, amount: 0, tenor: 6 }">
            <div class="card-header flex items-center justify-between"><h3 class="card-title">Catat pinjaman untuk karyawan</h3>
                <button type="button" class="btn-secondary btn-sm" @click="open = !open" x-text="open ? 'Tutup' : 'Buka form'"></button></div>
            <form x-show="open" x-cloak method="POST" action="{{ route('hr.loans.store') }}" class="card-body grid gap-4 md:grid-cols-4">
                @csrf
                <div class="md:col-span-2"><label class="label">Karyawan</label>
                    <select name="user_id" class="input" required>@foreach($employees as $e)<option value="{{ $e->user_id }}">{{ $e->user->name }}{{ $e->position ? ' — ' . $e->position : '' }}</option>@endforeach</select></div>
                <div><label class="label">Nominal (Rp)</label><input type="number" name="amount" min="10000" step="1000" x-model.number="amount" class="input" required></div>
                <div><label class="label">Lama cicilan (bulan)</label><input type="number" name="tenor" min="1" max="{{ \App\Services\Hr\LoanService::MAX_TENOR }}" x-model.number="tenor" class="input" required>
                    <p class="help-text" x-show="amount >= 10000 && tenor >= 1">≈ <span x-text="'Rp ' + (Math.ceil(amount / tenor / 1000) * 1000).toLocaleString('id-ID')"></span> / bulan</p></div>
                <div class="md:col-span-3"><label class="label">Keperluan</label><input name="reason" class="input" required maxlength="1000"></div>
                <div class="flex items-end"><button class="btn-primary w-full">Catat</button></div>
            </form>
        </div>

        <div class="flex flex-wrap gap-2">
            @foreach($tabs as $k => $l)<a href="{{ route('hr.loans.index', ['status' => $k]) }}" class="{{ $status === $k ? 'btn-primary' : 'btn-secondary' }} btn-sm">{{ $l }}</a>@endforeach
        </div>

        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>No. / karyawan</th><th class="text-right">Pokok</th><th class="text-right">Cicilan</th><th>Terbayar</th><th class="text-right">Sisa</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($loans as $loan)
                            @php $paid = $loan->paidAmount(); $pct = $loan->amount > 0 ? min(100, round($paid / $loan->amount * 100)) : 0; @endphp
                            <tr>
                                <td><a href="{{ route('hr.loans.show', $loan) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $loan->loan_number }}</a>
                                    <span class="block text-xs text-surface-500">{{ $loan->user?->name }}</span></td>
                                <td class="text-right">{{ rupiah($loan->amount) }}</td>
                                <td class="text-right">{{ rupiah($loan->installment) }}</td>
                                <td class="min-w-[8rem]"><div class="h-2 rounded-full bg-surface-200 dark:bg-surface-700"><div class="h-2 rounded-full bg-emerald-500" style="width: {{ $pct }}%"></div></div>
                                    <span class="text-xs text-surface-500">{{ rupiah($paid) }} ({{ $pct }}%)</span></td>
                                <td class="text-right font-semibold">{{ in_array($loan->status, ['active', 'paid_off']) ? rupiah($loan->remaining()) : '—' }}</td>
                                <td><span class="{{ EmployeeLoan::STATUS_TONES[$loan->status] ?? 'badge-gray' }}">{{ $loan->statusLabel() }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-8 text-center text-sm text-surface-500">Tidak ada pinjaman.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($loans->hasPages())<div class="card-body">{{ $loans->links() }}</div>@endif
        </div>
    </div>
</x-app-layout>
