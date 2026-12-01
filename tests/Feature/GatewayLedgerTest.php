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
        $this->assertSame(0.7, GatewayFeeRule::where('provider', 'midtrans')->where('method', 'qris')->value('percent'));   // tarif bawaan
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

        // VA BCA memakai tarif jenis "bank_transfer" (Rp4.000 + PPN = Rp4.440)
        $this->midtransPaid($this->invoice('INV-VA-1', 200000), ['payment_type' => 'bank_transfer', 'va_numbers' => [['bank' => 'bca', 'va_number' => '1']]]);
        $this->assertEquals(4440, GatewayTransaction::where('type', 'fee')->where('payment_method', 'bank_transfer:bca')->value('amount'));

        // Metode tanpa tarif: dicatat, ditandai
        $this->midtransPaid($this->invoice('INV-KP-1', 90000), ['payment_type' => 'bca_klikpay']);
        $this->assertSame('none', GatewayTransaction::where('payment_method', 'bca_klikpay')->value('fee_source'));
        $this->actingAs($this->admin)->get(route('gateways.index'))->assertOk()->assertSee('bca_klikpay')->assertSee('tanpa tarif');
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
        $this->midtransPaid($this->invoice('INV-L-1', 100000), ['payment_type' => 'gopay']);   // biaya 2.000
        $coa = $this->pg('MIDTRANS')->chart_of_account_id;
        $this->assertEquals(0, $bal($bca));
        $this->assertEquals(498000, $bal($coa));
        $this->assertEquals(498000, (float) $this->pg('MIDTRANS')->balance);
        $this->midtransPaid($this->invoice('INV-L-2', 50000), ['payment_type' => 'gopay']);
        $this->assertSame(1, \App\Models\Journal::where('reference', 'GW-LINK-MIDTRANS')->count());

        // Penyesuaian ke saldo asli Rp520.000 → akun & rekening sama-sama Rp520.000
        $this->actingAs($this->admin)->post(route('gateways.adjust'), ['provider' => 'midtrans', 'actual_balance' => 520000, 'date' => now()->toDateString()]);
        $this->assertEquals(520000, (float) $this->pg('MIDTRANS')->balance);
        $this->assertEquals(520000, $bal($coa));
    }

    public function test_withdraw_and_adjust_keep_gateway_balance_in_sync(): void
    {
        $this->midtransPaid($this->invoice('INV-W-1', 500000), ['payment_type' => 'gopay']);   // biaya 2% = 10.000 → saldo 490.000
        $bca = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'type' => 'bank', 'balance' => 0, 'is_active' => true,
            'chart_of_account_id' => ChartOfAccount::where('code', '1102')->value('id')]);
        $this->actingAs($this->admin);

        $this->post(route('gateways.withdraw'), ['provider' => 'midtrans', 'bank_account_id' => $bca->id, 'received' => 400000, 'fee' => 5000,
            'date' => now()->toDateString(), 'reference' => 'WD-1'])->assertSessionHas('success');
        $this->assertEquals(85000, (float) $this->pg('MIDTRANS')->balance);
        $this->assertEquals(400000, (float) $bca->fresh()->balance);
        // Tarik bukan pendapatan: tidak ada baris 4103/5106
        $this->assertEquals(0, JournalItem::whereIn('account_id', ChartOfAccount::whereIn('code', ['4103', '5106'])->pluck('id'))->count());
        $this->post(route('gateways.withdraw'), ['provider' => 'midtrans', 'bank_account_id' => $bca->id, 'received' => 1, 'date' => now()->toDateString(),
            'reference' => 'WD-1'])->assertSessionHas('error');   // referensi ganda

        // Saldo asli di dashboard Midtrans Rp80.000 → selisih Rp5.000 dibebankan ke 5109
        $this->post(route('gateways.adjust'), ['provider' => 'midtrans', 'actual_balance' => 80000, 'date' => now()->toDateString()])->assertSessionHas('success');
        $this->assertEquals(80000, (float) $this->pg('MIDTRANS')->balance);
        $this->assertSame(1, GatewayTransaction::where('type', 'adjustment')->count());
    }

    public function test_moota_settlement_and_payments_use_mapped_bank_account(): void
    {
        $bca = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'type' => 'bank', 'balance' => 0, 'is_active' => true,
            'moota_bank_id' => 'BCA-MOOTA-1', 'chart_of_account_id' => ChartOfAccount::where('code', '1102')->value('id')]);
        $this->midtransPaid($this->invoice('INV-S-1', 300000), ['payment_type' => 'gopay']);   // bersih 294.000
        $service = app(BankMutationService::class);

        // Dana settlement Midtrans terbaca Moota → tarik saldo gateway otomatis
        $m = $service->receive('moota', ['type' => 'CR', 'amount' => 294000, 'description' => 'TRSF MIDTRANS SETTLEMENT 0112', 'bank_id' => 'BCA-MOOTA-1', 'mutation_id' => 'M1']);
        $this->assertSame('ignored', $m->status);
        $this->assertEquals(0, (float) $this->pg('MIDTRANS')->balance);
        $this->assertEquals(294000, (float) $bca->fresh()->balance);

        // Pembayaran invoice lewat Moota masuk ke rekening BCA, bukan rekening semu MOOTA
        $inv = $this->invoice('INV-M-77', 175321);
        $service->receive('moota', ['type' => 'CR', 'amount' => 175321, 'description' => 'TRF INV-M-77', 'bank_id' => 'BCA-MOOTA-1', 'mutation_id' => 'M2']);
        $this->assertSame('paid', $inv->fresh()->status);
        $this->assertEquals(469321, (float) $bca->fresh()->balance);
        $this->assertNull(BankAccount::where('bank_name', 'MOOTA')->first());

        // Tanpa pemetaan: settlement hanya diberi catatan
        $m3 = $service->receive('moota', ['type' => 'CR', 'amount' => 1000, 'description' => 'XENDIT PAYOUT', 'bank_id' => 'LAIN', 'mutation_id' => 'M3']);
        $this->assertSame('unmatched', $m3->status);
        $this->assertStringContainsString('petakan rekening Moota', $m3->note);
    }

    public function test_payout_detected_from_amount_without_keyword_and_marks_payments(): void
    {
        $bca = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'type' => 'bank', 'balance' => 0, 'is_active' => true,
            'moota_bank_id' => 'B1', 'chart_of_account_id' => ChartOfAccount::where('code', '1102')->value('id')]);
        $this->midtransPaid($this->invoice('INV-P-1', 150000), ['payment_type' => 'qris']);                                                    // 148.950
        $this->midtransPaid($this->invoice('INV-P-2', 200000), ['payment_type' => 'bank_transfer', 'va_numbers' => [['bank' => 'bni']]]);     // 195.560
        $this->midtransPaid($this->invoice('INV-P-3', 100000), ['payment_type' => 'gopay']);                                                   // 98.000
        $service = app(BankMutationService::class);

        // Payout P-1 + P-2 = 344.510 dengan keterangan bank yang tidak menyebut Midtrans
        $m = $service->receive('moota', ['type' => 'CR', 'amount' => 344510, 'description' => 'TRSF E-BANKING CR 0212/FTSCY', 'bank_id' => 'B1', 'mutation_id' => 'P1']);
        $this->assertSame('ignored', $m->status);
        $this->assertStringContainsString('2 pembayaran', $m->note);
        $this->assertEquals(98000, (float) $this->pg('MIDTRANS')->balance);   // P-3 menunggu payout berikutnya
        $this->assertSame(1, GatewayTransaction::where('type', 'payment')->whereNull('payout_id')->count());

        // Payout berikutnya 98.000 lewat form manual: P-3 ikut ditandai
        $this->actingAs($this->admin)->post(route('gateways.withdraw'), ['provider' => 'midtrans', 'bank_account_id' => $bca->id, 'received' => 98000,
            'date' => now()->toDateString()])->assertSessionHas('success');
        $this->assertSame(0, GatewayTransaction::where('type', 'payment')->whereNull('payout_id')->count());
        $this->assertEquals(0, (float) $this->pg('MIDTRANS')->balance);

        // Nominal yang tidak cocok dengan payout apa pun tetap diproses sebagai mutasi biasa
        $x = $service->receive('moota', ['type' => 'CR', 'amount' => 12345, 'description' => 'TRSF LAIN', 'bank_id' => 'B1', 'mutation_id' => 'P2']);
        $this->assertSame('unmatched', $x->status);
    }

    public function test_import_payout_report_corrects_fees_and_records_payout(): void
    {
        $bca = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'type' => 'bank', 'balance' => 0, 'is_active' => true,
            'chart_of_account_id' => ChartOfAccount::where('code', '1102')->value('id')]);
        $this->midtransPaid($a = $this->invoice('INV-R-1', 150000), ['payment_type' => 'qris']);                   // estimasi 1.050
        $this->midtransPaid($b = $this->invoice('INV-R-2', 200000), ['payment_type' => 'bank_transfer', 'va_numbers' => [['bank' => 'bri']]]);   // estimasi 4.440

        // Laporan Midtrans: biaya asli QRIS 1.050, VA 4.000 (bukan 4.440); satu order tidak dikenal
        $csv = "Merchant: PT Contoh\nOrder ID,Payment Type,Gross Amount,Net Amount,Settlement Time\n"
            . "{$a->invoice_number}-1700000000,qris,150000,148950,2026-12-02 10:00\n"
            . "{$b->invoice_number}-1700000000,bank_transfer,\"200.000\",\"196.000\",2026-12-02 10:00\n"
            . "ORDER-LAIN-1,gopay,50000,49000,2026-12-02 10:00\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('payout.csv', $csv);
        $this->actingAs($this->admin);
        $page = $this->post(route('gateways.import'), ['provider' => 'midtrans', 'file' => $file])->assertOk()->assertSee('Dikenali di aplikasi');
        $this->assertSame(2, $page->viewData('matched'));
        $map = $page->viewData('map');
        $this->assertSame([0, 2, 3], [$map['order_id'], $map['gross'], $map['net']]);

        $this->post(route('gateways.import.apply'), ['provider' => 'midtrans', 'path' => $page->viewData('path'), 'map' => $map,
            'record_payout' => 1, 'bank_account_id' => $bca->id, 'payout_date' => now()->toDateString()])->assertSessionHas('success');

        $this->assertEquals(-440, GatewayTransaction::where('type', 'fee_adjustment')->sum('amount'));   // VA: 4.440 → 4.000
        $this->assertEquals(344950, (float) $bca->fresh()->balance);                                       // 148.950 + 196.000
        $this->assertEquals(0, (float) $this->pg('MIDTRANS')->balance);
        $this->assertSame(0, GatewayTransaction::where('type', 'payment')->whereNull('payout_id')->count());
        // Beban 5109 = biaya asli 5.050
        $this->assertEquals(5050, JournalItem::where('account_id', ChartOfAccount::where('code', '5109')->value('id'))->selectRaw('SUM(debit - credit) v')->value('v'));
    }
}
