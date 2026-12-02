<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 dark:text-gray-100 leading-tight">
            {{ __('Online Users Monitor') }}
        </h2>
    </x-slot>

    <div class="mb-4">
        @if(session('success'))
            <div class="px-4 py-3 bg-green-100/80 border border-green-200 text-green-700 rounded-xl dark:bg-green-900/30 dark:border-green-800 dark:text-green-400">
                {{ session('success') }}
            </div>
        @endif
        @if(session('error'))
            <div class="px-4 py-3 bg-red-100/80 border border-red-200 text-red-700 rounded-xl dark:bg-red-900/30 dark:border-red-800 dark:text-red-400">
                {{ session('error') }}
            </div>
        @endif
    </div>

    <div class="card overflow-hidden">
        <div class="p-6 border-b border-gray-200 dark:border-gray-700 flex flex-col md:flex-row md:items-center justify-between gap-4">
            <h3 class="text-lg font-bold text-gray-900 dark:text-gray-100">Pemantauan Koneksi Langsung</h3>
            
            <div class="flex bg-gray-100 dark:bg-gray-900 p-1 rounded-xl shadow-inner">
                <a href="{{ route('online-users.index', ['status' => 'online']) }}" 
                   class="px-4 py-2 rounded-lg text-sm font-medium transition-all {{ $status === 'online' ? 'bg-white dark:bg-gray-800 text-green-600 dark:text-green-400 shadow-sm' : 'text-gray-500 hover:text-gray-700 dark:hover:text-gray-300' }}">
                    <span class="{{ $status === 'online' ? 'inline-block w-2 h-2 bg-green-500 rounded-full mr-2 animate-pulse' : 'hidden' }}"></span>
                    Online
                </a>
                <a href="{{ route('online-users.index', ['status' => 'offline']) }}" 
                   class="px-4 py-2 rounded-lg text-sm font-medium transition-all {{ $status === 'offline' ? 'bg-white dark:bg-gray-800 text-red-600 dark:text-red-400 shadow-sm' : 'text-gray-500 hover:text-gray-700 dark:hover:text-gray-300' }}">
                    Offline
                </a>
            </div>
        </div>
        
        <div class="overflow-x-auto">
            @if($status === 'online')
            <table class="w-full text-left whitespace-nowrap">
                <thead>
                    <tr class="bg-gray-50/50 dark:bg-gray-800/50 border-b border-gray-200 dark:border-gray-700">
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">#</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Username</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Alamat IP</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Alamat MAC</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">NAS / Router</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Durasi</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Trafik (Masuk/Keluar)</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($onlineUsers as $session)
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-700/50 transition-colors">
                            <td class="px-6 py-4 text-gray-400 dark:text-gray-500 text-sm font-medium">
                                {{ $onlineUsers->firstItem() + $loop->index }}
                            </td>
                            <td class="px-6 py-4 font-mono text-indigo-600 dark:text-indigo-400 font-bold">{{ $session->username }}</td>
                            <td class="px-6 py-4 text-gray-900 dark:text-gray-100 font-mono text-sm">{{ $session->framedipaddress ?? 'N/A' }}</td>
                            <td class="px-6 py-4 text-gray-500 font-mono text-sm uppercase">{{ $session->callingstationid }}</td>
                            <td class="px-6 py-4 text-gray-600 dark:text-gray-300">{{ $session->nasipaddress }}</td>
                            <td class="px-6 py-4 text-gray-600 dark:text-gray-300">
                                {{ gmdate("H:i:s", $session->acctsessiontime) }}
                            </td>
                            <td class="px-6 py-4 text-gray-600 dark:text-gray-300 text-sm">
                                <span class="text-green-600 dark:text-green-400">↓ {{ round($session->acctoutputoctets / 1048576, 2) }} MB</span> / 
                                <span class="text-blue-600 dark:text-blue-400">↑ {{ round($session->acctinputoctets / 1048576, 2) }} MB</span>
                            </td>
                            <td class="px-6 py-4 text-right flex justify-end gap-2">
                                {{-- Primary Action: Try Disconnect via CoA (CS ikut) --}}
                                @canroute('online-users.kick')
                                <form action="{{ route('online-users.kick', $session->radacctid) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="bg-indigo-50 hover:bg-indigo-100 text-indigo-600 px-4 py-2 rounded-xl text-xs transition-all" title="Kirim Sinyal Putus (CoA) ke Router">
                                        Disconnect
                                    </button>
                                </form>
                                @endcanroute

                                {{-- Secondary Action: Manual Force Close (Fallback) --}}
                                @unless(auth()->user()->isCs())
                                <form action="{{ route('online-users.kick', $session->radacctid) }}" method="POST" onsubmit="return confirm('WARNING: Force Close will stop this session in DB WITHOUT disconnecting the user from the router. This may lead to inconsistency. Continue?')">
                                    @csrf
                                    <input type="hidden" name="force" value="1">
                                    <button type="submit" class="bg-rose-50 hover:bg-rose-100 text-rose-600 px-4 py-2 rounded-xl text-xs transition-all" title="Tutup Paksa di Database">
                                        Tutup Paksa
                                    </button>
                                </form>
                                @endunless
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-6 py-12 text-center text-gray-500 dark:text-gray-400">Tidak ada sesi aktif.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            @else
            <!-- OFFLINE USERS TABLE -->
            <table class="w-full text-left whitespace-nowrap">
                <thead>
                    <tr class="bg-gray-50/50 dark:bg-gray-800/50 border-b border-gray-200 dark:border-gray-700">
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">#</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Username</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Nama Pelanggan</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">HP / Kontak</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Paket</th>
                        <th class="px-6 py-4 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Status Indicator</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($offlineUsers as $customer)
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-700/50 transition-colors">
                            <td class="px-6 py-4 text-gray-400 dark:text-gray-500 text-sm font-medium">
                                {{ $offlineUsers->firstItem() + $loop->index }}
                            </td>
                            <td class="px-6 py-4 font-mono text-indigo-600 dark:text-indigo-400 font-bold">{{ $customer->username }}</td>
                            <td class="px-6 py-4 text-gray-900 dark:text-gray-100 font-medium">{{ $customer->name }}</td>
                            <td class="px-6 py-4 text-gray-600 dark:text-gray-300">{{ $customer->phone ?: 'No Phone' }}</td>
                            <td class="px-6 py-4 text-gray-600 dark:text-gray-300">{{ $customer->package->name ?? 'Unassigned' }}</td>
                            <td class="px-6 py-4">
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-400">
                                    Offline
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-6 py-12 text-center text-gray-500 dark:text-gray-400">Semua pelanggan terdaftar sedang online!</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            @endif
        </div>
        <div class="px-6 py-4 border-t border-gray-200 dark:border-gray-700 pb-4">
            @if($status === 'online')
                {{ $onlineUsers->appends(['status' => 'online'])->links() }}
            @else
                {{ $offlineUsers->appends(['status' => 'offline'])->links() }}
            @endif
        </div>
    </div>
</x-app-layout>
