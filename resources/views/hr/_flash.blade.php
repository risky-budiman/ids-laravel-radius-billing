@foreach(['success' => 'emerald', 'error' => 'rose'] as $key => $t)
    @if(session($key))
        <div class="rounded-xl border border-{{ $t }}-200 bg-{{ $t }}-50 px-4 py-3 text-sm text-{{ $t }}-800 dark:border-{{ $t }}-500/30 dark:bg-{{ $t }}-500/10 dark:text-{{ $t }}-300">{{ session($key) }}</div>
    @endif
@endforeach
@if($errors->any())
    <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300">{{ $errors->first() }}</div>
@endif
