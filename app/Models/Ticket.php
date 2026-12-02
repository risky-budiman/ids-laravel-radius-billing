<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\LogsActivity;
use App\Jobs\SendTicketToWhatsAppGroupJob;

class Ticket extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'ticket_number',
        'customer_id',
        'type',
        'status',
        'priority',
        'subject',
        'description',
        'attachment',
        'resolution_notes',
        'assigned_to',
        'due_date',
    ];

    protected $casts = [
        'due_date' => 'date',
        'resolved_at' => 'datetime',
    ];

    /** Status yang berarti pekerjaan tiket sudah selesai. */
    public const DONE_STATUSES = ['resolved', 'closed'];

    /** True saat banyak tiket diubah sekaligus (gangguan massal pulih): ringkasan ke grup WA tidak dikirim per tiket. */
    public static bool $quietGroupNotify = false;

    /** Gangguan massal tempat tiket ini tertaut (tiket induk atau tiket pelanggan terdampak). */
    public function incident()
    {
        return $this->belongsTo(NetworkIncident::class, 'incident_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function replies()
    {
        return $this->hasMany(TicketReply::class);
    }

    /**
     * Check if the ticket has exceeded the SLA (24 hours for open tickets)
     */
    public function isOverdue()
    {
        return in_array($this->status, ['open', 'in_progress']) && $this->created_at->diffInHours(now()) >= 24;
    }

    /**
     * Send push notification via Expo Push API
     */
    public static function sendExpoPushNotification($toToken, $title, $body, $data = [])
    {
        if (!$toToken) return;

        try {
            \Illuminate\Support\Facades\Http::timeout(10)->post('https://exp.host/--/api/v2/push/send', [
                'to' => $toToken,
                'title' => $title,
                'body' => $body,
                'sound' => 'default',
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Expo Push Notification Failed: ' . $e->getMessage());
        }
    }

    // Auto-generate ticket number and handle notifications
    protected static function boot()
    {
        parent::boot();

        // Sales hanya melihat tiket pelanggan referalnya (relasi customer ikut SalesCustomerScope)
        static::addGlobalScope('sales_customers', function (\Illuminate\Database\Eloquent\Builder $q) {
            if (Scopes\SalesCustomerScope::salesUser()) {
                $q->whereHas('customer');
            }
        });

        static::creating(function ($ticket) {
            if (empty($ticket->ticket_number)) {
                $type = $ticket->type ?? 'gangguan';
                $prefixKey = 'ticket_prefix_' . $type;
                
                $fallbacks = [
                    'gangguan' => 'TT',
                    'aktivasi' => 'AO',
                    'dismantle' => 'DO',
                    'relokasi' => 'RL',
                    'maintenance' => 'MT'
                ];
                
                $prefix = get_setting($prefixKey, $fallbacks[$type] ?? 'TKT');
                $count = static::whereDate('created_at', now()->toDateString())->count();
                $ticket->ticket_number = $prefix . '/' . now()->format('Ymd') . '/' . str_pad($count + 1, 4, '0', STR_PAD_LEFT);
            }
        });

        // Catat waktu selesai untuk rekap kinerja tim. RESOLVED -> CLOSED tidak mengubahnya;
        // tiket yang dibuka ulang / dibatalkan dikosongkan lagi.
        static::saving(function ($ticket) {
            if (! $ticket->isDirty('status') && $ticket->exists) {
                return;
            }
            $done = in_array($ticket->status, self::DONE_STATUSES, true);
            $wasDone = $ticket->exists && in_array($ticket->getOriginal('status'), self::DONE_STATUSES, true);

            if ($done && (! $wasDone || ! $ticket->resolved_at)) {
                $ticket->resolved_at = now();
            } elseif (! $done) {
                $ticket->resolved_at = null;
                // Dibuka ulang: peringatan SLA/belum diambil boleh dikirim lagi
                if ($wasDone) {
                    $ticket->sla_alerted_at = null;
                    $ticket->unclaimed_alerted_at = null;
                }
            }

            // Tiket yang diselesaikan tanpa petugas dicatat atas nama staf yang menyelesaikannya,
            // agar rekap kinerja tim tidak berisi "Belum ditugaskan". Penutupan otomatis sistem
            // (tanpa login) dan pelanggan tidak dihitung.
            if ($done && ! $ticket->assigned_to) {
                $user = auth('web')->user() ?? auth('sanctum')->user();
                if ($user instanceof User && $user->role !== User::ROLE_CUSTOMER) {
                    $ticket->assigned_to = $user->id;
                }
            }
        });

        static::created(function ($ticket) {
            // Tiket gangguan pelanggan yang terdampak gangguan massal terbuka: tautkan ke tiket induknya
            if ($ticket->type === 'gangguan' && $ticket->customer_id && ! $ticket->incident_id) {
                try {
                    if ($incident = \App\Services\Network\IncidentService::openIncidentFor((int) $ticket->customer_id)) {
                        app(\App\Services\Network\IncidentService::class)->attachTicket($ticket, $incident);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Tautkan tiket ke gangguan massal gagal: ' . $e->getMessage());
                }
            }

            SendTicketToWhatsAppGroupJob::dispatch($ticket, 'created');

            // Broadcast realtime event
            try {
                event(new \App\Events\TicketCreated($ticket));

                // Notify all staff/admins
                $staff = \App\Models\User::whereIn('role', [
                    \App\Models\User::ROLE_ADMINISTRATOR,
                    \App\Models\User::ROLE_ADMIN,
                    \App\Models\User::ROLE_TEKNISI,
                    \App\Models\User::ROLE_SUPERVISOR,
                ])->where('is_active', true)->get();
                \Illuminate\Support\Facades\Notification::send($staff, new \App\Notifications\TicketCreatedNotification($ticket));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Failed to broadcast or notify on ticket creation: ' . $e->getMessage());
            }
        });

        static::updated(function ($ticket) {
            if ($ticket->wasChanged(['status', 'assigned_to', 'resolution_notes']) && ! self::$quietGroupNotify) {
                SendTicketToWhatsAppGroupJob::dispatch($ticket, 'updated');
            }

            // Broadcast realtime ticket update event
            if ($ticket->wasChanged(['status', 'assigned_to', 'resolution_notes', 'priority', 'subject'])) {
                try {
                    event(new \App\Events\TicketUpdated($ticket));
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Failed to broadcast ticket update: ' . $e->getMessage());
                }
            }

            if ($ticket->wasChanged('status')) {
                $oldStatus = $ticket->getOriginal('status');
                $newStatus = $ticket->status;
                
                $ticket->replies()->create([
                    'message' => "⚙️ Status tiket diperbarui dari '" . strtoupper($oldStatus) . "' menjadi '" . strtoupper($newStatus) . "'.",
                    'is_system' => true,
                ]);

                $customer = $ticket->customer;
                if ($customer) {
                    if ($customer->phone) {
                        $status = strtoupper($ticket->status);
                        $cleanMsg = "Halo *{$customer->name}*,\n\nStatus tiket gangguan Anda *#{$ticket->ticket_number}* telah diperbarui menjadi *[{$status}]*.\n\nSilakan cek aplikasi mobile untuk informasi lebih lanjut.";
                        \App\Jobs\SendCustomWhatsappMessageJob::dispatch($customer->phone, $cleanMsg);
                    }
                    if ($customer->expo_push_token) {
                        self::sendExpoPushNotification(
                            $customer->expo_push_token,
                            "Status Tiket Diperbarui",
                            "Status tiket #" . $ticket->ticket_number . " Anda diubah menjadi [" . strtoupper($ticket->status) . "].",
                            ['ticket_id' => $ticket->id]
                        );
                    }
                }
            }

            if ($ticket->wasChanged('assigned_to')) {
                $newAssignee = $ticket->assignee;
                $assigneeName = $newAssignee ? $newAssignee->name : 'Belum Ditugaskan / Dilepas';
                
                $ticket->replies()->create([
                    'message' => "👤 Tiket ditugaskan kepada: " . $assigneeName,
                    'is_system' => true,
                ]);

                $customer = $ticket->customer;
                if ($customer && $customer->expo_push_token) {
                    self::sendExpoPushNotification(
                        $customer->expo_push_token,
                        "Petugas Ditugaskan",
                        "Tiket #" . $ticket->ticket_number . " Anda sekarang ditangani oleh: " . ($newAssignee ? $newAssignee->name : 'staf pendukung') . ".",
                        ['ticket_id' => $ticket->id]
                    );
                }
            }

            if ($ticket->wasChanged('resolution_notes') && $ticket->resolution_notes) {
                $ticket->replies()->create([
                    'message' => "🔧 Catatan Solusi: " . $ticket->resolution_notes,
                    'is_system' => true,
                ]);
            }
        });
    }
}
