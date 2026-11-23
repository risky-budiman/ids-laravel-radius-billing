<?php

namespace App\Services\Network;

use App\Models\Olt;
use Illuminate\Support\Facades\Cache;

/**
 * Tambah / ubah / hapus profil global OLT ZTE lewat SNMP (lewat ZteConfigWriter: pengaman, baca ulang, log).
 *
 * Kolom tulis dipetakan & diuji di C320 V2.1.0 asli (ZTE YABE) dengan profil UJI-:
 *  - T-CONT  .26.1.1   indeks 0x70000000+n; 2 nama, 3 fixed, 4 assured, 5 max, 6 tipe; RowStatus kolom 8.
 *  - Traffic .26.2.1   indeks 0x70000000+n; 3 CIR, 4 PIR; RowStatus kolom 6. Nama yang ditulis lewat SNMP selalu
 *                     terpotong 2 huruf di firmware ini (diuji 3 cara) → profil traffic BARU tidak dibuat dari aplikasi.
 *  - Profil VLAN .50.20.15.1  indeks nama; 2 mode tag (1), 3 VLAN, 4 prioritas; RowStatus kolom 50 (selalu terbaca 0).
 */
class ZteProfileManager
{
    public const NAME_RULE = '/^[A-Za-z0-9_\-]{1,30}$/';

    private ZteConfigService $reader;

    public function __construct(private Olt $olt, private ?ZteConfigWriter $writer = null, ?ZteConfigService $reader = null)
    {
        $this->writer ??= new ZteConfigWriter($olt);
        $this->reader = $reader ?? ZteConfigService::forOlt($olt);
    }

    // ── T-CONT ──────────────────────────────────────────────

    /** @return array{ok: bool, message: string} */
    public function saveTcont(?int $id, string $name, int $type, int $fixed, int $assured, int $max): array
    {
        if ($error = self::tcontError($name, $type, $fixed, $assured, $max)) {
            return $this->fail($error);
        }
        $profiles = $this->reader->tcontProfiles();
        $byName = array_column($profiles, null, 'name');
        if ($id === null) {
            if (isset($byName[$name])) {
                return $this->fail("Profil T-CONT {$name} sudah ada.");
            }
            $id = $this->freeId(array_column($profiles, 'id'));
        } else {
            $current = collect($profiles)->firstWhere('id', $id);
            if (! $current) {
                return $this->fail("Profil T-CONT nomor {$id} tidak ada di OLT.");
            }
            if ($current['name'] !== $name) {
                return $this->fail('Nama profil T-CONT tidak bisa diubah (hapus lalu buat baru).');
            }
        }
        if ($guard = $this->guard($name)) {
            return $guard;
        }

        $e = ZteConfigService::TCONT_PROFILE;
        $i = ZteConfigService::PROFILE_BASE + $id;
        // Nilai yang tidak dipakai tipe ini dikirim 0, agar tidak tersisa dari tipe sebelumnya
        $values = [["{$e}.3.{$i}", 'i', in_array($type, [1, 5], true) ? $fixed : 0], ["{$e}.4.{$i}", 'i', in_array($type, [2, 3, 5], true) ? $assured : 0],
            ["{$e}.5.{$i}", 'i', in_array($type, [3, 4, 5], true) ? $max : 0], ["{$e}.6.{$i}", 'i', $type]];
        $isNew = ! isset($byName[$name]);
        $step = $isNew
            ? ['label' => "Buat profil T-CONT {$name}", 'set' => array_merge([["{$e}.2.{$i}", 's', $name]], $values, [["{$e}.8.{$i}", 'i', 4]]),
                'rowstatus' => ["{$e}.8.{$i}"], 'rollback' => [["{$e}.8.{$i}", 'i', 6]]]
            : ['label' => "Ubah profil T-CONT {$name}", 'set' => $values];

        return $this->run($step);
    }

    public function deleteTcont(int $id): array
    {
        $p = collect($this->reader->tcontProfiles())->firstWhere('id', $id);
        if (! $p) {
            return $this->fail("Profil T-CONT nomor {$id} tidak ada di OLT.");
        }
        if ($guard = $this->guard($p['name'])) {
            return $guard;
        }
        if ($n = $this->usage(ZteConfigService::ONU_TCONT . '.3', $p['index'])) {
            return $this->fail("Profil T-CONT {$p['name']} masih dipakai {$n} T-CONT ONU — tidak dihapus.");
        }
        $e = ZteConfigService::TCONT_PROFILE;

        return $this->run(['label' => "Hapus profil T-CONT {$p['name']}", 'set' => [["{$e}.8.{$p['index']}", 'i', 6]], 'verify' => [],
            'after' => fn () => collect($this->reader->tcontProfiles())->firstWhere('id', $id) === null]);
    }

    public static function tcontError(string $name, int $type, int $fixed, int $assured, int $max): ?string
    {
        if (! preg_match(self::NAME_RULE, $name)) {
            return 'Nama profil hanya huruf, angka, - dan _ (maks. 30).';
        }
        foreach ([$fixed, $assured, $max] as $v) {
            if ($v < 0 || $v > 10000000) {
                return 'Bandwidth harus 0–10.000.000 kbps.';
            }
        }

        return match ($type) {
            1 => $fixed < 128 ? 'Tipe 1 butuh bandwidth fixed (min. 128 kbps).' : null,
            2 => $assured < 128 ? 'Tipe 2 butuh bandwidth assured (min. 128 kbps).' : null,
            3 => $assured < 128 || $max <= $assured ? 'Tipe 3 butuh assured (min. 128) dan maksimum lebih besar dari assured.' : null,
            4 => $max < 128 ? 'Tipe 4 butuh bandwidth maksimum (min. 128 kbps).' : null,
            5 => $fixed < 128 || $assured < 128 || $max <= $fixed + $assured ? 'Tipe 5 butuh fixed, assured, dan maksimum lebih besar dari fixed + assured.' : null,
            default => 'Tipe DBA harus 1–5.',
        };
    }

    // ── Traffic (GEM) ──────────────────────────────────────

    public function updateTraffic(int $id, int $cir, int $pir): array
    {
        $p = collect($this->reader->trafficProfiles())->firstWhere('id', $id);
        if (! $p) {
            return $this->fail("Profil traffic nomor {$id} tidak ada di OLT.");
        }
        if ($cir < 0 || $pir < 64 || $cir > $pir || $pir > 10000000) {
            return $this->fail('PIR min. 64 kbps dan CIR tidak boleh lebih besar dari PIR.');
        }
        if ($guard = $this->guard($p['name'])) {
            return $guard;
        }
        $e = ZteConfigService::TRAFFIC_PROFILE;

        return $this->run(['label' => "Ubah profil traffic {$p['name']}", 'set' => [["{$e}.3.{$p['index']}", 'i', $cir], ["{$e}.4.{$p['index']}", 'i', $pir]]]);
    }

    public function deleteTraffic(int $id): array
    {
        $p = collect($this->reader->trafficProfiles())->firstWhere('id', $id);
        if (! $p) {
            return $this->fail("Profil traffic nomor {$id} tidak ada di OLT.");
        }
        if ($guard = $this->guard($p['name'])) {
            return $guard;
        }
        $n = $this->usage(ZteConfigService::ONU_GEM . '.6', $p['index']) + $this->usage(ZteConfigService::ONU_GEM . '.7', $p['index']);
        if ($n) {
            return $this->fail("Profil traffic {$p['name']} masih dipakai GEM port ONU — tidak dihapus.");
        }
        $e = ZteConfigService::TRAFFIC_PROFILE;

        return $this->run(['label' => "Hapus profil traffic {$p['name']}", 'set' => [["{$e}.6.{$p['index']}", 'i', 6]], 'verify' => [],
            'after' => fn () => collect($this->reader->trafficProfiles())->firstWhere('id', $id) === null]);
    }

    // ── Profil VLAN ────────────────────────────────────────

    public function saveVlanProfile(string $name, int $vid, int $priority): array
    {
        if (! preg_match(self::NAME_RULE, $name)) {
            return $this->fail('Nama profil hanya huruf, angka, - dan _ (maks. 30).');
        }
        if ($vid < 1 || $vid > 4094 || $priority < 0 || $priority > 7) {
            return $this->fail('VLAN 1–4094, prioritas 0–7.');
        }
        if ($guard = $this->guard($name)) {
            return $guard;
        }
        $e = ZteConfigService::VLAN_PROFILE;
        $n = ZteConfigService::encodeName($name);
        $exists = collect($this->reader->vlanProfiles())->firstWhere('name', $name) !== null;
        $values = [["{$e}.3.{$n}", 'i', $vid], ["{$e}.4.{$n}", 'i', $priority]];

        return $this->run($exists
            ? ['label' => "Ubah profil VLAN {$name}", 'set' => $values]
            : ['label' => "Buat profil VLAN {$name}", 'set' => array_merge([["{$e}.2.{$n}", 'i', 1]], $values, [["{$e}.50.{$n}", 'i', 4]]),
                'rowstatus' => ["{$e}.2.{$n}", "{$e}.50.{$n}"], 'rollback' => [["{$e}.50.{$n}", 'i', 6]]]);
    }

    public function deleteVlanProfile(string $name): array
    {
        if (! collect($this->reader->vlanProfiles())->firstWhere('name', $name)) {
            return $this->fail("Profil VLAN {$name} tidak ada di OLT.");
        }
        if ($guard = $this->guard($name)) {
            return $guard;
        }
        $e = ZteConfigService::VLAN_PROFILE;
        $n = ZteConfigService::encodeName($name);

        return $this->run(['label' => "Hapus profil VLAN {$name}", 'set' => [["{$e}.50.{$n}", 'i', 6]], 'verify' => [],
            'after' => fn () => collect($this->reader->vlanProfiles())->firstWhere('name', $name) === null]);
    }

    // ── bantu ──────────────────────────────────────────────

    private function guard(string $name): ?array
    {
        [$ok, $why] = $this->writer->profileAllowed($name);

        return $ok ? null : $this->fail($why);
    }

    /** Nomor profil kosong terkecil (1–1000). */
    private function freeId(array $used): int
    {
        for ($i = 1; $i <= 1000; $i++) {
            if (! in_array($i, $used, true)) {
                return $i;
            }
        }

        throw new \RuntimeException('Tidak ada nomor profil kosong.');
    }

    /** Jumlah baris per ONU yang memakai indeks profil ini (walk satu kolom seluruh OLT, ±1 detik). */
    private function usage(string $column, int $profileIndex): int
    {
        return count(array_filter($this->reader->column($column), fn ($v) => (int) $v === $profileIndex));
    }

    private function run(array $step): array
    {
        $after = $step['after'] ?? null;
        unset($step['after']);
        $r = $this->writer->apply($step);
        if ($r['ok'] && $after && ! $after()) {
            $r = ['ok' => false, 'message' => 'OLT menerima perintah, tetapi profil masih terbaca.'];
        }
        Cache::forget("zte_profiles_{$this->olt->id}");

        return ['ok' => $r['ok'], 'message' => ($r['ok'] ? $step['label'] . ': ' : '') . $r['message']];
    }

    private function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
