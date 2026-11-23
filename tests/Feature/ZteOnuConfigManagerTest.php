<?php

namespace Tests\Feature;

use App\Models\Olt;
use App\Services\Network\OltGateway;
use App\Services\Network\SnmpService;
use App\Services\Network\ZteConfigService as Z;
use App\Services\Network\ZteConfigWriter;
use App\Services\Network\ZteOids;
use App\Services\Network\ZteOnuConfigManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T-CONT & GEM per ONU ZTE (kolom tulis dari uji di ONU 1/1/7:99 C320 V2.1.0: T-CONT RowStatus 8, GEM RowStatus 10)
 * dan penyebab putus terakhir ONU.
 */
class ZteOnuConfigManagerTest extends TestCase
{
    use RefreshDatabase;

    private const SFX = '268502784.99';

    private SnmpService $agent;

    private function manager(Olt $olt, array $values, string $sn = 'HWTCC11E56B2'): ZteOnuConfigManager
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
                    if ((int) $v === 6 && preg_match('/^(.*)\.(8|10)\.([\d.]+)$/', $oid, $m)) {
                        foreach (array_keys($this->values) as $k) {
                            if (preg_match('/^' . preg_quote($m[1], '/') . '\.\d+\.' . preg_quote($m[3], '/') . '$/', $k)) unset($this->values[$k]);
                        }
                        continue;
                    }
                    $this->values[$oid] = (int) $v === 4 && preg_match('/\.(8|10)\.[\d.]+$/', $oid) ? 1 : $v;
                }
            }
        };
        $gateway = new class($olt, $sn) extends OltGateway {
            public function __construct(Olt $olt, private string $sn) { parent::__construct($olt); }
            public function serialAt(int $shelf, int $slot, int $port, int $onuId): ?string { return $this->sn; }
        };

        return new ZteOnuConfigManager($olt, new ZteConfigWriter($olt, $this->agent, $this->agent), new Z($this->agent), $gateway);
    }

    private function onuRows(): array
    {
        $b = Z::PROFILE_BASE;
        $t = Z::ONU_TCONT;
        $g = Z::ONU_GEM;
        $s = self::SFX;

        return [
            Z::TCONT_PROFILE . '.2.' . ($b + 1) => 'default', Z::TCONT_PROFILE . '.2.' . ($b + 2) => 'BroadBand_5Mbps',
            Z::TRAFFIC_PROFILE . '.2.' . ($b + 1) => 'default', Z::TRAFFIC_PROFILE . '.2.' . ($b + 2) => '5Mbps',
            "{$t}.2.{$s}.2" => 'PPPoE', "{$t}.3.{$s}.2" => $b + 1, "{$t}.8.{$s}.2" => 1,
            "{$g}.2.{$s}.2" => 'PPPoE', "{$g}.4.{$s}.2" => 2, "{$g}.6.{$s}.2" => $b + 1, "{$g}.7.{$s}.2" => $b + 1, "{$g}.10.{$s}.2" => 1,
        ];
    }

    private function olt(): Olt
    {
        $olt = Olt::create(['name' => 'ZTE YABE', 'ip_address' => '10.0.0.30', 'snmp_port' => 161, 'snmp_version' => 2,
            'snmp_read_community' => 'r', 'snmp_write_community' => 'w', 'olt_type' => 'ZTE_C320', 'is_active' => true]);
        config(['zte.write_enabled' => true, 'zte.write_test_only' => true, 'zte.write_test_onus' => ["{$olt->id}:1/1/7:99"]]);

        return $olt;
    }

    public function test_change_profiles_add_and_remove_service(): void
    {
        $m = $this->manager($this->olt(), $this->onuRows());
        $s = self::SFX;
        $b = Z::PROFILE_BASE;

        $this->assertTrue($m->setTcontProfile('1/1/7:99', 'HWTCC11E56B2', 2, 'BroadBand_5Mbps')['ok']);
        $this->assertSame($b + 2, $this->agent->values[Z::ONU_TCONT . ".3.{$s}.2"]);
        $this->assertTrue($m->setGemTraffic('1/1/7:99', 'HWTCC11E56B2', 2, '5Mbps', 'default')['ok']);
        $this->assertSame([$b + 2, $b + 1], [$this->agent->values[Z::ONU_GEM . ".6.{$s}.2"], $this->agent->values[Z::ONU_GEM . ".7.{$s}.2"]]);

        $r = $m->addService('1/1/7:99', 'HWTCC11E56B2', 'UJI', 'BroadBand_5Mbps', '5Mbps');
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertStringContainsString('T-CONT 1 + GEM 1', $r['message'], 'Nomor kosong terkecil');
        $gemSet = end($this->agent->sets);
        $this->assertSame([Z::ONU_GEM . ".10.{$s}.1", 'i', 4], end($gemSet), 'RowStatus GEM = kolom 10 (bukan 11)');
        $this->assertSame(1, $this->agent->values[Z::ONU_GEM . ".4.{$s}.1"], 'GEM di T-CONT baru');

        $r = $m->removeGem('1/1/7:99', 'HWTCC11E56B2', 1);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertStringContainsString('T-CONT 1 dihapus', $r['message'], 'T-CONT yatim ikut dihapus');
        $this->assertNull($this->agent->getSafe(Z::ONU_TCONT . ".2.{$s}.1"));
        $this->assertSame('PPPoE', $this->agent->getSafe(Z::ONU_TCONT . ".2.{$s}.2"), 'Layanan lain utuh');
    }

    public function test_guards(): void
    {
        $olt = $this->olt();
        $m = $this->manager($olt, $this->onuRows());
        $this->assertStringContainsString('Mode uji', $m->setTcontProfile('1/1/7:98', 'X', 2, 'default')['message']);
        $this->assertStringContainsString('tidak ada di OLT', $m->setTcontProfile('1/1/7:99', 'HWTCC11E56B2', 2, 'TIDAK-ADA')['message']);
        $this->assertStringContainsString('tidak ada di ONU', $m->setGemTraffic('1/1/7:99', 'HWTCC11E56B2', 7, 'default', 'default')['message']);

        $wrongSn = $this->manager($olt, $this->onuRows(), 'HWTC00000000');
        $this->assertStringContainsString('bukan HWTCC11E56B2', $wrongSn->setTcontProfile('1/1/7:99', 'HWTCC11E56B2', 2, 'default')['message']);
        $this->assertSame([], $this->agent->sets);
    }

    public function test_service_port_index_and_columns(): void
    {
        // Dari OLT asli: 1/1/1:1 vport 1 = 0xA0000000, 1/1/1:2 = 0xA0000100, ONU uji 1/1/7:99 vport 3 = 0xA0066202
        $this->assertSame(0xA0000000, ZteOids::vportIfIndex(1, 1, 1, 1));
        $this->assertSame(0xA0000100, ZteOids::vportIfIndex(1, 1, 2, 1));
        $this->assertSame(0xA0066202, ZteOids::vportIfIndex(1, 7, 99, 3));
        $this->assertNull(ZteOids::vportIfIndex(2, 1, 1, 1), 'Slot lain belum terverifikasi');

        $rows = $this->onuRows() + [
            Z::ONU_VPORT . '.2.' . self::SFX . '.3' => 'vport3',
            Z::VLAN . '.2.222' => 'Hotspot', Z::VLAN . '.2.1000' => 'VLAN1000',
            Z::SERVICE_PORT . '.3.' . 0xA0066202 . '.3' => 'Hotspot', Z::SERVICE_PORT . '.14.' . 0xA0066202 . '.3' => 222, Z::SERVICE_PORT . '.15.' . 0xA0066202 . '.3' => 222,
        ];
        $m = $this->manager($this->olt(), $rows);

        $this->assertStringContainsString('harus sama', $m->addServicePort('1/1/7:99', 'HWTCC11E56B2', 3, 'UJI', 1000, 1001)['message']);
        $this->assertStringContainsString('belum dibuat di OLT', $m->addServicePort('1/1/7:99', 'HWTCC11E56B2', 3, 'UJI', 4000, 4000)['message'],
            'VLAN baru tidak boleh tercipta otomatis lewat service-port');
        $this->assertSame([], $this->agent->sets);

        $r = $m->addServicePort('1/1/7:99', 'HWTCC11E56B2', 3, 'UJI', 1000, 1000);
        $this->assertTrue($r['ok'], $r['message']);
        $set = array_column($this->agent->sets[0], 2, 0);
        $x = 0xA0066202 . '.4';   // nomor berikutnya setelah 3
        $this->assertSame([1000, 1000, 1000, 4], [$set[Z::SERVICE_PORT . ".14.{$x}"], $set[Z::SERVICE_PORT . ".15.{$x}"], $set[Z::SERVICE_PORT . ".9.{$x}"], $set[Z::SERVICE_PORT . ".100.{$x}"]]);
        $this->assertArrayNotHasKey(Z::SERVICE_PORT . ".6.{$x}", $set, 'Kolom 6 ditolak OLT bila ditulis');
    }

    public function test_down_cause_and_olt_time(): void
    {
        $this->assertSame('Dying gasp — listrik ONU mati', ZteOids::downCause(9));
        $this->assertStringStartsWith('LOS', ZteOids::downCause(2));
        $this->assertNull(ZteOids::downCause(1), 'Belum pernah putus');
        $this->assertSame('Putus (kode 6)', ZteOids::downCause(6), 'Kode belum terkonfirmasi tidak ditebak');
        $this->assertNull(ZteOids::oltTime('2002-03-22 16:20:58'), 'Jam OLT belum diatur');
        $this->assertSame('2026-11-21 10:00:00', ZteOids::oltTime('2026-11-21 10:00:00'));
    }

    public function test_zte_reboot_is_disabled_with_reason(): void
    {
        $olt = $this->olt();
        $port = \App\Models\OltPonPort::create(['olt_id' => $olt->id, 'slot' => 1, 'pon_port' => 7, 'status' => 'active']);
        $admin = \App\Models\User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        \Illuminate\Support\Facades\Cache::put("olt_port_data_{$port->id}", [], 60);

        $caps = $this->actingAs($admin)->getJson(route('olts.get-port-data', [$olt, $port]))->json('capabilities');
        $this->assertFalse($caps['reboot']);
        $this->assertStringContainsString('belum terverifikasi', $caps['reboot_hint']);
        $this->assertTrue($caps['zte_config_write']);
    }
}
