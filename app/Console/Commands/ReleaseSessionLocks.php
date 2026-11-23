<?php

namespace App\Console\Commands;

use App\Services\RadiusSessionLock;
use Illuminate\Console\Command;

/** Lepas kunci sesi RADIUS yang sudah habis waktunya (fitur opsional Kunci sesi). */
class ReleaseSessionLocks extends Command
{
    protected $signature = 'radius:release-session-locks';

    protected $description = 'Lepas kunci login PPPoE (Auth-Type := Reject) yang sudah habis waktunya';

    public function handle(RadiusSessionLock $locks): int
    {
        $n = $locks->releaseExpired();
        if ($n) {
            $this->info("{$n} kunci sesi dilepas.");
        }

        return self::SUCCESS;
    }
}
