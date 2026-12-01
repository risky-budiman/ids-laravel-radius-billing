<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Gateway;
use App\Models\GatewayFeeRule;
use App\Models\GatewayTransaction;
use App\Models\Invoice;
use App\Models\JournalItem;
use App\Models\User;
use App\Services\BankMutationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Biaya transaksi gateway, tarik saldo ke bank, penyesuaian saldo, settlement dari Moota. */
class GatewayLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\ChartOfAccountSeeder::class);
        $this->admin = User::factory()->create(['id' => 1, 'role' => 'administrator', 'is_active' => true]);
        Gateway::create(['provider' => 'midtrans', 'type' => 'payment', 'credentials' => ['server_key' => 'SK', 'environment' => 'sandbox'], 'is_active' => true]);
        Gateway::create(['provider' => 'xendit', 'type' => 'payment', 'credentials' => ['secret_key' => 'xnd', 'callback_token' => 'TOK'], 'is_active' => true]);
    }

    private function invoice(string $number, int $amount): Invoice
    {
        $c = Customer::create(['customer_code' => 'C-' . $number, 'username' => 'u' . $number, 'name' => 'Pelanggan ' . $number, 'phone' => '0811']);

        return Invoice::create(['customer_id' => $c->id, 'invoice_number' => $number, 'amount' => $amount, 'status' => 'unpaid', 'due_date' => now()]);
    }

    private function midtransPaid(Invoice $inv, array $extra = []): void
    {
        $orderId = $inv->invoice_number . '-1700000000';
        $gross = number_format((float) $inv->amount, 2, '.', '');
        $this->postJson(route('webhooks.midtrans'), $extra + ['order_id' => $orderId, 'status_code' => '200', 'gross_amount' => $gross,
            'transaction_status' => 'settlement', 'signature_key' => hash('sha512', $orderId . '200' . $gross . 'SK')])->assertOk();
    }

    private function pg(string $name): BankAccount
    {
        return BankAccount::where('bank_name', $name)->firstOrFail();
    }

    public function test_midtrans_payment_records_fee_from_rule_and_links_gateway_account(): void
    {
        GatewayFeeRule::create(['provider' => 'midtrans', 'method' => 'qris', 'percent' => 0.7, 'fixed' => 0]);
        $inv = $this->invoice('INV-QR-1', 150000);
        $this->midtransPaid($inv, ['payment_type' => 'qris']);

        $pg = $this->pg('MIDTRANS');
        $this->assertNotNull($pg->chart_of_account_id);
        $this->assertSame('Saldo Gateway MIDTRANS', ChartOfAccount::find($pg->chart_of_account_id)->name);
        $this->assertEquals(150000 - 1050, (float) $pg->balance);   // 0,7% = 1.050
        $fee = GatewayTransaction::where('type', 'fee')->firstOrFail();
        $this->assertEquals(1050, $fee->amount);
        $this->assertSame('rule', $fee->fee_source);
        $this->assertEquals(1050, JournalItem::where('account_id', ChartOfAccount::where('code', '5109')->value('id'))->sum('debit'));

        // Webhook ganda tidak menggandakan biaya
        $this->midtransPaid($inv, ['payment_type' => 'qris']);
        $this->assertSame(1, GatewayTransaction::where('type', 'fee')->count());

        // VA BCA tanpa tarif: dicatat, ditandai belum ada tarif
        $this->midtransPaid($this->invoice('INV-VA-1', 200000), ['payment_type' => 'bank_transfer', 'va_numbers' => [['bank' => 'bca', 'va_number' => '1']]]);
        $this->assertSame('none', GatewayTransaction::where('payment_method', 'bank_transfer:bca')->value('fee_source'));
        $this->actingAs($this->admin)->get(route('gateways.index'))->assertOk()->assertSee('bank_transfer:bca')->assertSee('tanpa tarif');
    }

    public function test_xendit_uses_actual_fee_from_callback_and_live_balance(): void
    {
        $inv = $this->invoice('INV-XD-1', 100000);
        $this->postJson(route('webhooks.xendit'), ['external_id' => $inv->invoice_number . '-1', 'status' => 'PAID', 'paid_amount' => 100000,
            'payment_method' => 'EWALLET', 'payment_channel' => 'OVO', 'fees_paid_amount' => 1665], ['x-callback-token' => 'TOK'])->assertOk();
        $fee = GatewayTransaction::where('provider', 'xendit')->where('type', 'fee')->firstOrFail();
        $this->assertEquals(1665, $fee->amount);
        $this->assertSame('actual', $fee->fee_source);
        $this->assertSame('ewallet:ovo', $fee->payment_method);

        Http::fake(['api.xendit.co/balance' => Http::response(['balance' => 98000])]);
        $this->actingAs($this->admin)->get(route('gateways.index', ['gateway' => 'xendit', 'check' => 1]))->assertOk()->assertSee('Rp 98.000')->assertSee('Rp 335');
    }

    public function test_existing_gateway_account_without_coa_moves_its_balance_off_1102(): void
    {
        // Data lama: rekening MIDTRANS tanpa akun, pembayaran gross Rp400.000 dijurnal ke 1102
        $pg = BankAccount::create(['bank_name' => 'MIDTRANS', 'account_name' => 'Gateway MIDTRANS', 'type' => 'payment_gateway', 'balance' => 0, 'is_active' => true]);
        BankTransaction::create(['bank_account_id' => $pg->id, 'chart_of_account_id' => ChartOfAccount::where('code', '4101')->value('id'), 'type' => 'deposit',
            'amount' => 400000, 'description' => 'Pembayaran lama', 'transaction_date' => now()->subMonth()]);
        $bca = ChartOfAccount::where('code', '1102')->value('id');
        $bal = fn ($id) => (float) JournalItem::where('account_id', $id)->selectRaw('COALESCE(SUM(debit - credit), 0) v')->value('v');
        $this->assertEquals(400000, $bal($bca));

        // Pembayaran baru lewat webhook menautkan akun & memindahkan saldo lama sekali
        $this->midtransPaid($this->invoice('INV-L-1', 100000), ['payment_type' => 'gopay']);
        $coa = $this->pg('MIDTRANS')->chart_of_account_id;
        $this->assertEquals(0, $bal($bca));
        $this->assertEquals(500000, $bal($coa));
        $this->assertEquals(500000, (float) $this->pg('MIDTRANS')->balance);
        $this->midtransPaid($this->invoice('INV-L-2', 50000), ['payment_type' => 'gopay']);
        $this->assertSame(1, \App\Models\Journal::where('reference', 'GW-LINK-MIDTRANS')->count());

        // Penyesuaian ke saldo asli Rp520.000 → akun & rekening sama-sama Rp520.000
        $this->actingAs($this->admin)->post(route('gateways.adjust'), ['provider' => 'midtrans', 'actual_balance' => 520000, 'date' => now()->toDateString()]);
        $this->assertEquals(520000, (float) $this->pg('MIDTRANS')->balance);
        $this->assertEquals(520000, $bal($coa));
    }

    public function test_withdraw_and_adjust_keep_gateway_balance_in_sync(): void
    {
        $this->midtransPaid($this->invoice('INV-W-1', 500000), ['payment_type' => 'gopay']);   // tanpa tarif
        $bca = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'type' => 'bank', 'balance' => 0, 'is_active' => true,
            'chart_of_account_id' => ChartOfAccount::where('code', '1102')->value('id')]);
        $this->actingAs($this->admin);

        $this->post(route('gateways.withdraw'), ['provider' => 'midtrans', 'bank_account_id' => $bca->id, 'received' => 400000, 'fee' => 5000,
            'date' => now()->toDateString(), 'reference' => 'WD-1'])->assertSessionHas('success');
        $this->assertEquals(95000, (float) $this->pg('MIDTRANS')->balance);
        $this->assertEquals(400000, (float) $bca->fresh()->balance);
        // Tarik bukan pendapatan: tidak ada baris 4103/5106
        $this->assertEquals(0, JournalItem::whereIn('account_id', ChartOfAccount::whereIn('code', ['4103', '5106'])->pluck('id'))->count());
        $this->post(route('gateways.withdraw'), ['provider' => 'midtrans', 'bank_account_id' => $bca->id, 'received' => 1, 'date' => now()->toDateString(),
            'reference' => 'WD-1'])->assertSessionHas('error');   // referensi ganda

        // Saldo asli di dashboard Midtrans Rp90.000 → selisih Rp5.000 dibebankan ke 5109
        $this->post(route('gateways.adjust'), ['provider' => 'midtrans', 'actual_balance' => 90000, 'date' => now()->toDateString()])->assertSessionHas('success');
        $this->assertEquals(90000, (float) $this->pg('MIDTRANS')->balance);
        $this->assertSame(1, GatewayTransaction::where('type', 'adjustment')->count());
    }

    public function test_moota_settlement_and_payments_use_mapped_bank_account(): void
    {
        $bca = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'type' => 'bank', 'balance' => 0, 'is_active' => true,
            'moota_bank_id' => 'BCA-MOOTA-1', 'chart_of_account_id' => ChartOfAccount::where('code', '1102')->value('id')]);
        $this->midtransPaid($this->invoice('INV-S-1', 300000), ['payment_type' => 'gopay']);
        $service = app(BankMutationService::class);

        // Dana settlement Midtrans terbaca Moota → tarik saldo gateway otomatis
        $m = $service->receive('moota', ['type' => 'CR', 'amount' => 300000, 'description' => 'TRSF MIDTRANS SETTLEMENT 0112', 'bank_id' => 'BCA-MOOTA-1', 'mutation_id' => 'M1']);
        $this->assertSame('ignored', $m->status);
        $this->assertEquals(0, (float) $this->pg('MIDTRANS')->balance);
        $this->assertEquals(300000, (float) $bca->fresh()->balance);

        // Pembayaran invoice lewat Moota masuk ke rekening BCA, bukan rekening semu MOOTA
        $inv = $this->invoice('INV-M-77', 175321);
        $service->receive('moota', ['type' => 'CR', 'amount' => 175321, 'description' => 'TRF INV-M-77', 'bank_id' => 'BCA-MOOTA-1', 'mutation_id' => 'M2']);
        $this->assertSame('paid', $inv->fresh()->status);
        $this->assertEquals(475321, (float) $bca->fresh()->balance);
        $this->assertNull(BankAccount::where('bank_name', 'MOOTA')->first());

        // Tanpa pemetaan: settlement hanya diberi catatan
        $m3 = $service->receive('moota', ['type' => 'CR', 'amount' => 1000, 'description' => 'XENDIT PAYOUT', 'bank_id' => 'LAIN', 'mutation_id' => 'M3']);
        $this->assertSame('unmatched', $m3->status);
        $this->assertStringContainsString('petakan rekening Moota', $m3->note);
    }
}
