@php
    use App\Models\Hr\Attendance;
    $schedule = $employee?->schedule;
    $canOut = (bool) $open;
    $canIn = ! $canOut && $employee && $employee->is_active && ! $today?->check_in_at && (! $today || in_array($today->status, ['absent', 'duty'], true));
    $carry = $open && ! $open->date->isToday() ? $open : null;   // shift malam sejak kemarin
    $officeData = $offices->map(fn ($o) => ['name' => $o->name, 'lat' => $o->latitude, 'lng' => $o->longitude, 'radius' => $o->radius])->values();
@endphp
<x-app-layout>
    <x-slot name="header">
        <div>
            <h2>Absensi Saya</h2>
            <p class="page-subtitle">Absen masuk & pulang memakai jam server, lokasi GPS{{ $selfieRequired ? ' dan foto selfie' : '' }}. Bisa juga dari aplikasi Admin Portal.</p>
        </div>
    </x-slot>

    <div class="max-w-5xl space-y-6">
        @include('hr._flash')

        @if(! $employee)
            <div class="card"><div class="card-body text-sm text-surface-600 dark:text-surface-300">Data kepegawaian Anda belum diatur. Minta HR mengisi data Anda di <b>Kelola HR › Data Karyawan</b>.</div></div>
        @else
            <div class="grid gap-6 md:grid-cols-2">
                <div class="card">
                    <div class="card-body space-y-3">
                        <p class="text-sm text-surface-500">{{ now()->locale('id')->translatedFormat('l, d F Y') }}</p>
                        <dl class="grid grid-cols-2 gap-3 text-sm">
                            <div><dt class="text-surface-500">Jadwal</dt><dd class="font-medium">{{ $schedule ? substr($schedule->check_in, 0, 5) . '–' . substr($schedule->check_out, 0, 5) : 'Belum diatur' }}</dd></div>
                            <div><dt class="text-surface-500">Mode absen</dt><dd class="font-medium">{{ \App\Models\Hr\Employee::ATTENDANCE_MODES[$employee->attendance_mode] ?? $employee->attendance_mode }}</dd></div>
                            <div><dt class="text-surface-500">Masuk</dt><dd class="font-medium">{{ $today?->check_in_at?->format('H:i') ?? '—' }}
                                @if($today?->late_minutes)<span class="badge-warning ml-1">telat {{ $today->late_minutes }} mnt</span>@endif</dd></div>
                            <div><dt class="text-surface-500">Pulang</dt><dd class="font-medium">{{ $today?->check_out_at?->format('H:i') ?? '—' }}</dd></div>
                        </dl>
                        @if($carry)
                            <p class="text-sm">Shift malam sejak {{ $carry->date->locale('id')->translatedFormat('d M') }} pukul {{ $carry->check_in_at->format('H:i') }} — belum absen pulang.</p>
                        @endif
                        @if($today && ! $today->check_in_at && ! in_array($today->status, ['absent', 'duty'], true))
                            <p class="text-sm"><span class="{{ Attendance::STATUS_TONES[$today->status] ?? 'badge-gray' }}">{{ $today->statusLabel() }}</span> hari ini — tidak perlu absen.</p>
                        @endif
                    </div>
                </div>

                @if($canIn || $canOut)
                    <div class="card" x-data="attendancePunch(@js($officeData), @js($selfieRequired))" x-init="start()">
                        <form method="POST" action="{{ $canIn ? route('my-attendance.check-in') : route('my-attendance.check-out') }}" class="card-body space-y-3" @submit="submitting = true">
                            @csrf
                            <input type="hidden" name="lat" :value="lat"><input type="hidden" name="lng" :value="lng">
                            <input type="hidden" name="accuracy" :value="accuracy"><input type="hidden" name="photo" :value="photo">

                            <div class="text-sm">
                                <template x-if="lat"><p>📍 Lokasi terbaca (±<span x-text="accuracy"></span> m)<span x-show="nearest" class="block text-surface-500" x-text="nearest"></span></p></template>
                                <template x-if="!lat"><p class="text-amber-700 dark:text-amber-400" x-text="locError || 'Mencari lokasi… izinkan akses lokasi di browser.'"></p></template>
                            </div>

                            @if($selfieRequired)
                                <div class="space-y-2">
                                    <video x-ref="video" x-show="cameraOn && !photo" autoplay playsinline muted class="w-full rounded-xl bg-black aspect-[4/3] object-cover"></video>
                                    <img x-show="photo" :src="photo" class="w-full rounded-xl aspect-[4/3] object-cover" alt="Foto selfie">
                                    <canvas x-ref="canvas" class="hidden"></canvas>
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" class="btn-secondary btn-sm" x-show="!cameraOn && !photo" @click="openCamera()">Buka kamera</button>
                                        <button type="button" class="btn-secondary btn-sm" x-show="cameraOn && !photo" @click="capture()">Ambil foto</button>
                                        <button type="button" class="btn-ghost btn-sm" x-show="photo" @click="photo = ''; openCamera()">Ulangi foto</button>
                                        <label class="btn-ghost btn-sm cursor-pointer" x-show="!photo">Pilih dari kamera HP
                                            <input type="file" accept="image/*" capture="user" class="hidden" @change="fromFile($event)">
                                        </label>
                                    </div>
                                    <p x-show="camError" class="text-xs text-rose-600" x-text="camError"></p>
                                </div>
                            @endif

                            <button class="btn-primary w-full" :disabled="!lat || (selfie && !photo) || submitting">
                                {{ $canIn ? 'Absen masuk' : 'Absen pulang' }}
                            </button>
                        </form>
                    </div>
                @endif
            </div>
        @endif

        <div class="card">
            <div class="card-header flex flex-wrap items-center justify-between gap-2">
                <h3 class="card-title">Riwayat {{ $month->locale('id')->translatedFormat('F Y') }}</h3>
                <form method="GET" class="flex gap-2"><input type="month" name="month" value="{{ $month->format('Y-m') }}" class="input w-auto"><button class="btn-secondary btn-sm">Lihat</button></form>
            </div>
            <div class="overflow-x-auto">
                <table class="table">
                    <thead><tr><th>Tanggal</th><th>Status</th><th>Masuk</th><th>Pulang</th><th>Keterangan</th></tr></thead>
                    <tbody>
                        @forelse($rows as $r)
                            <tr>
                                <td class="whitespace-nowrap">{{ $r->date->locale('id')->translatedFormat('D, d M') }}</td>
                                <td><span class="{{ Attendance::STATUS_TONES[$r->status] ?? 'badge-gray' }}">{{ $r->statusLabel() }}</span></td>
                                <td>{{ $r->check_in_at?->format('H:i') ?? '—' }}@if($r->late_minutes)<span class="block text-xs text-amber-600">telat {{ $r->late_minutes }} mnt</span>@endif</td>
                                <td>{{ $r->check_out_at?->format('H:i') ?? '—' }}@if($r->early_minutes)<span class="block text-xs text-amber-600">pulang cepat {{ $r->early_minutes }} mnt</span>@endif</td>
                                <td class="text-xs text-surface-500">{{ $r->note }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-8 text-center text-sm text-surface-500">Belum ada absensi bulan ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        function attendancePunch(offices, selfie) {
            return {
                offices, selfie, lat: '', lng: '', accuracy: '', nearest: '', locError: '', photo: '', cameraOn: false, camError: '', submitting: false, stream: null,
                start() {
                    if (!navigator.geolocation) { this.locError = 'Browser tidak mendukung lokasi.'; return; }
                    navigator.geolocation.watchPosition(p => {
                        this.lat = p.coords.latitude.toFixed(7); this.lng = p.coords.longitude.toFixed(7); this.accuracy = Math.round(p.coords.accuracy);
                        this.nearest = this.describeNearest(p.coords.latitude, p.coords.longitude);
                    }, e => { this.locError = e.code === 1 ? 'Akses lokasi ditolak. Izinkan lokasi untuk situs ini lalu muat ulang.' : 'Lokasi belum terbaca: ' + e.message; },
                    { enableHighAccuracy: true, maximumAge: 10000, timeout: 20000 });
                },
                describeNearest(lat, lng) {
                    if (!this.offices.length) return '';
                    const d = o => { const R = 6371000, r = x => x * Math.PI / 180, dLat = r(o.lat - lat), dLng = r(o.lng - lng);
                        const a = Math.sin(dLat / 2) ** 2 + Math.cos(r(lat)) * Math.cos(r(o.lat)) * Math.sin(dLng / 2) ** 2; return Math.round(R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a))); };
                    const best = this.offices.map(o => ({ o, m: d(o) })).sort((a, b) => a.m - b.m)[0];
                    return best.o.name + ': ±' + best.m + ' m ' + (best.m <= best.o.radius ? '(dalam radius)' : '(di luar radius ' + best.o.radius + ' m)');
                },
                async openCamera() {
                    this.camError = '';
                    try {
                        this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 } }, audio: false });
                        this.$refs.video.srcObject = this.stream; this.cameraOn = true;
                    } catch (e) { this.camError = 'Kamera tidak bisa dibuka (' + e.name + '). Gunakan "Pilih dari kamera HP".'; }
                },
                capture() {
                    const v = this.$refs.video, c = this.$refs.canvas, w = 480, h = Math.round(w * (v.videoHeight || 360) / (v.videoWidth || 480));
                    c.width = w; c.height = h; c.getContext('2d').drawImage(v, 0, 0, w, h);
                    this.photo = c.toDataURL('image/jpeg', 0.75); this.stopCamera();
                },
                fromFile(ev) {
                    const f = ev.target.files[0]; if (!f) return;
                    const img = new Image(); img.onload = () => {
                        const c = this.$refs.canvas, w = 480, h = Math.round(w * img.height / img.width);
                        c.width = w; c.height = h; c.getContext('2d').drawImage(img, 0, 0, w, h); this.photo = c.toDataURL('image/jpeg', 0.75); URL.revokeObjectURL(img.src);
                    }; img.src = URL.createObjectURL(f);
                },
                stopCamera() { this.stream?.getTracks().forEach(t => t.stop()); this.cameraOn = false; },
            };
        }
    </script>
</x-app-layout>
