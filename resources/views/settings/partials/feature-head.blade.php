{{-- Kepala kartu fitur opsional: $card = [judul, ikon, deskripsi], $on = aktif --}}
<div class="card-header items-start gap-4">
    <div class="flex min-w-0 items-start gap-3">
        <span class="mt-0.5 grid h-10 w-10 shrink-0 place-items-center rounded-lg {{ $on ? 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400' : 'bg-surface-100 text-surface-500 dark:bg-surface-800 dark:text-surface-400' }}">
            <x-icon :name="$card[1]" class="h-5 w-5" />
        </span>
        <div class="min-w-0">
            <h3 class="card-title flex flex-wrap items-center gap-2">
                {{ $card[0] }}
                <span class="{{ $on ? 'badge-success' : 'badge-gray' }}">{{ $on ? 'Aktif' : 'Nonaktif' }}</span>
            </h3>
            <p class="mt-0.5 text-sm text-surface-500 dark:text-surface-400">{{ $card[2] }}</p>
        </div>
    </div>
</div>
