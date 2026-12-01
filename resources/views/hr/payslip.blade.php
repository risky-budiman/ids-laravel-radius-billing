@php
    $items = $slip->items;
    $earn = $items->where('type', 'earning');
    $ded = $items->where('type', 'deduction');
    $co = $items->where('type', 'company');
    $sum = $slip->summary ?? [];
    $rp = fn ($v) => ($v < 0 ? '-' : '') . 'Rp ' . number_format(abs((float) $v), 0, ',', '.');
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Slip Gaji {{ $slip->employee_name }} — {{ $slip->run->label() }}</title>
    <style>
        body { font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #111827; background: #f3f4f6; margin: 0; padding: 24px 16px; }
        .sheet { max-width: 760px; margin: 0 auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 28px; }
        h1 { font-size: 18px; margin: 0; } h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; margin: 20px 0 6px; }
        .muted { color: #6b7280; font-size: 12px; }
        .head { display: flex; justify-content: space-between; gap: 16px; border-bottom: 2px solid #111827; padding-bottom: 12px; flex-wrap: wrap; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 24px; font-size: 13px; margin-top: 12px; }
        .cols { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        td { padding: 5px 0; border-bottom: 1px dashed #e5e7eb; vertical-align: top; } td.r { text-align: right; white-space: nowrap; padding-left: 8px; }
        tr.total td { border-top: 1px solid #111827; border-bottom: none; font-weight: 600; }
        .net { margin-top: 20px; padding: 14px 16px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 10px; display: flex; justify-content: space-between; font-size: 16px; font-weight: 700; }
        .actions { max-width: 760px; margin: 0 auto 12px; display: flex; gap: 8px; }
        .actions a, .actions button { font: inherit; font-size: 13px; padding: 6px 12px; border-radius: 8px; border: 1px solid #d1d5db; background: #fff; color: #111827; cursor: pointer; text-decoration: none; }
        @media (max-width: 600px) { .cols, .grid { grid-template-columns: 1fr; } .sheet { padding: 18px; } }
        @media print { body { background: #fff; padding: 0; } .sheet { border: none; } .actions { display: none; } }
    </style>
</head>
<body>
    <div class="actions">
        <a href="{{ url()->previous() }}">← Kembali</a>
        <button onclick="window.print()">Cetak / simpan PDF</button>
    </div>
    <div class="sheet">
        <div class="head">
            <div>
                <h1>{{ $company }}</h1>
                <div class="muted">{{ get_setting('company_address') }}</div>
            </div>
            <div style="text-align:right">
                <h1>SLIP GAJI</h1>
                <div class="muted">Periode {{ $slip->run->label() }}@if($slip->run->paid_at) · dibayar {{ $slip->run->paid_at->locale('id')->translatedFormat('d M Y') }}@endif</div>
            </div>
        </div>
        <div class="grid">
            <div><span class="muted">Nama</span><br><b>{{ $slip->employee_name }}</b></div>
            <div><span class="muted">No. karyawan</span><br>{{ $slip->employee?->employee_number ?? '—' }}</div>
            <div><span class="muted">Jabatan</span><br>{{ $slip->position ?? '—' }}</div>
            <div><span class="muted">Status PTKP</span><br>{{ $slip->ptkp_status }}</div>
        </div>

        <h2>Kehadiran</h2>
        <div class="muted">Hari kerja {{ $sum['employed_days'] ?? '-' }}@if(($sum['employed_days'] ?? 0) != ($sum['work_days'] ?? 0)) dari {{ $sum['work_days'] }}@endif · Hadir {{ $sum['present'] ?? 0 }} · Cuti/izin dibayar {{ $sum['paid_leave'] ?? 0 }} · Izin tidak dibayar {{ $sum['unpaid_leave'] ?? 0 }} · Alpa {{ $sum['absent'] ?? 0 }} · Terlambat {{ $sum['late_count'] ?? 0 }}× ({{ $sum['late_minutes'] ?? 0 }} mnt) · Lembur {{ round(($sum['overtime_minutes'] ?? 0) / 60, 2) }} jam</div>

        <div class="cols">
            <div>
                <h2>Pendapatan</h2>
                <table>
                    @foreach($earn as $i)<tr><td>{{ $i->label }}</td><td class="r">{{ $rp($i->amount) }}</td></tr>@endforeach
                    <tr class="total"><td>Total pendapatan</td><td class="r">{{ $rp($slip->total_earnings) }}</td></tr>
                </table>
            </div>
            <div>
                <h2>Potongan</h2>
                <table>
                    @forelse($ded as $i)<tr><td>{{ $i->label }}</td><td class="r">{{ $rp($i->amount) }}</td></tr>@empty<tr><td class="muted">Tidak ada</td><td></td></tr>@endforelse
                    <tr class="total"><td>Total potongan</td><td class="r">{{ $rp($slip->total_deductions) }}</td></tr>
                </table>
            </div>
        </div>

        <div class="net"><span>Gaji bersih diterima</span><span>{{ $rp($slip->net_pay) }}</span></div>

        @if($co->isNotEmpty())
            <h2>Ditanggung perusahaan (tidak dibayarkan ke karyawan)</h2>
            <table>@foreach($co as $i)<tr><td>{{ $i->label }}</td><td class="r">{{ $rp($i->amount) }}</td></tr>@endforeach</table>
        @endif
        <p class="muted" style="margin-top:20px">Penghasilan bruto untuk PPh 21: {{ $rp($slip->tax_gross) }}. Slip ini dibuat oleh sistem dan sah tanpa tanda tangan.</p>
    </div>
</body>
</html>
