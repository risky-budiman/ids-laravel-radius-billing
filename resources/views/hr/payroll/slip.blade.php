@php
    $types = ['earning' => 'Pendapatan', 'deduction' => 'Potongan', 'company' => 'Ditanggung perusahaan'];
    $editable = $slip->run->status === 'draft';
@endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Slip {{ $slip->employee_name }} — {{ $slip->run->label() }}</h2>
            <p class="page-subtitle">{{ $slip->position }} · PTKP {{ $slip->ptkp_status }} · bruto PPh 21 {{ rupiah($slip->tax_gross) }}</p>
        </div>
    </x-slot>

    <div class="max-w-4xl space-y-6">
        @include('hr._flash')
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('hr.payroll.show', $slip->run) }}" class="btn-secondary btn-sm">← Gaji {{ $slip->run->label() }}</a>
            <a href="{{ route('my-payslips.show', $slip) }}" target="_blank" class="btn-secondary btn-sm">Tampilan cetak</a>
            @if($slip->employee)<a href="{{ route('hr.employees.edit', $slip->user_id) }}" class="btn-ghost btn-sm">Data karyawan</a>@endif
        </div>

        @php $s = $slip->summary ?? []; @endphp
        <div class="card"><div class="card-body text-sm text-surface-600 dark:text-surface-300">
            Hari kerja {{ $s['employed_days'] ?? '-' }}@if(($s['employed_days'] ?? 0) != ($s['work_days'] ?? 0)) dari {{ $s['work_days'] }}@endif · hadir {{ $s['present'] ?? 0 }} · cuti/izin dibayar {{ $s['paid_leave'] ?? 0 }} · izin tidak dibayar {{ $s['unpaid_leave'] ?? 0 }} · alpa {{ $s['absent'] ?? 0 }} · terlambat {{ $s['late_count'] ?? 0 }}× ({{ $s['late_minutes'] ?? 0 }} mnt) · lembur {{ $s['overtime_minutes'] ?? 0 }} mnt
        </div></div>

        @foreach($types as $type => $label)
            @php $rows = $slip->items->where('type', $type); @endphp
            @if($rows->isNotEmpty() || $type !== 'company')
                <div class="card">
                    <div class="card-header"><h3 class="card-title">{{ $label }}</h3></div>
                    <table class="table">
                        <tbody>
                            @forelse($rows as $i)
                                <tr>
                                    <td>{{ $i->label }}@if($i->is_manual)<span class="badge-info ml-1">manual</span>@endif @if($type === 'earning' && ! $i->is_taxable)<span class="text-xs text-surface-500">(bukan objek PPh)</span>@endif</td>
                                    <td class="text-right whitespace-nowrap">{{ rupiah($i->amount) }}</td>
                                    <td class="w-10">@if($editable && $i->is_manual)
                                        <form method="POST" action="{{ route('hr.payroll.items.destroy', [$slip, $i]) }}">@csrf @method('DELETE')<button class="btn-ghost btn-sm" title="Hapus">✕</button></form>
                                    @endif</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-sm text-surface-500">Tidak ada.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        @endforeach

        <div class="card"><div class="card-body flex justify-between text-lg font-semibold"><span>Gaji bersih</span><span>{{ rupiah($slip->net_pay) }}</span></div></div>

        @if($editable)
            <div class="card">
                <div class="card-header"><h3 class="card-title">Tambah baris manual</h3></div>
                <form method="POST" action="{{ route('hr.payroll.items.store', $slip) }}" class="card-body grid gap-3 sm:grid-cols-5 items-end">
                    @csrf
                    <div><label class="label">Jenis</label><select name="type" class="input"><option value="earning">Pendapatan</option><option value="deduction">Potongan</option></select></div>
                    <div class="sm:col-span-2"><label class="label">Keterangan</label><input name="label" class="input" required maxlength="100" placeholder="mis. Bonus target, Kasbon"></div>
                    <div><label class="label">Nominal</label><input type="number" name="amount" min="1" step="1" class="input" required></div>
                    <div><button class="btn-primary w-full">Tambah</button></div>
                    <label class="flex items-center gap-2 text-sm sm:col-span-5"><input type="checkbox" name="is_taxable" value="1" checked> Pendapatan ini kena PPh 21 (bonus, THR, insentif). Potongan manual dicatat sebagai pelunasan piutang karyawan.</label>
                </form>
            </div>
        @endif
    </div>
</x-app-layout>
