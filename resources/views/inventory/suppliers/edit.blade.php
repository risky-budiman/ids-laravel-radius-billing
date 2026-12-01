<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Ubah Pemasok</h2>
            <p class="page-subtitle">{{ $supplier->name }}</p>
        </div>
    </x-slot>

    <form method="POST" action="{{ route('suppliers.update', $supplier) }}" class="max-w-2xl space-y-6">
        @csrf @method('PUT')
        @if($errors->any())
            <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300">{{ $errors->first() }}</div>
        @endif
        <div class="card">
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2"><label class="label">Nama pemasok</label><input name="name" value="{{ old('name', $supplier->name) }}" class="input" required maxlength="255"></div>
                <div><label class="label">Kontak</label><input name="contact_person" value="{{ old('contact_person', $supplier->contact_person) }}" class="input" maxlength="255"></div>
                <div><label class="label">No. HP</label><input name="phone" value="{{ old('phone', $supplier->phone) }}" class="input" maxlength="20"></div>
                <div class="sm:col-span-2"><label class="label">Email</label><input type="email" name="email" value="{{ old('email', $supplier->email) }}" class="input" maxlength="255"></div>
                <div class="sm:col-span-2"><label class="label">Alamat</label><textarea name="address" rows="3" class="input">{{ old('address', $supplier->address) }}</textarea></div>
                <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="hidden" name="is_active" value="0">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $supplier->is_active))> Aktif (nonaktifkan pemasok yang tidak dipakai lagi — riwayatnya tetap utuh)</label>
            </div>
        </div>
        <div class="flex gap-2">
            <button class="btn-primary">Simpan</button>
            <a href="{{ route('suppliers.index') }}" class="btn-secondary">Kembali</a>
        </div>
    </form>
</x-app-layout>
