<?php

use App\Http\Controllers\Admin\RemoteSessionController;
use App\Http\Controllers\Api\AndroidAppController;
use App\Http\Controllers\Api\AndroidManagementEnrollmentController;
use App\Http\Controllers\Api\AndroidPolicyController;
use App\Http\Controllers\Api\BrowserActivityController;
use App\Http\Controllers\Api\DeviceEnrollmentController;
use App\Http\Controllers\Api\DeviceRemoteSupportController;
use App\Http\Controllers\Api\DeviceScreenSessionController;
use App\Http\Middleware\AuthenticateDeviceToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Device API Routes
|--------------------------------------------------------------------------
| Endpoints utilized by Windows monitoring agents for secure
| enrollment, device heartbeat telemetry, activity reporting, and commands.
*/

// Public Device Enrollment Handshake
Route::prefix('v1/devices')->group(function () {
    Route::post('/enroll', [DeviceEnrollmentController::class, 'enroll'])
        ->middleware('throttle:30,1')
        ->name('api.v1.devices.enroll');

    Route::post('/android-management/prepare', [AndroidManagementEnrollmentController::class, 'prepare'])
        ->middleware('throttle:30,1');

    Route::post('/{uid}/browser-activity', [BrowserActivityController::class, 'store'])
        ->where('uid', 'DEV-[A-Z0-9]{8}')
        ->middleware('throttle:120,1')
        ->name('api.v1.devices.browser-activity');

    Route::post('/screen-sessions/{session}/frame', [DeviceScreenSessionController::class, 'frame'])
        ->middleware([AuthenticateDeviceToken::class, 'throttle:screen-frames'])
        ->name('api.v1.devices.screen-sessions.frame');

    // Authenticated Device Agent Telemetry & Activity Routes (120 req / min throttle)
    Route::middleware([AuthenticateDeviceToken::class, 'throttle:120,1'])->group(function () {
        Route::post('/android-apps/sync', [AndroidAppController::class, 'sync']);
        Route::post('/website-policy/sync', [\App\Http\Controllers\Api\WebsitePolicyController::class, 'sync']);
        Route::get('/android-apps/{command}/download', [AndroidAppController::class, 'download'])->whereNumber('command');
        Route::post('/android-apps/{command}/result', [AndroidAppController::class, 'result'])->whereNumber('command');
        Route::post('/android-policy/kiosk-exit', [AndroidPolicyController::class, 'kioskExit']);
        Route::post('/android-policy/sync', [AndroidPolicyController::class, 'sync']);
        Route::post('/android-policy/commands/{command}/result', [AndroidPolicyController::class, 'result'])->whereNumber('command');
        Route::get('/status', [DeviceEnrollmentController::class, 'status'])->name('api.v1.devices.status');
        Route::post('/heartbeat', [DeviceEnrollmentController::class, 'heartbeat'])->name('api.v1.devices.heartbeat');
        Route::post('/applications', [DeviceEnrollmentController::class, 'syncApplications'])->name('api.v1.devices.applications');
        Route::post('/activities', [DeviceEnrollmentController::class, 'activities'])->name('api.v1.devices.activities');
        Route::post('/uninstall', [DeviceEnrollmentController::class, 'uninstall'])->name('api.v1.devices.uninstall');
        Route::post('/commands/{command}/result', [DeviceEnrollmentController::class, 'updateCommandResult'])->name('api.v1.devices.commands.result');
        Route::post('/offline-unlock-event', [DeviceEnrollmentController::class, 'offlineUnlockEvent'])->name('api.v1.devices.offline-unlock-event');
        Route::post('/policy-status', [DeviceEnrollmentController::class, 'reportPolicyStatus'])->name('api.v1.devices.policy-status');
        Route::post('/location', [DeviceEnrollmentController::class, 'reportLocation'])->name('api.v1.devices.location');
        Route::post('/remote-support/{session}/respond', [DeviceRemoteSupportController::class, 'respond']);
        Route::post('/support-consent', [DeviceEnrollmentController::class, 'acceptSupportConsent']);
        Route::post('/consents', [DeviceEnrollmentController::class, 'acceptConsents'])->name('api.v1.devices.consents');
        Route::post('/screen-sessions/{session}/acknowledge', [DeviceScreenSessionController::class, 'acknowledge']);
        Route::post('/screen-sessions/{session}/respond', [DeviceScreenSessionController::class, 'respond'])->name('api.v1.devices.screen-sessions.respond');
        Route::post('/screen-sessions/{session}/end', [DeviceScreenSessionController::class, 'end'])->name('api.v1.devices.screen-sessions.end');
    });
});

// Agent Remote Control Session Endpoints (/api/agent/remote-session/...)
Route::prefix('agent')->middleware([AuthenticateDeviceToken::class, 'throttle:120,1'])->group(function () {
    Route::post('/remote-session/{remoteSession}/respond', [RemoteSessionController::class, 'respond'])->name('api.agent.remote-session.respond');
    Route::post('/remote-session/{remoteSession}/credentials', [RemoteSessionController::class, 'credentials'])->name('api.agent.remote-session.credentials');
});
