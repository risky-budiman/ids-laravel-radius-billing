<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Pindahkan dari Akun Induk</h2>
            <p class="page-subtitle">Baris jurnal yang tercatat di akun induk (mis. 5000) dipindah ke akun rincian. Hanya akunnya yang berubah — nominal, tanggal & total laba rugi tetap.</p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')

        @if($lines->isEmpty())
            <div class="card"><div class="card-body text-sm text-emerald-700 dark:text-emerald-400">Akun induk sudah bersih — tidak ada baris jurnal di akun induk Pendapatan/Beban.</div></div>
        @else
            @php
                $suggested = $lines->whereNotNull('suggestion')->count();
                $total = $lines->sum('amount');
            @endphp
            <div class="rounded-xl border border-surface-200 bg-white px-4 py-3 text-sm dark:border-surface-800 dark:bg-surface-900">
                <b>{{ $lines->count() }}</b> baris · {{ rupiah($total) }} · <b>{{ $suggested }}</b> sudah diberi saran akun dari keterangannya (SOP).
                Periksa saran, pilih akun untuk baris tanpa saran, centang, lalu <b>Pindahkan</b>. Baris di periode tutup buku boleh dipindah karena total periodenya tidak berubah.
            </div>

            <form method="POST" action="{{ route('accounting.header-reclass.apply') }}" class="card" x-data="{ all: true }">
                @csrf
                <div class="overflow-x-auto">
                    <table class="table">
                        <thead><tr>
                            <th><input type="checkbox" x-model="all" @change="$root.querySelectorAll('input[data-pick]').forEach(c => c.checked = all)"></th>
                            <th>Tanggal</th><th>Referensi</th><th>Keterangan</th><th class="text-right">Nominal</th><th>Dari</th><th>Pindah ke</th>
                        </tr></thead>
                        <tbody>
                            @foreach($lines as $l)
                                @php $i = $l['item']; @endphp
                                <tr class="align-top">
                                    <td><input type="checkbox" name="pick[{{ $i->id }}]" value="1" data-pick @checked($l['suggestion'])></td>
                                    <td class="whitespace-nowrap text-sm">{{ $i->journal?->date?->locale('id')->translatedFormat('d M Y') }}
                                        @if($l['locked'])<span class="block badge-gray mt-1">tutup buku</span>@endif</td>
                                    <td class="text-xs font-mono">{{ $i->journal?->reference }}@if($l['trx'])<span class="block font-sans text-surface-500">{{ $l['trx']->bankAccount?->bank_name }}</span>@endif</td>
                                    <td class="text-sm max-w-xs">{{ \Illuminate\Support\Str::limit($l['text'], 120) }}</td>
                                    <td class="text-right whitespace-nowrap {{ $l['amount'] < 0 ? 'text-emerald-700' : '' }}">{{ rupiah($l['amount']) }}</td>
                                    <td class="text-xs whitespace-nowrap">{{ $l['header']->code }}</td>
                                    <td class="min-w-[16rem]">
                                        <select name="move[{{ $i->id }}]" class="input">
                                            <option value="">— pilih akun rincian —</option>
                                            @foreach($targets[$l['header']->id] as $a)
                                                <option value="{{ $a->id }}" @selected($l['suggestion'] === $a->id)>{{ $a->code }} · {{ $a->name }}</option>
                                            @endforeach
                                        </select>
                                        @if($l['suggestion'])<span class="text-xs text-surface-500">saran dari keterangan</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="card-body flex flex-wrap items-center gap-3">
                    <button class="btn-primary" onclick="return confirm('Pindahkan baris yang dicentang ke akun rincian yang dipilih?')">Pindahkan yang dicentang</button>
                    <span class="help-text">Tercatat di Log Aktivitas (header_reclass). Kategori transaksi Kas & Bank sumbernya ikut diperbarui.</span>
                </div>
            </form>
        @endif
    </div>
</x-app-layout>
