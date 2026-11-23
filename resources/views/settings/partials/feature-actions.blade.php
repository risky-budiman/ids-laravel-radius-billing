{{--
    Tombol kartu fitur opsional.
    $on: status sekarang · $confirmOn: konfirmasi saat mengaktifkan · $toggleOnly: tanpa parameter (nilai "enabled" dari input tersembunyi)
--}}
@php $toggleOnly = $toggleOnly ?? false; @endphp
<div class="flex flex-wrap items-center justify-end gap-2 border-t border-surface-100 pt-4 dark:border-surface-800">
    @if($toggleOnly)
        <button type="submit" class="{{ $on ? 'btn-secondary' : 'btn-primary' }}"
                @unless($on) onclick="return confirm(@js($confirmOn))" @endunless>
            {{ $on ? 'Nonaktifkan' : 'Aktifkan' }}
        </button>
    @else
        <button type="submit" name="enabled" value="{{ $on ? 1 : 0 }}" class="btn-secondary">Simpan pengaturan</button>
        <button type="submit" name="enabled" value="{{ $on ? 0 : 1 }}" class="{{ $on ? 'btn-ghost text-rose-600 dark:text-rose-400' : 'btn-primary' }}"
                @unless($on) onclick="return confirm(@js($confirmOn))" @endunless>
            {{ $on ? 'Nonaktifkan' : 'Simpan & aktifkan' }}
        </button>
    @endif
</div>
