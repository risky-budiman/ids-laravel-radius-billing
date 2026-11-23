<?php

namespace App\Services\Network;

use App\Models\Olt;
use Illuminate\Support\Facades\Log;

/**
 * OLT Gateway — Pure SNMP Communication Layer.
 * 
 * Single entry point for all OLT operations.
 * All monitoring, discovery, port scanning, and signal checks use SNMP exclusively.
 * Multi-MIB fallback supports ZTE C300 V1, C320 V2, and Titan C600.
 */
class OltGateway
{
    protected Olt $olt;
    protected ?SnmpService $snmp = null;

    public function __construct(Olt $olt)
    {
        $this->olt = $olt;
    }

    /**
     * Lazy-load and reuse SNMP connection.
     */
    public function snmp(): SnmpService
    {
        if (!$this->snmp) {
            $this->snmp = SnmpService::fromOlt($this->olt);
        }
        return $this->snmp;
    }

    // ═════════════════════════════════════════════════════
    // CONNECTION TESTING (Pure SNMP)
    // ═════════════════════════════════════════════════════

    /**
     * Test SNMP connectivity to the OLT.
     */
    public function testSnmpConnection(): array
    {
        return $this->snmp()->testConnection();
    }

    // ═════════════════════════════════════════════════════
    // OLT SYSTEM STATUS (Pure SNMP)
    // ═════════════════════════════════════════════════════

    /**
     * Get OLT hardware status: uptime, CPU, temperature, online status.
     */
    public function getOltStatus(): array
    {
        // ── 1. Cek Apakah Tipe OLT adalah HSGQ ──
        if (str_contains(strtoupper($this->olt->olt_type ?? ''), 'HSGQ')) {
            $rawUptime = $this->snmp()->getSafe(HsgqOids::SYS_UPTIME);
            if ($rawUptime === null) {
                $sysName = $this->snmp()->getSafe(HsgqOids::SYS_NAME);
                if ($sysName === null) {
                    return ['status' => 'offline', 'cpu' => 0, 'uptime' => 'N/A', 'temp' => 0];
                }
            }

            $uptime = $rawUptime ? HsgqOids::formatUptime((string) $rawUptime) : 'Connected';

            // CPU Usage
            $cpuVal = $this->snmp()->getSafe(HsgqOids::HSGQ_CPU_USAGE);
            $cpu = $cpuVal !== null && is_numeric($cpuVal) ? (int)$cpuVal : 0;

            // Temperature
            $tempVal = $this->snmp()->getSafe(HsgqOids::HSGQ_TEMPERATURE);
            $temp = $tempVal !== null && is_numeric($tempVal) ? (int)$tempVal : 0;

            return [
                'status' => 'online',
                'cpu'    => $cpu,
                'uptime' => $uptime,
                'temp'   => $temp,
            ];
        }

        // ── 2. Standar ZTE OLT ──
        $rawUptime = $this->snmp()->getSafe(ZteOids::SYS_UPTIME);

        if ($rawUptime === null) {
            // Try fallback: sysName or sysDescr
            $sysName = $this->snmp()->getSafe(ZteOids::SYS_NAME);
            if ($sysName === null) {
                return ['status' => 'offline', 'cpu' => 0, 'uptime' => 'N/A', 'temp' => 0];
            }
        }

        $uptime = $rawUptime ? ZteOids::formatUptime((string) $rawUptime) : 'Connected';

        // CPU (try multiple tables)
        $cpu = 0;
        foreach (ZteOids::CPU_OIDS as $oid) {
            $cpuTable = $this->snmp()->walkSafe($oid);
            if (!empty($cpuTable)) {
                foreach ($cpuTable as $val) {
                    if ((int)$val > 0 && (int)$val <= 100) {
                        $cpu = (int)$val;
                        break 2;
                    }
                }
            }
        }

        // Temperature (try multiple tables)
        $temp = 0;
        foreach (ZteOids::TEMP_OIDS as $oid) {
            $tempTable = $this->snmp()->walkSafe($oid);
            if (!empty($tempTable)) {
                foreach ($tempTable as $val) {
                    if ((int)$val > 10 && (int)$val < 100) {
                        $temp = (int)$val;
                        break 2;
                    }
                }
            }
        }

        return [
            'status' => 'online',
            'cpu'    => $cpu,
            'uptime' => $uptime,
            'temp'   => $temp,
        ];
    }

    // ═════════════════════════════════════════════════════
    // PON PORT DISCOVERY (Pure SNMP)
    // ═════════════════════════════════════════════════════

    /**
     * Discover all PON ports on the OLT via SNMP.
     * Uses interface tables + ONU registration tables to guarantee 100% port discovery.
     */
    public function discoverPonPorts(): array
    {
        $portsMap = [];
        $activePortKeys = [];

        // ── 1. Khusus Tipe OLT HSGQ (EPON / GPON) ──
        if (str_contains(strtoupper($this->olt->olt_type ?? ''), 'HSGQ')) {
            $portCount = (int)($this->snmp()->getSafe(HsgqOids::HSGQ_PON_COUNT) ?? 4);
            if ($portCount <= 0 || $portCount > 16) $portCount = 4;

            for ($p = 1; $p <= $portCount; $p++) {
                $shelf = 1;
                $slot = 1;
                $key = "{$shelf}/{$slot}/{$p}";

                // Base ID port PON di HSGQ: 16777472 (PON1), +256 per port berikutnya
                $portSnmpId = 16777472 + (($p - 1) * 256);
                $linkStat = $this->snmp()->getSafe(HsgqOids::PORT_ADMIN_STAT_TABLE . '.' . $portSnmpId);
                // Di firmware HSGQ E04ID: Col 6 bernilai 2 (Link Up / Ready)
                $isOnline = ($linkStat == '2' || $linkStat == '1' || $linkStat == 'up');

                $portsMap[$key] = [
                    'shelf'       => $shelf,
                    'slot'        => $slot,
                    'port'        => $p,
                    'status'      => $isOnline ? 'active' : 'inactive',
                    'description' => "EPON Port PON{$p} (HSGQ)",
                ];
            }

            return array_values($portsMap);
        }

        // 1. Scan registered ONUs to identify active slots and ports
        foreach ($this->zteSerials() ?? [] as $row) {
            if ($row['slot'] > 0 && $row['port'] > 0) {
                $activePortKeys["{$row['shelf']}/{$row['slot']}/{$row['port']}"] = true;
            }
        }

        // 2. Walk interface tables for port descriptions
        $ifNames = [];
        foreach (ZteOids::PON_IF_NAME_TABLES as $tableOid) {
            $ifNames = $this->snmp()->walkSafe($tableOid);
            if (!empty($ifNames)) {
                Log::debug("SNMP: Port discovery used OID table {$tableOid}, found " . count($ifNames) . " interfaces.");
                break;
            }
        }

        $ifStatus = [];
        foreach (ZteOids::PON_IF_STATUS_TABLES as $statusOid) {
            $ifStatus = $this->snmp()->walkSafe($statusOid);
            if (!empty($ifStatus)) break;
        }

        $statusByIndex = [];
        foreach ($ifStatus as $sOid => $sVal) {
            $statusByIndex[substr((string) $sOid, strrpos((string) $sOid, '.') + 1)] = (int) $sVal;
        }

        // 3. Parse discovered interfaces
        foreach ($ifNames as $oid => $desc) {
            $descStr = trim((string) $desc);

            // Hanya port PON OLT: gpon-olt_1/1/1, gpon_1/1/1, GPON 1/1/1, xgpon-olt_1/1/1. Dulu pola apa pun
            // "a/b/c" ikut terhitung, sehingga port uplink (gei_1/4/1, xgei_1/3/1) muncul sebagai port PON;
            // antarmuka ONU (gpon-onu_1/1/1:5) tidak cocok karena pola harus berakhir di nomor port.
            if (preg_match('/^(?:x?gpon|xgs?pon)(?:[-_]olt)?[_\s-]?(\d+)\/(\d+)\/(\d+)$/i', $descStr, $matches)) {
                $shelf = (int)$matches[1] ?: 1;
                $slot = (int)$matches[2];
                $portNum = (int)$matches[3];

                if ($slot > 0 && $portNum > 0 && $portNum <= 64) {
                    $index = substr((string) $oid, strrpos((string) $oid, '.') + 1);
                    $statusValue = $statusByIndex[$index] ?? 2; // Default inactive

                    $key = "{$shelf}/{$slot}/{$portNum}";
                    $isActive = ($statusValue == 1) || isset($activePortKeys[$key]);

                    $portsMap[$key] = [
                        'shelf'       => $shelf,
                        'slot'        => $slot,
                        'port'        => $portNum,
                        'status'      => $isActive ? 'active' : 'inactive',
                        'description' => "GPON Port {$shelf}/{$slot}/{$portNum}",
                    ];
                }
            }
        }

        // Port yang punya ONU terdaftar tapi tidak muncul di tabel antarmuka tetap ditampilkan
        if (! empty($portsMap)) {
            foreach (array_keys($activePortKeys) as $key) {
                if (! isset($portsMap[$key])) {
                    [$s, $sl, $p] = array_map('intval', explode('/', $key));
                    $portsMap[$key] = ['shelf' => $s, 'slot' => $sl, 'port' => $p, 'status' => 'active', 'description' => "GPON Port {$key}"];
                }
            }
        }

        // 4. Fallback: If ifTable returned nothing or only partial, generate standard ports for detected/default slots
        if (empty($portsMap)) {
            // Find detected slots from active ONUs, or default to Slot 1
            $slots = [];
            foreach (array_keys($activePortKeys) as $key) {
                $parts = explode('/', $key);
                $slots[(int)$parts[1]] = (int)$parts[0];
            }
            if (empty($slots)) {
                $slots[1] = 1; // Default Slot 1
            }

            foreach ($slots as $slot => $shelf) {
                for ($p = 1; $p <= 16; $p++) {
                    $key = "{$shelf}/{$slot}/{$p}";
                    $isActive = isset($activePortKeys[$key]);
                    $portsMap[$key] = [
                        'shelf'       => $shelf ?: 1,
                        'slot'        => $slot,
                        'port'        => $p,
                        'status'      => $isActive ? 'active' : 'inactive',
                        'description' => "GPON Port {$shelf}/{$slot}/{$p}",
                    ];
                }
            }
        }

        return array_values($portsMap);
    }

    // ═════════════════════════════════════════════════════
    // ONU LISTING PER PORT (Pure SNMP)
    // ═════════════════════════════════════════════════════

    /**
     * Daftar ONU HSGQ (EPON) di satu port PON lewat SNMP. null = tabel ONU tidak terbaca.
     *
     * Status: ONU yang punya nilai Rx valid = online. Saat pemetaan dibuat semua 238 ONU sedang online, sehingga
     * bentuk data ONU offline di SNMP (baris hilang atau Rx kosong) belum teramati — keduanya dianggap offline.
     */
    /** Tabel ONU HSGQ yang sudah dibaca dalam instance ini (dipakai bersama oleh semua port). */
    protected ?array $hsgqTables = null;

    /**
     * Baca keempat tabel ONU HSGQ sekali. Walk yang kosong dicoba ulang sekali: OLT HSGQ sesekali timeout saat
     * sibuk, dan tanpa cadangan telnet satu timeout tidak boleh membuat daftar ONU hilang.
     */
    protected function hsgqTables(): ?array
    {
        if ($this->hsgqTables !== null) {
            return $this->hsgqTables;
        }
        $walk = function (string $oid, bool $hex = false): array {
            for ($try = 0; $try < 2; $try++) {
                $rows = $hex ? $this->snmp()->walkHexSafe($oid) : $this->snmp()->walkSafe($oid);
                if ($rows) {
                    return $rows;
                }
                usleep(500000);
            }

            return [];
        };
        $names = $walk(HsgqOids::ONU_NAME_TABLE);
        if (empty($names)) {
            return null;
        }

        return $this->hsgqTables = [
            'names' => $names,
            'macs' => $walk(HsgqOids::ONU_MAC_TABLE, true),
            'rx' => $walk(HsgqOids::ONU_RX_POWER_TABLE),
            'dist' => $walk(HsgqOids::ONU_DISTANCE_TABLE),
        ];
    }

    protected function hsgqOnusViaSnmp(int $port): ?array
    {
        $tables = $this->hsgqTables();
        if ($tables === null) {
            return null;
        }
        ['names' => $names, 'macs' => $macs, 'rx' => $rx, 'dist' => $dist] = $tables;

        $base = HsgqOids::PON_INDEX_BASE + 256 * ($port - 1);
        $onus = [];
        foreach ($names as $oid => $name) {
            $ifIndex = (int) substr($oid, strrpos($oid, '.') + 1);
            $onuId = $ifIndex - $base;
            if ($onuId < 1 || $onuId > 255) {
                continue;   // ONU port lain
            }
            $hex = $macs[HsgqOids::ONU_MAC_TABLE . ".{$ifIndex}"] ?? '';
            $mac = strlen($hex) === 12 ? implode(':', str_split($hex, 2)) : '';
            $rawRx = $rx[HsgqOids::ONU_RX_POWER_TABLE . ".{$ifIndex}.0.0"] ?? null;
            $signal = is_numeric($rawRx) && (int) $rawRx !== HsgqOids::OPTICAL_NA && (int) $rawRx > -6000 && (int) $rawRx < 1000
                ? round((int) $rawRx / 100, 2) : 'N/A';
            $online = is_float($signal) || is_int($signal);

            $onus[] = [
                'index' => "1.1.{$port}.{$onuId}",
                'onu_id' => $onuId,
                'sn' => $mac,   // EPON: MAC dipakai sebagai identitas ONU (sama dengan versi CLI)
                'name' => trim((string) $name),
                'description' => '-',
                'type' => 'EPON ONU',
                'status' => $online ? 'online' : 'offline',
                'signal' => $signal,
                'distance' => is_numeric($dist[HsgqOids::ONU_DISTANCE_TABLE . ".{$ifIndex}"] ?? null) ? (int) $dist[HsgqOids::ONU_DISTANCE_TABLE . ".{$ifIndex}"] : null,
                'reg_time' => null,
                'reason' => $online ? 'Normal (Online)' : 'Tidak ada data optik',
            ];
        }
        usort($onus, fn ($a, $b) => $a['onu_id'] <=> $b['onu_id']);

        return $onus;
    }

    /**
     * Get all registered ONUs on a specific PON port via SNMP.
     * Returns: index, onu_id, sn, name, type, status, signal
     */
    public function getOnusOnPort(int $shelf, int $slot, int $port): array
    {
        // ── 1. Khusus Tipe OLT HSGQ (EPON / GPON) ──
        if (str_contains(strtoupper($this->olt->olt_type ?? ''), 'HSGQ')) {
            // Hanya SNMP (OID dipetakan dari OLT HSGQ asli; telnet sudah dihapus)
            $snmpOnus = $this->hsgqOnusViaSnmp($port);
            if ($snmpOnus === null) {
                throw new \RuntimeException("Tabel ONU SNMP OLT HSGQ {$this->olt->name} tidak terbaca.");
            }

            return $snmpOnus;
        }

        $shelf = $shelf ?: 1;
        Log::info("SNMP: Fetching ONUs on port {$shelf}/{$slot}/{$port} for OLT: {$this->olt->name}");

        $serials = $this->zteSerials();
        if ($serials === null) {
            // Bedakan "OLT tidak menjawab" dari "memang tidak ada ONU": dulu keduanya [] sehingga
            // kegagalan SNMP tampil (dan di-cache) sebagai port kosong.
            if ($this->snmp()->getSafe('1.3.6.1.2.1.1.3.0') === null) {
                throw new \RuntimeException("OLT {$this->olt->name} ({$this->olt->ip_address}) tidak merespons SNMP.");
            }
            Log::warning("SNMP: No ONU Serial numbers found across all tables for {$this->olt->ip_address}");
            return [];
        }

        $rows = array_filter($serials, fn ($r) => $r['slot'] == $slot && $r['port'] == $port && ($r['shelf'] == $shelf || $shelf <= 1));
        if (! $rows) {
            return [];
        }
        $tables = $this->ztePortTables((int) reset($rows)['port_index']);

        // Skema kode fase ditentukan dari data (ONU ber-Rx = working) dan diingat untuk port berikutnya
        $hasRx = array_map(fn ($v) => ZteOids::rxToDbm($v, $tables['rx_scale']) !== null, $tables['rx']);
        $this->phaseScheme ??= ZteOids::detectPhaseScheme($tables['status'], $hasRx);
        $scheme = $this->phaseScheme ?? 'v2';

        $onus = [];
        foreach ($rows as $key => $row) {
            $onuId = $row['onu_id'];

            // Tabel status terbaca tapi ONU tidak ada di dalamnya = offline; tabel tidak terbaca = tidak diketahui
            $status = isset($tables['status'][$key]) ? ZteOids::parsePhase($tables['status'][$key], $scheme)
                : ($tables['status'] ? 'offline' : 'unknown');
            $dbm = isset($tables['rx'][$key]) ? ZteOids::rxToDbm($tables['rx'][$key], $tables['rx_scale']) : null;
            $text = fn (string $t) => ($v = trim((string) ($tables[$t][$key] ?? ''), "\"'\0\t\n\r ")) !== '' && $v !== 'N/A' ? $v : null;
            $distance = $tables['distance'][$key] ?? null;
            $cause = ZteOids::downCause($tables['down_cause'][$key] ?? null);
            $rawDown = trim((string) ($tables['last_down'][$key] ?? ''));

            $onus[] = [
                'index'       => "{$row['shelf']}.{$slot}.{$port}.{$onuId}",
                'onu_id'      => $onuId,
                'sn'          => $row['sn'],
                'name'        => $text('name') ?? "ONU {$onuId}",
                'description' => $text('desc') ?? '-',
                'type'        => $text('type') ?? 'ZTE-ONU',
                'status'      => $status,
                // Offline: penyebab putus terakhir dari OLT lebih spesifik dari status (mis. "Dying gasp")
                'reason'      => $status !== 'online' && $cause ? $cause : ZteOids::statusReason($status),
                'signal'      => $status === 'online' ? ($dbm ?? 'N/A') : 'LOST',
                'distance'    => is_numeric($distance) && (int) $distance > 0 ? (int) $distance : null,
                'reg_time'    => ZteOids::oltTime($tables['last_up'][$key] ?? null),
                'last_down_reason' => $cause,
                'last_down_time' => $cause ? (ZteOids::oltTime($rawDown) ?? ($rawDown !== '' ? "{$rawDown} (jam OLT belum diatur)" : null)) : null,
            ];
        }
        usort($onus, fn ($a, $b) => $a['onu_id'] <=> $b['onu_id']);

        Log::info("SNMP: Port {$shelf}/{$slot}/{$port} returned " . count($onus) . " ONUs.");
        return $onus;
    }

    /** Tabel SN ONU ZTE seluruh OLT yang sudah dibaca dalam instance ini. */
    protected ?array $zteSerials = null;

    /** Skema kode fase ONU yang terdeteksi ('v1' / 'v2'), lihat ZteOids::parsePhase. */
    protected ?string $phaseScheme = null;

    /**
     * SN semua ONU ZTE, dipetakan per posisi "shelf/slot/port/onu" (walk tabel SN cepat: 789 ONU ±0,4 detik).
     *
     * @return array<string, array{shelf:int, slot:int, port:int, onu_id:int, port_index:int, sn:string}>|null
     *         null = tabel SN tidak terbaca / kosong
     */
    protected function zteSerials(): ?array
    {
        if ($this->zteSerials !== null) {
            return $this->zteSerials;
        }

        $sn = [];
        foreach (ZteOids::ONU_SN_TABLES as $tableOid) {
            foreach ($this->snmp()->walkSafe($tableOid) as $oid => $raw) {
                $d = ZteOids::parseOidIndex((string) $oid);
                if ($d) {
                    $sn[ZteOids::positionKey($d)] = $d + ['sn' => strtoupper(trim(ZteOids::parseSn($raw)))];
                }
            }
            if ($sn) {
                Log::debug("SNMP: ONU SN walk succeeded on table {$tableOid} (" . count($sn) . " items)");
                break;
            }
        }
        return $sn ? $this->zteSerials = $sn : null;
    }

    /** @var array<int, array> tabel per port (kunci ifIndex) yang sudah dibaca */
    protected array $ztePortTables = [];

    /**
     * Kolom ONU satu port PON: walk sub-pohon OID.<ifIndex> saja. Dulu tiap halaman port membaca tabel SELURUH
     * OLT (tabel Rx 789 ONU saja ±22 detik di C320 asli; per port ±4,5 detik). Bila sub-pohon kosong (firmware
     * dengan indeks lain), tabel penuh dibaca sekali dan dipakai bersama.
     *
     * @return array{status: array, name: array, desc: array, type: array, rx: array, rx_scale: string, distance: array}
     */
    protected function ztePortTables(int $ifIndex): array
    {
        if (isset($this->ztePortTables[$ifIndex])) {
            return $this->ztePortTables[$ifIndex];
        }

        $byPosition = function (array $tables) use ($ifIndex, &$usedTable): array {
            foreach ($tables as $tableOid) {
                foreach (["{$tableOid}.{$ifIndex}", $tableOid] as $walkOid) {
                    $map = [];
                    foreach ($walkOid === $tableOid ? $this->fullTable($tableOid) : $this->snmp()->walkSafe($walkOid) as $oid => $val) {
                        if ($d = ZteOids::parseOidIndex((string) $oid)) {
                            $map[ZteOids::positionKey($d)] ??= $val;   // sub-indeks .1 (ANI) diambil yang pertama
                        }
                    }
                    if ($map) {
                        $usedTable = $tableOid;

                        return $map;
                    }
                }
            }
            $usedTable = null;

            return [];
        };

        $status = $byPosition(ZteOids::ONU_STATUS_TABLES);
        $name = $byPosition(ZteOids::ONU_NAME_TABLES);
        $desc = $byPosition(ZteOids::ONU_DESC_TABLES);
        $type = $byPosition(ZteOids::ONU_TYPE_TABLES);
        $rx = $byPosition(array_keys(ZteOids::RX_POWER_TABLES));
        $rxScale = $usedTable ? ZteOids::RX_POWER_TABLES[$usedTable] : 'auto';
        $distance = $byPosition(ZteOids::ONU_DISTANCE_TABLES);
        $down_cause = $byPosition([ZteOids::ONU_LAST_DOWN_CAUSE]);
        $last_down = $byPosition([ZteOids::ONU_LAST_DOWN]);
        $last_up = $byPosition([ZteOids::ONU_LAST_UP]);

        return $this->ztePortTables[$ifIndex] = compact('status', 'name', 'desc', 'type', 'rx', 'distance', 'down_cause', 'last_down', 'last_up')
            + ['rx_scale' => $rxScale];
    }

    /** @var array<string, array> tabel penuh (cadangan) yang sudah dibaca */
    protected array $zteFullTables = [];

    protected function fullTable(string $tableOid): array
    {
        return $this->zteFullTables[$tableOid] ??= $this->snmp()->walkSafe($tableOid);
    }

    // ═════════════════════════════════════════════════════
    // UNCONFIGURED ONU DISCOVERY (Pure SNMP)
    // ═════════════════════════════════════════════════════

    /**
     * Scan for unconfigured (unregistered) ONUs on the OLT.
     * SN yang sudah terdaftar di OLT tidak pernah ikut (pengaman bila firmware memakai tabel lain).
     */
    public function scanUnconfiguredOnus(): array
    {
        $results = [];
        foreach (ZteOids::UNCFG_ONU_TABLES as $tableOid) {
            $data = $this->snmp()->walkSafe($tableOid);
            if (!empty($data)) {
                $results = $data;
                Log::debug("SNMP: Unconfigured ONU scan succeeded on table {$tableOid} (" . count($data) . " items)");
                break;
            }
        }
        if (! $results) {
            return [];
        }
        $registered = array_flip(array_column($this->zteSerials() ?? [], 'sn'));

        $onus = [];
        foreach ($results as $oid => $sn) {
            $parts = explode('.', ltrim((string) $oid, '.'));
            $unconfigId = (int) end($parts) ?: 1;
            $pos = ['shelf' => 1, 'slot' => 1, 'port' => 1];
            foreach (array_slice($parts, -3) as $p) {
                if ((int) $p >= 65536) {
                    $pos = ZteOids::decodeIfIndex((int) $p);
                }
            }

            $parsedSn = strtoupper(trim(ZteOids::parseSn($sn)));
            if (strlen($parsedSn) < 6 || isset($registered[$parsedSn])) continue;

            $onus[] = [
                'sn'         => $parsedSn,
                'shelf'      => $pos['shelf'],
                'slot'       => $pos['slot'],
                'port'       => $pos['port'],
                'full_index' => ".{$pos['shelf']}.{$pos['slot']}.{$pos['port']}.{$unconfigId}",
                'oid'        => $oid,
                'type'       => 'ZTE-ONU',
            ];
        }

        return $onus;
    }

    // ═════════════════════════════════════════════════════
    // ONU SAFETY CHECK & REBOOT (Write Operation)
    // ═════════════════════════════════════════════════════

    /** Baris SN ONU di posisi tertentu, null bila kosong. Exception bila tabel SN tidak terbaca. */
    protected function zteOnuAt(int $shelf, int $slot, int $port, int $onuId): ?array
    {
        $serials = $this->zteSerials();
        if ($serials === null) {
            throw new \RuntimeException('Tabel SN ONU tidak bisa dibaca lewat SNMP (cek community & koneksi OLT).');
        }
        foreach ($serials as $row) {
            if ($row['slot'] === $slot && $row['port'] === $port && $row['onu_id'] === $onuId && ($row['shelf'] === $shelf || $shelf <= 1)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * SN ONU yang saat ini terdaftar di posisi tertentu (dibaca lewat SNMP).
     * Null = tidak ada ONU di posisi itu. Exception = tabel SN tidak bisa dibaca (jangan lanjutkan aksi).
     */
    public function serialAt(int $shelf, int $slot, int $port, int $onuId): ?string
    {
        return $this->zteOnuAt($shelf, $slot, $port, $onuId)['sn'] ?? null;
    }

    /**
     * Pastikan ONU di posisi itu adalah SN yang dimaksud sebelum aksi tulis (hapus/isolir/ubah profil).
     * Mencegah aksi mengenai ONU pelanggan lain bila indeks sudah dipakai ulang.
     *
     * @return array{ok: bool, reason: string, actual: ?string}
     */
    public function verifyOnuSerial(int $shelf, int $slot, int $port, int $onuId, ?string $expectedSn): array
    {
        $expected = strtoupper(trim((string) $expectedSn));
        if ($expected === '') {
            return ['ok' => false, 'reason' => 'SN ONU yang diharapkan kosong — aksi dibatalkan demi keamanan.', 'actual' => null];
        }
        try {
            $actual = $this->serialAt($shelf, $slot, $port, $onuId);
        } catch (\Throwable $e) {
            return ['ok' => false, 'reason' => $e->getMessage(), 'actual' => null];
        }
        if ($actual === null) {
            return ['ok' => false, 'reason' => "Tidak ada ONU di posisi {$shelf}/{$slot}/{$port}:{$onuId}.", 'actual' => null];
        }
        if ($actual !== $expected) {
            return ['ok' => false, 'reason' => "Posisi {$shelf}/{$slot}/{$port}:{$onuId} berisi SN {$actual}, bukan {$expected}.", 'actual' => $actual];
        }

        return ['ok' => true, 'reason' => 'SN cocok.', 'actual' => $actual];
    }

    /**
     * Reboot an ONU via SNMP SET (OID.ifIndex.onuId = 1). ifIndex diambil dari baris SN ONU itu di OLT, bukan
     * dihitung, sehingga cocok dengan penomoran firmware apa pun.
     */
    /** Pesan galat reboot terakhir (dari OLT), untuk ditampilkan ke pengguna. */
    public ?string $lastError = null;

    public function rebootOnu(string $index): bool
    {
        $this->lastError = null;
        try {
            $pos = ZteOids::parseOnuPosition($index);
            $row = $pos ? $this->zteOnuAt($pos['shelf'], $pos['slot'], $pos['port'], $pos['onu_id']) : null;
            if (! $row) {
                $this->lastError = 'ONU tidak ditemukan di posisi itu.';

                return false;
            }

            // setMany membaca error-status OLT. Dulu set() menganggap penolakan OLT berhasil sehingga tombol reboot
            // melapor "terkirim" padahal OLT C320 V2.1 menjawab genErr untuk OID ini.
            $writeSnmp = SnmpService::forWrite($this->olt);
            foreach (ZteOids::ONU_REBOOT_OIDS as $oid) {
                try {
                    $writeSnmp->setMany([["{$oid}.{$row['port_index']}.{$row['onu_id']}", 'i', 1]]);

                    return true;
                } catch (\Throwable $e) {
                    $this->lastError = $e->getMessage();
                    Log::warning("SNMP reboot ONU {$index} via {$oid} gagal: " . $e->getMessage());
                }
            }

            return false;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            Log::error("Failed to reboot ONU via SNMP: " . $e->getMessage());
            return false;
        }
    }
}
