<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Kelola staf dari aplikasi staf: aturan sama dengan halaman web (StaffAccountService). */
class AdminApiStaffManagementTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role, array $extra = []): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true] + $extra);
    }

    public function test_list_shows_only_staff_with_role_options(): void
    {
        $root = $this->staff('administrator');
        $this->staff('teknisi', ['name' => 'Budi', 'is_sales' => true]);
        $this->staff('customer', ['name' => 'Pelanggan Portal']);
        Sanctum::actingAs($root);

        $res = $this->getJson('/api/v1/admin/admin/users')->assertOk();
        $names = collect($res->json('users'))->pluck('name');
        $this->assertContains('Budi', $names);
        $this->assertNotContains('Pelanggan Portal', $names);
        $budi = collect($res->json('users'))->firstWhere('name', 'Budi');
        $this->assertTrue($budi['is_sales']);
        $this->assertTrue($budi['can_be_sales']);
        $this->assertContains('finance', collect($res->json('roles'))->pluck('code'));
    }

    public function test_update_follows_web_rules(): void
    {
        $root = $this->staff('administrator');
        $tek = $this->staff('teknisi', ['email' => 'tek@kantor.id']);
        Sanctum::actingAs($root);

        $this->putJson("/api/v1/admin/admin/users/{$tek->id}", [
            'name' => 'Teknisi Baru', 'email' => 'tek@kantor.id', 'role' => 'supervisor', 'is_sales' => true, 'password' => 'sandi-baru-123',
        ])->assertOk();
        $tek->refresh();
        $this->assertSame(['Teknisi Baru', 'supervisor', true], [$tek->name, $tek->role, (bool) $tek->is_sales]);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('sandi-baru-123', $tek->password));

        // Sales tidak bisa ditandai "juga sales"; sandi kosong = tidak diganti
        $this->putJson("/api/v1/admin/admin/users/{$tek->id}", ['name' => 'X', 'email' => 'tek@kantor.id', 'role' => 'sales', 'is_sales' => true])->assertOk();
        $this->assertFalse((bool) $tek->fresh()->is_sales);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('sandi-baru-123', $tek->fresh()->password));

        // Administrator aktif terakhir tidak bisa diturunkan; role sendiri tidak berubah
        $this->putJson("/api/v1/admin/admin/users/{$root->id}", ['name' => 'Root', 'email' => $root->email, 'role' => 'admin'])->assertOk();
        $this->assertSame('administrator', $root->fresh()->role);
    }

    public function test_delete_toggle_and_reset_sessions(): void
    {
        $root = $this->staff('administrator');
        $cs = $this->staff('cs');
        $token = $cs->createToken('app')->plainTextToken;
        Sanctum::actingAs($root);

        $this->postJson("/api/v1/admin/admin/users/{$root->id}/toggle-status")->assertStatus(422);
        $this->postJson("/api/v1/admin/admin/users/{$cs->id}/toggle-status")->assertOk()->assertJson(['is_active' => false]);

        $this->postJson("/api/v1/admin/admin/users/{$cs->id}/reset-sessions")->assertOk();
        $this->assertSame(0, $cs->tokens()->count());

        $this->deleteJson("/api/v1/admin/admin/users/{$root->id}")->assertStatus(422);
        $this->deleteJson("/api/v1/admin/admin/users/{$cs->id}")->assertOk();
        $this->assertNull(User::find($cs->id));
        $this->assertNotEmpty($token);
    }

    public function test_only_administrator_manages_staff(): void
    {
        $tek = $this->staff('teknisi');
        Sanctum::actingAs($this->staff('admin'));
        $this->putJson("/api/v1/admin/admin/users/{$tek->id}", ['name' => 'X', 'email' => 'x@x.id', 'role' => 'teknisi'])->assertForbidden();
        $this->deleteJson("/api/v1/admin/admin/users/{$tek->id}")->assertForbidden();
    }
}
