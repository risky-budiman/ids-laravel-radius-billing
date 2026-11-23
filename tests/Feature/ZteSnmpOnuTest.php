<?php

namespace Tests\Feature;

use App\Models\Olt;
use App\Services\Network\OltGateway;
use App\Services\Network\SnmpService;
use App\Services\Network\ZteOids;
use Tests\TestCase;

/**
 * Jalur SNMP OLT ZTE C300/C320. Data = bentuk tabel MIB ZTE (indeks ifIndex.onuId, gpon-olt_1/1/1 = 268501248).
 */
class ZteSnmpOnuTest extends TestCase
{
    private const IF_1_1_1 = 268501248;
    private const IF_1_1_2 = 268501504;

    private function gateway(array $tables): OltGateway
    {
        $olt = new Olt(['name' => 'ZTE', 'ip_address' => '10.0.0.20', 'olt_type' => 'ZTE_C320']);
        $snmp = new class($tables) extends SnmpService {
            public function __construct(private array $tables) { parent::__construct('127.0.0.1'); }
            public function walkSafe(string $oid): array { return $this->tables[$oid] ?? []; }
            public function getSafe(string $oid) { return '1'; }
        };

        return new class($olt, $snmp) extends OltGateway {
            public function __construct(Olt $olt, private SnmpService $fake) { parent::__construct($olt); }
            public function snmp(): SnmpService { return $this->fake; }
        };
    }

    private function tables(): array
    {
        $a = self::IF_1_1_1;
        $b = self::IF_1_1_2;
        $c = '.1.3.6.1.4.1.3902.1012.3.28.1.1';

        return [
            "{$c}.5" => ["{$c}.5.{$a}.1" => 'ZTEG' . "\xC0\xA1\x00\x01", "{$c}.5.{$a}.2" => '5A 54 45 47 C0 A1 00 02', "{$c}.5.{$b}.1" => 'ZTEG' . "\xC0\xA1\x00\x03"],
            "{$c}.1" => ["{$c}.1.{$a}.1" => 'ZTE-F609', "{$c}.1.{$a}.2" => 'ZTE-F660'],
            "{$c}.2" => ["{$c}.2.{$a}.1" => 'budi', "{$c}.2.{$a}.2" => 'sari'],
            "{$c}.3" => ["{$c}.3.{$a}.1" => 'Rumah Budi'],
            '.1.3.6.1.4.1.3902.1012.3.28.2.1.4' => [".1.3.6.1.4.1.3902.1012.3.28.2.1.4.{$a}.1" => 4, ".1.3.6.1.4.1.3902.1012.3.28.2.1.4.{$a}.2" => 2],
            '.1.3.6.1.4.1.3902.1012.3.50.12.1.1.10' => [
                ".1.3.6.1.4.1.3902.1012.3.50.12.1.1.10.{$a}.1.1" => 4316,
                ".1.3.6.1.4.1.3902.1012.3.50.12.1.1.10.{$a}.2.1" => 65535,
            ],
            '.1.3.6.1.4.1.3902.1012.3.11.4.1.2' => [".1.3.6.1.4.1.3902.1012.3.11.4.1.2.{$a}.1" => 1250],
        ];
    }

    public function test_index_decoding(): void
    {
        $this->assertSame(['shelf' => 1, 'slot' => 1, 'port' => 1], ZteOids::decodeIfIndex(self::IF_1_1_1));
        $this->assertSame(['shelf' => 1, 'slot' => 2, 'port' => 1], ZteOids::decodeIfIndex(268566784));
        $this->assertSame(self::IF_1_1_2, ZteOids::ifIndex(1, 1, 2));
        // Tabel optik memakai sub-indeks .1 di belakang — dulu tidak dikenali
        $d = ZteOids::parseOidIndex('.1.3.6.1.4.1.3902.1012.3.50.12.1.1.10.' . self::IF_1_1_1 . '.7.1');
        $this->assertSame([1, 1, 1, 7], [$d['shelf'], $d['slot'], $d['port'], $d['onu_id']]);
        $this->assertSame([1, 1, 7, 5], array_values(array_slice(ZteOids::parseOidIndex('.1.3.6.1.4.1.3902.1012.3.28.1.1.5.1.1.7.5'), 0, 4)));
    }

    public function test_rx_and_serial_conversion(): void
    {
        $this->assertSame(-21.37, ZteOids::rxToDbm(4316, 'onu_rx'));   // 4316 × 0,002 − 30
        $this->assertNull(ZteOids::rxToDbm(65535, 'onu_rx'));
        $this->assertSame('ZTEGC0A10002', ZteOids::parseSn('5A 54 45 47 C0 A1 00 02'));   // Hex-STRING snmpwalk CLI
        $this->assertSame('ZTEGC0A10001', ZteOids::parseSn("ZTEG\xC0\xA1\x00\x01"));
    }

    public function test_onus_on_port_use_correct_columns(): void
    {
        $onus = $this->gateway($this->tables())->getOnusOnPort(1, 1, 1);

        $this->assertCount(2, $onus, 'ONU port 1/1/2 tidak ikut');
        $this->assertSame(['1.1.1.1', 'ZTEGC0A10001', 'budi', 'Rumah Budi', 'ZTE-F609', 'online', -21.37, 1250],
            [$onus[0]['index'], $onus[0]['sn'], $onus[0]['name'], $onus[0]['description'], $onus[0]['type'], $onus[0]['status'], $onus[0]['signal'], $onus[0]['distance']]);
        $this->assertSame(['ZTEGC0A10002', 'sari', 'los', 'LOST'], [$onus[1]['sn'], $onus[1]['name'], $onus[1]['status'], $onus[1]['signal']]);

        $port2 = $this->gateway($this->tables())->getOnusOnPort(1, 1, 2);
        $this->assertSame('offline', $port2[0]['status'], 'Tabel status terbaca tanpa baris ONU ini = offline');
    }

    /** C320 V2.1.0 asli: 726 ONU ber-Rx semuanya berkode fase 3; LOS = 1, dying gasp = 4, offline = 6. */
    public function test_c320_v2_phase_codes_are_detected(): void
    {
        $a = self::IF_1_1_1;
        $p = '.1.3.6.1.4.1.3902.1012.3.28.2.1.4';
        $t = $this->tables();
        $t[$p] = ["{$p}.{$a}.1" => 3, "{$p}.{$a}.2" => 4];

        $onus = $this->gateway($t)->getOnusOnPort(1, 1, 1);
        $this->assertSame(['online', -21.37], [$onus[0]['status'], $onus[0]['signal']]);
        $this->assertSame('dying-gasp', $onus[1]['status']);

        $this->assertSame('v2', ZteOids::detectPhaseScheme(['a' => 3, 'b' => 3, 'c' => 1], ['a' => true, 'b' => true]));
        $this->assertSame('v1', ZteOids::detectPhaseScheme(['a' => 4, 'b' => 2], ['a' => true]));
        $this->assertSame(['online', 'los', 'offline'], [ZteOids::parsePhase(3), ZteOids::parsePhase(1), ZteOids::parsePhase(6)]);
    }

    public function test_registered_onus_are_not_reported_as_unconfigured(): void
    {
        $t = $this->tables();
        $u = '.1.3.6.1.4.1.3902.1012.3.13.3.1.2';
        $t[$u] = ["{$u}." . self::IF_1_1_2 . '.1' => "ZTEG\xDE\xAD\xBE\xEF", "{$u}." . self::IF_1_1_1 . '.1' => "ZTEG\xC0\xA1\x00\x01"];

        $rows = $this->gateway($t)->scanUnconfiguredOnus();
        $this->assertSame([['ZTEGDEADBEEF', 1, 2]], array_map(fn ($r) => [$r['sn'], $r['slot'], $r['port']], $rows));
    }

    public function test_port_discovery_ignores_uplink_and_onu_interfaces(): void
    {
        $n = '.1.3.6.1.2.1.31.1.1.1.1';
        $t = $this->tables() + [$n => ["{$n}.1" => 'gpon-olt_1/1/1', "{$n}.2" => 'gpon-olt_1/1/2', "{$n}.3" => 'gei_1/4/1', "{$n}.4" => 'gpon-onu_1/1/1:1']];

        $ports = $this->gateway($t)->discoverPonPorts();
        $this->assertSame(['1/1/1', '1/1/2'], array_map(fn ($p) => "{$p['shelf']}/{$p['slot']}/{$p['port']}", $ports));
        $this->assertSame('active', $ports[0]['status'], 'Port dengan ONU terdaftar = aktif');
    }

    public function test_native_walk_keeps_binary_serial_bytes(): void
    {
        // SN yang berakhiran byte 0x20 dulu terpotong oleh trim → 7 byte → SN salah
        $rows = SnmpService::numericOidKeys(['.1.3.6.1.4.1.3902.1012.3.28.1.1.5.' . self::IF_1_1_1 . '.1' => "ZTEG\xC0\xA1\x00\x20"]);
        $this->assertSame('ZTEGC0A10020', ZteOids::parseSn(reset($rows)));
    }
}
