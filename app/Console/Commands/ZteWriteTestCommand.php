<?php

namespace App\Console\Commands;

use App\Models\Olt;
use App\Services\Network\OltGateway;
use App\Services\Network\ZteConfigWriter;
use App\Services\Network\ZteOids;
use Illuminate\Console\Command;

/**
 * Uji dasar tulis SNMP ZTE: ubah DESKRIPSI ONU uji (tidak memengaruhi layanan), baca ulang, lalu kembalikan.
 * Membuktikan community tulis, SET, verifikasi, log & pengaman mode uji bekerja di OLT asli.
 *
 *   php artisan olt:zte-write-test "ZTE YABE" 1/1/7:99 --sn=HWTCC11E56B2           (simulasi)
 *   php artisan olt:zte-write-test "ZTE YABE" 1/1/7:99 --sn=HWTCC11E56B2 --apply   (kirim ke OLT)
 */
class ZteWriteTestCommand extends Command
{
    protected $signature = 'olt:zte-write-test {olt : Nama atau ID OLT} {position : Posisi ONU uji, mis. 1/1/7:99}
        {--sn= : SN ONU uji (wajib cocok dengan OLT)} {--apply : Benar-benar kirim ke OLT (tanpa ini hanya simulasi)}';

    protected $description = 'Uji tulis SNMP ZTE yang aman: ubah lalu kembalikan deskripsi ONU uji';

    public function handle(): int
    {
        $olt = Olt::where('name', $this->argument('olt'))->orWhere('id', $this->argument('olt'))->first();
        $pos = ZteOids::parseOnuPosition((string) $this->argument('position'));
        if (! $olt || ! $pos) {
            $this->error(! $olt ? 'OLT tidak ditemukan.' : 'Format posisi tidak dikenali.');

            return self::FAILURE;
        }
        $writer = new ZteConfigWriter($olt);
        [$allowed, $why] = $writer->onuAllowed($pos['shelf'], $pos['slot'], $pos['port'], $pos['onu_id']);
        if (! $allowed) {
            $this->error("Ditolak pengaman: {$why}");

            return self::FAILURE;
        }

        // SN di posisi itu harus sama dengan yang disebut operator
        $check = (new OltGateway($olt))->verifyOnuSerial($pos['shelf'], $pos['slot'], $pos['port'], $pos['onu_id'], (string) $this->option('sn'));
        if (! $check['ok']) {
            $this->error('Dibatalkan: ' . $check['reason']);

            return self::FAILURE;
        }

        $oid = '.1.3.6.1.4.1.3902.1012.3.28.1.1.3.' . ZteOids::ifIndex($pos['shelf'], $pos['slot'], $pos['port']) . ".{$pos['onu_id']}";
        $dry = ! $this->option('apply');
        $original = (string) \App\Services\Network\SnmpService::fromOlt($olt)->getSafe($oid);
        $test = substr($original, 0, 20) . ' [uji ' . now()->format('His') . ']';
        $this->line("ONU {$this->argument('position')} SN {$check['actual']}, deskripsi sekarang: \"{$original}\"");

        foreach ([['Uji tulis: deskripsi ONU → uji', $test], ['Uji tulis: deskripsi ONU dikembalikan', $original]] as [$label, $value]) {
            $r = $writer->apply(['label' => "{$label} ({$this->argument('position')})", 'set' => [[$oid, 's', $value]]], $dry);
            $this->line(sprintf('%s %s → "%s": %s', $r['ok'] ? '✔' : '✘', $label, $value, $r['message']));
            if (! $r['ok']) {
                return self::FAILURE;
            }
        }
        $this->info($dry ? 'Simulasi selesai. Tambahkan --apply untuk mengirim ke OLT.' : 'Uji tulis berhasil: SET, baca ulang & pengembalian bekerja.');

        return self::SUCCESS;
    }
}
