<?php

namespace Tests\Feature;

use App\Models\Olt;
use App\Models\User;
use App\Services\Network\SnmpService;
use App\Services\Network\ZteConfigService as Z;
use App\Services\Network\ZteConfigWriter;
use App\Services\Network\ZteProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Profil ZTE: kolom tulis sesuai hasil uji di C320 V2.1.0 asli (T-CONT RowStatus kolom 8, profil VLAN kolom 50).
 */
class ZteProfileManagerTest extends TestCase
{
    use RefreshDatabase;

    private SnmpService $agent;

    private function olt(): Olt
    {
        return Olt::create(['name' => 'ZTE YABE', 'ip_address' => '10.0.0.30', 'snmp_port' => 161, 'snmp_version' => 2,
            'snmp_read_community' => 'r', 'snmp_write_community' => 'w', 'olt_type' => 'ZTE_C320', 'is_active' => true]);
    }

    /** Agen palsu yang meniru RowStatus: 4 = buat baris (aktif), 6 = hapus semua kolom baris itu. */
    private function manager(Olt $olt, array $values = []): ZteProfileManager
    {
        $this->agent = new class($values) extends SnmpService {
            public array $sets = [];
            public function __construct(public array $values) { parent::__construct('127.0.0.1'); }
            public function getSafe(string $oid) { return $this->values[$oid] ?? null; }
            public function walkSafe(string $oid): array { return array_filter($this->values, fn ($k) => str_starts_with($k, $oid . '.'), ARRAY_FILTER_USE_KEY); }
            public function setMany(array $varbinds): void
            {
                $this->sets[] = $varbinds;
                foreach ($varbinds as [$oid, , $v]) {
                    if (preg_match('/^(.*)\.(8|50|6)\.([\d.]+)$/', $oid, $m) && (int) $v === 6) {
                        foreach (array_keys($this->values) as $k) {
                            if (preg_match('/^' . preg_quote($m[1], '/') . '\.\d+\.' . preg_quote($m[3], '/') . '$/', $k)) unset($this->values[$k]);
                        }
                        continue;
                    }
                    $this->values[$oid] = (int) $v === 4 && preg_match('/\.(8|50)\.[\d.]+$/', $oid) ? 1 : $v;
                }
            }
        };

        return new ZteProfileManager($olt, new ZteConfigWriter($olt, $this->agent, $this->agent), new Z($this->agent));
    }

    private function realProfiles(): array
    {
        $t = Z::TCONT_PROFILE;
        $b = Z::PROFILE_BASE;

        return [
            "{$t}.2." . ($b + 1) => 'default', "{$t}.6." . ($b + 1) => 1, "{$t}.8." . ($b + 1) => 1,
            "{$t}.2." . ($b + 2) => 'BroadBand_5Mbps', "{$t}.5." . ($b + 2) => 5000, "{$t}.6." . ($b + 2) => 4, "{$t}.8." . ($b + 2) => 1,
            "{$t}.2." . ($b + 9) => 'UJI-DIPAKAI', "{$t}.5." . ($b + 9) => 5000, "{$t}.6." . ($b + 9) => 4, "{$t}.8." . ($b + 9) => 1,
            // T-CONT ONU 1/1/7:99 memakai UJI-DIPAKAI
            Z::ONU_TCONT . '.3.268502784.99.2' => $b + 9,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['zte.write_enabled' => true, 'zte.write_test_only' => true, 'zte.test_profile_prefix' => 'UJI-']);
    }

    public function test_create_update_delete_tcont_uses_free_index_and_rowstatus(): void
    {
        $olt = $this->olt();
        $m = $this->manager($olt, $this->realProfiles());

        $r = $m->saveTcont(null, 'UJI-10Mbps', 4, 0, 0, 10000);
        $this->assertTrue($r['ok'], $r['message']);
        $i = Z::PROFILE_BASE + 3;   // nomor kosong terkecil
        $this->assertSame([[Z::TCONT_PROFILE . ".2.{$i}", 's', 'UJI-10Mbps'], [Z::TCONT_PROFILE . ".3.{$i}", 'i', 0], [Z::TCONT_PROFILE . ".4.{$i}", 'i', 0],
            [Z::TCONT_PROFILE . ".5.{$i}", 'i', 10000], [Z::TCONT_PROFILE . ".6.{$i}", 'i', 4], [Z::TCONT_PROFILE . ".8.{$i}", 'i', 4]], $this->agent->sets[0]);

        $this->assertTrue($m->saveTcont(3, 'UJI-10Mbps', 3, 0, 5000, 10000)['ok']);
        $this->assertSame(5000, $this->agent->values[Z::TCONT_PROFILE . ".4.{$i}"]);
        $this->assertFalse($m->saveTcont(3, 'UJI-lain', 4, 0, 0, 1000)['ok'], 'Nama tidak bisa diganti');

        $this->assertTrue($m->deleteTcont(3)['ok']);
        $this->assertNull($this->agent->getSafe(Z::TCONT_PROFILE . ".2.{$i}"));
    }

    public function test_guards_validation_and_usage(): void
    {
        $m = $this->manager($this->olt(), $this->realProfiles());

        $this->assertStringContainsString('Mode uji', $m->deleteTcont(2)['message'], 'Profil produksi tidak dihapus di mode uji');
        $this->assertStringContainsString('Mode uji', $m->saveTcont(null, 'BroadBand_9Mbps', 4, 0, 0, 9000)['message']);
        $this->assertStringContainsString('masih dipakai 1 T-CONT ONU', $m->deleteTcont(9)['message']);
        $this->assertStringContainsString('Tipe 3', $m->saveTcont(null, 'UJI-X', 3, 0, 5000, 4000)['message']);
        $this->assertStringContainsString('sudah ada', $m->saveTcont(null, 'UJI-DIPAKAI', 4, 0, 0, 1000)['message']);
        $this->assertSame([], $this->agent->sets, 'Tidak ada yang dikirim');

        config(['zte.write_enabled' => false]);
        $this->assertFalse($m->saveTcont(null, 'UJI-Y', 4, 0, 0, 1000)['ok']);
    }

    public function test_vlan_profile_rowstatus_column_50(): void
    {
        $m = $this->manager($this->olt());
        $n = Z::encodeName('UJI-PPPoE');

        $this->assertTrue($m->saveVlanProfile('UJI-PPPoE', 111, 5)['ok']);
        $this->assertSame([Z::VLAN_PROFILE . ".50.{$n}", 'i', 4], end($this->agent->sets[0]));
        $this->assertTrue($m->saveVlanProfile('UJI-PPPoE', 112, 3)['ok']);
        $this->assertSame([[Z::VLAN_PROFILE . ".3.{$n}", 'i', 112], [Z::VLAN_PROFILE . ".4.{$n}", 'i', 3]], $this->agent->sets[1], 'Ubah tanpa membuat ulang');
        $this->assertTrue($m->deleteVlanProfile('UJI-PPPoE')['ok']);
        $this->assertFalse($m->saveVlanProfile('UJI-X', 5000, 0)['ok'], 'VLAN di luar 1–4094');
    }

    public function test_profile_page_and_admin_only_write(): void
    {
        $olt = $this->olt();
        $tech = User::factory()->create(['role' => 'teknisi', 'is_active' => true]);
        $this->actingAs($tech)->post(route('olts.zte-profile', $olt), ['kind' => 'tcont', 'action' => 'delete', 'id' => 2])->assertForbidden();

        $admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $this->actingAs($admin)->post(route('olts.zte-profile', $olt), ['kind' => 'traffic', 'action' => 'save', 'cir' => 1, 'pir' => 1000])
            ->assertRedirect()->assertSessionHas('error');
    }
}
