@php
    $tabs = [
        'tcont' => ['T-CONT', count($profiles['tcont'])],
        'traffic' => ['Traffic (GEM)', count($profiles['traffic'])],
        'onu_types' => ['Tipe ONU', count($profiles['onu_types'])],
        'vlans' => ['VLAN', count($profiles['vlans'])],
        'vlan_profiles' => ['Profil VLAN', count($profiles['vlan_profiles'])],
    ];
    $th = 'px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-surface-500';
    $td = 'px-4 py-3';
    $kbps = fn ($v) => $v ? ($v >= 1000 ? rtrim(rtrim(number_format($v / 1000, 2, ',', '.'), '0'), ',') . ' Mbps' : $v . ' kbps') : '—';
    $action = route('olts.zte-profile', $olt);
    // Di mode uji hanya profil berawalan UJI- yang bisa ditulis
    $writable = fn (string $name) => $canWrite && (! $testMode || str_starts_with($name, $testPrefix));
@endphp
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="flex items-center gap-3">
                <a href="{{ route('olts.show', $olt) }}" class="btn-ghost btn-icon" aria-label="Kembali ke OLT">
                    <x-icon name="chevron-right" class="w-5 h-5 rotate-180" />
                </a>
                <div>
                    <h2 class="font-bold text-2xl text-surface-900 dark:text-white leading-tight">Profil & konfigurasi</h2>
                    <p class="text-sm text-surface-500">{{ $olt->name }} · {{ $olt->typeLabel() }} · lewat SNMP</p>
                </div>
            </div>
            <a href="{{ route('olts.zte-config', [$olt, 'fresh' => 1, 'tab' => $tab]) }}" class="btn-secondary"><x-icon name="refresh" class="w-4 h-4" /> Baca ulang dari OLT</a>
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4"
         x-data="{ tab: @js($tab), tc: { id: '', name: '', type: 4, fixed: 0, assured: 0, max: 5000 }, tr: { id: '', name: '', cir: 0, pir: 0 }, vp: { name: '', vid: 100, priority: 0, edit: false } }">
        @if(session('success'))
            <div class="flex items-start gap-2.5 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-300" role="status">
                <x-icon name="check-circle" class="w-5 h-5 shrink-0" /> {{ session('success') }}
            </div>
        @endif
        @if(session('error') || $errors->any())
            <div class="flex items-start gap-2.5 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-300" role="alert">
                <x-icon name="exclamation" class="w-5 h-5 shrink-0" /> {{ session('error') ?: $errors->first() }}
            </div>
        @endif
        @if($error)
            <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">{{ $error }}</div>
        @endif
        @if($canWrite && $testMode)
            <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
                <strong>Mode uji:</strong> hanya profil berawalan <code>{{ $testPrefix }}</code> yang bisa dibuat, diubah atau dihapus. Profil produksi hanya dibaca.
            </div>
        @endif

        <div class="flex flex-wrap gap-2">
            @foreach($tabs as $key => [$label, $count])
                <button type="button" class="btn-sm" :class="tab === '{{ $key }}' ? 'btn-primary' : 'btn-secondary'" @click="tab = '{{ $key }}'">
                    {{ $label }} <span class="ml-1 text-xs opacity-75 tabular-nums">{{ $count }}</span>
                </button>
            @endforeach
        </div>

        {{-- ── T-CONT ── --}}
        <div class="space-y-4" x-show="tab === 'tcont'">
            <div class="card overflow-x-auto">
                <table class="min-w-full text-sm divide-y divide-surface-200 dark:divide-surface-700">
                    <thead><tr><th class="{{ $th }}">ID</th><th class="{{ $th }}">Nama profil</th><th class="{{ $th }}">Tipe DBA</th><th class="{{ $th }}">Fixed</th><th class="{{ $th }}">Assured</th><th class="{{ $th }}">Maksimum</th>@if($canWrite)<th class="{{ $th }}"></th>@endif</tr></thead>
                    <tbody class="divide-y divide-surface-100 dark:divide-surface-800">
                        @forelse($profiles['tcont'] as $p)
                            <tr><td class="{{ $td }} tabular-nums text-surface-500">{{ $p['id'] }}</td><td class="{{ $td }} font-medium">{{ $p['name'] }}</td><td class="{{ $td }}">{{ $p['type_label'] }}</td>
                                <td class="{{ $td }} tabular-nums">{{ $kbps($p['fixed']) }}</td><td class="{{ $td }} tabular-nums">{{ $kbps($p['assured']) }}</td><td class="{{ $td }} tabular-nums font-semibold">{{ $kbps($p['max']) }}</td>
                                @if($canWrite)
                                    <td class="{{ $td }} whitespace-nowrap text-right">
                                        @if($writable($p['name']))
                                            <button type="button" class="btn-ghost btn-sm" @click="tc = @js(['id' => $p['id'], 'name' => $p['name'], 'type' => $p['type'], 'fixed' => $p['fixed'], 'assured' => $p['assured'], 'max' => $p['max']]); $refs.tcForm.scrollIntoView({ behavior: 'smooth' })">Ubah</button>
                                            <form method="POST" action="{{ $action }}" class="inline" onsubmit="return confirm('Hapus profil T-CONT {{ $p['name'] }} dari OLT?')">@csrf
                                                <input type="hidden" name="kind" value="tcont"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="{{ $p['id'] }}">
                                                <button class="btn-ghost btn-sm text-rose-600">Hapus</button>
                                            </form>
                                        @else
                                            <span class="text-xs text-surface-400">hanya baca</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="7" class="{{ $td }} text-surface-500">Tidak ada profil T-CONT terbaca.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($canWrite)
                <form method="POST" action="{{ $action }}" class="card p-5 space-y-4" x-ref="tcForm">@csrf
                    <input type="hidden" name="kind" value="tcont"><input type="hidden" name="action" value="save"><input type="hidden" name="id" :value="tc.id">
                    <div class="flex items-center justify-between">
                        <h3 class="font-semibold text-surface-900 dark:text-white" x-text="tc.id ? 'Ubah profil T-CONT ' + tc.name : 'Tambah profil T-CONT'"></h3>
                        <button type="button" class="text-xs text-primary-600 hover:underline" x-show="tc.id" @click="tc = { id: '', name: '', type: 4, fixed: 0, assured: 0, max: 5000 }">Batal ubah</button>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                        <label class="block text-sm"><span class="text-surface-600 dark:text-surface-300">Nama</span>
                            <input name="name" x-model="tc.name" :readonly="!!tc.id" required maxlength="30" pattern="[A-Za-z0-9_\-]+" class="input mt-1" placeholder="{{ $testMode ? $testPrefix . '10Mbps' : 'BroadBand_10Mbps' }}"></label>
                        <label class="block text-sm"><span class="text-surface-600 dark:text-surface-300">Tipe DBA</span>
                            <select name="type" x-model.number="tc.type" class="input mt-1">
                                @foreach($dbaTypes as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                            </select></label>
                        <label class="block text-sm" x-show="[1, 5].includes(tc.type)"><span class="text-surface-600 dark:text-surface-300">Fixed (kbps)</span>
                            <input type="number" name="fixed" x-model.number="tc.fixed" min="0" class="input mt-1"></label>
                        <label class="block text-sm" x-show="[2, 3, 5].includes(tc.type)"><span class="text-surface-600 dark:text-surface-300">Assured (kbps)</span>
                            <input type="number" name="assured" x-model.number="tc.assured" min="0" class="input mt-1"></label>
                        <label class="block text-sm" x-show="[3, 4, 5].includes(tc.type)"><span class="text-surface-600 dark:text-surface-300">Maksimum (kbps)</span>
                            <input type="number" name="max" x-model.number="tc.max" min="0" class="input mt-1"></label>
                    </div>
                    <div class="flex items-center justify-between gap-4">
                        <p class="text-xs text-surface-500">Ditulis ke OLT lewat SNMP lalu dibaca ulang; bila tidak sesuai, dibatalkan. Profil yang dipakai ONU tidak bisa dihapus.</p>
                        <button class="btn-primary" x-text="tc.id ? 'Simpan perubahan' : 'Tambah ke OLT'"></button>
                    </div>
                </form>
            @endif
        </div>

        {{-- ── Traffic ── --}}
        <div class="space-y-4" x-show="tab === 'traffic'" x-cloak>
            <div class="card overflow-x-auto">
                <table class="min-w-full text-sm divide-y divide-surface-200 dark:divide-surface-700">
                    <thead><tr><th class="{{ $th }}">ID</th><th class="{{ $th }}">Nama profil</th><th class="{{ $th }}">CIR</th><th class="{{ $th }}">PIR</th>@if($canWrite)<th class="{{ $th }}"></th>@endif</tr></thead>
                    <tbody class="divide-y divide-surface-100 dark:divide-surface-800">
                        @forelse($profiles['traffic'] as $p)
                            <tr><td class="{{ $td }} tabular-nums text-surface-500">{{ $p['id'] }}</td><td class="{{ $td }} font-medium">{{ $p['name'] }}</td>
                                <td class="{{ $td }} tabular-nums">{{ $kbps($p['cir']) }}</td><td class="{{ $td }} tabular-nums font-semibold">{{ $kbps($p['pir']) }}</td>
                                @if($canWrite)
                                    <td class="{{ $td }} whitespace-nowrap text-right">
                                        @if($writable($p['name']))
                                            <button type="button" class="btn-ghost btn-sm" @click="tr = @js(['id' => $p['id'], 'name' => $p['name'], 'cir' => $p['cir'], 'pir' => $p['pir']])">Ubah</button>
                                            <form method="POST" action="{{ $action }}" class="inline" onsubmit="return confirm('Hapus profil traffic {{ $p['name'] }} dari OLT?')">@csrf
                                                <input type="hidden" name="kind" value="traffic"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="{{ $p['id'] }}">
                                                <button class="btn-ghost btn-sm text-rose-600">Hapus</button>
                                            </form>
                                        @else
                                            <span class="text-xs text-surface-400">hanya baca</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="5" class="{{ $td }} text-surface-500">Tidak ada profil traffic terbaca.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($canWrite)
                <form method="POST" action="{{ $action }}" class="card p-5 space-y-4" x-show="tr.id">@csrf
                    <input type="hidden" name="kind" value="traffic"><input type="hidden" name="action" value="save"><input type="hidden" name="id" :value="tr.id">
                    <h3 class="font-semibold text-surface-900 dark:text-white" x-text="'Ubah profil traffic ' + tr.name"></h3>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block text-sm"><span class="text-surface-600 dark:text-surface-300">CIR (kbps)</span><input type="number" name="cir" x-model.number="tr.cir" min="0" class="input mt-1"></label>
                        <label class="block text-sm"><span class="text-surface-600 dark:text-surface-300">PIR (kbps)</span><input type="number" name="pir" x-model.number="tr.pir" min="64" class="input mt-1"></label>
                    </div>
                    <div class="flex justify-end gap-2"><button type="button" class="btn-secondary" @click="tr.id = ''">Batal</button><button class="btn-primary">Simpan perubahan</button></div>
                </form>
                <p class="text-xs text-surface-500">Profil traffic <strong>baru</strong> belum bisa dibuat dari aplikasi: firmware OLT ini memotong nama profil traffic yang ditulis lewat SNMP menjadi 2 huruf (sudah diuji 3 cara). Buat lewat CLI OLT; ubah CIR/PIR dan hapus tetap bisa dari sini.</p>
            @endif
        </div>

        {{-- ── Tipe ONU ── --}}
        <div class="card overflow-x-auto" x-show="tab === 'onu_types'" x-cloak>
            <table class="min-w-full text-sm divide-y divide-surface-200 dark:divide-surface-700">
                <thead><tr><th class="{{ $th }}">Tipe ONU</th><th class="{{ $th }}">Keterangan port</th><th class="{{ $th }}">PON</th></tr></thead>
                <tbody class="divide-y divide-surface-100 dark:divide-surface-800">
                    @forelse($profiles['onu_types'] as $p)
                        <tr><td class="{{ $td }} font-mono font-medium">{{ $p['name'] }}</td><td class="{{ $td }}">{{ $p['description'] !== '' && $p['description'] !== '0' ? $p['description'] : '—' }}</td><td class="{{ $td }}">{{ $p['pon'] }}</td></tr>
                    @empty
                        <tr><td colspan="3" class="{{ $td }} text-surface-500">Tidak ada tipe ONU terbaca.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- ── VLAN ── --}}
        <div class="card overflow-x-auto" x-show="tab === 'vlans'" x-cloak>
            <table class="min-w-full text-sm divide-y divide-surface-200 dark:divide-surface-700">
                <thead><tr><th class="{{ $th }}">VLAN ID</th><th class="{{ $th }}">Nama</th></tr></thead>
                <tbody class="divide-y divide-surface-100 dark:divide-surface-800">
                    @forelse($profiles['vlans'] as $p)
                        <tr><td class="{{ $td }} tabular-nums font-semibold">{{ $p['vid'] }}</td><td class="{{ $td }}">{{ $p['name'] }}</td></tr>
                    @empty
                        <tr><td colspan="2" class="{{ $td }} text-surface-500">Tidak ada VLAN terbaca.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- ── Profil VLAN ── --}}
        <div class="space-y-4" x-show="tab === 'vlan_profiles'" x-cloak>
            <div class="card overflow-x-auto">
                <table class="min-w-full text-sm divide-y divide-surface-200 dark:divide-surface-700">
                    <thead><tr><th class="{{ $th }}">Nama profil</th><th class="{{ $th }}">VLAN</th><th class="{{ $th }}">Prioritas</th>@if($canWrite)<th class="{{ $th }}"></th>@endif</tr></thead>
                    <tbody class="divide-y divide-surface-100 dark:divide-surface-800">
                        @forelse($profiles['vlan_profiles'] as $p)
                            <tr><td class="{{ $td }} font-medium">{{ $p['name'] }}</td><td class="{{ $td }} tabular-nums font-semibold">{{ $p['vid'] }}</td><td class="{{ $td }} tabular-nums">{{ $p['priority'] }}</td>
                                @if($canWrite)
                                    <td class="{{ $td }} whitespace-nowrap text-right">
                                        @if($writable($p['name']))
                                            <button type="button" class="btn-ghost btn-sm" @click="vp = @js(['name' => $p['name'], 'vid' => $p['vid'], 'priority' => $p['priority'], 'edit' => true])">Ubah</button>
                                            <form method="POST" action="{{ $action }}" class="inline" onsubmit="return confirm('Hapus profil VLAN {{ $p['name'] }} dari OLT?')">@csrf
                                                <input type="hidden" name="kind" value="vlan_profile"><input type="hidden" name="action" value="delete"><input type="hidden" name="name" value="{{ $p['name'] }}">
                                                <button class="btn-ghost btn-sm text-rose-600">Hapus</button>
                                            </form>
                                        @else
                                            <span class="text-xs text-surface-400">hanya baca</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="4" class="{{ $td }} text-surface-500">Tidak ada profil VLAN terbaca.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($canWrite)
                <form method="POST" action="{{ $action }}" class="card p-5 space-y-4">@csrf
                    <input type="hidden" name="kind" value="vlan_profile"><input type="hidden" name="action" value="save">
                    <div class="flex items-center justify-between">
                        <h3 class="font-semibold text-surface-900 dark:text-white" x-text="vp.edit ? 'Ubah profil VLAN ' + vp.name : 'Tambah profil VLAN'"></h3>
                        <button type="button" class="text-xs text-primary-600 hover:underline" x-show="vp.edit" @click="vp = { name: '', vid: 100, priority: 0, edit: false }">Batal ubah</button>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <label class="block text-sm"><span class="text-surface-600 dark:text-surface-300">Nama</span>
                            <input name="name" x-model="vp.name" :readonly="vp.edit" required maxlength="30" pattern="[A-Za-z0-9_\-]+" class="input mt-1" placeholder="{{ $testMode ? $testPrefix . 'PPPoE' : 'PPPoE' }}"></label>
                        <label class="block text-sm"><span class="text-surface-600 dark:text-surface-300">VLAN</span>
                            <input type="number" name="vid" x-model.number="vp.vid" min="1" max="4094" required class="input mt-1" list="vlan-list"></label>
                        <label class="block text-sm"><span class="text-surface-600 dark:text-surface-300">Prioritas (0–7)</span>
                            <input type="number" name="priority" x-model.number="vp.priority" min="0" max="7" class="input mt-1"></label>
                    </div>
                    <datalist id="vlan-list">@foreach($profiles['vlans'] as $v)<option value="{{ $v['vid'] }}">{{ $v['name'] }}</option>@endforeach</datalist>
                    <div class="flex justify-end"><button class="btn-primary" x-text="vp.edit ? 'Simpan perubahan' : 'Tambah ke OLT'"></button></div>
                </form>
            @endif
        </div>

        <p class="text-xs text-surface-500">Profil dibaca dari OLT dan disimpan 10 menit. Semua perubahan tercatat di Log Aktivitas (zte_write). Tipe ONU, VLAN, T-CONT &amp; GEM per ONU menyusul (task 3–5).</p>
    </div>
</x-app-layout>
