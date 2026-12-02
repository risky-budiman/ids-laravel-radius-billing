<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Radius\Nas;
use App\Models\Radius\RadAcct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Keputusan pemilik 02/12: CS boleh mendaftarkan pelanggan baru, reset FUP / putus sesi, dan memakai aplikasi staf
 * untuk pelanggan & tiket. Yang lain (aksi massal status, tutup paksa sesi, aktivasi) tetap ditolak.
 */
class CsExtraAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $cs;

    protected function setUp(): void
    {
        parent::setUp();
        Process::fake();
        Queue::fake();
        $this->cs = User::factory()->create(['role' => 'cs', 'is_active' => true]);
    }

    private function customer(array $attrs = []): Customer
    {
        return Customer::create(array_merge(['customer_code' => 'CUST-CS1', 'username' => 'cust-cs1', 'name' => 'Pelanggan CS',
            'is_active' => true, 'status' => Customer::STATUS_ACTIVE, 'current_month_usage_gb' => 120], $attrs));
    }

    private function registration(): array
    {
        $region = \App\Models\Region::forceCreate(['code' => '001', 'name' => 'Wilayah']);
        \App\Models\Sto::forceCreate(['code' => '001', 'name' => 'STO', 'region_id' => $region->id]);
        \App\Models\Stb::forceCreate(['code' => '001', 'name' => 'STB']);
        $pkg = \App\Models\Package::create(['name' => 'Paket 10', 'type' => 'pppoe', 'price' => 150000, 'upload_speed' => '10M', 'download_speed' => '10M', 'is_active' => true]);

        return ['customer_code' => '001001001102', 'region_code' => '001', 'sto_code' => '001', 'stb_code' => '001',
            'username' => 'baru-cs', 'password' => 'rahasia1', 'name' => 'Pelanggan Baru CS', 'phone' => '081234567891',
            'package_id' => $pkg->id, 'billing_type' => 'postpaid', 'billing_method' => 'cycle', 'customer_type' => 'personal'];
    }

    public function test_cs_registers_a_customer_who_waits_for_activation(): void
    {
        $this->actingAs($this->cs)->get(route('customers.create'))->assertOk();
        $this->actingAs($this->cs)->get(route('customers.index'))->assertOk()->assertSee(route('customers.create'), false);

        $this->actingAs($this->cs)->post(route('customers.store'), $this->registration() + ['is_active' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(Customer::STATUS_WAITING_ACTIVATION, Customer::where('username', 'baru-cs')->value('status'));
    }

    public function test_cs_resets_fup_but_cannot_edit_or_bulk_change_status(): void
    {
        \App\Models\Setting::updateOrCreate(['key' => 'enable_fup_module'], ['value' => '1']);
        \Illuminate\Support\Facades\Cache::forget('app_settings');
        $pkg = \App\Models\Package::create(['name' => 'FUP', 'type' => 'pppoe', 'price' => 1, 'upload_speed' => '1M', 'download_speed' => '1M',
            'is_active' => true, 'enable_fup' => true, 'fup_limit_gb' => 100]);
        $c = $this->customer(['package_id' => $pkg->id]);
        $this->actingAs($this->cs)->get(route('customers.show', $c))->assertOk()->assertSee(route('customers.reset-fup', $c), false);
        $this->actingAs($this->cs)->post(route('customers.reset-fup', $c))->assertRedirect();
        $this->assertEquals(0, (float) $c->fresh()->current_month_usage_gb);

        $this->actingAs($this->cs)->get(route('customers.edit', $c))->assertForbidden();
        $this->actingAs($this->cs)->post(route('customers.bulk-action'), ['action' => 'suspend', 'ids' => [$c->id]])->assertForbidden();
        $this->actingAs($this->cs)->get(route('customers.activate', $c))->assertForbidden();
    }

    public function test_cs_disconnects_a_session_but_cannot_force_close(): void
    {
        Nas::forceCreate(['nasname' => '10.0.0.1', 'shortname' => 'nas-a', 'secret' => 'sec-a']);
        $s = RadAcct::forceCreate(['acctsessionid' => 's1', 'acctuniqueid' => md5('s1'), 'username' => 'cust-cs1',
            'nasipaddress' => '10.0.0.1', 'acctstarttime' => now()->subHour(), 'acctstoptime' => null]);

        $this->actingAs($this->cs)->get(route('online-users.index'))->assertOk()->assertSee('Disconnect')->assertDontSee('Tutup Paksa');
        $this->actingAs($this->cs)->post(route('online-users.kick', $s->radacctid))->assertRedirect();
        $this->actingAs($this->cs)->post(route('online-users.kick', $s->radacctid), ['force' => 1])->assertForbidden();
        $this->assertNull($s->fresh()->acctstoptime, 'tutup paksa oleh CS tidak boleh mengubah sesi');
    }

    public function test_cs_uses_the_staff_app_for_customers_and_tickets(): void
    {
        $c = $this->customer();
        Sanctum::actingAs($this->cs);

        $this->getJson('/api/v1/admin/customers')->assertOk();
        $this->getJson('/api/v1/admin/customers/' . $c->id)->assertOk();
        $this->postJson('/api/v1/admin/customers/' . $c->id . '/reset-fup')->assertOk();
        $this->getJson('/api/v1/admin/tickets')->assertOk();
        $this->postJson('/api/v1/admin/tickets', ['customer_id' => $c->id, 'type' => 'gangguan', 'priority' => 'medium',
            'subject' => 'Lambat', 'description' => 'Keluhan'])->assertSuccessful();

        $this->postJson('/api/v1/admin/customers/bulk-action', ['action' => 'suspend', 'ids' => [$c->id]])->assertForbidden();
        $this->postJson('/api/v1/admin/customers/' . $c->id . '/activate', [])->assertForbidden();
    }

    public function test_api_fup_reset_is_refused_for_sales(): void
    {
        $c = $this->customer();
        Sanctum::actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]));
        $c->forceFill(['sales_id' => auth()->id()])->save();

        $this->postJson('/api/v1/admin/customers/' . $c->id . '/reset-fup')->assertForbidden();
    }
}
