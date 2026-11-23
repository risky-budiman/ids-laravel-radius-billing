<?php

namespace App\Support;

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Bentuk tampilan satu notifikasi database: jenis, ikon, warna, judul & isi yang rapi (tanpa emoji di awal),
 * tautan dan waktu relatif. Dipakai panel lonceng (JSON) dan halaman Notifikasi.
 */
class NotificationPresenter
{
    /** @return array{id: string, kind: string, icon: string, tone: string, title: string, body: ?string, url: ?string, read: bool, created_at: ?string, time: string, day: string} */
    public static function present(DatabaseNotification $n): array
    {
        $data = (array) $n->data;
        $message = self::clean((string) ($data['message'] ?? ''));
        $subject = self::clean((string) ($data['subject'] ?? ''));

        [$kind, $icon, $tone, $title, $body] = match (true) {
            str_contains($n->type, 'TicketCreated') && preg_match('/^Balasan Baru Tiket (\S+)/u', $message, $m) === 1
                => ['ticket_reply', 'chat', 'sky', "Balasan pelanggan · {$m[1]}", $subject ?: null],
            str_contains($n->type, 'TicketCreated')
                => ['ticket', 'ticket', 'rose', preg_match('/^Tiket Baru (\S+?):/u', $message, $m) === 1 ? "Tiket baru · {$m[1]}" : 'Tiket baru', $subject ?: $message],
            str_contains($n->type, 'PurchaseOrder')
                => ['purchase_order', 'receipt', 'amber', $subject ?: 'Purchase Order baru', $message ?: null],
            default => ['general', 'bell', 'primary', $subject ?: Str::limit($message, 80) ?: 'Notifikasi', $subject ? ($message ?: null) : null],
        };

        $created = $n->created_at ? Carbon::parse($n->created_at)->locale('id') : null;

        return [
            'id' => (string) $n->id,
            'kind' => $kind,
            'icon' => $icon,
            'tone' => $tone,
            'title' => $title,
            'body' => $body,
            'url' => self::safeUrl($data['url'] ?? null),
            'read' => $n->read_at !== null,
            'created_at' => $created?->toIso8601String(),
            'time' => $created ? ($created->gt(now()->subMinute()) ? 'baru saja' : $created->diffForHumans()) : '',
            'day' => $created ? self::dayLabel($created) : '',
        ];
    }

    /** Buang emoji/simbol penanda di awal pesan lama (🎫, 💬). */
    private static function clean(string $text): string
    {
        return trim(preg_replace('/^[^\p{L}\p{N}]+/u', '', trim($text)) ?? $text);
    }

    /**
     * Tautan selalu dijadikan path internal (path + query + fragmen). Notifikasi yang dibuat dari antrean/CLI
     * menyimpan host APP_URL yang bisa beda dari host yang dibuka staf; path saja tetap benar & tidak bisa
     * mengarah ke situs luar.
     */
    private static function safeUrl(mixed $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }
        $parts = parse_url(trim($url));
        if ($parts === false || (isset($parts['scheme']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true))) {
            return null;
        }
        $path = '/' . ltrim($parts['path'] ?? '/', '/');

        return $path . (isset($parts['query']) ? "?{$parts['query']}" : '') . (isset($parts['fragment']) ? "#{$parts['fragment']}" : '');
    }

    private static function dayLabel(Carbon $d): string
    {
        return match (true) {
            $d->isToday() => 'Hari ini',
            $d->isYesterday() => 'Kemarin',
            $d->gt(now()->subDays(7)) => '7 hari terakhir',
            default => 'Lebih lama',
        };
    }
}
