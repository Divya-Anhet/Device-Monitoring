<?php

use App\Http\Controllers\Api\DeviceEnrollmentController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Device API Routes
|--------------------------------------------------------------------------
| Endpoints utilized by Windows and Android monitoring agents for secure
| enrollment and device heartbeat telemetry.
*/

// Public Device Enrollment Handshake
Route::prefix('v1/devices')->group(function () {
    Route::post('/enroll', [DeviceEnrollmentController::class, 'enroll'])->name('api.v1.devices.enroll');

    // Authenticated Device Agent Telemetry Routes
    Route::middleware(\App\Http\Middleware\AuthenticateDeviceToken::class)->group(function () {
        Route::get('/status', [DeviceEnrollmentController::class, 'status'])->name('api.v1.devices.status');
        Route::post('/heartbeat', [DeviceEnrollmentController::class, 'heartbeat'])->name('api.v1.devices.heartbeat');
        Route::post('/applications', [DeviceEnrollmentController::class, 'syncApplications'])->name('api.v1.devices.applications');
    });
});

// Alias for general API path
Route::post('/devices/enroll', [DeviceEnrollmentController::class, 'enroll'])->name('api.devices.enroll');
