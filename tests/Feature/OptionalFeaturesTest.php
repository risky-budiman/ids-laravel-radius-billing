<?php

namespace Tests\Feature;

use App\Jobs\GenerateCustomerInvoice;
use App\Models\BankTransaction;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\Package;
use App\Models\Radius\RadAcct;
use App\Models\Radius\RadCheck;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\LateFeeService;
use App\Services\OptionalFeatures;
use App\Services\RadiusSessionLock;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Fitur opsional (Pengaturan › Fitur Opsional): bawaan nonaktif, aktif sesuai sakelar. */
class OptionalFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-24 09:00:00');
        // Jurnal otomatis tanpa login memakai created_by = 1
        User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $this->package = Package::create(['name' => 'Home 20', 'price' => 100000, 'speed_limit_down' => 20, 'speed_limit_up' => 20]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customer(array $attrs = []): Customer
    {
        return Customer::factory()->create(array_merge([
            'package_id' => $this->package->id, 'phone' => null,
            'status' => Customer::STATUS_ACTIVE, 'is_active' => true,
            'billing_type' => 'postpaid', 'billing_method' => 'cycle', 'billing_due_day' => 20,
        ], $attrs));
    }

    private function invoice(Customer $c, array $attrs = []): Invoice
    {
        return Invoice::create(array_merge([
            'customer_id' => $c->id, 'amount' => 100000, 'subtotal' => 100000, 'status' => 'unpaid',
            'due_date' => now()->subDays(5), 'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $attrs));
    }

    private function assertJournalBalanced(string $reference): Journal
    {
        $j = Journal::where('reference', $reference)->with('items')->firstOrFail();
        $this->assertEqualsWithDelta((float) $j->items->sum('debit'), (float) $j->items->sum('credit'), 0.001, "Jurnal {$reference} tidak seimbang");

        return $j;
    }

    private function generate(Customer $c): void
    {
        (new GenerateCustomerInvoice($c->fresh()))->handle(app(WhatsAppService::class));
    }

    public function test_everything_is_off_by_default(): void
    {
        foreach (OptionalFeatures::FEATURES as $f) {
            $this->assertFalse(OptionalFeatures::enabled($f));
        }
        $c = $this->customer();
        $inv = $this->invoice($c, ['due_date' => now()->subDays(30)]);

        $this->artisan('app:process-billing')->assertSuccessful();
        $this->assertSame(0.0, (float) $inv->fresh()->late_fee);
        $this->assertFalse(app(RadiusSessionLock::class)->lockAfterKick($c->username));
        $this->assertSame(0, RadCheck::where('attribute', 'Auth-Type')->count());
    }

    public function test_late_fee_applies_once_only_to_new_due_dates_and_is_journaled(): void
    {
        $c = $this->customer();
        OptionalFeatures::setEnabled(OptionalFeatures::LATE_FEE, true);
        OptionalFeatures::set('late_fee_type', 'flat');
        OptionalFeatures::set('late_fee_value', '10000');
        OptionalFeatures::set('late_fee_after_days', '2');
        OptionalFeatures::set('late_fee_since', now()->subDays(10)->toDateString());

        $due = $this->invoice($c, ['due_date' => now()->subDays(3), 'payment_url' => 'https://pay.test/x', 'payment_method' => 'midtrans']);
        $notYet = $this->invoice($c, ['due_date' => now()->subDays(1)]);
        $old = $this->invoice($c, ['due_date' => now()->subDays(40)]);   // sebelum fitur aktif
        app(\App\Services\AccountingService::class)->recordInvoiceGenerated($due);

        $this->assertSame(1, app(LateFeeService::class)->apply());
        $this->assertSame(0, app(LateFeeService::class)->apply());   // sekali saja

        $due->refresh();
        $this->assertSame(10000.0, (float) $due->late_fee);
        $this->assertSame(110000.0, (float) $due->amount);
        $this->assertNull($due->payment_url);
        $this->assertSame(0.0, (float) $notYet->fresh()->late_fee);
        $this->assertSame(0.0, (float) $old->fresh()->late_fee);
        $this->assertJournalBalanced('FEE-' . $due->invoice_number);

        // Dibayar: denda diakui sebagai 4104
        app(InvoiceService::class)->markAsPaid($due);
        $rev = $this->assertJournalBalanced('REV-' . $due->invoice_number);
        $feeAcc = \App\Models\ChartOfAccount::where('code', '4104')->value('id');
        $this->assertSame(10000.0, (float) $rev->items->firstWhere('account_id', $feeAcc)->credit);
    }

    public function test_percent_late_fee(): void
    {
        $c = $this->customer();
        OptionalFeatures::setEnabled(OptionalFeatures::LATE_FEE, true);
        OptionalFeatures::set('late_fee_type', 'percent');
        OptionalFeatures::set('late_fee_value', '5');
        OptionalFeatures::set('late_fee_since', now()->subMonth()->toDateString());
        $inv = $this->invoice($c, ['amount' => 150000, 'subtotal' => 150000]);

        $this->artisan('app:process-billing')->assertSuccessful();
        $this->assertSame(7500.0, (float) $inv->fresh()->late_fee);

        // Invoice gabungan: persen hanya dari tagihannya sendiri, bukan dari tunggakan yang digabung
        $merged = $this->invoice($c, ['amount' => 300000, 'subtotal' => 100000, 'carried_over_amount' => 200000,
            'period_start' => '2026-09-01', 'period_end' => '2026-09-30']);
        $this->assertSame(5000.0, app(LateFeeService::class)->feeFor($merged));
    }

    public function test_payment_journal_is_balanced_for_discounted_invoice(): void
    {
        // Regresi: dulu pendapatan dikredit subtotal (sebelum diskon) sehingga jurnal tidak seimbang
        $c = $this->customer();
        $inv = $this->invoice($c, ['subtotal' => 100000, 'discount_type' => 'fixed', 'discount_value' => 10000, 'discount_amount' => 10000, 'amount' => 90000]);
        app(InvoiceService::class)->markAsPaid($inv);

        $rev = $this->assertJournalBalanced('REV-' . $inv->invoice_number);
        $disc = \App\Models\ChartOfAccount::where('code', '4105')->value('id');
        $this->assertSame(10000.0, (float) $rev->items->firstWhere('account_id', $disc)->debit);
    }

    public function test_merge_invoice_carries_arrears_and_settles_together(): void
    {
        OptionalFeatures::setEnabled(OptionalFeatures::MERGE_INVOICE, true);
        Carbon::setTestNow('2026-12-01 00:05:00');
        $c = $this->customer(['billing_next_date' => '2026-12-01', 'billing_due_date' => '2026-12-20']);
        $old = $this->invoice($c, ['due_date' => '2026-11-20', 'payment_url' => 'https://pay.test/old']);
        app(\App\Services\AccountingService::class)->recordInvoiceGenerated($old);

        $this->generate($c);

        $new = Invoice::where('customer_id', $c->id)->whereKeyNot($old->id)->firstOrFail();
        $old->refresh();
        $this->assertSame('merged', $old->status);
        $this->assertSame($new->id, $old->merged_into_invoice_id);
        $this->assertNull($old->payment_url);
        $this->assertSame(200000.0, (float) $new->amount);
        $this->assertSame(100000.0, (float) $new->carried_over_amount);
        $this->assertSame('2026-11-20', $new->due_date->toDateString());   // jadwal isolir tidak mundur
        // Jurnal penagihan invoice baru hanya mencatat tagihan barunya
        $bill = $this->assertJournalBalanced('BILL-' . $new->invoice_number);
        $this->assertSame(100000.0, (float) $bill->items->sum('debit'));

        app(InvoiceService::class)->markAsPaid($new);
        $this->assertSame('paid', $old->fresh()->status);
        $this->assertSame(200000.0, (float) BankTransaction::where('description', 'like', '%' . $new->invoice_number . '%')->value('amount'));
        $rev = $this->assertJournalBalanced('REV-' . $new->invoice_number);
        $this->assertSame(200000.0, (float) $rev->items->sum('debit'));

        // Batalkan pembayaran: tunggakan kembali tergabung
        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => true]))
            ->put(route('invoices.update', $new), ['cancel_payment' => 1])->assertRedirect();
        $this->assertSame('merged', $old->fresh()->status);
    }

    public function test_merged_invoice_paid_separately_is_detached_and_delete_restores(): void
    {
        OptionalFeatures::setEnabled(OptionalFeatures::MERGE_INVOICE, true);
        Carbon::setTestNow('2026-12-01 00:05:00');
        $c = $this->customer(['billing_next_date' => '2026-12-01', 'billing_due_date' => '2026-12-20']);
        $old1 = $this->invoice($c, ['due_date' => '2026-10-20']);
        $old2 = $this->invoice($c, ['due_date' => '2026-11-20', 'period_start' => '2026-09-01', 'period_end' => '2026-09-30']);
        $this->generate($c);
        $new = Invoice::where('customer_id', $c->id)->whereNotIn('id', [$old1->id, $old2->id])->firstOrFail();
        $this->assertSame(300000.0, (float) $new->amount);

        // Link lama old1 dibayar → dikeluarkan dari gabungan
        app(InvoiceService::class)->markAsPaid($old1->fresh());
        $this->assertSame('paid', $old1->fresh()->status);
        $this->assertNull($old1->fresh()->merged_into_invoice_id);
        $this->assertSame(200000.0, (float) $new->fresh()->amount);
        $this->assertSame(100000.0, (float) $new->fresh()->carried_over_amount);

        // Invoice tergabung tidak bisa diubah langsung
        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => true]))
            ->put(route('invoices.update', $old2), ['amount' => 1, 'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'due_date' => '2026-11-20'])
            ->assertSessionHas('error');

        $new->fresh()->delete();
        $this->assertSame('unpaid', $old2->fresh()->status);
        $this->assertNull($old2->fresh()->merged_into_invoice_id);
    }

    public function test_merge_off_keeps_separate_invoices(): void
    {
        Carbon::setTestNow('2026-12-01 00:05:00');
        $c = $this->customer(['billing_next_date' => '2026-12-01', 'billing_due_date' => '2026-12-20']);
        $old = $this->invoice($c, ['due_date' => '2026-11-20']);
        $this->generate($c);
        $this->assertSame('unpaid', $old->fresh()->status);
        $this->assertSame(100000.0, (float) Invoice::whereKeyNot($old->id)->value('amount'));
    }

    public function test_skip_billing_for_customers_suspended_for_the_whole_period(): void
    {
        OptionalFeatures::setEnabled(OptionalFeatures::SKIP_SUSPENDED, true);
        Carbon::setTestNow('2026-12-01 00:05:00');
        $long = $this->customer(['billing_next_date' => '2026-12-01', 'billing_due_date' => '2026-12-20']);
        $recent = $this->customer(['billing_next_date' => '2026-12-01', 'billing_due_date' => '2026-12-20']);
        // suspended_at diatur langsung (observer mengisi "sekarang")
        DB::table('customers')->where('id', $long->id)->update(['status' => 'suspended', 'is_active' => false, 'suspended_at' => '2026-10-15 10:00:00']);
        DB::table('customers')->where('id', $recent->id)->update(['status' => 'suspended', 'is_active' => false, 'suspended_at' => '2026-11-25 10:00:00']);

        $this->generate($long);
        $this->generate($recent);

        // Terisolir sepanjang November → November tidak ditagih, jadwal maju
        $this->assertSame(0, Invoice::where('customer_id', $long->id)->count());
        $this->assertSame('2027-01-01', $long->fresh()->billing_next_date->toDateString());
        // Diisolir 25 November → pemakaian 1–24 November tetap ditagih
        $this->assertSame(1, Invoice::where('customer_id', $recent->id)->count());
    }

    public function test_skip_billing_off_bills_suspended_customers(): void
    {
        Carbon::setTestNow('2026-12-01 00:05:00');
        $c = $this->customer(['billing_next_date' => '2026-12-01', 'billing_due_date' => '2026-12-20']);
        DB::table('customers')->where('id', $c->id)->update(['status' => 'suspended', 'is_active' => false, 'suspended_at' => '2026-09-01']);
        $this->generate($c);
        $this->assertSame(1, Invoice::where('customer_id', $c->id)->count());
    }

    public function test_session_lock_rejects_login_until_released(): void
    {
        $admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $this->actingAs($admin)->post(route('settings.features.update', 'session_lock'), ['enabled' => 1, 'session_lock_minutes' => 15])
            ->assertRedirect();
        $this->assertTrue(OptionalFeatures::enabled(OptionalFeatures::SESSION_LOCK));

        RadCheck::create(['username' => 'budi', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'rahasia']);
        $session = RadAcct::create(['username' => 'budi', 'acctsessionid' => 's1', 'acctuniqueid' => 'u1', 'nasipaddress' => '10.9.9.9', 'acctstarttime' => now()]);

        // Force close di Pengguna Online → login dikunci
        $this->post(route('online-users.kick', $session->radacctid), ['force' => 1])->assertSessionHas('success');
        $this->assertDatabaseHas('radcheck', ['username' => 'budi', 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject']);
        $this->assertTrue(app(RadiusSessionLock::class)->isLocked('budi'));
        // Password tetap terbaca dengan benar
        $this->assertSame('rahasia', RadCheck::where('username', 'budi')->where('attribute', 'Cleartext-Password')->value('value'));

        Carbon::setTestNow(now()->addMinutes(16));
        $this->artisan('radius:release-session-locks')->assertSuccessful();
        $this->assertDatabaseMissing('radcheck', ['username' => 'budi', 'attribute' => 'Auth-Type']);
        $this->assertDatabaseHas('radcheck', ['username' => 'budi', 'attribute' => 'Cleartext-Password']);

        // Menonaktifkan fitur melepas semua kunci
        app(RadiusSessionLock::class)->lockAfterKick('budi');
        $this->post(route('settings.features.update', 'session_lock'), ['enabled' => 0, 'session_lock_minutes' => 15]);
        $this->assertDatabaseMissing('radcheck', ['username' => 'budi', 'attribute' => 'Auth-Type']);
    }

    public function test_settings_page_is_administrator_only_and_validates(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]))
            ->get(route('settings.features'))->assertForbidden();

        $admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $this->actingAs($admin)->get(route('settings.features'))->assertOk()
            ->assertSee('Denda keterlambatan')->assertSee('Gabung invoice')->assertSee('Stop tagihan isolir')->assertSee('Kunci sesi');

        // Denda 0 tidak bisa diaktifkan; persen dibatasi
        $this->post(route('settings.features.update', 'late_fee'), ['enabled' => 1, 'late_fee_type' => 'flat', 'late_fee_value' => 0, 'late_fee_after_days' => 0])
            ->assertSessionHasErrors('late_fee_value');
        $this->post(route('settings.features.update', 'late_fee'), ['enabled' => 1, 'late_fee_type' => 'percent', 'late_fee_value' => 80, 'late_fee_after_days' => 0])
            ->assertSessionHasErrors('late_fee_value');
        $this->assertFalse(OptionalFeatures::enabled(OptionalFeatures::LATE_FEE));

        $this->post(route('settings.features.update', 'late_fee'), ['enabled' => 1, 'late_fee_type' => 'flat', 'late_fee_value' => 15000, 'late_fee_after_days' => 3])
            ->assertRedirect();
        $this->assertTrue(OptionalFeatures::enabled(OptionalFeatures::LATE_FEE));
        $this->assertSame('2026-11-24', OptionalFeatures::lateFee()['since']);

        $this->post(route('settings.features.update', 'merge_invoice'), ['enabled' => 1])->assertRedirect();
        $this->assertTrue(OptionalFeatures::enabled(OptionalFeatures::MERGE_INVOICE));
        $this->post(route('settings.features.update', 'tidak-ada'), ['enabled' => 1])->assertNotFound();
    }

    public function test_mobile_apis_handle_merged_invoices(): void
    {
        OptionalFeatures::setEnabled(OptionalFeatures::MERGE_INVOICE, true);
        Carbon::setTestNow('2026-12-01 00:05:00');
        $c = $this->customer(['billing_next_date' => '2026-12-01', 'billing_due_date' => '2026-12-20']);
        $old = $this->invoice($c, ['due_date' => '2026-11-20']);
        $this->generate($c);
        $new = Invoice::where('customer_id', $c->id)->whereKeyNot($old->id)->firstOrFail();

        // Aplikasi pelanggan: tunggakan tergabung tidak tampil dobel; bayar diarahkan ke invoice penampung
        $headers = ['Authorization' => 'Bearer ' . $c->createToken('t')->plainTextToken];
        $list = $this->withHeaders($headers)->getJson('/api/v1/customer/invoices')->assertOk();
        $this->assertSame([$new->id], collect($list->json('invoices'))->pluck('id')->all());
        $this->assertSame(100000.0, (float) $list->json('invoices.0.carried_over_amount'));
        $this->withHeaders($headers)->getJson("/api/v1/customer/invoices/{$old->id}")->assertOk()
            ->assertJsonPath('invoice.status_label', 'Digabung')
            ->assertJsonPath('invoice.merged_into.invoice_number', $new->invoice_number);
        $this->withHeaders($headers)->postJson("/api/v1/customer/invoices/{$old->id}/pay", ['gateway' => 'midtrans'])
            ->assertStatus(422)->assertJsonPath('merged_into.id', $new->id);

        // Aplikasi admin: info gabungan & tidak bisa ditandai lunas terpisah
        \Laravel\Sanctum\Sanctum::actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => true]));
        $this->getJson("/api/v1/admin/invoices/{$old->id}")->assertOk()
            ->assertJsonPath('invoice.status', 'merged')->assertJsonPath('invoice.merged_into.id', $new->id);
        $this->postJson("/api/v1/admin/invoices/{$old->id}/pay")->assertStatus(422);
        $this->assertSame('merged', $old->fresh()->status);
        $this->postJson('/api/v1/admin/invoices/bulk-mark-paid', ['ids' => [$old->id]])->assertOk()->assertJsonPath('processed', 0);
    }
}
