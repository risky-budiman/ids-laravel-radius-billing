<?php

namespace Tests\Feature;

use App\Models\RolePermission;
use App\Models\User;
use App\Support\RouteAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Hak akses API admin (aplikasi staf) = hak akses halaman web yang setara (admin.can → RouteAccess),
 * termasuk hak role baru dan pengecualian "Hak Akses per Role". Login/profil mengirim daftar izin untuk menu aplikasi.
 */
class AdminApiWebAccessTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role, array $extra = []): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'password' => 'rahasia-123'] + $extra);
    }

    protected function tearDown(): void
    {
        RouteAccess::flush();
        parent::tearDown();
    }

    public function test_api_follows_web_role_rules(): void
    {
        // CS: web membuka daftar tagihan & online user, tidak membuka pembayaran / NOC
        Sanctum::actingAs($this->staff('cs'));
        $this->getJson('/api/v1/admin/invoices')->assertOk();
        $this->getJson('/api/v1/admin/online-users')->assertOk();
        $this->postJson('/api/v1/admin/invoices/1/pay')->assertForbidden();
        $this->getJson('/api/v1/admin/noc')->assertForbidden();

        // Admin: NOC di web khusus administrator & teknisi
        Sanctum::actingAs($this->staff('admin'));
        $this->getJson('/api/v1/admin/noc')->assertForbidden();

        // Supervisor mewarisi teknisi
        Sanctum::actingAs($this->staff('supervisor'));
        $this->getJson('/api/v1/admin/inventory')->assertOk();
        $this->getJson('/api/v1/admin/tickets')->assertOk();

        // Finance: akuntansi & kas lewat GRANTS, bukan pelanggan
        Sanctum::actingAs($this->staff('finance'));
        $this->getJson('/api/v1/admin/accounting/journals')->assertOk();
        $this->getJson('/api/v1/admin/finance/accounts')->assertOk();
        $this->getJson('/api/v1/admin/customers')->assertForbidden();

        // Manajemen: hanya lihat
        Sanctum::actingAs($this->staff('manajemen'));
        $this->getJson('/api/v1/admin/customers')->assertOk();
        $this->getJson('/api/v1/admin/accounting/profit-loss')->assertOk();
        $this->postJson('/api/v1/admin/customers', [])->assertForbidden();
        $this->postJson('/api/v1/admin/accounting/closing/process', [])->assertForbidden();

        // Mitra tidak punya akses data pelanggan
        Sanctum::actingAs($this->staff('mitra'));
        $this->getJson('/api/v1/admin/customers')->assertForbidden();
        $this->getJson('/api/v1/admin/dashboard')->assertOk();
    }

    public function test_api_follows_role_permission_overrides(): void
    {
        $kasir = $this->staff('kasir');
        Sanctum::actingAs($kasir);
        $this->getJson('/api/v1/admin/customers')->assertForbidden();

        // Administrator membuka "Pelanggan" untuk kasir di Hak Akses per Role → aplikasi ikut
        RolePermission::create(['role' => 'kasir', 'route' => 'customers.index', 'allowed' => true]);
        RouteAccess::flush();
        $this->getJson('/api/v1/admin/customers')->assertOk();

        // ... dan menutup Tagihan untuk kasir
        RolePermission::create(['role' => 'kasir', 'route' => 'invoices.index', 'allowed' => false]);
        RouteAccess::flush();
        $this->getJson('/api/v1/admin/invoices')->assertForbidden();

        $perms = $this->getJson('/api/v1/admin/profile')->assertOk()->json('permissions');
        $this->assertContains('customers.index', $perms);
        $this->assertNotContains('invoices.index', $perms);
    }

    public function test_login_and_profile_send_permissions(): void
    {
        $teknisi = $this->staff('teknisi');
        $perms = $this->postJson('/api/v1/admin/login', ['email' => $teknisi->email, 'password' => 'rahasia-123'])
            ->assertOk()->json('permissions');
        $this->assertContains('noc.index', $perms);
        $this->assertContains('customers.activate', $perms);
        $this->assertNotContains('invoices.index', $perms);
        $this->assertNotContains('users.index', $perms);

        // Staf "juga sales" mendapat menu sales (pelanggan, tiket)
        $kasirSales = $this->staff('kasir', ['is_sales' => true]);
        Sanctum::actingAs($kasirSales);
        $perms = $this->getJson('/api/v1/admin/profile')->json('permissions');
        $this->assertContains('customers.index', $perms);
        $this->assertContains('invoices.index', $perms);

        Sanctum::actingAs($this->staff('administrator'));
        $this->assertContains('users.index', $this->getJson('/api/v1/admin/profile')->json('permissions'));
    }
}
