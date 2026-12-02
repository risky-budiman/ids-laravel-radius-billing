<?php

namespace Tests\Feature;

use App\Services\GoogleDriveBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleDriveBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['backup.remote_disk' => 'google', 'backup.keep_daily' => 2, 'backup.keep_monthly' => 0,
            'backup.gdrive' => ['client_id' => 'cid', 'client_secret' => 'secret', 'refresh_token' => 'rt', 'folder_id' => '']]);
    }

    public function test_uploads_into_own_folder_and_rotates_old_copies(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'at']),
            'www.googleapis.com/drive/v3/files?fields=id' => Http::response(['id' => 'FOLDER1']),
            'www.googleapis.com/upload/drive/v3/files*' => Http::response([], 200, ['Location' => 'https://upload.test/session1']),
            'upload.test/*' => Http::response(['id' => 'NEW']),
            'www.googleapis.com/drive/v3/files?*' => Http::response(['files' => [
                ['id' => 'a', 'name' => 'db_x_2026-12-02.sql.gz', 'createdTime' => '2026-12-02T02:30:00Z'],
                ['id' => 'b', 'name' => 'db_x_2026-12-01.sql.gz', 'createdTime' => '2026-12-01T02:30:00Z'],
                ['id' => 'c', 'name' => 'db_x_2026-11-30.sql.gz', 'createdTime' => '2026-11-30T02:30:00Z'],
            ]]),
            'www.googleapis.com/drive/v3/files/c' => Http::response(null, 204),
        ]);
        $path = storage_path('framework/testing/db_x_2026-12-02.sql.gz');
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, 'gz');

        $where = app(GoogleDriveBackup::class)->upload($path);

        $this->assertSame('Google Drive:db_x_2026-12-02.sql.gz', $where);
        $this->assertSame('FOLDER1', get_setting('backup_gdrive_folder_id'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'uploadType=resumable') && $r['parents'] === ['FOLDER1']
            && $r->hasHeader('Authorization', 'Bearer at'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://upload.test/session1' && $r->method() === 'PUT' && $r->body() === 'gz');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/files/c'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && (str_ends_with($r->url(), '/files/a') || str_ends_with($r->url(), '/files/b')));
    }

    public function test_setup_command_gives_consent_link_and_exchanges_code(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['refresh_token' => 'RT-NEW', 'access_token' => 'x'])]);

        $this->artisan('backup:google-drive')->expectsOutputToContain('accounts.google.com/o/oauth2/v2/auth')->assertSuccessful();
        $this->artisan('backup:google-drive', ['code' => 'http://localhost/?code=4%2FABC&scope=x'])
            ->expectsOutputToContain('BACKUP_GDRIVE_REFRESH_TOKEN=RT-NEW')->assertSuccessful();
        Http::assertSent(fn (Request $r) => $r['code'] === '4/ABC' && $r['grant_type'] === 'authorization_code');
    }

    public function test_revoked_token_fails_with_clear_message(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->artisan('backup:google-drive --test')->expectsOutputToContain('jalankan ulang php artisan backup:google-drive')->assertFailed();
    }
}
