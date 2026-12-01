<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_on_pages_api_and_webhooks(): void
    {
        foreach (['/login', '/admin/login', '/api/v1/admin/profile'] as $url) {
            $res = $this->get($url, ['Accept' => 'application/json']);
            $res->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
            $this->assertStringContainsString('geolocation=(self)', (string) $res->headers->get('Permissions-Policy'));
        }
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->postJson('/webhooks/midtrans', [])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
