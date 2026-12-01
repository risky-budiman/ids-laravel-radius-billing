@php
    use App\Models\Hr\EmployeeLoan;
    use App\Services\Hr\LoanService;
    $base = (float) ($loan->user?->employee?->base_salary ?? 0);
    $defaultStart = now()->day > 20 ? LoanService::addMonths(now()->format('Y-m'), 1) : now()->format('Y-m');
@endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>{{ $loan->loan_number }} — {{ $loan->user?->name }} <span class="{{ EmployeeLoan::STATUS_TONES[$loan->status] ?? 'badge-gray' }} align-middle">{{ $loan->statusLabel() }}</span></h2>
            <p class="page-subtitle">Diajukan {{ $loan->created_at->locale('id')->translatedFormat('d M Y') }} — {{ $loan->reason }}
                @if($loan->reviewer) · diputuskan {{ $loan->reviewer->name }}@endif @if($loan->review_note) ({{ $loan->review_note }})@endif</p>
        </div>
    </x-slot>

    <div class="max-w-5xl space-y-6">
        @include('hr._flash')
        <a href="{{ route('hr.loans.index') }}" class="btn-secondary btn-sm">← Semua pinjaman</a>

        @if($otherOpen->isNotEmpty())
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
                {{ $loan->user->name }} masih punya pinjaman berjalan: @foreach($otherOpen as $o)<a href="{{ route('hr.loans.show', $o) }}" class="underline">{{ $o->loan_number }}</a> (sisa {{ rupiah($o->remaining()) }}, cicilan {{ rupiah($o->installment) }})@if(! $loop->last), @endif @endforeach.
            </div>
        @endif

        {{-- 1. Persetujuan --}}
        @if($loan->status === 'pending')
            <div class="card" x-data="{ amount: {{ (int) $loan->amount }}, installment: {{ (int) $loan->installment }} }">
                <div class="card-header"><h3 class="card-title">Persetujuan</h3></div>
                <form method="POST" action="{{ route('hr.loans.approve', $loan) }}" class="card-body grid gap-4 md:grid-cols-4 items-end">
                    @csrf
                    <div><label class="label">Nominal disetujui</label><input type="number" name="amount" min="10000" step="1000" x-model.number="amount" class="input" required></div>
                    <div><label class="label">Cicilan / bulan</label><input type="number" name="installment" min="1000" step="1000" x-model.number="installment" class="input" required></div>
                    <div><label class="label">Mulai dipotong gaji</label><input type="month" name="start_period" value="{{ $defaultStart }}" min="{{ now()->format('Y-m') }}" class="input" required></div>
                    <div><label class="label">Catatan</label><input name="note" class="input" maxlength="500"></div>
                    <div class="md:col-span-4 text-sm text-surface-600 dark:text-surface-300" x-show="installment > 0">
                        Lunas dalam <b x-text="Math.ceil(amount / installment)"></b> kali potong gaji
                        (cicilan terakhir <span x-text="'Rp ' + ((amount % installment) || installment).toLocaleString('id-ID')"></span>).
                        @if($base > 0) Cicilan = <b x-text="Math.round(installment / {{ $base }} * 100) + '%'"></b> dari gaji pokok {{ rupiah($base) }}.@endif
                        Diajukan: {{ rupiah($loan->amount) }} dalam {{ $loan->requested_tenor }} bulan.
                    </div>
                    <div class="md:col-span-4 flex flex-wrap gap-2">
                        <button class="btn-primary">Setujui</button>
                    </div>
                </form>
                <form method="POST" action="{{ route('hr.loans.reject', $loan) }}" class="px-6 pb-5 flex gap-2" onsubmit="const n = prompt('Alasan penolakan:'); if (!n) return false; this.note.value = n;">
                    @csrf <input type="hidden" name="note"><button class="btn-ghost btn-sm">Tolak</button>
                </form>
            </div>
        @endif

        {{-- 2. Pencairan --}}
        @if($loan->status === 'approved')
            <div class="card">
                <div class="card-header"><h3 class="card-title">Pencairan dana</h3></div>
                @if($canFinance)
                    <form method="POST" action="{{ route('hr.loans.disburse', $loan) }}" class="card-body flex flex-wrap items-end gap-3">
                        @csrf
                        <div><label class="label">Dari rekening</label>
                            <select name="bank_account_id" class="input" required>@foreach($banks as $b)<option value="{{ $b->id }}">{{ $b->bank_name }} — {{ $b->account_name }} ({{ rupiah($b->balance) }})</option>@endforeach</select></div>
                        <div><label class="label">Tanggal</label><input type="date" name="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="input" required></div>
                        <button class="btn-success" onclick="return confirm('Cairkan {{ rupiah($loan->amount) }} ke {{ $loan->user?->name }}? Saldo rekening berkurang & jurnal Piutang Karyawan dibuat.')">Cairkan {{ rupiah($loan->amount) }}</button>
                    </form>
                @else
                    <div class="card-body text-sm text-surface-500">Menunggu administrator mencairkan dana.</div>
                @endif
                <form method="POST" action="{{ route('hr.loans.cancel', $loan) }}" class="px-6 pb-5">@csrf<button class="btn-ghost btn-sm" onclick="return confirm('Batalkan pinjaman ini?')">Batalkan pinjaman</button></form>
            </div>
        @endif

        {{-- 3. Ringkasan & jadwal --}}
        <div class="card"><div class="card-body">@include('hr.loans._detail', ['loan' => $loan, 'schedule' => $schedule])</div></div>

        {{-- 4. Pembayaran tunai & ubah cicilan --}}
        @if($loan->status === 'active')
            <div class="grid gap-6 md:grid-cols-2">
                <div class="card">
                    <div class="card-header"><h3 class="card-title">Catat pembayaran tunai / transfer</h3></div>
                    @if($canFinance)
                        <form method="POST" action="{{ route('hr.loans.payments.store', $loan) }}" class="card-body space-y-3">
                            @csrf
                            <div><label class="label">Nominal (maks. sisa {{ rupiah($loan->remaining()) }})</label>
                                <input type="number" name="amount" min="1" max="{{ (int) $loan->remaining() }}" step="1" value="{{ (int) $loan->remaining() }}" class="input" required></div>
                            <div><label class="label">Masuk ke rekening</label>
                                <select name="bank_account_id" class="input" required>@foreach($banks as $b)<option value="{{ $b->id }}">{{ $b->bank_name }} — {{ $b->account_name }}</option>@endforeach</select></div>
                            <div><label class="label">Tanggal</label><input type="date" name="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="input" required></div>
                            <div><label class="label">Catatan</label><input name="note" class="input" maxlength="255" placeholder="mis. pelunasan dipercepat"></div>
                            <button class="btn-primary">Simpan pembayaran</button>
                        </form>
                    @else
                        <div class="card-body text-sm text-surface-500">Pembayaran tunai dicatat oleh administrator.</div>
                    @endif
                </div>
                <div class="card">
                    <div class="card-header"><h3 class="card-title">Ubah cicilan</h3></div>
                    <form method="POST" action="{{ route('hr.loans.terms', $loan) }}" class="card-body space-y-3">
                        @csrf
                        <div><label class="label">Cicilan / bulan</label><input type="number" name="installment" min="1000" step="1000" value="{{ (int) $loan->installment }}" class="input" required></div>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_paused" value="1" @checked($loan->is_paused)> Tunda potongan gaji sementara</label>
                        <p class="help-text">Berlaku untuk penggajian yang dihitung setelah ini (draf yang sudah ada: klik Hitung ulang).</p>
                        <button class="btn-secondary">Simpan</button>
                    </form>
                </div>
            </div>
        @endif
    </div>
</x-app-layout>
