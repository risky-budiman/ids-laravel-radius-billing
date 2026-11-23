<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PurchaseOrderCreatedNotification;
use App\Notifications\TicketCreatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Panel lonceng & halaman Notifikasi staf. */
class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function note(User $user, string $type, array $data, bool $read = false, ?\DateTimeInterface $at = null)
    {
        return $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => $type,
            'data' => $data,
            'read_at' => $read ? now() : null,
            'created_at' => $at ?? now(),
            'updated_at' => $at ?? now(),
        ]);
    }

    private function staff(string $role = 'administrator'): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    public function test_feed_reports_real_unread_count_and_clean_titles(): void
    {
        $user = $this->staff();
        foreach (range(1, 25) as $i) {
            $this->note($user, TicketCreatedNotification::class, ['ticket_id' => $i, 'subject' => "Internet mati {$i}",
                'message' => "🎫 Tiket Baru TT/{$i}: Internet mati {$i}", 'url' => "http://localhost/admin/tickets/{$i}"], at: now()->subMinutes($i));
        }
        $this->note($user, TicketCreatedNotification::class, ['ticket_id' => 99, 'subject' => 'Lambat',
            'message' => '💬 Balasan Baru Tiket TT/99 dari pelanggan', 'url' => 'https://other-host.test/admin/tickets/99?tab=chat']);

        $res = $this->actingAs($user)->getJson(route('api.notifications'))->assertOk();
        // Dulu jumlah dibatasi 10 karena hanya 10 notifikasi yang diambil
        $res->assertJsonPath('unread_count', 26)->assertJsonCount(15, 'items');

        $reply = $res->json('items.0');
        $this->assertSame('ticket_reply', $reply['kind']);
        $this->assertSame('Balasan pelanggan · TT/99', $reply['title']);
        $this->assertSame('Lambat', $reply['body']);
        // Tautan jadi path internal (host lain/APP_URL tidak dipakai)
        $this->assertSame('/admin/tickets/99?tab=chat', $reply['url']);
        $this->assertSame('Hari ini', $reply['day']);

        $ticket = $res->json('items.1');
        $this->assertSame('Tiket baru · TT/1', $ticket['title']);
        $this->assertSame('Internet mati 1', $ticket['body']);

        $this->getJson(route('api.notifications', ['filter' => 'unread']))->assertJsonCount(15, 'items');
    }

    public function test_kasir_sees_purchase_order_notifications(): void
    {
        $kasir = $this->staff('kasir');
        $this->note($kasir, PurchaseOrderCreatedNotification::class, ['purchase_order_id' => 1, 'subject' => 'Purchase Order Baru: PO-001',
            'message' => 'PO Baru senilai Rp 1.500.000 menunggu peninjauan Anda.', 'url' => 'http://localhost/admin/purchase-orders']);

        // Dulu kasir hanya boleh melihat tipe "Invoice" sehingga notifikasi PO miliknya tidak pernah tampil
        $this->actingAs($kasir)->getJson(route('api.notifications'))->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('items.0.kind', 'purchase_order')
            ->assertJsonPath('items.0.title', 'Purchase Order Baru: PO-001');
    }

    public function test_mark_read_open_and_delete_only_touch_own_notifications(): void
    {
        $user = $this->staff();
        $other = $this->staff();
        $a = $this->note($user, TicketCreatedNotification::class, ['message' => 'Tiket Baru TT/1: A', 'subject' => 'A', 'url' => 'http://localhost/admin/tickets/1']);
        $b = $this->note($user, TicketCreatedNotification::class, ['message' => 'Tiket Baru TT/2: B', 'subject' => 'B']);
        $foreign = $this->note($other, TicketCreatedNotification::class, ['message' => 'Tiket Baru TT/3: C', 'subject' => 'C']);

        $this->actingAs($user);
        $this->postJson(route('api.notifications.read'), ['id' => $a->id])->assertOk()->assertJsonPath('unread_count', 1);
        $this->postJson(route('api.notifications.read'), ['id' => $foreign->id])->assertOk();
        $this->assertNull($foreign->fresh()->read_at);

        // Buka: tandai dibaca + redirect ke path tujuan
        $this->get(route('notifications.open', $b->id))->assertRedirect(route('notifications.index'));
        $this->assertNotNull($b->fresh()->read_at);
        $this->get(route('notifications.open', $a->id))->assertRedirect('/admin/tickets/1');
        $this->get(route('notifications.open', $foreign->id))->assertNotFound();

        $this->deleteJson(route('notifications.destroy', $foreign->id))->assertOk();
        $this->assertNotNull($foreign->fresh());
        $this->deleteJson(route('notifications.destroy', $a->id))->assertOk();
        $this->assertNull($a->fresh());

        $c = $this->note($user, TicketCreatedNotification::class, ['message' => 'Tiket Baru TT/4: D', 'subject' => 'D']);
        $this->post(route('notifications.read'))->assertRedirect();
        $this->assertNotNull($c->fresh()->read_at);
        $this->assertNull($foreign->fresh()->read_at);

        $this->delete(route('notifications.destroy-read'))->assertRedirect()->assertSessionHas('success', '2 notifikasi yang sudah dibaca dihapus.');
        $this->assertSame(0, $user->notifications()->count());
        $this->assertSame(1, $other->notifications()->count());
    }

    public function test_page_lists_grouped_notifications_with_filter(): void
    {
        $user = $this->staff('teknisi');
        $this->note($user, TicketCreatedNotification::class, ['message' => '🎫 Tiket Baru TT/7: Kabel putus', 'subject' => 'Kabel putus'], at: now()->subDays(1));
        $this->note($user, TicketCreatedNotification::class, ['message' => '🎫 Tiket Baru TT/8: LOS merah', 'subject' => 'LOS merah'], read: true, at: now()->subDays(20));

        $this->actingAs($user)->get(route('notifications.index'))->assertOk()
            ->assertSee('Kemarin')->assertSee('Lebih lama')
            ->assertSee('Tiket baru · TT/7')->assertSee('Kabel putus')->assertDontSee('🎫');

        $this->get(route('notifications.index', ['filter' => 'unread']))->assertOk()
            ->assertSee('Tiket baru · TT/7')->assertDontSee('Tiket baru · TT/8');

        // Panel lonceng di navbar menautkan ke halaman ini
        $this->get(route('dashboard'))->assertOk()->assertSee(route('notifications.index'), false)->assertSee('notificationBell(', false);
    }

    public function test_customer_replies_replace_unread_ticket_notification_instead_of_stacking(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $tech = $this->staff('teknisi');
        $customer = \App\Models\Customer::factory()->create(['phone' => null]);
        $ticket = \App\Models\Ticket::create(['customer_id' => $customer->id, 'type' => 'gangguan', 'status' => 'open',
            'priority' => 'medium', 'subject' => 'Internet mati', 'description' => 'LOS merah', 'assigned_to' => $tech->id]);
        $tech->notifications()->delete();   // notifikasi tiket baru tidak relevan di sini

        foreach (['Halo?', 'Masih mati', 'Tolong cepat'] as $msg) {
            \App\Models\TicketReply::create(['ticket_id' => $ticket->id, 'user_id' => null, 'message' => $msg]);
        }

        // Dulu 3 baris "Balasan pelanggan" untuk tiket yang sama; kini 1 (yang terbaru)
        $this->assertSame(1, $tech->unreadNotifications()->count());

        // Yang sudah dibaca tetap tersimpan sebagai riwayat
        $tech->unreadNotifications()->update(['read_at' => now()]);
        \App\Models\TicketReply::create(['ticket_id' => $ticket->id, 'user_id' => null, 'message' => 'Halo lagi']);
        $this->assertSame(2, $tech->notifications()->count());
        $this->assertSame(1, $tech->unreadNotifications()->count());
    }
}
