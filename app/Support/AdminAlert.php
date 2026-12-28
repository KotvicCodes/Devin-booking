<?php

namespace App\Support;

use App\Mail\AdminAlertMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** E-mails the people in ADMIN_CRASH_EMAILS. Lines must not contain personal data or secrets. */
final class AdminAlert
{
    /**
     * @param  list<string>  $lines
     * @param  ?string  $onceKey  send at most one alert with this key per $hours
     */
    public static function send(string $subject, array $lines, ?string $onceKey = null, int $hours = 6): void
    {
        try {
            $recipients = config('mail.crash_emails');

            if (empty($recipients) || ($onceKey && ! Cache::add("admin-alert:{$onceKey}", true, now()->addHours($hours)))) {
                return;
            }

            Mail::to($recipients)->queue(new AdminAlertMail($subject, $lines));
        } catch (Throwable $e) {
            Log::error('Admin alert could not be sent', ['exception' => $e::class]);
        }
    }
}
