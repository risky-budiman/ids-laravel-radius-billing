<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Radius\RadCheck;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin/administrator yang ditandai "juga sales" tetap memegang hak admin (aktivasi, ubah status), dan
 * pelanggan yang menunggu aktivasi dapat dibatalkan atau dihapus.
 */
class SalesFlaggedStaffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Process::fake();
        Queue::fake();
    }

    private function staff(string $role, bool $sales = false): User
    {
        $u = User::factory()->create(['role' => $role, 'is_active' => true]);
        $u->forceFill(['is_sales' => $sales])->save();

        return $u;
    }

    /** Pelanggan baru: observer menjadikannya "menunggu aktivasi" dan membuat tiket aktivasi. */
    private function waiting(string $code): Customer
    {
        $c = Customer::create(['customer_code' => $code, 'username' => strtolower($code), 'name' => 'Pelanggan ' . $code,
            'is_active' => false, 'status' => Customer::STATUS_NEW])->refresh();
        RadCheck::forceCreate(['username' => $c->username, 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'rahasia']);

        return $c;
    }

    public function test_admins_flagged_as_sales_can_open_the_activation_wizard(): void
    {
        foreach (['administrator', 'admin'] as $role) {
            $c = $this->waiting('CUST-' . $role);
            $this->actingAs($this->staff($role, true))->get(route('customers.activate', $c))->assertOk();
        }
    }

    public function test_pure_sales_still_cannot_activate(): void
    {
        $sales = $this->staff('sales');
        $c = $this->waiting('CUST-S1');
        $c->forceFill(['sales_id' => $sales->id])->save();   // referalnya sendiri: tetap ditolak aktivasi
        $this->actingAs($sales)->get(route('customers.activate', $c))->assertForbidden();
        $this->actingAs($sales)
            ->post(route('customers.bulk-action'), ['action' => 'activate', 'ids' => [$c->id]])->assertForbidden();
    }

    public function test_admin_flagged_as_sales_can_run_status_bulk_actions(): void
    {
        $c = $this->waiting('CUST-B1');
        $this->actingAs($this->staff('admin', true))
            ->post(route('customers.bulk-action'), ['action' => 'activate', 'ids' => [$c->id]])->assertRedirect();
        $this->assertSame(Customer::STATUS_ACTIVE, $c->fresh()->status);

        Sanctum::actingAs($this->staff('administrator', true));
        $c2 = $this->waiting('CUST-B2');
        $this->postJson('/api/v1/admin/customers/bulk-action', ['action' => 'activate', 'ids' => [$c2->id]])->assertOk();
        $this->assertSame(Customer::STATUS_ACTIVE, $c2->fresh()->status);
    }

    public function test_admin_cancels_a_waiting_registration(): void
    {
        $c = $this->waiting('CUST-C1');
        $ticket = Ticket::where('customer_id', $c->id)->where('type', 'aktivasi')->firstOrFail();

        $this->actingAs($this->staff('admin', true))
            ->post(route('customers.cancel-registration', $c), ['reason' => 'Di luar jangkauan ODP'])
            ->assertRedirect(route('customers.show', $c));

        $c->refresh();
        $this->assertSame(Customer::STATUS_CANCELED, $c->status);
        $this->assertNotNull($c->terminated_at);
        $this->assertSame('canceled', $ticket->fresh()->status);
        $this->assertStringContainsString('Di luar jangkauan ODP', $ticket->fresh()->resolution_notes);
        $this->assertSame(0, RadCheck::where('username', $c->username)->count(), 'akun PPPoE masih bisa login');
    }

    public function test_cancel_is_refused_for_active_customers_and_non_admins(): void
    {
        $active = Customer::create(['customer_code' => 'CUST-A1', 'username' => 'cust-a1', 'name' => 'Aktif',
            'is_active' => true, 'status' => Customer::STATUS_ACTIVE]);
        $this->actingAs($this->staff('administrator'))
            ->post(route('customers.cancel-registration', $active))->assertSessionHas('error');
        $this->assertSame(Customer::STATUS_ACTIVE, $active->fresh()->status);

        $c = $this->waiting('CUST-C2');
        $this->actingAs($this->staff('teknisi'))->post(route('customers.cancel-registration', $c))->assertForbidden();
        $this->actingAs($this->staff('sales'))
            ->post(route('customers.bulk-action'), ['action' => 'cancel', 'ids' => [$c->id]])->assertForbidden();
        $this->assertSame(Customer::STATUS_WAITING_ACTIVATION, $c->fresh()->status);
    }

    public function test_bulk_cancel_only_touches_unactivated_customers(): void
    {
        $w = $this->waiting('CUST-C3');
        $active = Customer::create(['customer_code' => 'CUST-A2', 'username' => 'cust-a2', 'name' => 'Aktif',
            'is_active' => true, 'status' => Customer::STATUS_ACTIVE]);

        $this->actingAs($this->staff('administrator'))
            ->post(route('customers.bulk-action'), ['action' => 'cancel', 'ids' => [$w->id, $active->id]])
            ->assertSessionHas('success', fn ($m) => str_starts_with($m, '1 registrasi'));

        $this->assertSame(Customer::STATUS_CANCELED, $w->fresh()->status);
        $this->assertSame(Customer::STATUS_ACTIVE, $active->fresh()->status);
    }

    public function test_waiting_customer_can_be_deleted_and_buttons_are_shown(): void
    {
        $admin = $this->staff('admin', true);
        $c = $this->waiting('CUST-D1');

        $this->actingAs($admin)->get(route('customers.show', $c))->assertOk()
            ->assertSee('Batalkan registrasi')->assertSee(route('customers.destroy', $c), false);
        $this->actingAs($admin)->get(route('customers.index'))->assertOk()
            ->assertSee('BATALKAN')->assertSee(route('customers.cancel-registration', $c), false);

        $this->actingAs($admin)->delete(route('customers.destroy', $c))->assertRedirect(route('customers.index'));
        $this->assertNull(Customer::find($c->id));
    }

    /**
     * Form bersarang di dalam form aksi massal diabaikan browser: tombol hapus/batalkan di baris pertama malah
     * mengirim form aksi massal (DELETE /customers/bulk-action). Tidak boleh ada <form> di dalam form itu.
     */
    public function test_row_actions_are_not_nested_inside_the_bulk_form(): void
    {
        $this->waiting('CUST-N1');
        Customer::create(['customer_code' => 'CUST-N2', 'username' => 'cust-n2', 'name' => 'Aktif',
            'is_active' => true, 'status' => Customer::STATUS_ACTIVE]);

        $html = $this->actingAs($this->staff('administrator'))->get(route('customers.index'))->assertOk()->getContent();

        $start = strpos($html, 'id="bulk-action-form"');
        $this->assertNotFalse($start);
        $inner = substr($html, $start, strpos($html, '</form>', $start) - $start);
        $this->assertStringNotContainsString('<form', $inner, 'form bersarang di dalam form aksi massal');
        $this->assertStringContainsString('data-row-action="' . route('customers.destroy', Customer::where('customer_code', 'CUST-N1')->first()), $inner);
        $this->assertStringContainsString('id="row-action-form"', $html);
    }
}
