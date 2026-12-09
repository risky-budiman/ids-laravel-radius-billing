<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\v1\Customer\AuthController;
use App\Http\Controllers\Api\v1\Customer\InvoiceController;
use App\Http\Controllers\Api\v1\Customer\TicketController;
use App\Http\Controllers\Api\v1\Customer\BoosterController;
use App\Http\Controllers\Api\v1\Customer\WifiController;

// Admin API Controllers
use App\Http\Controllers\Api\v1\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Api\v1\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Api\v1\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Api\v1\Admin\PackageController as AdminPackageController;
use App\Http\Controllers\Api\v1\Admin\InvoiceController as AdminInvoiceController;
use App\Http\Controllers\Api\v1\Admin\TicketController as AdminTicketController;
use App\Http\Controllers\Api\v1\Admin\OnlineUserController as AdminOnlineUserController;
use App\Http\Controllers\Api\v1\Admin\NocController as AdminNocController;
use App\Http\Controllers\Api\v1\Admin\InventoryController as AdminInventoryController;
use App\Http\Controllers\Api\v1\Admin\FinanceController as AdminFinanceController;
use App\Http\Controllers\Api\v1\Admin\AccountingController as AdminAccountingController;
use App\Http\Controllers\Api\v1\Admin\SystemAdminController as AdminSystemAdminController;
use App\Http\Controllers\Api\v1\Admin\GenieAcsController as AdminGenieAcsController;

// Customer Mobile API Routes
Route::prefix('v1/customer')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    // Protected Routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/profile', [AuthController::class, 'profile']);
        Route::post('/save-push-token', [AuthController::class, 'savePushToken']);

        // Invoices
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
        Route::post('/invoices/{id}/pay', [InvoiceController::class, 'pay']);

        // Tickets
        Route::get('/tickets', [TicketController::class, 'index']);
        Route::post('/tickets', [TicketController::class, 'store']);
        Route::get('/tickets/{id}', [TicketController::class, 'show']);
        Route::post('/tickets/{id}/reply', [TicketController::class, 'reply']);
        Route::post('/tickets/{id}/close', [TicketController::class, 'close']);

        // Boosters
        Route::get('/boosters', [BoosterController::class, 'index']);
        Route::get('/boosters/{id}', [BoosterController::class, 'show']);
        Route::post('/boosters/{id}/buy', [BoosterController::class, 'buy']);

        // Wifi Management
        Route::get('/wifi/settings', [WifiController::class, 'getSettings']);
        Route::post('/wifi/settings', [WifiController::class, 'updateSettings']);
        Route::get('/wifi/device-status', [WifiController::class, 'getDeviceStatus']);
    });
});

// ============================================================
// Admin Portal API Routes
// ============================================================
Route::prefix('v1/admin')->name('api.admin.')->group(function () {
    // Public: Login
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:10,1');

    // Protected: semua route admin wajib token Sanctum milik STAF yang aktif (admin.role), lalu hak akses tiap
    // endpoint = hak akses halaman web yang setara (admin.can:<nama rute web>, lewat RouteAccess). Dengan begitu
    // aplikasi staf mengikuti aturan web: role, hak role baru (finance, supervisor, manajemen lihat saja),
    // "juga sales", dan pengecualian di "Hak Akses per Role".
    Route::middleware(['auth:sanctum', 'admin.role'])->group(function () {
        // Auth & Dashboard (semua staf; dashboard aplikasi juga dipakai mitra)
        Route::post('/logout', [AdminAuthController::class, 'logout']);
        Route::get('/profile', [AdminAuthController::class, 'profile']);
        Route::get('/dashboard', [AdminDashboardController::class, 'index']);

        // Kepegawaian milik sendiri (absensi, cuti, lembur, slip, pinjaman) + persetujuan HR.
        // Persetujuan dicek lagi per aksi di HrController dengan hak rute web hr.*.
        Route::prefix('hr')->group(function () {
            $hr = \App\Http\Controllers\Api\v1\Admin\HrController::class;
            Route::get('/me', [$hr, 'me'])->middleware('admin.can:my-attendance.index');
            Route::post('/attendance/check-in', [$hr, 'checkIn'])->middleware(['admin.can:my-attendance.check-in', 'throttle:10,1']);
            Route::post('/attendance/check-out', [$hr, 'checkOut'])->middleware(['admin.can:my-attendance.check-out', 'throttle:10,1']);
            Route::get('/attendance', [$hr, 'attendance'])->middleware('admin.can:my-attendance.index');
            Route::get('/leaves', [$hr, 'leaves'])->middleware('admin.can:my-leaves.index');
            Route::post('/leaves', [$hr, 'storeLeave'])->middleware('admin.can:my-leaves.store');
            Route::post('/leaves/{leave}/cancel', [$hr, 'cancelLeave'])->middleware('admin.can:my-leaves.cancel');
            Route::get('/overtime', [$hr, 'overtime'])->middleware('admin.can:my-overtime.index');
            Route::post('/overtime', [$hr, 'storeOvertime'])->middleware('admin.can:my-overtime.store');
            Route::post('/overtime/{overtime}/cancel', [$hr, 'cancelOvertime'])->middleware('admin.can:my-overtime.cancel');
            Route::get('/payslips', [$hr, 'payslips'])->middleware('admin.can:my-payslips.index');
            Route::get('/payslips/{payslip}', [$hr, 'payslip'])->middleware('admin.can:my-payslips.show');
            Route::get('/loans', [$hr, 'loans'])->middleware('admin.can:my-loans.index');
            Route::post('/loans', [$hr, 'storeLoan'])->middleware('admin.can:my-loans.store');
            Route::post('/loans/{loan}/cancel', [$hr, 'cancelLoan'])->middleware('admin.can:my-loans.cancel');
            Route::get('/approvals', [$hr, 'approvals'])->middleware('admin.can:my-attendance.index');
            Route::post('/approvals/loans/{loan}', [$hr, 'decideLoan'])->middleware('admin.can:hr.loans.index');
            Route::post('/approvals/leaves/{leave}', [$hr, 'decideLeave'])->middleware('admin.can:hr.approvals.index');
            Route::post('/approvals/overtime/{overtime}', [$hr, 'decideOvertime'])->middleware('admin.can:hr.approvals.index');
        });

        // Pelanggan (aksi massal status tetap ditolak bagi CS & sales di controller)
        $c = AdminCustomerController::class;
        Route::get('/customers/form-data', [$c, 'formData'])->middleware('admin.can:customers.create');
        Route::post('/customers/bulk-action', [$c, 'bulkAction'])->middleware('admin.can:customers.bulk-action');
        Route::post('/customers/{id}/reset-fup', [$c, 'resetFup'])->middleware('admin.can:customers.reset-fup');
        Route::get('/customers', [$c, 'index'])->middleware('admin.can:customers.index')->name('customers.index');
        Route::post('/customers', [$c, 'store'])->middleware('admin.can:customers.store')->name('customers.store');
        Route::get('/customers/{customer}', [$c, 'show'])->middleware('admin.can:customers.show')->name('customers.show');
        Route::match(['put', 'patch'], '/customers/{customer}', [$c, 'update'])->middleware('admin.can:customers.update')->name('customers.update');
        Route::delete('/customers/{customer}', [$c, 'destroy'])->middleware('admin.can:customers.destroy')->name('customers.destroy');

        // Wizard aktivasi, BA & dismantle (aplikasi teknisi)
        $w = \App\Http\Controllers\Api\v1\Admin\CustomerActivationController::class;
        Route::get('/customers/{id}/activation', [$w, 'activationForm'])->whereNumber('id')->middleware('admin.can:customers.activate');
        Route::post('/customers/{id}/activate', [$w, 'activate'])->whereNumber('id')->middleware('admin.can:customers.activate.store');
        Route::get('/customers/{id}/dismantle', [$w, 'dismantleForm'])->whereNumber('id')->middleware('admin.can:customers.dismantle');
        Route::post('/customers/{id}/dismantle', [$w, 'dismantle'])->whereNumber('id')->middleware('admin.can:customers.dismantle.store');
        Route::post('/customers/{id}/request-dismantle', [$w, 'requestDismantle'])->whereNumber('id')->middleware('admin.can:customers.request-dismantle');
        Route::get('/customers/{id}/installation-report', [$w, 'installationReport'])->whereNumber('id')->middleware('admin.can:installation-reports.show');
        Route::post('/installation-reports/{id}/sign', [$w, 'signInstallationReport'])->whereNumber('id')->middleware('admin.can:installation-reports.sign');

        // Paket
        $p = AdminPackageController::class;
        Route::get('/packages', [$p, 'index'])->middleware('admin.can:packages.index')->name('packages.index');
        Route::get('/packages/{package}', [$p, 'show'])->middleware('admin.can:packages.show')->name('packages.show');
        Route::post('/packages', [$p, 'store'])->middleware('admin.can:packages.store')->name('packages.store');
        Route::match(['put', 'patch'], '/packages/{package}', [$p, 'update'])->middleware('admin.can:packages.update')->name('packages.update');
        Route::delete('/packages/{package}', [$p, 'destroy'])->middleware('admin.can:packages.destroy')->name('packages.destroy');

        // Tagihan
        $i = AdminInvoiceController::class;
        Route::post('/invoices/bulk-mark-paid', [$i, 'bulkMarkPaid'])->middleware('admin.can:invoices.bulk-mark-paid');
        Route::post('/invoices/bulk-delete', [$i, 'bulkDelete'])->middleware('admin.can:invoices.bulk-delete');
        Route::post('/invoices/{id}/pay', [$i, 'pay'])->middleware('admin.can:invoices.pay');
        Route::post('/invoices/{id}/whatsapp', [$i, 'sendWhatsApp'])->middleware('admin.can:invoices.whatsapp');
        Route::get('/invoices', [$i, 'index'])->middleware('admin.can:invoices.index')->name('invoices.index');
        Route::post('/invoices', [$i, 'store'])->middleware('admin.can:invoices.store')->name('invoices.store');
        Route::get('/invoices/{invoice}', [$i, 'show'])->middleware('admin.can:invoices.show')->name('invoices.show');
        Route::match(['put', 'patch'], '/invoices/{invoice}', [$i, 'update'])->middleware('admin.can:invoices.update')->name('invoices.update');
        Route::delete('/invoices/{invoice}', [$i, 'destroy'])->middleware('admin.can:invoices.destroy')->name('invoices.destroy');

        // Tiket
        $t = AdminTicketController::class;
        Route::post('/tickets/{id}/claim', [$t, 'claim'])->middleware('admin.can:tickets.claim');
        Route::post('/tickets/{id}/reply', [$t, 'reply'])->middleware('admin.can:tickets.reply');
        Route::post('/tickets/{id}/close', [$t, 'close'])->middleware('admin.can:tickets.update');
        Route::get('/tickets', [$t, 'index'])->middleware('admin.can:tickets.index')->name('tickets.index');
        Route::post('/tickets', [$t, 'store'])->middleware('admin.can:tickets.store')->name('tickets.store');
        Route::get('/tickets/{ticket}', [$t, 'show'])->middleware('admin.can:tickets.show')->name('tickets.show');
        Route::match(['put', 'patch'], '/tickets/{ticket}', [$t, 'update'])->middleware('admin.can:tickets.update')->name('tickets.update');
        Route::delete('/tickets/{ticket}', [$t, 'destroy'])->middleware('admin.can:tickets.destroy')->name('tickets.destroy');

        // Online users
        Route::get('/online-users', [AdminOnlineUserController::class, 'index'])->middleware('admin.can:online-users.index');
        Route::post('/online-users/{id}/kick', [AdminOnlineUserController::class, 'kick'])->middleware('admin.can:online-users.kick');
        Route::post('/online-users/{id}/force-close', [AdminOnlineUserController::class, 'forceClose'])->middleware('admin.can:online-users.force-close');

        // NOC & OLT
        Route::get('/noc', [AdminNocController::class, 'index'])->middleware('admin.can:noc.index');
        Route::get('/noc/discovery', [AdminNocController::class, 'discovery'])->middleware('admin.can:noc.discovery');
        Route::get('/noc/signals', [AdminNocController::class, 'signals'])->middleware('admin.can:noc.signals');
        Route::post('/noc/olts/{id}/test-connection', [AdminNocController::class, 'testConnection'])->middleware('admin.can:olts.test-connection');

        // Kelola OLT & ONU: aksi tulis memakai controller web yang sama (membalas JSON), hak akses = halaman web setara
        $oltApi = \App\Http\Controllers\Api\v1\Admin\OltManageController::class;
        $oltWeb = \App\Http\Controllers\OltController::class;
        $nocWeb = \App\Http\Controllers\NocController::class;
        Route::get('/olts', [$oltApi, 'index'])->middleware('admin.can:olts.index');
        Route::post('/olts', [$oltWeb, 'store'])->middleware('admin.can:olts.store');
        Route::get('/olts/{olt}', [$oltApi, 'show'])->whereNumber('olt')->middleware('admin.can:olts.show');
        Route::put('/olts/{olt}', [$oltWeb, 'update'])->whereNumber('olt')->middleware('admin.can:olts.update');
        Route::delete('/olts/{olt}', [$oltWeb, 'destroy'])->whereNumber('olt')->middleware('admin.can:olts.destroy');
        Route::post('/olts/{olt}/sync-all-ports', [$oltWeb, 'syncAllPorts'])->whereNumber('olt')->middleware('admin.can:olts.sync-all-ports');
        Route::get('/olts/{olt}/ports/{port}/onus', [$oltWeb, 'getPortData'])->whereNumber(['olt', 'port'])->middleware('admin.can:olts.get-port-data');
        Route::get('/olts/{olt}/ports/{port}/pending', [$oltWeb, 'pendingOnus'])->whereNumber(['olt', 'port'])->middleware('admin.can:olts.onus.pending');
        Route::post('/olts/{olt}/ports/{port}/allow', [$oltWeb, 'allowOnu'])->whereNumber(['olt', 'port'])->middleware('admin.can:olts.onus.allow');
        Route::post('/olts/{olt}/ports/{port}/reboot', [$oltWeb, 'rebootOnu'])->whereNumber(['olt', 'port'])->middleware('admin.can:olts.onus.reboot');
        Route::get('/olts/{olt}/onus/search', [$oltApi, 'searchOnus'])->whereNumber('olt')->middleware('admin.can:olts.get-port-data');
        Route::post('/olts/{olt}/ports/{port}/info', [$oltWeb, 'updateOnuInfo'])->whereNumber(['olt', 'port'])->middleware('admin.can:olts.onus.info');
        Route::post('/olts/{olt}/ports/{port}/delete', [$oltWeb, 'deleteOnu'])->whereNumber(['olt', 'port'])->middleware('admin.can:olts.onus.delete');
        Route::get('/noc/linking', [$oltApi, 'linking'])->middleware('admin.can:noc.linking');
        Route::post('/noc/link', [$nocWeb, 'link'])->middleware('admin.can:noc.link');
        Route::post('/noc/link-suggested', [$nocWeb, 'linkSuggested'])->middleware('admin.can:noc.link-suggested');
        Route::post('/noc/unlink/{customer}', [$nocWeb, 'unlink'])->whereNumber('customer')->middleware('admin.can:noc.unlink');

        // Gudang
        Route::get('/inventory', [AdminInventoryController::class, 'index'])->middleware('admin.can:inventory.index');
        Route::post('/inventory', [AdminInventoryController::class, 'store'])->middleware('admin.can:inventory.store');
        Route::get('/inventory/fixed-assets', [AdminInventoryController::class, 'fixedAssets'])->middleware('admin.can:fixed-assets.index');
        Route::get('/inventory/suppliers', [AdminInventoryController::class, 'suppliers'])->middleware('admin.can:suppliers.index');
        Route::get('/inventory/{id}/serials', [AdminInventoryController::class, 'serials'])->middleware('admin.can:inventory.show');
        Route::post('/inventory/{id}/movement', [AdminInventoryController::class, 'recordMovement'])->middleware('admin.can:inventory.stock-in.store');

        // Kas & Bank (non-administrator hanya melihat rekening miliknya, di controller)
        $f = AdminFinanceController::class;
        Route::get('/finance/accounts', [$f, 'accounts'])->middleware('admin.can:bank-accounts.index');
        Route::get('/finance/transactions', [$f, 'transactions'])->middleware('admin.can:bank-statement.index');
        Route::post('/finance/transaction', [$f, 'recordTransaction'])->middleware('admin.can:bank-transactions.process-income');
        Route::post('/finance/accounts', [$f, 'storeAccount'])->middleware('admin.can:bank-accounts.store');
        Route::put('/finance/accounts/{id}', [$f, 'updateAccount'])->middleware('admin.can:bank-accounts.update');
        Route::delete('/finance/accounts/{id}', [$f, 'deleteAccount'])->middleware('admin.can:bank-accounts.destroy');
        Route::post('/finance/transfer', [$f, 'transfer'])->middleware('admin.can:bank-transactions.process-transfer');

        // Akuntansi
        $a = AdminAccountingController::class;
        Route::get('/accounting/coa', [$a, 'coa'])->middleware('admin.can:accounting.coa.index');
        Route::get('/accounting/journals', [$a, 'journals'])->middleware('admin.can:accounting.journals.index');
        Route::get('/accounting/profit-loss', [$a, 'profitLoss'])->middleware('admin.can:accounting.reports.profit-loss');
        Route::get('/accounting/balance-sheet', [$a, 'balanceSheet'])->middleware('admin.can:accounting.reports.balance-sheet');
        Route::get('/accounting/cash-flow', [$a, 'cashFlow'])->middleware('admin.can:accounting.reports.cash-flow');
        Route::get('/accounting/tax-summary', [$a, 'taxSummary'])->middleware('admin.can:accounting.reports.tax-summary');
        Route::get('/accounting/ledger', [$a, 'ledger'])->middleware('admin.can:accounting.reports.ledger');
        Route::get('/accounting/closing-periods', [$a, 'closingPeriods'])->middleware('admin.can:accounting.closing.index');
        Route::post('/accounting/closing/process', [$a, 'processClosing'])->middleware('admin.can:accounting.closing.process');
        Route::post('/accounting/closing/reopen', [$a, 'reopenClosing'])->middleware('admin.can:accounting.closing.reopen');
        Route::post('/accounting/sync-journals', [$a, 'syncJournals'])->middleware('admin.can:accounting.closing.sync-journals');
        Route::delete('/accounting/journals/bulk', [$a, 'bulkDestroyJournals'])->middleware('admin.can:accounting.journals.bulk-destroy');
        Route::delete('/accounting/journals/{id}', [$a, 'destroyJournal'])->middleware('admin.can:accounting.journals.destroy');

        // GenieACS — perangkat pelanggan (daftar server ACS dibutuhkan untuk memilih server perangkat)
        $g = AdminGenieAcsController::class;
        Route::get('/genieacs/servers', [$g, 'servers'])->middleware('admin.can:acs-servers.devices');
        Route::get('/genieacs/devices', [$g, 'devices'])->middleware('admin.can:acs-servers.devices');
        Route::get('/genieacs/devices/{deviceId}', [$g, 'showDevice'])->middleware('admin.can:acs-servers.show-device');
        Route::post('/genieacs/devices/{deviceId}/reboot', [$g, 'rebootDevice'])->middleware('admin.can:acs-servers.reboot');
        Route::post('/genieacs/devices/{deviceId}/refresh', [$g, 'refreshDevice'])->middleware('admin.can:acs-servers.refresh-device');
        Route::post('/genieacs/devices/{deviceId}/config', [$g, 'updateConfig'])->middleware('admin.can:acs-servers.update-config');
        Route::post('/genieacs/devices/{deviceId}/tags', [$g, 'updateTags'])->middleware('admin.can:acs-servers.update-tags');

        // Staf, pengaturan & server ACS — khusus administrator (rute web terkunci)
        $s = AdminSystemAdminController::class;
        Route::get('/admin/users', [$s, 'users'])->middleware('admin.can:users.index');
        Route::post('/admin/users', [$s, 'storeUser'])->middleware('admin.can:users.store');
        Route::post('/admin/users/{id}/toggle-status', [$s, 'toggleUserStatus'])->middleware('admin.can:users.toggle-status');
        Route::put('/admin/users/{id}', [$s, 'updateUser'])->whereNumber('id')->middleware('admin.can:users.update');
        Route::delete('/admin/users/{id}', [$s, 'destroyUser'])->whereNumber('id')->middleware('admin.can:users.destroy');
        Route::post('/admin/users/{id}/reset-sessions', [$s, 'resetUserSessions'])->whereNumber('id')->middleware('admin.can:users.reset-sessions');
        Route::get('/admin/settings', [$s, 'settings'])->middleware('admin.can:settings.company');
        Route::post('/admin/settings', [$s, 'updateSettings'])->middleware('admin.can:settings.company.update');
        Route::get('/admin/locations', [$s, 'networkLocations'])->middleware('admin.can:users.index');
        Route::post('/genieacs/servers', [$g, 'storeServer'])->middleware('admin.can:acs-servers.store');
        Route::put('/genieacs/servers/{id}', [$g, 'updateServer'])->middleware('admin.can:acs-servers.update');
        Route::delete('/genieacs/servers/{id}', [$g, 'destroyServer'])->middleware('admin.can:acs-servers.destroy');
        Route::post('/genieacs/devices/{deviceId}/factory-reset', [$g, 'factoryResetDevice'])->middleware('admin.can:acs-servers.destroy');
    });
});
