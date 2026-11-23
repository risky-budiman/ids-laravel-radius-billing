<?php

namespace App\Console\Commands;

use App\Models\Olt;
use App\Services\Network\SnmpService;
use App\Services\Network\ZteOids;
use Illuminate\Console\Command;

/**
 * Potret (HANYA BACA) semua tabel konfigurasi ZTE untuk satu ONU + tabel profil global, lalu bandingkan dua potret.
 *
 * Dipakai untuk memetakan penulisan SNMP tanpa file MIB: potret ONU cadangan → teknisi mengonfigurasi lewat CLI
 * (daftar ONU, T-CONT, GEM, service-port, WAN PPPoE) → potret lagi → --diff menunjukkan baris/kolom persis
 * yang harus ditulis aplikasi.
 *
 *   php artisan olt:zte-snapshot "ZTE YABE" 1/1/16:120 --label=sebelum
 *   php artisan olt:zte-snapshot "ZTE YABE" 1/1/16:120 --label=sesudah --diff=sebelum
 */
class ZteSnapshotCommand extends Command
{
    protected $signature = 'olt:zte-snapshot {olt : Nama atau ID OLT} {position : Posisi ONU, mis. 1/1/16:120}
        {--label=snapshot : Nama file potret} {--diff= : Label potret pembanding}';

    protected $description = 'Potret (hanya baca) tabel konfigurasi ZTE satu ONU dan bandingkan dengan potret lain';

    /** Tabel per ONU (indeks diawali ifIndex.onuId). */
    private const ONU_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.28.1.1', '.1.3.6.1.4.1.3902.1012.3.28.2.1', '.1.3.6.1.4.1.3902.1012.3.28.10.1',
        '.1.3.6.1.4.1.3902.1012.3.28.11.1', '.1.3.6.1.4.1.3902.1012.3.27.4.1', '.1.3.6.1.4.1.3902.1012.3.30.1.1',
        '.1.3.6.1.4.1.3902.1012.3.30.2.1', '.1.3.6.1.4.1.3902.1012.3.30.3.1', '.1.3.6.1.4.1.3902.1012.3.50.13.1.1',
        '.1.3.6.1.4.1.3902.1012.3.50.13.2.1', '.1.3.6.1.4.1.3902.1012.3.50.13.3.1', '.1.3.6.1.4.1.3902.1012.3.50.14.1.1',
        '.1.3.6.1.4.1.3902.1012.3.50.15.3.1', '.1.3.6.1.4.1.3902.1012.3.50.15.5.1', '.1.3.6.1.4.1.3902.1012.3.50.17.1.1',
        '.1.3.6.1.4.1.3902.1012.3.50.17.2.1', '.1.3.6.1.4.1.3902.1012.3.50.17.6.1', '.1.3.6.1.4.1.3902.1012.3.50.19.3.1',
        '.1.3.6.1.4.1.3902.1012.3.50.21.1.1', '.1.3.6.1.4.1.3902.1012.3.50.24.2.1', '.1.3.6.1.4.1.3902.1012.3.50.25.2.1',
        '.1.3.6.1.4.1.3902.1012.3.50.26.2.1', '.1.3.6.1.4.1.3902.1012.3.50.28.3.1',
    ];

    /** Tabel global kecil (dibaca utuh). */
    private const GLOBAL_TABLES = [
        '.1.3.6.1.4.1.3902.1012.3.26.1', '.1.3.6.1.4.1.3902.1012.3.26.2', '.1.3.6.1.4.1.3902.1082.500.1.2.2.2',
        '.1.3.6.1.4.1.3902.1015.20.2', '.1.3.6.1.4.1.3902.1012.3.50.20.15', '.1.3.6.1.4.1.3902.1012.3.13.3',
    ];

    /** Kolom yang dicoba per tabel ONU (kolom terbesar yang teramati di C320 V2.1 = 100). */
    private const COLUMNS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 30, 50, 100];

    public function handle(): int
    {
        $olt = Olt::where('name', $this->argument('olt'))->orWhere('id', $this->argument('olt'))->first();
        $pos = ZteOids::parseOnuPosition((string) $this->argument('position'));
        if (! $olt || ! $pos) {
            $this->error(! $olt ? 'OLT tidak ditemukan.' : 'Format posisi tidak dikenali (contoh 1/1/16:120).');

            return self::FAILURE;
        }
        $snmp = SnmpService::fromOlt($olt);
        $suffix = ZteOids::ifIndex($pos['shelf'], $pos['slot'], $pos['port']) . ".{$pos['onu_id']}";

        $rows = [];
        $bar = $this->output->createProgressBar(count(self::ONU_TABLES) + count(self::GLOBAL_TABLES));
        foreach (self::ONU_TABLES as $entry) {
            foreach (self::COLUMNS as $col) {
                // Tabel berindeks tepat ifIndex.onuId (.28.1.1, .28.2.1): nilainya OID itu sendiri, bukan sub-pohon —
                // dulu tidak ikut terpotret
                $leaf = $snmp->getSafe("{$entry}.{$col}.{$suffix}");
                if ($leaf !== null) {
                    $rows["{$entry}.{$col}.{$suffix}"] = self::show($leaf);
                }
                foreach ($snmp->walkSafe("{$entry}.{$col}.{$suffix}") as $oid => $v) {
                    $rows[$oid] = self::show($v);
                }
            }
            $bar->advance();
        }
        foreach (self::GLOBAL_TABLES as $table) {
            foreach ($snmp->walkSafe($table) as $oid => $v) {
                $rows[$oid] = self::show($v);
            }
            $bar->advance();
        }
        $bar->finish();
        $this->newLine();

        $dir = storage_path('app/zte-snapshots');
        @mkdir($dir, 0775, true);
        $file = "{$dir}/{$olt->id}-" . str_replace(['/', ':'], '_', $this->argument('position')) . '-' . $this->option('label') . '.json';
        file_put_contents($file, json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info(count($rows) . " nilai disimpan ke {$file}");

        if ($label = $this->option('diff')) {
            $other = str_replace('-' . $this->option('label') . '.json', "-{$label}.json", $file);
            if (! is_file($other)) {
                $this->error("Potret pembanding tidak ada: {$other}");

                return self::FAILURE;
            }
            $before = json_decode(file_get_contents($other), true);
            $out = [];
            foreach ($rows + $before as $oid => $_) {
                $a = $before[$oid] ?? null;
                $b = $rows[$oid] ?? null;
                if ($a !== $b) {
                    $out[] = [$a === null ? '+' : ($b === null ? '-' : '~'), $oid, $a ?? '', $b ?? ''];
                }
            }
            $this->table(['', 'OID', $label, $this->option('label')], $out);
            $this->line(count($out) . ' perbedaan.');
        }

        return self::SUCCESS;
    }

    /** Nilai yang bisa dibandingkan & dibaca: teks apa adanya, biner sebagai hex. */
    private static function show($v): string
    {
        $v = (string) $v;

        return preg_match('/[^\x20-\x7E]/', $v) ? 'hex:' . bin2hex($v) : $v;
    }
}
