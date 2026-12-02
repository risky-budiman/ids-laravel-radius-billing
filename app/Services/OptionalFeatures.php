<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Sakelar & parameter fitur opsional (Pengaturan › Fitur Opsional). Semua NONAKTIF bila belum pernah diatur,
 * jadi update aplikasi tidak mengubah tagihan atau login pelanggan sampai administrator mengaktifkannya.
 * Dibaca langsung dari database (bukan cache pengaturan) supaya worker antrean tidak memakai nilai basi.
 */
class OptionalFeatures
{
    public const LATE_FEE = 'late_fee';
    public const MERGE_INVOICE = 'merge_invoice';
    public const SKIP_SUSPENDED = 'skip_suspended_billing';
    public const SESSION_LOCK = 'session_lock';
    public const CASH_APPROVAL = 'cash_approval';

    public const FEATURES = [self::LATE_FEE, self::MERGE_INVOICE, self::SKIP_SUSPENDED, self::SESSION_LOCK, self::CASH_APPROVAL];

    public const LATE_FEE_MAX_PERCENT = 50;
    public const LATE_FEE_MAX_DAYS = 90;
    public const SESSION_LOCK_MIN_MINUTES = 1;
    public const SESSION_LOCK_MAX_MINUTES = 1440;

    public static function get(string $key, ?string $default = null): ?string
    {
        return Setting::where('key', $key)->value('value') ?? $default;
    }

    public static function set(string $key, ?string $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('app_settings');
    }

    public static function enabled(string $feature): bool
    {
        return self::get("{$feature}_enabled") === '1';
    }

    public static function setEnabled(string $feature, bool $on): void
    {
        self::set("{$feature}_enabled", $on ? '1' : '0');
        if ($on && $feature === self::LATE_FEE) {
            // Denda hanya untuk invoice yang jatuh temponya sejak fitur diaktifkan (bukan tunggakan lama)
            self::set('late_fee_since', now()->toDateString());
        }
    }

    // ---- Denda keterlambatan

    /** @return array{type: string, value: float, after_days: int, since: ?string} */
    public static function lateFee(): array
    {
        return [
            'type' => self::get('late_fee_type') === 'percent' ? 'percent' : 'flat',
            'value' => max(0, (float) self::get('late_fee_value', '0')),
            'after_days' => max(0, min(self::LATE_FEE_MAX_DAYS, (int) self::get('late_fee_after_days', '0'))),
            'since' => self::get('late_fee_since'),
        ];
    }

    // ---- Kunci sesi RADIUS

    public static function sessionLockMinutes(): int
    {
        return max(self::SESSION_LOCK_MIN_MINUTES, min(self::SESSION_LOCK_MAX_MINUTES, (int) self::get('session_lock_minutes', '10')));
    }
}
