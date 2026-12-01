@props(['postings', 'scope' => 'semua periode'])

{{-- Peringatan: ada mutasi di akun induk Pendapatan/Beban (mis. 5000). Seharusnya kosong. --}}
@if($postings->isNotEmpty())
<div {{ $attributes->merge(['class' => 'rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200']) }} role="alert">
    <div class="flex items-start gap-3">
        <x-icon name="exclamation" class="mt-0.5 h-5 w-5 shrink-0 text-amber-500" />
        <div class="min-w-0 flex-1">
            <p class="font-semibold">Ada transaksi tercatat di akun induk ({{ $scope }})</p>
            <p class="mt-0.5 text-amber-700 dark:text-amber-300">
                Akun induk hanya untuk pengelompokan. Pindahkan transaksi berikut ke akun rincian
                — sekaligus lewat <b>Pindahkan dari Akun Induk</b> (saran akun otomatis) — sampai saldo akun induk 0.
            </p>
            @canroute('accounting.header-reclass')
                <a href="{{ route('accounting.header-reclass') }}" class="mt-2 inline-flex btn-primary btn-sm">Pindahkan sekarang</a>
            @endcanroute
            <ul class="mt-2 space-y-1">
                @foreach($postings as $p)
                <li class="flex flex-wrap items-center justify-between gap-x-3">
                    <a href="{{ route('accounting.journals.index', ['account_id' => $p['id']]) }}" class="font-medium underline-offset-2 hover:underline">
                        {{ $p['code'] }} – {{ $p['name'] }}
                    </a>
                    <span class="tabular-nums">{{ $p['count'] }} baris · {{ rupiah($p['amount']) }}</span>
                </li>
                @endforeach
            </ul>
        </div>
    </div>
</div>
@endif
