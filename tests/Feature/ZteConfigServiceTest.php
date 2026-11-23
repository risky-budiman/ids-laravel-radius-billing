<?php

namespace Tests\Feature;

use App\Services\Network\SnmpService;
use App\Services\Network\ZteConfigService;
use Tests\TestCase;

/**
 * Pembacaan konfigurasi ZTE. Data = cuplikan walk C320 V2.1.0 asli (ZTE YABE, ONU 1/1/1:1).
 */
class ZteConfigServiceTest extends TestCase
{
    private function service(array $rows): ZteConfigService
    {
        $snmp = new class($rows) extends SnmpService {
            public function __construct(private array $rows) { parent::__construct('127.0.0.1'); }
            public function walkSafe(string $oid): array
            {
                return array_filter($this->rows, fn ($k) => str_starts_with($k, $oid . '.'), ARRAY_FILTER_USE_KEY);
            }
        };

        return new ZteConfigService($snmp);
    }

    private function realRows(): array
    {
        $t = ZteConfigService::TCONT_PROFILE;
        $g = ZteConfigService::TRAFFIC_PROFILE;
        $o = ZteConfigService::ONU_TYPE;
        $all = ZteConfigService::encodeName('ALL');
        $f401 = ZteConfigService::encodeName('ZTE-F401');
        $vp = ZteConfigService::VLAN_PROFILE;
        $pppoe = ZteConfigService::encodeName('PPPoE');
        $onu = '268501248.1';
        $ot = ZteConfigService::ONU_TCONT;
        $og = ZteConfigService::ONU_GEM;
        $w = ZteConfigService::ONU_WAN;

        return [
            "{$t}.2.1879048194" => 'BroadBand_5Mbps', "{$t}.3.1879048194" => 0, "{$t}.4.1879048194" => 0, "{$t}.5.1879048194" => 5000, "{$t}.6.1879048194" => 4,
            "{$t}.2.1879048198" => 'SoHo_20Mbps', "{$t}.4.1879048198" => 10000, "{$t}.5.1879048198" => 20000, "{$t}.6.1879048198" => 3,
            "{$g}.2.1879048194" => '5Mbps', "{$g}.3.1879048194" => 5000, "{$g}.4.1879048194" => 5000,
            "{$o}.2.{$all}" => 2, "{$o}.3.{$all}" => '', "{$o}.2.{$f401}" => 1, "{$o}.3.{$f401}" => '1GE or 1FE',
            ZteConfigService::VLAN . '.2.111' => 'PPPoE',
            "{$vp}.3.{$pppoe}" => 111, "{$vp}.4.{$pppoe}" => 5,
            "{$ot}.2.{$onu}.2" => 'PPPoE', "{$ot}.3.{$onu}.2" => 1879048194, "{$ot}.4.{$onu}.2" => 257,
            "{$og}.2.{$onu}.2" => 'PPPoE', "{$og}.4.{$onu}.2" => 2, "{$og}.6.{$onu}.2" => 1879048194, "{$og}.7.{$onu}.2" => 1879048194, "{$og}.8.{$onu}.2" => 130,
            "{$w}.1.{$onu}.2" => 'PPPoE', "{$w}.7.{$onu}.2" => "\x00\x6f" . str_repeat("\0", 22),
            ZteConfigService::ONU_PORT_VLAN . ".1.{$onu}.2.111" => 111,
            // ONU lain: tidak boleh ikut
            "{$ot}.2.268501248.2.1" => 'TR069',
        ];
    }

    public function test_profiles_are_decoded(): void
    {
        $p = $this->service($this->realRows())->profiles();

        $this->assertSame(['id' => 2, 'name' => 'BroadBand_5Mbps', 'type' => 4, 'max' => 5000],
            array_intersect_key($p['tcont'][0], array_flip(['id', 'name', 'type', 'max'])));
        $this->assertSame([10000, 20000, 3], [$p['tcont'][1]['assured'], $p['tcont'][1]['max'], $p['tcont'][1]['type']]);
        $this->assertSame(['id' => 2, 'name' => '5Mbps', 'cir' => 5000, 'pir' => 5000], array_diff_key($p['traffic'][0], ['index' => 1]));
        $this->assertSame(['ALL', 'ZTE-F401'], array_column($p['onu_types'], 'name'));
        $this->assertSame('1GE or 1FE', $p['onu_types'][1]['description']);
        $this->assertSame([['vid' => 111, 'name' => 'PPPoE']], $p['vlans']);
        $this->assertSame([['name' => 'PPPoE', 'vid' => 111, 'priority' => 5]], $p['vlan_profiles']);
    }

    public function test_onu_config_resolves_profile_names(): void
    {
        $svc = $this->service($this->realRows());
        $cfg = $svc->onuConfig(268501248, 1, $svc->profiles());

        $this->assertSame([['id' => 2, 'name' => 'PPPoE', 'profile' => 'BroadBand_5Mbps', 'alloc_id' => 257]], $cfg['tconts'], 'ONU 1/1/1:2 tidak ikut');
        $this->assertSame(['tcont' => 2, 'up' => '5Mbps', 'down' => '5Mbps', 'gemport' => 130],
            array_intersect_key($cfg['gems'][0], array_flip(['tcont', 'up', 'down', 'gemport'])));
        $this->assertSame([['id' => 2, 'name' => 'PPPoE', 'vlan' => 111]], $cfg['wans']);
        $this->assertSame([['port' => 2, 'vlan' => 111]], $cfg['port_vlans']);
        $this->assertNull($cfg['ip_hosts'], 'IP host (lambat) hanya dibaca bila diminta');
    }

    public function test_name_index_round_trip(): void
    {
        $this->assertSame('3.65.76.76', ZteConfigService::encodeName('ALL'));
        $this->assertSame('ZTE-F401', ZteConfigService::decodeName(ZteConfigService::encodeName('ZTE-F401')));
        $this->assertSame("\x00\x6f", ZteConfigService::bytes('00 6F'));
    }
}
