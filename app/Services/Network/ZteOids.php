<?php

namespace App\Services\Network;

/**
 * Centralized SNMP OID Registry for ZTE OLT devices.
 * 
 * Comprehensive support for:
 * - ZTE C300 / C320 V1.x (Classic Series)
 * - ZTE C300 / C320 V2.x (Enhanced GPON MIB)
 * - ZTE C600 / C650 (Titan Series)
 */
class ZteOids
{
    // ═══════════════════════════════════════════════
    // SYSTEM (Standard MIB-II)
    // ═══════════════════════════════════════════════
    const SYS_UPTIME = '.1.3.6.1.2.1.1.3.0';
    const SYS_NAME   = '.1.3.6.1.2.1.1.5.0';
    const SYS_DESCR  = '.1.3.6.1.2.1.1.1.0';

    // ═══════════════════════════════════════════════
    // ONU SERIAL NUMBER TABLES (Walk to discover ONUs)
    // ═══════════════════════════════════════════════
    const ONU_SN_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.28.1.1.5',         // ZTE C300/C320 V1.x (zxAnGponOnuSerialNum)
        '.1.3.6.1.4.1.3902.1082.500.10.2.2.1.5',    // ZTE C320/C300 V2.x (zxAnGponSrvOnuSn)
        '.1.3.6.1.4.1.3902.1082.10.1.2.4.1.5',      // ZTE Titan C600/C650
        '.1.3.6.1.4.1.3902.1012.3.50.11.2.1.9',     // ZTE Standard GPON ONU SN
    ];

    // ═══════════════════════════════════════════════
    // ONU REGISTRATION / PHASE STATUS TABLES
    // Values: 1=logging, 2=los, 3=syncMib, 4=working/online,
    //         5=dyinggasp, 6=authFailed, 7=offline
    // ═══════════════════════════════════════════════
    const ONU_STATUS_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.28.2.1.4',         // ZTE C300/C320 zxAnGponOnuPhaseState
        '.1.3.6.1.4.1.3902.1082.500.10.2.2.1.8',    // ZTE C320 V2 Phase State
        '.1.3.6.1.4.1.3902.1082.10.1.2.4.1.7',      // ZTE Titan Phase State
        // Dulu ikut .28.1.1.2 ("Admin Status") — itu kolom NAMA ONU, sehingga status terbaca dari nama.
    ];

    // ═══════════════════════════════════════════════
    // ONU NAME / DESCRIPTION / TYPE TABLES
    // zxAnGponOnuCfgTable (.28.1.1): 1 = tipe ONU, 2 = nama, 3 = deskripsi, 5 = SN.
    // Dulu nama dibaca dari kolom 3 (deskripsi) dan tipe dari kolom 4, sehingga keduanya salah.
    // ═══════════════════════════════════════════════
    const ONU_NAME_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.28.1.1.2',         // ZTE C300/C320 ONU Name
        '.1.3.6.1.4.1.3902.1082.500.10.2.2.1.4',    // ZTE C320 V2 Name
        '.1.3.6.1.4.1.3902.1082.10.1.2.4.1.4',      // ZTE Titan Name
    ];

    const ONU_DESC_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.28.1.1.3',         // ZTE C300/C320 ONU Description
    ];

    const ONU_TYPE_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.28.1.1.1',         // ZTE C300/C320 ONU Type (mis. "ZTE-F609")
        '.1.3.6.1.4.1.3902.1082.500.10.2.2.1.2',    // ZTE C320 V2 Type
    ];

    /** Jarak ONU (meter), indeks ifIndex.onuId. */
    const ONU_DISTANCE_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.11.4.1.2',
    ];

    // ═══════════════════════════════════════════════
    // OPTICAL POWER (RX Signal dBm) TABLES — OID => skala nilai mentah
    //   onu_rx : ZTE C300/C320 zxAnPonOnuIfRxOpticalPower, indeks ifIndex.onuId.1, dBm = nilai × 0,002 − 30
    //            (dulu dibagi 1000 → 4316 terbaca +4,3 dBm, dan indeks berakhiran .1 tidak pernah cocok)
    //   auto   : skala ditebak dari besar nilai (lihat parseSignalToDbm)
    // Dulu juga ikut .50.12.1.1.14 — itu daya Tx ONU, bukan Rx.
    // ═══════════════════════════════════════════════
    const RX_POWER_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.50.12.1.1.10'  => 'onu_rx',   // ZTE C300/C320 ONU Rx Power
        '.1.3.6.1.4.1.3902.1082.500.1.2.4.2.1.2' => 'auto',     // ZTE C320 V2 / Titan
        '.1.3.6.1.4.1.3902.1082.500.1.2.4.2.1.3' => 'auto',     // ZTE C320 V2 / Titan
    ];

    // ═══════════════════════════════════════════════
    // UNCONFIGURED ONU DISCOVERY TABLES (SN ONU yang belum didaftarkan)
    // Dulu tabel pertama = .28.1.1.5 (SN ONU TERDAFTAR) sehingga semua ONU aktif tampil "belum terdaftar".
    // ═══════════════════════════════════════════════
    const UNCFG_ONU_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.13.3.1.2',         // ZTE C300/C320 zxAnGponOnuUnCfgSn
        '.1.3.6.1.4.1.3902.1082.500.10.1.2.1.10',    // ZTE C320 V2
        '.1.3.6.1.4.1.3902.1082.500.10.1.2.1.5',     // ZTE C320 V2 alt
        '.1.3.6.1.4.1.3902.1082.500.1.2.4.1.3.1.5',  // ZTE Titan
    ];

    // ═══════════════════════════════════════════════
    // PON PORT DISCOVERY TABLES
    // ═══════════════════════════════════════════════
    const PON_IF_NAME_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.1.2.1.1.3',        // ZTE C300 GPON Port Description
        '.1.3.6.1.2.1.31.1.1.1.1',                   // Standard ifName
        '.1.3.6.1.2.1.2.2.1.2',                      // Standard ifDescr
    ];

    const PON_IF_STATUS_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.1.2.1.1.7',        // ZTE C300 Port Status
        '.1.3.6.1.2.1.2.2.1.8',                      // Standard ifOperStatus
    ];

    // ═══════════════════════════════════════════════
    // HARDWARE MONITORING (CPU & Temperature)
    // ═══════════════════════════════════════════════
    const CPU_OIDS = [
        '.1.3.6.1.4.1.3902.1015.2.1.1.3.1.9',   // C300/C320 zxAnCardCpuLoad (per kartu)
        '.1.3.6.1.4.1.3902.1082.10.1.3.1.1.3', // Titan CPU
        '.1.3.6.1.4.1.3902.1012.3.1.3.1.1.3',   // C300 CPU
        '.1.3.6.1.2.1.25.3.3.1.2',               // Global Host Resources CPU
    ];

    const TEMP_OIDS = [
        '.1.3.6.1.4.1.3902.1082.10.1.3.1.1.2', // Titan Temp
        // Dulu .1012.3.1.2.1.1.3 — itu tabel deskripsi port PON, bukan suhu
    ];

    // ═══════════════════════════════════════════════
    // ONU ADMIN OPERATIONS (SNMP SET - Write)
    // ═══════════════════════════════════════════════
    /**
     * Reboot ONU: SET integer 1 ke OID.ifIndex.onuId (MIB ZTE: zxGponService & zxGponOntMgmt). Dulu .28.1.1.1
     * (kolom TIPE ONU) dengan indeks satu angka hasil portIndex|onuId — tidak pernah mengenai ONU mana pun.
     *
     * Diuji di C320 V2.1.0 (ZTE YABE, ONU uji 1/1/7:99, status dipantau 3 menit): zxGponONTReboot → genErr,
     * zxGponOntReboot → noAccess; keduanya ONU TIDAK reboot. noAccess biasanya = view/ACL community tulis di OLT
     * tidak mengizinkan tabel itu. Karena itu reboot ZTE dimatikan (config zte.reboot_enabled).
     */
    const ONU_REBOOT_OIDS = [
        '.1.3.6.1.4.1.3902.1012.3.21.3.1.1',         // zxGponOntReboot (zxGponOntActionsTable), reboot(1)
        '.1.3.6.1.4.1.3902.1012.3.50.11.3.1.1',      // zxGponONTReboot (zxGponONTActionTable), TruthValue true(1)
    ];

    // ═══════════════════════════════════════════════
    // HELPERS & INDEX DECODERS
    // ═══════════════════════════════════════════════

    /**
     * Posisi ONU dari indeks yang disimpan di data pelanggan. Menerima semua format yang dipakai sistem:
     * ".1.1.7.5" / "1.1.7.5" (aktivasi lama) dan "1/1/7:5" / "gpon-onu_1/1/7:5" (diperbarui NOC).
     * Dulu job hapus/isolir ONU hanya mengenali format titik sehingga indeks dari NOC selalu gagal.
     *
     * @return array{shelf:int, slot:int, port:int, onu_id:int}|null
     */
    public static function parseOnuPosition(?string $index): ?array
    {
        $clean = preg_replace('/^[a-z\-_]*onu_/i', '', trim((string) $index));
        $parts = preg_split('/[.\/:]/', trim($clean, '.'), -1, PREG_SPLIT_NO_EMPTY);
        if (count($parts) !== 4 || array_filter($parts, fn ($p) => ! ctype_digit($p))) {
            return null;
        }
        [$shelf, $slot, $port, $onuId] = array_map('intval', $parts);
        if ($onuId < 1 || $onuId > 256 || $slot > 64 || $port > 64) {
            return null;
        }

        return ['shelf' => $shelf, 'slot' => $slot, 'port' => $port, 'onu_id' => $onuId];
    }

    /**
     * ifIndex port GPON ZTE → posisi. 0x1SSLPP00: nibble atas = tipe (1 = gpon-olt), nibble bawah = shelf − 1,
     * lalu slot dan port. Contoh C320: 268501248 = gpon-olt_1/1/1, 268566784 = gpon-olt_1/2/1.
     *
     * @return array{shelf:int, slot:int, port:int}
     */
    public static function decodeIfIndex(int $ifIndex): array
    {
        $top = ($ifIndex >> 24) & 0xFF;

        return [
            'shelf' => $top >= 0x10 ? ($top & 0x0F) + 1 : ($top ?: 1),
            'slot'  => ($ifIndex >> 16) & 0xFF,
            'port'  => ($ifIndex >> 8) & 0xFF,
        ];
    }

    /** ifIndex port GPON ZTE dari posisi (kebalikan decodeIfIndex). */
    public static function ifIndex(int $shelf, int $slot, int $port): int
    {
        return 0x10000000 | ((max(1, $shelf) - 1) << 24) | ($slot << 16) | ($port << 8);
    }

    /**
     * ifIndex vport untuk tabel service-port OLT (.1015.8): 0xA0000000 | (port−1)<<16 | (onu−1)<<8 | (vport−1).
     * Diturunkan dari 2.367 service-port C320 asli (slot 1): port 1 = 354 baris = 118 ONU × 3, port 7 = 98 ONU × 3.
     * Penomoran slot lain belum teramati → null (jangan menulis ke slot yang belum terverifikasi).
     */
    public static function vportIfIndex(int $slot, int $port, int $onuId, int $vport): ?int
    {
        if ($slot !== 1 || $port < 1 || $port > 16 || $onuId < 1 || $onuId > 128 || $vport < 1 || $vport > 255) {
            return null;
        }

        return 0xA0000000 | (($port - 1) << 16) | (($onuId - 1) << 8) | ($vport - 1);
    }

    /** Kunci posisi untuk peta tabel: "shelf/slot/port/onu". */
    public static function positionKey(array $d): string
    {
        return "{$d['shelf']}/{$d['slot']}/{$d['port']}/{$d['onu_id']}";
    }

    /**
     * Decode an OID string into [shelf, slot, port, onu_id].
     * Format A: ….ifIndex.onuId, juga dengan sub-indeks di belakang (….ifIndex.onuId.1 pada tabel optik C320 —
     * dulu tidak dikenali sehingga sinyal Rx ONU ZTE selalu kosong). Format B: ….shelf.slot.port.onuId.
     */
    public static function parseOidIndex(string $oid): ?array
    {
        $parts = explode('.', ltrim($oid, '.'));
        $count = count($parts);

        if ($count < 2) return null;

        // Format A: ifIndex (>= 65536; tidak pernah muncul di prefiks OID enterprise ZTE) di 3 komponen terakhir
        for ($i = $count - 2; $i >= max(0, $count - 3); $i--) {
            $ifIndex = (int) $parts[$i];
            if ($ifIndex >= 65536) {
                $onuId = (int) $parts[$i + 1];
                if ($onuId < 1 || $onuId > 256) {
                    return null;
                }

                return self::decodeIfIndex($ifIndex) + ['onu_id' => $onuId, 'port_index' => $ifIndex];
            }
        }

        // Format B: [shelf, slot, port, onuId] e.g. .1.1.7.5
        if ($count >= 4) {
            $shelf = (int) $parts[$count - 4];
            $slot  = (int) $parts[$count - 3];
            $port  = (int) $parts[$count - 2];
            $onuId = (int) $parts[$count - 1];

            if ($shelf < 32 && $slot < 64 && $port < 64 && $onuId > 0 && $onuId <= 256) {
                return [
                    'shelf'      => $shelf ?: 1,
                    'slot'       => $slot,
                    'port'       => $port,
                    'onu_id'     => $onuId,
                    'port_index' => self::ifIndex($shelf ?: 1, $slot, $port),
                ];
            }
        }

        return null;
    }

    /**
     * Parse ONU registration status integer to string.
     */
    public static function parseOnuStatus($value): string
    {
        if ($value === null || $value === '') return 'unknown';

        $val = (int)$value;
        return match ($val) {
            1 => 'logging',
            2 => 'los',
            3 => 'syncloss',
            4 => 'online', // working / ready
            5 => 'dying-gasp',
            6 => 'auth-failed',
            7 => 'offline',
            default => is_string($value) && !is_numeric($value) ? strtolower($value) : 'unknown',
        };
    }

    /**
     * Arti kode zxAnGponOnuPhaseState berbeda per firmware:
     *  - 'v2' (C320/C300 V2.x, terverifikasi di C320 V2.1.0: 726 ONU ber-Rx semuanya bernilai 3):
     *         0 logging, 1 LOS, 2 syncMib, 3 working, 4 dying gasp, 5 auth failed, 6 offline
     *  - 'v1' (firmware lama): 1 logging, 2 LOS, 3 syncMib, 4 working, 5 dying gasp, 6 auth failed, 7 offline
     * Dulu hanya 'v1' sehingga di C320 V2.1 semua ONU online terbaca "syncloss" dengan sinyal LOST.
     */
    public static function parsePhase($value, string $scheme = 'v2'): string
    {
        if (! is_numeric($value)) {
            return self::parseOnuStatus($value);
        }
        $map = $scheme === 'v1'
            ? [1 => 'logging', 2 => 'los', 3 => 'syncloss', 4 => 'online', 5 => 'dying-gasp', 6 => 'auth-failed', 7 => 'offline']
            : [0 => 'logging', 1 => 'los', 2 => 'syncloss', 3 => 'online', 4 => 'dying-gasp', 5 => 'auth-failed', 6 => 'offline'];

        return $map[(int) $value] ?? 'unknown';
    }

    /**
     * Tentukan skema kode fase dari data: nilai fase terbanyak pada ONU yang punya Rx valid = "working".
     * Tanpa ONU ber-Rx: nilai 7 hanya ada di skema v1; selain itu v2 (yang terverifikasi di perangkat).
     *
     * @param  array<string, mixed>  $phases  posisi => kode fase
     * @param  array<string, bool>  $hasRx  posisi => Rx valid
     */
    public static function detectPhaseScheme(array $phases, array $hasRx): ?string
    {
        $count = [];
        foreach ($phases as $key => $v) {
            if (! empty($hasRx[$key]) && is_numeric($v)) {
                $count[(int) $v] = ($count[(int) $v] ?? 0) + 1;
            }
        }
        if ($count) {
            arsort($count);
            $working = array_key_first($count);
            if ($working === 3 || $working === 4) {
                return $working === 4 ? 'v1' : 'v2';
            }
        }
        if (in_array(7, array_map('intval', array_filter($phases, 'is_numeric')), true)) {
            return 'v1';
        }

        return null;   // belum bisa ditentukan
    }

    /**
     * Tabel status ONU .28.2.1 (indeks ifIndex.onuId): 4 fase, 5 waktu terakhir online, 6 waktu terakhir putus,
     * 7 penyebab putus terakhir. Waktu dicatat dengan jam OLT.
     */
    const ONU_LAST_UP = '.1.3.6.1.4.1.3902.1012.3.28.2.1.5';
    const ONU_LAST_DOWN = '.1.3.6.1.4.1.3902.1012.3.28.2.1.6';
    const ONU_LAST_DOWN_CAUSE = '.1.3.6.1.4.1.3902.1012.3.28.2.1.7';

    /**
     * Kode penyebab putus terakhir. Diturunkan dari 789 ONU C320 V2.1.0 asli: semua ONU yang sedang dying gasp
     * berkode 9, yang sedang LOS berkode 2/3, yang offline sejak didaftarkan berkode 1. Kode lain ditampilkan
     * apa adanya ("kode N") sampai terkonfirmasi.
     */
    public static function downCause($code): ?string
    {
        if (! is_numeric($code)) {
            return null;
        }

        return match ((int) $code) {
            1 => null,   // belum pernah putus / tidak diketahui
            2 => 'LOS — optik/kabel putus',
            3 => 'LOSi — sinyal optik ONU hilang',
            9 => 'Dying gasp — listrik ONU mati',
            default => 'Putus (kode ' . (int) $code . ')',
        };
    }

    /** Waktu dari OLT; null bila jam OLT jelas belum diatur (tahun < 2015) atau kosong. */
    public static function oltTime($value): ?string
    {
        $v = trim((string) $value);
        if (! preg_match('/^(\d{4})-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $v, $m)) {
            return null;
        }

        return (int) $m[1] >= 2015 ? $v : null;
    }

    /** Keterangan status ONU untuk tampilan. */
    public static function statusReason(string $status): string
    {
        return match ($status) {
            'online' => 'Normal (Online)',
            'los' => 'LOS — optik/kabel putus',
            'dying-gasp' => 'Dying gasp — listrik ONU mati',
            'offline' => 'Offline',
            'logging' => 'Sedang registrasi',
            'syncloss' => 'Sinkronisasi MIB',
            'auth-failed' => 'Autentikasi gagal',
            default => 'Status tidak diketahui',
        };
    }

    /**
     * Nilai optik mentah → dBm sesuai skala tabel (lihat RX_POWER_TABLES). null = tidak ada sinyal / tidak valid.
     */
    public static function rxToDbm($rawValue, string $scale = 'auto'): ?float
    {
        if ($scale !== 'onu_rx') {
            return self::parseSignalToDbm($rawValue);
        }
        if (! is_numeric($rawValue)) {
            return null;
        }
        $v = (int) $rawValue;
        if ($v <= 0 || $v >= 65535) {
            return null;   // 65535 = ONU offline / tidak terbaca
        }
        $dbm = $v * 0.002 - 30;

        return $dbm < -50 || $dbm > 10 ? null : round($dbm, 2);
    }

    /**
     * Convert raw SNMP optical power reading to dBm.
     */
    public static function parseSignalToDbm($rawValue): ?float
    {
        if ($rawValue === null || $rawValue === '' || $rawValue === 'N/A') {
            return null;
        }

        $power = (float)$rawValue;

        // Common sentinel values for "no signal" / "offline"
        if ($power == 0 || $power == 65535 || $power == 65535000 || $power >= 2147483640) {
            return null;
        }

        // ZTE unsigned 16-bit negative representation (e.g. 63000..65534)
        if ($power > 30000 && $power < 65535) {
            $power = ($power - 65536);
        }

        // Value in 0.001 dBm (e.g. -20500 or 20500)
        if (abs($power) > 1000) {
            $dbm = $power / 1000;
        } elseif (abs($power) > 100) {
            // Value in 0.01 dBm (e.g. -2050)
            $dbm = $power / 100;
        } elseif (abs($power) > 40) {
            // Value in 0.1 dBm (e.g. -205)
            $dbm = $power / 10;
        } else {
            // Already direct dBm (e.g. -20.5)
            $dbm = $power;
        }

        // Valid GPON optical signal range check (-50 to +10 dBm)
        if ($dbm < -50 || $dbm > 20) {
            return null;
        }

        return round($dbm, 2);
    }

    /**
     * Parse binary / hex / text Serial Number from SNMP response to standard string.
     */
    public static function parseSn($sn): string
    {
        if ($sn === null || $sn === '') return '';
        $sn = (string) $sn;

        // snmpwalk CLI menampilkan SN biner sebagai "Hex-STRING: 5A 54 45 47 C1 23 45 67" — dulu dikembalikan
        // apa adanya (dengan spasi) sehingga tidak pernah cocok dengan SN pelanggan.
        $spaced = trim($sn, "\"' \t\r\n");
        if (preg_match('/^[0-9A-Fa-f]{2}([ :][0-9A-Fa-f]{2}){7}$/', $spaced)) {
            $sn = str_replace([' ', ':'], '', $spaced);
        }

        // Case 1: 8 raw binary bytes (First 4 = Vendor e.g. ZTEG, last 4 = hex serial)
        if (strlen($sn) === 8) {
            $vendor = substr($sn, 0, 4);
            $hex = bin2hex(substr($sn, 4, 4));
            if (ctype_print($vendor)) {
                return strtoupper($vendor . $hex);
            }
            return strtoupper(bin2hex($sn));
        }

        // Case 2: 16-character hex representation of 8 bytes
        if (strlen($sn) === 16 && ctype_xdigit($sn)) {
            $vendorHex = substr($sn, 0, 8);
            $vendor = @hex2bin($vendorHex);
            if ($vendor && ctype_alnum($vendor)) {
                return strtoupper($vendor . substr($sn, 8, 8));
            }
            return strtoupper($sn);
        }

        // Case 3: Already clean string like ZTEGC1234567, HWTC12345678, etc.
        $clean = trim($sn, "\"'\0\t\n\r ");
        if (preg_match('/^([A-Z]{4})([A-Z0-9]{8,12})$/i', $clean, $m)) {
            return strtoupper($m[1] . $m[2]);
        }

        if (ctype_print($clean) && strlen($clean) >= 6) {
            return $clean;
        }

        return strtoupper(bin2hex($sn));
    }

    /**
     * Format SNMP Timeticks to human readable string (e.g. "5d 04:12:30").
     */
    public static function formatUptime($ticks): string
    {
        if (preg_match('/(\d+):(\d+):(\d+)/', (string) $ticks)) {
            if (preg_match('/\)\s*(.*)/', (string) $ticks, $m)) {
                return $m[1];
            }
            return (string) $ticks;
        }

        $ticksVal = preg_replace('/[^0-9]/', '', (string) $ticks);
        if (!$ticksVal || !is_numeric($ticksVal)) return (string) $ticks;

        $seconds = (int)($ticksVal / 100);
        $days = floor($seconds / 86400);
        $seconds %= 86400;
        $hours = floor($seconds / 3600);
        $seconds %= 3600;
        $minutes = floor($seconds / 60);
        $seconds %= 60;

        $parts = [];
        if ($days > 0) $parts[] = "{$days}d";
        $parts[] = sprintf("%02d:%02d:%02d", $hours, $minutes, $seconds);

        return implode(" ", $parts);
    }
}
