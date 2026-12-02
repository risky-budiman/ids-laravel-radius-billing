<?php

namespace Tests\Feature;

use App\Models\Gateway;
use App\Models\Customer;
use App\Models\WhatsappLog;
use App\Services\PortalOtpService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Pesan WhatsApp yang gagal dikirim ulang otomatis (whatsapp:retry-failed), kecuali OTP dan pesan yang sudah tua. */
class WhatsappAutoRetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.wa_gateway.url' => 'http://wa.internal:3100/api', 'services.wa_gateway.key' => 'k']);
        Gateway::create(['type' => 'whatsapp', 'provider' => 'self_hosted', 'is_active' => true, 'credentials' => []]);
    }

    public function test_failed_message_is_scheduled_and_resent_until_it_goes_through(): void
    {
        Http::fake(['wa.internal:3100/*' => Http::sequence()->push(['ok' => false], 500)->push(['ok' => true])]);

        $this->assertFalse(app(WhatsAppService::class)->sendMessage('6281200000001', 'Tagihan Anda'));
        $log = WhatsappLog::first();
        $this->assertSame('failed', $log->status);
        $this->assertSame(1, $log->attempts);
        $this->assertTrue($log->next_retry_at->between(now()->addMinutes(9), now()->addMinutes(11)));

        // Belum waktunya: tidak dikirim
        $this->artisan('whatsapp:retry-failed --no-delay')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travel(11)->minutes();
        $this->artisan('whatsapp:retry-failed --no-delay')->expectsOutputToContain('terkirim: 1')->assertSuccessful();

        $log->refresh();
        $this->assertSame('sent', $log->status);
        $this->assertSame('self_hosted', $log->provider);
        $this->assertNull($log->next_retry_at);
        Http::assertSentCount(2);
    }

    public function test_gives_up_after_the_maximum_number_of_retries(): void
    {
        Http::fake(['wa.internal:3100/*' => Http::response(['ok' => false], 500)]);
        app(WhatsAppService::class)->sendMessage('6281200000001', 'Tagihan Anda');

        foreach ([11, 31, 121] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->artisan('whatsapp:retry-failed --no-delay')->assertSuccessful();
        }

        $log = WhatsappLog::first();
        $this->assertSame(4, $log->attempts);   // kirim pertama + 3 kali ulang
        $this->assertNull($log->next_retry_at);
    }

    public function test_old_messages_and_otp_codes_are_never_resent(): void
    {
        Http::fake(['wa.internal:3100/*' => Http::response(['ok' => false], 500)]);

        $old = WhatsappLog::create(['target_phone' => '6281200000002', 'message' => 'Lama', 'status' => 'pending']);
        $old->forceFill(['created_at' => now()->subHours(7)])->save();
        app(WhatsAppService::class)->sendMessage('6281200000002', 'Lama', $old->id);
        $this->assertNull($old->refresh()->next_retry_at);

        $customer = Customer::factory()->create(['phone' => '6281200000003']);
        try {
            app(PortalOtpService::class)->send($customer);
        } catch (\DomainException) {
        }
        $otp = WhatsappLog::where('target_phone', '6281200000003')->first();
        $this->assertSame('failed', $otp->status);
        $this->assertNull($otp->next_retry_at);
    }

    public function test_can_be_switched_off(): void
    {
        \App\Models\Setting::updateOrCreate(['key' => 'whatsapp_auto_retry'], ['value' => '0']);
        \Illuminate\Support\Facades\Cache::forget('app_settings');
        Http::fake(['wa.internal:3100/*' => Http::response(['ok' => false], 500)]);

        app(WhatsAppService::class)->sendMessage('6281200000001', 'Tagihan Anda');

        $this->assertNull(WhatsappLog::first()->next_retry_at);
    }
}
