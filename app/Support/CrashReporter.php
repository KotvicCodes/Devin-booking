<?php

namespace App\Support;

use App\Mail\SystemCrashNotice;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Tells admins about crashes. Exception messages can contain guest data or secrets, so the
 * e-mail names only the place in the code; the details stay in the server log.
 */
final class CrashReporter
{
    /** Scheduled commands that e-mail admins about their own failures, and fail on purpose when they do. */
    private const SELF_REPORTING = ['app:check-health', 'bookings:process-fio-payments'];

    public static function register(Exceptions $exceptions): void
    {
        // Laravel turns every failed scheduled command into an exception. While the bank was down,
        // admins would get a crash notice every half an hour on top of the alert that explains it.
        $exceptions->dontReportWhen(fn (Throwable $e): bool => str_starts_with($e->getMessage(), 'Scheduled command [')
            && Str::contains($e->getMessage(), self::SELF_REPORTING));

        $exceptions->reportable(function (Throwable $e): void {
            // Only queued e-mails can fail like this. They are tried again, and jobFailed() reports those given up.
            if (app()->isProduction() && ! $e instanceof TransportExceptionInterface) {
                self::notify($e, 'Webová aplikace');
            }
        });

        // Laravel would log the SQL together with its values, which are names, e-mails and phones.
        // A query that fails inside a template comes wrapped in another exception with the same text.
        $exceptions->reportable(function (Throwable $e): ?bool {
            $query = $e;

            while ($query && ! $query instanceof QueryException) {
                $query = $query->getPrevious();
            }

            if (! $query) {
                return null;
            }

            Log::error('Database query failed', [
                'sqlstate' => $query->getCode(),
                'sql' => $query->getSql(),
                'at' => self::location($query),
            ]);

            return false;
        });

        // Mail servers repeat the address of the guest when they refuse it.
        $exceptions->reportable(function (TransportExceptionInterface $e): bool {
            Log::error('E-mail could not be sent', [
                'reason' => preg_replace('/[^\s<>"\']+@[^\s<>"\']+/', '[e-mail]', $e->getMessage()),
            ]);

            return false;
        });
    }

    public static function jobFailed(JobFailed $event): void
    {
        $payload = rescue(fn () => $event->job->payload(), [], false);
        $job = class_basename($payload['displayName'] ?? $event->job->resolveName());
        $booking = rescue(fn () => unserialize($payload['data']['command'])->mailable->booking->id, null, false);

        self::notify(
            $event->exception,
            'Úloha na pozadí: '.$job.($booking ? " (rezervace č. {$booking})" : ''),
            $booking
                ? 'E-mail hostovi se nepodařilo odeslat. Zkontrolujte adresu v rezervaci a dostupnost poštovního serveru, potom úlohu zopakujte příkazem „php artisan queue:retry all“.'
                : null,
        );
    }

    private static function notify(Throwable $e, string $source, ?string $action = null): void
    {
        try {
            $recipients = config('mail.crash_emails');

            // The file store works even when the database is the thing that crashed.
            $key = 'crash:'.sha1($e::class.self::location($e).$source);

            if (empty($recipients) || ! Cache::store('file')->add($key, true, now()->addMinutes(30))) {
                return;
            }

            Mail::to($recipients)->send(new SystemCrashNotice($e::class, self::location($e), $source, $action));
        } catch (Throwable $mailError) {
            Log::error('Crash notice could not be sent', ['exception' => $mailError::class]);
        }
    }

    public static function location(Throwable $e): string
    {
        return str_replace(base_path().'/', '', $e->getFile()).':'.$e->getLine();
    }
}
