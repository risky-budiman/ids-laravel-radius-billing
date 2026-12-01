<?php

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

if (!function_exists('is_accounting_locked')) {
    /**
     * Check if the given date is in a locked accounting period
     */
    function is_accounting_locked($date)
    {
        if (isset($GLOBALS['bypass_accounting_lock']) && $GLOBALS['bypass_accounting_lock'] === true) {
            return false;
        }

        // Cache per instance aplikasi & maks. 60 detik: queue worker / proses panjang tetap melihat tutup buku terbaru
        static $cachedPeriods = [];
        static $cacheOwner = null;
        static $cachedAt = 0;
        $owner = spl_object_id(app());
        if ($cacheOwner !== $owner || time() - $cachedAt > 60) {
            $cachedPeriods = [];
            $cacheOwner = $owner;
            $cachedAt = time();
        }

        try {
            $checkDate = \Carbon\Carbon::parse($date);
            $key = $checkDate->format('Y-m');
            
            if (!array_key_exists($key, $cachedPeriods)) {
                $period = \App\Models\AccountingPeriod::where('month', $checkDate->month)
                    ->where('year', $checkDate->year)
                    ->first();
                
                $cachedPeriods[$key] = $period ? (bool)$period->is_closed : false;
            }
            
            return $cachedPeriods[$key];
        } catch (\Exception $e) {
            return false;
        }
    }
}

if (!function_exists('system_user_id')) {
    /**
     * Pencatat (created_by) untuk jurnal & transaksi: staf yang login, atau — untuk webhook, perintah artisan & proses
     * sistem — user ID 1 bila masih ada, lalu administrator pertama. Dulu ditulis langsung "?? 1": bila user ID 1 tidak
     * ada, foreign key gagal dan webhook pembayaran error 500; di portal pelanggan auth()->id() malah berisi ID pelanggan.
     */
    function system_user_id(): ?int
    {
        $user = auth()->user();
        if ($user instanceof \App\Models\User) {
            return (int) $user->getKey();
        }

        static $cached = null;
        static $owner = null;
        if ($owner !== spl_object_id(app())) {
            $owner = spl_object_id(app());
            $cached = null;
        }

        return $cached ??= \App\Models\User::whereKey(1)->value('id')
            ?? \App\Models\User::where('role', \App\Models\User::ROLE_ADMINISTRATOR)->orderBy('id')->value('id')
            ?? \App\Models\User::orderBy('id')->value('id');
    }
}

if (!function_exists('get_setting')) {
    /**
     * Get a setting value by its key.
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    function get_setting($key, $default = null)
    {
        // Use cache to prevent multiple DB queries per request
        $settings = Cache::rememberForever('app_settings', function () {
            return Setting::all()->pluck('value', 'key')->toArray();
        });

        return $settings[$key] ?? $default;
    }
}
if (!function_exists('app_version')) {
    /**
     * Get the current application version.
     */
    function app_version()
    {
        $versionFile = base_path('VERSION');
        if (file_exists($versionFile)) {
            return trim(file_get_contents($versionFile));
        }
        return 'v1.0.0';
    }
}

if (!function_exists('rupiah')) {
    /**
     * Format angka sebagai rupiah.
     * Mode akuntansi (default): nilai negatif ditulis dalam kurung, mis. (Rp 33.000).
     */
    function rupiah($value, int $decimals = 0, bool $accounting = true, bool $prefix = true): string
    {
        $value = (float) $value;
        $abs = number_format(abs($value), $decimals, ',', '.');
        $text = ($prefix ? 'Rp ' : '') . $abs;

        if ($value < 0) {
            return $accounting ? '(' . $text . ')' : '-' . $text;
        }

        return $text;
    }
}
