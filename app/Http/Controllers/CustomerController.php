<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Package;
use App\Models\Radius\RadCheck;
use App\Models\Radius\RadUserGroup;
use App\Models\Radius\Nas;
use App\Services\RadiusCoAService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        // 1. Base query for stats counts (subject only to Mitra visibility restriction)
        $countQuery = Customer::query();
        if (auth()->user()->isMitra()) {
            $countQuery->where('partner_id', auth()->id());
        }

        $stats = [
            'total' => $countQuery->clone()->count(),
            'active' => $countQuery->clone()->where('status', Customer::STATUS_ACTIVE)->count(),
            'waiting_activation' => $countQuery->clone()->where('status', Customer::STATUS_WAITING_ACTIVATION)->count(),
            'suspended' => $countQuery->clone()->where('status', Customer::STATUS_SUSPENDED)->count(),
        ];

        // 2. Query for customers list with eager loading
        $query = Customer::with('package');
        
        if (auth()->user()->isMitra()) {
            $query->where('partner_id', auth()->id());
        }

        // Apply Search Filter
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('username', 'like', "%{$search}%")
                  ->orWhere('customer_code', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // Apply Status Filter
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Apply Package Filter
        if ($request->filled('package_id')) {
            $query->where('package_id', $request->input('package_id'));
        }

        // Order by latest created date first
        $query->orderBy('created_at', 'desc');

        $customers = $query->paginate(10);
        
        // Fetch passwords for these customers from radcheck
        $usernames = $customers->pluck('username')->toArray();
        $passwords = \App\Models\Radius\RadCheck::whereIn('username', $usernames)
            ->where('attribute', 'Cleartext-Password')
            ->get()
            ->pluck('value', 'username');

        foreach ($customers as $customer) {
            $customer->cleartext_password = $passwords[$customer->username] ?? $customer->password ?? '-';
        }

        $packages = Package::where('is_active', true)->get();

        return view('customers.index', compact('customers', 'stats', 'packages'));
    }

    /**
     * Handle bulk actions for selected customers
     */
    public function bulkAction(Request $request, \App\Services\CustomerLifecycleService $lifecycle)
    {
        $action = $request->input('action');
        $ids = $request->input('ids', []);

        if (empty($ids) || empty($action)) {
            return redirect()->back()->with('error', 'Silakan pilih pelanggan dan aksi yang ingin dilakukan.');
        }
        if (! in_array($action, \App\Services\CustomerLifecycleService::BULK_ACTIONS, true)) {
            return redirect()->back()->with('error', 'Aksi tidak dikenal.');
        }

        // Hak akses: sales murni tidak boleh mengubah status (admin yang ditandai "juga sales" tetap boleh);
        // batalkan registrasi & hapus hanya admin.
        $user = auth()->user();
        abort_if(in_array($action, \App\Services\CustomerLifecycleService::ADMIN_ONLY_ACTIONS, true) ? ! $user->isAdmin() : ($user->isSalesOnly() || $user->isCs()), 403, 'Unauthorized');

        $count = $lifecycle->bulk($action, Customer::whereIn('id', $ids)->get(), $user);

        $message = match ($action) {
            'activate' => "$count pelanggan berhasil diaktifkan secara massal.",
            'suspend' => "$count pelanggan berhasil di-suspend secara massal.",
            'dismantle' => "$count pelanggan berhasil diajukan dismantle secara massal.",
            'cancel' => "$count registrasi pelanggan berhasil dibatalkan (hanya pelanggan yang belum diaktivasi).",
            'delete' => "$count pelanggan berhasil dihapus secara massal.",
        };

        return redirect()->back()->with('success', $message);
    }

    /**
     * Peta pelanggan dengan lapisan status. Hanya kolom yang dibutuhkan peta yang dikirim ke browser (dulu seluruh
     * data pelanggan — termasuk password PPPoE, NIK & No. HP — ikut tertulis di sumber halaman).
     */
    public function map()
    {
        $customers = Customer::query()
            ->whereNotNull('latitude')->where('latitude', '!=', '')->whereNotNull('longitude')->where('longitude', '!=', '')
            ->when(auth()->user()->isMitra(), fn ($q) => $q->where('partner_id', auth()->id()))
            ->with(['package:id,name', 'odp:id,name,latitude,longitude', 'signalCache:id,customer_id,status,rx_power'])
            ->withCount(['tickets as open_tickets' => fn ($q) => $q->where('type', 'gangguan')->whereNotIn('status', \App\Models\Ticket::DONE_STATUSES)])
            ->withSum(['invoices as overdue_amount' => fn ($q) => $q->where('status', 'unpaid')->whereDate('due_date', '<', today())
                ->where('invoice_number', 'not like', 'INV-BOOST-%')], 'amount')
            ->get(['id', 'customer_code', 'name', 'status', 'latitude', 'longitude', 'package_id', 'odp_id']);

        $routes = \App\Models\CableRoute::keyed();
        $points = [];
        foreach ($customers as $c) {
            $lat = (float) $c->latitude;
            $lng = (float) $c->longitude;
            if (! $lat || ! $lng || abs($lat) > 90 || abs($lng) > 180) {
                continue;
            }
            $points[] = [
                'id' => $c->id, 'code' => $c->customer_code, 'name' => $c->name, 'lat' => $lat, 'lng' => $lng,
                'package' => $c->package?->name, 'status' => $c->status,
                'layer' => self::mapLayer($c), 'problem' => self::mapProblem($c),
                'overdue' => (float) $c->overdue_amount, 'tickets' => (int) $c->open_tickets,
                'odp' => $c->odp && $c->odp->latitude ? [(float) $c->odp->latitude, (float) $c->odp->longitude] : null,
                'route' => $routes["customer:{$c->id}"] ?? null,
                'url' => route('customers.show', $c->id),
            ];
        }

        // Infrastruktur hanya untuk admin & teknisi; kolom seperlunya
        $infrastructure = [];
        if (auth()->user()->isAdmin() || auth()->user()->isTeknisi()) {
            $pick = fn ($rows, $parent = null, $type = null) => $rows->filter(fn ($r) => (float) $r->latitude && (float) $r->longitude)->map(fn ($r) => [
                'id' => (string) $r->getKey(), 'name' => $r->name, 'lat' => (float) $r->latitude, 'lng' => (float) $r->longitude,
                'route' => $type ? ($routes["{$type}:{$r->getKey()}"] ?? null) : null,
                'parent' => $parent && $r->{$parent} && (float) $r->{$parent}->latitude ? [(float) $r->{$parent}->latitude, (float) $r->{$parent}->longitude] : null,
            ])->values();
            $infrastructure = [
                'olt' => $pick(\App\Models\Olt::whereNotNull('latitude')->get()),
                'region' => $pick(\App\Models\Region::whereNotNull('latitude')->get()),
                'sto' => $pick(\App\Models\Sto::whereNotNull('latitude')->with('region')->get(), 'region', 'sto'),
                'stb' => $pick(\App\Models\Stb::whereNotNull('latitude')->with('sto')->get(), 'sto', 'stb'),
                'odc' => $pick(\App\Models\Odc::whereNotNull('latitude')->with('stb')->get(), 'stb', 'odc'),
                'odp' => $pick(\App\Models\Odp::whereNotNull('latitude')->with('odc')->get(), 'odc', 'odp'),
            ];
        }
        $counts = collect($points)->countBy('layer')->all();
        $routing = ['enabled' => \App\Services\Network\RoadRouter::enabled(), 'url' => \App\Services\Network\RoadRouter::baseUrl(),
            'profile' => \App\Services\Network\RoadRouter::profile()];
        $cableTotal = (int) \App\Models\CableRoute::sum('length_m');
        // Sambungan yang bisa digambar (titik dengan induk berkoordinat)
        $customersWithOdp = collect($points)->whereNotNull('odp')->count();
        $odpWithCoords = \App\Models\Odp::whereNotNull('latitude')->where('latitude', '!=', '')->count();
        $linkable = $customersWithOdp + collect($infrastructure)->flatten(1)->whereNotNull('parent')->count();

        return view('customers.map', compact('points', 'infrastructure', 'counts', 'routing', 'cableTotal', 'customersWithOdp', 'odpWithCoords', 'linkable'));
    }

    /** Lapisan peta, urut prioritas: gangguan > terisolir > menunggak > normal; lainnya belum aktif / berhenti. */
    public static function mapLayer(Customer $c): string
    {
        if (in_array($c->status, Customer::TERMINATED_STATUSES, true)) {
            return 'inactive';
        }
        if (! in_array($c->status, [Customer::STATUS_ACTIVE, Customer::STATUS_SUSPENDED], true)) {
            return 'pending';
        }
        if (self::mapProblem($c)) {
            return 'trouble';
        }
        if ($c->status === Customer::STATUS_SUSPENDED) {
            return 'suspended';
        }

        return (float) $c->overdue_amount > 0 ? 'overdue' : 'normal';
    }

    /** Alasan gangguan: tiket gangguan terbuka, ONU putus, atau sinyal kritis (hanya pelanggan aktif). */
    public static function mapProblem(Customer $c): ?string
    {
        if ((int) $c->open_tickets > 0) {
            return $c->open_tickets . ' tiket gangguan terbuka';
        }
        if ($c->status !== Customer::STATUS_ACTIVE || ! $c->signalCache) {
            return null;
        }
        if (in_array($c->signalCache->status, \App\Services\Network\NocService::DOWN_STATUSES, true)) {
            return 'ONU ' . $c->signalCache->status;
        }
        $rx = $c->signalCache->rx_power;

        return $rx !== null && (float) $rx < \App\Services\Network\NocService::CRITICAL_DBM ? 'sinyal ' . number_format((float) $rx, 1) . ' dBm' : null;
    }

    public function show(Customer $customer)
    {
        if (auth()->user()->isMitra() && $customer->partner_id !== auth()->id()) {
            abort(403);
        }
        $customer->load(['package', 'odc', 'odp']);

        // Fetch recent session history from RADIUS
        $sessions = \App\Models\Radius\RadAcct::where('username', $customer->username)
            ->orderBy('acctstarttime', 'desc')
            ->limit(50)
            ->get();

        // Riwayat tagihan (tab Billing)
        $invoices = $customer->invoices()->latest()->limit(24)->get();
        $unpaidTotal = $customer->invoices()->where('status', 'unpaid')->sum('amount');

        // Perangkat & material terpasang
        $modem = \App\Models\InventoryStock::where('customer_id', $customer->id)
            ->where('status', 'installed')
            ->with('item')
            ->first();
        $materials = \App\Models\InventoryMovement::where('customer_id', $customer->id)
            ->where('type', 'out')
            ->with('item')
            ->get()
            ->reject(fn ($m) => $modem && $m->inventory_item_id == $modem->inventory_item_id);

        // Password PPPoE hanya untuk admin & teknisi (konsisten dengan daftar pelanggan)
        $pppoePassword = (auth()->user()->isAdmin() || auth()->user()->isTeknisi())
            ? \App\Models\Radius\RadCheck::where('username', $customer->username)->where('attribute', 'Cleartext-Password')->value('value')
            : null;

        return view('customers.show', compact('customer', 'sessions', 'invoices', 'unpaidTotal', 'modem', 'materials', 'pppoePassword'));
    }

    public function create(Request $request)
    {
        $packages = Package::where('is_active', true)->get();
        $regions = \App\Models\Region::all();
        $stos = \App\Models\Sto::all();
        $stbs = \App\Models\Stb::all();
        $olts = \App\Models\Olt::where('is_active', true)->get();
        $odcs = \App\Models\Odc::all();
        $odps = \App\Models\Odp::all();
        $partners = User::where('role', User::ROLE_MITRA)->get();
        $sales = User::where('role', User::ROLE_SALES)->orWhere('is_sales', true)->get();
        return view('customers.create', compact('packages', 'regions', 'stos', 'stbs', 'olts', 'odcs', 'odps', 'partners', 'sales'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'username' => 'required|string|max:64|unique:customers,username|unique:radcheck,username',
            'password' => 'required|string|min:6',
            'name' => 'required|string|max:255',
            'region_code' => 'required|string|max:10|exists:regions,code',
            'sto_code' => 'required|string|max:10|exists:stos,code',
            'stb_code' => 'required|string|max:10|exists:stbs,code',
            'email' => 'nullable|email|max:255',
            'ktp' => 'nullable|string|max:20|unique:customers,ktp',
            'customer_code' => 'required|string|max:20|unique:customers,customer_code',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string',
            'package_id' => 'required|exists:packages,id',
            'is_active' => 'nullable',
            'billing_type' => 'required|in:prepaid,postpaid',
            'billing_method' => 'required|in:cycle,fixed,renewal',
            'billing_day' => 'nullable|integer|min:1|max:28',
            'billing_due_day' => 'nullable|integer|min:1|max:28',
            'customer_type' => 'required|in:personal,corporate,vip',
            'latitude' => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
            'installation_fee' => 'nullable|numeric|min:0',
            'description' => 'nullable|string',
            'partner_id' => 'nullable|exists:users,id',
            'commission_rate' => 'nullable|numeric|min:0',
            'commission_type' => 'nullable|in:percentage,fixed',
            'sales_id' => 'nullable|exists:users,id',
            'sales_commission_rate' => 'nullable|numeric|min:0',
            'sales_commission_type' => 'nullable|in:percentage,fixed',
            'olt_id' => 'nullable|exists:olts,id',
            'onu_sn' => 'nullable|string|max:64',
            'onu_index' => 'nullable|string|max:64',
            'onu_type' => 'nullable|string|max:64',
            'scheduled_activation_at' => 'nullable|date',
            'odc_id' => 'nullable|string|exists:odcs,id',
            'odp_id' => 'nullable|string|exists:odps,id',
            'odp_port' => 'nullable|integer',
            'cable_length' => 'nullable|integer',
            'vlan_id' => 'nullable|integer',
            'static_ip' => 'nullable|string',
            'discount_type' => 'nullable|in:fixed,percentage',
            'discount_value' => 'nullable|numeric|min:0',
            'cpe_brand' => 'nullable|string',
            'cpe_model' => 'nullable|string',
            'cpe_mac' => 'nullable|string',
        ]);

        // Pendaftaran oleh akun Sales otomatis menjadi referalnya (sales hanya melihat pelanggan referalnya);
        // tarif komisi tetap diatur admin.
        if (auth()->user()->isSalesOnly()) {
            $validated['sales_id'] = auth()->id();
            unset($validated['sales_commission_rate'], $validated['sales_commission_type']);
        }

        $package = Package::find($validated['package_id']);
        // Sales tidak boleh mengaktifkan pelanggan (aktivasi lewat wizard oleh teknisi/admin)
        $isActive = filter_var($request->input('is_active', false), FILTER_VALIDATE_BOOLEAN)
            && ! auth()->user()->isSalesOnly() && ! auth()->user()->isCs();
        $scheduledAt = $validated['scheduled_activation_at'] ?? null;

        DB::transaction(function () use ($validated, $package, $isActive, $scheduledAt, $request) {
            // Handle File Uploads
            $photos = [];
            foreach(['identity_photo', 'house_photo', 'cpe_photo'] as $field) {
                if ($request->hasFile($field)) {
                    $photos[$field] = $request->file($field)->store('customers/kyc', 'public');
                }
            }

            // Create in Billing
            $customer = Customer::create(array_merge([
                'customer_code' => $validated['customer_code'],
                'region_code' => $validated['region_code'] ?? '000',
                'sto_code' => $validated['sto_code'] ?? '000',
                'stb_code' => $validated['stb_code'] ?? '000',
                'username' => $validated['username'],
                'password' => $validated['password'],
                'name' => $validated['name'],
                'ktp' => $validated['ktp'] ?? null,
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'package_id' => $validated['package_id'],
                'discount_type' => $validated['discount_type'] ?? null,
                'discount_value' => $validated['discount_value'] ?? 0,
                'is_active' => $isActive,
                'status' => $isActive ? Customer::STATUS_ACTIVE : Customer::STATUS_NEW,
                'billing_type' => $validated['billing_type'],
                'billing_method' => $validated['billing_method'],
                'billing_day' => $validated['billing_day'] ?? 1,
                'billing_due_day' => $validated['billing_due_day'] ?? 20,
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'scheduled_activation_at' => $scheduledAt,
                'installation_fee' => $validated['installation_fee'] ?? 0,
                'use_tax' => $request->has('use_tax'),
                'olt_id' => $validated['olt_id'] ?? null,
                'onu_sn' => $validated['onu_sn'] ?? null,
                'onu_index' => $validated['onu_index'] ?? null,
                'onu_type' => $validated['onu_type'] ?? null,
                // Enterprise
                'customer_type' => $validated['customer_type'] ?? 'personal',
                'odc_id' => $validated['odc_id'] ?? null,
                'odp_id' => $validated['odp_id'] ?? null,
                'odp_port' => $validated['odp_port'] ?? null,
                'cable_length' => $validated['cable_length'] ?? null,
                'vlan_id' => $validated['vlan_id'] ?? null,
                'static_ip' => $validated['static_ip'] ?? null,
                'cpe_brand' => $validated['cpe_brand'] ?? null,
                'cpe_model' => $validated['cpe_model'] ?? null,
                'cpe_mac' => $validated['cpe_mac'] ?? null,
                'description' => $validated['description'] ?? null,
                'partner_id' => $validated['partner_id'] ?? null,
                'commission_rate' => $validated['commission_rate'] ?? null,
                'commission_type' => $validated['commission_type'] ?? null,
                'sales_id' => $validated['sales_id'] ?? null,
                'sales_commission_rate' => $validated['sales_commission_rate'] ?? null,
                'sales_commission_type' => $validated['sales_commission_type'] ?? null,
            ], $photos));

            // NEW: Auto-Provisioning on OLT if SN is provided
            if ($customer->olt_id && $customer->onu_sn) {
                \App\Jobs\ProvisionOnuJob::dispatch($customer->id);
            }

            // Create in RADIUS (Authentication)
            RadCheck::create([
                'username' => $validated['username'],
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => $validated['password'],
            ]);

            // Create in RADIUS (Authorization/Package assignment)
            if ($package) {
                RadUserGroup::create([
                    'username' => $validated['username'],
                    'groupname' => $package->name,
                    'priority' => 1,
                ]);
            }
        });

        $customer = Customer::where('username', $validated['username'])->first();
        if ($customer && $customer->olt_id && $customer->onu_index) {
            \App\Jobs\ProvisionOnuJob::dispatch($customer->id);
        }

        return redirect()->route('customers.index')->with('success', 'Subscriber created successfully. OLT Provisioning has been queued.');
    }

    public function edit(Customer $customer)
    {
        $packages = Package::where('is_active', true)->get();
        $regions = \App\Models\Region::all();
        $stos = \App\Models\Sto::all();
        $stbs = \App\Models\Stb::all();
        
        $radCheck = \App\Models\Radius\RadCheck::where('username', $customer->username)
            ->where('attribute', 'Cleartext-Password')
            ->first();
        $customer->password = $radCheck ? $radCheck->value : ($customer->password ?? '');
        // Password PPPoE hanya untuk admin & teknisi (dulu sales melihatnya di form edit)
        if (! auth()->user()->isAdmin() && ! auth()->user()->isTeknisi()) {
            $customer->password = '';
        }
        $olts =\App\Models\Olt::where('is_active', true)->get();
        $odcs = \App\Models\Odc::all();
        $odps = \App\Models\Odp::all();
        $partners = User::where('role', User::ROLE_MITRA)->get();
        $sales = User::where('role', User::ROLE_SALES)->orWhere('is_sales', true)->get();

        return view('customers.edit', compact('customer', 'packages', 'regions', 'stos', 'stbs', 'olts', 'odcs', 'odps', 'partners', 'sales'));
    }

    /**
     * Field form edit yang hanya boleh diubah admin/administrator. Untuk role lain nilainya dipaksa sama
     * dengan data tersimpan (dulu teknisi & sales bisa mengganti paket tanpa pengajuan, memberi diskon,
     * mematikan PPN, mengubah jenis tagihan/biaya instalasi dan password PPPoE).
     */
    private const ADMIN_ONLY_FIELDS = [
        'username', 'password', 'customer_type', 'name', 'ktp',
        'billing_type', 'billing_method', 'billing_day', 'billing_due_day',
        'package_id', 'discount_type', 'discount_value', 'installation_fee', 'is_active',
        'partner_id', 'commission_rate', 'commission_type', 'sales_id', 'sales_commission_rate', 'sales_commission_type',
    ];

    /** Wilayah/STO/STB: admin & teknisi. Sales hanya kontak (HP, email, alamat). */
    private const TECH_FIELDS = ['region_code', 'sto_code', 'stb_code', 'description'];

    /** @return array<string, mixed> */
    private function lockedEditValues(Customer $customer, User $user): array
    {
        if ($user->isAdmin()) {
            return [];
        }

        $locked = self::ADMIN_ONLY_FIELDS;
        if (! $user->isTeknisi()) {
            $locked = array_merge($locked, self::TECH_FIELDS);
        }

        $values = [];
        foreach ($locked as $field) {
            $values[$field] = match ($field) {
                'password' => \App\Models\Radius\RadCheck::where('username', $customer->username)
                    ->where('attribute', 'Cleartext-Password')->value('value') ?? $customer->password,
                'is_active' => $customer->is_active ? '1' : '0',
                default => $customer->getRawOriginal($field),
            };
        }

        return $values;
    }

    public function update(Request $request, Customer $customer)
    {
        // Role non-admin: field terbatas dikembalikan ke nilai tersimpan apa pun yang dikirim form
        $locked = $this->lockedEditValues($customer, $request->user());
        if ($locked) {
            $request->merge($locked);
            if ($customer->use_tax) {
                $request->merge(['use_tax' => '1']);
            } else {
                $request->request->remove('use_tax');
            }
        }

        // Pre-sanitize coordinates before validation
        if ($request->has('latitude')) {
            $request->merge(['latitude' => str_replace(',', '.', $request->input('latitude'))]);
        }
        if ($request->has('longitude')) {
            $request->merge(['longitude' => str_replace(',', '.', $request->input('longitude'))]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:255|unique:customers,username,' . $customer->id,
            'region_code' => 'required|string|size:3|exists:regions,code',
            'sto_code' => 'required|string|size:3|exists:stos,code',
            'stb_code' => 'required|string|size:3|exists:stbs,code',
            'email' => 'nullable|email|max:255',
            'ktp' => 'nullable|string|max:20|unique:customers,ktp,' . $customer->id,
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string',
            'package_id' => 'required|exists:packages,id',
            'is_active' => 'nullable',
            'password' => 'required|string|min:4',
            'billing_type' => 'required|in:prepaid,postpaid',
            'billing_method' => 'required|in:cycle,fixed,renewal',
            'billing_day' => 'nullable|integer|min:1|max:28',
            'billing_due_day' => 'nullable|integer|min:1|max:28',
            'customer_type' => 'required|in:personal,corporate,vip',
            'latitude' => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
            'installation_fee' => 'nullable|numeric|min:0',
            'description' => 'nullable|string',
            'partner_id' => 'nullable|exists:users,id',
            'commission_rate' => 'nullable|numeric|min:0',
            'commission_type' => 'nullable|in:percentage,fixed',
            'sales_id' => 'nullable|exists:users,id',
            'sales_commission_rate' => 'nullable|numeric|min:0',
            'sales_commission_type' => 'nullable|in:percentage,fixed',
            'olt_id' => 'nullable|exists:olts,id',
            'onu_sn' => 'nullable|string|max:64',
            'onu_index' => 'nullable|string|max:64',
            'onu_type' => 'nullable|string|max:64',
            'odc_id' => 'nullable|string|exists:odcs,id',
            'odp_id' => 'nullable|string|exists:odps,id',
            'odp_port' => 'nullable|integer',
            'cable_length' => 'nullable|integer',
            'vlan_id' => 'nullable|integer',
            'static_ip' => 'nullable|string',
            'discount_type' => 'nullable|in:fixed,percentage',
            'discount_value' => 'nullable|numeric|min:0',
            'cpe_brand' => 'nullable|string',
            'cpe_model' => 'nullable|string',
            'cpe_mac' => 'nullable|string',
        ]);

        $latitude = $validated['latitude'] ?? null;
        $longitude = $validated['longitude'] ?? null;
        
        $oldUsername = $customer->username;
        $oldStatus = $customer->is_active;
        $newUsername = $validated['username'];
        $package = \App\Models\Package::find($validated['package_id']);
        // Aktif <-> terisolir hanya bisa diubah di sini untuk pelanggan yang sedang aktif/terisolir.
        // Dulu status selalu ditimpa: pelanggan "menunggu aktivasi" menjadi suspended setelah diedit (wizard
        // aktivasi menolaknya), dan pelanggan dismantled/batal kembali tertagih.
        $statusEditable = in_array($customer->status, Customer::BILLABLE_STATUSES, true);
        $isActive = $statusEditable && $request->has('is_active')
            ? filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)
            : (bool) $customer->is_active;

        DB::transaction(function () use ($customer, $validated, $oldUsername, $newUsername, $package, $isActive, $latitude, $longitude, $request, $statusEditable) {
            // 1. Update customer fields
            $updateData = collect($validated)->except(['latitude', 'longitude', 'identity_photo', 'house_photo', 'cpe_photo', 'is_active'])->toArray();
            $updateData['password'] = $validated['password'];
            if ($statusEditable) {
                $updateData['is_active'] = $isActive;
                $updateData['status'] = $isActive ? Customer::STATUS_ACTIVE : Customer::STATUS_SUSPENDED;
            }
            // Koordinat hanya bila formulir mengirimnya (form edit saat ini tidak punya isian koordinat;
            // dulu setiap simpan menghapus koordinat pelanggan)
            if ($request->has('latitude')) {
                $updateData['latitude'] = $latitude;
            }
            if ($request->has('longitude')) {
                $updateData['longitude'] = $longitude;
            }
            // Mitra & sales referal hanya diubah bila bagiannya ada di form (dulu dikosongkan saat form tidak
            // memuatnya: teknisi/sales menyimpan → sales referal hilang; modul mitra nonaktif → tautan mitra hilang)
            if ($request->has('partner_id')) {
                $updateData['partner_id'] = $validated['partner_id'] ?? null;
                $updateData['commission_rate'] = $validated['commission_rate'] ?? null;
                $updateData['commission_type'] = $validated['commission_type'] ?? null;
            }
            if ($request->has('sales_id')) {
                $updateData['sales_id'] = $validated['sales_id'] ?? null;
                $updateData['sales_commission_rate'] = $validated['sales_commission_rate'] ?? null;
                $updateData['sales_commission_type'] = $validated['sales_commission_type'] ?? null;
            }
            $updateData['discount_type'] = $validated['discount_type'] ?? null;
            $updateData['discount_value'] = $validated['discount_value'] ?? 0;
            $updateData['use_tax'] = $request->has('use_tax');

            // Handle File Uploads
            foreach(['identity_photo', 'house_photo', 'cpe_photo'] as $field) {
                if ($request->hasFile($field)) {
                    // Delete old file if exists
                    if ($customer->$field) {
                        \Illuminate\Support\Facades\Storage::disk('public')->delete($customer->$field);
                    }
                    $updateData[$field] = $request->file($field)->store('customers/kyc', 'public');
                }
            }

            $customer->update($updateData);

            // 2. Sync radcheck (Update username & password)
            \App\Models\Radius\RadCheck::updateOrCreate(
                ['username' => $oldUsername, 'attribute' => 'Cleartext-Password'],
                [
                    'username' => $newUsername,
                    'value' => $validated['password'],
                    'op' => ':='
                ]
            );

            // 3. Sync radusergroup
            \App\Models\Radius\RadUserGroup::where('username', $oldUsername)->update([
                'username' => $newUsername,
                'groupname' => $package->name
            ]);

            // 4. Sync radacct history (agar riwayat tetap terhubung)
            DB::table('radacct')->where('username', $oldUsername)->update([
                'username' => $newUsername
            ]);
        });

        // Sinkron di atas menulis ulang grup paket; pelanggan terisolir harus tetap di grup ISOLIR.
        if ($customer->fresh()->status === Customer::STATUS_SUSPENDED) {
            app(\App\Services\IsolationService::class)->isolate($customer->fresh());
        }

        // 5. Trigger RADIUS CoA Disconnect if suspended or package changed
        $isPackageChanged = $customer->wasChanged('package_id');
        
        if (($oldStatus && !$isActive) || $isPackageChanged || ($oldUsername !== $newUsername)) {
            try {
                // Sesi yang sedang berjalan masih memakai username LAMA bila username diganti
                app(\App\Services\CustomerLifecycleService::class)->disconnectSessions($oldUsername ?: $newUsername);
            } catch (\Exception $e) {
                \Log::warning("CoA Disconnect failed: " . $e->getMessage());
            }
        }

        // 6. Trigger OLT Jobs if OLT is configured
        if ($customer->olt_id && $customer->onu_index) {
            // Check status change
            if ($oldStatus && !$isActive) {
                \App\Jobs\UpdateOnuJob::dispatch($customer->olt_id, $customer->onu_index, 'suspend', null, $customer->onu_sn);
            } elseif (!$oldStatus && $isActive) {
                \App\Jobs\UpdateOnuJob::dispatch($customer->olt_id, $customer->onu_index, 'resume', null, $customer->onu_sn);
            }

            // Ganti paket: profil T-CONT paket baru (bila diisi). Dulu dikirim angka bandwidth -> selalu gagal.
            if ($isPackageChanged && $package->olt_tcont_profile) {
                \App\Jobs\UpdateOnuJob::dispatch($customer->olt_id, $customer->onu_index, 'update_speed', $package->olt_tcont_profile, $customer->onu_sn);
            }
        }

        return redirect()->route('customers.show', $customer)->with('success', 'Subscriber and RADIUS records updated successfully. OLT changes queued.');
    }

    public function destroy(Customer $customer, \App\Services\CustomerLifecycleService $lifecycle)
    {
        abort_if(!auth()->user()->isAdmin(), 403, 'Unauthorized: Only administrators can delete subscriber records.');

        // Bersihkan akun RADIUS, putus sesi aktif, hapus ONU dari OLT (lihat CustomerLifecycleService)
        $lifecycle->delete($customer);

        return redirect()->route('customers.index')->with('success', 'Pelanggan berhasil dihapus.');
    }

    /** Batalkan registrasi pelanggan yang belum diaktivasi (tidak jadi pasang). */
    public function cancelRegistration(Request $request, Customer $customer, \App\Services\CustomerLifecycleService $lifecycle)
    {
        abort_if(! auth()->user()->isAdmin(), 403, 'Hanya admin yang dapat membatalkan registrasi pelanggan.');
        $data = $request->validate(['reason' => 'nullable|string|max:500']);

        if (! $lifecycle->cancel($customer, $data['reason'] ?? null, auth()->user())) {
            return back()->with('error', 'Hanya pelanggan yang belum diaktivasi (Baru / Menunggu aktivasi) yang dapat dibatalkan.');
        }

        return redirect()->route('customers.show', $customer)
            ->with('success', 'Registrasi pelanggan dibatalkan. Tiket aktivasi ditutup dan akun PPPoE dihapus.');
    }

    public function resetFup(Customer $customer)
    {
        abort_if(! (auth()->user()->isAdmin() || auth()->user()->isCs()), 403);

        $customer->update([
            'current_month_usage_gb' => 0,
            'last_usage_sync' => now()
        ]);

        // Restore normal speed in RADIUS
        $package = $customer->package;
        if ($package) {
            $normalSpeed = $package->mikrotik_rate_limit;
            \App\Models\Radius\RadReply::updateOrCreate(
                ['username' => $customer->username, 'attribute' => 'Mikrotik-Rate-Limit'],
                ['op' => '=', 'value' => $normalSpeed]
            );

            // Trigger Disconnect so they get normal speed back
            try {
                app(\App\Services\CustomerLifecycleService::class)->disconnectSessions($customer->username);
            } catch (\Exception $e) {
                \Log::warning("CoA Disconnect failed: " . $e->getMessage());
            }
        }

        return redirect()->back()->with('success', 'FUP usage has been reset and normal speed restored.');
    }
}
