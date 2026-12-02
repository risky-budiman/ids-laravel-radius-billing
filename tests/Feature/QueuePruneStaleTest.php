<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QueuePruneStaleTest extends TestCase
{
    use RefreshDatabase;

    private function job(int $hoursAgo): void
    {
        DB::table('jobs')->insert(['queue' => 'default', 'attempts' => 0, 'reserved_at' => null,
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendCustomWhatsappMessageJob']),
            'available_at' => now()->subHours($hoursAgo)->getTimestamp(), 'created_at' => now()->subHours($hoursAgo)->getTimestamp()]);
    }

    public function test_reports_then_deletes_only_stale_jobs(): void
    {
        config(['queue.default' => 'database']);
        $this->job(72);
        $this->job(30);
        $this->job(1);

        $this->artisan('queue:prune-stale')->expectsOutputToContain('basi (> 24 jam): 2')->assertSuccessful();
        $this->assertSame(3, DB::table('jobs')->count());

        $this->artisan('queue:prune-stale --apply')->expectsOutputToContain('2 job basi dihapus')->assertSuccessful();
        $this->assertSame(1, DB::table('jobs')->count());
    }
}
