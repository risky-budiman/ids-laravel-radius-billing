<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Transaksi Kas & Bank di periode tutup buku: dulu edit menghapus jurnal lama lalu gagal membuat ulang (jurnal hilang).
 * Sekarang edit/hapus ditolak, dan finance:rejournal memulihkan jurnal yang terlanjur hilang.
 */
class BankTransactionLockedPeriodTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private BankTransaction $trx;
    private ChartOfAccount $fuel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $bankCoa = ChartOfAccount::firstOrCreate(['code' => '1102'], ['name' => 'Bank BCA', 'type' => 'asset']);
        $this->fuel = ChartOfAccount::firstOrCreate(['code' => '5105'], ['name' => 'Beban Operasional Lapangan', 'type' => 'expense']);
        $bank = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'account_number' => '1', 'type' => 'bank', 'balance' => 1000000, 'is_active' => true, 'chart_of_account_id' => $bankCoa->id]);
        AccountingPeriod::create(['month' => 10, 'year' => 2026, 'is_closed' => true, 'closed_at' => now()]);

        $GLOBALS['bypass_accounting_lock'] = true;   // transaksi lama yang sudah dijurnal sebelum tutup buku
        $this->trx = BankTransaction::create(['bank_account_id' => $bank->id, 'chart_of_account_id' => $this->fuel->id, 'type' => 'withdrawal',
            'amount' => 150000, 'description' => 'BBM teknisi', 'transaction_date' => '2026-10-10', 'status' => 'completed', 'created_by' => $this->admin->id]);
        unset($GLOBALS['bypass_accounting_lock']);
    }

    public function test_edit_and_delete_in_closed_period_are_refused_and_keep_the_journal(): void
    {
        $this->assertTrue(Journal::where('reference', 'TRX-' . $this->trx->id)->exists());
        $this->actingAs($this->admin);

        $this->put(route('bank-transactions.update', $this->trx), ['description' => 'BBM', 'amount' => 150000, 'transaction_date' => '2026-10-10',
            'chart_of_account_id' => $this->fuel->id])->assertSessionHas('error');
        // Memindahkan tanggal transaksi terbuka KE periode tertutup juga ditolak
        $this->delete(route('bank-transactions.destroy', $this->trx))->assertSessionHas('error');

        $this->assertTrue(Journal::where('reference', 'TRX-' . $this->trx->id)->exists());
        $this->assertNotNull($this->trx->fresh());
        $this->assertEquals(1000000 - 150000, (float) $this->trx->bankAccount->fresh()->balance);
    }

    public function test_rejournal_command_restores_a_lost_journal_in_its_original_period(): void
    {
        Journal::where('reference', 'TRX-' . $this->trx->id)->delete();   // kondisi akibat bug lama

        $this->artisan('finance:rejournal', ['ids' => [$this->trx->id]])->assertSuccessful();   // laporan saja
        $this->assertFalse(Journal::where('reference', 'TRX-' . $this->trx->id)->exists());

        $this->artisan('finance:rejournal', ['ids' => [$this->trx->id], '--apply' => true])->assertSuccessful();
        $journal = Journal::where('reference', 'TRX-' . $this->trx->id)->with('items')->firstOrFail();
        $this->assertSame('2026-10-10', $journal->date->toDateString());
        $this->assertEquals(150000, $journal->items->firstWhere('account_id', $this->fuel->id)->debit);

        // Dijalankan lagi: tidak menggandakan
        $this->artisan('finance:rejournal', ['ids' => [$this->trx->id], '--apply' => true])->assertSuccessful();
        $this->assertSame(1, Journal::where('reference', 'TRX-' . $this->trx->id)->count());
    }
}
