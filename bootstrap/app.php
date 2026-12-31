<?php

use App\Http\Middleware\SecurityHeaders;
use App\Support\CrashReporter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ValidateSignature;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        // Messengers and mail services add these to a forwarded link, which must not break its signature.
        $middleware->validateSignatures(except: ['fbclid', 'gclid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content']);

        // Check the link before looking the booking up, or a made-up link would tell which bookings exist.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: ValidateSignature::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        CrashReporter::register($exceptions);
    })->create();
