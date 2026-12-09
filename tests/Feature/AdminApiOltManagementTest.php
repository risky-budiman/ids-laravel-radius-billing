<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Olt;
use App\Models\OltPonPort;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Kelola OLT & ONU dari aplikasi staf: aksi web yang sama (JSON), hak akses sama dengan web. */
class AdminApiOltManagementTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    private function oltBody(array $extra = []): array
    {
        return $extra + ['name' => 'OLT Pusat', 'ip_address' => '10.10.10.2', 'snmp_port' => 161, 'snmp_version' => 2,
            'snmp_read_community' => 'rahasia-baca', 'olt_type' => 'HSGQ_EPON', 'is_active' => true];
    }

    public function test_administrator_manages_olts_from_the_app(): void
    {
        Sanctum::actingAs($this->staff('administrator'));

        $id = $this->postJson('/api/v1/admin/olts', $this->oltBody())->assertCreated()->json('olt_id');
        $olt = Olt::findOrFail($id);
        $this->assertSame('rahasia-baca', $olt->snmp_read_community);

        $list = $this->getJson('/api/v1/admin/olts')->assertOk();
        $this->assertSame('OLT Pusat', $list->json('olts.0.name'));
        $this->assertContains('HSGQ_EPON', collect($list->json('olt_types'))->pluck('code'));

        $show = $this->getJson("/api/v1/admin/olts/{$id}")->assertOk();
        $this->assertArrayNotHasKey('snmp_read_community', $show->json('olt'));   // kredensial tidak dikirim
        $this->assertFalse($show->json('capabilities.allow'));                    // HSGQ tanpa akses web

        // Community kosong saat ubah = tetap memakai yang lama
        $this->putJson("/api/v1/admin/olts/{$id}", $this->oltBody(['name' => 'OLT Utama', 'snmp_read_community' => '']))->assertOk();
        $this->assertSame(['OLT Utama', 'rahasia-baca'], [$olt->fresh()->name, $olt->fresh()->snmp_read_community]);

        // Tidak bisa dihapus selama masih dipakai pelanggan
        Customer::factory()->create(['olt_id' => $id]);
        $this->deleteJson("/api/v1/admin/olts/{$id}")->assertStatus(422)->assertJsonPath('success', false);
        Customer::where('olt_id', $id)->update(['olt_id' => null]);
        $this->deleteJson("/api/v1/admin/olts/{$id}")->assertOk();
        $this->assertNull(Olt::find($id));
    }

    public function test_onu_actions_explain_missing_web_access(): void
    {
        Sanctum::actingAs($this->staff('administrator'));
        $olt = Olt::create($this->oltBody());
        $port = OltPonPort::create(['olt_id' => $olt->id, 'slot' => 0, 'pon_port' => 1, 'status' => 'active']);

        $this->getJson("/api/v1/admin/olts/{$olt->id}/ports/{$port->id}/pending")->assertStatus(422);
        $this->postJson("/api/v1/admin/olts/{$olt->id}/ports/{$port->id}/reboot", ['index' => '0/1:1', 'sn' => 'E8:68:19:02:FF:70'])
            ->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_linking_rows_from_last_port_scan(): void
    {
        Sanctum::actingAs($this->staff('administrator'));
        $olt = Olt::create($this->oltBody());
        $port = OltPonPort::create(['olt_id' => $olt->id, 'slot' => 0, 'pon_port' => 1, 'status' => 'active']);
        $c = Customer::factory()->create(['onu_sn' => 'E8:68:19:02:FF:70']);
        Cache::put("olt_port_data_{$port->id}", [['index' => '0/1:1', 'name' => 'x', 'sn' => 'E8:68:19:02:FF:70', 'status' => 'online', 'signal' => -21.5]]);

        $res = $this->getJson("/api/v1/admin/noc/linking?olt={$olt->id}")->assertOk();
        $this->assertTrue($res->json('scanned'));
        $this->assertSame('suggested', $res->json('rows.0.state'));
        $this->assertSame($c->id, $res->json('rows.0.customer.id'));

        $this->postJson('/api/v1/admin/noc/link-suggested', ['olt_id' => $olt->id])->assertOk()->assertJsonPath('linked', 1);
        $this->assertSame($olt->id, (int) $c->fresh()->olt_id);
    }

    public function test_search_onus_across_ports(): void
    {
        Sanctum::actingAs($this->staff('teknisi'));
        $olt = Olt::create($this->oltBody());
        $p1 = OltPonPort::create(['olt_id' => $olt->id, 'slot' => 0, 'pon_port' => 1, 'status' => 'active']);
        OltPonPort::create(['olt_id' => $olt->id, 'slot' => 0, 'pon_port' => 2, 'status' => 'active']);
        $c = Customer::factory()->create(['onu_sn' => 'E8:68:19:02:FF:70', 'name' => 'Budi Santoso']);
        Cache::put("olt_port_data_{$p1->id}", [
            ['index' => '1.1.1.1', 'name' => 'onu-a', 'sn' => 'E8:68:19:02:FF:70', 'status' => 'online', 'signal' => -21.5],
            ['index' => '1.1.1.2', 'name' => 'onu-b', 'sn' => 'AA:BB:CC:DD:EE:FF', 'status' => 'offline', 'signal' => 'N/A'],
        ]);

        $res = $this->getJson("/api/v1/admin/olts/{$olt->id}/onus/search?q=budi")->assertOk();
        $this->assertCount(1, $res->json('onus'));
        $this->assertSame([$p1->id, $c->id], [$res->json('onus.0.port_id'), $res->json('onus.0.customer.id')]);
        $this->assertSame(['PON 0/2'], $res->json('unscanned'));

        $this->assertCount(1, $this->getJson("/api/v1/admin/olts/{$olt->id}/onus/search?q=aabbcc")->json('onus'));   // MAC tanpa titik dua
        $this->assertCount(2, $this->getJson("/api/v1/admin/olts/{$olt->id}/onus/search")->json('onus'));
    }

    public function test_teknisi_views_but_cannot_change_olts(): void
    {
        $olt = Olt::create($this->oltBody());
        Sanctum::actingAs($this->staff('teknisi'));

        $this->getJson('/api/v1/admin/olts')->assertOk();
        $this->getJson("/api/v1/admin/olts/{$olt->id}")->assertOk();
        $this->postJson('/api/v1/admin/olts', $this->oltBody())->assertForbidden();
        $this->deleteJson("/api/v1/admin/olts/{$olt->id}")->assertForbidden();
    }
}
