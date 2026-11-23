<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Akun induk (mis. 5000 BEBAN / PENGELUARAN) tidak boleh dipakai input transaksi, dan dashboard memakai
 * perhitungan yang sama dengan laporan Laba Rugi (task-selisih-laba-rugi-dashboard, Bagian B).
 */
class HeaderAccountTest extends TestCase
{
    use RefreshDatabase;

    private ChartOfAccount $header;

    private ChartOfAccount $leaf;

    private ChartOfAccount $cash;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        // Bagan akun standar dari migrasi: 5000 (induk) › 5105, 1102 = Bank BCA
        $this->header = ChartOfAccount::where('code', '5000')->firstOrFail();
        $this->leaf = ChartOfAccount::where('code', '5105')->firstOrFail();
        $this->cash = ChartOfAccount::where('code', '1102')->firstOrFail();
        $this->bank = BankAccount::create(['bank_name' => 'Kas', 'account_name' => 'Kas Kantor', 'type' => 'cash', 'balance' => 10_000_000,
            'is_active' => true, 'chart_of_account_id' => $this->cash->id]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'administrator', 'is_active' => true]);
    }

    public function test_expense_to_header_account_is_rejected_but_leaf_is_accepted(): void
    {
        $this->actingAs($this->admin());
        $payload = ['bank_account_id' => $this->bank->id, 'amount' => 90000, 'transaction_date' => now()->toDateString(), 'description' => 'service AC pop'];

        $this->post(route('bank-transactions.process-expense'), $payload + ['chart_of_account_id' => $this->header->id])
            ->assertSessionHasErrors(['chart_of_account_id' => 'Akun 5000 – BEBAN / PENGELUARAN adalah akun induk (header). Pilih akun rincian di bawahnya.']);
        $this->assertSame(0, JournalItem::where('account_id', $this->header->id)->count());

        $this->post(route('bank-transactions.process-expense'), $payload + ['chart_of_account_id' => $this->leaf->id])->assertSessionHasNoErrors();
        $this->assertSame(1, JournalItem::where('account_id', $this->leaf->id)->count());

        // Dropdown hanya berisi akun rincian
        $this->get(route('bank-transactions.expense'))->assertOk()->assertSee('5105 - Beban Operasional Lapangan')->assertDontSee('5000 - BEBAN / PENGELUARAN');
    }

    public function test_manual_journal_and_api_reject_header_account(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('accounting.journals.store'), [
            'date' => now()->toDateString(), 'description' => 'Koreksi',
            'items' => [
                ['account_id' => $this->header->id, 'debit' => 1000, 'credit' => 0],
                ['account_id' => $this->cash->id, 'debit' => 0, 'credit' => 1000],
            ],
        ])->assertSessionHasErrors('items.0.account_id');
        $this->assertSame(0, Journal::count());

        Sanctum::actingAs($this->admin());
        $this->postJson('/api/v1/admin/finance/transaction', ['bank_account_id' => $this->bank->id, 'type' => 'withdrawal', 'amount' => 5000,
            'description' => 'materai', 'chart_of_account_id' => $this->header->id])->assertStatus(422)->assertJsonValidationErrors('chart_of_account_id');

        $accounts = collect($this->getJson('/api/v1/admin/accounting/coa')->assertOk()->json('accounts'))->keyBy('code');
        $this->assertTrue($accounts['5000']['is_header']);
        $this->assertFalse($accounts['5105']['is_header']);
    }

    public function test_dashboard_expense_matches_profit_loss_and_warns_about_header_postings(): void
    {
        // Data lama: transaksi sudah terlanjur didebit ke akun induk 5000
        $admin = $this->admin();
        $post = function (ChartOfAccount $debit, float $amount, string $ref) use ($admin) {
            $j = Journal::create(['date' => now()->toDateString(), 'reference' => $ref, 'description' => $ref, 'created_by' => $admin->id]);
            JournalItem::create(['journal_id' => $j->id, 'account_id' => $debit->id, 'debit' => $amount, 'credit' => 0]);
            JournalItem::create(['journal_id' => $j->id, 'account_id' => $this->cash->id, 'debit' => 0, 'credit' => $amount]);
        };
        $post($this->leaf, 1_000_000, 'TRX-1');
        $post($this->header, 792_210, 'TRX-2');

        $this->actingAs($admin);
        $dash = $this->get(route('dashboard'))->assertOk();
        $this->assertSame(1_792_210.0, (float) $dash->viewData('expense'));
        $dash->assertSee('Ada transaksi tercatat di akun induk')->assertSee('5000 – BEBAN / PENGELUARAN');

        $report = $this->get(route('accounting.reports.profit-loss'))->assertOk()->assertSee('Ada transaksi tercatat di akun induk');
        $this->assertSame((float) $dash->viewData('expense'), (float) $report->viewData('totalExpense'));
        $this->assertSame((float) $dash->viewData('profit'), (float) $report->viewData('netProfit'));

        Sanctum::actingAs($this->admin());
        $this->assertSame(1_792_210.0, (float) $this->getJson('/api/v1/admin/accounting/profit-loss')->assertOk()->json('total_expense'));
    }

    public function test_no_warning_when_header_accounts_are_clean(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Ada transaksi tercatat di akun induk');
    }

    public function test_editing_legacy_transaction_must_move_it_to_a_leaf_account(): void
    {
        $this->actingAs($admin = $this->admin());
        $trx = \App\Models\BankTransaction::create(['bank_account_id' => $this->bank->id, 'chart_of_account_id' => $this->header->id, 'type' => 'withdrawal',
            'amount' => 63000, 'description' => 'ongkir kabel', 'transaction_date' => now()->toDateString(), 'created_by' => $admin->id]);

        // Akun lama tetap tampil (ditandai) supaya pilihan tidak hilang diam-diam
        $this->get(route('bank-transactions.edit', $trx))->assertOk()->assertSee('akun induk, ganti ke akun rincian');

        $base = ['description' => 'ongkir kabel', 'amount' => 63000, 'transaction_date' => now()->toDateString()];
        $this->put(route('bank-transactions.update', $trx), $base + ['chart_of_account_id' => $this->header->id])->assertSessionHasErrors('chart_of_account_id');
        $this->put(route('bank-transactions.update', $trx), $base + ['chart_of_account_id' => $this->leaf->id])->assertSessionHasNoErrors();

        $this->assertSame(0, JournalItem::where('account_id', $this->header->id)->count());
        $this->assertSame(1, JournalItem::where('account_id', $this->leaf->id)->count());
    }
}
