@php use App\Models\GatewayTransaction; $current = $summaries[$provider]; @endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Payment Gateway</h2>
            <p class="page-subtitle">Saldo gateway di aplikasi vs saldo asli, biaya transaksi otomatis per metode, tarik saldo ke bank, dan penyesuaian.</p>
        </div>
    </x-slot>

    <div class="max-w-6xl space-y-6">
        @include('hr._flash')

        <div class="grid gap-3 sm:grid-cols-3">
            @foreach($summaries as $s)
                <a href="{{ route('gateways.index', ['gateway' => $s['key']]) }}" class="card block {{ $s['key'] === $provider ? 'ring-2 ring-primary-500' : '' }}">
                    <div class="card-body">
                        <p class="text-xs text-surface-500">{{ $s['name'] }}</p>
                        <p class="text-lg font-semibold">{{ rupiah($s['balance']) }}</p>
                        <p class="text-xs text-surface-500">{{ $s['unsettled'] }} pembayaran belum dicairkan</p>
                        <p class="text-xs text-surface-500">Biaya bulan ini {{ rupiah($s['fees_month']) }}@if($s['no_rule']) · <span class="text-amber-600">{{ $s['no_rule'] }} transaksi tanpa tarif</span>@endif</p>
                    </div>
                </a>
            @endforeach
        </div>

        <div class="grid gap-6 lg:grid-cols-2">
            {{-- Sinkron saldo --}}
            <div class="card">
                <div class="card-header"><h3 class="card-title">Sinkron saldo {{ $current['name'] }}</h3></div>
                <div class="card-body space-y-3 text-sm">
                    <p>Saldo di aplikasi: <b>{{ rupiah($current['balance']) }}</b></p>
                    @if($provider === 'xendit')
                        <p>Saldo asli (API Xendit):
                            @if($live !== null)<b>{{ rupiah($live) }}</b> · selisih <b class="{{ abs($current['balance'] - $live) >= 1 ? 'text-rose-600' : 'text-emerald-600' }}">{{ rupiah($current['balance'] - $live) }}</b>
                            @else<a href="{{ route('gateways.index', ['gateway' => 'xendit', 'check' => 1]) }}" class="text-primary-600 underline">Cek sekarang</a> (butuh Secret Key Xendit di Integrasi)@endif</p>
                    @else
                        <p class="text-surface-500">{{ $current['name'] }} tidak menyediakan API saldo: lihat saldo di dashboard {{ $current['name'] }}, lalu isi di bawah.</p>
                    @endif
                    <form method="POST" action="{{ route('gateways.adjust') }}" class="grid gap-3 sm:grid-cols-2 items-end">
                        @csrf <input type="hidden" name="provider" value="{{ $provider }}">
                        <div><label class="label">Saldo asli saat ini</label><input type="number" step="1" min="0" name="actual_balance" value="{{ $live !== null ? (int) $live : '' }}" class="input" required></div>
                        <div><label class="label">Tanggal</label><input type="date" name="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="input" required></div>
                        <div class="sm:col-span-2"><label class="label">Akun selisih</label>
                            <select name="account_id" class="input"><option value="">Otomatis (lebih → 5109 Beban Payment Gateway, kurang → 4199 Pendapatan Lain-lain)</option>
                                @foreach($adjustAccounts as $a)<option value="{{ $a->id }}">{{ $a->code }} · {{ $a->name }}</option>@endforeach</select></div>
                        <div class="sm:col-span-2"><label class="label">Catatan</label><input name="note" class="input" maxlength="200" placeholder="mis. biaya transaksi sebelum sinkron diaktifkan"></div>
                        <div><button class="btn-primary" onclick="return confirm('Samakan saldo aplikasi dengan saldo asli? Selisihnya dicatat sebagai satu transaksi penyesuaian.')">Sesuaikan saldo</button></div>
                    </form>
                </div>
            </div>

            {{-- Tarik saldo --}}
            <div class="card">
                <div class="card-header"><h3 class="card-title">Tarik saldo / settlement ke bank</h3></div>
                <form method="POST" action="{{ route('gateways.withdraw') }}" class="card-body grid gap-3 sm:grid-cols-2 items-end text-sm">
                    @csrf <input type="hidden" name="provider" value="{{ $provider }}">
                    <div class="sm:col-span-2"><label class="label">Masuk ke rekening</label>
                        <select name="bank_account_id" class="input" required>@foreach($banks as $b)<option value="{{ $b->id }}">{{ $b->bank_name }} — {{ $b->account_name }}</option>@endforeach</select></div>
                    <div><label class="label">Diterima di bank (Rp)</label><input type="number" name="received" min="1" step="1" class="input" required></div>
                    <div><label class="label">Biaya tarik (Rp)</label><input type="number" name="fee" min="0" step="1" value="0" class="input"></div>
                    <div><label class="label">Tanggal</label><input type="date" name="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="input" required></div>
                    <div><label class="label">Referensi</label><input name="reference" class="input" maxlength="100" placeholder="ID settlement/withdraw"></div>
                    <div class="sm:col-span-2"><button class="btn-primary">Catat penarikan</button>
                        <p class="help-text mt-1">Saldo gateway berkurang sebesar diterima + biaya; biaya masuk 5109. Dana settlement yang terbaca Moota (keterangan memuat {{ $current['name'] }}) dicatat otomatis bila rekeningnya sudah dipetakan di bawah.</p></div>
                </form>
            </div>
        </div>

        {{-- Impor laporan payout --}}
        <div class="card">
            <div class="card-header"><h3 class="card-title">Impor Laporan Payout {{ $current['name'] }}</h3></div>
            <form method="POST" action="{{ route('gateways.import') }}" enctype="multipart/form-data" class="card-body flex flex-wrap items-end gap-3 text-sm">
                @csrf <input type="hidden" name="provider" value="{{ $provider }}">
                <div><label class="label">File laporan (CSV / Excel)</label><input type="file" name="file" accept=".csv,.txt,.xlsx,.xls" class="input" required></div>
                <button class="btn-secondary">Unggah & pratinjau</button>
                <p class="help-text w-full">Unduh Laporan Payout/Settlement dari dashboard {{ $current['name'] }}. Biaya estimasi dari tarif diganti biaya asli per transaksi, dan payout bisa dicatat sekaligus — tidak perlu menghitung.</p>
            </form>
        </div>

        {{-- Tarif --}}
        <div class="card">
            <div class="card-header"><h3 class="card-title">Tarif biaya {{ $current['name'] }} per metode bayar</h3></div>
            <div class="card-body space-y-3 text-sm">
                <p class="text-surface-500">Isi sesuai kontrak/tarif di dashboard {{ $current['name'] }}. Biaya = nominal × persen + biaya tetap. Metode <code>*</code> = cadangan untuk metode yang belum diatur.
                    Callback pembayaran gateway tidak memuat potongan MDR (field <code>fees</code> Xendit adalah biaya yang dibebankan ke pelanggan), jadi semua gateway memakai tabel ini; bila callback suatu saat mengirim <code>fees_paid_amount</code>, nilai itu yang dipakai. Selisih kecil dengan potongan asli dirapikan lewat Sesuaikan saldo.</p>
                @if($methodsWithoutRule->isNotEmpty())
                    <p class="text-amber-700 dark:text-amber-400">Metode yang sudah dipakai pelanggan tetapi belum punya tarif: @foreach($methodsWithoutRule as $m)<code>{{ $m }}</code>@if(! $loop->last), @endif @endforeach</p>
                @endif
                <table class="table">
                    <thead><tr><th>Metode</th><th>Keterangan</th><th class="text-right">Persen</th><th class="text-right">Tetap</th><th></th></tr></thead>
                    <tbody>
                        @foreach($rules as $r)
                            <tr><td class="font-mono text-xs">{{ $r->method }}</td><td>{{ $r->label }}</td><td class="text-right">{{ rtrim(rtrim(number_format($r->percent, 3, ',', '.'), '0'), ',') }}%</td>
                                <td class="text-right">{{ rupiah($r->fixed) }}</td>
                                <td><form method="POST" action="{{ route('gateways.rules.destroy', $r) }}">@csrf @method('DELETE')<button class="btn-ghost btn-sm">Hapus</button></form></td></tr>
                        @endforeach
                    </tbody>
                </table>
                <form method="POST" action="{{ route('gateways.rules.save') }}" class="grid gap-3 sm:grid-cols-5 items-end">
                    @csrf <input type="hidden" name="provider" value="{{ $provider }}">
                    <div><label class="label">Kode metode</label><input name="method" list="gw-methods" class="input" required placeholder="{{ $provider === 'midtrans' ? 'qris / bank_transfer:bca' : ($provider === 'duitku' ? 'BC / SP / M2' : 'ewallet:ovo') }}">
                        <datalist id="gw-methods">@foreach($methodsWithoutRule as $m)<option value="{{ $m }}">@endforeach<option value="*"></datalist></div>
                    <div><label class="label">Keterangan</label><input name="label" class="input" placeholder="mis. QRIS"></div>
                    <div><label class="label">Persen (%)</label><input type="number" name="percent" step="0.001" min="0" max="100" value="0" class="input" required></div>
                    <div><label class="label">Tetap (Rp)</label><input type="number" name="fixed" step="1" min="0" value="0" class="input" required></div>
                    <div><button class="btn-primary w-full">Simpan tarif</button></div>
                </form>
            </div>
        </div>

        {{-- Buku besar --}}
        <div class="card">
            <div class="card-header"><h3 class="card-title">Riwayat {{ $current['name'] }}</h3></div>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Waktu</th><th>Jenis</th><th>Invoice / ref</th><th>Metode</th><th class="text-right">Nominal</th><th>Catatan</th></tr></thead>
                    <tbody>
                        @forelse($ledgerRows as $r)
                            <tr>
                                <td class="whitespace-nowrap text-sm">{{ $r->occurred_at->locale('id')->translatedFormat('d M Y H:i') }}</td>
                                <td class="text-sm">{{ GatewayTransaction::TYPE_LABELS[$r->type] ?? $r->type }}@if($r->type === 'fee')<span class="block text-xs text-surface-500">{{ $r->fee_source === 'actual' ? 'biaya asli' : 'dari tarif' }}</span>@endif</td>
                                <td class="text-xs">{{ $r->invoice?->invoice_number ?? $r->external_id }}</td>
                                <td class="text-xs font-mono">{{ $r->payment_method }}</td>
                                <td class="text-right whitespace-nowrap {{ in_array($r->type, ['fee', 'withdrawal_fee', 'withdrawal']) ? 'text-rose-600' : '' }}">{{ in_array($r->type, ['fee', 'withdrawal_fee', 'withdrawal']) ? '−' : '' }}{{ rupiah(abs($r->amount)) }}</td>
                                <td class="text-xs {{ $r->fee_source === 'none' ? 'text-amber-600' : 'text-surface-500' }}">{{ $r->note }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-8 text-center text-sm text-surface-500">Belum ada transaksi tercatat sejak sinkron diaktifkan.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($ledgerRows->hasPages())<div class="card-body">{{ $ledgerRows->links() }}</div>@endif
        </div>

        {{-- Pemetaan Moota --}}
        <div class="card">
            <div class="card-header"><h3 class="card-title">Pemetaan rekening Moota</h3></div>
            <div class="card-body text-sm space-y-3">
                <p class="text-surface-500">Isi <b>bank_id</b> Moota untuk tiap rekening (lihat dashboard Moota / kolom bank_id di Mutasi Bank). Dengan pemetaan, pembayaran invoice dari Moota masuk ke rekening bank yang benar (bukan rekening semu "MOOTA"), dan dana settlement gateway tercatat otomatis sebagai tarik saldo.</p>
                <form method="POST" action="{{ route('gateways.moota') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <div><label class="label">Rekening</label><select name="bank_account_id" class="input">@foreach($allBanks as $b)<option value="{{ $b->id }}">{{ $b->bank_name }} — {{ $b->account_name }}{{ $b->moota_bank_id ? ' (bank_id ' . $b->moota_bank_id . ')' : '' }}</option>@endforeach</select></div>
                    <div><label class="label">bank_id Moota</label><input name="moota_bank_id" class="input" maxlength="100"></div>
                    <button class="btn-secondary">Simpan</button>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
