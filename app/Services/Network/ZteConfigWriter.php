<?php

namespace App\Services\Network;

use App\Models\ActivityLog;
use App\Models\Olt;

/**
 * Penulisan konfigurasi OLT ZTE lewat SNMP dengan pengaman berlapis:
 *
 *  1. Saklar utama config('zte.write_enabled') — bawaan mati.
 *  2. Mode uji (bawaan aktif): tulis per ONU hanya ke posisi di config('zte.write_test_onus'); tulis profil global
 *     hanya untuk nama berawalan config('zte.test_profile_prefix') ("UJI-").
 *  3. Nilai lama dibaca dulu; semua nilai dikirim dalam SATU SET; lalu dibaca ulang dan dibandingkan. Bila tidak
 *     cocok, nilai lama dikembalikan (atau langkah rollback yang diberikan pemanggil dijalankan).
 *  4. Setiap tulis (berhasil, gagal, dibatalkan) dicatat di Log Aktivitas berikut OID & nilainya.
 *
 * Bentuk langkah: ['label' => …, 'set' => [[oid, tipe, nilai], …], 'verify' => [oid => nilai]?, 'rollback' => [[…]]?].
 * 'verify' bawaan = semua nilai di 'set' kecuali kolom RowStatus (ditandai 'rowstatus' => [oid, …]).
 */
class ZteConfigWriter
{
    private SnmpService $write;

    private SnmpService $read;

    public function __construct(private Olt $olt, ?SnmpService $write = null, ?SnmpService $read = null)
    {
        $this->write = $write ?? SnmpService::forWrite($olt);
        $this->read = $read ?? SnmpService::fromOlt($olt);
    }

    /** Apakah ONU di posisi ini boleh ditulis sekarang (dengan alasan bila tidak). */
    public function onuAllowed(int $shelf, int $slot, int $port, int $onuId): array
    {
        if (! config('zte.write_enabled')) {
            return [false, 'Penulisan konfigurasi ZTE dimatikan (ZTE_WRITE_ENABLED=false).'];
        }
        if (! str_contains(strtoupper((string) $this->olt->olt_type), 'ZTE')) {
            return [false, 'Hanya untuk OLT ZTE.'];
        }
        if (! config('zte.write_test_only')) {
            return [true, 'Mode uji tidak aktif.'];
        }
        foreach (config('zte.write_test_onus', []) as $entry) {
            [$oltId, $position] = array_pad(explode(':', $entry, 2), 2, '');
            $p = ZteOids::parseOnuPosition($position);
            if ((int) $oltId === (int) $this->olt->id && $p && [$p['shelf'], $p['slot'], $p['port'], $p['onu_id']] === [$shelf ?: 1, $slot, $port, $onuId]) {
                return [true, 'ONU uji.'];
            }
        }

        return [false, "Mode uji: hanya ONU uji yang boleh ditulis ({$shelf}/{$slot}/{$port}:{$onuId} bukan ONU uji)."];
    }

    /** Apakah profil global dengan nama ini boleh ditulis sekarang. */
    public function profileAllowed(string $name): array
    {
        if (! config('zte.write_enabled')) {
            return [false, 'Penulisan konfigurasi ZTE dimatikan (ZTE_WRITE_ENABLED=false).'];
        }
        $prefix = (string) config('zte.test_profile_prefix', 'UJI-');
        if (config('zte.write_test_only') && ! str_starts_with($name, $prefix)) {
            return [false, "Mode uji: hanya profil berawalan {$prefix} yang boleh ditulis."];
        }

        return [true, 'OK'];
    }

    /**
     * Jalankan langkah tulis yang sudah lolos pengaman (panggil onuAllowed/profileAllowed dulu).
     * $dryRun = hanya kembalikan rencana tanpa mengirim apa pun.
     *
     * @return array{ok: bool, message: string, before: array, after: array, rolled_back: bool, plan: array}
     */
    public function apply(array $step, bool $dryRun = false): array
    {
        $set = $step['set'] ?? [];
        $label = (string) ($step['label'] ?? 'Tulis SNMP');
        $rowStatus = array_map(fn ($o) => '.' . ltrim($o, '.'), $step['rowstatus'] ?? []);
        $verify = $step['verify'] ?? null;
        if ($verify === null) {
            $verify = [];
            foreach ($set as [$oid, $type, $value]) {
                if (! in_array('.' . ltrim($oid, '.'), $rowStatus, true)) {
                    $verify['.' . ltrim($oid, '.')] = [$type, $value];
                }
            }
        } else {
            $verify = array_map(fn ($v) => is_array($v) ? $v : ['s', $v], $verify);
        }
        $plan = ['label' => $label, 'set' => array_map(fn ($v) => [$v[0], $v[1], $v[1] === 'x' ? bin2hex((string) $v[2]) : $v[2]], $set)];

        $before = [];
        foreach (array_keys($verify) as $oid) {
            $before[$oid] = $this->read->getSafe($oid);
        }
        if ($dryRun) {
            return ['ok' => true, 'message' => 'Simulasi: tidak ada yang dikirim.', 'before' => $before, 'after' => [], 'rolled_back' => false, 'plan' => $plan];
        }

        try {
            $this->write->setMany($set);
        } catch (\Throwable $e) {
            $this->log('zte_write_failed', "{$label}: {$e->getMessage()}", $plan + ['before' => $before]);

            return ['ok' => false, 'message' => $e->getMessage(), 'before' => $before, 'after' => [], 'rolled_back' => false, 'plan' => $plan];
        }

        [$after, $mismatch] = $this->readBack($verify);
        if (! $mismatch) {
            $this->log('zte_write', $label, $plan + ['before' => $before, 'after' => $after]);

            return ['ok' => true, 'message' => 'Tertulis dan terverifikasi.', 'before' => $before, 'after' => $after, 'rolled_back' => false, 'plan' => $plan];
        }

        // Tidak sesuai: kembalikan
        $rollback = $step['rollback'] ?? $this->restoreStep($verify, $before);
        $rolledBack = false;
        try {
            if ($rollback) {
                $this->write->setMany($rollback);
                $rolledBack = true;
            }
        } catch (\Throwable $e) {
            $mismatch[] = 'rollback gagal: ' . $e->getMessage();
        }
        $message = 'Hasil baca ulang tidak sesuai (' . implode('; ', $mismatch) . ')' . ($rolledBack ? ' — nilai lama dikembalikan.' : '.');
        $this->log('zte_write_failed', "{$label}: {$message}", $plan + ['before' => $before, 'after' => $after]);

        return ['ok' => false, 'message' => $message, 'before' => $before, 'after' => $after, 'rolled_back' => $rolledBack, 'plan' => $plan];
    }

    /** @return array{0: array, 1: list<string>} [nilai sesudah, daftar ketidakcocokan] */
    private function readBack(array $verify): array
    {
        $after = [];
        $mismatch = [];
        foreach ($verify as $oid => [$type, $expected]) {
            $actual = $this->read->getSafe($oid);
            $after[$oid] = $actual;
            if (! self::same($type, $expected, $actual)) {
                $mismatch[] = "{$oid}: diharapkan " . self::show($type, $expected) . ', terbaca ' . self::show($type, $actual);
            }
        }

        return [$after, $mismatch];
    }

    /** Langkah pengembalian otomatis: tulis ulang nilai lama untuk OID yang sebelumnya ada. */
    private function restoreStep(array $verify, array $before): array
    {
        $out = [];
        foreach ($verify as $oid => [$type]) {
            if ($before[$oid] !== null) {
                $out[] = [$oid, $type, $type === 'x' ? ZteConfigService::bytes($before[$oid]) : $before[$oid]];
            }
        }

        return $out;
    }

    private static function same(string $type, $expected, $actual): bool
    {
        if ($actual === null) {
            return false;
        }

        return match ($type) {
            'i', 'u' => (string) (int) $expected === trim((string) $actual),
            'x' => (string) $expected === ZteConfigService::bytes($actual),
            default => trim((string) $expected) === trim((string) $actual, " \"\r\n"),
        };
    }

    private static function show(string $type, $v): string
    {
        if ($v === null) {
            return '(tidak ada)';
        }

        return $type === 'x' || preg_match('/[^\x20-\x7E]/', (string) $v) ? 'hex:' . bin2hex(ZteConfigService::bytes($v)) : '"' . $v . '"';
    }

    private function log(string $action, string $description, array $props): void
    {
        try {
            ActivityLog::log($action, "OLT {$this->olt->name}: {$description}", $this->olt, $props);
        } catch (\Throwable) {
            // log tidak boleh menggagalkan hasil tulis yang sudah terjadi
        }
    }
}
