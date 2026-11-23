<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Akun beban bawaan SOP & tautan KAS TUNAI — aman untuk server yang sudah berjalan. */
class DefaultAccountsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration()
    {
        return require database_path('migrations/2026_11_24_000001_add_default_expense_accounts_and_link_cash.php');
    }

    public function test_fresh_install_has_sop_expense_accounts(): void
    {
        $parent = ChartOfAccount::where('code', '5000')->value('id');
        foreach (['5116' => 'Belanja Material & Aksesoris', '5119' => 'Beban Administrasi & ATK', '5120' => 'Beban Langganan Software'] as $code => $name) {
            $acc = ChartOfAccount::where('code', $code)->firstOrFail();
            $this->assertSame($name, $acc->name);
            $this->assertSame('expense', $acc->type);
            $this->assertSame($parent, $acc->parent_id);
            $this->assertFalse($acc->isHeader());   // bisa dipilih saat input transaksi
        }
    }

    public function test_existing_server_keeps_its_accounts_and_rollback_removes_only_new_ones(): void
    {
        // Kondisi "produksi": hapus hasil migrasi lalu buat akun manual seperti di server
        $this->migration()->down();
        DB::table('settings')->where('key', 'coa_created_by_2026_11_24')->delete();
        ChartOfAccount::whereIn('code', ['5116', '5119', '5120'])->delete();
        $parent = ChartOfAccount::where('code', '5000')->value('id');
        $material = ChartOfAccount::create(['code' => '5116', 'name' => 'Belanja Material & Aksesoris', 'type' => 'expense', 'parent_id' => $parent, 'is_active' => true]);
        $other = ChartOfAccount::create(['code' => '5119', 'name' => 'Beban Konsumsi', 'type' => 'expense', 'parent_id' => $parent, 'is_active' => true]);
        $unlinked = BankAccount::create(['bank_name' => 'KAS TUNAI', 'account_name' => 'Kas Kantor Utama', 'type' => 'cash', 'is_active' => true]);
        $manual = BankAccount::create(['bank_name' => 'KAS TUNAI', 'account_name' => 'Kas Cabang', 'type' => 'cash', 'is_active' => true,
            'chart_of_account_id' => ChartOfAccount::where('code', '1001')->value('id')]);

        $this->migration()->up();
        $this->migration()->up();   // aman dijalankan ulang

        // Akun produksi tidak diduplikasi/diubah; kode terpakai → kode kosong berikutnya
        $this->assertSame(1, ChartOfAccount::where('name', 'like', '%material%')->count());
        $this->assertSame('Beban Konsumsi', $other->fresh()->name);
        $atk = ChartOfAccount::where('name', 'Beban Administrasi & ATK')->sole();
        $this->assertSame('5112', $atk->code);
        $this->assertSame('5120', ChartOfAccount::where('name', 'Beban Langganan Software')->sole()->code);

        // KAS TUNAI tanpa tautan → 1101; tautan buatan admin tidak diubah
        $this->assertSame(ChartOfAccount::where('code', '1101')->value('id'), $unlinked->fresh()->chart_of_account_id);
        $this->assertSame(ChartOfAccount::where('code', '1001')->value('id'), $manual->fresh()->chart_of_account_id);

        // Rollback: hanya akun buatan migrasi; akun manual produksi tetap ada
        $this->migration()->down();
        $this->assertNotNull($material->fresh());
        $this->assertNotNull($other->fresh());
        $this->assertSame(0, ChartOfAccount::whereIn('name', ['Beban Administrasi & ATK', 'Beban Langganan Software'])->count());
    }

    public function test_cash_payment_without_account_is_journaled_to_kas_tunai(): void
    {
        // Dulu: KAS TUNAI dibuat tanpa akun → jurnal pembayaran tunai masuk 1102 Bank BCA
        User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $customer = Customer::factory()->create(['phone' => null]);
        $invoice = Invoice::create(['customer_id' => $customer->id, 'amount' => 100000, 'subtotal' => 100000, 'status' => 'unpaid', 'due_date' => now()]);

        app(InvoiceService::class)->markAsPaid($invoice);

        $cash = BankAccount::where('bank_name', 'KAS TUNAI')->sole();
        $kas = ChartOfAccount::where('code', '1101')->value('id');
        $this->assertSame($kas, $cash->chart_of_account_id);
        $pay = Journal::where('reference', 'PAY-' . $invoice->invoice_number)->with('items')->sole();
        $this->assertSame(100000.0, (float) $pay->items->firstWhere('account_id', $kas)->debit);
        $this->assertNull($pay->items->firstWhere('account_id', ChartOfAccount::where('code', '1102')->value('id')));
    }
}
