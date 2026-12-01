<div class="flex flex-wrap gap-2">
    <a href="{{ route('hr.attendance.index') }}" class="{{ $active === 'day' ? 'btn-primary' : 'btn-secondary' }} btn-sm">Harian</a>
    <a href="{{ route('hr.attendance.index', ['view' => 'month']) }}" class="{{ $active === 'month' ? 'btn-primary' : 'btn-secondary' }} btn-sm">Rekap bulanan</a>
</div>
