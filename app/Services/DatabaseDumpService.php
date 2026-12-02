<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Backup database harian otomatis (mysqldump -> .sql.gz).
 *
 * Berbeda dengan backup modul (.bak, terenkripsi APP_KEY): file ini SQL standar berisi SEMUA
 * tabel, dibuat bertahap (tidak memuat tabel ke memori), dan bisa dipulihkan dengan alat MySQL
 * biasa walau server & .env hilang:   gunzip < file.sql.gz | mysql nama_database
 *
 * Rotasi & lokasi: config/backup.php (BACKUP_* di .env).
 * Opsional salinan ke disk lain (config backup.remote_disk / BACKUP_REMOTE_DISK, mis. s3 / sftp).
 */
class DatabaseDumpService
{
    public const DIR = 'backups/db';

    public function directory(): string
    {
        return (string) (config('backup.directory') ?: storage_path('app/' . self::DIR));
    }

    /** @return array{file: string, path: string, size: int, remote: ?string} */
    public function run(): array
    {
        $conn = (string) (config('backup.connection') ?: config('database.default'));
        $cfg = config("database.connections.{$conn}");
        if (! in_array($cfg['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException("Backup otomatis hanya untuk MySQL/MariaDB (koneksi '{$conn}' memakai {$cfg['driver']}).");
        }

        File::ensureDirectoryExists($this->directory());
        $name = 'db_' . ($cfg['database'] ?? 'database') . '_' . now()->format('Y-m-d_His');
        $sqlPath = $this->directory() . DIRECTORY_SEPARATOR . $name . '.sql';
        $gzPath = $sqlPath . '.gz';

        $command = [
            $this->resolveDumpBinary($conn),
            '--host=' . ($cfg['host'] ?? '127.0.0.1'),
            '--port=' . ($cfg['port'] ?? 3306),
            '--user=' . ($cfg['username'] ?? 'root'),
            '--single-transaction',      // snapshot konsisten tanpa mengunci tabel (InnoDB)
            '--quick',                   // baris dialirkan, bukan dimuat ke memori
            '--routines', '--triggers',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '--result-file=' . $sqlPath,
            (string) $cfg['database'],
        ];

        // Password lewat variabel lingkungan, bukan argumen (tidak terlihat di daftar proses)
        $env = ['MYSQL_PWD' => (string) ($cfg['password'] ?? '')];

        // Windows: tanpa SystemRoot, Winsock gagal dimuat -> "Can't create TCP/IP socket (10106)".
        // `php artisan serve` membuang SystemRoot (daftar terusannya memakai "SYSTEMROOT",
        // dicocokkan peka huruf besar-kecil), sehingga tombol backup di web gagal.
        if (PHP_OS_FAMILY === 'Windows') {
            $root = getenv('SystemRoot') ?: getenv('SYSTEMROOT') ?: ($_SERVER['SystemRoot'] ?? $_SERVER['SYSTEMROOT'] ?? 'C:\\Windows');
            $env['SystemRoot'] = $root;
            $env['WINDIR'] = getenv('WINDIR') ?: $root;
        }

        $result = Process::timeout(3600)->env($env)->run($command);

        if (! $result->successful() || ! File::exists($sqlPath) || File::size($sqlPath) === 0) {
            File::delete($sqlPath);
            throw new RuntimeException('mysqldump gagal: ' . trim($result->errorOutput() ?: $result->output() ?: 'file kosong'));
        }

        $this->gzip($sqlPath, $gzPath);
        File::delete($sqlPath);

        $remote = $this->copyToRemote($gzPath);
        $this->prune();

        return ['file' => basename($gzPath), 'path' => $gzPath, 'size' => File::size($gzPath), 'remote' => $remote];
    }

    /**
     * Cari program dump. Proses web server sering tidak punya mysqldump di PATH (mis. Laragon/XAMPP
     * di Windows), dan MariaDB terbaru menamainya mariadb-dump. Urutan pencarian:
     * BACKUP_MYSQLDUMP_PATH -> PATH -> folder instalasi server (SELECT @@basedir) -> lokasi umum.
     */
    public function resolveDumpBinary(?string $connection = null): string
    {
        $configured = trim((string) config('backup.mysqldump_path', ''));
        if ($configured !== '' && $configured !== 'mysqldump') {
            if (is_file($configured)) {
                return $configured;
            }
            throw new RuntimeException("BACKUP_MYSQLDUMP_PATH menunjuk ke file yang tidak ada: {$configured}");
        }

        $isWin = PHP_OS_FAMILY === 'Windows';
        $names = $isWin ? ['mysqldump.exe', 'mariadb-dump.exe'] : ['mysqldump', 'mariadb-dump'];

        $finder = new \Symfony\Component\Process\ExecutableFinder();
        foreach (['mysqldump', 'mariadb-dump'] as $name) {
            if ($found = $finder->find($name)) {
                return $found;
            }
        }

        $candidates = [];
        try {
            $baseDir = rtrim((string) \Illuminate\Support\Facades\DB::connection($connection)->selectOne('SELECT @@basedir AS d')?->d, '/\\');
            if ($baseDir !== '') {
                foreach ($names as $n) {
                    $candidates[] = $baseDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $n;
                }
            }
        } catch (\Throwable) {
            // server tidak bisa ditanya; lanjut ke lokasi umum
        }

        $globs = $isWin
            ? ['C:/laragon/bin/mysql/*/bin/', 'C:/xampp/mysql/bin/', 'C:/Program Files/MySQL/*/bin/', 'C:/Program Files/MariaDB*/bin/']
            : ['/usr/bin/', '/usr/local/bin/', '/usr/local/mysql/bin/', '/opt/homebrew/bin/'];
        foreach ($globs as $dir) {
            foreach ($names as $n) {
                $candidates = array_merge($candidates, glob($dir . $n) ?: []);
            }
        }

        foreach ($candidates as $c) {
            if (is_file($c)) {
                return $c;
            }
        }

        throw new RuntimeException('Program mysqldump tidak ditemukan di server. Pasang paket mysql-client / mariadb-client, '
            . 'atau isi BACKUP_MYSQLDUMP_PATH di .env dengan path lengkapnya (mis. /usr/bin/mysqldump), lalu jalankan php artisan config:cache.');
    }

    /** Kompres bertahap (blok 1 MB) agar dump besar tidak memenuhi memori. */
    private function gzip(string $from, string $to): void
    {
        $in = fopen($from, 'rb');
        $out = gzopen($to, 'wb6');
        if (! $in || ! $out) {
            throw new RuntimeException('Gagal membuka file untuk kompresi.');
        }
        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1024 * 1024));
        }
        fclose($in);
        gzclose($out);
    }

    private function copyToRemote(string $path): ?string
    {
        $disk = (string) config('backup.remote_disk', '');
        if ($disk === '') {
            return null;
        }
        if ($disk === GoogleDriveBackup::DISK) {
            return app(GoogleDriveBackup::class)->upload($path);
        }

        $target = trim((string) config('backup.remote_path', 'radius-billing/db'), '/') . '/' . basename($path);
        $stream = fopen($path, 'rb');
        try {
            Storage::disk($disk)->writeStream($target, $stream);
        } finally {
            is_resource($stream) && fclose($stream);
        }

        return "{$disk}:{$target}";
    }

    /** Hapus file lama: simpan N harian terbaru + file pertama tiap bulan selama M bulan. */
    public function prune(): array
    {
        $files = collect($this->list());
        $keep = self::keepSet($files->all());

        $deleted = [];
        foreach ($files as $f) {
            if (! in_array($f['file'], $keep, true)) {
                File::delete($this->directory() . DIRECTORY_SEPARATOR . $f['file']);
                $deleted[] = $f['file'];
            }
        }

        return $deleted;
    }

    /**
     * Nama file yang disimpan menurut rotasi: N harian terbaru + file paling awal tiap bulan selama M bulan.
     * Dipakai untuk folder lokal maupun salinan di Google Drive.
     *
     * @param  array<int, array{file: string, time: int}>  $files
     * @return string[]
     */
    public static function keepSet(array $files): array
    {
        $keepDaily = max(1, (int) config('backup.keep_daily', 7));
        $keepMonthly = max(0, (int) config('backup.keep_monthly', 6));

        $files = collect($files)->sortByDesc('time')->values();
        $keep = $files->take($keepDaily)->pluck('file')->all();

        $files->groupBy(fn ($f) => date('Y-m', $f['time']))
            ->sortKeysDesc()->take($keepMonthly)
            ->each(function ($month) use (&$keep) {
                $keep[] = $month->sortBy('time')->first()['file'];   // file paling awal di bulan itu
            });

        return array_values(array_unique($keep));
    }

    /** @return array<int, array{file: string, size: int, time: int}> */
    public function list(): array
    {
        if (! File::isDirectory($this->directory())) {
            return [];
        }

        return collect(File::files($this->directory()))
            ->filter(fn ($f) => str_ends_with($f->getFilename(), '.sql.gz'))
            ->map(fn ($f) => ['file' => $f->getFilename(), 'size' => $f->getSize(), 'time' => $f->getMTime()])
            ->sortByDesc('time')->values()->all();
    }

    public function path(string $file): ?string
    {
        // Hanya nama file dari daftar (cegah path traversal)
        $match = collect($this->list())->firstWhere('file', $file);

        return $match ? $this->directory() . DIRECTORY_SEPARATOR . $match['file'] : null;
    }

    /** Catat hasil terakhir untuk ditampilkan di halaman Backup. */
    public function recordStatus(bool $ok, string $message): void
    {
        foreach (['backup_last_status' => $ok ? 'ok' : 'failed', 'backup_last_message' => $message, 'backup_last_at' => now()->toDateTimeString()] as $k => $v) {
            Setting::updateOrCreate(['key' => $k], ['value' => $v]);
        }
        Cache::forget('app_settings');

        if (! $ok) {
            Log::critical('Backup database otomatis GAGAL: ' . $message);
        }
    }
}
