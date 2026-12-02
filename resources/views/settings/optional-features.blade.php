@php
    use App\Services\OptionalFeatures as F;
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $cards = [
        F::LATE_FEE => ['Denda keterlambatan', 'cash', 'Tambahkan denda satu kali ke invoice langganan yang belum dibayar setelah lewat jatuh tempo.'],
        F::MERGE_INVOICE => ['Gabung invoice', 'receipt', 'Saat invoice bulan baru terbit, tunggakan lama yang belum dibayar ikut dimasukkan sehingga pelanggan cukup membayar satu tagihan.'],
        F::SKIP_SUSPENDED => ['Stop tagihan isolir', 'ban', 'Jangan terbitkan invoice untuk periode di mana pelanggan terisolir penuh.'],
        F::SESSION_LOCK => ['Kunci sesi', 'lock-closed', 'Setelah admin memutus (kick) atau force close sesi, login PPPoE pelanggan ditolak sementara agar modem tidak langsung tersambung lagi.'],
        F::CASH_APPROVAL => ['Persetujuan kas', 'check-circle', 'Ubah & hapus transaksi Kas & Bank harus disetujui administrator lain sebelum saldo dan jurnal berubah.'],
    ];
@endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2 class="font-bold text-2xl text-surface-900 dark:text-white leading-tight">Fitur Opsional</h2>
            <p class="text-sm text-surface-500 dark:text-surface-400">Aktifkan hanya yang dibutuhkan. Semua fitur nonaktif bawaan; menonaktifkan kembali tidak mengubah data yang sudah tercatat.</p>
        </div>
    </x-slot>

    <div class="mx-auto max-w-4xl space-y-5">
        @if(session('success'))
            <div class="flex items-start gap-2.5 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-300"><x-icon name="check-circle" class="mt-0.5 h-4 w-4 shrink-0" /> {{ session('success') }}</div>
        @endif
        @if($errors->any())
            <div class="flex items-start gap-2.5 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-300" role="alert"><x-icon name="exclamation" class="mt-0.5 h-4 w-4 shrink-0" /> {{ $errors->first() }}</div>
        @endif

        {{-- Ringkasan --}}
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
            @foreach($cards as $key => [$title, $icon])
                <a href="#{{ $key }}" class="card flex items-center gap-3 p-3.5 transition hover:border-primary-300 dark:hover:border-primary-500/40">
                    <span class="grid h-9 w-9 shrink-0 place-items-center rounded-lg {{ $enabled[$key] ? 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400' : 'bg-surface-100 text-surface-400 dark:bg-surface-800' }}"><x-icon :name="$icon" class="h-[18px] w-[18px]" /></span>
                    <span class="min-w-0">
                        <span class="block truncate text-sm font-medium text-surface-900 dark:text-white">{{ $title }}</span>
                        <span class="text-xs {{ $enabled[$key] ? 'text-emerald-600 dark:text-emerald-400' : 'text-surface-400' }}">{{ $enabled[$key] ? 'Aktif' : 'Nonaktif' }}</span>
                    </span>
                </a>
            @endforeach
        </div>

        {{-- 1. Denda keterlambatan --}}
        <section id="{{ F::LATE_FEE }}" class="card scroll-mt-24" x-data="{ on: {{ $enabled[F::LATE_FEE] ? 'true' : 'false' }}, type: @js(old('late_fee_type', $lateFee['type'])) }">
            @include('settings.partials.feature-head', ['key' => F::LATE_FEE, 'card' => $cards[F::LATE_FEE], 'on' => $enabled[F::LATE_FEE]])
            <form method="POST" action="{{ route('settings.features.update', F::LATE_FEE) }}" class="card-body space-y-4">
                @csrf
                <ul class="list-disc space-y-1 pl-5 text-sm text-surface-600 dark:text-surface-300">
                    <li>Dijalankan setiap hari pukul 00:01 bersama billing. Satu invoice hanya didenda <strong>sekali</strong>; PPN tidak dikenakan pada denda.</li>
                    <li>Hanya invoice yang jatuh temponya <strong>sejak fitur diaktifkan</strong>{{ $lateFee['since'] ? ' (' . \Illuminate\Support\Carbon::parse($lateFee['since'])->translatedFormat('d F Y') . ')' : '' }} — tunggakan lama tidak didenda.</li>
                    <li>Link bayar lama dibuat ulang dengan nominal baru. Jurnal: piutang bertambah, diakui sebagai <strong>4104 Pendapatan Denda Keterlambatan</strong> saat dibayar.</li>
                </ul>
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <label class="label" for="late_fee_type">Jenis denda</label>
                        <select id="late_fee_type" name="late_fee_type" class="input" x-model="type">
                            <option value="flat">Nominal tetap (Rp)</option>
                            <option value="percent">Persen dari tagihan (%)</option>
                        </select>
                    </div>
                    <div>
                        <label class="label" for="late_fee_value" x-text="type === 'percent' ? 'Besar denda (%)' : 'Besar denda (Rp)'">Besar denda</label>
                        <input id="late_fee_value" name="late_fee_value" type="number" step="any" min="0" :max="type === 'percent' ? {{ F::LATE_FEE_MAX_PERCENT }} : null"
                               value="{{ old('late_fee_value', $lateFee['value'] + 0) }}" class="input" required>
                    </div>
                    <div>
                        <label class="label" for="late_fee_after_days">Didenda setelah (hari)</label>
                        <input id="late_fee_after_days" name="late_fee_after_days" type="number" min="0" max="{{ F::LATE_FEE_MAX_DAYS }}" value="{{ old('late_fee_after_days', $lateFee['after_days']) }}" class="input" required>
                        <p class="help-text !mt-1">0 = sehari setelah jatuh tempo.</p>
                    </div>
                </div>
                @if($enabled[F::LATE_FEE])
                    <p class="rounded-lg bg-surface-50 px-3 py-2 text-sm text-surface-600 dark:bg-surface-800/50 dark:text-surface-300">
                        <strong class="tabular-nums">{{ number_format($lateFeeCandidates) }}</strong> invoice akan didenda pada run berikutnya · total denda tercatat {{ $rp($lateFeeTotal) }}.
                    </p>
                @endif
                @include('settings.partials.feature-actions', ['on' => $enabled[F::LATE_FEE],
                    'confirmOn' => 'Aktifkan denda keterlambatan? Invoice yang jatuh tempo mulai hari ini dan belum dibayar akan didenda otomatis.'])
            </form>
        </section>

        {{-- 2. Gabung invoice --}}
        <section id="{{ F::MERGE_INVOICE }}" class="card scroll-mt-24">
            @include('settings.partials.feature-head', ['key' => F::MERGE_INVOICE, 'card' => $cards[F::MERGE_INVOICE], 'on' => $enabled[F::MERGE_INVOICE]])
            <form method="POST" action="{{ route('settings.features.update', F::MERGE_INVOICE) }}" class="card-body space-y-4">
                @csrf
                <ul class="list-disc space-y-1 pl-5 text-sm text-surface-600 dark:text-surface-300">
                    <li>Berlaku saat invoice langganan baru terbit (00:01). Invoice lama berstatus <span class="badge-gray">Digabung</span> dan nominalnya pindah ke invoice baru; <strong>jatuh tempo memakai yang paling awal</strong> sehingga jadwal isolir tidak mundur.</li>
                    <li>Invoice baru lunas → semua tunggakan di dalamnya ikut lunas. Bila invoice lama dibayar terpisah (mis. lewat link lamanya), otomatis dikeluarkan dari gabungan.</li>
                    <li>Menghapus invoice penampung mengembalikan tunggakan menjadi belum dibayar. Biaya instalasi & booster tidak ikut digabung.</li>
                </ul>
                <p class="rounded-lg bg-surface-50 px-3 py-2 text-sm text-surface-600 dark:bg-surface-800/50 dark:text-surface-300">
                    <strong class="tabular-nums">{{ number_format($mergeCandidates) }}</strong> pelanggan saat ini punya lebih dari satu tagihan langganan belum dibayar · {{ number_format($mergedCount) }} invoice berstatus digabung.
                </p>
                <input type="hidden" name="enabled" value="{{ $enabled[F::MERGE_INVOICE] ? 0 : 1 }}">
                @include('settings.partials.feature-actions', ['on' => $enabled[F::MERGE_INVOICE], 'toggleOnly' => true,
                    'confirmOn' => 'Aktifkan gabung invoice? Mulai invoice berikutnya, tunggakan lama pelanggan digabung ke tagihan baru.'])
            </form>
        </section>

        {{-- 3. Stop tagihan isolir --}}
        <section id="{{ F::SKIP_SUSPENDED }}" class="card scroll-mt-24">
            @include('settings.partials.feature-head', ['key' => F::SKIP_SUSPENDED, 'card' => $cards[F::SKIP_SUSPENDED], 'on' => $enabled[F::SKIP_SUSPENDED]])
            <form method="POST" action="{{ route('settings.features.update', F::SKIP_SUSPENDED) }}" class="card-body space-y-4">
                @csrf
                <ul class="list-disc space-y-1 pl-5 text-sm text-surface-600 dark:text-surface-300">
                    <li>Invoice periode tertentu <strong>tidak diterbitkan</strong> bila pelanggan sudah terisolir <strong>sejak sebelum periode itu dimulai</strong>. Pelanggan yang diisolir di tengah periode tetap ditagih untuk pemakaiannya.</li>
                    <li>Jadwal tagihan tetap maju, sehingga periode yang dilewati tidak ditagih belakangan. Tercatat di Log Aktivitas (<code>billing_skipped_suspended</code>).</li>
                    <li>Pelanggan prabayar <em>renewal</em> tidak terpengaruh (invoice perpanjangan adalah cara membuka isolirnya). Tunggakan lama tetap harus dibayar.</li>
                </ul>
                <p class="rounded-lg bg-surface-50 px-3 py-2 text-sm text-surface-600 dark:bg-surface-800/50 dark:text-surface-300"><strong class="tabular-nums">{{ number_format($suspendedCount) }}</strong> pelanggan sedang terisolir.</p>
                <input type="hidden" name="enabled" value="{{ $enabled[F::SKIP_SUSPENDED] ? 0 : 1 }}">
                @include('settings.partials.feature-actions', ['on' => $enabled[F::SKIP_SUSPENDED], 'toggleOnly' => true,
                    'confirmOn' => 'Aktifkan stop tagihan isolir? Pelanggan yang terisolir sepanjang periode tidak akan dibuatkan invoice periode tersebut.'])
            </form>
        </section>

        {{-- 4. Kunci sesi --}}
        <section id="{{ F::SESSION_LOCK }}" class="card scroll-mt-24">
            @include('settings.partials.feature-head', ['key' => F::SESSION_LOCK, 'card' => $cards[F::SESSION_LOCK], 'on' => $enabled[F::SESSION_LOCK]])
            <form method="POST" action="{{ route('settings.features.update', F::SESSION_LOCK) }}" class="card-body space-y-4">
                @csrf
                <ul class="list-disc space-y-1 pl-5 text-sm text-surface-600 dark:text-surface-300">
                    <li>Berlaku untuk <strong>Kick</strong> & <strong>Force close</strong> di Pengguna Online (web & aplikasi). Isolir, ganti paket & pemutusan otomatis lain tidak dikunci.</li>
                    <li>Memakai atribut FreeRADIUS <code>Auth-Type := Reject</code> di radcheck; dilepas otomatis tiap menit setelah waktunya habis. Penolakan tampil di Log Autentikasi sebagai "Dikunci sementara".</li>
                    <li>Menonaktifkan fitur langsung melepas semua kunci yang masih berlaku.</li>
                </ul>
                <div class="max-w-xs">
                    <label class="label" for="session_lock_minutes">Lama kunci (menit)</label>
                    <input id="session_lock_minutes" name="session_lock_minutes" type="number" min="{{ F::SESSION_LOCK_MIN_MINUTES }}" max="{{ F::SESSION_LOCK_MAX_MINUTES }}" value="{{ old('session_lock_minutes', $lockMinutes) }}" class="input" required>
                </div>
                @include('settings.partials.feature-actions', ['on' => $enabled[F::SESSION_LOCK],
                    'confirmOn' => 'Aktifkan kunci sesi? Pelanggan yang diputus admin tidak bisa login selama waktu yang ditentukan.'])
            </form>

            @if($activeLocks->isNotEmpty())
                <div class="border-t border-surface-200 dark:border-surface-800">
                    <p class="px-5 pt-4 text-sm font-medium text-surface-900 dark:text-white">Sedang dikunci ({{ $activeLocks->count() }})</p>
                    <ul class="divide-y divide-surface-100 px-5 pb-2 dark:divide-surface-800">
                        @foreach($activeLocks as $lock)
                            <li class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm">
                                <span><span class="font-mono text-surface-900 dark:text-white">{{ $lock->username }}</span>
                                    <span class="text-surface-500"> · {{ $lock->reason }} · s/d {{ \Illuminate\Support\Carbon::parse($lock->locked_until)->format('H:i') }}</span></span>
                                <form method="POST" action="{{ route('settings.features.release-lock') }}">
                                    @csrf <input type="hidden" name="username" value="{{ $lock->username }}">
                                    <button class="btn-ghost btn-sm">Lepas kunci</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </section>

        {{-- 5. Persetujuan kas --}}
        <section id="{{ F::CASH_APPROVAL }}" class="card scroll-mt-24">
            @include('settings.partials.feature-head', ['key' => F::CASH_APPROVAL, 'card' => $cards[F::CASH_APPROVAL], 'on' => $enabled[F::CASH_APPROVAL]])
            <form method="POST" action="{{ route('settings.features.update', F::CASH_APPROVAL) }}" class="card-body space-y-4">
                @csrf
                <ul class="list-disc space-y-1 pl-5 text-sm text-surface-600 dark:text-surface-300">
                    <li><strong>Administrator</strong> atau <strong>Finance</strong> mengajukan ubah/hapus transaksi di Kas & Bank dengan <strong>alasan</strong>; saldo & jurnal belum berubah.</li>
                    <li><strong>Administrator lain</strong> (bukan yang mengajukan) menyetujui atau menolak di <a href="{{ route('bank-transactions.approvals') }}" class="font-semibold underline">Keuangan › Persetujuan Kas</a>. Pemeriksaan tutup buku, gaji, pinjaman & transfer diulang saat disetujui; transaksi yang berubah setelah diajukan harus diajukan ulang.</li>
                    <li>Pengajuan, persetujuan & penolakan tercatat di Log Aktivitas. Transaksi baru (pemasukan, pengeluaran, transfer) tidak perlu persetujuan.</li>
                    <li>Butuh minimal <strong>2 Administrator aktif</strong> (sekarang {{ $administratorCount }}). Menonaktifkan tidak menghapus pengajuan yang masih menunggu ({{ $pendingCashRequests }}); pengajuan itu tetap bisa disetujui/ditolak.</li>
                </ul>
                <input type="hidden" name="enabled" value="{{ $enabled[F::CASH_APPROVAL] ? 0 : 1 }}">
                @include('settings.partials.feature-actions', ['on' => $enabled[F::CASH_APPROVAL], 'toggleOnly' => true,
                    'confirmOn' => 'Aktifkan persetujuan kas? Ubah & hapus transaksi Kas & Bank harus disetujui administrator lain.'])
            </form>
        </section>
    </div>
</x-app-layout>
