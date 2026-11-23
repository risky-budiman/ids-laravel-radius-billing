@php
    $company = get_setting('company_name', 'Radius Billing');
    $appIcon = get_setting('app_icon');
    $companyLogo = get_setting('company_logo');
    $groupIcons = [
        'Mulai' => 'home',
        'Pelanggan & Layanan' => 'users',
        'Keuangan' => 'cash',
        'Operasional' => 'server',
        'Teknis & Server' => 'terminal',
        'Lainnya' => 'document',
    ];
@endphp
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $current['title'] }} · Dokumentasi {{ $company }}</title>
    @if($current['summary'])<meta name="description" content="{{ $current['summary'] }}">@endif

    @if($appIcon)
        <link rel="icon" type="image/png" href="{{ asset('storage/' . $appIcon) }}">
    @elseif($companyLogo)
        <link rel="icon" type="image/png" href="{{ asset('storage/' . $companyLogo) }}">
    @endif

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700&family=jetbrains-mono:400,500&display=swap" rel="stylesheet" />

    <script>
        if (localStorage.theme === 'dark' || (!('theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            document.documentElement.classList.add('dark')
        } else {
            document.documentElement.classList.remove('dark')
        }
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-white dark:bg-surface-950"
      x-data="docsPage(@js($searchIndex), @js(collect($toc)->pluck('id')))"
      @keydown.window.slash="if (!searchOpen && !['INPUT', 'TEXTAREA'].includes($event.target.tagName)) { $event.preventDefault(); openSearch() }"
      @keydown.window.ctrl.k.prevent="openSearch()" @keydown.window.meta.k.prevent="openSearch()"
      @keydown.window.escape="searchOpen = false; navOpen = false">

    {{-- ================= Bilah atas ================= --}}
    <header class="sticky top-0 z-40 border-b border-surface-200/80 bg-white/85 backdrop-blur-md dark:border-surface-800/80 dark:bg-surface-950/85">
        <div class="mx-auto flex h-14 max-w-[90rem] items-center gap-3 px-4 sm:px-6">
            <button type="button" class="btn-ghost btn-sm -ml-2 lg:hidden" @click="navOpen = true" aria-label="Buka menu dokumentasi">
                <x-icon name="menu" class="h-5 w-5" />
            </button>

            <a href="{{ route('docs.index') }}" class="flex min-w-0 items-center gap-2.5">
                @if($companyLogo)
                    <img src="{{ asset('storage/' . $companyLogo) }}" alt="" class="h-7 w-7 rounded-lg object-contain">
                @else
                    <span class="grid h-7 w-7 place-items-center rounded-lg bg-primary-600 text-white"><x-icon name="book-open" class="h-4 w-4" /></span>
                @endif
                <span class="hidden truncate text-sm font-semibold text-surface-900 sm:inline dark:text-white">{{ $company }}</span>
                <span class="hidden rounded-md bg-surface-100 px-1.5 py-0.5 text-[11px] font-medium text-surface-500 sm:inline dark:bg-surface-800 dark:text-surface-400">Dokumentasi</span>
            </a>

            <button type="button" @click="openSearch()"
                    class="ml-auto flex h-9 w-full max-w-xs items-center gap-2 rounded-lg border border-surface-200 bg-surface-50 px-3 text-sm text-surface-400 transition hover:border-surface-300 hover:text-surface-600 sm:ml-6 dark:border-surface-800 dark:bg-surface-900 dark:hover:border-surface-700 dark:hover:text-surface-300">
                <x-icon name="search" class="h-4 w-4 shrink-0" />
                <span class="truncate">Cari dokumentasi…</span>
                <kbd class="ml-auto hidden rounded border border-surface-200 bg-white px-1.5 font-mono text-[11px] text-surface-400 sm:inline dark:border-surface-700 dark:bg-surface-800">Ctrl K</kbd>
            </button>

            <div class="flex items-center gap-1 sm:ml-auto">
                <button type="button" class="btn-ghost btn-sm" @click="toggleTheme()" aria-label="Ganti tema terang/gelap">
                    <x-icon name="sun" class="hidden h-[18px] w-[18px] dark:block" />
                    <x-icon name="moon" class="h-[18px] w-[18px] dark:hidden" />
                </button>
                <a href="{{ route('dashboard') }}" class="btn-ghost btn-sm hidden sm:inline-flex">
                    Ke aplikasi <x-icon name="chevron-right" class="h-3.5 w-3.5" />
                </a>
            </div>
        </div>
    </header>

    <div class="mx-auto flex max-w-[90rem]">
        {{-- ================= Menu samping ================= --}}
        <div x-show="navOpen" x-cloak x-transition.opacity class="fixed inset-0 z-40 bg-surface-950/40 backdrop-blur-sm lg:hidden" @click="navOpen = false"></div>
        <aside class="fixed inset-y-0 left-0 z-50 w-72 -translate-x-full overflow-y-auto border-r border-surface-200 bg-white px-4 pb-10 transition-transform duration-200 lg:sticky lg:top-14 lg:z-0 lg:h-[calc(100vh-3.5rem)] lg:w-64 lg:shrink-0 lg:translate-x-0 lg:bg-transparent lg:pt-8 dark:border-surface-800 dark:bg-surface-950 lg:dark:bg-transparent"
               :class="navOpen && '!translate-x-0'" aria-label="Menu dokumentasi">
            <div class="flex h-14 items-center justify-between lg:hidden">
                <span class="text-sm font-semibold text-surface-900 dark:text-white">Dokumentasi</span>
                <button type="button" class="btn-ghost btn-sm -mr-2" @click="navOpen = false" aria-label="Tutup menu"><x-icon name="x" class="h-5 w-5" /></button>
            </div>

            <nav class="space-y-7">
                @foreach($navigation as $group => $items)
                <div>
                    <p class="mb-2 flex items-center gap-2 px-2 text-[11px] font-semibold uppercase tracking-wider text-surface-400 dark:text-surface-500">
                        <x-icon :name="$groupIcons[$group] ?? 'document'" class="h-3.5 w-3.5" /> {{ $group }}
                    </p>
                    <ul class="space-y-0.5 border-l border-surface-200 dark:border-surface-800">
                        @foreach($items as $item)
                        @php $active = $item['slug'] === $page; @endphp
                        <li>
                            <a href="{{ route('docs.index', $item['slug']) }}" @if($active) aria-current="page" @endif
                               class="-ml-px block border-l py-1.5 pl-4 pr-2 text-sm transition-colors {{ $active
                                    ? 'border-primary-600 font-medium text-primary-700 dark:border-primary-400 dark:text-primary-300'
                                    : 'border-transparent text-surface-600 hover:border-surface-400 hover:text-surface-900 dark:text-surface-400 dark:hover:border-surface-500 dark:hover:text-surface-200' }}">
                                {{ $item['nav'] }}
                            </a>
                        </li>
                        @endforeach
                    </ul>
                </div>
                @endforeach
            </nav>

            <a href="{{ route('dashboard') }}" class="mt-8 flex items-center gap-2 px-2 text-sm text-surface-500 hover:text-surface-900 sm:hidden dark:hover:text-surface-200">
                <x-icon name="home" class="h-4 w-4" /> Kembali ke aplikasi
            </a>
        </aside>

        {{-- ================= Konten ================= --}}
        <main class="min-w-0 flex-1 px-4 pb-24 pt-8 sm:px-8 lg:px-12 lg:pt-10">
            <div class="mx-auto max-w-3xl">
                <nav class="mb-4 flex items-center gap-1.5 text-xs font-medium text-surface-500 dark:text-surface-400" aria-label="Breadcrumb">
                    <a href="{{ route('docs.index') }}" class="hover:text-surface-900 dark:hover:text-surface-200">Dokumentasi</a>
                    <x-icon name="chevron-right" class="h-3 w-3" />
                    <span class="text-primary-600 dark:text-primary-400">{{ $current['group'] }}</span>
                </nav>

                <h1 class="text-3xl font-bold tracking-tight text-surface-900 sm:text-[2.125rem] sm:leading-tight dark:text-white">{{ $current['title'] }}</h1>
                @if($lead)
                    <p class="docs-lead mt-3 text-lg leading-relaxed text-surface-500 dark:text-surface-400">{!! $lead !!}</p>
                @endif
                <div class="mt-5 flex flex-wrap items-center gap-x-5 gap-y-2 border-b border-surface-200 pb-6 text-xs text-surface-500 dark:border-surface-800 dark:text-surface-400">
                    <span class="inline-flex items-center gap-1.5"><x-icon name="clock" class="h-3.5 w-3.5" /> {{ $readingMinutes }} menit baca</span>
                    <span class="inline-flex items-center gap-1.5"><x-icon name="refresh" class="h-3.5 w-3.5" /> Diperbarui {{ $updatedAt->translatedFormat('d F Y') }}</span>
                    @if(count($toc))
                        <span class="inline-flex items-center gap-1.5"><x-icon name="book" class="h-3.5 w-3.5" /> {{ collect($toc)->where('level', 2)->count() }} bagian</span>
                    @endif
                </div>

                {{-- Daftar isi ringkas (layar < xl) --}}
                @if(count($toc) > 1)
                <details class="group mt-6 rounded-xl border border-surface-200 xl:hidden dark:border-surface-800">
                    <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-sm font-medium text-surface-700 dark:text-surface-300">
                        Di halaman ini
                        <x-icon name="chevron-down" class="h-4 w-4 transition-transform group-open:rotate-180" />
                    </summary>
                    <ul class="space-y-1 border-t border-surface-200 px-4 py-3 text-sm dark:border-surface-800">
                        @foreach($toc as $t)
                        <li class="{{ $t['level'] === 3 ? 'pl-4' : '' }}">
                            <a href="#{{ $t['id'] }}" class="block py-0.5 text-surface-600 hover:text-primary-600 dark:text-surface-400 dark:hover:text-primary-400">{{ $t['text'] }}</a>
                        </li>
                        @endforeach
                    </ul>
                </details>
                @endif

                <article class="docs-prose mt-8">
                    {!! $html !!}
                </article>

                {{-- Sebelum / berikutnya --}}
                @if($prev || $next)
                <nav class="mt-16 grid gap-4 sm:grid-cols-2" aria-label="Halaman lain">
                    @if($prev)
                    <a href="{{ route('docs.index', $prev['slug']) }}" class="group rounded-xl border border-surface-200 p-4 transition hover:border-primary-300 hover:shadow-card dark:border-surface-800 dark:hover:border-primary-500/40">
                        <span class="text-xs text-surface-500 dark:text-surface-400">← Sebelumnya</span>
                        <span class="mt-1 block font-medium text-surface-900 group-hover:text-primary-600 dark:text-white dark:group-hover:text-primary-400">{{ $prev['title'] }}</span>
                    </a>
                    @else <span class="hidden sm:block"></span> @endif
                    @if($next)
                    <a href="{{ route('docs.index', $next['slug']) }}" class="group rounded-xl border border-surface-200 p-4 text-right transition hover:border-primary-300 hover:shadow-card dark:border-surface-800 dark:hover:border-primary-500/40">
                        <span class="text-xs text-surface-500 dark:text-surface-400">Berikutnya →</span>
                        <span class="mt-1 block font-medium text-surface-900 group-hover:text-primary-600 dark:text-white dark:group-hover:text-primary-400">{{ $next['title'] }}</span>
                    </a>
                    @endif
                </nav>
                @endif

                <footer class="mt-12 flex flex-wrap items-center justify-between gap-2 border-t border-surface-200 pt-6 text-xs text-surface-400 dark:border-surface-800 dark:text-surface-500">
                    <span>© {{ date('Y') }} {{ $company }} · Dokumentasi internal</span>
                    <a href="#" class="hover:text-surface-700 dark:hover:text-surface-300">Kembali ke atas ↑</a>
                </footer>
            </div>
        </main>

        {{-- ================= Daftar isi (xl) ================= --}}
        @if(count($toc))
        <aside class="sticky top-14 hidden h-[calc(100vh-3.5rem)] w-60 shrink-0 overflow-y-auto py-10 pr-6 xl:block" aria-label="Di halaman ini">
            <p class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-surface-400 dark:text-surface-500">Di halaman ini</p>
            <ul class="space-y-1 text-[13px]">
                @foreach($toc as $t)
                <li class="{{ $t['level'] === 3 ? 'pl-3' : '' }}">
                    <a href="#{{ $t['id'] }}"
                       class="block border-l-2 py-1 pl-3 leading-snug transition-colors"
                       :class="activeId === @js($t['id']) ? 'border-primary-600 font-medium text-primary-700 dark:border-primary-400 dark:text-primary-300' : 'border-transparent text-surface-500 hover:text-surface-900 dark:text-surface-400 dark:hover:text-surface-200'">
                        {{ $t['text'] }}
                    </a>
                </li>
                @endforeach
            </ul>
        </aside>
        @endif
    </div>

    {{-- ================= Pencarian ================= --}}
    <div x-show="searchOpen" x-cloak class="fixed inset-0 z-[60] flex items-start justify-center px-4 pt-[12vh]" role="dialog" aria-modal="true" aria-label="Cari dokumentasi">
        <div class="absolute inset-0 bg-surface-950/50 backdrop-blur-sm" x-transition.opacity @click="searchOpen = false"></div>
        <div class="relative w-full max-w-xl overflow-hidden rounded-2xl border border-surface-200 bg-white shadow-elevated dark:border-surface-700 dark:bg-surface-900"
             x-show="searchOpen" x-transition @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)" @keydown.enter.prevent="go()">
            <div class="flex items-center gap-3 border-b border-surface-200 px-4 dark:border-surface-800">
                <x-icon name="search" class="h-5 w-5 text-surface-400" />
                <input x-ref="search" x-model="query" @input="cursor = 0" type="text" placeholder="Cari halaman atau topik, mis. isolir, GenieACS, tutup buku…"
                       class="h-14 w-full border-0 bg-transparent px-0 text-[15px] text-surface-900 placeholder:text-surface-400 focus:ring-0 dark:text-white">
                <kbd class="rounded border border-surface-200 px-1.5 font-mono text-[11px] text-surface-400 dark:border-surface-700">Esc</kbd>
            </div>
            <ul class="max-h-[50vh] overflow-y-auto p-2" x-ref="results">
                <template x-for="(r, i) in results" :key="r.url">
                    <li>
                        <a :href="r.url" @mouseenter="cursor = i" @click="searchOpen = false"
                           class="flex items-start gap-3 rounded-lg px-3 py-2.5"
                           :class="cursor === i ? 'bg-primary-50 dark:bg-primary-500/10' : ''">
                            <span class="mt-0.5 grid h-7 w-7 shrink-0 place-items-center rounded-md border border-surface-200 text-surface-400 dark:border-surface-700"
                                  x-text="r.heading ? '#' : '¶'"></span>
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-medium" :class="cursor === i ? 'text-primary-700 dark:text-primary-300' : 'text-surface-900 dark:text-white'" x-text="r.heading || r.title"></span>
                                <span class="block truncate text-xs text-surface-500 dark:text-surface-400" x-text="r.heading ? r.group + ' › ' + r.title : r.group"></span>
                            </span>
                        </a>
                    </li>
                </template>
                <li x-show="query && !results.length" class="px-3 py-10 text-center text-sm text-surface-500">
                    Tidak ada hasil untuk “<span x-text="query" class="font-medium text-surface-700 dark:text-surface-300"></span>”.
                </li>
            </ul>
            <div class="flex items-center gap-4 border-t border-surface-200 bg-surface-50 px-4 py-2 text-[11px] text-surface-400 dark:border-surface-800 dark:bg-surface-900/60">
                <span><kbd class="font-mono">↑↓</kbd> pilih</span><span><kbd class="font-mono">Enter</kbd> buka</span><span><kbd class="font-mono">/</kbd> atau <kbd class="font-mono">Ctrl K</kbd> cari</span>
            </div>
        </div>
    </div>

    <script>
        function docsPage(index, tocIds) {
            // URL dari nama route (ikut prefix, mis. /admin/docs) — jangan hardcode path
            const urlTpl = @js(route('docs.index', '__slug__'));
            const pageUrl = slug => urlTpl.replace('__slug__', slug);
            const norm = s => (s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
            const entries = index.flatMap(p => [
                { url: pageUrl(p.slug), title: p.title, group: p.group, heading: null, hay: norm(p.title + ' ' + p.group) },
                ...p.headings.map(h => ({ url: `${pageUrl(p.slug)}#${h.id}`, title: p.title, group: p.group, heading: h.text, hay: norm(h.text) })),
            ]);

            return {
                navOpen: false, searchOpen: false, query: '', cursor: 0, activeId: tocIds[0] ?? null,
                get results() {
                    const terms = norm(this.query).split(/\s+/).filter(Boolean);
                    if (!terms.length) return entries.filter(e => !e.heading).slice(0, 8);
                    return entries
                        .filter(e => terms.every(t => e.hay.includes(t)))
                        .sort((a, b) => (norm(a.heading || a.title).startsWith(terms[0]) ? 0 : 1) - (norm(b.heading || b.title).startsWith(terms[0]) ? 0 : 1)
                                        || (a.heading ? 1 : 0) - (b.heading ? 1 : 0))
                        .slice(0, 12);
                },
                openSearch() { this.searchOpen = true; this.cursor = 0; this.$nextTick(() => this.$refs.search.focus()); },
                move(d) {
                    const n = this.results.length; if (!n) return;
                    this.cursor = (this.cursor + d + n) % n;
                    this.$nextTick(() => this.$refs.results.children[this.cursor + 1]?.scrollIntoView({ block: 'nearest' }));
                },
                go() { const r = this.results[this.cursor]; if (r) { this.searchOpen = false; window.location.href = r.url; } },
                toggleTheme() {
                    const dark = document.documentElement.classList.toggle('dark');
                    try { localStorage.theme = dark ? 'dark' : 'light'; } catch (e) {}
                },
                init() {
                    const els = tocIds.map(id => document.getElementById(id)).filter(Boolean);
                    if (!els.length || !('IntersectionObserver' in window)) return;
                    const io = new IntersectionObserver(list => {
                        const vis = list.filter(e => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
                        if (vis.length) this.activeId = vis[0].target.id;
                    }, { rootMargin: '-72px 0px -70% 0px' });
                    els.forEach(el => io.observe(el));
                },
            };
        }
    </script>
</body>
</html>
