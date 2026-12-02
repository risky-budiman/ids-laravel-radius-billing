<?php

namespace App\Services;

use App\Models\Setting;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Salinan backup database ke Google Drive pribadi (keputusan pemilik 02/12), tanpa paket tambahan: REST API Drive v3
 * dengan OAuth refresh token (akun layanan tidak punya kuota di Drive pribadi). Cakupan `drive.file`: aplikasi hanya
 * melihat file & folder yang dibuatnya sendiri. Aktif bila BACKUP_REMOTE_DISK=google. Setelah unggah, file lama di
 * folder Drive dirotasi dengan aturan yang sama seperti folder lokal (DatabaseDumpService::keepSet).
 */
class GoogleDriveBackup
{
    public const DISK = 'google';
    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';
    public const REDIRECT = 'http://localhost';
    private const FOLDER_SETTING = 'backup_gdrive_folder_id';
    private const API = 'https://www.googleapis.com/drive/v3';
    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private ?string $accessToken = null;

    private function cfg(string $key): string
    {
        return trim((string) config("backup.gdrive.{$key}", ''));
    }

    /** Tautan persetujuan Google untuk mendapatkan kode otorisasi (langkah 1 di backup:google-drive). */
    public function consentUrl(): string
    {
        $this->requireClient();

        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $this->cfg('client_id'), 'redirect_uri' => self::REDIRECT, 'response_type' => 'code',
            'scope' => self::SCOPE, 'access_type' => 'offline', 'prompt' => 'consent',
        ]);
    }

    /** Tukar kode otorisasi (atau URL lengkap hasil pengalihan) dengan refresh token. */
    public function exchangeCode(string $codeOrUrl): string
    {
        $this->requireClient();
        $code = $codeOrUrl;
        if (str_contains($codeOrUrl, 'code=')) {
            parse_str((string) parse_url($codeOrUrl, PHP_URL_QUERY), $q);
            $code = (string) ($q['code'] ?? '');
        }
        $res = Http::asForm()->timeout(30)->post(self::TOKEN, [
            'code' => urldecode($code), 'client_id' => $this->cfg('client_id'), 'client_secret' => $this->cfg('client_secret'),
            'redirect_uri' => self::REDIRECT, 'grant_type' => 'authorization_code',
        ]);
        $token = (string) $res->json('refresh_token', '');
        if (! $res->successful() || $token === '') {
            throw new RuntimeException('Google menolak kode: ' . ($res->json('error_description') ?? $res->json('error') ?? $res->status()));
        }

        return $token;
    }

    /** Unggah file backup, lalu rotasi salinan lama di Drive. Mengembalikan keterangan lokasi. */
    public function upload(string $path): string
    {
        $folder = $this->folderId();
        $name = basename($path);
        $size = filesize($path);

        $init = Http::withToken($this->token())->timeout(60)
            ->withHeaders(['X-Upload-Content-Type' => 'application/gzip', 'X-Upload-Content-Length' => (string) $size])
            ->post(self::UPLOAD . '?uploadType=resumable&fields=id', ['name' => $name, 'parents' => [$folder]]);
        $session = $init->header('Location');
        if (! $init->successful() || $session === '') {
            throw new RuntimeException('Google Drive: gagal memulai unggah (' . $this->err($init) . ')');
        }

        // Stream file (tidak dimuat ke memori); ditutup otomatis oleh objek stream Guzzle
        $put = Http::withToken($this->token())->timeout(1800)
            ->withBody(Utils::streamFor(Utils::tryFopen($path, 'rb')), 'application/gzip')->put($session);
        if (! $put->successful()) {
            throw new RuntimeException('Google Drive: unggah gagal (' . $this->err($put) . ')');
        }

        try {
            $this->rotate($folder);
        } catch (\Throwable $e) {
            Log::warning('Rotasi backup Google Drive gagal: ' . $e->getMessage());   // backup tetap dianggap berhasil
        }

        return "Google Drive:{$name}";
    }

    /** Hapus salinan di Drive yang tidak termasuk rotasi (N harian + 1 per bulan). */
    public function rotate(string $folder): array
    {
        $files = $this->files($folder);
        $keep = DatabaseDumpService::keepSet(array_map(fn ($f) => ['file' => $f['name'], 'time' => $f['time']], $files));
        $deleted = [];
        foreach ($files as $f) {
            if (! in_array($f['name'], $keep, true)) {
                $res = Http::withToken($this->token())->timeout(30)->delete(self::API . '/files/' . $f['id']);
                if ($res->successful()) {
                    $deleted[] = $f['name'];
                }
            }
        }

        return $deleted;
    }

    /** @return array<int, array{id: string, name: string, time: int}> */
    public function files(?string $folder = null): array
    {
        $folder ??= $this->folderId();
        $res = Http::withToken($this->token())->timeout(30)->get(self::API . '/files', [
            'q' => "'{$folder}' in parents and trashed = false and name contains '.sql.gz'",
            'fields' => 'files(id,name,createdTime)', 'pageSize' => 1000, 'orderBy' => 'createdTime desc',
        ]);
        if (! $res->successful()) {
            throw new RuntimeException('Google Drive: gagal membaca folder (' . $this->err($res) . ')');
        }

        return array_map(fn ($f) => ['id' => $f['id'], 'name' => $f['name'], 'time' => strtotime($f['createdTime'])], $res->json('files', []));
    }

    /** Folder tujuan: BACKUP_GDRIVE_FOLDER_ID, atau folder yang dibuat aplikasi sendiri (disimpan di pengaturan). */
    public function folderId(): string
    {
        if ($id = $this->cfg('folder_id')) {
            return $id;
        }
        if ($id = (string) get_setting(self::FOLDER_SETTING, '')) {
            return $id;
        }
        $name = trim((string) config('backup.remote_path', 'radius-billing/db'), '/');
        $res = Http::withToken($this->token())->timeout(30)->post(self::API . '/files?fields=id', [
            'name' => str_replace('/', ' - ', $name) ?: 'radius-billing-backup', 'mimeType' => 'application/vnd.google-apps.folder',
        ]);
        $id = (string) $res->json('id', '');
        if (! $res->successful() || $id === '') {
            throw new RuntimeException('Google Drive: gagal membuat folder backup (' . $this->err($res) . ')');
        }
        Setting::updateOrCreate(['key' => self::FOLDER_SETTING], ['value' => $id]);
        Cache::forget('app_settings');

        return $id;
    }

    private function token(): string
    {
        if ($this->accessToken) {
            return $this->accessToken;
        }
        $this->requireClient();
        if ($this->cfg('refresh_token') === '') {
            throw new RuntimeException('BACKUP_GDRIVE_REFRESH_TOKEN kosong: jalankan php artisan backup:google-drive.');
        }
        $res = Http::asForm()->timeout(30)->post(self::TOKEN, [
            'client_id' => $this->cfg('client_id'), 'client_secret' => $this->cfg('client_secret'),
            'refresh_token' => $this->cfg('refresh_token'), 'grant_type' => 'refresh_token',
        ]);
        $token = (string) $res->json('access_token', '');
        if (! $res->successful() || $token === '') {
            throw new RuntimeException('Google Drive: token ditolak (' . $this->err($res) . '). Izin mungkin dicabut: jalankan ulang php artisan backup:google-drive.');
        }

        return $this->accessToken = $token;
    }

    private function requireClient(): void
    {
        if ($this->cfg('client_id') === '' || $this->cfg('client_secret') === '') {
            throw new RuntimeException('BACKUP_GDRIVE_CLIENT_ID / BACKUP_GDRIVE_CLIENT_SECRET belum diisi di .env.');
        }
    }

    private function err(\Illuminate\Http\Client\Response $res): string
    {
        return trim($res->status() . ' ' . ($res->json('error.message') ?? $res->json('error_description') ?? $res->json('error') ?? ''));
    }
}
