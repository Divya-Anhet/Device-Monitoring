<?php

use App\Http\Controllers\Admin\AndroidAppController;
use App\Http\Controllers\Admin\AndroidManagementEnrollmentController;
use App\Http\Controllers\Admin\AndroidPolicyController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeviceBrowserController;
use App\Http\Controllers\Admin\DeviceCommandController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\EmmController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\ManagedAppController;
use App\Http\Controllers\Admin\PlacementMasterController;
use App\Http\Controllers\Admin\PolicyProfileController;
use App\Http\Controllers\Admin\RemoteSessionController;
use App\Http\Controllers\Admin\RemoteSupportController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ScreenSessionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('admin.dashboard')
        : redirect()->route('admin.login');
})->name('home');

// Super Admin Authentication & Dashboard Routes
Route::prefix('admin')->name('admin.')->group(function () {
    // Guest Routes
    Route::middleware('guest')->group(function () {
        Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [AuthController::class, 'login'])->name('login.submit');
        Route::get('/two-factor', [AuthController::class, 'showTwoFactor'])->name('two-factor.show');
        Route::post('/two-factor', [AuthController::class, 'verifyTwoFactor'])->middleware('throttle:10,1')->name('two-factor.verify');
    });

    // Authenticated Super Admin Routes
    Route::middleware(['auth', 'admin'])->group(function () {
        Route::get('/', fn () => redirect()->route('admin.dashboard'));
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::prefix('website-management')->name('website-management.')->controller(\App\Http\Controllers\Admin\WebsitePolicyController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/{organization}/publish', 'publish')->name('publish');
            Route::post('/{organization}/devices', 'bind')->name('bind');
            Route::post('/{organization}/assignments', 'assign')->name('assign');
            Route::get('/{organization}/compliance.csv', 'export')->name('export');
            Route::get('/{organization}/access.csv', 'exportAccess')->name('export-access');
        });
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::post('/two-factor/enable', [AuthController::class, 'enableTwoFactor'])->name('two-factor.enable');
        Route::post('/two-factor/disable', [AuthController::class, 'disableTwoFactor'])->name('two-factor.disable');

        Route::prefix('master')->name('masters.')->group(function () {
            Route::get('/zones', [PlacementMasterController::class, 'zones'])->name('zones');
            Route::post('/zones', [PlacementMasterController::class, 'storeZone'])->name('zones.store');
            Route::patch('/zones/{zone}', [PlacementMasterController::class, 'updateZone'])->name('zones.update');
            Route::delete('/zones/{zone}', [PlacementMasterController::class, 'destroyZone'])->name('zones.destroy');
            Route::get('/locations', [PlacementMasterController::class, 'locations'])->name('locations');
            Route::post('/locations', [PlacementMasterController::class, 'storeLocation'])->name('locations.store');
            Route::patch('/locations/{location}', [PlacementMasterController::class, 'updateLocation'])->name('locations.update');
            Route::delete('/locations/{location}', [PlacementMasterController::class, 'destroyLocation'])->name('locations.destroy');
        });

        // Device Management & Enrollment
        Route::get('/devices/{device}/live', [DeviceController::class, 'live'])->name('devices.live');
        Route::post('/devices/{device}/revoke', [DeviceController::class, 'revoke'])->name('devices.revoke');
        Route::post('/devices/{device}/acknowledge-uninstall', [DeviceController::class, 'acknowledgeUninstall'])->name('devices.acknowledge-uninstall');
        Route::get('/devices/{device}/android-management', [AndroidManagementEnrollmentController::class, 'show'])->name('devices.android-management');
        Route::post('/devices/{device}/android-management/authorize', [AndroidManagementEnrollmentController::class, 'authorizeDevice'])->name('devices.android-management.authorize');
        Route::post('/devices/{device}/android-management/return-to-standard', [AndroidManagementEnrollmentController::class, 'returnToStandard'])
            ->middleware('throttle:10,1,android-standard-recovery')->name('devices.android-management.return-to-standard');
        Route::post('/devices/{device}/android-management/reauthorize', [AndroidManagementEnrollmentController::class, 'reauthorize'])->name('devices.android-management.reauthorize');
        Route::post('/devices/{device}/android-management/revoke', [AndroidManagementEnrollmentController::class, 'revoke'])->name('devices.android-management.revoke');
        Route::post('/devices/{device}/android-management/ticket', [AndroidManagementEnrollmentController::class, 'issue'])
            ->middleware('throttle:10,1')->name('devices.android-management.issue');
        Route::post('/devices/{device}/reset-enrollment', [DeviceController::class, 'resetEnrollment'])->name('devices.reset-enrollment');
        Route::patch('/devices/{device}/asset-code', [DeviceController::class, 'updateAssetCode'])->name('devices.asset-code.update');
        Route::post('/devices/{device}/reassign', [DeviceController::class, 'reassign'])->name('devices.reassign');
        Route::post('/devices/{device}/commands', [DeviceCommandController::class, 'store'])->name('devices.commands.store');
        Route::post('/devices/{device}/unlock-code', [DeviceController::class, 'offlineUnlockCode'])
            ->middleware('throttle:20,1')
            ->name('devices.unlock-code');
        Route::post('/devices/{device}/screen-sessions', [ScreenSessionController::class, 'store'])->name('devices.screen-sessions.store');
        Route::post('/devices/{device}/remote-session', [RemoteSessionController::class, 'store'])->name('devices.remote-session.store');
        Route::post('/remote-session/{remoteSession}/end', [RemoteSessionController::class, 'end'])->name('remote-session.end');
        Route::get('/remote-session/{remoteSession}/status', [RemoteSessionController::class, 'status'])->name('remote-session.status');
        Route::post('/consents/{deviceConsent}/revoke', [DeviceController::class, 'revokeConsent'])->name('consents.revoke');
        Route::post('/security-alerts/{securityAlert}/acknowledge', [DeviceController::class, 'acknowledgeSecurityAlert'])->name('security-alerts.acknowledge');
        Route::get('/devices/{device}/browser', [DeviceBrowserController::class, 'show'])->name('devices.browser');
        Route::post('/devices/{device}/browser/token', [DeviceBrowserController::class, 'issueToken'])->name('devices.browser.issue-token');
        Route::delete('/devices/{device}/browser/token', [DeviceBrowserController::class, 'revokeToken'])->name('devices.browser.revoke-token');
        Route::resource('devices', DeviceController::class)->only(['index', 'create', 'store', 'show']);

        Route::get('/devices/{device}/remote-support', [RemoteSupportController::class, 'index'])->name('devices.remote-support');
        Route::patch('/devices/{device}/remote-support/peer', [RemoteSupportController::class, 'register'])->name('devices.remote-support.register');
        Route::post('/devices/{device}/remote-support', [RemoteSupportController::class, 'store'])->name('devices.remote-support.store');
        Route::post('/devices/{device}/remote-support/{session}/launch', [RemoteSupportController::class, 'launch'])->name('devices.remote-support.launch');
        Route::post('/devices/{device}/remote-support/{session}/verify', [RemoteSupportController::class, 'verify'])
            ->middleware('throttle:20,1')->name('devices.remote-support.verify');
        Route::post('/devices/{device}/remote-support/{session}/close', [RemoteSupportController::class, 'close'])->name('devices.remote-support.close');

        // Authorized Screen Viewing Sessions
        Route::get('/screen-sessions/{session}', [ScreenSessionController::class, 'show'])->name('screen-sessions.show');
        Route::get('/screen-sessions/{session}/status', [ScreenSessionController::class, 'status'])->name('screen-sessions.status');
        Route::get('/screen-sessions/{session}/frame', [ScreenSessionController::class, 'frame'])->name('screen-sessions.frame');
        Route::post('/screen-sessions/{session}/stop', [ScreenSessionController::class, 'stop'])->name('screen-sessions.stop');

        // Employee Management
        Route::patch('/employees/{employee}/toggle-status', [EmployeeController::class, 'toggleStatus'])->name('employees.toggle-status');
        Route::resource('employees', EmployeeController::class);

        // Managed App Catalog
        Route::get('/apps', [ManagedAppController::class, 'index'])->name('apps.index');
        Route::post('/apps', [ManagedAppController::class, 'store'])->name('apps.store');
        Route::delete('/apps/{managedApp}', [ManagedAppController::class, 'destroy'])->name('apps.destroy');

        Route::prefix('android-apps/{organization}')->where(['organization' => '[0-9a-fA-F-]{36}'])->group(function () {
            Route::get('/', [AndroidAppController::class, 'index'])->name('android-apps.index');
            Route::post('/', [AndroidAppController::class, 'upload'])->middleware('throttle:android-apk-upload')->name('android-apps.upload');
            Route::post('/devices/{device}/inventory-refresh', [AndroidAppController::class, 'refreshInventory'])
                ->whereNumber('device')->middleware('throttle:20,1')->name('android-apps.inventory.refresh');
            Route::post('/analyze', [AndroidAppController::class, 'analyzeApk'])->middleware('throttle:android-apk-upload')->name('android-apps.analyze');
            Route::post('/signers', [AndroidAppController::class, 'decideSigner'])->name('android-apps.signers.decide');
            Route::post('{app}/commands', [AndroidAppController::class, 'dispatch'])->whereNumber('app')->name('android-apps.dispatch');
        });
        Route::get('android-policy/organizations', [AndroidPolicyController::class, 'organizations']);
        Route::prefix('android-policy/{organization}')->where(['organization' => '[0-9a-fA-F-]{36}'])->group(function () {
            Route::get('/', [AndroidPolicyController::class, 'index']);
            Route::get('policies/{policy}/versions', [AndroidPolicyController::class, 'versions'])->whereNumber('policy');
            Route::post('policies', [AndroidPolicyController::class, 'store']);
            Route::put('policies/{policy}', [AndroidPolicyController::class, 'update'])->whereNumber('policy');
            Route::post('policies/{policy}/rollback', [AndroidPolicyController::class, 'rollback'])->whereNumber('policy');
            Route::post('groups', [AndroidPolicyController::class, 'storeGroup']);
            Route::put('groups/{group}/assignment', [AndroidPolicyController::class, 'assignGroup'])->whereNumber('group');
            Route::put('devices/{device}/assignment', [AndroidPolicyController::class, 'assignDevice'])->whereNumber('device');
            Route::post('experience', [AndroidPolicyController::class, 'saveExperience']);
            Route::post('devices/{device}/kiosk-deactivate', [AndroidPolicyController::class, 'deactivateKiosk'])->whereNumber('device');
            Route::post('devices/{device}/kiosk-recovery', [AndroidPolicyController::class, 'issueKioskRecovery'])->whereNumber('device');
            Route::post('devices/{device}/retry', [AndroidPolicyController::class, 'retry'])->whereNumber('device');
            Route::get('compliance', [AndroidPolicyController::class, 'compliance']);
        });

        // Policy Profiles
        Route::get('/policies', [PolicyProfileController::class, 'index'])->name('policies.index');
        Route::post('/policies', [PolicyProfileController::class, 'store'])->name('policies.store');
        Route::patch('/policies/{policyProfile}', [PolicyProfileController::class, 'update'])->name('policies.update');
        Route::post('/policies/{policyProfile}/assign', [PolicyProfileController::class, 'assign'])->name('policies.assign');
        Route::delete('/policies/{policyProfile}', [PolicyProfileController::class, 'destroy'])->name('policies.destroy');

        // Reports
        Route::prefix('reports')->name('reports.')->group(function () {
            Route::get('/login-logout', [ReportController::class, 'loginLogout'])->name('login-logout');
            Route::get('/app-usage', [ReportController::class, 'appUsage'])->name('app-usage');
            Route::get('/online-offline', [ReportController::class, 'onlineOffline'])->name('online-offline');
            Route::get('/command-history', [ReportController::class, 'commandHistory'])->name('command-history');
            Route::get('/screen-sessions', [ReportController::class, 'screenSessions'])->name('screen-sessions');
            Route::get('/remote-sessions', [ReportController::class, 'remoteSessions'])->name('remote-sessions');
            Route::get('/consents', [ReportController::class, 'consents'])->name('consents');
            Route::get('/tamper-alerts', [ReportController::class, 'tamperAlerts'])->name('tamper-alerts');
            Route::get('/device-activity', [ReportController::class, 'deviceActivity'])->name('device-activity');
            Route::get('/employee-activity', [ReportController::class, 'employeeActivity'])->name('employee-activity');
            Route::get('/screen-time', [ReportController::class, 'screenTime'])->name('screen-time');
            Route::get('/android-compliance', [ReportController::class, 'androidCompliance'])->name('android-compliance');
            Route::get('/android-kiosk-audit', [ReportController::class, 'androidKioskAudit'])->name('android-kiosk-audit');
        });

        // Audit Logs
        Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

        // Android EMM (Fully Managed / Device Owner via third-party EMM provider)
        Route::prefix('emm')->name('emm.')->group(function () {
            Route::get('/', [EmmController::class, 'index'])->name('index');
            Route::post('/devices/sync', [EmmController::class, 'syncDevices'])->name('devices.sync');
            Route::get('/devices/{emmDevice}', [EmmController::class, 'showDevice'])->name('devices.show');
            Route::post('/devices/{emmDevice}/sync-compliance', [EmmController::class, 'syncCompliance'])->name('devices.sync-compliance');
            Route::patch('/devices/{emmDevice}/link', [EmmController::class, 'linkDevice'])->name('devices.link');
            Route::post('/devices/{emmDevice}/commands', [EmmController::class, 'issueCommand'])->name('devices.commands');
            Route::post('/policies', [EmmController::class, 'storePolicy'])->name('policies.store');
            Route::patch('/policies/{emmPolicy}', [EmmController::class, 'updatePolicy'])->name('policies.update');
            Route::post('/policies/{emmPolicy}/assign', [EmmController::class, 'assignPolicy'])->name('policies.assign');
        });
    });
});

// Generic login alias route for standard Laravel compatibility
Route::redirect('/login', '/admin/login')->name('login');
