<?php

namespace App\Console\Commands;

use App\Services\GoogleDriveBackup;
use Illuminate\Console\Command;

/**
 * Menyambungkan backup ke Google Drive pribadi.
 *  1. php artisan backup:google-drive            → tautan persetujuan Google
 *  2. php artisan backup:google-drive "<URL>"     → refresh token untuk .env (URL lengkap hasil pengalihan ke localhost)
 *  3. php artisan backup:google-drive --test     → cek koneksi & folder, tampilkan salinan yang ada
 */
class BackupGoogleDrive extends Command
{
    protected $signature = 'backup:google-drive {code? : Kode atau URL lengkap http://localhost/?code=... setelah menyetujui}
        {--test : Uji koneksi dengan token di .env}';

    protected $description = 'Sambungkan backup database ke Google Drive (OAuth) dan uji koneksinya';

    public function handle(GoogleDriveBackup $drive): int
    {
        try {
            if ($this->option('test')) {
                $folder = $drive->folderId();
                $files = $drive->files($folder);
                $this->info("Terhubung. Folder Drive: {$folder} · salinan backup: " . count($files));
                foreach (array_slice($files, 0, 10) as $f) {
                    $this->line('  ' . $f['name'] . '  (' . date('Y-m-d H:i', $f['time']) . ')');
                }

                return self::SUCCESS;
            }

            if ($code = $this->argument('code')) {
                $token = $drive->exchangeCode($code);
                $this->info('Berhasil. Tambahkan ke .env lalu jalankan php artisan config:cache:');
                $this->line('');
                $this->line('BACKUP_REMOTE_DISK=google');
                $this->line("BACKUP_GDRIVE_REFRESH_TOKEN={$token}");
                $this->line('');
                $this->line('Uji: php artisan backup:google-drive --test, lalu php artisan app:backup-database');

                return self::SUCCESS;
            }

            $this->line('1. Buka tautan ini dengan akun Google pemilik Drive, lalu setujui:');
            $this->line('');
            $this->line($drive->consentUrl());
            $this->line('');
            $this->line('2. Browser dialihkan ke http://localhost/?code=... (halaman boleh gagal dimuat).');
            $this->line('   Salin URL lengkap dari kolom alamat, lalu jalankan:');
            $this->line('   php artisan backup:google-drive "<URL tadi>"');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
