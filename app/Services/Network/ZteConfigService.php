<?php

namespace App\Services\Network;

use App\Models\Olt;
use Illuminate\Support\Facades\Cache;

/**
 * Konfigurasi OLT ZTE C300/C320 lewat SNMP (baca): profil T-CONT, profil traffic (GEM), tipe ONU, VLAN, profil VLAN,
 * serta T-CONT, GEM port, vport, WAN, IP host & VLAN port per ONU.
 *
 * Peta tabel dibuat dari OLT asli C320 V2.1.0 (ZTE YABE, 789 ONU) — kolom ditafsirkan dari isi nyata, bukan file
 * MIB. Indeks profil = 0x70000000 + nomor; indeks per ONU = ifIndex.onuId.<nomor>; tabel bernama = indeks string
 * berawalan panjang (".3.65.76.76" = "ALL").
 */
class ZteConfigService
{
    public const TCONT_PROFILE = '.1.3.6.1.4.1.3902.1012.3.26.1.1';      // 2 nama, 3 fixed, 4 assured, 5 max (kbps), 6 tipe DBA
    public const TRAFFIC_PROFILE = '.1.3.6.1.4.1.3902.1012.3.26.2.1';    // 2 nama, 3 CIR, 4 PIR (kbps)
    public const ONU_TYPE = '.1.3.6.1.4.1.3902.1082.500.1.2.2.2.1';      // indeks nama; 2 PON (1/2), 3 deskripsi
    public const VLAN = '.1.3.6.1.4.1.3902.1015.20.2.1';                  // indeks VID; 2 nama
    public const VLAN_PROFILE = '.1.3.6.1.4.1.3902.1012.3.50.20.15.1';   // indeks nama; 3 VID, 4 prioritas
    public const ONU_TCONT = '.1.3.6.1.4.1.3902.1012.3.30.1.1';           // 2 nama, 3 profil T-CONT, 4 alloc-id
    public const ONU_GEM = '.1.3.6.1.4.1.3902.1012.3.30.2.1';             // 2 nama, 4 T-CONT, 6 traffic up, 7 traffic down, 8 gemport
    public const ONU_VPORT = '.1.3.6.1.4.1.3902.1012.3.28.10.1';          // 2 nama
    public const ONU_WAN = '.1.3.6.1.4.1.3902.1012.3.50.21.1.1';            // zxGponServiceTable: 1 nama, 4 GEM, 7 VLAN (2 byte pertama), 30 RowStatus
    public const ONU_IPHOST = '.1.3.6.1.4.1.3902.1012.3.50.16.1.1';         // zxGponIPHostConfigData: 3 MAC, 10 IP, 11 mask, 12 gateway, 13 DNS utama
    public const ONU_PPPOE = '.1.3.6.1.4.1.3902.1012.3.50.16.2.1';          // zxGponPPPoEConfigData (indeks …iphostId): 5 username, 7 status, 8 durasi
    public const ONU_PORT_VLAN = '.1.3.6.1.4.1.3902.1012.3.50.13.3.1';    // indeks ifIndex.onu.port.vlan; 1 VLAN
    // Service-port OLT (vport → VLAN uplink), indeks vportIfIndex.nomor (lihat ZteOids::vportIfIndex). Tidak ada di
    // MIB C320 yang tersedia; dipetakan dari OLT asli: 3 nama, 14 user-VLAN (5 = cerminannya, hanya baca),
    // 15 VLAN OLT (harus ada di tabel VLAN), 9 VLAN kedua (= VLAN OLT pada semua service-port yang ada), 100 RowStatus.
    // Baris aktif tidak bisa diubah (CommitFailed) → ubah = hapus lalu buat ulang.
    public const SERVICE_PORT = '.1.3.6.1.4.1.3902.1015.8.1.1.1';

    public const PROFILE_BASE = 0x70000000;

    public const DBA_TYPES = [
        1 => 'Tipe 1 — fixed',
        2 => 'Tipe 2 — assured',
        3 => 'Tipe 3 — assured + maksimum',
        4 => 'Tipe 4 — maksimum (best effort)',
        5 => 'Tipe 5 — fixed + assured + maksimum',
    ];

    public function __construct(private SnmpService $snmp) {}

    public static function forOlt(Olt $olt): self
    {
        return new self(SnmpService::fromOlt($olt));
    }

    /**
     * Profil & daftar global OLT (disimpan 10 menit; $fresh membaca ulang).
     *
     * @return array{tcont: list<array>, traffic: list<array>, onu_types: list<array>, vlans: list<array>, vlan_profiles: list<array>}
     */
    public function profiles(?int $oltId = null, bool $fresh = false): array
    {
        $read = fn () => [
            'tcont' => $this->tcontProfiles(),
            'traffic' => $this->trafficProfiles(),
            'onu_types' => $this->onuTypes(),
            'vlans' => $this->vlans(),
            'vlan_profiles' => $this->vlanProfiles(),
        ];
        if ($oltId === null) {
            return $read();
        }
        $key = "zte_profiles_{$oltId}";
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(10), $read);
    }

    public function tcontProfiles(): array
    {
        $out = [];
        foreach ($this->table(self::TCONT_PROFILE, [2, 3, 4, 5, 6]) as $idx => $c) {
            $out[] = [
                'index' => (int) $idx, 'id' => (int) $idx - self::PROFILE_BASE, 'name' => (string) ($c[2] ?? ''),
                'type' => (int) ($c[6] ?? 0), 'type_label' => self::DBA_TYPES[(int) ($c[6] ?? 0)] ?? '—',
                'fixed' => (int) ($c[3] ?? 0), 'assured' => (int) ($c[4] ?? 0), 'max' => (int) ($c[5] ?? 0),
            ];
        }

        return $out;
    }

    public function trafficProfiles(): array
    {
        $out = [];
        foreach ($this->table(self::TRAFFIC_PROFILE, [2, 3, 4]) as $idx => $c) {
            $out[] = ['index' => (int) $idx, 'id' => (int) $idx - self::PROFILE_BASE, 'name' => (string) ($c[2] ?? ''),
                'cir' => (int) ($c[3] ?? 0), 'pir' => (int) ($c[4] ?? 0)];
        }

        return $out;
    }

    public function onuTypes(): array
    {
        $out = [];
        foreach ($this->table(self::ONU_TYPE, [2, 3]) as $idx => $c) {
            $out[] = ['name' => self::decodeName($idx), 'pon' => (int) ($c[2] ?? 0) === 2 ? 'GPON' : 'lainnya',
                'description' => trim((string) ($c[3] ?? ''))];
        }

        return $out;
    }

    public function vlans(): array
    {
        $out = [];
        foreach ($this->table(self::VLAN, [2]) as $idx => $c) {
            $out[] = ['vid' => (int) $idx, 'name' => (string) ($c[2] ?? '')];
        }

        return $out;
    }

    public function vlanProfiles(): array
    {
        $out = [];
        foreach ($this->table(self::VLAN_PROFILE, [3, 4]) as $idx => $c) {
            $out[] = ['name' => self::decodeName($idx), 'vid' => (int) ($c[3] ?? 0), 'priority' => (int) ($c[4] ?? 0)];
        }

        return $out;
    }

    /**
     * Konfigurasi satu ONU (hanya sub-tabel ONU itu yang dibaca: ±0,5 detik; IP host +±15 detik). ip_hosts null = tidak dibaca.
     *
     * @return array{tconts: list<array>, gems: list<array>, vports: list<array>, wans: list<array>, ip_hosts: list<array>, port_vlans: list<array>}
     */
    public function onuConfig(int $ifIndex, int $onuId, ?array $profiles = null, bool $withIpHost = false): array
    {
        $suffix = "{$ifIndex}.{$onuId}";
        $tcontNames = array_column($profiles['tcont'] ?? [], 'name', 'index');
        $trafficNames = array_column($profiles['traffic'] ?? [], 'name', 'index');

        $tconts = [];
        foreach ($this->table(self::ONU_TCONT, [2, 3, 4], $suffix) as $id => $c) {
            $tconts[] = ['id' => (int) $id, 'name' => (string) ($c[2] ?? ''), 'profile' => $tcontNames[(int) ($c[3] ?? 0)] ?? (string) ($c[3] ?? ''),
                'alloc_id' => (int) ($c[4] ?? 0)];
        }
        $gems = [];
        foreach ($this->table(self::ONU_GEM, [2, 4, 6, 7, 8], $suffix) as $id => $c) {
            $gems[] = ['id' => (int) $id, 'name' => (string) ($c[2] ?? ''), 'tcont' => (int) ($c[4] ?? 0),
                'up' => $trafficNames[(int) ($c[6] ?? 0)] ?? (string) ($c[6] ?? ''), 'down' => $trafficNames[(int) ($c[7] ?? 0)] ?? (string) ($c[7] ?? ''),
                'gemport' => (int) ($c[8] ?? 0)];
        }
        $vports = [];
        foreach ($this->table(self::ONU_VPORT, [2], $suffix) as $id => $c) {
            $vports[] = ['id' => (int) $id, 'name' => (string) ($c[2] ?? '')];
        }
        $wans = [];
        foreach ($this->table(self::ONU_WAN, [1, 7], $suffix) as $id => $c) {
            $raw = self::bytes($c[7] ?? '');
            $wans[] = ['id' => (int) $id, 'name' => (string) ($c[1] ?? ''), 'vlan' => strlen($raw) >= 2 ? unpack('n', substr($raw, 0, 2))[1] : null];
        }
        // IP host dibaca OLT langsung dari ONU (OMCI): ±15 detik di C320 asli → hanya bila diminta
        $hosts = $withIpHost ? [] : null;
        foreach ($withIpHost ? $this->table(self::ONU_IPHOST, [3, 10, 11, 12, 13], $suffix) : [] as $id => $c) {
            $mac = self::bytes($c[3] ?? '');
            // DNS utama = kolom 13 (MIB zxGponIPHostConfigDataCurrentPriDNS); dulu kolom 14 = DNS kedua
            $hosts[] = ['id' => (int) $id, 'mac' => strlen($mac) === 6 ? implode(':', str_split(bin2hex($mac), 2)) : '',
                'ip' => (string) ($c[10] ?? ''), 'mask' => (string) ($c[11] ?? ''), 'gateway' => (string) ($c[12] ?? ''), 'dns' => (string) ($c[13] ?? '')];
        }
        $pppoe = [];
        foreach ($this->table(self::ONU_PPPOE, [5, 7], $suffix) as $id => $c) {
            if (trim((string) ($c[5] ?? '')) !== '') {
                $pppoe[] = ['id' => (int) $id, 'username' => (string) $c[5], 'status' => (string) ($c[7] ?? '')];
            }
        }
        $portVlans = [];
        foreach ($this->snmp->walkSafe(self::ONU_PORT_VLAN . ".1.{$suffix}") as $oid => $vlan) {
            $parts = explode('.', (string) $oid);
            $portVlans[] = ['port' => (int) $parts[count($parts) - 2], 'vlan' => (int) $vlan];
        }

        return ['tconts' => $tconts, 'gems' => $gems, 'vports' => $vports, 'wans' => $wans, 'ip_hosts' => $hosts, 'port_vlans' => $portVlans,
            'service_ports' => $this->servicePorts($ifIndex, $onuId, array_column($vports, 'id')), 'pppoe' => $pppoe];
    }

    /**
     * Service-port OLT milik ONU ini (vport → VLAN uplink). Kosong bila posisi di luar penomoran yang terverifikasi.
     *
     * @return list<array{vport: int, id: int, name: string, user_vlan: int, vlan: int}>
     */
    public function servicePorts(int $ifIndex, int $onuId, array $vportIds): array
    {
        $pos = ZteOids::decodeIfIndex($ifIndex);
        $out = [];
        foreach ($vportIds as $vport) {
            $vif = ZteOids::vportIfIndex($pos['slot'], $pos['port'], $onuId, (int) $vport);
            if ($vif === null) {
                continue;
            }
            foreach ($this->table(self::SERVICE_PORT, [3, 14, 15], (string) $vif) as $id => $c) {
                $out[] = ['vport' => (int) $vport, 'id' => (int) $id, 'name' => (string) ($c[3] ?? ''),
                    'user_vlan' => (int) ($c[14] ?? 0), 'vlan' => (int) ($c[15] ?? 0)];
            }
        }

        return $out;
    }

    /**
     * Baca kolom tabel → [indeks baris => [kolom => nilai]]. $suffix membatasi ke sub-pohon (mis. satu ONU);
     * indeks yang dikembalikan = sisa setelah suffix.
     */
    public function table(string $entry, array $columns, ?string $suffix = null): array
    {
        $rows = [];
        foreach ($columns as $col) {
            $prefix = "{$entry}.{$col}" . ($suffix !== null ? ".{$suffix}" : '');
            foreach ($this->snmp->walkSafe($prefix) as $oid => $val) {
                $idx = substr((string) $oid, strlen($prefix) + 1);
                if ($idx !== '' && $idx !== false) {
                    $rows[$idx][$col] = $val;
                }
            }
        }
        ksort($rows, SORT_NATURAL);

        return $rows;
    }

    /** Satu kolom seluruh OLT (walk mentah). */
    public function column(string $oid): array
    {
        return $this->snmp->walkSafe($oid);
    }

    /** Nilai biner: byte mentah (ekstensi/FreeDSx) atau "00 64 …" (Hex-STRING snmpwalk CLI) → byte mentah. */
    public static function bytes($v): string
    {
        $v = (string) $v;

        return preg_match('/^[0-9A-Fa-f]{2}( [0-9A-Fa-f]{2})+$/', trim($v)) ? hex2bin(str_replace(' ', '', trim($v))) : $v;
    }

    /** Indeks string SNMP berawalan panjang ("3.65.76.76") → "ALL". */
    public static function decodeName(string $idx): string
    {
        $p = array_map('intval', explode('.', $idx));
        $len = array_shift($p);

        return $len === count($p) || $len < count($p)
            ? implode('', array_map('chr', array_slice($p, 0, $len)))
            : $idx;
    }

    /** Kebalikan decodeName: "ALL" → "3.65.76.76". */
    public static function encodeName(string $name): string
    {
        return strlen($name) . '.' . implode('.', array_map('ord', str_split($name)));
    }
}
