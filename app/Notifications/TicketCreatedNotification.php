<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class TicketCreatedNotification extends Notification implements ShouldBroadcast
{
    use Queueable;

    protected $ticket;

    public function __construct($ticket)
    {
        $this->ticket = $ticket;
    }

    /**
     * Kirim notifikasi tiket dengan mengganti notifikasi lama yang BELUM DIBACA untuk tiket yang sama milik
     * penerima itu — supaya balasan beruntun tidak memenuhi lonceng dengan baris dobel. Yang sudah dibaca
     * tetap tersimpan sebagai riwayat.
     *
     * @param  iterable<\App\Models\User>|\App\Models\User  $users
     */
    public static function sendReplacingUnread($users, $ticket): void
    {
        $users = $users instanceof \Illuminate\Database\Eloquent\Model ? collect([$users]) : collect($users);
        foreach ($users as $user) {
            $user->unreadNotifications()
                ->where('type', static::class)
                ->where('data->ticket_id', $ticket->id)
                ->delete();
        }
        \Illuminate\Support\Facades\Notification::send($users, new static($ticket));
    }

    public function via($notifiable)
    {
        return ['database', 'broadcast'];
    }

    public function toArray($notifiable)
    {
        // Check if the last reply was from the customer (user_id is null)
        $lastReply = $this->ticket->replies()->latest()->first();
        $ticketNum = $this->ticket->ticket_number ?? ('#' . $this->ticket->id);
        
        if ($lastReply && $lastReply->user_id === null && !$lastReply->is_system) {
            $msg = "💬 Balasan Baru Tiket {$ticketNum} dari pelanggan";
        } else {
            $msg = "🎫 Tiket Baru {$ticketNum}: {$this->ticket->subject}";
        }

        return [
            'ticket_id' => $this->ticket->id,
            'subject' => $this->ticket->subject,
            'message' => $msg,
            'url' => route('tickets.show', $this->ticket->id),
        ];
    }

    public function toBroadcast($notifiable)
    {
        return new BroadcastMessage([
            'id' => $this->id,
            'type' => static::class,
            'data' => $this->toArray($notifiable),
            'read_at' => null,
            'created_at' => now()->toIso8601String(),
        ]);
    }
}
