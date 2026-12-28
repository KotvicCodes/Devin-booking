<?php

use App\Services\FioBankApiClient;
use App\Services\SystemStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Deposit reminders and cancellation of unpaid bookings.
Schedule::command('bookings:process-pending')->cron('0 8,12,20 * * *')->withoutOverlapping();

// Incoming payments, every 10 minutes from 7:00 to 21:50. The command alerts admins itself.
Schedule::command('bookings:process-fio-payments')->cron('*/10 7-21 * * *')
    ->when(fn () => app(FioBankApiClient::class)->isConfigured())
    ->withoutOverlapping(15);

// The health page and app:check-health read this to tell whether the scheduler is alive.
Schedule::call(fn () => Cache::forever(SystemStatus::SCHEDULER_KEY, now()->timestamp))->everyMinute()->name('scheduler-heartbeat');

Schedule::command('app:check-health --mail')->dailyAt('09:00');
