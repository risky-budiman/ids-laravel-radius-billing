@php use App\Models\Hr\PayrollRun; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Penggajian</h2>
            <p class="page-subtitle">Alur: buat & periksa draf (HR) → setujui (jurnal beban & utang gaji) → bayar dari kas/bank (jurnal pembayaran).</p>
        </div>
    </x-slot>

    <div class="max-w-5xl space-y-6">
        @include('hr._flash')
        <div class="card">
            <form method="POST" action="{{ route('hr.payroll.store') }}" class="card-body flex flex-wrap items-end gap-3">
                @csrf
                <div><label class="label">Bulan gaji</label><input type="month" name="period" value="{{ $nextPeriod }}" max="{{ now()->format('Y-m') }}" class="input" required></div>
                <button class="btn-primary">Buat penggajian</button>
                <p class="help-text w-full">Slip dihitung dari data karyawan, absensi, lembur yang disetujui, dan saldo komisi sales. Draf bisa dihitung ulang kapan saja sebelum disetujui.</p>
            </form>
        </div>

        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Periode</th><th class="text-right">Karyawan</th><th class="text-right">Total pendapatan</th><th class="text-right">Total gaji bersih</th><th class="text-right">Biaya perusahaan</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($runs as $run)
                            <tr>
                                <td><a href="{{ route('hr.payroll.show', $run) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $run->label() }}</a></td>
                                <td class="text-right">{{ $run->payslips_count }}</td>
                                <td class="text-right">{{ rupiah($run->total_gross) }}</td>
                                <td class="text-right font-semibold">{{ rupiah($run->total_net) }}</td>
                                <td class="text-right">{{ rupiah($run->total_company_cost) }}</td>
                                <td><span class="{{ PayrollRun::STATUS_TONES[$run->status] }}">{{ PayrollRun::STATUS_LABELS[$run->status] }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-8 text-center text-sm text-surface-500">Belum ada penggajian.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($runs->hasPages())<div class="card-body">{{ $runs->links() }}</div>@endif
        </div>
    </div>
</x-app-layout>
