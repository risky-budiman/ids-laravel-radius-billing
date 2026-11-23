<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Services\Network\ZteOids;
use FreeDSx\Snmp\Message\Request\MessageRequest;
use FreeDSx\Snmp\Message\Response\MessageResponseV2;
use FreeDSx\Snmp\Oid;
use FreeDSx\Snmp\OidList;
use FreeDSx\Snmp\Protocol\SnmpEncoder;
use FreeDSx\Snmp\Request\GetBulkRequest;
use FreeDSx\Snmp\Request\GetNextRequest;
use FreeDSx\Snmp\Request\GetRequest;
use FreeDSx\Snmp\Request\SetRequest;
use FreeDSx\Snmp\Response\Response;
use FreeDSx\Snmp\Value\AbstractValue;
use FreeDSx\Snmp\Value\IntegerValue;
use FreeDSx\Snmp\Value\StringValue;
use FreeDSx\Snmp\Value\TimeTicksValue;
use Illuminate\Console\Command;

/**
 * OLT ZTE C320 tiruan (agen SNMP v2c) untuk uji lokal tanpa OLT asli.
 *
 * Data mengikuti MIB ZTE C300/C320: tabel ONU berindeks ifIndex.onuId (gpon-olt_1/1/1 = 268501248), SN 8 byte
 * biner, Rx optik ONU ber-indeks ifIndex.onuId.1 dengan dBm = nilai × 0,002 − 30, satu ONU belum terdaftar.
 * Nama ONU diambil dari username pelanggan (agar pencocokan NOC bisa diuji). SET reboot dicatat di layar.
 *
 *   php artisan olt:simulate-zte            → 127.0.0.1:1161, community "public"
 *   Lalu tambah OLT: IP 127.0.0.1, port SNMP 1161, v2c, tipe ZTE ZXA10 C320.
 */
class ZteOltSimulatorCommand extends Command
{
    protected $signature = 'olt:simulate-zte {--host=127.0.0.1} {--port=1161} {--community=public}
        {--write-community=private} {--onus=6 : ONU per port (port 1 & 2)}';

    protected $description = 'Jalankan OLT ZTE C320 tiruan (SNMP v2c) untuk uji lokal';

    /** @var array<string, AbstractValue> OID tanpa titik depan => nilai, terurut */
    private array $mib = [];

    /** @var list<string> */
    private array $order = [];

    private float $startedAt;

    public function handle(): int
    {
        $this->startedAt = microtime(true);
        $this->buildMib();

        $addr = 'udp://' . $this->option('host') . ':' . (int) $this->option('port');
        $socket = @stream_socket_server($addr, $errno, $errstr, STREAM_SERVER_BIND);
        if (! $socket) {
            $this->error("Tidak bisa membuka {$addr}: {$errstr}");

            return self::FAILURE;
        }

        $this->info("OLT ZTE C320 tiruan berjalan di {$addr} (community baca \"{$this->option('community')}\", tulis \"{$this->option('write-community')}\").");
        $this->line('Tambah OLT di aplikasi: IP ' . $this->option('host') . ', port SNMP ' . (int) $this->option('port') . ', SNMP v2c, tipe ZTE ZXA10 C320.');
        $this->line(count($this->mib) . ' OID dimuat. Ctrl+C untuk berhenti.');

        $encoder = new SnmpEncoder();
        while (true) {
            $packet = stream_socket_recvfrom($socket, 65535, 0, $peer);
            if ($packet === false || $packet === '') {
                continue;
            }
            try {
                $request = MessageRequest::fromAsn1($encoder->decode($packet));
                $response = $this->respond($request);
                if ($response) {
                    stream_socket_sendto($socket, $encoder->encode($response->toAsn1()), 0, $peer);
                }
            } catch (\Throwable $e) {
                $this->warn('Paket diabaikan: ' . $e->getMessage());
            }
        }
    }

    private function respond($message): ?MessageResponseV2
    {
        $community = $message->getCommunity();
        $pdu = $message->getRequest();
        $isSet = $pdu instanceof SetRequest;
        if ($community !== ($isSet ? $this->option('write-community') : $this->option('community'))) {
            $this->warn("Community salah: \"{$community}\"");

            return null;   // seperti OLT asli: tidak menjawab
        }

        $out = [];
        if ($pdu instanceof GetBulkRequest) {
            foreach ($pdu->getOids() as $oid) {
                $cursor = $oid->getOid();
                for ($i = 0; $i < max(1, $pdu->getMaxRepetitions()); $i++) {
                    $next = $this->next($cursor);
                    $out[] = $next;
                    if ($next->isEndOfMibView()) {
                        break;
                    }
                    $cursor = $next->getOid();
                }
            }
        } elseif ($pdu instanceof GetNextRequest) {
            foreach ($pdu->getOids() as $oid) {
                $out[] = $this->next($oid->getOid());
            }
        } elseif ($pdu instanceof GetRequest) {
            foreach ($pdu->getOids() as $oid) {
                $key = ltrim($oid->getOid(), '.');
                $out[] = isset($this->mib[$key]) ? new Oid($key, $this->value($key)) : new Oid($key, null, Oid::STATUS_NO_SUCH_INSTANCE);
            }
        } elseif ($isSet) {
            foreach ($pdu->getOids() as $oid) {
                $key = ltrim($oid->getOid(), '.');
                $this->handleSet($key, $oid->getValue()?->getValue());
                $out[] = $oid;
            }
        } else {
            return null;
        }

        return new MessageResponseV2($community, new Response($pdu->getId(), 0, 0, new OidList(...$out)));
    }

    private function handleSet(string $oid, $value): void
    {
        $reboot = ltrim(ZteOids::ONU_REBOOT_OIDS[0], '.') . '.';
        if (str_starts_with($oid, $reboot)) {
            [$ifIndex, $onuId] = array_map('intval', explode('.', substr($oid, strlen($reboot))));
            $p = ZteOids::decodeIfIndex($ifIndex);
            $this->info(sprintf('[%s] REBOOT ONU gpon-onu_%d/%d/%d:%d (nilai %s)', now()->format('H:i:s'), $p['shelf'], $p['slot'], $p['port'], $onuId, json_encode($value)));

            return;
        }
        $this->line("[SET] .{$oid} = " . json_encode($value));
    }

    private function value(string $key): AbstractValue
    {
        if ($key === '1.3.6.1.2.1.1.3.0') {
            return new TimeTicksValue(8640000 * 12 + (int) ((microtime(true) - $this->startedAt) * 100));   // ±12 hari
        }

        return $this->mib[$key];
    }

    /** GETNEXT: OID pertama yang lebih besar dari $oid. */
    private function next(string $oid): Oid
    {
        $want = ltrim($oid, '.');
        $lo = 0;
        $hi = count($this->order);
        while ($lo < $hi) {   // cari indeks pertama yang > $want
            $mid = intdiv($lo + $hi, 2);
            if (self::cmp($this->order[$mid], $want) <= 0) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        if ($lo >= count($this->order)) {
            return new Oid($want, null, Oid::STATUS_END_OF_MIB_VIEW);
        }
        $key = $this->order[$lo];

        return new Oid($key, $this->value($key));
    }

    private static function cmp(string $a, string $b): int
    {
        $x = array_map('intval', explode('.', $a));
        $y = array_map('intval', explode('.', $b));
        for ($i = 0, $n = min(count($x), count($y)); $i < $n; $i++) {
            if ($x[$i] !== $y[$i]) {
                return $x[$i] <=> $y[$i];
            }
        }

        return count($x) <=> count($y);
    }

    private function put(string $oid, AbstractValue $value): void
    {
        $this->mib[ltrim($oid, '.')] = $value;
    }

    /** T-CONT/GEM/vport/WAN satu ONU, bentuk tabel sama dengan C320 V2.1 asli (TR069 + PPPoE + Hotspot). */
    private function onuConfig(string $idx, int $tcontProfile, int $trafficProfile, int $alloc, int $gem): void
    {
        $c = '.1.3.6.1.4.1.3902.1012.3';
        $svc = [1 => ['TR069', 1879048199, 1879048198, 100], 2 => ['PPPoE', $tcontProfile, $trafficProfile, 111], 3 => ['Hotspot', 1879048200, 1879048199, 222]];
        foreach ($svc as $n => [$name, $tp, $gp, $vlan]) {
            $this->put("{$c}.30.1.1.2.{$idx}.{$n}", new StringValue($name));
            $this->put("{$c}.30.1.1.3.{$idx}.{$n}", new IntegerValue($tp));
            $this->put("{$c}.30.1.1.4.{$idx}.{$n}", new IntegerValue($alloc + $n - 1));
            $this->put("{$c}.30.2.1.2.{$idx}.{$n}", new StringValue($name));
            $this->put("{$c}.30.2.1.4.{$idx}.{$n}", new IntegerValue($n));
            $this->put("{$c}.30.2.1.6.{$idx}.{$n}", new IntegerValue($gp));
            $this->put("{$c}.30.2.1.7.{$idx}.{$n}", new IntegerValue($gp));
            $this->put("{$c}.30.2.1.8.{$idx}.{$n}", new IntegerValue($gem + $n - 1));
            $this->put("{$c}.28.10.1.2.{$idx}.{$n}", new StringValue("vport{$n}"));
            $this->put("{$c}.50.21.1.1.1.{$idx}.{$n}", new StringValue($name));
            $this->put("{$c}.50.21.1.1.7.{$idx}.{$n}", new StringValue(pack('n', $vlan) . str_repeat("\0", 22)));
            $this->put("{$c}.50.13.3.1.1.{$idx}.{$n}.{$vlan}", new IntegerValue($vlan));
        }
    }

    /** Profil global seperti di OLT asli. */
    private function profiles(): void
    {
        $c = '.1.3.6.1.4.1.3902.1012.3';
        $base = 0x70000000;
        $tcont = [['default', 1, 10000, 0, 0], ['BroadBand_5Mbps', 4, 0, 0, 5000], ['BroadBand_7Mbps', 4, 0, 0, 7000], ['BroadBand_10Mbps', 4, 0, 0, 10000],
            ['SoHo_10Mbps', 3, 0, 5000, 10000], ['SoHo_20Mbps', 3, 0, 10000, 20000], ['TR069', 4, 0, 0, 10000], ['Hotspot', 4, 0, 0, 100000]];
        foreach ($tcont as $n => [$name, $type, $fixed, $assured, $max]) {
            $i = $base + $n + 1;
            $this->put("{$c}.26.1.1.2.{$i}", new StringValue($name));
            $this->put("{$c}.26.1.1.3.{$i}", new IntegerValue($fixed));
            $this->put("{$c}.26.1.1.4.{$i}", new IntegerValue($assured));
            $this->put("{$c}.26.1.1.5.{$i}", new IntegerValue($max));
            $this->put("{$c}.26.1.1.6.{$i}", new IntegerValue($type));
        }
        foreach ([['default', 9953280], ['5Mbps', 5000], ['7Mbps', 7000], ['10Mbps', 10000], ['20Mbps', 20000], ['TR069', 1000], ['Hotspot', 50000]] as $n => [$name, $rate]) {
            $i = $base + $n + 1;
            $this->put("{$c}.26.2.1.2.{$i}", new StringValue($name));
            $this->put("{$c}.26.2.1.3.{$i}", new IntegerValue($rate));
            $this->put("{$c}.26.2.1.4.{$i}", new IntegerValue($rate));
        }
        foreach (['ALL' => [2, ''], 'ZTE-F401' => [1, '1GE or 1FE'], 'ZTE-F609' => [2, '4FE, 1WiFi'], 'ZTE-F660' => [2, '4GE, 1WiFi']] as $name => [$pon, $desc]) {
            $i = \App\Services\Network\ZteConfigService::encodeName($name);
            $this->put(".1.3.6.1.4.1.3902.1082.500.1.2.2.2.1.2.{$i}", new IntegerValue($pon));
            $this->put(".1.3.6.1.4.1.3902.1082.500.1.2.2.2.1.3.{$i}", new StringValue($desc));
        }
        foreach ([1 => 'VLAN0001', 5 => 'MGMT', 100 => 'TR069', 111 => 'PPPoE', 222 => 'Hotspot'] as $vid => $name) {
            $this->put(".1.3.6.1.4.1.3902.1015.20.2.1.2.{$vid}", new StringValue($name));
        }
        foreach (['PPPoE' => [111, 5], 'TR069' => [100, 0], 'Hotspot' => [222, 0]] as $name => [$vid, $prio]) {
            $i = \App\Services\Network\ZteConfigService::encodeName($name);
            $this->put("{$c}.50.20.15.1.3.{$i}", new IntegerValue($vid));
            $this->put("{$c}.50.20.15.1.4.{$i}", new IntegerValue($prio));
        }
    }

    private function buildMib(): void
    {
        $this->put('.1.3.6.1.2.1.1.1.0', new StringValue('C320 Version V2.1.0 Software, Copyright (c) by ZTE Corporation Compiled (SIMULATOR)'));
        $this->put('.1.3.6.1.2.1.1.3.0', new TimeTicksValue(0));
        $this->put('.1.3.6.1.2.1.1.5.0', new StringValue('ZTE-C320-SIM'));

        // Antarmuka: 16 port GPON slot 1 + uplink (tidak boleh terdeteksi sebagai port PON) + antarmuka ONU
        $ifName = '.1.3.6.1.2.1.31.1.1.1.1';
        $ifOper = '.1.3.6.1.2.1.2.2.1.8';
        for ($p = 1; $p <= 16; $p++) {
            $if = ZteOids::ifIndex(1, 1, $p);
            $this->put("{$ifName}.{$if}", new StringValue("gpon-olt_1/1/{$p}"));
            $this->put("{$ifOper}.{$if}", new IntegerValue($p <= 2 ? 1 : 2));
        }
        $this->put("{$ifName}.270532864", new StringValue('gei_1/4/1'));
        $this->put("{$ifOper}.270532864", new IntegerValue(1));
        $this->put("{$ifName}.285278465", new StringValue('gpon-onu_1/1/1:1'));
        $this->put("{$ifOper}.285278465", new IntegerValue(1));

        // CPU per kartu
        $this->put('.1.3.6.1.4.1.3902.1015.2.1.1.3.1.9.1.1.1', new IntegerValue(0));
        $this->put('.1.3.6.1.4.1.3902.1015.2.1.1.3.1.9.1.1.3', new IntegerValue(17));
        $this->put('.1.3.6.1.4.1.3902.1015.2.1.3.2.0', new IntegerValue(41));

        $names = Customer::query()->whereNotNull('username')->orderBy('id')->limit(2 * (int) $this->option('onus'))->pluck('username')
            ->map(fn ($u) => explode('@', (string) $u)[0])->values()->all();

        // Kode fase C320 V2.1 (terverifikasi di OLT asli): 3 = working, 1 = LOS, 4 = dying gasp, 6 = offline
        $profile = [[3, 4316], [3, 3900], [1, 65535], [3, 2950], [4, 65535], [6, 65535], [3, 4700], [3, 3400]];
        $types = ['ZTE-F609', 'ZTE-F660', 'ZTE-F670L', 'ZTE-F609V5'];
        $i = 0;
        for ($port = 1; $port <= 2; $port++) {
            $if = ZteOids::ifIndex(1, 1, $port);
            for ($onu = 1; $onu <= (int) $this->option('onus'); $onu++, $i++) {
                [$phase, $rx] = $profile[$i % count($profile)];
                $sn = 'ZTEG' . pack('N', 0xC0A10000 + $i);   // 8 byte biner seperti OLT asli
                $name = $names[$i] ?? sprintf('pelanggan%03d', $i + 1);
                $idx = "{$if}.{$onu}";
                $this->put(".1.3.6.1.4.1.3902.1012.3.28.1.1.1.{$idx}", new StringValue($types[$i % count($types)]));
                $this->put(".1.3.6.1.4.1.3902.1012.3.28.1.1.2.{$idx}", new StringValue($name));
                $this->put(".1.3.6.1.4.1.3902.1012.3.28.1.1.3.{$idx}", new StringValue("Simulasi port {$port} ONU {$onu}"));
                $this->put(".1.3.6.1.4.1.3902.1012.3.28.1.1.5.{$idx}", new StringValue($sn));
                $this->put(".1.3.6.1.4.1.3902.1012.3.28.2.1.4.{$idx}", new IntegerValue($phase));
                $this->put(".1.3.6.1.4.1.3902.1012.3.50.12.1.1.10.{$idx}.1", new IntegerValue($rx));
                $this->put(".1.3.6.1.4.1.3902.1012.3.11.4.1.2.{$idx}", new IntegerValue($phase === 3 ? 350 + 137 * $onu : 0));
                $this->onuConfig($idx, ($i % 2) ? 1879048196 : 1879048194, ($i % 2) ? 1879048196 : 1879048194, 256 + 3 * $i, 129 + 3 * $i);
            }
        }
        $this->profiles();

        // Satu ONU belum terdaftar di port 1
        $this->put('.1.3.6.1.4.1.3902.1012.3.13.3.1.2.' . ZteOids::ifIndex(1, 1, 1) . '.1', new StringValue('ZTEG' . pack('N', 0xDEADBEEF)));

        $this->order = array_keys($this->mib);
        usort($this->order, [self::class, 'cmp']);
    }
}
