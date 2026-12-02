@php
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $me = auth()->user();
@endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2 class="font-bold text-2xl text-surface-900 dark:text-white leading-tight">Persetujuan Kas</h2>
            <p class="text-sm text-surface-500 dark:text-surface-400">Pengajuan ubah & hapus transaksi Kas & Bank. Saldo dan jurnal baru berubah setelah disetujui administrator lain.</p>
        </div>
    </x-slot>

    <div class="mx-auto max-w-6xl space-y-5">
        @if(session('success'))
            <div class="flex items-start gap-2.5 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-300"><x-icon name="check-circle" class="mt-0.5 h-4 w-4 shrink-0" /> {{ session('success') }}</div>
        @endif
        @if(session('error') || $errors->any())
            <div class="flex items-start gap-2.5 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-300" role="alert"><x-icon name="exclamation" class="mt-0.5 h-4 w-4 shrink-0" /> {{ session('error') ?: $errors->first() }}</div>
        @endif
        @unless($enabled)
            <div class="rounded-lg border border-surface-200 bg-surface-50 px-4 py-3 text-sm text-surface-600 dark:border-surface-700 dark:bg-surface-800/50 dark:text-surface-300">
                Persetujuan kas sedang <strong>nonaktif</strong> (Pengaturan › Fitur Opsional). Pengajuan yang masih menunggu tetap bisa diproses.
            </div>
        @endunless

        <section class="card">
            <div class="card-body border-b border-surface-100 dark:border-surface-800">
                <h3 class="font-semibold text-surface-900 dark:text-white">Menunggu persetujuan ({{ $pending->count() }})</h3>
            </div>
            @forelse($pending as $req)
                @php
                    $old = $req->snapshot;
                    $new = $req->payload ?? [];
                    $fields = [
                        'description' => ['Keterangan', fn ($v) => $v],
                        'amount' => ['Nominal', fn ($v) => $rp($v)],
                        'transaction_date' => ['Tanggal', fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y H:i') : '—'],
                        'reference_number' => ['Referensi', fn ($v) => $v ?: '—'],
                    ];
                @endphp
                <div class="space-y-3 border-b border-surface-100 p-5 last:border-0 dark:border-surface-800">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $req->action === 'delete' ? 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300' }}">
                                {{ $req->action === 'delete' ? 'HAPUS' : 'UBAH' }}
                            </span>
                            <span class="ml-2 font-mono text-sm text-surface-900 dark:text-white">TRX-{{ $req->bank_transaction_id }}</span>
                            <span class="text-sm text-surface-500"> · {{ $old['account'] ?? '' }} · {{ ($old['type'] ?? '') === 'deposit' ? 'Masuk' : 'Keluar' }}</span>
                        </div>
                        <div class="text-xs text-surface-500">Diajukan {{ $req->requester?->name }} · {{ $req->created_at->format('d/m/Y H:i') }}</div>
                    </div>
                    <p class="text-sm text-surface-700 dark:text-surface-200"><span class="text-surface-500">Alasan:</span> {{ $req->reason }}</p>

                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase text-surface-500">
                                    <th class="py-1 pr-4 font-medium"></th>
                                    <th class="py-1 pr-4 font-medium">Sekarang</th>
                                    @if($req->action === 'edit')<th class="py-1 font-medium">Menjadi</th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($fields as $key => [$label, $fmt])
                                    @php $changed = $req->action === 'edit' && (string) ($new[$key] ?? '') !== (string) ($old[$key] ?? '')
                                        && ! ($key === 'amount' && round((float) ($new[$key] ?? 0), 2) === round((float) ($old[$key] ?? 0), 2))
                                        && ! ($key === 'transaction_date' && \Illuminate\Support\Carbon::parse($new[$key] ?? 'now')->format('Y-m-d H:i') === ($old[$key] ?? null)); @endphp
                                    <tr class="{{ $changed ? 'bg-amber-50/60 dark:bg-amber-500/5' : '' }}">
                                        <td class="py-1 pr-4 text-surface-500">{{ $label }}</td>
                                        <td class="py-1 pr-4 {{ $req->action === 'delete' ? 'line-through text-rose-600' : 'text-surface-700 dark:text-surface-200' }}">{{ $fmt($old[$key] ?? null) }}</td>
                                        @if($req->action === 'edit')<td class="py-1 {{ $changed ? 'font-semibold text-surface-900 dark:text-white' : 'text-surface-500' }}">{{ $fmt($new[$key] ?? null) }}</td>@endif
                                    </tr>
                                @endforeach
                                <tr>
                                    <td class="py-1 pr-4 text-surface-500">Akun</td>
                                    <td class="py-1 pr-4 text-surface-700 dark:text-surface-200">{{ $old['category'] ?? '—' }}</td>
                                    @if($req->action === 'edit')
                                        <td class="py-1 {{ (int) ($new['chart_of_account_id'] ?? 0) !== (int) ($old['chart_of_account_id'] ?? 0) ? 'font-semibold text-surface-900 dark:text-white' : 'text-surface-500' }}">{{ $coa[$new['chart_of_account_id'] ?? 0] ?? '—' }}</td>
                                    @endif
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    @unless($req->transaction)
                        <p class="text-sm text-rose-600">Transaksinya sudah tidak ada.</p>
                    @endunless

                    <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
                        @if(\App\Services\Finance\CashChangeService::canReview($me, $req))
                            <form method="POST" action="{{ route('bank-transactions.approvals.reject', $req) }}" class="flex items-center gap-2">
                                @csrf
                                <input name="note" class="input h-9 w-56 text-sm" placeholder="Catatan penolakan (opsional)" maxlength="500">
                                <button class="btn-ghost btn-sm text-rose-600 dark:text-rose-400">Tolak</button>
                            </form>
                            <form method="POST" action="{{ route('bank-transactions.approvals.approve', $req) }}"
                                  onsubmit="return confirm(@js($req->action === 'delete' ? 'Setujui penghapusan transaksi ini? Saldo & jurnal dikoreksi.' : 'Setujui perubahan transaksi ini? Saldo & jurnal dikoreksi.'))">
                                @csrf
                                <button class="btn-primary btn-sm">Setujui</button>
                            </form>
                        @elseif((int) $req->requested_by === $me->id)
                            <span class="text-xs text-surface-500">Menunggu administrator lain.</span>
                        @endif
                        @if((int) $req->requested_by === $me->id || $me->isAdministrator())
                            <form method="POST" action="{{ route('bank-transactions.approvals.cancel', $req) }}">
                                @csrf
                                <button class="btn-ghost btn-sm">Batalkan pengajuan</button>
                            </form>
                        @endif
                    </div>
                </div>
            @empty
                <p class="p-5 text-sm text-surface-500">Tidak ada pengajuan yang menunggu.</p>
            @endforelse
        </section>

        <section class="card">
            <div class="card-body border-b border-surface-100 dark:border-surface-800">
                <h3 class="font-semibold text-surface-900 dark:text-white">Riwayat</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-surface-100 text-sm dark:divide-surface-800">
                    <thead class="bg-surface-50 text-left text-xs uppercase text-surface-500 dark:bg-surface-800/50">
                        <tr>
                            <th class="px-4 py-2 font-medium">Diproses</th>
                            <th class="px-4 py-2 font-medium">Transaksi</th>
                            <th class="px-4 py-2 font-medium">Alasan</th>
                            <th class="px-4 py-2 font-medium">Pengaju</th>
                            <th class="px-4 py-2 font-medium">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-surface-100 dark:divide-surface-800">
                        @forelse($history as $req)
                            <tr>
                                <td class="whitespace-nowrap px-4 py-2 text-surface-500">{{ $req->reviewed_at?->format('d/m/Y H:i') }}</td>
                                <td class="whitespace-nowrap px-4 py-2"><span class="font-medium">{{ $req->action === 'delete' ? 'Hapus' : 'Ubah' }}</span> <span class="font-mono">TRX-{{ $req->bank_transaction_id }}</span>
                                    <span class="text-surface-500">· {{ $rp($req->snapshot['amount'] ?? 0) }}</span></td>
                                <td class="px-4 py-2 text-surface-600 dark:text-surface-300">{{ \Illuminate\Support\Str::limit($req->reason, 80) }}</td>
                                <td class="whitespace-nowrap px-4 py-2">{{ $req->requester?->name }}</td>
                                <td class="whitespace-nowrap px-4 py-2">
                                    <span class="{{ $req->status === 'approved' ? 'text-emerald-600' : ($req->status === 'rejected' ? 'text-rose-600' : 'text-surface-500') }}">{{ $req->statusLabel() }}</span>
                                    <span class="text-surface-500">· {{ $req->reviewer?->name }}</span>
                                    @if($req->review_note)<div class="text-xs text-surface-500">{{ $req->review_note }}</div>@endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-4 text-surface-500">Belum ada riwayat.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($history->hasPages())<div class="card-body">{{ $history->links() }}</div>@endif
        </section>
    </div>
</x-app-layout>
