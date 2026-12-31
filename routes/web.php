<?php

use App\Http\Controllers\Api\AvailabilityController;
use App\Http\Controllers\BookingStatusController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('booking');
})->name('home');

// The link is signed without the host name, so it also works behind the reverse proxy.
Route::get('/rezervace/{booking}', BookingStatusController::class)
    ->middleware(['signed:relative', 'throttle:booking-status'])
    ->name('booking.status');

// Availability api
Route::get('/api/availability', [AvailabilityController::class, 'index'])
    ->middleware('throttle:availability')
    ->name('api.availability');

Route::get('/health', function () {
    $checks = [
        'db' => false,
        'cache' => false,
        'storage' => false,
        'app_key' => false,
    ];

    try {
        DB::connection()->getPdo();
        $checks['db'] = true;
    } catch (Throwable $e) {
        // leave as false
    }

    try {
        Cache::put('health_check', 'ok', 10);
        $checks['cache'] = Cache::get('health_check') === 'ok';
    } catch (Throwable $e) {
        // leave as false
    }

    $checks['storage'] = is_writable(storage_path());
    $checks['app_key'] = ! empty(config('app.key'));

    $overallOk = ! in_array(false, $checks, true);

    return response()->json([
        'status' => $overallOk ? 'ok' : 'error',
    ], $overallOk ? 200 : 500);
})->name('health');
