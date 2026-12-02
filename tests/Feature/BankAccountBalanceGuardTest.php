<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Saldo rekening hanya berubah lewat transaksi, tidak lewat form ubah rekening. */
class BankAccountBalanceGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_editing_an_account_cannot_overwrite_its_balance(): void
    {
        $account = BankAccount::create(['bank_name' => 'KAS', 'account_name' => 'Kas Kantor', 'type' => 'cash', 'balance' => 0, 'is_active' => true]);
        $trx = new BankTransaction(['bank_account_id' => $account->id, 'type' => 'deposit', 'amount' => 250000, 'description' => 'Setoran',
            'transaction_date' => now(), 'status' => 'completed']);
        $trx->skipAutoJournal = true;
        $trx->save();

        $admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $this->actingAs($admin)->put(route('bank-accounts.update', $account), ['bank_name' => 'KAS', 'account_name' => 'Kas Kantor Utama',
            'type' => 'cash', 'is_active' => 1, 'balance' => 999999])->assertRedirect();

        $account->refresh();
        $this->assertSame('Kas Kantor Utama', $account->account_name);
        $this->assertEquals(250000, (float) $account->balance);
    }
}
