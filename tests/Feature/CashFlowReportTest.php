<?php

namespace Tests\Feature;

use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Laporan arus kas: jurnal yang dipecah ke beberapa akun lawan tidak boleh dihitung ganda,
 * saldo akhir = saldo kas sebenarnya, dan ekspor Excel berisi angka (bukan "...").
 */
class CashFlowReportTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $code, string $name, string $type, ?int $parent = null): ChartOfAccount
    {
        return ChartOfAccount::firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'parent_id' => $parent, 'is_active' => true]);
    }

    private function journal(string $date, array $lines): void
    {
        $j = Journal::create(['journal_number' => 'J-' . uniqid(), 'date' => $date, 'reference' => 'T-' . uniqid(), 'description' => 'uji', 'status' => 'posted']);
        foreach ($lines as [$account, $debit, $credit]) {
            JournalItem::create(['journal_id' => $j->id, 'account_id' => $account->id, 'debit' => $debit, 'credit' => $credit]);
        }
    }

    public function test_split_journal_is_not_double_counted_and_closing_matches_cash_balance(): void
    {
        $cash = $this->account('1001', 'Kas & Bank', 'asset');
        $kas = $this->account('1101', 'Kas Kantor', 'asset', $cash->id);
        $income = $this->account('4101', 'Pendapatan Langganan', 'income');
        $vat = $this->account('2103', 'Hutang PPN', 'liability');
        $expense = $this->account('5101', 'Beban Operasional', 'expense');
        $prepaid = $this->account('1190', 'Uang Muka Lain', 'asset');   // akun di luar daftar klasifikasi

        $this->journal('2026-02-28', [[$kas, 500000, 0], [$income, 0, 500000]]);              // saldo awal
        // Pembayaran 111.000 = pendapatan 100.000 + PPN 11.000 (satu jurnal, dua akun lawan)
        $this->journal('2026-03-05', [[$kas, 111000, 0], [$income, 0, 100000], [$vat, 0, 11000]]);
        $this->journal('2026-03-10', [[$expense, 40000, 0], [$kas, 0, 40000]]);
        $this->journal('2026-03-12', [[$prepaid, 25000, 0], [$kas, 0, 25000]]);               // tidak terklasifikasi

        $admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $view = $this->actingAs($admin)->get(route('accounting.reports.cash-flow', ['start_date' => '2026-03-01', 'end_date' => '2026-03-31']))
            ->assertOk()->viewData('operatingIn');
        $this->assertEquals(100000, $view, 'kode lama: seluruh kas 111.000 di operasional dan 111.000 lagi di pendanaan (dari akun PPN)');

        $res = $this->actingAs($admin)->get(route('accounting.reports.cash-flow', ['start_date' => '2026-03-01', 'end_date' => '2026-03-31']));
        $this->assertEquals(11000, $res->viewData('financingIn'));
        $this->assertEquals(40000, $res->viewData('operatingOut'));
        $this->assertEquals(-25000, $res->viewData('netOther'));
        $this->assertEquals(500000, $res->viewData('openingCash'));
        $this->assertEquals(546000, $res->viewData('closingCash'));
        $this->assertEquals($res->viewData('closingCash'), $res->viewData('openingCash') + $res->viewData('netIncrease'));
        $res->assertSee('Belum terklasifikasi');

        $xlsx = $this->actingAs($admin)->get(route('accounting.reports.cash-flow.export', ['start_date' => '2026-03-01', 'end_date' => '2026-03-31']));
        $xlsx->assertOk()->assertDownload('Arus-Kas-2026-03-01_2026-03-31.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'cf') . '.xlsx';
        file_put_contents($path, $xlsx->streamedContent());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        $values = collect($sheet->toArray(null, false, false))->flatten()->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (float) $v)->all();
        @unlink($path);
        $this->assertContains(100000.0, $values);
        $this->assertContains(546000.0, $values);
    }

    public function test_invoice_collections_are_operating_and_codes_are_configurable(): void
    {
        $cash = $this->account('1001', 'Kas & Bank', 'asset');
        $bank = $this->account('1102', 'Bank', 'asset', $cash->id);
        $receivable = $this->account('1104', 'Piutang Pelanggan', 'asset');
        $stock = $this->account('1105', 'Persediaan Barang', 'asset');
        $equipment = $this->account('1202', 'Peralatan Jaringan', 'asset');

        // Pembayaran invoice: Dr Bank / Cr Piutang (dulu masuk "lainnya", bukan operasional)
        $this->journal('2026-04-03', [[$bank, 150000, 0], [$receivable, 0, 150000]]);
        $this->journal('2026-04-04', [[$stock, 60000, 0], [$bank, 0, 60000]]);         // beli stok tunai
        $this->journal('2026-04-05', [[$equipment, 90000, 0], [$bank, 0, 90000]]);     // beli OLT

        $admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $range = ['start_date' => '2026-04-01', 'end_date' => '2026-04-30'];
        $res = $this->actingAs($admin)->get(route('accounting.reports.cash-flow', $range))->assertOk()->assertSee('Pengaturan klasifikasi akun');
        $this->assertEquals(150000, $res->viewData('operatingIn'));
        $this->assertEquals(60000, $res->viewData('operatingOut'));
        $this->assertEquals(90000, $res->viewData('investingOut'));
        $this->assertEquals(0, $res->viewData('netOther'));

        // API memakai perhitungan yang sama
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/accounting/cash-flow?' . http_build_query($range))->assertOk()
            ->assertJsonPath('operating_in', 150000)->assertJsonPath('investing_out', 90000);

        // Ubah klasifikasi: persediaan dianggap investasi
        $this->post(route('accounting.reports.cash-flow.settings'), [
            'cashflow_operating_in_codes' => '1104', 'cashflow_operating_out_codes' => '2101', 'cashflow_investing_codes' => '1105, 1202',
        ])->assertSessionHas('success');
        $res = $this->get(route('accounting.reports.cash-flow', $range));
        $this->assertEquals(150000, $res->viewData('investingOut'));
        $this->assertEquals(0, $res->viewData('operatingOut'));

        $this->actingAs(User::factory()->create(['role' => 'kasir', 'is_active' => true]))
            ->post(route('accounting.reports.cash-flow.settings'), ['cashflow_investing_codes' => ''])->assertForbidden();
    }

    public function test_cash_flow_for_one_account_shows_transfers_and_balance_sheet_groups_cash(): void
    {
        $cash = $this->account('1001', 'Kas & Bank', 'asset');
        $kas = $this->account('1101', 'Kas Kantor', 'asset', $cash->id);
        $bank = $this->account('1103', 'Bank Mandiri', 'asset', $cash->id);
        $income = $this->account('4101', 'Pendapatan Langganan', 'income');
        $expense = $this->account('5101', 'Beban Operasional', 'expense');
        $mandiri = \App\Models\BankAccount::create(['bank_name' => 'Mandiri', 'account_name' => 'PT Uji', 'account_number' => '123',
            'type' => 'bank', 'balance' => 0, 'is_active' => true]);
        $mandiri->forceFill(['chart_of_account_id' => $bank->id])->saveQuietly();

        $this->journal('2026-02-20', [[$bank, 1000000, 0], [$income, 0, 1000000]]);   // saldo awal bank
        $this->journal('2026-03-03', [[$bank, 200000, 0], [$income, 0, 200000]]);
        $this->journal('2026-03-04', [[$kas, 300000, 0], [$bank, 0, 300000]]);        // tarik tunai: bank -> kas
        $this->journal('2026-03-06', [[$expense, 50000, 0], [$bank, 0, 50000]]);

        $admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $period = ['start_date' => '2026-03-01', 'end_date' => '2026-03-31'];

        // Gabungan: transfer tidak terlihat
        $all = $this->actingAs($admin)->get(route('accounting.reports.cash-flow', $period))->assertOk();
        $this->assertEquals(0, $all->viewData('netTransfer'));
        $this->assertEquals(1150000, $all->viewData('closingCash'));
        $all->assertSee('Mandiri · PT Uji · No. 123 (1103)');

        // Satu rekening: tarik tunai = transfer keluar, saldo = saldo akun bank
        $one = $this->actingAs($admin)->get(route('accounting.reports.cash-flow', $period + ['account' => 'b' . $mandiri->id]))->assertOk();
        $this->assertEquals([200000, 50000, 300000], [$one->viewData('operatingIn'), $one->viewData('operatingOut'), $one->viewData('transferOut')]);
        $this->assertEquals([1000000, 850000], [$one->viewData('openingCash'), $one->viewData('closingCash')]);
        $this->assertEquals($one->viewData('closingCash'), $one->viewData('openingCash') + $one->viewData('netIncrease'));
        $one->assertSee('Transfer antar rekening');

        // Akun kas tanpa rekening tetap bisa dipilih
        $kasOnly = $this->actingAs($admin)->get(route('accounting.reports.cash-flow', $period + ['account' => 'c' . $kas->id]))->assertOk();
        $this->assertEquals([300000, 300000], [$kasOnly->viewData('transferIn'), $kasOnly->viewData('closingCash')]);

        // Pilihan tak dikenal = gabungan
        $this->assertSame('all', $this->actingAs($admin)->get(route('accounting.reports.cash-flow', $period + ['account' => 'b999']))->viewData('account'));

        $this->actingAs($admin)->get(route('accounting.reports.cash-flow.export', $period + ['account' => 'b' . $mandiri->id]))
            ->assertOk()->assertDownload('Arus-Kas-b' . $mandiri->id . '-2026-03-01_2026-03-31.xlsx');

        $api = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/accounting/cash-flow?' . http_build_query($period + ['account' => 'b' . $mandiri->id]))->assertOk();
        $this->assertEquals([300000, 850000], [$api->json('transfer_out'), $api->json('closing_cash')]);
        $this->assertContains('b' . $mandiri->id, collect($api->json('accounts'))->pluck('value'));

        // Neraca: Kas & Bank dikelompokkan, total tetap seimbang
        $bs = $this->actingAs($admin)->get(route('accounting.reports.balance-sheet', ['date' => '2026-03-31']))->assertOk();
        $this->assertEquals(1150000, $bs->viewData('totalCash'));
        $this->assertEquals(1150000, $bs->viewData('totalAssets'));
        $bs->assertSee('Total Kas &amp; Bank', false)->assertSee('Rekening koran');
    }
}
