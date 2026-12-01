@php use App\Models\Hr\EmployeeLoan; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Pinjaman Saya</h2>
            <p class="page-subtitle">Ajukan pinjaman (kasbon) ke perusahaan. Setelah disetujui HR & dicairkan, cicilan dipotong otomatis dari gaji tiap bulan sampai lunas.</p>
        </div>
    </x-slot>

    <div class="max-w-5xl space-y-6">
        @include('hr._flash')

        @if($employee)
            <div class="card" x-data="{ amount: {{ (int) old('amount', 0) }}, tenor: {{ (int) old('tenor', 6) }} }">
                <div class="card-header"><h3 class="card-title">Ajukan pinjaman</h3></div>
                <form method="POST" action="{{ route('my-loans.store') }}" class="card-body grid gap-4 md:grid-cols-3">
                    @csrf
                    <div><label class="label">Nominal (Rp)</label><input type="number" name="amount" min="10000" step="1000" x-model.number="amount" class="input" required></div>
                    <div><label class="label">Dicicil berapa bulan</label><input type="number" name="tenor" min="1" max="{{ $maxTenor }}" x-model.number="tenor" class="input" required></div>
                    <div class="flex items-end"><p class="text-sm" x-show="amount >= 10000 && tenor >= 1">Perkiraan cicilan:
                        <b x-text="'Rp ' + (Math.ceil(amount / tenor / 1000) * 1000).toLocaleString('id-ID')"></b> / bulan</p></div>
                    <div class="md:col-span-3"><label class="label">Keperluan</label><textarea name="reason" rows="2" class="input" required maxlength="1000">{{ old('reason') }}</textarea></div>
                    <div><button class="btn-primary">Kirim pengajuan</button></div>
                    <p class="help-text md:col-span-3">HR bisa menyesuaikan nominal, cicilan dan bulan mulai saat menyetujui. Cicilan tidak memotong melebihi gaji bersih bulan itu.</p>
                </form>
            </div>
        @else
            <div class="card"><div class="card-body text-sm">Data kepegawaian Anda belum diatur HR.</div></div>
        @endif

        @forelse($loans as $loan)
            <div class="card">
                <div class="card-header flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="card-title">{{ $loan->loan_number }}</h3>
                        <p class="text-xs text-surface-500">Diajukan {{ $loan->created_at->locale('id')->translatedFormat('d M Y') }} — {{ $loan->reason }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="{{ EmployeeLoan::STATUS_TONES[$loan->status] ?? 'badge-gray' }}">{{ $loan->statusLabel() }}</span>
                        @if($loan->status === 'pending')
                            <form method="POST" action="{{ route('my-loans.cancel', $loan) }}">@csrf<button class="btn-ghost btn-sm" onclick="return confirm('Batalkan pengajuan pinjaman ini?')">Batalkan</button></form>
                        @endif
                    </div>
                </div>
                <div class="card-body">
                    @if($loan->review_note)<p class="mb-3 text-sm text-surface-600 dark:text-surface-300">Catatan HR: {{ $loan->review_note }}</p>@endif
                    @if(in_array($loan->status, ['rejected', 'canceled']))
                        <p class="text-sm">Pinjaman {{ rupiah($loan->amount) }} · {{ $loan->requested_tenor }} bulan.</p>
                    @else
                        @include('hr.loans._detail', ['loan' => $loan, 'schedule' => $schedules[$loan->id] ?? []])
                    @endif
                </div>
            </div>
        @empty
            <div class="card"><div class="card-body text-sm text-surface-500">Belum ada pinjaman.</div></div>
        @endforelse
    </div>
</x-app-layout>
