<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Slip Gaji</h2>
            <p class="page-subtitle">Slip tampil setelah gaji bulan itu disetujui.</p>
        </div>
    </x-slot>

    <div class="max-w-4xl space-y-6">
        <div class="card">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Periode</th><th class="text-right">Pendapatan</th><th class="text-right">Potongan</th><th class="text-right">Gaji bersih</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @forelse($payslips as $s)
                            <tr>
                                <td class="font-medium">{{ $s->run->label() }}</td>
                                <td class="text-right">{{ rupiah($s->total_earnings) }}</td>
                                <td class="text-right">{{ rupiah($s->total_deductions) }}</td>
                                <td class="text-right font-semibold">{{ rupiah($s->net_pay) }}</td>
                                <td><span class="{{ \App\Models\Hr\PayrollRun::STATUS_TONES[$s->run->status] }}">{{ \App\Models\Hr\PayrollRun::STATUS_LABELS[$s->run->status] }}</span></td>
                                <td><a href="{{ route('my-payslips.show', $s) }}" class="btn-secondary btn-sm">Lihat / cetak</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-8 text-center text-sm text-surface-500">Belum ada slip gaji.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($payslips->hasPages())<div class="card-body">{{ $payslips->links() }}</div>@endif
        </div>
    </div>
</x-app-layout>
