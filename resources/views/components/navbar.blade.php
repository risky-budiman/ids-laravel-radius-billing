@php
    $isPortal = request()->is('client*') || request()->routeIs('customer.*');
    $user = auth('customer')->user() ?: auth('web')->user();
    $initials = collect(preg_split('/\s+/', trim($user->name ?? 'U')))->filter()->take(2)
        ->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
    $isAdministratorUser = $user instanceof \App\Models\User && $user->isAdministrator();
@endphp

<header class="sticky top-0 z-20 h-16 shrink-0 bg-white/85 dark:bg-surface-900/85 backdrop-blur-md border-b border-surface-200 dark:border-surface-800">
    <div class="flex items-center justify-between gap-3 h-full px-4 sm:px-6">

        {{-- Kiri: menu mobile & pencarian --}}
        <div class="flex items-center gap-2 flex-1 min-w-0" x-data="{
            searchQuery: '',
            searchResults: [],
            isSearching: false,
            mobileSearchOpen: false,
            _ctrl: null,
            search() {
                const q = this.searchQuery.trim();
                if (q.length < 2) { this.searchResults = []; return; }
                this.isSearching = true;
                if (this._ctrl) this._ctrl.abort();
                this._ctrl = new AbortController();
                fetch('{{ route('api.search') }}?q=' + encodeURIComponent(q), {
                    headers: { 'Accept': 'application/json' },
                    signal: this._ctrl.signal,
                })
                    .then(res => res.ok ? res.json() : [])
                    .then(data => { this.searchResults = Array.isArray(data) ? data : []; this.isSearching = false; })
                    .catch(e => { if (e.name !== 'AbortError') { this.searchResults = []; this.isSearching = false; } });
            },
            close() { this.searchQuery = ''; this.searchResults = []; this.mobileSearchOpen = false; },
            focusSearch() { this.mobileSearchOpen = true; this.$nextTick(() => this.$refs.searchInput.focus()); }
        }" @click.outside="close()" @keydown.window.ctrl.k.prevent="focusSearch()" @keydown.window.meta.k.prevent="focusSearch()">

            @unless($isPortal)
                <button type="button" @click="sidebarOpen = true" class="btn-ghost btn-icon lg:hidden" aria-label="Buka menu">
                    <x-icon name="menu" class="w-5 h-5" />
                </button>

                <button type="button" @click="focusSearch()" class="btn-ghost btn-icon sm:hidden" aria-label="Cari">
                    <x-icon name="search" class="w-5 h-5" />
                </button>

                <div class="relative w-full max-w-md hidden sm:block"
                     :class="mobileSearchOpen && '!block fixed inset-x-0 top-16 px-4 py-3 bg-white dark:bg-surface-900 border-b border-surface-200 dark:border-surface-800 shadow-elevated z-50 max-w-none sm:static sm:p-0 sm:bg-transparent sm:border-0 sm:shadow-none sm:max-w-md'">
                    <div class="relative">
                        <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-surface-400">
                            <x-icon name="search" class="w-4 h-4" x-show="!isSearching" />
                            <svg x-show="isSearching" x-cloak class="w-4 h-4 animate-spin text-primary-600" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                        </span>
                        <input type="search" x-ref="searchInput" x-model="searchQuery" @input.debounce.300ms="search" @keydown.escape="close()"
                               class="input !h-9 pl-9 pr-16 bg-surface-50 dark:bg-surface-800/60 border-surface-200 dark:border-surface-700 shadow-none"
                               placeholder="Cari pelanggan, invoice, tiket…" autocomplete="off" aria-label="Pencarian global">
                        <kbd class="hidden sm:flex pointer-events-none absolute inset-y-0 right-2 my-auto h-5 items-center rounded border border-surface-200 dark:border-surface-700 bg-white dark:bg-surface-900 px-1.5 font-sans text-[10px] font-medium text-surface-400">Ctrl K</kbd>
                    </div>

                    {{-- Hasil pencarian --}}
                    <div x-show="searchQuery.trim().length >= 2" x-cloak x-transition.opacity.duration.150ms
                         class="absolute left-4 right-4 sm:left-0 sm:right-0 mt-2 card shadow-elevated overflow-hidden z-50">
                        <div class="max-h-96 overflow-y-auto py-1">
                            <template x-if="searchResults.length === 0 && !isSearching">
                                <p class="px-4 py-6 text-center text-sm text-surface-500 dark:text-surface-400">
                                    Tidak ada hasil untuk “<span class="font-medium text-surface-700 dark:text-surface-200" x-text="searchQuery"></span>”
                                </p>
                            </template>
                            <template x-for="result in searchResults" :key="result.url">
                                <a :href="result.url" class="flex items-center gap-3 px-4 py-2.5 hover:bg-surface-50 dark:hover:bg-surface-800/60 transition-colors">
                                    <span class="flex items-center justify-center w-8 h-8 rounded-lg bg-surface-100 dark:bg-surface-800 text-surface-500 dark:text-surface-400 shrink-0">
                                        <template x-if="result.icon === 'user'"><x-icon name="user" class="w-4 h-4" /></template>
                                        <template x-if="result.icon === 'bill'"><x-icon name="document" class="w-4 h-4" /></template>
                                        <template x-if="result.icon === 'ticket'"><x-icon name="ticket" class="w-4 h-4" /></template>
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-sm font-medium text-surface-900 dark:text-white truncate" x-text="result.title"></span>
                                        <span class="block text-xs text-surface-500 dark:text-surface-400 truncate" x-text="result.subtitle"></span>
                                    </span>
                                    <span class="badge-gray shrink-0" x-text="result.type"></span>
                                </a>
                            </template>
                        </div>
                    </div>
                </div>
            @endunless
        </div>

        {{-- Kanan: tema, notifikasi, profil --}}
        <div class="flex items-center gap-1 sm:gap-2" x-data="{
                theme: localStorage.getItem('theme') || 'system',
                themeMenuOpen: false,
                setTheme(val) {
                    this.theme = val;
                    localStorage.setItem('theme', val);
                    if (val === 'dark' || (val === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                        document.documentElement.classList.add('dark');
                    } else {
                        document.documentElement.classList.remove('dark');
                    }
                    this.themeMenuOpen = false;
                }
            }">

            {{-- Tema --}}
            <div class="relative">
                <button type="button" @click="themeMenuOpen = !themeMenuOpen" @click.outside="themeMenuOpen = false" class="btn-ghost btn-icon" aria-label="Ganti tema">
                    <x-icon name="sun" class="w-5 h-5" x-show="theme === 'light'" />
                    <x-icon name="moon" class="w-5 h-5" x-show="theme === 'dark'" x-cloak />
                    <x-icon name="monitor" class="w-5 h-5" x-show="theme === 'system'" x-cloak />
                </button>
                <div x-show="themeMenuOpen" x-cloak x-transition.opacity.duration.150ms class="absolute right-0 z-30 w-36 mt-2 p-1 card shadow-elevated">
                    @foreach(['light' => ['sun', 'Terang'], 'dark' => ['moon', 'Gelap'], 'system' => ['monitor', 'Sistem']] as $val => [$ico, $lbl])
                        <button type="button" @click="setTheme('{{ $val }}')"
                                class="flex items-center gap-2.5 w-full px-2.5 py-1.5 rounded-md text-sm text-surface-700 dark:text-surface-300 hover:bg-surface-100 dark:hover:bg-surface-800"
                                :class="theme === '{{ $val }}' && '!text-primary-600 dark:!text-primary-400 font-medium'">
                            <x-icon :name="$ico" class="w-4 h-4" /> {{ $lbl }}
                        </button>
                    @endforeach
                </div>
            </div>

            @unless($isPortal)
            {{-- Notifikasi --}}
            <div class="relative" x-data="notificationBell({
                    feedUrl: @js(route('api.notifications')),
                    readUrl: @js(route('api.notifications.read')),
                    destroyUrl: @js(route('notifications.destroy', '00000000-0000-0000-0000-000000000000')),
                    openUrl: @js(route('notifications.open', '00000000-0000-0000-0000-000000000000')),
                    userId: @js(auth()->id()),
                    appName: @js(get_setting('company_name', 'Radius ISP')),
                    icon: @js(asset('favicon.png')),
                 })" x-init="init()" @keydown.escape.window="isOpen = false">
                <button type="button" @click="toggle()" class="btn-ghost btn-icon relative" :aria-expanded="isOpen"
                        :aria-label="unreadCount ? `Notifikasi, ${unreadCount} belum dibaca` : 'Notifikasi'">
                    <x-icon name="bell" class="w-5 h-5" />
                    <span x-show="unreadCount > 0" x-cloak x-text="unreadCount > 99 ? '99+' : unreadCount"
                          class="absolute top-1 right-1 min-w-[16px] h-4 px-1 rounded-full bg-rose-500 text-white text-[10px] font-semibold leading-4 text-center ring-2 ring-white dark:ring-surface-900"></span>
                </button>

                <div x-show="isOpen" x-cloak @click.outside="isOpen = false"
                     x-transition:enter="transition ease-out duration-150" x-transition:enter-start="opacity-0 -translate-y-1" x-transition:enter-end="opacity-100 translate-y-0"
                     x-transition:leave="transition ease-in duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                     class="fixed inset-x-3 top-16 sm:absolute sm:inset-x-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-[26rem] card shadow-elevated overflow-hidden z-50 flex flex-col max-h-[calc(100vh-5rem)]"
                     role="dialog" aria-label="Notifikasi">
                    {{-- Kepala --}}
                    <div class="px-4 pt-3.5 pb-3 border-b border-surface-200 dark:border-surface-800">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2">
                                <p class="text-[15px] font-semibold text-surface-900 dark:text-white">Notifikasi</p>
                                <span x-show="unreadCount > 0" x-cloak class="rounded-full bg-primary-50 px-2 py-0.5 text-[11px] font-semibold text-primary-700 dark:bg-primary-500/15 dark:text-primary-300"
                                      x-text="`${unreadCount} baru`"></span>
                            </div>
                            <div class="flex items-center gap-0.5">
                                <button type="button" @click="markAllRead()" :disabled="!unreadCount"
                                        class="btn-ghost btn-sm !h-7 !px-2 text-xs !text-primary-600 dark:!text-primary-400 disabled:!text-surface-400 disabled:cursor-not-allowed"
                                        title="Tandai semua sudah dibaca">
                                    <x-icon name="check" class="w-3.5 h-3.5" /> Tandai semua dibaca
                                </button>
                            </div>
                        </div>
                        <div class="mt-3 inline-flex rounded-lg bg-surface-100 p-0.5 text-xs font-medium dark:bg-surface-800" role="tablist">
                            <button type="button" role="tab" @click="setFilter('all')" :aria-selected="filter === 'all'"
                                    class="rounded-md px-3 py-1 transition" :class="filter === 'all' ? 'bg-white text-surface-900 shadow-sm dark:bg-surface-700 dark:text-white' : 'text-surface-500 hover:text-surface-700 dark:text-surface-400'">Semua</button>
                            <button type="button" role="tab" @click="setFilter('unread')" :aria-selected="filter === 'unread'"
                                    class="rounded-md px-3 py-1 transition" :class="filter === 'unread' ? 'bg-white text-surface-900 shadow-sm dark:bg-surface-700 dark:text-white' : 'text-surface-500 hover:text-surface-700 dark:text-surface-400'">Belum dibaca</button>
                        </div>
                    </div>

                    <div x-show="needPermission" x-cloak class="flex items-center justify-between gap-3 px-4 py-2 bg-amber-50 dark:bg-amber-500/10 border-b border-amber-200/70 dark:border-amber-500/20">
                        <span class="text-xs text-amber-800 dark:text-amber-300">Aktifkan suara & notifikasi desktop agar tidak terlewat.</span>
                        <button type="button" @click.stop="requestPermission()" class="btn btn-sm !h-7 shrink-0 bg-amber-500 text-white hover:bg-amber-600">Aktifkan</button>
                    </div>

                    {{-- Daftar --}}
                    <div class="flex-1 overflow-y-auto overscroll-contain sm:max-h-[26rem]">
                        <template x-if="loading && !loaded">
                            <div class="divide-y divide-surface-100 dark:divide-surface-800">
                                <template x-for="i in 4" :key="i">
                                    <div class="flex gap-3 px-4 py-3.5 animate-pulse">
                                        <div class="h-9 w-9 rounded-full bg-surface-100 dark:bg-surface-800"></div>
                                        <div class="flex-1 space-y-2 py-1"><div class="h-3 w-2/3 rounded bg-surface-100 dark:bg-surface-800"></div><div class="h-3 w-1/2 rounded bg-surface-100 dark:bg-surface-800"></div></div>
                                    </div>
                                </template>
                            </div>
                        </template>

                        <template x-if="error && !items.length">
                            <div class="px-6 py-10 text-center">
                                <p class="text-sm font-medium text-surface-700 dark:text-surface-200">Notifikasi gagal dimuat</p>
                                <button type="button" @click="fetchFeed()" class="mt-2 text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">Coba lagi</button>
                            </div>
                        </template>

                        <template x-if="loaded && !error && !items.length">
                            <div class="px-6 py-12 text-center">
                                <div class="mx-auto mb-3 grid h-11 w-11 place-items-center rounded-full bg-surface-100 text-surface-400 dark:bg-surface-800">
                                    <x-icon name="inbox" class="h-5 w-5" />
                                </div>
                                <p class="text-sm font-medium text-surface-700 dark:text-surface-200" x-text="filter === 'unread' ? 'Semua sudah dibaca' : 'Belum ada notifikasi'"></p>
                                <p class="mt-0.5 text-xs text-surface-500 dark:text-surface-400">Notifikasi tiket, balasan pelanggan & purchase order muncul di sini.</p>
                            </div>
                        </template>

                        <template x-for="group in grouped" :key="group.day">
                            <section>
                                <p class="sticky top-0 z-[1] bg-white/95 px-4 pb-1 pt-3 text-[11px] font-semibold uppercase tracking-wider text-surface-400 backdrop-blur dark:bg-surface-900/95 dark:text-surface-500" x-text="group.day"></p>
                                <template x-for="n in group.items" :key="n.id">
                                    <div class="group relative flex cursor-pointer items-start gap-3 px-4 py-3 transition-colors hover:bg-surface-50 dark:hover:bg-surface-800/40"
                                         :class="!n.read && 'bg-primary-50/40 dark:bg-primary-500/[0.06]'"
                                         @click="open(n)" @keydown.enter="open(n)" tabindex="0" role="link">
                                        <span class="relative mt-0.5 grid h-9 w-9 shrink-0 place-items-center rounded-full" :class="toneClass(n.tone)">
                                            <span x-show="n.icon === 'ticket'"><x-icon name="ticket" class="h-[18px] w-[18px]" /></span>
                                            <span x-show="n.icon === 'chat'"><x-icon name="chat" class="h-[18px] w-[18px]" /></span>
                                            <span x-show="n.icon === 'receipt'"><x-icon name="receipt" class="h-[18px] w-[18px]" /></span>
                                            <span x-show="!['ticket', 'chat', 'receipt'].includes(n.icon)"><x-icon name="bell" class="h-[18px] w-[18px]" /></span>
                                        </span>
                                        <div class="min-w-0 flex-1 pr-6">
                                            <p class="text-sm leading-snug" :class="n.read ? 'text-surface-600 dark:text-surface-300' : 'font-semibold text-surface-900 dark:text-white'" x-text="n.title"></p>
                                            <p x-show="n.body" class="mt-0.5 line-clamp-2 text-[13px] leading-snug text-surface-500 dark:text-surface-400" x-text="n.body"></p>
                                            <p class="mt-1 text-[11px] text-surface-400 dark:text-surface-500" :title="n.created_at ? new Date(n.created_at).toLocaleString('id-ID') : ''" x-text="n.time"></p>
                                        </div>
                                        <span x-show="!n.read" class="absolute right-4 top-4 h-2 w-2 rounded-full bg-primary-500 group-hover:hidden"></span>
                                        <div class="absolute right-2 top-2.5 hidden items-center gap-0.5 group-hover:flex group-focus-within:flex">
                                            <button type="button" x-show="!n.read" @click.stop="markRead(n)" class="rounded-md p-1.5 text-surface-400 hover:bg-surface-200/70 hover:text-primary-600 dark:hover:bg-surface-700" title="Tandai sudah dibaca">
                                                <x-icon name="check" class="h-4 w-4" />
                                            </button>
                                            <button type="button" @click.stop="remove(n)" class="rounded-md p-1.5 text-surface-400 hover:bg-surface-200/70 hover:text-rose-600 dark:hover:bg-surface-700" title="Hapus notifikasi">
                                                <x-icon name="x" class="h-4 w-4" />
                                            </button>
                                        </div>
                                    </div>
                                </template>
                            </section>
                        </template>
                    </div>

                    <a href="{{ route('notifications.index') }}" class="flex items-center justify-center gap-1 border-t border-surface-200 bg-surface-50/70 px-4 py-2.5 text-sm font-medium text-primary-600 hover:bg-surface-100 dark:border-surface-800 dark:bg-surface-800/30 dark:text-primary-400 dark:hover:bg-surface-800/60">
                        Lihat semua notifikasi <x-icon name="chevron-right" class="h-3.5 w-3.5" />
                    </a>
                </div>
            </div>
            @endunless

            <div class="hidden sm:block w-px h-6 mx-1 bg-surface-200 dark:bg-surface-800"></div>

            {{-- Profil --}}
            <x-dropdown align="right" width="56">
                <x-slot name="trigger">
                    <button type="button" class="flex items-center gap-2 rounded-lg p-1 pr-2 hover:bg-surface-100 dark:hover:bg-surface-800 transition-colors">
                        <span class="w-8 h-8 rounded-full bg-primary-600 text-white flex items-center justify-center text-xs font-semibold">{{ $initials ?: 'U' }}</span>
                        <span class="hidden md:block text-sm font-medium text-surface-700 dark:text-surface-200 max-w-[10rem] truncate">{{ $user->name ?? 'User' }}</span>
                        <x-icon name="chevron-down" class="hidden md:block w-4 h-4 text-surface-400" />
                    </button>
                </x-slot>

                <x-slot name="content">
                    <div class="px-4 py-3 border-b border-surface-200 dark:border-surface-800">
                        <p class="text-sm font-medium text-surface-900 dark:text-white truncate">{{ $user->name ?? 'User' }}</p>
                        <p class="text-xs text-surface-500 dark:text-surface-400 truncate">{{ $user->email ?? $user->customer_code ?? '' }}</p>
                    </div>
                    <div class="py-1">
                        @unless($isPortal)
                            <x-dropdown-link :href="route('profile.edit')">
                                <x-icon name="user" class="w-4 h-4 text-surface-400" /> Profil Saya
                            </x-dropdown-link>
                            @if($isAdministratorUser)
                                <x-dropdown-link :href="route('settings.index')">
                                    <x-icon name="office" class="w-4 h-4 text-surface-400" /> Pengaturan Aplikasi
                                </x-dropdown-link>
                            @endif
                        @endunless
                    </div>
                    <div class="py-1 border-t border-surface-200 dark:border-surface-800">
                        <form method="POST" action="{{ $user && $user->isCustomer() ? route('customer.logout') : route('logout') }}">
                            @csrf
                            <button type="submit" class="flex items-center gap-2.5 w-full px-4 py-2 text-sm text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10 transition-colors">
                                <x-icon name="logout" class="w-4 h-4" /> Keluar
                            </button>
                        </form>
                    </div>
                </x-slot>
            </x-dropdown>
        </div>
    </div>
</header>
