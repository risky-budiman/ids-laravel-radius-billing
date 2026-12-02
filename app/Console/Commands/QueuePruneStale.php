<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Buang job antrean basi (database queue) sebelum worker pertama kali dinyalakan, agar pelanggan tidak menerima pesan
 * WhatsApp lama dan billing lama tidak berjalan ulang. Tanpa --apply hanya melapor. Berbeda dengan queue:clear, job yang
 * masih baru (di bawah batas jam) dibiarkan.
 */
class QueuePruneStale extends Command
{
    protected $signature = 'queue:prune-stale {--hours=24 : Job yang dibuat lebih lama dari ini dianggap basi}
        {--apply : Hapus job basi (tanpa ini hanya laporan)}';

    protected $description = 'Laporkan / hapus job antrean (database) yang sudah basi';

    public function handle(): int
    {
        if (config('queue.default') !== 'database') {
            $this->warn('QUEUE_CONNECTION bukan "database": perintah ini hanya untuk tabel jobs. Gunakan queue:clear bila perlu.');

            return self::SUCCESS;
        }
        $table = config('queue.connections.database.table', 'jobs');
        $hours = max(0, (int) $this->option('hours'));
        $cutoff = now()->subHours($hours)->getTimestamp();

        $stale = DB::table($table)->where('created_at', '<', $cutoff);
        $total = DB::table($table)->count();
        $count = (clone $stale)->count();

        $this->info("Total job: {$total}; basi (> {$hours} jam): {$count}.");
        if ($count === 0) {
            return self::SUCCESS;
        }

        $rows = [];
        foreach ((clone $stale)->get(['queue', 'payload', 'created_at']) as $job) {
            $name = json_decode($job->payload, true)['displayName'] ?? '?';
            $key = $job->queue . '|' . class_basename($name);
            $rows[$key] ??= ['queue' => $job->queue, 'job' => class_basename($name), 'jumlah' => 0, 'tertua' => $job->created_at];
            $rows[$key]['jumlah']++;
            $rows[$key]['tertua'] = min($rows[$key]['tertua'], $job->created_at);
        }
        $this->table(['Antrean', 'Job', 'Jumlah', 'Tertua'], array_map(
            fn ($r) => [$r['queue'], $r['job'], $r['jumlah'], date('Y-m-d H:i', $r['tertua'])], array_values($rows)));

        if (! $this->option('apply')) {
            $this->line('Laporan saja. Jalankan ulang dengan --apply untuk menghapus job basi di atas.');

            return self::SUCCESS;
        }

        $deleted = $stale->delete();
        $this->info("{$deleted} job basi dihapus. Sekarang worker aman dinyalakan.");

        return self::SUCCESS;
    }
}
