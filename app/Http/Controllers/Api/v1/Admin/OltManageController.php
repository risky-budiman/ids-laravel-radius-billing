<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\NocController as WebNocController;
use App\Http\Controllers\OltController as WebOltController;
use App\Models\Olt;
use Illuminate\Http\Request;

/**
 * Kelola OLT dari aplikasi staf. Aksi tulis (tambah/ubah/hapus OLT, izinkan/reboot/hapus ONU, tautkan ONU)
 * memakai controller web yang sama (membalas JSON), jadi aturan & log aktivitasnya identik dengan web.
 * Controller ini hanya menyajikan data baca dalam bentuk yang mudah dipakai aplikasi.
 */
class OltManageController extends Controller
{
    public function index()
    {
        $olts = Olt::withCount(['ponPorts', 'customers'])->orderBy('name')->get();
        $statuses = \App\Services\Network\NocSnapshot::cachedStatuses();

        return response()->json([
            'olts' => $olts->map(fn (Olt $o) => $this->oltRow($o, $statuses))->values(),
            'olt_types' => self::types(),
        ]);
    }

    /** Pilihan tipe OLT untuk form (sama dengan form web: Olt::TYPES). */
    private static function types(): array
    {
        return collect(Olt::TYPES)->map(fn ($label, $code) => ['code' => $code, 'label' => $label])->values()->all();
    }

    /** Detail OLT untuk form ubah (tanpa kata sandi/community) + daftar port PON & kemampuan aksi ONU. */
    public function show(Olt $olt, WebOltController $web)
    {
        $olt->loadCount(['ponPorts', 'customers']);
        $ports = $olt->ponPorts()->orderBy('slot')->orderBy('pon_port')->get();

        return response()->json([
            'olt' => $this->oltRow($olt, \App\Services\Network\NocSnapshot::cachedStatuses()) + [
                'snmp_port' => (int) $olt->snmp_port,
                'snmp_version' => (int) $olt->snmp_version,
                'snmp_v3_user' => $olt->snmp_v3_user,
                'snmp_v3_level' => $olt->snmp_v3_level,
                'snmp_v3_auth_protocol' => $olt->snmp_v3_auth_protocol,
                'snmp_v3_priv_protocol' => $olt->snmp_v3_priv_protocol,
                'web_username' => $olt->web_username,
                'web_port' => $olt->web_port ? (int) $olt->web_port : null,
                'web_https' => (bool) $olt->web_https,
                'has_web_password' => filled($olt->web_password),
                'description' => $olt->description,
                'latitude' => $olt->latitude,
                'longitude' => $olt->longitude,
            ],
            'ports' => $ports->map(fn ($p) => [
                'id' => $p->id,
                'slot' => (int) $p->slot,
                'pon_port' => (int) $p->pon_port,
                'label' => "PON {$p->slot}/{$p->pon_port}",
                'status' => $p->status,
            ])->values(),
            'capabilities' => $web->onuCapabilities($olt),
            'olt_types' => self::types(),
        ]);
    }

    /** Penautan ONU ↔ pelanggan (sama dengan halaman NOC › Penautan ONU), dari hasil pindai port terakhir. */
    public function linking(Request $request, WebNocController $noc)
    {
        $olt = Olt::with('ponPorts')->findOrFail($request->integer('olt'));
        $data = $noc->linkingData($olt);

        return response()->json([
            'scanned' => $data['scanned'],
            'rows' => collect($data['rows'])->map(fn ($r) => [
                'index' => $r['index'],
                'port_id' => $r['port_id'],
                'name' => $r['name'],
                'sn' => $r['sn'],
                'description' => $r['description'],
                'status' => $r['status'],
                'signal' => is_numeric($r['signal']) ? (float) $r['signal'] : null,
                'state' => $r['state'],
                'reason' => $r['reason'],
                'customer' => $r['customer'] ? [
                    'id' => $r['customer']->id,
                    'customer_code' => $r['customer']->customer_code,
                    'name' => $r['customer']->name,
                ] : null,
            ])->values(),
        ]);
    }

    /**
     * Cari ONU di semua port satu OLT (MAC/SN, nama, deskripsi, posisi, pelanggan) dari hasil pindai port terakhir
     * (cache 10 menit, sama dengan halaman port web). Port yang belum dipindai dilaporkan di `unscanned`.
     */
    public function searchOnus(Request $request, Olt $olt)
    {
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $norm = fn ($sn) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $sn));
        $customers = \App\Models\Customer::whereNotNull('onu_sn')->get(['id', 'customer_code', 'name', 'onu_sn', 'olt_id'])
            ->keyBy(fn ($c) => $norm($c->onu_sn));

        $rows = [];
        $unscanned = [];
        foreach ($olt->ponPorts()->orderBy('slot')->orderBy('pon_port')->get() as $port) {
            $onus = \Illuminate\Support\Facades\Cache::get("olt_port_data_{$port->id}");
            if (! is_array($onus)) {
                $unscanned[] = "PON {$port->slot}/{$port->pon_port}";
                continue;
            }
            foreach ($onus as $onu) {
                $c = $customers[$norm($onu['sn'] ?? '')] ?? null;
                $hay = mb_strtolower(implode(' ', [$onu['sn'] ?? '', $norm($onu['sn'] ?? ''), $onu['name'] ?? '', $onu['description'] ?? '',
                    $onu['index'] ?? '', $c?->customer_code, $c?->name]));
                if ($q !== '' && ! str_contains($hay, $q)) {
                    continue;
                }
                $rows[] = $onu + [
                    'port_id' => $port->id,
                    'port_label' => "PON {$port->slot}/{$port->pon_port}",
                    'customer' => $c ? ['id' => $c->id, 'code' => $c->customer_code, 'name' => $c->name,
                        'linked' => (int) $c->olt_id === (int) $olt->id, 'via' => 'sn'] : null,
                ];
                if (count($rows) >= 200) {
                    break 2;
                }
            }
        }

        return response()->json(['onus' => $rows, 'unscanned' => $unscanned]);
    }

    private function oltRow(Olt $o, array $statuses): array
    {
        $type = (string) $o->olt_type;

        return [
            'id' => $o->id,
            'name' => $o->name,
            'ip_address' => $o->ip_address,
            'olt_type' => $type,
            'olt_type_label' => $o->typeLabel(),
            'is_hsgq' => str_contains(strtoupper($type), 'HSGQ'),
            'is_active' => (bool) $o->is_active,
            'status' => $statuses[$o->id]['status'] ?? null,
            'ports_count' => (int) ($o->pon_ports_count ?? 0),
            'customers_count' => (int) ($o->customers_count ?? 0),
        ];
    }
}
