<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Halaman ubah pemasok (dulu 500 / tombol mati), hapus dicegah bila ada riwayat, terbilang rapi untuk invoice. */
class SupplierAndTerbilangTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_create_edit_and_delete_guard(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => true]));
        $s = Supplier::create(['name' => 'PT Fiber', 'is_active' => true]);

        $this->get(route('suppliers.create'))->assertRedirect(route('suppliers.index'));
        $this->get(route('suppliers.index'))->assertOk()->assertSee(route('suppliers.edit', $s));
        $this->get(route('suppliers.edit', $s))->assertOk()->assertSee('PT Fiber');
        $this->put(route('suppliers.update', $s), ['name' => 'PT Fiber Jaya', 'is_active' => '0'])->assertRedirect(route('suppliers.index'));
        $this->assertFalse($s->fresh()->is_active);
        $this->assertSame('PT Fiber Jaya', $s->fresh()->name);

        DB::table('purchase_orders')->insert(['po_number' => 'PO-1', 'supplier_id' => $s->id, 'date' => now()->toDateString(), 'created_by' => auth()->id(),
            'created_at' => now(), 'updated_at' => now()]);
        $this->delete(route('suppliers.destroy', $s))->assertSessionHas('error');
        $this->assertNotNull($s->fresh());

        $unused = Supplier::create(['name' => 'Tidak Dipakai', 'is_active' => true]);
        $this->delete(route('suppliers.destroy', $unused))->assertSessionHas('success');
        $this->assertNull($unused->fresh());
    }

    public function test_terbilang_has_no_leading_or_double_spaces(): void
    {
        $this->assertSame('satu juta dua ratus lima puluh ribu', AccountingService::terbilang(1250000));
        $this->assertSame('Seratus lima puluh ribu', ucfirst(AccountingService::terbilang(150000.75)));
        $this->assertSame('enam ratus enam puluh lima', AccountingService::terbilang(665));
        $this->assertSame('dua milyar lima ratus juta', AccountingService::terbilang(2500000000));
        $this->assertSame('nol', AccountingService::terbilang(0));
    }
}
