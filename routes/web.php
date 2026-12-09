<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingController;
use Illuminate\Support\Facades\Route;

Route::get('/', function() {
    if (auth('customer')->check()) return redirect()->route('customer.dashboard');
    if (auth('web')->check()) return redirect()->route('dashboard');
    return redirect()->route('customer.login');
});

Route::get('/login', [\App\Http\Controllers\CustomerPortal\LoginController::class, 'showLoginForm'])->name('customer.login');
Route::post('/login-client', [\App\Http\Controllers\CustomerPortal\LoginController::class, 'login'])
    ->middleware('throttle:10,1')
    ->name('customer.login.post');
Route::get('/login-client/verify', [\App\Http\Controllers\CustomerPortal\LoginController::class, 'showVerifyForm'])->name('customer.login.verify');
Route::post('/login-client/verify', [\App\Http\Controllers\CustomerPortal\LoginController::class, 'verify'])
    ->middleware('throttle:portal-otp-verify')
    ->name('customer.login.verify.post');
Route::post('/login-client/resend', [\App\Http\Controllers\CustomerPortal\LoginController::class, 'resend'])
    ->middleware('throttle:portal-otp-resend')
    ->name('customer.login.resend');
Route::post('/logout-client', [\App\Http\Controllers\CustomerPortal\LoginController::class, 'logout'])->name('customer.logout');


// Customer Portal Routes (Client Area)
Route::middleware(['auth:web,customer', 'role:customer,administrator,admin,teknisi,kasir,sales'])->prefix('client')->group(function () {
    Route::get('/', [\App\Http\Controllers\CustomerPortal\DashboardController::class, 'index'])->name('customer.dashboard');
    Route::get('/invoices', [\App\Http\Controllers\CustomerPortal\DashboardController::class, 'invoices'])->name('customer.invoices');
    Route::get('/boosters', [\App\Http\Controllers\CustomerPortal\DashboardController::class, 'boosters'])->name('customer.boosters');
    Route::post('/boosters/{booster}/buy', [\App\Http\Controllers\CustomerPortal\DashboardController::class, 'buyBooster'])->name('customer.boosters.buy');

    // Customer Ticketing
    Route::get('/tickets', [\App\Http\Controllers\CustomerPortal\TicketController::class, 'index'])->name('customer.tickets.index');
    Route::get('/tickets/create', [\App\Http\Controllers\CustomerPortal\TicketController::class, 'create'])->name('customer.tickets.create');
    Route::post('/tickets', [\App\Http\Controllers\CustomerPortal\TicketController::class, 'store'])->name('customer.tickets.store');
    Route::get('/tickets/{ticket}', [\App\Http\Controllers\CustomerPortal\TicketController::class, 'show'])->name('customer.tickets.show');
    Route::post('/tickets/{ticket}/reply', [\App\Http\Controllers\CustomerPortal\TicketController::class, 'reply'])->name('customer.tickets.reply');

    // Push Notifications
    Route::post('/push/subscribe', [\App\Http\Controllers\CustomerPortal\PushSubscriptionController::class, 'subscribe'])->name('customer.push.subscribe');
    Route::post('/push/unsubscribe', [\App\Http\Controllers\CustomerPortal\PushSubscriptionController::class, 'unsubscribe'])->name('customer.push.unsubscribe');
});


// Halaman isolir (tujuan redirect MikroTik untuk pelanggan terisolir)
Route::get('/isolir', \App\Http\Controllers\IsolationPageController::class)
    ->middleware('throttle:60,1')
    ->name('isolation.page');

// Berita Acara Instalasi — tautan tanda tangan untuk pelanggan (token acak)
Route::get('/ba/{token}', [\App\Http\Controllers\InstallationReportController::class, 'publicShow'])
    ->middleware('throttle:60,1')->where('token', '[A-Za-z0-9]{20,80}')->name('installation-report.public');
Route::post('/ba/{token}/sign', [\App\Http\Controllers\InstallationReportController::class, 'publicSign'])
    ->middleware('throttle:10,1')->where('token', '[A-Za-z0-9]{20,80}')->name('installation-report.public.sign');

// Public Customer Portal & Dynamic Payment Link
Route::get('/pay/{invoice}', [\App\Http\Controllers\PortalController::class, 'pay'])
    ->middleware('throttle:60,1')
    ->name('portal.pay');
Route::get('/portal', function () {
    return redirect()->route('customer.login');
})->name('portal.home');

Route::get('/portal/invoice/{invoice}', [\App\Http\Controllers\PortalController::class, 'showInvoice'])
    ->middleware('throttle:60,1')
    ->name('portal.invoice');

Route::get('/portal/invoice/{invoice}/pay', [\App\Http\Controllers\InvoiceController::class, 'pay'])
    ->middleware(['signed', 'throttle:20,1'])
    ->name('portal.invoice.pay');

Route::post('/webhooks/midtrans', [\App\Http\Controllers\PaymentWebhookController::class, 'midtrans'])->name('webhooks.midtrans');
Route::post('/webhooks/xendit', [\App\Http\Controllers\PaymentWebhookController::class, 'xendit'])->name('webhooks.xendit');
Route::post('/webhooks/duitku', [\App\Http\Controllers\PaymentWebhookController::class, 'duitku'])->name('webhooks.duitku');
Route::post('/webhooks/moota', [\App\Http\Controllers\PaymentWebhookController::class, 'moota'])->name('webhooks.moota');




Route::prefix('admin')->middleware(['auth:web', 'role:administrator,admin,teknisi,kasir,sales,cs,hr'])->group(function () {
    Route::get('/', [\App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');

    // RADIUS Session Management
    // Dulu terbuka untuk semua staf (termasuk kasir/sales): memutus sesi SEMUA pelanggan
    Route::post('radius/disconnect-all', [\App\Http\Controllers\Admin\RadiusController::class, 'disconnectAll'])->middleware('role:administrator,admin')->name('radius.disconnect-all');
    Route::post('radius/clear-stale', [\App\Http\Controllers\Admin\RadiusController::class, 'clearStaleSessions'])->middleware('role:administrator,admin,teknisi')->name('radius.clear-stale');

    // Paket: lihat semua staf; tambah/ubah harga/hapus hanya admin (dulu semua staf)
    Route::resource('packages', \App\Http\Controllers\PackageController::class)->except(['index', 'show'])->middleware('role:administrator,admin');
    Route::resource('packages', \App\Http\Controllers\PackageController::class)->only(['index', 'show']);

    // CUSTOMERS: All Operational Roles (View, Create, Edit)
    Route::middleware('role:administrator,admin,teknisi,sales')->group(function () {
        // Import Customers (Excel / CSV)
        // Impor/ekspor hanya admin (dulu teknisi & sales bisa mengekspor seluruh data pribadi pelanggan)
        Route::middleware('role:administrator,admin')->group(function () {
            Route::get('customers/import', [\App\Http\Controllers\CustomerImportController::class, 'index'])->name('customers.import.index');
            Route::get('customers/import/template', [\App\Http\Controllers\CustomerImportController::class, 'downloadTemplate'])->name('customers.import.template');
            Route::get('customers/export', [\App\Http\Controllers\CustomerImportController::class, 'export'])->name('customers.export');
            Route::post('customers/import', [\App\Http\Controllers\CustomerImportController::class, 'store'])->name('customers.import.store');
            Route::get('customers/import/runs/{run}', [\App\Http\Controllers\CustomerImportController::class, 'status'])->name('customers.import.status');
        });

        Route::post('customers/bulk-action', [\App\Http\Controllers\CustomerController::class, 'bulkAction'])->name('customers.bulk-action');
        Route::get('customers/{customer}/edit', [\App\Http\Controllers\CustomerController::class, 'edit'])->name('customers.edit');
        Route::put('customers/{customer}', [\App\Http\Controllers\CustomerController::class, 'update'])->name('customers.update');
        Route::patch('customers/{customer}', [\App\Http\Controllers\CustomerController::class, 'update']);
    });

    // Daftarkan pelanggan baru: termasuk CS (keputusan pemilik 02/12); status selalu Menunggu aktivasi bagi CS & sales.
    // Didaftarkan sebelum customers/{customer} agar customers/create tidak tertangkap.
    Route::middleware('role:administrator,admin,teknisi,sales,cs')->group(function () {
        Route::get('customers/create', [\App\Http\Controllers\CustomerController::class, 'create'])->name('customers.create');
        Route::post('customers', [\App\Http\Controllers\CustomerController::class, 'store'])->name('customers.store');
    });
    // Reset FUP: admin & CS (menangani keluhan lambat tanpa menunggu teknisi)
    Route::post('customers/{customer}/reset-fup', [\App\Http\Controllers\CustomerController::class, 'resetFup'])
        ->middleware('role:administrator,admin,cs')->name('customers.reset-fup');

    // Gangguan massal (NOC Center): admin & teknisi
    Route::middleware('role:administrator,admin,teknisi')->group(function () {
        Route::get('noc/incidents', [\App\Http\Controllers\IncidentController::class, 'index'])->name('noc.incidents.index');
        Route::get('noc/incidents/create', [\App\Http\Controllers\IncidentController::class, 'create'])->name('noc.incidents.create');
        Route::get('noc/incidents/preview', [\App\Http\Controllers\IncidentController::class, 'preview'])->name('noc.incidents.preview');
        Route::post('noc/incidents', [\App\Http\Controllers\IncidentController::class, 'store'])->name('noc.incidents.store');
        Route::get('noc/incidents/{incident}', [\App\Http\Controllers\IncidentController::class, 'show'])->name('noc.incidents.show');
        Route::post('noc/incidents/{incident}/notify', [\App\Http\Controllers\IncidentController::class, 'notify'])->name('noc.incidents.notify');
        Route::post('noc/incidents/{incident}/resolve', [\App\Http\Controllers\IncidentController::class, 'resolve'])->name('noc.incidents.resolve');
    });

    // Jalur kabel di peta: gambar/ubah oleh admin & teknisi; server routing jalan oleh administrator
    Route::middleware('role:administrator,admin,teknisi')->group(function () {
        Route::post('customers/map/routes/snap', [\App\Http\Controllers\CableRouteController::class, 'snap'])->middleware('throttle:60,1')->name('customers.map.routes.snap');
        Route::post('customers/map/routes', [\App\Http\Controllers\CableRouteController::class, 'save'])->name('customers.map.routes.save');
        Route::delete('customers/map/routes', [\App\Http\Controllers\CableRouteController::class, 'destroy'])->name('customers.map.routes.destroy');
    });
    Route::middleware('role:administrator')->post('customers/map/routing-settings', [\App\Http\Controllers\CableRouteController::class, 'settings'])->name('customers.map.routing-settings');

    // CUSTOMERS (lihat) + CS: daftar, peta, detail; ubah kontak & pengajuan ganti paket.
    // Didaftarkan setelah customers/create & customers/import agar tidak tertangkap customers/{customer}.
    Route::middleware('role:administrator,admin,teknisi,sales,cs')->group(function () {
        Route::get('customers/map', [\App\Http\Controllers\CustomerController::class, 'map'])->name('customers.map');
        Route::get('customers', [\App\Http\Controllers\CustomerController::class, 'index'])->name('customers.index');
        Route::get('customers/{customer}', [\App\Http\Controllers\CustomerController::class, 'show'])->name('customers.show');
    });
    Route::middleware('role:administrator,admin,cs')->group(function () {
        Route::patch('customers/{customer}/contact', [\App\Http\Controllers\CustomerContactController::class, 'update'])->name('customers.contact.update');
        Route::get('package-requests', [\App\Http\Controllers\PackageChangeRequestController::class, 'index'])->name('package-requests.index');
    });
    // Ajukan ganti paket: teknisi & sales juga (form edit tidak lagi bisa mengganti paket langsung)
    Route::post('customers/{customer}/package-requests', [\App\Http\Controllers\PackageChangeRequestController::class, 'store'])
        ->middleware('role:administrator,admin,cs,teknisi,sales')->name('package-requests.store');
    Route::middleware('role:administrator,admin')->group(function () {
        Route::post('package-requests/{packageRequest}/approve', [\App\Http\Controllers\PackageChangeRequestController::class, 'approve'])->name('package-requests.approve');
        Route::post('package-requests/{packageRequest}/reject', [\App\Http\Controllers\PackageChangeRequestController::class, 'reject'])->name('package-requests.reject');
    });

    // Berita Acara: lihat & kirim ulang tautan (CS ikut); tanda tangan teknisi tetap di grup aktivasi
    Route::middleware('role:administrator,admin,teknisi,cs')->group(function () {
        Route::get('installation-reports/{report}', [\App\Http\Controllers\InstallationReportController::class, 'show'])->name('installation-reports.show');
        Route::post('installation-reports/{report}/send-link', [\App\Http\Controllers\InstallationReportController::class, 'sendLink'])->name('installation-reports.send-link');
    });

    // CUSTOMER ACTIVATION: Admin & Teknisi
    Route::middleware('role:administrator,admin,teknisi')->group(function () {
        Route::get('customers/{customer}/activate', [\App\Http\Controllers\CustomerActivationController::class, 'index'])->name('customers.activate');
        Route::post('customers/{customer}/activate', [\App\Http\Controllers\CustomerActivationController::class, 'store'])->name('customers.activate.store');
        // Pilih ONU langsung dari daftar OLT (SNMP) di wizard aktivasi
        Route::get('olts/{olt}/onu-picker', [\App\Http\Controllers\OltController::class, 'onuPicker'])->name('olts.onu-picker');
        
        // Dismantle logic
        Route::post('customers/{customer}/request-dismantle', [\App\Http\Controllers\CustomerActivationController::class, 'requestDismantle'])->name('customers.request-dismantle');
        Route::get('customers/{customer}/dismantle', [\App\Http\Controllers\CustomerActivationController::class, 'dismantleForm'])->name('customers.dismantle');
        Route::post('customers/{customer}/dismantle', [\App\Http\Controllers\CustomerActivationController::class, 'processDismantle'])->name('customers.dismantle.store');

        // Berita Acara Instalasi (tanda tangan digital)
        Route::post('installation-reports/{report}/sign', [\App\Http\Controllers\InstallationReportController::class, 'sign'])->name('installation-reports.sign');

        // NOC CENTER (Technician & Administrator Only)
        Route::middleware('role:administrator,teknisi')->group(function () {
            Route::get('noc', [\App\Http\Controllers\NocController::class, 'index'])->name('noc.index');
            Route::get('noc/discovery', [\App\Http\Controllers\NocController::class, 'discovery'])->name('noc.discovery');
            Route::get('noc/signals', [\App\Http\Controllers\NocController::class, 'signals'])->name('noc.signals');
            Route::get('noc/history/{customer}', [\App\Http\Controllers\NocController::class, 'history'])->name('noc.history');
            Route::post('noc/sync', [\App\Http\Controllers\NocController::class, 'sync'])->name('noc.sync');
            Route::post('noc/discovery/scan', [\App\Http\Controllers\NocController::class, 'scanDiscovery'])->name('noc.discovery.scan');
            Route::get('noc/linking', [\App\Http\Controllers\NocController::class, 'linking'])->name('noc.linking');
            Route::post('noc/link', [\App\Http\Controllers\NocController::class, 'link'])->name('noc.link');
            Route::post('noc/link-suggested', [\App\Http\Controllers\NocController::class, 'linkSuggested'])->name('noc.link-suggested');
            Route::post('noc/unlink/{customer}', [\App\Http\Controllers\NocController::class, 'unlink'])->name('noc.unlink');

            // OLT Management
            // Tambah/ubah/hapus OLT (kredensial perangkat) hanya administrator; teknisi melihat & memantau
            // (didaftarkan dulu agar olts/create tidak tertangkap olts/{olt})
            Route::middleware('role:administrator')->group(function () {
                Route::resource('olts', \App\Http\Controllers\OltController::class)->except(['index', 'show']);
                Route::post('olts/{olt}/test-web-login', [\App\Http\Controllers\OltController::class, 'testWebLogin'])->name('olts.test-web-login');
                Route::post('olts/{olt}/zte-config/profile', [\App\Http\Controllers\OltController::class, 'zteProfile'])->name('olts.zte-profile');
                Route::post('olts/{olt}/ports/{port}/onus/zte-config', [\App\Http\Controllers\OltController::class, 'onuConfigWrite'])->name('olts.onus.zte-config');
            });
            Route::resource('olts', \App\Http\Controllers\OltController::class)->only(['index', 'show']);
            Route::post('olts/{olt}/test-connection', [\App\Http\Controllers\OltController::class, 'testConnection'])->name('olts.test-connection');
            Route::post('olts/{olt}/auto-discover-ports', [\App\Http\Controllers\OltController::class, 'autoDiscoverPorts'])->name('olts.auto-discover-ports');
            Route::post('olts/{olt}/generate-ports', [\App\Http\Controllers\OltController::class, 'generatePorts'])->name('olts.generate-ports');
            Route::get('olts/{olt}/ports/{port}', [\App\Http\Controllers\OltController::class, 'showPort'])->name('olts.show-port');
            Route::post('olts/{olt}/sync-all-ports', [\App\Http\Controllers\OltController::class, 'syncAllPorts'])->name('olts.sync-all-ports');
            Route::get('olts/{olt}/ports/{port}/data', [\App\Http\Controllers\OltController::class, 'getPortData'])->name('olts.get-port-data');
            Route::get('olts/{olt}/zte-config', [\App\Http\Controllers\OltController::class, 'zteConfig'])->name('olts.zte-config');
            Route::get('olts/{olt}/ports/{port}/onus/config', [\App\Http\Controllers\OltController::class, 'onuConfig'])->name('olts.onus.config');
            Route::post('olts/{olt}/ports/{port}/onus/reboot', [\App\Http\Controllers\OltController::class, 'rebootOnu'])->name('olts.onus.reboot');
            Route::post('olts/{olt}/ports/{port}/onus/info', [\App\Http\Controllers\OltController::class, 'updateOnuInfo'])->name('olts.onus.info');
            Route::post('olts/{olt}/ports/{port}/onus/delete', [\App\Http\Controllers\OltController::class, 'deleteOnu'])->name('olts.onus.delete');
            Route::post('olts/{olt}/ports/{port}/onus/allow', [\App\Http\Controllers\OltController::class, 'allowOnu'])->name('olts.onus.allow');
            Route::get('olts/{olt}/ports/{port}/onus/pending', [\App\Http\Controllers\OltController::class, 'pendingOnus'])->name('olts.onus.pending');
            Route::post('olts/{olt}/save-config', [\App\Http\Controllers\OltController::class, 'saveConfig'])->name('olts.save-config');
            Route::post('olts/{olt}/work/{item}/run', [\App\Http\Controllers\OltController::class, 'runWork'])->name('olts.work.run');
            Route::post('olts/{olt}/work/verify', [\App\Http\Controllers\OltController::class, 'verifyWork'])->name('olts.work.verify');
            Route::post('olts/{olt}/work/{item}', [\App\Http\Controllers\OltController::class, 'resolveWork'])->name('olts.work.resolve');
        });
    });

    // CUSTOMER DELETE & BATALKAN REGISTRASI: Admin & Administrator only
    Route::middleware('role:administrator,admin')->group(function () {
        Route::delete('customers/{customer}', [\App\Http\Controllers\CustomerController::class, 'destroy'])->name('customers.destroy');
        Route::post('customers/{customer}/cancel-registration', [\App\Http\Controllers\CustomerController::class, 'cancelRegistration'])->name('customers.cancel-registration');
    });

    // SALES COMMISSION MANAGEMENT: Admin only
    Route::middleware('role:administrator,admin')->group(function () {
        Route::get('sales-commissions', [\App\Http\Controllers\Admin\SalesCommissionController::class, 'index'])->name('sales-commissions.index');
        Route::get('sales-commissions/{sales}', [\App\Http\Controllers\Admin\SalesCommissionController::class, 'show'])->name('sales-commissions.show');
        Route::post('sales-commissions/{sales}/withdrawals', [\App\Http\Controllers\Admin\SalesCommissionController::class, 'storeWithdrawal'])->name('sales-commissions.withdrawals.store');
    });

    // SALES STAFF PORTAL (Personal Ledger & Dashboard)
    Route::middleware('role:sales')->prefix('sales')->name('sales.')->group(function () {
        Route::get('dashboard', [\App\Http\Controllers\Sales\DashboardController::class, 'index'])->name('dashboard');
        Route::get('ledger', [\App\Http\Controllers\Sales\DashboardController::class, 'ledger'])->name('ledger');
        Route::get('my-customers', [\App\Http\Controllers\Sales\DashboardController::class, 'customers'])->name('customers');
    });

    // TICKETS: Admin, Teknisi, Sales & CS
    Route::middleware('role:administrator,admin,teknisi,sales,cs')->group(function () {
        // Rekap audit pekerjaan tim (didaftarkan sebelum resource agar tidak tertangkap tickets/{ticket})
        Route::middleware('role:administrator,admin')->group(function () {
            Route::get('tickets/recap', [\App\Http\Controllers\TicketRecapController::class, 'index'])->name('tickets.recap');
            Route::get('tickets/recap/export', [\App\Http\Controllers\TicketRecapController::class, 'export'])->name('tickets.recap.export');
        });
        Route::resource('tickets', \App\Http\Controllers\TicketController::class);
        Route::post('tickets/{ticket}/claim', [\App\Http\Controllers\TicketController::class, 'claim'])->name('tickets.claim');
        Route::post('tickets/{ticket}/reply', [\App\Http\Controllers\TicketController::class, 'reply'])->name('tickets.reply');
    });

    // INVOICES & PAYMENTS: Admin & Kasir
    Route::middleware('role:administrator,admin,kasir')->group(function () {
        // Piutang (umur tagihan) & daftar akan diisolir
        Route::get('receivables', [\App\Http\Controllers\ReceivablesController::class, 'index'])->name('receivables.index');
        Route::get('receivables/export', [\App\Http\Controllers\ReceivablesController::class, 'export'])->name('receivables.export');
        // KPI bisnis (MRR, ARPU, churn) — hanya administrator & admin
        Route::middleware('role:administrator,admin')->group(function () {
            Route::get('kpi', [\App\Http\Controllers\BusinessKpiController::class, 'index'])->name('kpi.index');
            Route::get('kpi/export', [\App\Http\Controllers\BusinessKpiController::class, 'export'])->name('kpi.export');
        });
        Route::resource('invoices', \App\Http\Controllers\InvoiceController::class)->except(['index', 'show']);
        // Hapus buku piutang macet (write-off) & pembatalannya
        Route::post('invoices/{invoice}/write-off', [\App\Http\Controllers\InvoiceWriteOffController::class, 'store'])
            ->middleware('role:administrator,admin')->name('invoices.write-off');
        Route::delete('invoices/{invoice}/write-off', [\App\Http\Controllers\InvoiceWriteOffController::class, 'destroy'])
            ->middleware('role:administrator,admin')->name('invoices.write-off.destroy');
        Route::post('invoices/generate-automated', [\App\Http\Controllers\InvoiceController::class, 'generateAutomated'])->name('invoices.generate-automated');
        Route::get('invoices/{invoice}/pay', [\App\Http\Controllers\InvoiceController::class, 'pay'])->name('invoices.pay');
        
        // Bulk Actions
        Route::post('invoices/bulk-delete', [\App\Http\Controllers\InvoiceController::class, 'bulkDelete'])->name('invoices.bulk-delete');
        Route::post('invoices/bulk-mark-paid', [\App\Http\Controllers\InvoiceController::class, 'bulkMarkPaid'])->name('invoices.bulk-mark-paid');
        Route::post('invoices/bulk-whatsapp', [\App\Http\Controllers\InvoiceController::class, 'bulkWhatsApp'])->name('invoices.bulk-whatsapp');
    });

    // INVOICE (lihat & kirim ulang tagihan WhatsApp): kasir & CS. Setelah resource agar invoices/create menang.
    Route::middleware('role:administrator,admin,kasir,cs')->group(function () {
        Route::get('invoices', [\App\Http\Controllers\InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('invoices/{invoice}', [\App\Http\Controllers\InvoiceController::class, 'show'])->name('invoices.show');
        Route::post('invoices/{invoice}/whatsapp', [\App\Http\Controllers\InvoiceController::class, 'sendWhatsApp'])->name('invoices.whatsapp');
    });

    // Status pelanggan (lihat): pengguna online & log autentikasi — CS ikut
    Route::middleware('role:administrator,admin,teknisi,cs')->group(function () {
        Route::get('online-users', [\App\Http\Controllers\OnlineUserController::class, 'index'])->name('online-users.index');
        Route::get('auth-logs', [\App\Http\Controllers\AuthLogController::class, 'index'])->name('auth-logs.index');
    });

    Route::middleware('role:administrator,cs')->group(function () {
        Route::get('whatsapp-logs', [\App\Http\Controllers\WhatsappLogController::class, 'index'])->name('whatsapp-logs.index');
    });

    // TECHNICAL & WAREHOUSE: Admin & Teknisi
    // Putus sesi (CoA): CS ikut; tutup paksa di database tetap admin & teknisi (dicek di controller)
    Route::post('online-users/{radacctid}/kick', [\App\Http\Controllers\OnlineUserController::class, 'kick'])
        ->middleware('role:administrator,admin,teknisi,cs')->name('online-users.kick');

    Route::middleware('role:administrator,admin,teknisi')->group(function () {
        Route::post('online-users/{radacctid}/force-close', [\App\Http\Controllers\OnlineUserController::class, 'forceClose'])->name('online-users.force-close');
        Route::delete('auth-logs/clear', [\App\Http\Controllers\AuthLogController::class, 'clear'])->name('auth-logs.clear');
        Route::delete('auth-logs/{id}', [\App\Http\Controllers\AuthLogController::class, 'destroy'])->name('auth-logs.destroy');
        
        // Inventory - View & Stock Management (Technician/Admin/Administrator)
        Route::resource('suppliers', \App\Http\Controllers\SupplierController::class);
        Route::resource('purchase-orders', \App\Http\Controllers\PurchaseOrderController::class)->except(['show', 'edit', 'update', 'destroy']);
        Route::get('inventory', [\App\Http\Controllers\InventoryController::class, 'index'])->name('inventory.index');
        Route::get('inventory/categories', [\App\Http\Controllers\InventoryController::class, 'categories'])->name('inventory.categories');
        Route::get('inventory/stock-in', [\App\Http\Controllers\InventoryController::class, 'stockIn'])->name('inventory.stock-in');
        Route::post('inventory/stock-in', [\App\Http\Controllers\InventoryController::class, 'storeStockIn'])->name('inventory.stock-in.store');
        Route::get('inventory/stock-out', [\App\Http\Controllers\InventoryController::class, 'stockOut'])->name('inventory.stock-out');
        Route::post('inventory/stock-out', [\App\Http\Controllers\InventoryController::class, 'storeStockOut'])->name('inventory.stock-out.store');
        Route::get('inventory/outflow', [\App\Http\Controllers\InventoryController::class, 'outflowReport'])->name('inventory.outflow');

        // Inventory - Management (Admin & Administrator)
        Route::middleware('role:administrator,admin')->group(function () {
            Route::get('inventory/items/create', [\App\Http\Controllers\InventoryController::class, 'create'])->name('inventory.create');
            Route::post('inventory/items', [\App\Http\Controllers\InventoryController::class, 'store'])->name('inventory.store');
            Route::get('inventory/categories/create', [\App\Http\Controllers\InventoryController::class, 'createCategory'])->name('inventory.category.create');
            Route::post('inventory/categories', [\App\Http\Controllers\InventoryController::class, 'storeCategory'])->name('inventory.category.store');
            Route::get('inventory/items/{item}/opname', [\App\Http\Controllers\InventoryController::class, 'opname'])->name('inventory.opname');
            Route::post('inventory/items/{item}/opname', [\App\Http\Controllers\InventoryController::class, 'storeOpname'])->name('inventory.opname.store');
            Route::post('inventory/stocks/{stock}/status', [\App\Http\Controllers\InventoryController::class, 'setUnitStatus'])->name('inventory.stock.status');
        });

        // Wildcard routes must come AFTER static routes
        Route::get('inventory/items/{item}', [\App\Http\Controllers\InventoryController::class, 'show'])->name('inventory.show')->withTrashed();

        // Inventory - Restrictive Management (Administrator Only)
        Route::middleware('role:administrator')->group(function () {
            Route::get('inventory/items/{item}/edit', [\App\Http\Controllers\InventoryController::class, 'edit'])->name('inventory.edit');
            Route::put('inventory/items/{item}', [\App\Http\Controllers\InventoryController::class, 'update'])->name('inventory.update');
            Route::delete('inventory/items/{item}', [\App\Http\Controllers\InventoryController::class, 'destroy'])->name('inventory.destroy');

            Route::get('inventory/categories/{category}/edit', [\App\Http\Controllers\InventoryController::class, 'editCategory'])->name('inventory.category.edit');
            Route::put('inventory/categories/{category}', [\App\Http\Controllers\InventoryController::class, 'updateCategory'])->name('inventory.category.update');
            Route::delete('inventory/categories/{category}', [\App\Http\Controllers\InventoryController::class, 'destroyCategory'])->name('inventory.category.destroy');
        });

        // Fixed Assets — penyusutan (jurnal) hanya administrator & admin
        Route::middleware('role:administrator,admin')->group(function () {
            Route::post('fixed-assets/depreciation/run', [\App\Http\Controllers\FixedAssetController::class, 'runDepreciation'])->name('fixed-assets.depreciation.run');
            Route::post('fixed-assets/depreciation/auto', [\App\Http\Controllers\FixedAssetController::class, 'autoDepreciation'])->name('fixed-assets.depreciation.auto');
        });
        Route::resource('fixed-assets', \App\Http\Controllers\FixedAssetController::class);
    });
    // APP CHANGELOG (Public/Shared)
    Route::get('changelog', [\App\Http\Controllers\ChangelogController::class, 'index'])->name('changelog.index');
    
    // Finance Module (Shared Access)
    Route::group(['prefix' => 'finance', 'middleware' => 'role:administrator,admin,kasir,teknisi'], function () {
        // View Bank Accounts & Transactions
        Route::get('bank-accounts', [\App\Http\Controllers\Finance\BankAccountController::class, 'index'])->name('bank-accounts.index');
        
        // Administrator-Only Management
        Route::middleware('role:administrator,admin')->group(function () {
            Route::get('bank-accounts/create', [\App\Http\Controllers\Finance\BankAccountController::class, 'create'])->name('bank-accounts.create');
            Route::post('bank-accounts', [\App\Http\Controllers\Finance\BankAccountController::class, 'store'])->name('bank-accounts.store');
            Route::get('bank-accounts/{bankAccount}/edit', [\App\Http\Controllers\Finance\BankAccountController::class, 'edit'])->name('bank-accounts.edit');
            Route::put('bank-accounts/{bankAccount}', [\App\Http\Controllers\Finance\BankAccountController::class, 'update'])->name('bank-accounts.update');
            Route::delete('bank-accounts/{bankAccount}', [\App\Http\Controllers\Finance\BankAccountController::class, 'destroy'])->name('bank-accounts.destroy');

            Route::get('transfer', [\App\Http\Controllers\Finance\BankTransactionController::class, 'transfer'])->name('bank-transactions.transfer');
            Route::post('transfer', [\App\Http\Controllers\Finance\BankTransactionController::class, 'processTransfer'])->name('bank-transactions.process-transfer');
            
            // Mutasi bank (Moota): cocokkan manual yang belum teralokasi
            Route::get('mutations', [\App\Http\Controllers\Finance\BankMutationController::class, 'index'])->name('bank-mutations.index');
            Route::get('gateways', [\App\Http\Controllers\Finance\PaymentGatewayLedgerController::class, 'index'])->name('gateways.index');
            Route::post('gateways/rules', [\App\Http\Controllers\Finance\PaymentGatewayLedgerController::class, 'saveRule'])->name('gateways.rules.save');
            Route::delete('gateways/rules/{rule}', [\App\Http\Controllers\Finance\PaymentGatewayLedgerController::class, 'deleteRule'])->name('gateways.rules.destroy');
            Route::post('gateways/withdraw', [\App\Http\Controllers\Finance\PaymentGatewayLedgerController::class, 'withdraw'])->name('gateways.withdraw');
            Route::post('gateways/adjust', [\App\Http\Controllers\Finance\PaymentGatewayLedgerController::class, 'adjust'])->name('gateways.adjust');
            Route::post('gateways/moota', [\App\Http\Controllers\Finance\PaymentGatewayLedgerController::class, 'mapMoota'])->name('gateways.moota');
            Route::post('gateways/import', [\App\Http\Controllers\Finance\PaymentGatewayLedgerController::class, 'importPreview'])->name('gateways.import');
            Route::post('gateways/import/apply', [\App\Http\Controllers\Finance\PaymentGatewayLedgerController::class, 'importApply'])->name('gateways.import.apply');
            Route::post('mutations/{mutation}/match', [\App\Http\Controllers\Finance\BankMutationController::class, 'match'])->name('bank-mutations.match');
            Route::post('mutations/{mutation}/ignore', [\App\Http\Controllers\Finance\BankMutationController::class, 'ignore'])->name('bank-mutations.ignore');

            // Rekonsiliasi bank: import mutasi rekening (CSV/Excel) & cocokkan dengan Kas & Bank
            Route::get('reconciliation', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'index'])->name('bank-reconciliation.index');
            Route::post('reconciliation/upload', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'upload'])->name('bank-reconciliation.upload');
            Route::get('reconciliation/map', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'map'])->name('bank-reconciliation.map');
            Route::post('reconciliation/confirm', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'confirm'])->name('bank-reconciliation.confirm');
            Route::post('reconciliation/rematch', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'rematch'])->name('bank-reconciliation.rematch');
            Route::get('reconciliation/lines/{line}/candidates', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'candidates'])->name('bank-reconciliation.candidates');
            Route::post('reconciliation/lines/{line}/match', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'match'])->name('bank-reconciliation.match');
            Route::post('reconciliation/lines/{line}/unmatch', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'unmatch'])->name('bank-reconciliation.unmatch');
            Route::post('reconciliation/lines/{line}/ignore', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'ignore'])->name('bank-reconciliation.ignore');
            Route::get('reconciliation/lines/{line}/record', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'record'])->name('bank-reconciliation.record');
            Route::delete('reconciliation/imports/{import}', [\App\Http\Controllers\Finance\BankReconciliationController::class, 'destroyImport'])->name('bank-reconciliation.import.destroy');

            Route::get('expense', [\App\Http\Controllers\Finance\BankTransactionController::class, 'expense'])->name('bank-transactions.expense');
            Route::post('expense', [\App\Http\Controllers\Finance\BankTransactionController::class, 'processExpense'])->name('bank-transactions.process-expense');

            Route::get('income', [\App\Http\Controllers\Finance\BankTransactionController::class, 'income'])->name('bank-transactions.income');
            Route::post('income', [\App\Http\Controllers\Finance\BankTransactionController::class, 'processIncome'])->name('bank-transactions.process-income');
            
            // Persetujuan kas (maker-checker): finance ikut lewat RouteAccess::GRANTS (bank-transactions.*)
            Route::get('transactions/approvals', [\App\Http\Controllers\Finance\CashApprovalController::class, 'index'])->name('bank-transactions.approvals');
            Route::post('transactions/approvals/{changeRequest}/approve', [\App\Http\Controllers\Finance\CashApprovalController::class, 'approve'])->name('bank-transactions.approvals.approve');
            Route::post('transactions/approvals/{changeRequest}/reject', [\App\Http\Controllers\Finance\CashApprovalController::class, 'reject'])->name('bank-transactions.approvals.reject');
            Route::post('transactions/approvals/{changeRequest}/cancel', [\App\Http\Controllers\Finance\CashApprovalController::class, 'cancel'])->name('bank-transactions.approvals.cancel');

            Route::get('transactions/{bankTransaction}/edit', [\App\Http\Controllers\Finance\BankTransactionController::class, 'edit'])->name('bank-transactions.edit');
            Route::put('transactions/{bankTransaction}', [\App\Http\Controllers\Finance\BankTransactionController::class, 'update'])->name('bank-transactions.update');
            Route::delete('transactions/{bankTransaction}', [\App\Http\Controllers\Finance\BankTransactionController::class, 'destroy'])->name('bank-transactions.destroy');
        });

        Route::get('bank-accounts/{bankAccount}', [\App\Http\Controllers\Finance\BankAccountController::class, 'show'])->name('bank-accounts.show');

        // Rekening koran bulanan / tahunan (akses rekening mengikuti halaman detail)
        Route::get('statement', [\App\Http\Controllers\Finance\BankStatementController::class, 'index'])->name('bank-statement.index');
        Route::get('statement/export', [\App\Http\Controllers\Finance\BankStatementController::class, 'export'])->name('bank-statement.export');

        // Staff/Cashier Specific Actions
        Route::middleware('role:admin,kasir,teknisi')->group(function () {
            Route::get('cashier-deposit', [\App\Http\Controllers\Finance\BankTransactionController::class, 'depositToCompany'])->name('bank-transactions.cashier-deposit');
            Route::post('cashier-deposit', [\App\Http\Controllers\Finance\BankTransactionController::class, 'processDepositToCompany'])->name('bank-transactions.process-cashier-deposit');
        });
    });

    // GenieACS — perangkat pelanggan: administrator & teknisi (sama dengan menu NOC & API aplikasi).
    // Dulu hanya administrator padahal menu tampil untuk teknisi (403). Server ACS tetap administrator.
    Route::middleware('role:administrator,teknisi')->group(function () {
        Route::get('acs-devices/details/{deviceId}', [\App\Http\Controllers\AcsServerController::class, 'deviceDetails'])->name('acs-servers.device-details')->where('deviceId', '[^/]+');
        Route::get('acs-devices/{deviceId}/show', [\App\Http\Controllers\AcsServerController::class, 'showDeviceRaw'])->name('acs-servers.show-device')->where('deviceId', '[^/]+');
        Route::post('acs-devices/{deviceId}/update-config', [\App\Http\Controllers\AcsServerController::class, 'updateConfig'])->name('acs-servers.update-config')->where('deviceId', '[^/]+');
        Route::post('acs-devices/{deviceId}/reboot', [\App\Http\Controllers\AcsServerController::class, 'reboot'])->name('acs-servers.reboot')->where('deviceId', '[^/]+');
        Route::post('acs-devices/{deviceId}/refresh', [\App\Http\Controllers\AcsServerController::class, 'refreshDevice'])->name('acs-servers.refresh-device')->where('deviceId', '[^/]+');
        Route::post('acs-devices/{deviceId}/update-tags', [\App\Http\Controllers\AcsServerController::class, 'updateDeviceTags'])->name('acs-servers.update-tags')->where('deviceId', '[^/]+');
        Route::get('acs-devices/{deviceId}/queue', [\App\Http\Controllers\AcsServerController::class, 'deviceQueue'])->name('acs-servers.queue')->where('deviceId', '[^/]+');
        Route::post('acs-devices/{deviceId}/tasks/{taskId}/delete', [\App\Http\Controllers\AcsServerController::class, 'deleteTask'])->name('acs-servers.delete-task')->where('deviceId', '[^/]+');
        Route::get('acs-devices', [\App\Http\Controllers\AcsServerController::class, 'devices'])->name('acs-servers.devices');
    });

    // SYSTEM ADMINISTRATION: Administrator ONLY
    Route::middleware('role:administrator')->group(function () {
        Route::post('nas/check-status', [\App\Http\Controllers\NasController::class, 'checkStatus'])->middleware('throttle:10,1')->name('nas.check-status');
        Route::resource('nas', \App\Http\Controllers\NasController::class);
        Route::resource('users', \App\Http\Controllers\UserController::class)->except('show');
        // Tidak ada halaman detail staf: alamat lama /users/{id} diarahkan ke halaman Ubah (dulu error 500)
        Route::get('users/{user}', fn (\App\Models\User $user) => redirect()->route('users.edit', $user))->whereNumber('user')->name('users.show');
        Route::get('access-matrix', \App\Http\Controllers\AccessMatrixController::class)->name('access.matrix');
        Route::post('access-matrix', [\App\Http\Controllers\AccessMatrixController::class, 'update'])->name('access.matrix.update');
        Route::post('access-matrix/reset', [\App\Http\Controllers\AccessMatrixController::class, 'reset'])->name('access.matrix.reset');
        Route::post('users/{user}/toggle-status', [\App\Http\Controllers\UserController::class, 'toggleStatus'])->name('users.toggle-status');
        Route::post('users/{user}/two-factor/reset', [\App\Http\Controllers\TwoFactorController::class, 'reset'])->name('users.two-factor.reset');
        Route::post('users/two-factor/required', [\App\Http\Controllers\TwoFactorController::class, 'required'])->name('users.two-factor.required');
        Route::post('users/{user}/reset-sessions', [\App\Http\Controllers\UserController::class, 'resetSessions'])->name('users.reset-sessions');
        
        Route::get('activity-logs', [\App\Http\Controllers\ActivityLogController::class, 'index'])->name('activity-logs.index');
        Route::post('activity-logs/retention', [\App\Http\Controllers\ActivityLogController::class, 'retention'])->name('activity-logs.retention');
        Route::get('server-logs', [\App\Http\Controllers\ServerLogController::class, 'index'])->name('server-logs.index');
        Route::delete('server-logs/clear', [\App\Http\Controllers\ServerLogController::class, 'clear'])->name('server-logs.clear');
        
        // System Auto-Update (MikroTik Style)
        Route::get('system/update/check', [\App\Http\Controllers\SystemUpdateController::class, 'check'])->name('system.update.check');
        Route::post('system/update/run', [\App\Http\Controllers\SystemUpdateController::class, 'run'])->name('system.update.run');

        // WhatsApp Templates
        Route::get('whatsapp-templates', [\App\Http\Controllers\WhatsappTemplateController::class, 'index'])->name('whatsapp-templates.index');
        Route::get('whatsapp-templates/{whatsappTemplate}/edit', [\App\Http\Controllers\WhatsappTemplateController::class, 'edit'])->name('whatsapp-templates.edit');
        Route::put('whatsapp-templates/{whatsappTemplate}', [\App\Http\Controllers\WhatsappTemplateController::class, 'update'])->name('whatsapp-templates.update');
        Route::post('whatsapp-templates/reset', [\App\Http\Controllers\WhatsappTemplateController::class, 'reset'])->name('whatsapp-templates.reset');

        // WhatsApp Broadcast
        Route::get('whatsapp-broadcast', [\App\Http\Controllers\WhatsappBroadcastController::class, 'create'])->name('whatsapp-broadcast.create');
        Route::post('whatsapp-broadcast', [\App\Http\Controllers\WhatsappBroadcastController::class, 'send'])->name('whatsapp-broadcast.send');

        // WhatsApp Logs
        Route::post('whatsapp-logs/{whatsappLog}/resend', [\App\Http\Controllers\WhatsappLogController::class, 'resend'])->name('whatsapp-logs.resend');
        Route::delete('whatsapp-logs/{whatsappLog}', [\App\Http\Controllers\WhatsappLogController::class, 'destroy'])->name('whatsapp-logs.destroy');
        Route::post('whatsapp-logs/bulk-destroy', [\App\Http\Controllers\WhatsappLogController::class, 'bulkDestroy'])->name('whatsapp-logs.bulk-destroy');
        
        // Location Master Data
        Route::get('locations/regions', [\App\Http\Controllers\LocationDataController::class, 'regions'])->name('locations.regions');
        Route::post('locations/regions', [\App\Http\Controllers\LocationDataController::class, 'storeRegion'])->name('locations.region.store');
        Route::put('locations/regions/{region}', [\App\Http\Controllers\LocationDataController::class, 'updateRegion'])->name('locations.region.update');
        Route::delete('locations/regions/{region}', [\App\Http\Controllers\LocationDataController::class, 'destroyRegion'])->name('locations.region.destroy');
        Route::get('locations/stos', [\App\Http\Controllers\LocationDataController::class, 'stos'])->name('locations.stos');
        Route::post('locations/stos', [\App\Http\Controllers\LocationDataController::class, 'storeSto'])->name('locations.sto.store');
        Route::put('locations/stos/{sto}', [\App\Http\Controllers\LocationDataController::class, 'updateSto'])->name('locations.sto.update');
        Route::delete('locations/stos/{sto}', [\App\Http\Controllers\LocationDataController::class, 'destroySto'])->name('locations.sto.destroy');
        Route::get('locations/stbs', [\App\Http\Controllers\LocationDataController::class, 'stbs'])->name('locations.stbs');
        Route::post('locations/stbs', [\App\Http\Controllers\LocationDataController::class, 'storeStb'])->name('locations.stb.store');
        Route::put('locations/stbs/{stb}', [\App\Http\Controllers\LocationDataController::class, 'updateStb'])->name('locations.stb.update');
        Route::delete('locations/stbs/{stb}', [\App\Http\Controllers\LocationDataController::class, 'destroyStb'])->name('locations.stb.destroy');
        
        Route::get('locations/odcs', [\App\Http\Controllers\LocationDataController::class, 'odcs'])->name('locations.odcs');
        Route::post('locations/odcs', [\App\Http\Controllers\LocationDataController::class, 'storeOdc'])->name('locations.odc.store');
        Route::put('locations/odcs/{odc}', [\App\Http\Controllers\LocationDataController::class, 'updateOdc'])->name('locations.odc.update');
        Route::delete('locations/odcs/{odc}', [\App\Http\Controllers\LocationDataController::class, 'destroyOdc'])->name('locations.odc.destroy');
        
        Route::get('locations/odps', [\App\Http\Controllers\LocationDataController::class, 'odps'])->name('locations.odps');
        Route::post('locations/odps', [\App\Http\Controllers\LocationDataController::class, 'storeOdp'])->name('locations.odp.store');
        Route::put('locations/odps/{odp}', [\App\Http\Controllers\LocationDataController::class, 'updateOdp'])->name('locations.odp.update');
        Route::delete('locations/odps/{odp}', [\App\Http\Controllers\LocationDataController::class, 'destroyOdp'])->name('locations.odp.destroy');

        // Integrations & Settings
        Route::get('integrations/payment', [\App\Http\Controllers\IntegrationController::class, 'payment'])->name('integrations.payment');
        Route::get('integrations/whatsapp', [\App\Http\Controllers\IntegrationController::class, 'whatsapp'])->name('integrations.whatsapp');
        Route::post('integrations/whatsapp/anti-ban', [\App\Http\Controllers\IntegrationController::class, 'updateAntiBan'])->name('integrations.whatsapp.anti-ban');
        Route::get('integrations/noc-bot', [\App\Http\Controllers\IntegrationController::class, 'nocBot'])->name('integrations.noc-bot');
        Route::post('integrations/update', [\App\Http\Controllers\IntegrationController::class, 'update'])->name('integrations.update');
        Route::post('integrations/noc-bot', [\App\Http\Controllers\IntegrationController::class, 'updateNocBot'])->name('integrations.noc-bot.update');
        // Tambah/edit lewat modal di halaman daftar; controller tidak punya show/create/edit
        // (sebelumnya membuka URL-nya langsung = error 500)
        Route::resource('acs-servers', \App\Http\Controllers\AcsServerController::class)->except(['show', 'create', 'edit']);
        Route::post('acs-servers/{acs_server}/test', [\App\Http\Controllers\AcsServerController::class, 'testConnection'])->name('acs-servers.test');
        Route::get('settings/company', [\App\Http\Controllers\CompanySettingsController::class, 'index'])->name('settings.company');
        Route::post('settings/company', [\App\Http\Controllers\CompanySettingsController::class, 'update'])->name('settings.company.update');
        // Fitur opsional (denda, gabung invoice, stop tagihan isolir, kunci sesi) — bawaan nonaktif
        Route::get('settings/features', [\App\Http\Controllers\OptionalFeaturesController::class, 'index'])->name('settings.features');
        Route::post('settings/features/session-lock/release', [\App\Http\Controllers\OptionalFeaturesController::class, 'releaseLock'])->name('settings.features.release-lock');
        Route::post('settings/features/{feature}', [\App\Http\Controllers\OptionalFeaturesController::class, 'update'])->name('settings.features.update');
        Route::get('settings/isolation', [\App\Http\Controllers\IsolationSettingsController::class, 'index'])->name('settings.isolation');
        Route::post('settings/isolation', [\App\Http\Controllers\IsolationSettingsController::class, 'update'])->name('settings.isolation.update');
        Route::post('settings/isolation/dismantle', [\App\Http\Controllers\IsolationSettingsController::class, 'updateDismantle'])->name('settings.isolation.dismantle');
        Route::post('settings/isolation/grace', [\App\Http\Controllers\IsolationSettingsController::class, 'updateGrace'])->name('settings.isolation.grace');
        Route::post('settings/isolation/auto', [\App\Http\Controllers\IsolationSettingsController::class, 'updateAuto'])->name('settings.isolation.auto');
        Route::get('settings/isolation/mikrotik.rsc', [\App\Http\Controllers\IsolationSettingsController::class, 'script'])->name('settings.isolation.script');
        Route::get('settings/installation', [\App\Http\Controllers\InstallationSettingsController::class, 'index'])->name('settings.installation');
        Route::post('settings/installation', [\App\Http\Controllers\InstallationSettingsController::class, 'update'])->name('settings.installation.update');

        // Invoice Template Builder
        Route::resource('invoice-templates', \App\Http\Controllers\InvoiceTemplateController::class);
        Route::post('invoice-templates/{invoiceTemplate}/set-default', [\App\Http\Controllers\InvoiceTemplateController::class, 'setDefault'])->name('invoice-templates.set-default');
        Route::post('invoice-templates-preview', [\App\Http\Controllers\InvoiceTemplateController::class, 'preview'])->name('invoice-templates.preview');

        // Changelog Management
        Route::delete('changelog/{changelog}', [\App\Http\Controllers\ChangelogController::class, 'destroy'])->name('changelog.destroy');
    });

    // Shared Utility APIs (Auth only)
    Route::get('api/regions/{region}/stos', [\App\Http\Controllers\LocationDataController::class, 'apiStos']);
    Route::get('api/stos/{sto}/stbs', [\App\Http\Controllers\LocationDataController::class, 'apiStbs']);
    Route::get('api/search', [\App\Http\Controllers\SearchController::class, 'apiSearch'])->middleware('role:administrator,admin,teknisi,kasir,sales,cs')->name('api.search');
    Route::get('api/customers/lookup', [\App\Http\Controllers\SearchController::class, 'customerLookup'])->middleware(['role:administrator,admin,teknisi,kasir,sales,cs', 'throttle:120,1'])->name('api.customers.lookup');
    Route::get('api/notifications', [\App\Http\Controllers\NotificationController::class, 'feed'])->name('api.notifications');
    Route::post('api/notifications/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('api.notifications.read');
    // Halaman Notifikasi (semua staf; hanya notifikasi milik sendiri)
    Route::get('notifications', [\App\Http\Controllers\NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::delete('notifications/read', [\App\Http\Controllers\NotificationController::class, 'destroyRead'])->name('notifications.destroy-read');
    Route::get('notifications/{id}/open', [\App\Http\Controllers\NotificationController::class, 'open'])->name('notifications.open')->where('id', '[0-9a-fA-F-]{36}');
    Route::delete('notifications/{id}',[\App\Http\Controllers\NotificationController::class, 'destroy'])->name('notifications.destroy')->where('id', '[0-9a-fA-F-]{36}');
    // Settings
    // Pengaturan Aplikasi: hanya administrator (dulu terbuka untuk semua staf)
    Route::get('/settings', [SettingController::class, 'index'])->middleware('role:administrator')->name('settings.index');
    Route::post('/settings', [SettingController::class, 'update'])->middleware('role:administrator')->name('settings.update');
    // ACCOUNTING SYSTEM (Admin & Administrator Only)
    Route::middleware('role:admin,administrator')->prefix('accounting')->name('accounting.')->group(function () {
        Route::get('header-reclass', [\App\Http\Controllers\Accounting\HeaderReclassController::class, 'index'])->name('header-reclass');
        Route::post('header-reclass', [\App\Http\Controllers\Accounting\HeaderReclassController::class, 'apply'])->name('header-reclass.apply');
        Route::resource('coa', \App\Http\Controllers\Accounting\ChartOfAccountController::class)->only(['index', 'store', 'update', 'destroy']);
        
        Route::get('journals', [\App\Http\Controllers\Accounting\JournalController::class, 'index'])->name('journals.index');
        Route::get('journals/create', [\App\Http\Controllers\Accounting\JournalController::class, 'create'])->name('journals.create');
        Route::post('journals', [\App\Http\Controllers\Accounting\JournalController::class, 'store'])->name('journals.store');
        Route::post('journals/bulk-delete', [\App\Http\Controllers\Accounting\JournalController::class, 'bulkDestroy'])->name('journals.bulk-destroy');
        Route::get('journals/{journal}', [\App\Http\Controllers\Accounting\JournalController::class, 'show'])->name('journals.show');
        Route::delete('journals/{journal}', [\App\Http\Controllers\Accounting\JournalController::class, 'destroy'])->name('journals.destroy');
        
        // Reports
        Route::get('reports/profit-loss', [\App\Http\Controllers\Accounting\ReportController::class, 'profitLoss'])->name('reports.profit-loss');
        Route::get('reports/balance-sheet', [\App\Http\Controllers\Accounting\ReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
        Route::get('reports/tax-summary', [\App\Http\Controllers\Accounting\ReportController::class, 'taxSummary'])->name('reports.tax-summary');
        Route::get('reports/ledger', [\App\Http\Controllers\Accounting\ReportController::class, 'ledger'])->name('reports.ledger');
        Route::get('reports/ledger/export', [\App\Http\Controllers\Accounting\ReportController::class, 'exportLedger'])->name('reports.ledger.export');
        Route::get('reports/cash-flow', [\App\Http\Controllers\Accounting\ReportController::class, 'cashFlow'])->name('reports.cash-flow');
        Route::get('reports/cash-flow/export', [\App\Http\Controllers\Accounting\ReportController::class, 'exportCashFlow'])->name('reports.cash-flow.export');
        Route::post('reports/cash-flow/settings', [\App\Http\Controllers\Accounting\ReportController::class, 'updateCashFlowSettings'])->name('reports.cash-flow.settings');

        Route::get('closing', [\App\Http\Controllers\Accounting\ClosingController::class, 'index'])->name('closing.index');
        Route::post('closing', [\App\Http\Controllers\Accounting\ClosingController::class, 'process'])->name('closing.process');
        Route::post('closing/{period}/reopen', [\App\Http\Controllers\Accounting\ClosingController::class, 'reopen'])->name('closing.reopen');
        Route::post('closing/sync-journals', [\App\Http\Controllers\Accounting\ClosingController::class, 'syncJournals'])->name('closing.sync-journals');

        Route::get('tax-settings', [\App\Http\Controllers\Accounting\TaxSettingController::class, 'index'])->name('tax-settings.index');
        Route::post('tax-settings', [\App\Http\Controllers\Accounting\TaxSettingController::class, 'update'])->name('tax-settings.update');
        
        Route::post('taxes/pay', [\App\Http\Controllers\Accounting\TaxController::class, 'payTax'])->name('taxes.pay');
        Route::post('taxes/input', [\App\Http\Controllers\Accounting\TaxController::class, 'recordTaxInput'])->name('taxes.input');
        Route::resource('taxes', \App\Http\Controllers\Accounting\TaxController::class);
    });

    // Documentation System
    Route::get('/docs/{page?}', [\App\Http\Controllers\DocsController::class, 'index'])->name('docs.index');

    // ==================== KEPEGAWAIAN (absensi, cuti/izin, lembur, penggajian) ====================
    // Layanan mandiri: semua karyawan internal (bukan mitra)
    Route::middleware('role:administrator,admin,teknisi,kasir,sales,cs,hr')->group(function () {
        $self = \App\Http\Controllers\Hr\SelfServiceController::class;
        Route::get('my-attendance', [$self, 'attendance'])->name('my-attendance.index');
        Route::post('my-attendance/check-in', [$self, 'checkIn'])->middleware('throttle:10,1')->name('my-attendance.check-in');
        Route::post('my-attendance/check-out', [$self, 'checkOut'])->middleware('throttle:10,1')->name('my-attendance.check-out');
        Route::get('my-leaves', [$self, 'leaves'])->name('my-leaves.index');
        Route::post('my-leaves', [$self, 'storeLeave'])->name('my-leaves.store');
        Route::post('my-leaves/{leave}/cancel', [$self, 'cancelLeave'])->name('my-leaves.cancel');
        Route::get('my-overtime', [$self, 'overtime'])->name('my-overtime.index');
        Route::post('my-overtime', [$self, 'storeOvertime'])->name('my-overtime.store');
        Route::post('my-overtime/{overtime}/cancel', [$self, 'cancelOvertime'])->name('my-overtime.cancel');
        Route::get('my-payslips', [$self, 'payslips'])->name('my-payslips.index');
        Route::get('my-loans', [$self, 'loans'])->name('my-loans.index');
        Route::post('my-loans', [$self, 'storeLoan'])->name('my-loans.store');
        Route::post('my-loans/{loan}/cancel', [$self, 'cancelLoan'])->name('my-loans.cancel');
        Route::get('my-payslips/{payslip}', [$self, 'showPayslip'])->name('my-payslips.show');
        Route::get('hr-files/attendance/{attendance}/{kind}', [$self, 'attendancePhoto'])->whereIn('kind', ['in', 'out'])->name('hr.files.attendance');
        Route::get('hr-files/leave/{leave}', [$self, 'leaveAttachment'])->name('hr.files.leave');
    });

    // Pengelolaan HR: role HR & administrator
    Route::middleware('role:administrator,hr')->prefix('hr')->name('hr.')->group(function () {
        $emp = \App\Http\Controllers\Hr\EmployeeController::class;
        Route::get('employees', [$emp, 'index'])->name('employees.index');
        Route::get('employees/{user}', [$emp, 'edit'])->name('employees.edit');
        Route::put('employees/{user}', [$emp, 'update'])->name('employees.update');

        $att = \App\Http\Controllers\Hr\AttendanceController::class;
        Route::get('attendance', [$att, 'index'])->name('attendance.index');
        Route::get('attendance/user/{user}', [$att, 'show'])->name('attendance.show');
        Route::post('attendance', [$att, 'save'])->name('attendance.save');

        $apr = \App\Http\Controllers\Hr\ApprovalController::class;
        Route::get('approvals', [$apr, 'index'])->name('approvals.index');
        Route::post('leaves/{leave}/approve', [$apr, 'approveLeave'])->name('leaves.approve');
        Route::post('leaves/{leave}/reject', [$apr, 'rejectLeave'])->name('leaves.reject');
        Route::post('leaves/{leave}/cancel', [$apr, 'cancelLeave'])->name('leaves.cancel');
        Route::post('overtime/{overtime}/approve', [$apr, 'approveOvertime'])->name('overtime.approve');
        Route::post('overtime/{overtime}/reject', [$apr, 'rejectOvertime'])->name('overtime.reject');
        Route::post('overtime/{overtime}/cancel', [$apr, 'cancelOvertime'])->name('overtime.cancel');

        $pay = \App\Http\Controllers\Hr\PayrollController::class;
        Route::get('payroll', [$pay, 'index'])->name('payroll.index');
        Route::post('payroll', [$pay, 'store'])->name('payroll.store');
        Route::get('payroll/{run}', [$pay, 'show'])->name('payroll.show');
        Route::get('payroll/{run}/export', [$pay, 'export'])->name('payroll.export');
        Route::post('payroll/{run}/regenerate', [$pay, 'regenerate'])->name('payroll.regenerate');
        Route::delete('payroll/{run}', [$pay, 'destroy'])->name('payroll.destroy');
        Route::get('payslips/{payslip}', [$pay, 'slip'])->name('payroll.slip');
        Route::post('payslips/{payslip}/items', [$pay, 'addItem'])->name('payroll.items.store');
        Route::delete('payslips/{payslip}/items/{item}', [$pay, 'removeItem'])->name('payroll.items.destroy');
        // Menyetujui (menjurnal) & membayar gaji: bawaan hanya administrator; bisa diberikan ke HR di Hak Akses per Role
        Route::middleware('role:administrator')->group(function () use ($pay) {
            Route::post('payroll/{run}/approve', [$pay, 'approve'])->name('payroll.approve');
            Route::post('payroll/{run}/reopen', [$pay, 'reopen'])->name('payroll.reopen');
            Route::post('payroll/{run}/pay', [$pay, 'pay'])->name('payroll.pay');
        });

        $loan = \App\Http\Controllers\Hr\LoanController::class;
        Route::get('loans', [$loan, 'index'])->name('loans.index');
        Route::post('loans', [$loan, 'store'])->name('loans.store');
        Route::get('loans/{loan}', [$loan, 'show'])->name('loans.show');
        Route::post('loans/{loan}/approve', [$loan, 'approve'])->name('loans.approve');
        Route::post('loans/{loan}/reject', [$loan, 'reject'])->name('loans.reject');
        Route::post('loans/{loan}/cancel', [$loan, 'cancel'])->name('loans.cancel');
        Route::post('loans/{loan}/terms', [$loan, 'terms'])->name('loans.terms');
        // Uang keluar/masuk (pencairan & pembayaran tunai): bawaan administrator, bisa diberikan ke HR di Hak Akses per Role
        Route::middleware('role:administrator')->group(function () use ($loan) {
            Route::post('loans/{loan}/disburse', [$loan, 'disburse'])->name('loans.disburse');
            Route::post('loans/{loan}/payments', [$loan, 'payment'])->name('loans.payments.store');
        });

        $set = \App\Http\Controllers\Hr\SettingsController::class;
        Route::get('settings', [$set, 'index'])->name('settings');
        Route::put('settings', [$set, 'update'])->name('settings.update');
        Route::post('settings/schedules', [$set, 'saveSchedule'])->name('settings.schedules.store');
        Route::put('settings/schedules/{schedule}', [$set, 'saveSchedule'])->name('settings.schedules.update');
        Route::delete('settings/schedules/{schedule}', [$set, 'deleteSchedule'])->name('settings.schedules.destroy');
        Route::post('settings/offices', [$set, 'saveOffice'])->name('settings.offices.store');
        Route::put('settings/offices/{office}', [$set, 'saveOffice'])->name('settings.offices.update');
        Route::delete('settings/offices/{office}', [$set, 'deleteOffice'])->name('settings.offices.destroy');
        Route::post('settings/leave-types', [$set, 'saveLeaveType'])->name('settings.leave-types.store');
        Route::put('settings/leave-types/{leaveType}', [$set, 'saveLeaveType'])->name('settings.leave-types.update');
        Route::post('settings/components', [$set, 'saveComponent'])->name('settings.components.store');
        Route::put('settings/components/{component}', [$set, 'saveComponent'])->name('settings.components.update');
        Route::post('settings/holidays', [$set, 'saveHoliday'])->name('settings.holidays.store');
        Route::delete('settings/holidays/{holiday}', [$set, 'deleteHoliday'])->name('settings.holidays.destroy');
    });

    // System Backup & Restore (Administrator Only)
    Route::middleware('role:administrator')->prefix('backup')->name('backup.')->group(function () {
        Route::get('/', [\App\Http\Controllers\BackupController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\BackupController::class, 'store'])->name('store');
        Route::get('/download/{filename}', [\App\Http\Controllers\BackupController::class, 'download'])->name('download');
        Route::post('/database', [\App\Http\Controllers\BackupController::class, 'runDatabaseDump'])->name('database.run');
        Route::get('/database/{file}', [\App\Http\Controllers\BackupController::class, 'downloadDatabaseDump'])->name('database.download')->where('file', '[A-Za-z0-9_.\-]+');
        Route::delete('/{filename}', [\App\Http\Controllers\BackupController::class, 'destroy'])->name('destroy');
        Route::post('/inspect', [\App\Http\Controllers\BackupController::class, 'inspect'])->name('inspect');
        Route::post('/restore', [\App\Http\Controllers\BackupController::class, 'restore'])->name('restore');
    });
});


// PARTNER / MITRA (B2B) — di luar grup staf di atas karena grup itu tidak memuat role mitra
// (dulu akun mitra tidak bisa membuka halamannya sendiri sama sekali). URL & nama rute tetap.
Route::prefix('admin')->middleware(['auth:web', 'role:administrator,admin,mitra'])->group(function () {
    Route::get('partners', [\App\Http\Controllers\PartnerController::class, 'index'])->name('partners.index');
    Route::get('partners/create', [\App\Http\Controllers\PartnerController::class, 'create'])->name('partners.create');
    Route::post('partners', [\App\Http\Controllers\PartnerController::class, 'store'])->name('partners.store');
    Route::get('partners/withdrawals', [\App\Http\Controllers\PartnerController::class, 'withdrawals'])->name('partners.withdrawals');
    Route::post('partners/withdrawals/request', [\App\Http\Controllers\PartnerController::class, 'requestWithdrawal'])->name('partners.withdrawals.request');
    Route::post('partners/withdrawals/{withdrawal}/process', [\App\Http\Controllers\PartnerController::class, 'processWithdrawal'])->name('partners.withdrawals.process');
    Route::get('partners/{partner}', [\App\Http\Controllers\PartnerController::class, 'show'])->name('partners.show');
    Route::get('partners/{partner}/edit', [\App\Http\Controllers\PartnerController::class, 'edit'])->name('partners.edit');
    Route::put('partners/{partner}', [\App\Http\Controllers\PartnerController::class, 'update'])->name('partners.update');
});

// Profil & ganti password: semua akun staf termasuk mitra
Route::prefix('admin')->middleware(['auth:web', 'role:administrator,admin,teknisi,kasir,sales,cs,mitra'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    // Verifikasi dua langkah (TOTP) milik sendiri
    Route::post('/profile/two-factor/enable', [\App\Http\Controllers\TwoFactorController::class, 'enable'])->name('two-factor.enable');
    Route::post('/profile/two-factor/confirm', [\App\Http\Controllers\TwoFactorController::class, 'confirm'])->middleware('throttle:10,1')->name('two-factor.confirm');
    Route::post('/profile/two-factor/cancel', [\App\Http\Controllers\TwoFactorController::class, 'cancelSetup'])->name('two-factor.cancel');
    Route::post('/profile/two-factor/disable', [\App\Http\Controllers\TwoFactorController::class, 'disable'])->middleware('throttle:10,1')->name('two-factor.disable');
    Route::post('/profile/two-factor/trusted-devices/revoke', [\App\Http\Controllers\TwoFactorController::class, 'revokeTrustedDevices'])->middleware('throttle:10,1')->name('two-factor.trusted-devices.revoke');
    Route::post('/profile/two-factor/recovery', [\App\Http\Controllers\TwoFactorController::class, 'regenerateRecovery'])->middleware('throttle:10,1')->name('two-factor.recovery');
    // Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// Admin Auth Routes
Route::prefix('admin')->group(function () {
    require __DIR__.'/auth.php';
});

Route::get('/diagnostic', [\App\Http\Controllers\DiagnosticController::class, 'index'])->middleware(['auth:web', 'role:administrator']);
