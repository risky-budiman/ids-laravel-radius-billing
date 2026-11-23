<?php

namespace App\Services;

use App\Models\Radius\RadCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Kunci sesi (fitur opsional, bawaan nonaktif): setelah admin memutus (kick) atau force close sesi
 * pelanggan, username itu ditolak RADIUS selama N menit supaya modem tidak langsung tersambung lagi.
 *
 * Penolakan memakai atribut standar FreeRADIUS di radcheck: `Auth-Type := Reject`. Kunci dilepas otomatis
 * oleh `radius:release-session-locks` (tiap menit) atau manual dari Pengaturan › Fitur Opsional.
 */
class RadiusSessionLock
{
    public const ATTRIBUTE = 'Auth-Type';
    public const VALUE = 'Reject';

    /** Kunci bila fitur aktif. @return bool true bila username dikunci */
    public function lockAfterKick(string $username, string $reason = 'Diputus admin'): bool
    {
        if ($username === '' || ! OptionalFeatures::enabled(OptionalFeatures::SESSION_LOCK)) {
            return false;
        }
        $minutes = OptionalFeatures::sessionLockMinutes();

        try {
            DB::transaction(function () use ($username, $reason, $minutes) {
                DB::table('radius_session_locks')->updateOrInsert(['username' => $username], [
                    'locked_until' => now()->addMinutes($minutes),
                    'reason' => mb_substr($reason, 0, 255),
                    'created_by' => auth()->id(),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]);
                RadCheck::firstOrCreate(
                    ['username' => $username, 'attribute' => self::ATTRIBUTE, 'value' => self::VALUE],
                    ['op' => ':=']
                );
            });
        } catch (\Throwable $e) {
            Log::error("Kunci sesi {$username} gagal: " . $e->getMessage());

            return false;
        }

        \App\Models\ActivityLog::log('session_locked', "Login PPPoE {$username} dikunci {$minutes} menit setelah diputus ({$reason}).");

        return true;
    }

    public function release(string $username): void
    {
        RadCheck::where('username', $username)->where('attribute', self::ATTRIBUTE)->where('value', self::VALUE)->delete();
        DB::table('radius_session_locks')->where('username', $username)->delete();
    }

    /** Lepas kunci yang sudah habis waktunya. @return int jumlah */
    public function releaseExpired(): int
    {
        $usernames = DB::table('radius_session_locks')->where('locked_until', '<=', now())->pluck('username');
        foreach ($usernames as $username) {
            $this->release($username);
        }

        return $usernames->count();
    }

    /** Lepas semua kunci (saat fitur dinonaktifkan). */
    public function releaseAll(): int
    {
        $usernames = DB::table('radius_session_locks')->pluck('username');
        foreach ($usernames as $username) {
            $this->release($username);
        }

        return $usernames->count();
    }

    public function isLocked(string $username): bool
    {
        return DB::table('radius_session_locks')->where('username', $username)->where('locked_until', '>', now())->exists();
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    public function active()
    {
        return DB::table('radius_session_locks')->where('locked_until', '>', now())->orderBy('locked_until')->get();
    }
}
