<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Transfer antar rekening & saldo awal tidak boleh tercatat sebagai pendapatan/beban. */
class TransferJournalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private BankAccount $cash;
    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\ChartOfAccountSeeder::class);
        $this->admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $this->cash = BankAccount::create(['bank_name' => 'KAS TUNAI', 'account_name' => 'Kas', 'type' => 'cash', 'balance' => 5000000, 'is_active' => true,
            'chart_of_account_id' => ChartOfAccount::where('code', '1101')->value('id'), 'user_id' => null]);
        $this->bank = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'type' => 'bank', 'balance' => 0, 'is_active' => true,
            'chart_of_account_id' => ChartOfAccount::where('code', '1102')->value('id')]);
    }

    private function pnlLines(): int
    {
        return JournalItem::whereIn('account_id', ChartOfAccount::whereIn('type', ['income', 'expense'])->pluck('id'))->count();
    }

    public function test_transfer_creates_one_bank_to_bank_journal_without_income_or_expense(): void
    {
        $this->actingAs($this->admin)->post(route('bank-transactions.process-transfer'), [
            'from_account_id' => $this->cash->id, 'to_account_id' => $this->bank->id, 'amount' => 1500000, 'transaction_date' => now()->toDateString(),
        ])->assertRedirect();

        $this->assertSame(0, $this->pnlLines());
        [$out, $in] = [BankTransaction::where('type', 'withdrawal')->first(), BankTransaction::where('type', 'deposit')->first()];
        $this->assertSame($in->id, $out->related_transaction_id);
        $j = Journal::with('items')->where('reference', 'TRX-' . $out->id)->firstOrFail();
        $this->assertEquals(1500000, $j->items->firstWhere('account_id', $this->bank->chart_of_account_id)->debit);
        $this->assertEquals(1500000, $j->items->firstWhere('account_id', $this->cash->chart_of_account_id)->credit);
        $this->assertFalse(Journal::where('reference', 'TRX-' . $in->id)->exists());
        $this->assertEquals(3500000, (float) $this->cash->fresh()->balance);
        $this->assertEquals(1500000, (float) $this->bank->fresh()->balance);

        // Edit satu sisi (nominal) ditolak; hapus menghapus keduanya & jurnalnya
        $this->put(route('bank-transactions.update', $out), ['description' => 'x', 'amount' => 999, 'transaction_date' => now()->toDateString()])->assertSessionHas('error');
        $this->delete(route('bank-transactions.destroy', $out))->assertSessionHas('success');
        $this->assertSame(0, BankTransaction::count());
        $this->assertSame(0, Journal::count());
    }

    public function test_opening_balance_goes_to_equity(): void
    {
        $this->actingAs($this->admin)->post(route('bank-accounts.store'), ['bank_name' => 'Mandiri', 'account_name' => 'PT', 'account_number' => '9',
            'type' => 'bank', 'initial_balance' => 20000000, 'chart_of_account_id' => ChartOfAccount::where('code', '1103')->value('id')]);
        $this->assertSame(0, $this->pnlLines());
        $this->assertEquals(20000000, JournalItem::where('account_id', ChartOfAccount::where('code', '3100')->value('id'))->sum('credit'));
    }

    public function test_repair_command_rebuilds_old_transfer_and_opening_journals(): void
    {
        // Data lama: transfer & saldo awal yang dijurnal ke 4103/5106
        $out = BankTransaction::create(['bank_account_id' => $this->cash->id, 'type' => 'withdrawal', 'amount' => 1000, 'description' => 'Transfer', 'transaction_date' => now()]);
        $in = BankTransaction::create(['bank_account_id' => $this->bank->id, 'type' => 'deposit', 'amount' => 1000, 'description' => 'Transfer', 'transaction_date' => now()]);
        $open = BankTransaction::create(['bank_account_id' => $this->bank->id, 'type' => 'deposit', 'amount' => 93000000, 'description' => 'Saldo Awal', 'transaction_date' => now()]);
        BankTransaction::withoutEvents(fn () => $in->update(['related_transaction_id' => $out->id]));   // pasangan seperti setoran kasir lama
        $this->assertSame(3, $this->pnlLines());

        $this->artisan('finance:fix-transfer-journals')->assertSuccessful();
        $this->assertSame(3, $this->pnlLines());   // laporan saja

        $this->artisan('finance:fix-transfer-journals', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, $this->pnlLines());   // transfer beres, saldo awal belum (butuh --opening)
        $this->artisan('finance:fix-transfer-journals', ['--apply' => true, '--opening' => true])->assertSuccessful();
        $this->assertSame(0, $this->pnlLines());
        $this->assertSame(ChartOfAccount::where('code', '3100')->value('id'), $open->fresh()->chart_of_account_id);
        $this->assertSame(2, Journal::count());   // 1 transfer + 1 saldo awal
    }
}
