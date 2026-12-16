<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BandwidthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\IspMonitorController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RouterSettingController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Authentication (no public registration per FR-01)
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.submit');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Dashboard & live metrics API (FR-04, FR-05)
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/api/dashboard/metrics', [DashboardController::class, 'metrics'])->name('dashboard.metrics');
    Route::get('/api/dashboard/traffic-window', [DashboardController::class, 'trafficWindow'])->name('dashboard.traffic-window');

    // Connected devices & MikroTik controls (FR-06, FR-12, FR-13)
    Route::get('/devices', [DeviceController::class, 'index'])->name('devices.index');
    Route::patch('/devices/{device}', [DeviceController::class, 'update'])->name('devices.update');
    Route::post('/devices/{device}/limit', [DeviceController::class, 'limit'])->name('devices.limit');
    Route::delete('/devices/{device}/limit', [DeviceController::class, 'removeLimit'])->name('devices.limit.remove');
    Route::post('/devices/{device}/block', [DeviceController::class, 'block'])->name('devices.block');
    Route::post('/devices/{device}/unblock', [DeviceController::class, 'unblock'])->name('devices.unblock');
    Route::post('/devices/{device}/access-profile', [DeviceController::class, 'setAccessProfile'])->name('devices.access-profile');
    Route::post('/devices/{device}/resolve-duplicate', [DeviceController::class, 'resolveDuplicate'])->name('devices.resolve-duplicate');

    // Bandwidth analysis, categories & DNS bypass detection (FR-07, FR-08, FR-10)
    Route::get('/bandwidth', [BandwidthController::class, 'index'])->name('bandwidth.index');
    Route::post('/categories', [BandwidthController::class, 'storeCategory'])->name('categories.store');
    Route::patch('/categories/{serviceCategory}', [BandwidthController::class, 'updateCategory'])->name('categories.update');
    Route::delete('/categories/{serviceCategory}', [BandwidthController::class, 'destroyCategory'])->name('categories.destroy');

    // User domain activity monitoring (FR-09)
    Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');
    Route::get('/activities/device/{device}', [ActivityController::class, 'showDevice'])->name('activities.device');

    // ISP link monitoring (FR-18)
    Route::get('/isp', [IspMonitorController::class, 'index'])->name('isp.index');

    // Alerts & Telegram notifications (FR-16, FR-17)
    Route::get('/alerts', [AlertController::class, 'index'])->name('alerts.index');
    Route::patch('/alerts/rules/{alertRule}', [AlertController::class, 'updateRule'])->name('alerts.rules.update');
    Route::put('/alerts/telegram', [AlertController::class, 'updateTelegram'])->name('alerts.telegram.update');
    Route::post('/alerts/telegram/test', [AlertController::class, 'testTelegram'])->name('alerts.telegram.test');

    // Reports & export PDF/Excel (FR-19, FR-20)
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export/pdf', [ReportController::class, 'exportPdf'])->name('reports.export.pdf');
    Route::get('/reports/export/excel', [ReportController::class, 'exportExcel'])->name('reports.export.excel');

    // Immutable Audit Logs (FR-14)
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
    Route::get('/audit-logs/export', [AuditLogController::class, 'export'])->name('audit-logs.export');

    // Active router switcher (supports 'all' or specific router ID)
    Route::post('/routers/switch', [RouterSettingController::class, 'switchActive'])->name('routers.switch');

    // Router settings & multi-router management (FR-15)
    Route::get('/settings/router', [RouterSettingController::class, 'edit'])->name('settings.router');
    Route::post('/settings/router', [RouterSettingController::class, 'store'])->name('settings.router.store');
    Route::put('/settings/router', [RouterSettingController::class, 'update'])->name('settings.router.update.default');
    Route::put('/settings/router/{router}', [RouterSettingController::class, 'update'])->name('settings.router.update');
    Route::delete('/settings/router/{router}', [RouterSettingController::class, 'destroy'])->name('settings.router.destroy');
    Route::post('/settings/router/test', [RouterSettingController::class, 'testConnection'])->name('settings.router.test.default');
    Route::post('/settings/router/{router}/test', [RouterSettingController::class, 'testConnection'])->name('settings.router.test');
    Route::post('/settings/router/poll-now', [RouterSettingController::class, 'pollNow'])->name('settings.router.poll.default');
    Route::post('/settings/router/{router}/poll-now', [RouterSettingController::class, 'pollNow'])->name('settings.router.poll');

    // User & Role Management (FR-02)
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::patch('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
});
