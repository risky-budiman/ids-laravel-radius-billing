<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-bold text-2xl text-gray-800 dark:text-gray-100 leading-tight">
                {{ __('Inventory: Suppliers') }}
            </h2>
            <button onclick="document.getElementById('addSupplierModal').classList.remove('hidden')" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-xl text-sm font-bold transition-all shadow-sm">
                + Tambah Pemasok
            </button>
        </div>
    </x-slot>

    @if(session('success'))
        <div class="mb-4 px-4 py-3 bg-emerald-100/80 border border-emerald-200 text-emerald-700 rounded-xl font-medium">
            {{ session('success') }}
        </div>
    @endif
    @if(session('error'))
        <div class="mb-4 px-4 py-3 bg-rose-50 border border-rose-200 text-rose-800 rounded-xl font-medium dark:bg-rose-500/10 dark:border-rose-500/30 dark:text-rose-300">
            {{ session('error') }}
        </div>
    @endif

    <div class="card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left whitespace-nowrap">
                <thead>
                    <tr class="bg-gray-50/50 dark:bg-gray-900/50 text-gray-500 dark:text-gray-400 text-xs uppercase tracking-wider">
                        <th class="px-6 py-4 font-bold">#</th>
                        <th class="px-6 py-4 font-bold">Nama Pemasok</th>
                        <th class="px-6 py-4 font-bold">Contact Person</th>
                        <th class="px-6 py-4 font-bold">HP / Email</th>
                        <th class="px-6 py-4 font-bold">Status</th>
                        <th class="px-6 py-4 font-bold text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse($suppliers as $supplier)
                        <tr class="hover:bg-gray-50/50 dark:hover:bg-gray-900/30 transition-colors group">
                            <td class="px-6 py-4 text-gray-400 dark:text-gray-500 text-sm font-medium">
                                {{ $suppliers->firstItem() + $loop->index }}
                            </td>
                            <td class="px-6 py-4">
                                <span class="text-sm font-bold text-gray-900 dark:text-gray-100">{{ $supplier->name }}</span>
                                <p class="text-xs text-gray-400 mt-0.5 truncate max-w-xs">{{ $supplier->address }}</p>
                            </td>
                            <td class="px-6 py-4">
                                <span class="text-xs text-gray-600 dark:text-gray-400">{{ $supplier->contact_person ?? '-' }}</span>
                            </td>
                            <td class="px-6 py-4 text-xs font-medium">
                                <div class="text-gray-700 dark:text-gray-300">{{ $supplier->phone ?? '-' }}</div>
                                <div class="text-gray-400 font-normal mt-0.5">{{ $supplier->email ?? '-' }}</div>
                            </td>
                            <td class="px-6 py-4">
                                @if($supplier->is_active)
                                    <span class="px-2 py-1 bg-green-100 text-green-700 text-xs font-bold rounded-lg">Aktif</span>
                                @else
                                    <span class="px-2 py-1 bg-gray-100 text-gray-400 text-xs font-bold rounded-lg">Nonaktif</span>
                                @endif
                            </td>
                            <td class="px-6 py-4">
                                <div class="flex items-center space-x-3">
                                    <a href="{{ route('suppliers.edit', $supplier) }}" class="text-indigo-600 hover:text-indigo-800 text-xs font-bold">Ubah</a>
                                    <form action="{{ route('suppliers.destroy', $supplier) }}" method="POST" onsubmit="return confirm('Hapus pemasok ini?')">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="text-red-500 hover:text-red-700 text-xs font-bold">Hapus</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-6 py-12 text-center text-gray-500 italic">Belum ada pemasok.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($suppliers->hasPages())
            <div class="px-6 py-4 border-t border-gray-100 dark:border-gray-700">
                {{ $suppliers->links() }}
            </div>
        @endif
    </div>

    <!-- Modal Add Supplier -->
    <div id="addSupplierModal" class="fixed inset-0 z-50 hidden overflow-y-auto bg-gray-900/50 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass bg-white dark:bg-gray-800 rounded-xl shadow-sm w-full max-w-lg border border-white/20 overflow-hidden transform transition-all">
            <div class="bg-indigo-600 px-6 py-4 text-white">
                <h3 class="font-bold text-lg">Tambah Pemasok</h3>
            </div>
            <form action="{{ route('suppliers.store') }}" method="POST" class="p-6 space-y-4">
                @csrf
                <div class="grid grid-cols-1 gap-4">
                    <div>
                        <x-input-label value="Nama Pemasok" />
                        <x-text-input name="name" required class="mt-1 w-full" placeholder="mis. PT. Fiber Jaya" />
                    </div>
                    <div>
                        <x-input-label value="Kontak" />
                        <x-text-input name="contact_person" class="mt-1 w-full" placeholder="mis. Mr. John Doe" />
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label value="No. HP" />
                            <x-text-input name="phone" class="mt-1 w-full" placeholder="081..." />
                        </div>
                        <div>
                            <x-input-label value="Email" />
                            <x-text-input name="email" type="email" class="mt-1 w-full" placeholder="sales@fiber.com" />
                        </div>
                    </div>
                    <div>
                        <x-input-label value="Alamat" />
                        <textarea name="address" class="mt-1 input" rows="3"></textarea>
                    </div>
                </div>
                <div class="flex justify-end space-x-3 pt-4">
                    <button type="button" onclick="document.getElementById('addSupplierModal').classList.add('hidden')" class="px-4 py-2 text-sm font-medium text-gray-500 hover:text-gray-700 dark:text-gray-400">Batal</button>
                    <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white px-6 py-2 rounded-xl text-sm font-bold shadow-sm">Simpan Pemasok</button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
