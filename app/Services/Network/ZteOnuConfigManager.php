<?php

namespace App\Services\Network;

use App\Models\Olt;

/**
 * T-CONT & GEM port satu ONU ZTE lewat SNMP (ZteConfigWriter: pengaman mode uji, baca ulang, log).
 *
 * Dipetakan & diuji di C320 V2.1.0 asli pada ONU uji 1/1/7:99 (indeks ifIndex.onuId.<nomor>):
 *  - T-CONT .30.1.1: 2 nama, 3 profil T-CONT; RowStatus kolom 8 (alloc-id diisi OLT). Hapus diproses OLT sesaat.
 *  - GEM    .30.2.1: 2 nama, 4 T-CONT, 6 traffic naik, 7 traffic turun; RowStatus kolom 10 (gemport diisi OLT).
 *    Kolom 11 BUKAN RowStatus (menulis 4 ke sana mengubah nilainya) — tidak pernah ditulis.
 * Setiap aksi didahului cek SN di posisi itu, agar tidak mengenai ONU lain bila posisi sudah dipakai ulang.
 */
class ZteOnuConfigManager
{
    private ZteConfigService $reader;

    public function __construct(private Olt $olt, private ?ZteConfigWriter $writer = null, ?ZteConfigService $reader = null,
        private ?OltGateway $gateway = null)
    {
        $this->writer ??= new ZteConfigWriter($olt);
        $this->reader = $reader ?? ZteConfigService::forOlt($olt);
        $this->gateway ??= new OltGateway($olt);
    }

    public function setTcontProfile(string $index, string $sn, int $tcont, string $profile): array
    {
        return $this->onu($index, $sn, function (array $p, string $sfx, array $cfg, array $profiles) use ($tcont, $profile) {
            $t = collect($cfg['tconts'])->firstWhere('id', $tcont);
            $idx = $this->profileIndex($profiles['tcont'], $profile);
            if (! $t) {
                return $this->fail("T-CONT {$tcont} tidak ada di ONU ini.");
            }
            if ($idx === null) {
                return $this->fail("Profil T-CONT {$profile} tidak ada di OLT.");
            }

            return $this->run(['label' => "ONU {$this->pos($p)}: T-CONT {$tcont} → profil {$profile}",
                'set' => [[ZteConfigService::ONU_TCONT . ".3.{$sfx}.{$tcont}", 'i', $idx]]]);
        });
    }

    public function setGemTraffic(string $index, string $sn, int $gem, string $up, string $down): array
    {
        return $this->onu($index, $sn, function (array $p, string $sfx, array $cfg, array $profiles) use ($gem, $up, $down) {
            $g = collect($cfg['gems'])->firstWhere('id', $gem);
            [$iu, $id] = [$this->profileIndex($profiles['traffic'], $up), $this->profileIndex($profiles['traffic'], $down)];
            if (! $g) {
                return $this->fail("GEM port {$gem} tidak ada di ONU ini.");
            }
            if ($iu === null || $id === null) {
                return $this->fail('Profil traffic tidak ada di OLT.');
            }
            $e = ZteConfigService::ONU_GEM;

            return $this->run(['label' => "ONU {$this->pos($p)}: GEM {$gem} → traffic {$up} / {$down}",
                'set' => [["{$e}.6.{$sfx}.{$gem}", 'i', $iu], ["{$e}.7.{$sfx}.{$gem}", 'i', $id]]]);
        });
    }

    /** Tambah T-CONT baru + GEM port di atasnya (nomor kosong terkecil untuk keduanya). */
    public function addService(string $index, string $sn, string $name, string $tcontProfile, string $traffic): array
    {
        if (! preg_match('/^[A-Za-z0-9_\-]{1,20}$/', $name)) {
            return $this->fail('Nama hanya huruf, angka, - dan _ (maks. 20).');
        }

        return $this->onu($index, $sn, function (array $p, string $sfx, array $cfg, array $profiles) use ($name, $tcontProfile, $traffic) {
            $tp = $this->profileIndex($profiles['tcont'], $tcontProfile);
            $gp = $this->profileIndex($profiles['traffic'], $traffic);
            if ($tp === null || $gp === null) {
                return $this->fail('Profil T-CONT atau traffic tidak ada di OLT.');
            }
            $t = $this->free(array_column($cfg['tconts'], 'id'), 8);
            $g = $this->free(array_column($cfg['gems'], 'id'), 32);
            if (! $t || ! $g) {
                return $this->fail('ONU ini sudah memakai semua nomor T-CONT/GEM.');
            }
            $te = ZteConfigService::ONU_TCONT;
            $ge = ZteConfigService::ONU_GEM;
            $r = $this->run(['label' => "ONU {$this->pos($p)}: tambah T-CONT {$t} {$name} ({$tcontProfile})",
                'set' => [["{$te}.2.{$sfx}.{$t}", 's', $name], ["{$te}.3.{$sfx}.{$t}", 'i', $tp], ["{$te}.8.{$sfx}.{$t}", 'i', 4]],
                'rowstatus' => ["{$te}.8.{$sfx}.{$t}"], 'rollback' => [["{$te}.8.{$sfx}.{$t}", 'i', 6]]]);
            if (! $r['ok']) {
                return $r;
            }
            $r2 = $this->run(['label' => "ONU {$this->pos($p)}: tambah GEM {$g} {$name} di T-CONT {$t} ({$traffic})",
                'set' => [["{$ge}.2.{$sfx}.{$g}", 's', $name], ["{$ge}.4.{$sfx}.{$g}", 'i', $t], ["{$ge}.6.{$sfx}.{$g}", 'i', $gp],
                    ["{$ge}.7.{$sfx}.{$g}", 'i', $gp], ["{$ge}.10.{$sfx}.{$g}", 'i', 4]],
                'rowstatus' => ["{$ge}.10.{$sfx}.{$g}"], 'rollback' => [["{$ge}.10.{$sfx}.{$g}", 'i', 6]]]);
            if (! $r2['ok']) {
                // GEM gagal: T-CONT yang baru dibuat tidak dibiarkan tergantung
                $this->writer->apply(['label' => "ONU {$this->pos($p)}: batalkan T-CONT {$t}", 'set' => [["{$te}.8.{$sfx}.{$t}", 'i', 6]], 'verify' => []]);

                return $this->fail($r2['message'] . ' T-CONT yang baru dibuat dihapus lagi.');
            }

            return ['ok' => true, 'message' => "T-CONT {$t} + GEM {$g} ({$name}) ditambahkan dan terverifikasi."];
        });
    }

    /** Hapus GEM port (dan T-CONT-nya bila tidak dipakai GEM lain). */
    public function removeGem(string $index, string $sn, int $gem): array
    {
        return $this->onu($index, $sn, function (array $p, string $sfx, array $cfg) use ($gem) {
            $g = collect($cfg['gems'])->firstWhere('id', $gem);
            if (! $g) {
                return $this->fail("GEM port {$gem} tidak ada di ONU ini.");
            }
            $ge = ZteConfigService::ONU_GEM;
            $r = $this->run(['label' => "ONU {$this->pos($p)}: hapus GEM {$gem} {$g['name']}", 'set' => [["{$ge}.10.{$sfx}.{$gem}", 'i', 6]], 'verify' => []]);
            if (! $r['ok']) {
                return $r;
            }
            $others = collect($cfg['gems'])->where('id', '!=', $gem)->where('tcont', $g['tcont'])->count();
            if (! $others && collect($cfg['tconts'])->firstWhere('id', $g['tcont'])) {
                $te = ZteConfigService::ONU_TCONT;
                $r = $this->run(['label' => "ONU {$this->pos($p)}: hapus T-CONT {$g['tcont']}", 'set' => [["{$te}.8.{$sfx}.{$g['tcont']}", 'i', 6]], 'verify' => []]);
                if (! $r['ok']) {
                    return $this->fail("GEM {$gem} terhapus, tetapi T-CONT {$g['tcont']} gagal dihapus: {$r['message']}");
                }

                return ['ok' => true, 'message' => "GEM {$gem} dan T-CONT {$g['tcont']} dihapus."];
            }

            return ['ok' => true, 'message' => "GEM {$gem} dihapus."];
        });
    }

    // ── Service-port OLT (vport → VLAN) ────────────────────

    /** Tambah service-port di vport ONU ini. $vlan harus ada di tabel VLAN OLT; $userVlan = VLAN dari ONU. */
    public function addServicePort(string $index, string $sn, int $vport, string $name, int $userVlan, int $vlan, ?int $id = null): array
    {
        if (! preg_match('/^[A-Za-z0-9_\-]{1,20}$/', $name)) {
            return $this->fail('Nama hanya huruf, angka, - dan _ (maks. 20).');
        }
        if ($error = self::vlanError($userVlan, $vlan)) {
            return $this->fail($error);
        }

        return $this->onu($index, $sn, function (array $p, string $sfx, array $cfg) use ($vport, $name, $userVlan, $vlan, $id) {
            if (! collect($cfg['vports'])->firstWhere('id', $vport)) {
                return $this->fail("vport {$vport} tidak ada di ONU ini.");
            }
            if (! collect($this->reader->vlans())->firstWhere('vid', $vlan)) {
                return $this->fail("VLAN {$vlan} belum dibuat di OLT (tab VLAN).");
            }
            $vif = ZteOids::vportIfIndex($p['slot'], $p['port'], $p['onu_id'], $vport);
            if ($vif === null) {
                return $this->fail('Penomoran service-port untuk posisi ini belum terverifikasi (baru slot 1).');
            }
            $id ??= max([0, ...array_column($cfg['service_ports'], 'id')]) + 1;

            return $this->run($this->servicePortStep($p, $vif, $vport, $id, $name, $userVlan, $vlan));
        });
    }

    public function removeServicePort(string $index, string $sn, int $vport, int $id): array
    {
        return $this->onu($index, $sn, function (array $p, string $sfx, array $cfg) use ($vport, $id) {
            $sp = collect($cfg['service_ports'])->first(fn ($s) => $s['vport'] === $vport && $s['id'] === $id);
            if (! $sp) {
                return $this->fail("Service-port {$id} di vport {$vport} tidak ada.");
            }
            $vif = ZteOids::vportIfIndex($p['slot'], $p['port'], $p['onu_id'], $vport);
            $e = ZteConfigService::SERVICE_PORT;

            return $this->run(['label' => "ONU {$this->pos($p)}: hapus service-port {$id} {$sp['name']} (VLAN {$sp['vlan']})",
                'set' => [["{$e}.100.{$vif}.{$id}", 'i', 6]], 'verify' => []]);
        });
    }

    /** Ganti VLAN service-port: baris aktif tidak bisa diubah, jadi dihapus lalu dibuat ulang (nama & nomor sama). */
    public function changeServicePortVlan(string $index, string $sn, int $vport, int $id, int $userVlan, int $vlan): array
    {
        if ($error = self::vlanError($userVlan, $vlan)) {
            return $this->fail($error);
        }

        return $this->onu($index, $sn, function (array $p, string $sfx, array $cfg) use ($vport, $id, $userVlan, $vlan) {
            $sp = collect($cfg['service_ports'])->first(fn ($s) => $s['vport'] === $vport && $s['id'] === $id);
            if (! $sp) {
                return $this->fail("Service-port {$id} di vport {$vport} tidak ada.");
            }
            if (! collect($this->reader->vlans())->firstWhere('vid', $vlan)) {
                return $this->fail("VLAN {$vlan} belum dibuat di OLT (tab VLAN).");
            }
            $vif = ZteOids::vportIfIndex($p['slot'], $p['port'], $p['onu_id'], $vport);
            $e = ZteConfigService::SERVICE_PORT;
            $del = $this->run(['label' => "ONU {$this->pos($p)}: hapus service-port {$id} (ganti VLAN)", 'set' => [["{$e}.100.{$vif}.{$id}", 'i', 6]], 'verify' => []]);
            if (! $del['ok']) {
                return $del;
            }
            // OLT memproses hapus sesaat: buat ulang segera ditolak (CommitFailed) → coba lagi beberapa kali
            for ($try = 0; $try < 4; $try++) {
                usleep(2000000);
                $new = $this->run($this->servicePortStep($p, $vif, $vport, $id, $sp['name'], $userVlan, $vlan));
                if ($new['ok'] || ! str_contains($new['message'], 'CommitFailed')) {
                    break;
                }
            }
            if ($new['ok']) {
                return ['ok' => true, 'message' => "Service-port {$id} {$sp['name']}: VLAN {$sp['user_vlan']}/{$sp['vlan']} → {$userVlan}/{$vlan}."];
            }
            // Gagal: pulihkan service-port lama
            $back = $this->run($this->servicePortStep($p, $vif, $vport, $id, $sp['name'], $sp['user_vlan'], $sp['vlan']));
            if (! $back['ok']) {
                usleep(3000000);
                $back = $this->run($this->servicePortStep($p, $vif, $vport, $id, $sp['name'], $sp['user_vlan'], $sp['vlan']));
            }

            return $this->fail("Ganti VLAN gagal: {$new['message']} " . ($back['ok'] ? 'Service-port lama dipulihkan.' : "PERHATIAN: service-port lama gagal dipulihkan ({$back['message']}); buat ulang lewat CLI."));
        });
    }

    /**
     * Sementara user-vlan harus sama dengan VLAN OLT: semua 2.367 service-port di OLT asli memakai pola itu, dan arti
     * pasti kolom 9/14/15 belum terbukti. VLAN harus sudah ada di OLT: menulis VLAN baru membuat OLT membuat VLAN itu
     * sendiri (teramati: VLAN 999 terbuat saat uji kolom) — tabel VLAN tidak bisa dihapus lewat SNMP (noAccess).
     */
    public static function vlanError(int $userVlan, int $vlan): ?string
    {
        if ($vlan < 1 || $vlan > 4094) {
            return 'VLAN 1–4094.';
        }

        return $userVlan !== $vlan ? 'Untuk saat ini user-VLAN harus sama dengan VLAN OLT (seperti semua service-port yang ada di OLT).' : null;
    }

    /** Langkah buat service-port. Kolom & nilai dari service-port C320 asli (kolom 6/8/12/16/23 ditolak OLT bila ditulis). */
    private function servicePortStep(array $p, int $vif, int $vport, int $id, string $name, int $userVlan, int $vlan): array
    {
        $e = ZteConfigService::SERVICE_PORT;
        $x = "{$vif}.{$id}";

        return ['label' => "ONU {$this->pos($p)}: service-port {$id} {$name} vport {$vport} user-vlan {$userVlan} vlan {$vlan}",
            'set' => [["{$e}.3.{$x}", 's', $name], ["{$e}.4.{$x}", 'i', 4], ["{$e}.5.{$x}", 'i', $userVlan], ["{$e}.7.{$x}", 'i', 1], ["{$e}.9.{$x}", 'i', $vlan],
                ["{$e}.10.{$x}", 'i', 0], ["{$e}.11.{$x}", 'i', 0], ["{$e}.14.{$x}", 'i', $userVlan], ["{$e}.15.{$x}", 'i', $vlan], ["{$e}.17.{$x}", 'i', 0],
                ["{$e}.18.{$x}", 'i', 2], ["{$e}.22.{$x}", 'i', 1], ["{$e}.24.{$x}", 'i', 0], ["{$e}.100.{$x}", 'i', 4]],
            'verify' => ["{$e}.3.{$x}" => ['s', $name], "{$e}.14.{$x}" => ['i', $userVlan], "{$e}.15.{$x}" => ['i', $vlan]],
            'rollback' => [["{$e}.100.{$x}", 'i', 6]]];
    }

    // ── bantu ──────────────────────────────────────────────

    /** Pengaman + cek SN + baca konfigurasi ONU, lalu jalankan $do. */
    private function onu(string $index, string $sn, \Closure $do): array
    {
        $p = ZteOids::parseOnuPosition($index);
        if (! $p) {
            return $this->fail('Format posisi ONU tidak dikenali.');
        }
        [$ok, $why] = $this->writer->onuAllowed($p['shelf'], $p['slot'], $p['port'], $p['onu_id']);
        if (! $ok) {
            return $this->fail($why);
        }
        $check = $this->gateway->verifyOnuSerial($p['shelf'], $p['slot'], $p['port'], $p['onu_id'], $sn);
        if (! $check['ok']) {
            return $this->fail('Dibatalkan: ' . $check['reason']);
        }
        $sfx = ZteOids::ifIndex($p['shelf'], $p['slot'], $p['port']) . ".{$p['onu_id']}";
        $profiles = $this->reader->profiles();
        $cfg = $this->reader->onuConfig(ZteOids::ifIndex($p['shelf'], $p['slot'], $p['port']), $p['onu_id'], $profiles);

        return $do($p, $sfx, $cfg, $profiles);
    }

    private function profileIndex(array $list, string $name): ?int
    {
        $p = collect($list)->firstWhere('name', $name);

        return $p ? (int) $p['index'] : null;
    }

    private function free(array $used, int $max): ?int
    {
        for ($i = 1; $i <= $max; $i++) {
            if (! in_array($i, $used, true)) {
                return $i;
            }
        }

        return null;
    }

    private function pos(array $p): string
    {
        return "{$p['shelf']}/{$p['slot']}/{$p['port']}:{$p['onu_id']}";
    }

    private function run(array $step): array
    {
        $r = $this->writer->apply($step);

        return ['ok' => $r['ok'], 'message' => ($r['ok'] ? $step['label'] . ': ' : '') . $r['message']];
    }

    private function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
