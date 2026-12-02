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

    // Protected: semua route admin wajib token Sanctum milik STAF yang aktif.
    // Batasan role per kelompok disamakan dengan route web (routes/web.php).
    Route::middleware(['auth:sanctum', 'admin.role'])->group(function () {
        // Auth & Dashboard (semua staf)
        Route::post('/logout', [AdminAuthController::class, 'logout']);
        Route::get('/profile', [AdminAuthController::class, 'profile']);
        Route::get('/dashboard', [AdminDashboardController::class, 'index']);

        // Kepegawaian: absensi, cuti/izin, lembur, slip gaji (semua karyawan internal, bukan mitra);
        // persetujuan dicek per aksi dengan hak akses rute web hr.* (bawaan HR & administrator)
        Route::middleware('admin.role:administrator,admin,teknisi,kasir,sales,cs,hr,finance,supervisor,manajemen')->prefix('hr')->group(function () {
            $hr = \App\Http\Controllers\Api\v1\Admin\HrController::class;
            Route::get('/me', [$hr, 'me']);
            Route::post('/attendance/check-in', [$hr, 'checkIn'])->middleware('throttle:10,1');
            Route::post('/attendance/check-out', [$hr, 'checkOut'])->middleware('throttle:10,1');
            Route::get('/attendance', [$hr, 'attendance']);
            Route::get('/leaves', [$hr, 'leaves']);
            Route::post('/leaves', [$hr, 'storeLeave']);
            Route::post('/leaves/{leave}/cancel', [$hr, 'cancelLeave']);
            Route::get('/overtime', [$hr, 'overtime']);
            Route::post('/overtime', [$hr, 'storeOvertime']);
            Route::post('/overtime/{overtime}/cancel', [$hr, 'cancelOvertime']);
            Route::get('/payslips', [$hr, 'payslips']);
            Route::get('/payslips/{payslip}', [$hr, 'payslip']);
            Route::get('/loans', [$hr, 'loans']);
            Route::post('/loans', [$hr, 'storeLoan']);
            Route::post('/loans/{loan}/cancel', [$hr, 'cancelLoan']);
            Route::get('/approvals', [$hr, 'approvals']);
            Route::post('/approvals/loans/{loan}', [$hr, 'decideLoan']);
            Route::post('/approvals/leaves/{leave}', [$hr, 'decideLeave']);
            Route::post('/approvals/overtime/{overtime}', [$hr, 'decideOvertime']);
        });

        // Customers (Fase 3) — operasional. CS ikut (keputusan pemilik 02/12): lihat, daftar, ubah kontak, reset FUP;
        // aksi massal status tetap ditolak bagi CS & sales di controller.
        Route::middleware('admin.role:administrator,admin,teknisi,sales,cs')->group(function () {
            Route::get('/customers/form-data', [AdminCustomerController::class, 'formData']);
            Route::post('/customers/bulk-action', [AdminCustomerController::class, 'bulkAction']);
            Route::post('/customers/{id}/reset-fup', [AdminCustomerController::class, 'resetFup']);
            Route::apiResource('/customers', AdminCustomerController::class)->except(['destroy']);
        });
        // Wizard aktivasi & dismantle (aplikasi mobile teknisi) — bukan sales
        Route::middleware('admin.role:administrator,admin,teknisi')->group(function () {
            $w = \App\Http\Controllers\Api\v1\Admin\CustomerActivationController::class;
            Route::get('/customers/{id}/activation', [$w, 'activationForm'])->whereNumber('id');
            Route::post('/customers/{id}/activate', [$w, 'activate'])->whereNumber('id');
            Route::get('/customers/{id}/dismantle', [$w, 'dismantleForm'])->whereNumber('id');
            Route::post('/customers/{id}/dismantle', [$w, 'dismantle'])->whereNumber('id');
            Route::post('/customers/{id}/request-dismantle', [$w, 'requestDismantle'])->whereNumber('id');
            Route::get('/customers/{id}/installation-report', [$w, 'installationReport'])->whereNumber('id');
            Route::post('/installation-reports/{id}/sign', [$w, 'signInstallationReport'])->whereNumber('id');
        });
        Route::delete('/customers/{customer}', [AdminCustomerController::class, 'destroy'])
            ->middleware('admin.role:administrator,admin')->name('customers.destroy');

        // Packages (Fase 4) — baca: semua staf, ubah: admin
        Route::apiResource('/packages', AdminPackageController::class)->only(['index', 'show']);
        Route::apiResource('/packages', AdminPackageController::class)->only(['store', 'update', 'destroy'])
            ->middleware('admin.role:administrator,admin');

        // Invoices (Fase 5) — admin & kasir
        Route::middleware('admin.role:administrator,admin,kasir')->group(function () {
            Route::post('/invoices/bulk-mark-paid', [AdminInvoiceController::class, 'bulkMarkPaid']);
            Route::post('/invoices/bulk-delete', [AdminInvoiceController::class, 'bulkDelete']);
            Route::post('/invoices/{id}/pay', [AdminInvoiceController::class, 'pay']);
            Route::post('/invoices/{id}/whatsapp', [AdminInvoiceController::class, 'sendWhatsApp']);
            Route::apiResource('/invoices', AdminInvoiceController::class);
        });

        // Tickets (Fase 6) — CS ikut, sama dengan web
        Route::middleware('admin.role:administrator,admin,teknisi,sales,cs')->group(function () {
            Route::post('/tickets/{id}/claim', [AdminTicketController::class, 'claim']);
            Route::post('/tickets/{id}/reply', [AdminTicketController::class, 'reply']);
            Route::post('/tickets/{id}/close', [AdminTicketController::class, 'close']);
            Route::apiResource('/tickets', AdminTicketController::class);
        });

        // Online Users, NOC, Inventory (Fase 7-9) — teknis
        Route::middleware('admin.role:administrator,admin,teknisi')->group(function () {
            Route::get('/online-users', [AdminOnlineUserController::class, 'index']);
            Route::post('/online-users/{id}/kick', [AdminOnlineUserController::class, 'kick']);
            Route::post('/online-users/{id}/force-close', [AdminOnlineUserController::class, 'forceClose']);

            Route::get('/noc', [AdminNocController::class, 'index']);
            Route::get('/noc/discovery', [AdminNocController::class, 'discovery']);
            Route::get('/noc/signals', [AdminNocController::class, 'signals']);
            Route::post('/noc/olts/{id}/test-connection', [AdminNocController::class, 'testConnection']);

            Route::get('/inventory', [AdminInventoryController::class, 'index']);
            Route::post('/inventory', [AdminInventoryController::class, 'store']);
            Route::get('/inventory/{id}/serials', [AdminInventoryController::class, 'serials']);
            Route::post('/inventory/{id}/movement', [AdminInventoryController::class, 'recordMovement']);
            Route::get('/inventory/fixed-assets', [AdminInventoryController::class, 'fixedAssets']);
            Route::get('/inventory/suppliers', [AdminInventoryController::class, 'suppliers']);

            // GenieACS — perangkat pelanggan
            Route::get('/genieacs/servers', [AdminGenieAcsController::class, 'servers']);
        });

        // Finance (Fase 10) — kasir & finance boleh lihat & catat transaksi, kelola rekening/transfer: admin
        Route::middleware('admin.role:administrator,admin,kasir,finance')->group(function () {
            Route::get('/finance/accounts', [AdminFinanceController::class, 'accounts']);
            Route::get('/finance/transactions', [AdminFinanceController::class, 'transactions']);
            Route::post('/finance/transaction', [AdminFinanceController::class, 'recordTransaction']);
        });
        Route::middleware('admin.role:administrator,admin')->group(function () {
            Route::post('/finance/accounts', [AdminFinanceController::class, 'storeAccount']);
            Route::put('/finance/accounts/{id}', [AdminFinanceController::class, 'updateAccount']);
            Route::delete('/finance/accounts/{id}', [AdminFinanceController::class, 'deleteAccount']);
            Route::post('/finance/transfer', [AdminFinanceController::class, 'transfer']);

            // Accounting (Fase 11)
            Route::get('/accounting/coa', [AdminAccountingController::class, 'coa']);
            Route::get('/accounting/journals', [AdminAccountingController::class, 'journals']);
            Route::get('/accounting/profit-loss', [AdminAccountingController::class, 'profitLoss']);
            Route::get('/accounting/balance-sheet', [AdminAccountingController::class, 'balanceSheet']);
            Route::get('/accounting/cash-flow', [AdminAccountingController::class, 'cashFlow']);
            Route::get('/accounting/tax-summary', [AdminAccountingController::class, 'taxSummary']);
            Route::get('/accounting/ledger', [AdminAccountingController::class, 'ledger']);
            Route::get('/accounting/closing-periods', [AdminAccountingController::class, 'closingPeriods']);
            Route::post('/accounting/closing/process', [AdminAccountingController::class, 'processClosing']);
            Route::post('/accounting/closing/reopen', [AdminAccountingController::class, 'reopenClosing']);
            Route::post('/accounting/sync-journals', [AdminAccountingController::class, 'syncJournals']);
            Route::delete('/accounting/journals/bulk', [AdminAccountingController::class, 'bulkDestroyJournals']);
            Route::delete('/accounting/journals/{id}', [AdminAccountingController::class, 'destroyJournal']);
        });

        // GenieACS — aksi ke modem pelanggan: administrator & teknisi (sama dengan web; dulu admin juga)
        Route::middleware('admin.role:administrator,teknisi')->group(function () {
            Route::get('/genieacs/devices', [AdminGenieAcsController::class, 'devices']);
            Route::get('/genieacs/devices/{deviceId}', [AdminGenieAcsController::class, 'showDevice']);
            Route::post('/genieacs/devices/{deviceId}/reboot', [AdminGenieAcsController::class, 'rebootDevice']);
            Route::post('/genieacs/devices/{deviceId}/refresh', [AdminGenieAcsController::class, 'refreshDevice']);
            Route::post('/genieacs/devices/{deviceId}/config', [AdminGenieAcsController::class, 'updateConfig']);
            Route::post('/genieacs/devices/{deviceId}/tags', [AdminGenieAcsController::class, 'updateTags']);
        });

        // System Admin & konfigurasi server (Fase 12-13) — administrator saja
        Route::middleware('admin.role:administrator')->group(function () {
            Route::get('/admin/users', [AdminSystemAdminController::class, 'users']);
            Route::post('/admin/users', [AdminSystemAdminController::class, 'storeUser']);
            Route::post('/admin/users/{id}/toggle-status', [AdminSystemAdminController::class, 'toggleUserStatus']);
            Route::get('/admin/settings', [AdminSystemAdminController::class, 'settings']);
            Route::post('/admin/settings', [AdminSystemAdminController::class, 'updateSettings']);
            Route::get('/admin/locations', [AdminSystemAdminController::class, 'networkLocations']);

            Route::post('/genieacs/servers', [AdminGenieAcsController::class, 'storeServer']);
            Route::put('/genieacs/servers/{id}', [AdminGenieAcsController::class, 'updateServer']);
            Route::delete('/genieacs/servers/{id}', [AdminGenieAcsController::class, 'destroyServer']);
            Route::post('/genieacs/devices/{deviceId}/factory-reset', [AdminGenieAcsController::class, 'factoryResetDevice']);
        });
    });
});
