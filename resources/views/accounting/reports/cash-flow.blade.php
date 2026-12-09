@php
    $fmtDate = fn ($d) => \Carbon\Carbon::parse($d)->locale('id')->translatedFormat('d F Y');
    $amt = fn ($v) => rupiah($v, 0);
    $neg = fn ($v) => '(' . rupiah($v, 0, false) . ')';
    $cls = fn ($v) => $v < 0 ? 'amount-neg' : '';
    // Baris rincian bernilai nol cukup tanda pisah agar angka yang ada lebih mudah dibaca
    $line = fn ($v) => abs($v) < 0.005 ? '–' : $amt($v);
    $lineNeg = fn ($v) => abs($v) < 0.005 ? '–' : $neg($v);
    $cashIn = $operatingIn + $financingIn + $otherIn + $transferIn;
    $cashOut = $operatingOut + $investingOut + $otherOut + $transferOut;
@endphp

<x-app-layout>
    <x-slot name="header">
        <x-report-header title="Laporan Arus Kas" :subtitle="$accountLabel . ' · ' . $fmtDate($startDate) . ' – ' . $fmtDate($endDate) . ' · metode langsung'">
            <x-slot name="filters">
                <form method="GET" class="flex flex-wrap items-end gap-2">
                    <div>
                        <label for="account" class="label !mb-1 text-xs">Rekening</label>
                        <select id="account" name="account" class="input !h-9 !w-auto max-w-[22rem]" onchange="this.form.submit()">
                            <option value="all" @selected($account === 'all')>Semua rekening (gabungan)</option>
                            @foreach($accountOptions as $opt)
                                <option value="{{ $opt['value'] }}" @selected($account === $opt['value'])>{{ $opt['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="start_date" class="label !mb-1 text-xs">Dari</label>
                        <input id="start_date" type="date" name="start_date" value="{{ $startDate }}" class="input !h-9">
                    </div>
                    <div>
                        <label for="end_date" class="label !mb-1 text-xs">Sampai</label>
                        <input id="end_date" type="date" name="end_date" value="{{ $endDate }}" class="input !h-9">
                    </div>
                    <button type="submit" class="btn-primary">Tampilkan</button>
                </form>
            </x-slot>
            <x-slot name="actions">
                <div class="relative" x-data="{ open: false }">
                    <button type="button" @click="open = !open" @click.outside="open = false" class="btn-secondary">
                        Ekspor Excel <x-icon name="chevron-down" class="w-4 h-4" />
                    </button>
                    <div x-show="open" x-cloak x-transition.opacity.duration.150ms class="absolute right-0 z-20 mt-1 w-56 card shadow-elevated p-1">
                        <a href="{{ route('accounting.reports.cash-flow.export', request()->all()) }}" class="block px-3 py-2 rounded-md text-sm text-surface-700 dark:text-surface-200 hover:bg-surface-100 dark:hover:bg-surface-800">Periode yang ditampilkan</a>
                        <a href="{{ route('accounting.reports.cash-flow.export', array_merge(request()->all(), ['all_time' => 1])) }}" class="block px-3 py-2 rounded-md text-sm text-surface-700 dark:text-surface-200 hover:bg-surface-100 dark:hover:bg-surface-800">Seluruh data</a>
                    </div>
                </div>
            </x-slot>
        </x-report-header>
    </x-slot>

    <div class="max-w-5xl mx-auto space-y-6">
        {{-- Ringkasan (layar saja; cetakan cukup tabel) --}}
        <div class="no-print grid grid-cols-2 lg:grid-cols-4 gap-4">
            <x-stat-card label="Saldo awal" :value="$amt($openingCash)" icon="credit-card" tone="gray" :hint="'Per ' . $fmtDate($startDate)" />
            <x-stat-card label="Kas masuk" :value="$amt($cashIn)" icon="arrow-down" tone="success" />
            <x-stat-card label="Kas keluar" :value="$amt($cashOut)" icon="arrow-up" tone="danger" />
            <x-stat-card label="Saldo akhir" :value="$amt($closingCash)" icon="cash" tone="primary" :hint="'Per ' . $fmtDate($endDate)" />
        </div>

        @if($account !== 'all')
            <div class="no-print flex gap-3 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-500/30 dark:bg-sky-500/10 dark:text-sky-200">
                <x-icon name="exclamation" class="w-5 h-5 shrink-0 mt-0.5" />
                <div class="space-y-1">
                    <p>Arus kas satu rekening dihitung dari jurnal akunnya; uang dari/ke rekening kas/bank lain tampil di bagian <strong>Transfer antar rekening</strong>.</p>
                    @if($sharedAccount)
                        <p>Akun ini dipakai lebih dari satu rekening, jadi angkanya gabungan rekening-rekening tersebut. Hubungkan tiap rekening ke akun rinciannya sendiri di menu Kas &amp; Bank.</p>
                    @endif
                    @if(str_starts_with($account, 'b'))
                        @canroute('bank-statement.index')
                            <a href="{{ route('bank-statement.index', ['account' => substr($account, 1)]) }}" class="inline-block font-semibold underline">Buka rekening koran →</a>
                        @endcanroute
                    @endif
                </div>
            </div>
        @endif
        <div class="report-doc">
            <table class="report-table">
                <thead><tr><th>Keterangan</th><th class="amount">Jumlah (Rp)</th></tr></thead>
                <tbody>
                    <tr class="report-section"><td colspan="2">Arus kas dari aktivitas operasional</td></tr>
                    <tr class="report-row"><td>Penerimaan kas dari pelanggan</td><td class="amount">{{ $line($operatingIn) }}</td></tr>
                    <tr class="report-row"><td>Pembayaran kas kepada pemasok &amp; karyawan</td><td class="amount">{{ $lineNeg($operatingOut) }}</td></tr>
                    <tr class="report-subtotal"><td>Kas neto dari aktivitas operasional</td><td class="amount {{ $cls($netOperating) }}">{{ $amt($netOperating) }}</td></tr>

                    <tr class="report-section"><td colspan="2">Arus kas dari aktivitas investasi</td></tr>
                    <tr class="report-row"><td>Pembelian inventaris &amp; aset tetap</td><td class="amount">{{ $lineNeg($investingOut) }}</td></tr>
                    <tr class="report-subtotal"><td>Kas neto dari aktivitas investasi</td><td class="amount {{ $cls($netInvesting) }}">{{ $amt($netInvesting) }}</td></tr>

                    <tr class="report-section"><td colspan="2">Arus kas dari aktivitas pendanaan</td></tr>
                    <tr class="report-row"><td>Penerimaan modal / pinjaman</td><td class="amount">{{ $line($financingIn) }}</td></tr>
                    <tr class="report-subtotal"><td>Kas neto dari aktivitas pendanaan</td><td class="amount {{ $cls($netFinancing) }}">{{ $amt($netFinancing) }}</td></tr>

                    @if($account !== 'all')
                        <tr class="report-section"><td colspan="2">Transfer antar rekening</td></tr>
                        <tr class="report-row"><td>Masuk dari rekening kas/bank lain</td><td class="amount">{{ $line($transferIn) }}</td></tr>
                        <tr class="report-row"><td>Keluar ke rekening kas/bank lain</td><td class="amount">{{ $lineNeg($transferOut) }}</td></tr>
                        <tr class="report-subtotal"><td>Transfer neto</td><td class="amount {{ $cls($netTransfer) }}">{{ $amt($netTransfer) }}</td></tr>
                    @endif

                    @if(abs($netOther) >= 0.005)
                        <tr class="report-section"><td colspan="2">Arus kas lainnya</td></tr>
                        <tr class="report-row">
                            <td>Belum terklasifikasi <span class="text-xs text-surface-400">(akun lawan di luar kategori di atas)</span></td>
                            <td class="amount {{ $cls($netOther) }}">{{ $amt($netOther) }}</td>
                        </tr>
                    @endif

                    <tr class="report-section"><td colspan="2">Rekonsiliasi kas</td></tr>
                    <tr class="report-row"><td>Kenaikan (penurunan) kas neto</td><td class="amount {{ $cls($netIncrease) }}">{{ $amt($netIncrease) }}</td></tr>
                    <tr class="report-row"><td>Saldo kas awal periode</td><td class="amount">{{ $amt($openingCash) }}</td></tr>
                </tbody>
                <tfoot>
                    <tr class="report-total"><td>Saldo kas akhir periode</td><td class="amount {{ $cls($closingCash) }}">{{ $amt($closingCash) }}</td></tr>
                </tfoot>
            </table>
        </div>

        @if(auth()->user()->hasRole(['administrator', 'admin']))
            @php $cfCodes = app(\App\Services\Reports\CashFlowService::class)->codes(); @endphp
            <details class="card mt-6 no-print" @if(session('success') || $errors->any()) open @endif>
                <summary class="card-header cursor-pointer select-none">
                    <span class="card-title">Pengaturan klasifikasi akun</span>
                    <span class="block text-xs font-normal text-surface-500 dark:text-surface-400">Kode akun lawan yang masuk tiap aktivitas. Akun lain mengikuti tipenya: pendapatan → operasional masuk, beban → operasional keluar, ekuitas/kewajiban → pendanaan.</span>
                </summary>
                <form method="POST" action="{{ route('accounting.reports.cash-flow.settings') }}" class="card-body space-y-4">
                    @csrf
                    @if(session('success'))<p class="text-sm text-emerald-700 dark:text-emerald-400">{{ session('success') }}</p>@endif
                    @foreach(\App\Services\Reports\CashFlowService::LABELS as $key => $label)
                        <div>
                            <label for="{{ $key }}" class="label">{{ $label }}</label>
                            <input id="{{ $key }}" name="{{ $key }}" class="input font-mono" value="{{ old($key, implode(', ', $cfCodes[$key])) }}" placeholder="mis. 1104, 2102">
                            @error($key)<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                            <p class="help-text">Bawaan: <span class="font-mono">{{ \App\Services\Reports\CashFlowService::DEFAULTS[$key] }}</span></p>
                        </div>
                    @endforeach
                    <div class="flex justify-end gap-2">
                        <button name="reset" value="1" class="btn-ghost" onclick="return confirm('Kembalikan ke kode bawaan?')">Kembalikan bawaan</button>
                        <button class="btn-primary">Simpan</button>
                    </div>
                </form>
            </details>
        @endif
    </div>
</x-app-layout>
