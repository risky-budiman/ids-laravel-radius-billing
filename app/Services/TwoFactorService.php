<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/** Verifikasi dua langkah staf: aktifkan, verifikasi kode / kode cadangan, kewajiban per role. */
class TwoFactorService
{
    public const REQUIRED_KEY = 'two_factor_required_roles';
    public const RECOVERY_COUNT = 8;
    /** "Percayai perangkat ini": berapa hari kode 6 digit tidak diminta lagi di perangkat itu. */
    public const TRUST_DAYS = 30;
    public const STAFF_ROLES = [User::ROLE_ADMINISTRATOR, User::ROLE_ADMIN, User::ROLE_KASIR, User::ROLE_TEKNISI, User::ROLE_SALES, User::ROLE_CS, User::ROLE_HR,
        User::ROLE_FINANCE, User::ROLE_SUPERVISOR, User::ROLE_MANAJEMEN];

    public static function issuer(): string
    {
        return (string) (get_setting('company_name') ?: config('app.name', 'Billing'));
    }

    /** @return list<string> role yang wajib 2FA (bawaan: tidak ada) */
    public static function requiredRoles(): array
    {
        $v = (string) Setting::where('key', self::REQUIRED_KEY)->value('value');

        return array_values(array_intersect(self::STAFF_ROLES, array_filter(explode(',', $v))));
    }

    public static function setRequiredRoles(array $roles): void
    {
        Setting::updateOrCreate(['key' => self::REQUIRED_KEY], ['value' => implode(',', array_intersect(self::STAFF_ROLES, $roles)), 'type' => 'string']);
        Cache::forget('app_settings');
    }

    public static function requiredFor(User $user): bool
    {
        return in_array($user->role, self::requiredRoles(), true);
    }

    /** @return list<string> kode cadangan dalam bentuk teks (ditampilkan sekali); yang disimpan hanya hash-nya */
    public function newRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_COUNT; $i++) {
            $codes[] = strtoupper(Str::random(4) . '-' . Str::random(4));
        }
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => hash('sha256', $c), $codes)])->save();

        return $codes;
    }

    /** Aktifkan setelah kode pertama dari aplikasi benar. @return list<string>|null kode cadangan */
    public function confirm(User $user, string $secret, string $code): ?array
    {
        $step = Totp::verify($secret, $code);
        if ($step === null) {
            return null;
        }
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step])->save();
        ActivityLog::log('two_factor_enabled', "Verifikasi dua langkah diaktifkan untuk {$user->name}.", $user);

        return $this->newRecoveryCodes($user);
    }

    public function disable(User $user, string $reason): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null,
            'two_factor_trust_salt' => Str::random(40)])->save();
        ActivityLog::log('two_factor_disabled', "Verifikasi dua langkah {$user->name} dinonaktifkan ({$reason}).", $user);
    }

    /**
     * Cek kode 6 digit (sekali pakai per langkah waktu) atau kode cadangan (sekali pakai).
     *
     * @return string|null 'totp' | 'recovery' | null
     */
    public function verify(User $user, string $input): ?string
    {
        if (! $user->hasTwoFactor()) {
            return null;
        }
        $input = trim($input);
        if (preg_match('/^\d{3}\s?\d{3}$/', $input)) {
            return DB::transaction(function () use ($user, $input) {
                $fresh = User::whereKey($user->id)->lockForUpdate()->first();
                $step = Totp::verify($fresh->two_factor_secret, $input);
                if ($step === null || ($fresh->two_factor_last_step !== null && $step <= (int) $fresh->two_factor_last_step)) {
                    return null;   // salah, atau kode yang sudah pernah dipakai
                }
                $fresh->forceFill(['two_factor_last_step' => $step])->save();

                return 'totp';
            });
        }

        $hash = hash('sha256', strtoupper(preg_replace('/\s+/', '', $input)));
        $codes = (array) $user->two_factor_recovery_codes;
        foreach ($codes as $i => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($codes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
                ActivityLog::log('two_factor_recovery_used', "{$user->name} masuk dengan kode cadangan (" . count($codes) . ' tersisa).', $user);

                return 'recovery';
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ perangkat tepercaya

    public static function trustCookieName(User $user): string
    {
        return 'tfa_trusted_' . $user->id;
    }

    /**
     * Tanda tangan cookie perangkat tepercaya. Terikat ke akun, masa berlaku, secret 2FA, hash password, dan salt
     * per akun: ganti password, reset/nonaktif 2FA, atau "Cabut semua perangkat" membuat semua cookie lama tidak berlaku.
     */
    private function trustSignature(User $user, int $expires): string
    {
        $data = implode('|', [$user->id, $expires, (string) $user->two_factor_secret, (string) $user->getAuthPassword(), (string) $user->two_factor_trust_salt]);

        return hash_hmac('sha256', $data, (string) config('app.key'));
    }

    /** Cookie (terenkripsi oleh EncryptCookies, HttpOnly) yang menandai perangkat ini tepercaya selama TRUST_DAYS. */
    public function trustCookie(User $user): Cookie
    {
        $expires = now()->addDays(self::TRUST_DAYS)->getTimestamp();

        return cookie(self::trustCookieName($user), $expires . '|' . $this->trustSignature($user, $expires), self::TRUST_DAYS * 24 * 60);
    }

    public function isTrustedDevice(Request $request, User $user): bool
    {
        $value = $request->cookie(self::trustCookieName($user));
        if (! is_string($value) || ! preg_match('/^(\d+)\|([a-f0-9]{64})$/', $value, $m)) {
            return false;
        }
        $expires = (int) $m[1];
        if ($expires < now()->getTimestamp() || $expires > now()->addDays(self::TRUST_DAYS)->getTimestamp()) {
            return false;
        }

        return hash_equals($this->trustSignature($user, $expires), $m[2]);
    }

    /** Cabut semua perangkat tepercaya akun ini: perangkat mana pun diminta kode 6 digit lagi saat masuk. */
    public function revokeTrustedDevices(User $user, string $reason): void
    {
        $user->forceFill(['two_factor_trust_salt' => Str::random(40)])->save();
        ActivityLog::log('two_factor_trusted_devices_revoked', "Semua perangkat tepercaya {$user->name} dicabut ({$reason}).", $user);
    }
}
