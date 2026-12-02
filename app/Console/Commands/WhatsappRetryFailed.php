<?php

namespace App\Console\Commands;

use App\Models\WhatsappLog;
use App\Services\WhatsAppService;
use Illuminate\Console\Command;

/**
 * Kirim ulang otomatis pesan WhatsApp yang gagal dan sudah waktunya dicoba lagi (next_retry_at). Jadwal percobaan
 * diatur WhatsAppService::markFailed (10 menit, 30 menit, 2 jam; maks. whatsapp_auto_retry_max kali, hanya pesan
 * yang umurnya < whatsapp_auto_retry_hours jam). Dijalankan scheduler tiap 10 menit.
 */
class WhatsappRetryFailed extends Command
{
    protected $signature = 'whatsapp:retry-failed {--limit=30 : Maksimal pesan per putaran} {--no-delay : Tanpa jeda anti-ban antar pesan}';

    protected $description = 'Kirim ulang otomatis pesan WhatsApp yang gagal';

    public function handle(WhatsAppService $wa): int
    {
        if ((string) get_setting('whatsapp_auto_retry', '1') === '0') {
            $this->info('Kirim ulang otomatis dimatikan (Integrasi > WhatsApp).');

            return self::SUCCESS;
        }

        $logs = WhatsappLog::where('status', 'failed')->whereNotNull('next_retry_at')->where('next_retry_at', '<=', now())
            ->orderBy('next_retry_at')->limit(max(1, (int) $this->option('limit')))->get();

        $sent = 0;
        foreach ($logs as $i => $log) {
            // Ambil alih baris ini dulu: putaran lain / tombol "Kirim ulang" tidak mengirim pesan yang sama dua kali
            $claimed = WhatsappLog::whereKey($log->id)->where('status', 'failed')->whereNotNull('next_retry_at')
                ->update(['status' => 'pending', 'next_retry_at' => null]);
            if (! $claimed) {
                continue;
            }
            if ($i > 0 && ! $this->option('no-delay') && ($delay = WhatsAppService::getRandomDelay()) > 0) {
                sleep($delay);
            }
            if ($wa->sendMessage($log->target_phone, $log->message, $log->id)) {
                $sent++;
            }
        }

        $this->info("Dicoba ulang: {$logs->count()} · terkirim: {$sent}");

        return self::SUCCESS;
    }
}
