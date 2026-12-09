<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\InventoryCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Aksi simpan dari aplikasi staf yang dulu gagal dengan error 500.
 */
class AdminApiWriteFixesTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        return User::factory()->create(['role' => 'administrator', 'is_active' => true]);
    }

    public function test_reopening_a_closed_period_from_the_app_works(): void
    {
        Sanctum::actingAs($this->administrator());
        $period = AccountingPeriod::create([
            'month' => 1, 'year' => 2026, 'is_closed' => true, 'closed_at' => now(),
            'net_profit' => 1000, 'total_assets' => 5000, 'total_liabilities' => 1000, 'total_equity' => 4000,
        ]);

        $this->postJson('/api/v1/admin/accounting/closing/reopen', ['period_id' => $period->id])->assertOk();

        $period->refresh();
        $this->assertFalse((bool) $period->is_closed);
        $this->assertEquals(0, $period->net_profit);
    }

    public function test_inventory_item_needs_a_category_like_the_web(): void
    {
        Sanctum::actingAs($this->administrator());
        $body = ['name' => 'ONU HG8310', 'unit' => 'pcs', 'min_stock' => 1, 'track_serial' => false];

        $this->postJson('/api/v1/admin/inventory', $body)
            ->assertStatus(422)->assertJsonValidationErrors('category_id');

        $category = InventoryCategory::create(['name' => 'Perangkat']);
        $this->postJson('/api/v1/admin/inventory', $body + ['category_id' => $category->id])->assertCreated();
    }
}
