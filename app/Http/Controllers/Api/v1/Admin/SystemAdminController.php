<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Setting;
use App\Models\Sto;
use App\Models\Odc;
use App\Models\Odp;
use App\Models\PartnerCommission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class SystemAdminController extends Controller
{
    /**
     * List all staff users.
     */
    public function users(Request $request)
    {
        $users = User::latest()->get()->map(function ($u) {
            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'phone' => $u->phone,
                'is_active' => (bool) $u->is_active,
                'created_at' => $u->created_at ? $u->created_at->format('Y-m-d') : null,
            ];
        });

        return response()->json([
            'users' => $users,
        ]);
    }

    /**
     * Create new staff user.
     */
    public function storeUser(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            // Sama dengan form web: min 8, role yang benar-benar ada (dulu finance/customer_service yang tidak dikenal sistem)
            'password' => 'required|string|min:8',
            'role' => ['required', \Illuminate\Validation\Rule::in(array_keys(User::STAFF_ROLES))],
            'phone' => 'nullable|string',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'],
            'phone' => $validated['phone'] ?? null,
            'is_active' => true,
        ]);

        return response()->json([
            'message' => "Pengguna {$user->name} berhasil ditambahkan.",
            'user_id' => $user->id,
        ], 201);
    }

    /**
     * Toggle active status of a user.
     */
    public function toggleUserStatus($id)
    {
        $user = User::findOrFail($id);
        if ($user->id === request()->user()->id) {
            return response()->json(['message' => 'Anda tidak bisa menonaktifkan akun sendiri.'], 422);
        }
        if ($user->isLastActiveAdministrator()) {
            return response()->json(['message' => 'Administrator aktif terakhir tidak bisa dinonaktifkan.'], 422);
        }
        $user->update(['is_active' => !$user->is_active]);

        $statusText = $user->is_active ? 'diaktifkan' : 'dinonaktifkan';

        return response()->json([
            'message' => "Akun {$user->name} berhasil {$statusText}.",
            'is_active' => $user->is_active,
        ]);
    }

    /**
     * Get system settings.
     */
    public function settings()
    {
        $settings = Setting::all()->pluck('value', 'key')->toArray();

        return response()->json([
            'settings' => [
                'company_name' => $settings['company_name'] ?? 'ISP Billing Provider',
                'company_phone' => $settings['company_phone'] ?? '081234567890',
                'company_address' => $settings['company_address'] ?? 'Indonesia',
                'tax_percentage' => (float) ($settings['tax_percentage'] ?? 11),
                'wa_gateway_enabled' => ($settings['wa_gateway_enabled'] ?? '1') === '1',
                'radius_auto_coa' => ($settings['radius_auto_coa'] ?? '1') === '1',
            ]
        ]);
    }

    /**
     * Update system settings.
     */
    public function updateSettings(Request $request)
    {
        // Hanya kunci yang ditampilkan endpoint GET; dulu kunci apa pun disimpan (mis. pengaturan isolir/OTP)
        $data = $request->validate([
            'company_name' => 'sometimes|required|string|max:150',
            'company_phone' => 'sometimes|nullable|string|max:20',
            'company_address' => 'sometimes|nullable|string|max:500',
            'tax_percentage' => 'sometimes|numeric|min:0|max:100',
            'wa_gateway_enabled' => 'sometimes|boolean',
            'radius_auto_coa' => 'sometimes|boolean',
        ]);

        foreach ($data as $key => $value) {
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => is_bool($value) || in_array($key, ['wa_gateway_enabled', 'radius_auto_coa'], true)
                    ? (filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0') : (string) $value]
            );
        }
        \Illuminate\Support\Facades\Cache::forget('app_settings');   // dulu perubahan baru berlaku setelah cache kedaluwarsa

        return response()->json([
            'message' => 'Pengaturan sistem berhasil disimpan.',
        ]);
    }

    /**
     * Get network locations summary (STOs, ODCs, ODPs).
     */
    public function networkLocations()
    {
        // Dulu memilih kolom yang tidak ada (sto.address, odc.code, odp.code) → 500. ODC/ODP tidak punya kode:
        // `code` diisi nama agar aplikasi lama (code wajib) tetap bisa membaca.
        $stos = Sto::orderBy('name')->get(['id', 'name', 'code', 'latitude', 'longitude'])
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'code' => (string) $s->code, 'address' => null,
                'latitude' => $s->latitude, 'longitude' => $s->longitude]);
        $odcs = Odc::orderBy('name')->get(['id', 'name', 'location_description', 'total_ports', 'latitude', 'longitude'])
            ->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'code' => (string) $o->name, 'address' => $o->location_description,
                'total_ports' => $o->total_ports, 'latitude' => $o->latitude, 'longitude' => $o->longitude]);
        $odps = Odp::orderBy('name')->get(['id', 'name', 'odc_id', 'total_ports', 'latitude', 'longitude'])
            ->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'code' => (string) $o->name, 'odc_id' => $o->odc_id,
                'total_ports' => $o->total_ports, 'latitude' => $o->latitude, 'longitude' => $o->longitude]);

        return response()->json([
            'stats' => [
                'total_stos' => $stos->count(),
                'total_odcs' => $odcs->count(),
                'total_odps' => $odps->count(),
            ],
            'stos' => $stos,
            'odcs' => $odcs,
            'odps' => $odps,
        ]);
    }
}
