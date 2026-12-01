@php
    $labels = ['order_id' => 'Order ID (wajib)', 'gross' => 'Nominal transaksi (gross)', 'net' => 'Nominal bersih / diterima', 'fee' => 'Biaya (bila tidak ada kolom bersih)'];
    $name = \App\Services\Finance\GatewayLedgerService::PROVIDERS[$provider];
@endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Impor Laporan Payout {{ $name }}</h2>
            <p class="page-subtitle">Periksa kolom yang dikenali, lalu terapkan. Biaya = gross − bersih (atau kolom biaya) menggantikan biaya estimasi dari tarif.</p>
        </div>
    </x-slot>

    <form method="POST" action="{{ route('gateways.import.apply') }}" class="max-w-6xl space-y-6" x-data="{ payout: true }">
        @csrf
        <input type="hidden" name="provider" value="{{ $provider }}">
        <input type="hidden" name="path" value="{{ $path }}">

        <div class="grid gap-3 sm:grid-cols-3">
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Baris di laporan</p><p class="text-2xl font-semibold">{{ $total }}</p></div></div>
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Dikenali di aplikasi</p><p class="text-2xl font-semibold">{{ $matched }}</p></div></div>
            <div class="card"><div class="card-body"><p class="text-xs text-surface-500">Belum tercatat dicairkan</p><p class="text-2xl font-semibold">{{ $unsettled }}</p></div></div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">Pemetaan kolom</h3></div>
            <div class="card-body grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach($labels as $field => $label)
                    <div><label class="label">{{ $label }}</label>
                        <select name="map[{{ $field }}]" class="input" @if($field === 'order_id') required @endif>
                            <option value="">— tidak ada —</option>
                            @foreach($headers as $i => $h)<option value="{{ $i }}" @selected(($map[$field] ?? null) === $i)>{{ $h !== '' ? $h : 'Kolom ' . ($i + 1) }}</option>@endforeach
                        </select></div>
                @endforeach
            </div>
            <div class="overflow-x-auto">
                <table class="table text-xs">
                    <thead><tr>@foreach($headers as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
                    <tbody>@foreach($sample as $row)<tr>@foreach($headers as $i => $h)<td class="whitespace-nowrap">{{ $row[$i] ?? '' }}</td>@endforeach</tr>@endforeach</tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <div class="card-body grid gap-4 sm:grid-cols-3 items-end text-sm">
                <label class="flex items-center gap-2 sm:col-span-3"><input type="hidden" name="record_payout" value="0">
                    <input type="checkbox" name="record_payout" value="1" x-model="payout"> Catat juga payout: pembayaran di laporan yang belum tercatat dicairkan dipindah dari saldo {{ $name }} ke rekening bank</label>
                <div x-show="payout"><label class="label">Masuk ke rekening</label>
                    <select name="bank_account_id" class="input">@foreach($banks as $b)<option value="{{ $b->id }}">{{ $b->bank_name }} — {{ $b->account_name }}</option>@endforeach</select></div>
                <div x-show="payout"><label class="label">Tanggal payout</label><input type="date" name="payout_date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="input"></div>
                <p class="help-text sm:col-span-3">Jangan centang bila payout ini sudah tercatat (mis. terdeteksi otomatis dari Moota) — pembayaran yang sudah dicairkan tidak dihitung dua kali.</p>
            </div>
        </div>

        <div class="flex gap-2">
            <button class="btn-primary">Terapkan laporan</button>
            <a href="{{ route('gateways.index', ['gateway' => $provider]) }}" class="btn-secondary">Batal</a>
        </div>
    </form>
</x-app-layout>
