<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Support\RouteAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Role baru (keputusan pemilik 02/12): Finance / Akuntan, Manajemen (lihat saja), Supervisor Teknisi / NOC.
 */
class NewStaffRolesTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Process::fake();
        Queue::fake();
        $this->customer = Customer::create(['customer_code' => 'CUST-R1', 'username' => 'cust-r1', 'name' => 'Pelanggan Role',
            'is_active' => true, 'status' => Customer::STATUS_ACTIVE]);
        $this->invoice = Invoice::create(['customer_id' => $this->customer->id, 'invoice_number' => 'INV-R-1', 'amount' => 150000,
            'status' => 'unpaid', 'due_date' => today()]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    private function assertCan(User $u, array $routes): void
    {
        foreach ($routes as $r) {
            $this->assertTrue(RouteAccess::allows($u, $r), "{$u->role} seharusnya boleh {$r}");
        }
    }

    private function assertCannot(User $u, array $routes): void
    {
        foreach ($routes as $r) {
            $this->assertFalse(RouteAccess::allows($u, $r), "{$u->role} seharusnya TIDAK boleh {$r}");
        }
    }

    public function test_finance_handles_accounting_without_customers_or_receiving_payments(): void
    {
        $f = $this->staff('finance');
        $this->assertCan($f, ['dashboard', 'accounting.journals.index', 'accounting.journals.store', 'accounting.closing.process',
            'accounting.reports.profit-loss', 'bank-accounts.index', 'bank-transactions.expense', 'bank-reconciliation.index',
            'gateways.index', 'receivables.index', 'kpi.index', 'fixed-assets.depreciation.run', 'sales-commissions.index',
            'invoices.index', 'invoices.show', 'invoices.write-off', 'my-attendance.index', 'profile.update']);
        $this->assertCannot($f, ['invoices.pay', 'invoices.create', 'invoices.bulk-mark-paid', 'customers.index', 'customers.edit',
            'accounting.coa.store', 'settings.index', 'users.index', 'olts.index', 'tickets.index']);

        $this->actingAs($f)->get(route('accounting.reports.profit-loss'))->assertOk();
        $this->actingAs($f)->get(route('invoices.show', $this->invoice))->assertOk();
        $this->actingAs($f)->get(route('customers.show', $this->customer))->assertForbidden();
        $this->actingAs($f)->get(route('dashboard'))->assertOk()->assertSee('Laba Rugi Bulan Ini')->assertSee('Rekonsiliasi Bank');
    }

    public function test_manajemen_only_views(): void
    {
        $m = $this->staff('manajemen');
        $this->assertCan($m, ['dashboard', 'kpi.index', 'accounting.reports.profit-loss', 'accounting.reports.balance-sheet',
            'receivables.index', 'tickets.recap', 'customers.index', 'customers.show', 'invoices.index', 'profile.update', 'two-factor.enable']);
        $this->assertCannot($m, ['accounting.journals.store', 'accounting.journals.create', 'accounting.closing.process',
            'accounting.reports.cash-flow.settings', 'bank-transactions.expense', 'invoices.create', 'invoices.write-off',
            'customers.edit', 'customers.update', 'customers.create', 'tickets.create', 'tickets.update', 'settings.index', 'users.index']);

        $this->actingAs($m)->get(route('kpi.index'))->assertOk();
        $this->actingAs($m)->get(route('customers.show', $this->customer))->assertOk();
        $this->actingAs($m)->post(route('invoices.write-off', $this->invoice), ['reason' => 'x'])->assertForbidden();
        $this->assertSame('unpaid', $this->invoice->fresh()->status);
        $this->actingAs($m)->get(route('dashboard'))->assertOk()->assertSee('Laba Rugi Bulan Ini');
    }

    public function test_supervisor_inherits_teknisi_and_sees_ticket_recap(): void
    {
        $s = $this->staff('supervisor');
        $this->assertTrue($s->isTeknisi());
        $this->assertCan($s, ['olts.index', 'noc.index', 'customers.activate', 'tickets.index', 'tickets.update', 'tickets.recap',
            'inventory.index', 'online-users.kick']);
        $this->assertCannot($s, ['olts.create', 'accounting.journals.index', 'users.index', 'settings.index', 'customers.destroy']);
        $this->assertCannot($this->staff('teknisi'), ['tickets.recap']);

        $this->actingAs($s)->get(route('tickets.recap'))->assertOk();
        $this->actingAs($s)->get(route('dashboard'))->assertOk()->assertSee('Rekap Tiket')->assertDontSee('Laba Rugi Bulan Ini');
    }

    public function test_new_roles_use_the_staff_app_and_are_employees(): void
    {
        Sanctum::actingAs($this->staff('supervisor'));
        $this->getJson('/api/v1/admin/customers/' . $this->customer->id . '/activation')->assertOk();

        Sanctum::actingAs($this->staff('finance'));
        $this->getJson('/api/v1/admin/finance/accounts')->assertOk();
        $this->getJson('/api/v1/admin/customers')->assertForbidden();

        foreach (['finance', 'manajemen', 'supervisor'] as $role) {
            $this->assertTrue($this->staff($role)->isEmployeeRole(), $role);
        }
    }

    public function test_administrator_creates_accounts_and_sees_roles_in_access_matrix(): void
    {
        $admin = $this->staff('administrator');
        foreach (['finance' => 'Finance / Akuntan', 'manajemen' => 'Manajemen (lihat saja)', 'supervisor' => 'Supervisor Teknisi / NOC'] as $role => $label) {
            $this->actingAs($admin)->post(route('users.store'), ['name' => "Staf {$role}", 'email' => "{$role}@isp.test",
                'password' => 'rahasia123', 'password_confirmation' => 'rahasia123', 'role' => $role])->assertSessionHasNoErrors();
            $this->assertSame($role, User::where('email', "{$role}@isp.test")->value('role'));
            $this->actingAs($admin)->get(route('access.matrix'))->assertOk()->assertSee($label);
        }
    }
}
