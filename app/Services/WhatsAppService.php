<?php

namespace App\Services;

use App\Models\Gateway;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    /**
     * Calculate random staggered delay in seconds based on system settings.
     * Used to prevent account suspension/ban during mass messaging.
     */
    public static function getRandomDelay(): int
    {
        $enabled = (bool) get_setting('whatsapp_enable_delay', true);
        if (!$enabled) {
            return 0;
        }

        $min = (int) get_setting('whatsapp_delay_min', 5);
        $max = (int) get_setting('whatsapp_delay_max', 12);

        if ($min > $max) {
            $temp = $min;
            $min = $max;
            $max = $temp;
        }

        $min = max(1, $min);
        $max = max($min, $max);

        return rand($min, $max);
    }

    /**
     * Send a WhatsApp message using active gateways.
     */
    public function sendMessage($target, $message, $logId = null): bool
    {
        if (empty($target)) {
            Log::warning("WhatsApp Notification: target phone number is empty. Message was: " . substr($message, 0, 100) . "...");
            return false;
        }

        $log = null;
        if ($logId) {
            $log = \App\Models\WhatsappLog::find($logId);
        } else {
            $log = \App\Models\WhatsappLog::create([
                'target_phone' => $target,
                'message' => $message,
                'status' => 'pending',
            ]);
        }

        // Get all active gateways ordered by latest updated or a specific logic
        $gateways = Gateway::where('type', 'whatsapp')
            ->where('is_active', true)
            ->get();

        if ($gateways->isEmpty()) {
            $error = 'WhatsApp Notification: No active gateway configured.';
            Log::warning($error);
            $this->markFailed($log, $message, $error);
            return false;
        }

        $lastError = '';
        foreach ($gateways as $gateway) {
            $success = false;
            
            if ($gateway->provider === 'fonnte') {
                $success = $this->sendViaFonnte($gateway, $target, $message);
            } elseif ($gateway->provider === 'wablas') {
                $success = $this->sendViaWablas($gateway, $target, $message);
            } elseif ($gateway->provider === 'starsender') {
                $success = $this->sendViaStarsender($gateway, $target, $message);
            } elseif ($gateway->provider === 'mekari') {
                $success = $this->sendViaMekari($gateway, $target, $message);
            } elseif ($gateway->provider === 'self_hosted') {
                $success = $this->sendViaSelfHosted($target, $message);
            } elseif ($gateway->provider === 'meta') {
                $success = $this->sendViaMeta($gateway, $target, $message);
            }

            if ($success) {
                if ($log) $log->update(['status' => 'sent', 'provider' => $gateway->provider, 'error_reason' => null, 'next_retry_at' => null]);
                return true;
            } else {
                $lastError .= "[{$gateway->provider} Failed] ";
            }
        }

        $this->markFailed($log, $message, $lastError ?: 'All gateways failed.');
        return false;
    }

    /** Jeda kirim ulang otomatis (menit) setelah gagal ke-1, ke-2, ke-3, dst. */
    public const RETRY_BACKOFF_MINUTES = [10, 30, 120];

    /**
     * Catat kegagalan dan jadwalkan kirim ulang otomatis (whatsapp:retry-failed) bila:
     * fitur aktif, batas percobaan belum habis, pesan belum terlalu lama, dan isi yang tersimpan di riwayat
     * sama dengan yang dikirim (pesan OTP disimpan tersamar, jadi tidak pernah dikirim ulang).
     */
    protected function markFailed(?\App\Models\WhatsappLog $log, string $message, string $error): void
    {
        if (! $log) {
            return;
        }
        $attempts = (int) $log->attempts + 1;
        $next = null;
        $maxRetries = (int) get_setting('whatsapp_auto_retry_max', 3);
        $maxAgeHours = (int) get_setting('whatsapp_auto_retry_hours', 6);
        if ((string) get_setting('whatsapp_auto_retry', '1') !== '0' && $attempts <= $maxRetries && $log->message === $message
            && $log->created_at && $log->created_at->gt(now()->subHours($maxAgeHours))) {
            $next = now()->addMinutes(self::RETRY_BACKOFF_MINUTES[min($attempts, count(self::RETRY_BACKOFF_MINUTES)) - 1]);
        }
        $log->update(['status' => 'failed', 'error_reason' => $error, 'attempts' => $attempts, 'next_retry_at' => $next]);
    }

    protected function sendViaFonnte($gateway, $target, $message)
    {
        $token = $gateway->credentials['token'] ?? null;
        try {
            $response = Http::timeout(10)->withHeaders(['Authorization' => $token])->post('https://api.fonnte.com/send', [
                'target' => $target,
                'message' => $message,
            ]);
            return $response->successful();
        } catch (\Exception $e) { return false; }
    }

    protected function sendViaWablas($gateway, $target, $message)
    {
        $domain = $gateway->credentials['domain'] ?? 'https://console.wablas.com';
        $token = $gateway->credentials['token'] ?? null;
        try {
            $response = Http::timeout(10)->withHeaders(['Authorization' => $token])->post($domain . '/api/send-message', [
                'phone' => $target,
                'message' => $message,
            ]);
            return $response->successful();
        } catch (\Exception $e) { return false; }
    }

    protected function sendViaStarsender($gateway, $target, $message)
    {
        $token = $gateway->credentials['token'] ?? null;
        try {
            // Starsender API Endpoint
            $response = Http::timeout(10)->withHeaders(['Authorization' => $token])->post('https://starsender.online/api/sendText', [
                'tujuan' => $target,
                'message' => $message,
            ]);
            return $response->successful();
        } catch (\Exception $e) { return false; }
    }

    protected function sendViaMekari($gateway, $target, $message)
    {
        $token = $gateway->credentials['token'] ?? null;
        $channelId = $gateway->credentials['channel_id'] ?? null;
        
        try {
            // Mekari Qontak Direct Message API
            $response = Http::timeout(10)->withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json'
            ])->post('https://api-service.qontak.com/api/open/v1/broadcasts/whatsapp/direct', [
                'to_number' => $target,
                'to_name' => $target,
                'message_template_id' => $gateway->credentials['template_id'] ?? '', // Mekari strictly uses templates
                'channel_integration_id' => $channelId,
                'language' => ['code' => 'id'],
                'parameters' => [
                    'body' => [
                        ['key' => '1', 'value' => $message]
                    ]
                ]
            ]);
            return $response->successful();
        } catch (\Exception $e) { return false; }
    }

    protected function sendViaSelfHosted($target, $message)
    {
        // Lewat config (bukan env()): setelah config:cache, env() di luar config/ selalu memberi default
        // sehingga kunci gateway di .env diabaikan dan pengiriman WhatsApp gagal diam-diam.
        $url = (string) config('services.wa_gateway.url');
        $token = (string) config('services.wa_gateway.key');

        try {
            $response = Http::timeout(10)
                ->withHeaders(['X-API-Key' => $token])
                ->post($url . '/send', [
                    'phone' => $target,
                    'message' => $message,
                ]);
            return $response->successful();
        } catch (\Exception $e) { 
            Log::error('Self-hosted WA Gateway Error: ' . $e->getMessage());
            return false; 
        }
    }

    protected function sendViaMeta($gateway, $target, $message)
    {
        $phoneNumberId = $gateway->credentials['phone_number_id'] ?? null;
        $token = $gateway->credentials['token'] ?? null;
        $templateName = $gateway->credentials['template_name'] ?? null;

        if (!$phoneNumberId || !$token) {
            Log::error('Meta Cloud API: Phone Number ID or Access Token is missing.');
            return false;
        }

        // Sanitize phone number (Meta requires digits only, matching country code format without leading + or 0)
        $cleanTarget = preg_replace('/[^0-9]/', '', $target);
        if (str_starts_with($cleanTarget, '0')) {
            $cleanTarget = '62' . substr($cleanTarget, 1);
        }

        $url = "https://graph.facebook.com/v20.0/{$phoneNumberId}/messages";

        try {
            if ($templateName) {
                // Template Message (Single dynamic placeholder body)
                $payload = [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $cleanTarget,
                    'type' => 'template',
                    'template' => [
                        'name' => $templateName,
                        'language' => [
                            'code' => 'id'
                        ],
                        'components' => [
                            [
                                'type' => 'body',
                                'parameters' => [
                                    [
                                        'type' => 'text',
                                        'text' => $message
                                    ]
                                ]
                            ]
                        ]
                    ]
                ];
            } else {
                // Free-form text message (requires 24h interaction window)
                $payload = [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $cleanTarget,
                    'type' => 'text',
                    'text' => [
                        'body' => $message
                    ]
                ];
            }

            $response = Http::timeout(10)
                ->withHeaders([
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json'
                ])
                ->post($url, $payload);

            if (!$response->successful()) {
                Log::error('Meta Cloud API Send Failed: ' . $response->body());
            }

            return $response->successful();
        } catch (\Exception $e) {
            Log::error('Meta Cloud API Exception: ' . $e->getMessage());
            return false;
        }
    }
}
