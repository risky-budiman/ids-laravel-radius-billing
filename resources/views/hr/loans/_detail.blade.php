{{-- Ringkasan pinjaman: pokok, cicilan, dibayar, sisa, progres, riwayat pembayaran & rencana cicilan sampai lunas.
     Variabel: $loan (EmployeeLoan, payments dimuat), $schedule (LoanService::schedule) --}}
@php
    use App\Models\Hr\EmployeeLoan;
    use App\Models\Hr\EmployeeLoanPayment;
    use App\Services\Hr\LoanService;
    $paid = $loan->paidAmount();
    $started = in_array($loan->status, ['active', 'paid_off'], true);
    $remaining = $started ? $loan->remaining() : $loan->amount;
    $pct = $loan->amount > 0 ? min(100, round($paid / $loan->amount * 100)) : 0;
    $running = $loan->amount;
    $last = collect($schedule)->last();
@endphp
<div class="space-y-4">
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div><p class="text-xs text-surface-500">Pokok pinjaman</p><p class="text-lg font-semibold">{{ rupiah($loan->amount) }}</p></div>
        <div><p class="text-xs text-surface-500">Cicilan / bulan</p><p class="text-lg font-semibold">{{ rupiah($loan->installment) }}</p>
            <p class="text-xs text-surface-500">{{ (int) ceil($loan->amount / max(1, $loan->installment)) }}× cicilan @if($loan->start_period) · mulai gaji {{ LoanService::periodLabel($loan->start_period) }}@endif</p></div>
        <div><p class="text-xs text-surface-500">Sudah dibayar</p><p class="text-lg font-semibold text-emerald-700 dark:text-emerald-400">{{ rupiah($paid) }}</p></div>
        <div><p class="text-xs text-surface-500">Sisa pinjaman</p><p class="text-lg font-semibold {{ $remaining > 0 ? 'text-rose-700 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400' }}">{{ rupiah($remaining) }}</p>
            @if($loan->status === 'paid_off')<p class="text-xs text-emerald-600">Lunas {{ $loan->paid_off_at?->locale('id')->translatedFormat('d M Y') }}</p>
            @elseif($last)<p class="text-xs text-surface-500">Perkiraan lunas: gaji {{ $last['label'] }}</p>@endif</div>
    </div>

    @if($started)
        <div>
            <div class="h-3 w-full overflow-hidden rounded-full bg-surface-200 dark:bg-surface-700"><div class="h-3 rounded-full bg-emerald-500" style="width: {{ $pct }}%"></div></div>
            <p class="mt-1 text-xs text-surface-500">{{ $pct }}% terbayar · rumus: sisa = pokok {{ rupiah($loan->amount) }} − total dibayar {{ rupiah($paid) }} = {{ rupiah($remaining) }}</p>
        </div>
    @endif
    @if($loan->is_paused && $loan->status === 'active')
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">Potongan gaji untuk pinjaman ini sedang <b>ditunda</b>.</div>
    @endif

    <div>
        <h4 class="text-sm font-semibold mb-2">Riwayat</h4>
        <div class="overflow-x-auto">
            <table class="table">
                <thead><tr><th>Tanggal</th><th>Keterangan</th><th class="text-right">Masuk / keluar</th><th class="text-right">Sisa pinjaman</th></tr></thead>
                <tbody>
                    @if($loan->disbursed_at)
                        <tr><td class="whitespace-nowrap">{{ $loan->disbursed_at->locale('id')->translatedFormat('d M Y') }}</td>
                            <td>Pencairan pinjaman{{ $loan->bankAccount ? ' dari ' . $loan->bankAccount->bank_name : '' }}</td>
                            <td class="text-right">{{ rupiah($loan->amount) }}</td><td class="text-right font-medium">{{ rupiah($loan->amount) }}</td></tr>
                    @endif
                    @foreach($loan->payments as $i => $p)
                        @php $running = round($running - $p->amount, 2); @endphp
                        <tr><td class="whitespace-nowrap">{{ $p->date->locale('id')->translatedFormat('d M Y') }}</td>
                            <td>{{ EmployeeLoanPayment::METHODS[$p->method] ?? $p->method }}@if($p->period) gaji {{ LoanService::periodLabel($p->period) }}@endif
                                @if($p->bankAccount)<span class="text-xs text-surface-500"> · {{ $p->bankAccount->bank_name }}</span>@endif
                                @if($p->note && $p->method !== 'payroll')<span class="block text-xs text-surface-500">{{ $p->note }}</span>@endif</td>
                            <td class="text-right text-emerald-700 dark:text-emerald-400">− {{ rupiah($p->amount) }}</td>
                            <td class="text-right font-medium">{{ rupiah($running) }}</td></tr>
                    @endforeach
                    @if(! $loan->disbursed_at)
                        <tr><td colspan="4" class="text-sm text-surface-500">Belum dicairkan.</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
    </div>

    @if($schedule)
        <div>
            <h4 class="text-sm font-semibold mb-2">Rencana cicilan sampai lunas <span class="font-normal text-xs text-surface-500">(dipotong dari gaji; cicilan terakhir menyesuaikan sisa)</span></h4>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>#</th><th>Gaji bulan</th><th class="text-right">Cicilan</th><th class="text-right">Sisa setelahnya</th></tr></thead>
                    <tbody>
                        @foreach($schedule as $i => $row)
                            <tr><td class="text-surface-500">{{ $i + 1 }}</td><td>{{ $row['label'] }}</td><td class="text-right">{{ rupiah($row['amount']) }}</td>
                                <td class="text-right {{ $row['remaining'] <= 0 ? 'font-semibold text-emerald-700 dark:text-emerald-400' : '' }}">{{ $row['remaining'] <= 0 ? 'LUNAS' : rupiah($row['remaining']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
