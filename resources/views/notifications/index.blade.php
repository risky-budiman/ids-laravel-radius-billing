@php
    $tones = [
        'rose' => 'bg-rose-50 text-rose-600 dark:bg-rose-500/15 dark:text-rose-400',
        'sky' => 'bg-sky-50 text-sky-600 dark:bg-sky-500/15 dark:text-sky-400',
        'amber' => 'bg-amber-50 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400',
        'primary' => 'bg-primary-50 text-primary-600 dark:bg-primary-500/15 dark:text-primary-400',
    ];
    $readCount = $totalCount - $unreadCount;
@endphp
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="font-bold text-2xl text-surface-900 dark:text-white leading-tight">Notifikasi</h2>
                <p class="text-sm text-surface-500 dark:text-surface-400">Tiket baru, balasan pelanggan & purchase order yang ditujukan kepada Anda.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <form method="POST" action="{{ route('notifications.read') }}">
                    @csrf
                    <button type="submit" class="btn-secondary" @disabled(! $unreadCount)><x-icon name="check" class="h-4 w-4" /> Tandai semua dibaca</button>
                </form>
                <form method="POST" action="{{ route('notifications.destroy-read') }}" onsubmit="return confirm('Hapus {{ $readCount }} notifikasi yang sudah dibaca? Tindakan ini tidak bisa dibatalkan.')">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn-ghost text-rose-600 hover:text-rose-700 dark:text-rose-400" @disabled(! $readCount)><x-icon name="trash" class="h-4 w-4" /> Hapus yang sudah dibaca</button>
                </form>
            </div>
        </div>
    </x-slot>

    <div class="mx-auto max-w-3xl space-y-5">
        @if(session('success'))
            <div class="flex items-start gap-2.5 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-300"><x-icon name="check-circle" class="mt-0.5 h-4 w-4 shrink-0" /> {{ session('success') }}</div>
        @endif

        <div class="flex items-center justify-between gap-3">
            <nav class="inline-flex rounded-lg bg-surface-100 p-0.5 text-sm font-medium dark:bg-surface-800" aria-label="Filter notifikasi">
                @foreach(['all' => ['Semua', $totalCount], 'unread' => ['Belum dibaca', $unreadCount]] as $key => [$label, $count])
                    <a href="{{ route('notifications.index', $key === 'all' ? [] : ['filter' => $key]) }}" @if($filter === $key) aria-current="page" @endif
                       class="inline-flex items-center gap-1.5 rounded-md px-3.5 py-1.5 transition {{ $filter === $key ? 'bg-white text-surface-900 shadow-sm dark:bg-surface-700 dark:text-white' : 'text-surface-500 hover:text-surface-800 dark:text-surface-400 dark:hover:text-surface-200' }}">
                        {{ $label }}
                        <span class="rounded-full px-1.5 text-[11px] tabular-nums {{ $filter === $key ? 'bg-primary-50 text-primary-700 dark:bg-primary-500/20 dark:text-primary-300' : 'bg-surface-200/70 text-surface-500 dark:bg-surface-700 dark:text-surface-400' }}">{{ number_format($count, 0, ',', '.') }}</span>
                    </a>
                @endforeach
            </nav>
        </div>

        <div class="card overflow-hidden">
            @forelse($groups as $day => $items)
                <section>
                    <h3 class="border-b border-surface-100 bg-surface-50/70 px-5 py-2 text-[11px] font-semibold uppercase tracking-wider text-surface-500 dark:border-surface-800 dark:bg-surface-800/40 dark:text-surface-400">{{ $day }}</h3>
                    <ul class="divide-y divide-surface-100 dark:divide-surface-800">
                        @foreach($items as $n)
                        <li class="group relative flex items-start gap-4 px-5 py-4 transition-colors hover:bg-surface-50 dark:hover:bg-surface-800/30 {{ $n['read'] ? '' : 'bg-primary-50/40 dark:bg-primary-500/[0.06]' }}">
                            <span class="mt-0.5 grid h-10 w-10 shrink-0 place-items-center rounded-full {{ $tones[$n['tone']] ?? $tones['primary'] }}">
                                <x-icon :name="$n['icon']" class="h-5 w-5" />
                            </span>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-start justify-between gap-3">
                                    <p class="text-sm leading-snug {{ $n['read'] ? 'text-surface-700 dark:text-surface-300' : 'font-semibold text-surface-900 dark:text-white' }}">
                                        @if($n['url'])
                                            <a href="{{ route('notifications.open', $n['id']) }}" class="after:absolute after:inset-0 focus:outline-none focus-visible:underline">{{ $n['title'] }}</a>
                                        @else
                                            {{ $n['title'] }}
                                        @endif
                                    </p>
                                    @unless($n['read'])
                                        <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-primary-500" aria-label="Belum dibaca"></span>
                                    @endunless
                                </div>
                                @if($n['body'])
                                    <p class="mt-0.5 text-sm text-surface-500 dark:text-surface-400">{{ $n['body'] }}</p>
                                @endif
                                <div class="relative z-[1] mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-surface-400 dark:text-surface-500">
                                    <time datetime="{{ $n['created_at'] }}" title="{{ $n['created_at'] ? \Illuminate\Support\Carbon::parse($n['created_at'])->timezone(config('app.timezone'))->locale('id')->translatedFormat('l, d F Y H:i') : '' }}">{{ $n['time'] }}</time>
                                    @unless($n['read'])
                                        <form method="POST" action="{{ route('notifications.read') }}">
                                            @csrf <input type="hidden" name="id" value="{{ $n['id'] }}">
                                            <button type="submit" class="font-medium text-primary-600 hover:underline dark:text-primary-400">Tandai dibaca</button>
                                        </form>
                                    @endunless
                                    <form method="POST" action="{{ route('notifications.destroy', $n['id']) }}">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="font-medium text-surface-500 hover:text-rose-600 hover:underline dark:hover:text-rose-400">Hapus</button>
                                    </form>
                                </div>
                            </div>
                        </li>
                        @endforeach
                    </ul>
                </section>
            @empty
                <div class="px-6 py-16 text-center">
                    <div class="mx-auto mb-3 grid h-12 w-12 place-items-center rounded-full bg-surface-100 text-surface-400 dark:bg-surface-800">
                        <x-icon name="inbox" class="h-6 w-6" />
                    </div>
                    <p class="font-medium text-surface-800 dark:text-surface-100">{{ $filter === 'unread' ? 'Semua notifikasi sudah dibaca' : 'Belum ada notifikasi' }}</p>
                    <p class="mt-1 text-sm text-surface-500 dark:text-surface-400">Notifikasi tiket, balasan pelanggan & purchase order akan muncul di sini.</p>
                    @if($filter === 'unread' && $totalCount)
                        <a href="{{ route('notifications.index') }}" class="mt-4 inline-flex text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">Lihat semua notifikasi</a>
                    @endif
                </div>
            @endforelse

            @if($notifications->hasPages())
                <div class="border-t border-surface-200 px-4 py-3 dark:border-surface-800">{{ $notifications->links() }}</div>
            @endif
        </div>
    </div>
</x-app-layout>
