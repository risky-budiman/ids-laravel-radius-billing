<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Olt;
use App\Services\Network\SnmpService;
use App\Services\Network\ZteConfigWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dasar tulis SNMP ZTE: pengaman mode uji, satu SET untuk semua nilai, baca ulang, pengembalian & log.
 */
class ZteConfigWriterTest extends TestCase
{
    use RefreshDatabase;

    private const DESC = '.1.3.6.1.4.1.3902.1012.3.28.1.1.3.268502784.99';

    private function olt(): Olt
    {
        return Olt::create(['name' => 'ZTE YABE', 'ip_address' => '10.0.0.30', 'snmp_port' => 161, 'snmp_version' => 2,
            'snmp_read_community' => 'r', 'snmp_write_community' => 'w', 'olt_type' => 'ZTE_C320', 'is_active' => true]);
    }

    /** Agen SNMP palsu: SET mengubah $values kecuali OID di $ignored (meniru OLT yang menerima tapi tidak menerapkan). */
    private function agent(array $values, array $ignored = [], ?string $reject = null): SnmpService
    {
        return new class($values, $ignored, $reject) extends SnmpService {
            public array $sets = [];
            public function __construct(public array $values, private array $ignored, private ?string $reject) { parent::__construct('127.0.0.1'); }
            public function getSafe(string $oid) { return $this->values[$oid] ?? null; }
            public function setMany(array $varbinds): void
            {
                if ($this->reject) {
                    throw new \RuntimeException($this->reject);
                }
                $this->sets[] = $varbinds;
                foreach ($varbinds as [$oid, , $value]) {
                    if (! in_array($oid, $this->ignored, true)) {
                        $this->values[$oid] = $value;
                    }
                }
            }
        };
    }

    private function enable(array $testOnus = ['1:1/1/7:99']): void
    {
        config(['zte.write_enabled' => true, 'zte.write_test_only' => true, 'zte.write_test_onus' => $testOnus]);
    }

    public function test_guards(): void
    {
        $olt = $this->olt();
        $w = new ZteConfigWriter($olt, $this->agent([]), $this->agent([]));

        config(['zte.write_enabled' => false]);
        $this->assertFalse($w->onuAllowed(1, 1, 7, 99)[0], 'Saklar utama mati = semua ditolak');

        $this->enable(["{$olt->id}:1/1/7:99"]);
        $this->assertTrue($w->onuAllowed(1, 1, 7, 99)[0]);
        $this->assertFalse($w->onuAllowed(1, 1, 7, 98)[0], 'ONU pelanggan di sebelahnya ditolak');
        $otherOlt = Olt::create(['name' => 'ZTE lain', 'ip_address' => '10.0.0.31', 'olt_type' => 'ZTE_C320', 'is_active' => true]);
        $this->assertFalse((new ZteConfigWriter($otherOlt, $this->agent([]), $this->agent([])))->onuAllowed(1, 1, 7, 99)[0],
            'Posisi sama di OLT lain bukan ONU uji');
        $this->assertTrue($w->profileAllowed('UJI-5Mbps')[0]);
        $this->assertFalse($w->profileAllowed('BroadBand_5Mbps')[0], 'Profil produksi ditolak di mode uji');

        config(['zte.write_test_only' => false]);
        $this->assertTrue($w->onuAllowed(1, 1, 7, 98)[0]);
    }

    public function test_verified_write_is_logged(): void
    {
        $agent = $this->agent([self::DESC => 'RadbooX']);
        $r = (new ZteConfigWriter($this->olt(), $agent, $agent))->apply(['label' => 'Ubah deskripsi', 'set' => [[self::DESC, 's', 'Uji']]]);

        $this->assertTrue($r['ok']);
        $this->assertSame([self::DESC => 'RadbooX'], $r['before']);
        $this->assertSame('Uji', $agent->values[self::DESC]);
        $this->assertCount(1, $agent->sets, 'Semua nilai dalam satu SET');
        $this->assertSame('zte_write', ActivityLog::latest('id')->first()->action);
    }

    public function test_mismatch_restores_previous_value(): void
    {
        $other = '.1.3.6.1.4.1.3902.1012.3.30.1.1.3.268502784.99.2';
        // OLT menerima SET tapi kolom profil T-CONT tidak berubah → deskripsi yang sudah berubah harus dikembalikan
        $agent = $this->agent([self::DESC => 'RadbooX', $other => '1879048193'], [$other]);
        $r = (new ZteConfigWriter($this->olt(), $agent, $agent))->apply(['label' => 'Dua nilai',
            'set' => [[self::DESC, 's', 'Uji'], [$other, 'i', 1879048194]]]);

        $this->assertFalse($r['ok']);
        $this->assertTrue($r['rolled_back']);
        $this->assertStringContainsString('diharapkan "1879048194", terbaca "1879048193"', $r['message']);
        $this->assertSame('RadbooX', $agent->values[self::DESC], 'Nilai lama dikembalikan');
        $this->assertSame('zte_write_failed', ActivityLog::latest('id')->first()->action);
    }

    public function test_rejected_set_and_dry_run(): void
    {
        $agent = $this->agent([self::DESC => 'RadbooX'], [], 'OLT menolak SET: notWritable');
        $r = (new ZteConfigWriter($this->olt(), $agent, $agent))->apply(['set' => [[self::DESC, 's', 'Uji']]]);
        $this->assertFalse($r['ok']);
        $this->assertSame('OLT menolak SET: notWritable', $r['message']);

        $ok = $this->agent([self::DESC => 'RadbooX']);
        $dry = (new ZteConfigWriter($this->olt(), $ok, $ok))->apply(['set' => [[self::DESC, 's', 'Uji']]], true);
        $this->assertTrue($dry['ok']);
        $this->assertSame([], $ok->sets, 'Simulasi tidak mengirim apa pun');
    }

    public function test_rowstatus_column_is_not_verified(): void
    {
        $rs = '.1.3.6.1.4.1.3902.1012.3.30.1.1.8.268502784.99.4';
        $name = '.1.3.6.1.4.1.3902.1012.3.30.1.1.2.268502784.99.4';
        $agent = $this->agent([], [$rs]);   // RowStatus terbaca lain (1 = active, bukan 4 = createAndGo)
        $r = (new ZteConfigWriter($this->olt(), $agent, $agent))->apply(['set' => [[$name, 's', 'UJI'], [$rs, 'i', 4]], 'rowstatus' => [$rs]]);

        $this->assertTrue($r['ok']);
        $this->assertSame([$name], array_keys($r['after']));
    }
}
