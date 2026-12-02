<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Keputusan pemilik 02/12: akun ber-role Sales hanya melihat pelanggan referalnya (sales_id), di web maupun API.
 */
class SalesDataScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $sales;
    private Customer $mine;
    private Customer $other;

    protected function setUp(): void
    {
        parent::setUp();
        Process::fake();
        Queue::fake();

        $this->sales = $this->staff('sales');
        $otherSales = $this->staff('sales');
        $this->mine = $this->customer('CUST-MINE', $this->sales);
        $this->other = $this->customer('CUST-OTHER', $otherSales);
    }

    private function staff(string $role, bool $flag = false): User
    {
        $u = User::factory()->create(['role' => $role, 'is_active' => true]);
        $u->forceFill(['is_sales' => $flag])->save();

        return $u;
    }

    private function customer(string $code, ?User $sales): Customer
    {
        return Customer::withoutGlobalScopes()->create(['customer_code' => $code, 'username' => strtolower($code),
            'name' => 'Nama ' . $code, 'phone' => '0812' . crc32($code), 'is_active' => true, 'status' => Customer::STATUS_ACTIVE,
            'sales_id' => $sales?->id]);
    }

    public function test_sales_lists_and_searches_only_own_referrals(): void
    {
        $this->actingAs($this->sales)->get(route('customers.index'))->assertOk()
            ->assertSee('Nama CUST-MINE')->assertDontSee('Nama CUST-OTHER');
        $this->actingAs($this->sales)->get(route('customers.index', ['search' => 'Nama']))->assertOk()
            ->assertDontSee('Nama CUST-OTHER');
        $this->actingAs($this->sales)->getJson(route('api.customers.lookup', ['q' => 'Nama']))->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.id', $this->mine->id);
        $this->actingAs($this->sales)->getJson(route('api.search', ['q' => 'Nama']))->assertOk()
            ->assertDontSee('CUST-OTHER');
        $this->actingAs($this->sales)->get(route('customers.map'))->assertOk()->assertDontSee('CUST-OTHER');
    }

    public function test_sales_cannot_open_or_change_other_customers(): void
    {
        $this->actingAs($this->sales)->get(route('customers.show', $this->mine))->assertOk();
        $this->actingAs($this->sales)->get(route('customers.show', $this->other))->assertNotFound();
        $this->actingAs($this->sales)->get(route('customers.edit', $this->other))->assertNotFound();
        $this->actingAs($this->sales)->put(route('customers.update', $this->other), ['phone' => '0899'])->assertNotFound();
        $this->assertNotSame('0899', $this->other->fresh()->phone);
    }

    public function test_tickets_are_limited_to_own_customers(): void
    {
        $mineTicket = Ticket::create(['customer_id' => $this->mine->id, 'type' => 'gangguan', 'status' => 'open', 'priority' => 'medium', 'subject' => 'Tiket milik', 'description' => 'x']);
        $otherTicket = Ticket::create(['customer_id' => $this->other->id, 'type' => 'gangguan', 'status' => 'open', 'priority' => 'medium', 'subject' => 'Tiket lain', 'description' => 'x']);

        $this->actingAs($this->sales)->get(route('tickets.index'))->assertOk()->assertSee('Nama CUST-MINE')->assertDontSee('Nama CUST-OTHER');
        $this->actingAs($this->sales)->get(route('tickets.show', $otherTicket))->assertNotFound();
        $this->actingAs($this->sales)->get(route('tickets.show', $mineTicket))->assertOk();

        $this->actingAs($this->sales)->post(route('tickets.store'), ['customer_id' => $this->other->id, 'type' => 'gangguan',
            'status' => 'open', 'priority' => 'medium', 'subject' => 'Coba', 'description' => 'x'])->assertSessionHasErrors('customer_id');
    }

    public function test_api_follows_the_same_scope(): void
    {
        Sanctum::actingAs($this->sales);
        $ids = collect($this->getJson('/api/v1/admin/customers')->assertOk()->json('customers'))->pluck('id');
        $this->assertTrue($ids->contains($this->mine->id));
        $this->assertFalse($ids->contains($this->other->id));
        $this->getJson('/api/v1/admin/customers/' . $this->other->id)->assertNotFound();
        $this->postJson('/api/v1/admin/tickets', ['customer_id' => $this->other->id, 'type' => 'gangguan', 'priority' => 'medium',
            'subject' => 'x', 'description' => 'x'])->assertUnprocessable();
    }

    public function test_customer_registered_by_sales_becomes_their_referral_and_is_not_activated(): void
    {
        $payload = $this->validRegistration();

        $this->actingAs($this->sales)->post(route('customers.store'), $payload + ['is_active' => '1', 'sales_id' => $this->staff('sales')->id])
            ->assertSessionHasNoErrors()->assertRedirect();

        $c = Customer::withoutGlobalScopes()->where('username', $payload['username'])->firstOrFail();
        $this->assertSame($this->sales->id, $c->sales_id);
        $this->assertSame(Customer::STATUS_WAITING_ACTIVATION, $c->status);
        $this->actingAs($this->sales)->get(route('customers.show', $c))->assertOk();
    }

    public function test_other_roles_and_sales_flagged_admins_still_see_everyone(): void
    {
        foreach ([$this->staff('admin', true), $this->staff('teknisi', true), $this->staff('cs')] as $u) {
            $this->actingAs($u)->get(route('customers.show', $this->other))->assertOk();
        }
        $this->assertSame(2, Customer::count(), 'tanpa login scope tidak berlaku (job/scheduler)');
    }

    public function test_dashboard_renders_for_sales_with_hidden_customers_data(): void
    {
        Invoice::create(['customer_id' => $this->other->id, 'invoice_number' => 'INV-X-1', 'amount' => 100000,
            'status' => 'paid', 'due_date' => today(), 'paid_at' => now()]);
        Ticket::create(['customer_id' => $this->other->id, 'type' => 'gangguan', 'status' => 'open', 'priority' => 'high', 'subject' => 'Tiket lain', 'description' => 'x']);

        $this->actingAs($this->sales)->get(route('dashboard'))->assertOk()->assertDontSee('Nama CUST-OTHER');
        $this->actingAs($this->sales)->get(route('sales.dashboard'))->assertOk();
        $this->actingAs($this->sales)->get(route('sales.customers'))->assertOk();
    }

    private function validRegistration(): array
    {
        $region = \App\Models\Region::forceCreate(['code' => '001', 'name' => 'Wilayah']);
        \App\Models\Sto::forceCreate(['code' => '001', 'name' => 'STO', 'region_id' => $region->id]);
        \App\Models\Stb::forceCreate(['code' => '001', 'name' => 'STB']);
        $pkg = \App\Models\Package::create(['name' => 'Paket 10', 'type' => 'pppoe', 'price' => 150000, 'upload_speed' => '10M', 'download_speed' => '10M', 'is_active' => true]);

        return ['customer_code' => '001001001101', 'region_code' => '001', 'sto_code' => '001', 'stb_code' => '001',
            'username' => 'baru-sales', 'password' => 'rahasia1', 'name' => 'Pelanggan Baru Sales', 'phone' => '081234567890',
            'package_id' => $pkg->id, 'billing_type' => 'postpaid', 'billing_method' => 'cycle', 'customer_type' => 'personal'];
    }
}
