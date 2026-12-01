@php use App\Models\Hr\PayrollRun; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Gaji {{ $run->label() }} <span class="{{ PayrollRun::STATUS_TONES[$run->status] }} align-middle">{{ PayrollRun::STATUS_LABELS[$run->status] }}</span></h2>
            <p class="page-subtitle">
                @if($run->approved_at)Disetujui {{ $run->approver?->name }} {{ $run->approved_at->locale('id')->translatedFormat('d M Y H:i') }}.@endif
                @if($run->paid_at) Dibayar {{ $run->paid_at->locale('id')->translatedFormat('d M Y') }} dari {{ $run->bankAccount?->bank_name }} oleh {{ $run->payer?->name }}.@endif
            </p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')
        @if($run->status === 'draft' && $run->month()->endOfMonth()->isFuture())
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
                Bulan {{ $run->label() }} belum selesai: hari hadir, alpa, lembur & tunjangan per hari baru dihitung sampai hari ini. Klik <b>Hitung ulang</b> setelah akhir bulan sebelum menyetujui.
            </div>
        @endif

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Karyawan</p><p class="text-2xl font-semibold">{{ $run->payslips->count() }}</p></div></div>
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Total pendapatan</p><p class="text-lg font-semibold">{{ rupiah($run->total_gross) }}</p></div></div>
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Gaji bersih ditransfer</p><p class="text-lg font-semibold">{{ rupiah($run->total_net) }}</p></div></div>
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Biaya perusahaan (gaji + BPJS)</p><p class="text-lg font-semibold">{{ rupiah($run->total_company_cost) }}</p></div></div>
        </div>

        <div class="flex flex-wrap gap-2">
            <a href="{{ route('hr.payroll.index') }}" class="btn-secondary btn-sm">← Semua penggajian</a>
            <a href="{{ route('hr.payroll.export', $run) }}" class="btn-secondary btn-sm">Unduh daftar transfer (CSV)</a>
            @if($run->status === 'draft')
                <form method="POST" action="{{ route('hr.payroll.regenerate', $run) }}">@csrf<button class="btn-secondary btn-sm" onclick="return confirm('Hitung ulang semua slip dari data terbaru? Baris manual tetap dipertahankan.')">Hitung ulang</button></form>
                <form method="POST" action="{{ route('hr.payroll.destroy', $run) }}">@csrf @method('DELETE')<button class="btn-ghost btn-sm" onclick="return confirm('Hapus draf penggajian ini?')">Hapus draf</button></form>
            @endif
            @if($canFinalize && $run->status === 'draft')
                <form method="POST" action="{{ route('hr.payroll.approve', $run) }}">@csrf<button class="btn-primary btn-sm" onclick="return confirm('Setujui gaji {{ $run->label() }}? Jurnal beban gaji, BPJS, PPh 21 & utang gaji akan dibuat dan karyawan bisa melihat slipnya.')">Setujui & jurnal</button></form>
            @endif
            @if($canFinalize && $run->status === 'approved')
                <form method="POST" action="{{ route('hr.payroll.reopen', $run) }}">@csrf<button class="btn-ghost btn-sm" onclick="return confirm('Kembalikan ke draf? Jurnal akrualnya dihapus.')">Kembalikan ke draf</button></form>
            @endif
        </div>

        @if($canFinalize && $run->status === 'approved')
            <div class="card">
                <div class="card-header"><h3 class="card-title">Bayar gaji</h3></div>
                <form method="POST" action="{{ route('hr.payroll.pay', $run) }}" class="card-body flex flex-wrap items-end gap-3">
                    @csrf
                    <div><label class="label">Dari rekening</label>
                        <select name="bank_account_id" class="input" required>@foreach($banks as $b)<option value="{{ $b->id }}">{{ $b->bank_name }} — {{ $b->account_name }} ({{ rupiah($b->balance) }})</option>@endforeach</select></div>
                    <div><label class="label">Tanggal bayar</label><input type="date" name="paid_at" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="input" required></div>
                    <button class="btn-success" onclick="return confirm('Catat pembayaran gaji {{ rupiah($run->total_net) }}? Saldo rekening berkurang dan jurnal pembayaran dibuat.')">Tandai dibayar</button>
                    <p class="help-text w-full">Transfer ke masing-masing karyawan dilakukan di bank (lihat CSV daftar transfer); di sini dicatat sebagai satu pengeluaran.</p>
                </form>
            </div>
        @elseif(! $canFinalize && $run->status !== 'paid')
            <p class="text-sm text-surface-500">Persetujuan & pembayaran gaji dilakukan administrator.</p>
        @endif

        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Karyawan</th><th class="text-right">Hadir / alpa</th><th class="text-right">Pendapatan</th><th class="text-right">Potongan</th><th class="text-right">PPh 21</th><th class="text-right">Gaji bersih</th><th></th></tr></thead>
                    <tbody>
                        @forelse($run->payslips as $s)
                            <tr>
                                <td><span class="font-medium">{{ $s->employee_name }}</span><span class="block text-xs text-surface-500">{{ $s->position }}</span></td>
                                <td class="text-right text-sm">{{ $s->summary['present'] ?? 0 }} / {{ $s->summary['absent'] ?? 0 }}@if(($s->summary['late_count'] ?? 0))<span class="block text-xs text-amber-600">telat {{ $s->summary['late_count'] }}×</span>@endif</td>
                                <td class="text-right">{{ rupiah($s->total_earnings) }}</td>
                                <td class="text-right">{{ rupiah($s->total_deductions) }}</td>
                                <td class="text-right">{{ rupiah($s->pph21) }}</td>
                                <td class="text-right font-semibold">{{ rupiah($s->net_pay) }}</td>
                                <td class="whitespace-nowrap"><a href="{{ route('hr.payroll.slip', $s) }}" class="btn-secondary btn-sm">Rincian</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-8 text-center text-sm text-surface-500">Tidak ada karyawan yang ikut penggajian bulan ini. Periksa Data Karyawan (gaji pokok, "ikut penggajian", tanggal masuk).</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
