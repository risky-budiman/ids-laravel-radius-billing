<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\BankTransactionChangeRequest as ChangeRequest;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\User;
use App\Services\OptionalFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Persetujuan kas (maker-checker): ubah/hapus transaksi Kas & Bank baru berlaku setelah disetujui administrator lain. */
class CashApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $admin2;
    private BankAccount $bank;
    private BankTransaction $trx;
    private ChartOfAccount $fuel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $this->admin2 = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $bankCoa = ChartOfAccount::firstOrCreate(['code' => '1102'], ['name' => 'Bank BCA', 'type' => 'asset']);
        $this->fuel = ChartOfAccount::firstOrCreate(['code' => '5105'], ['name' => 'Beban Operasional Lapangan', 'type' => 'expense']);
        $this->bank = BankAccount::create(['bank_name' => 'BCA', 'account_name' => 'PT', 'account_number' => '1', 'type' => 'bank', 'balance' => 1000000,
            'is_active' => true, 'chart_of_account_id' => $bankCoa->id]);
        $this->trx = BankTransaction::create(['bank_account_id' => $this->bank->id, 'chart_of_account_id' => $this->fuel->id, 'type' => 'withdrawal',
            'amount' => 150000, 'description' => 'BBM teknisi', 'transaction_date' => now()->subDay()->startOfMinute(), 'status' => 'completed', 'created_by' => $this->admin->id]);
    }

    private function enable(): void
    {
        $this->actingAs($this->admin)->post(route('settings.features.update', OptionalFeatures::CASH_APPROVAL), ['enabled' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(OptionalFeatures::enabled(OptionalFeatures::CASH_APPROVAL));
    }

    private function editPayload(array $over = []): array
    {
        return array_merge(['description' => 'BBM teknisi', 'amount' => 175000, 'transaction_date' => $this->trx->transaction_date->format('Y-m-d\TH:i'),
            'chart_of_account_id' => $this->fuel->id, 'reason' => 'Nota asli Rp 175.000'], $over);
    }

    public function test_without_the_feature_administrator_edits_directly(): void
    {
        $this->actingAs($this->admin)->put(route('bank-transactions.update', $this->trx), $this->editPayload(['reason' => null]))->assertSessionHas('success');

        $this->assertEquals(175000, (float) $this->trx->fresh()->amount);
        $this->assertEquals(1000000 - 175000, (float) $this->bank->fresh()->balance);
        $this->assertSame(0, ChangeRequest::count());
    }

    public function test_edit_is_requested_then_applied_only_after_another_administrator_approves(): void
    {
        $this->enable();

        $this->put(route('bank-transactions.update', $this->trx), $this->editPayload(['reason' => '']))->assertSessionHasErrors('reason');
        $this->put(route('bank-transactions.update', $this->trx), $this->editPayload())->assertSessionHas('success');

        $req = ChangeRequest::sole();
        $this->assertSame('pending', $req->status);
        $this->assertEquals(150000, (float) $this->trx->fresh()->amount);              // belum berubah
        $this->assertEquals(850000, (float) $this->bank->fresh()->balance);

        // Pengaju tidak bisa menyetujui sendiri
        $this->post(route('bank-transactions.approvals.approve', $req))->assertSessionHas('error');
        $this->assertSame('pending', $req->fresh()->status);

        $this->actingAs($this->admin2)->get(route('bank-transactions.approvals'))->assertOk()->assertSee('Nota asli Rp 175.000');
        $this->get(route('bank-accounts.show', $this->bank))->assertOk()->assertSee('Diajukan');
        $this->get(route('settings.features'))->assertOk()->assertSee('Persetujuan kas');
        $this->post(route('bank-transactions.approvals.approve', $req))->assertSessionHas('success');

        $this->assertSame('approved', $req->fresh()->status);
        $this->assertSame($this->admin2->id, $req->fresh()->reviewed_by);
        $this->assertEquals(175000, (float) $this->trx->fresh()->amount);
        $this->assertEquals(825000, (float) $this->bank->fresh()->balance);
        $this->assertEquals(175000, (float) Journal::where('reference', 'TRX-' . $this->trx->id)->first()->items()->sum('debit'));
    }

    public function test_delete_request_and_rejection_leave_the_transaction_alone(): void
    {
        $this->enable();
        $this->delete(route('bank-transactions.destroy', $this->trx), ['reason' => 'Tercatat dua kali'])->assertSessionHas('success');
        $req = ChangeRequest::sole();
        $this->assertSame('delete', $req->action);

        // Satu pengajuan per transaksi
        $this->put(route('bank-transactions.update', $this->trx), $this->editPayload())->assertSessionHas('error');

        $this->actingAs($this->admin2)->post(route('bank-transactions.approvals.reject', $req), ['note' => 'Bukan dobel'])->assertSessionHas('success');
        $this->assertSame('rejected', $req->fresh()->status);
        $this->assertNotNull($this->trx->fresh());
        $this->assertEquals(850000, (float) $this->bank->fresh()->balance);

        // Diajukan ulang lalu disetujui: terhapus dan saldo kembali
        $this->actingAs($this->admin)->delete(route('bank-transactions.destroy', $this->trx), ['reason' => 'Memang dobel']);
        $this->actingAs($this->admin2)->post(route('bank-transactions.approvals.approve', ChangeRequest::pending()->sole()))->assertSessionHas('success');
        $this->assertNull($this->trx->fresh());
        $this->assertEquals(1000000, (float) $this->bank->fresh()->balance);
    }

    public function test_finance_can_request_but_not_approve_and_stale_requests_are_refused(): void
    {
        $this->enable();
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);

        $this->actingAs($finance)->get(route('bank-transactions.edit', $this->trx))->assertOk()->assertSee('Ajukan Perubahan');
        $this->put(route('bank-transactions.update', $this->trx), $this->editPayload())->assertSessionHas('success');
        $req = ChangeRequest::sole();
        $this->post(route('bank-transactions.approvals.approve', $req))->assertSessionHas('error');

        // Transaksi berubah setelah diajukan → persetujuan ditolak
        $this->travel(1)->minutes();
        $this->trx->update(['description' => 'Diubah lewat jalur lain']);
        $this->actingAs($this->admin)->post(route('bank-transactions.approvals.approve', $req))->assertSessionHas('error');
        $this->assertSame('pending', $req->fresh()->status);
        $this->assertEquals(150000, (float) $this->trx->fresh()->amount);
    }

    public function test_cannot_be_enabled_with_a_single_administrator(): void
    {
        $this->admin2->update(['is_active' => false]);

        $this->actingAs($this->admin)->post(route('settings.features.update', OptionalFeatures::CASH_APPROVAL), ['enabled' => 1])->assertSessionHasErrors('enabled');
        $this->assertFalse(OptionalFeatures::enabled(OptionalFeatures::CASH_APPROVAL));
    }
}
