<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/** Notifikasi kepegawaian di lonceng (pengajuan baru untuk HR, keputusan untuk pemohon, slip gaji terbit). */
class HrNotification extends Notification
{
    use Queueable;

    public function __construct(private string $subject, private string $message, private string $url)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return ['subject' => $this->subject, 'message' => $this->message, 'url' => $this->url];
    }
}
