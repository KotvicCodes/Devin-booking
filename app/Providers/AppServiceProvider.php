<?php

namespace App\Providers;

use App\Models\Booking;
use App\Observers\BookingObserver;
use App\Support\AnonymousSessionHandler;
use App\Support\CrashReporter;
use App\Support\Visitor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Read here, not in bootstrap/app.php, so it keeps working after `artisan config:cache`.
        TrustProxies::at(config('app.trusted_proxies'));
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);

        // Links in e-mails are created outside of a request, so they rely on APP_URL.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceHttps();
            config(['session.secure' => config('session.secure') ?? true]);
        }

        Password::defaults(fn () => Password::min(12));

        Booking::observe(BookingObserver::class);

        RateLimiter::for('availability', fn (Request $request) => Limit::perMinute(300)->by(Visitor::fingerprint($request)));
        RateLimiter::for('booking-status', fn (Request $request) => Limit::perMinute(60)->by(Visitor::fingerprint($request)));

        Session::extend('database', fn (Application $app) => new AnonymousSessionHandler(
            $app->make('db')->connection(config('session.connection')), config('session.table'), config('session.lifetime'), $app,
        ));

        Queue::failing(fn (JobFailed $event) => CrashReporter::jobFailed($event));
    }
}
