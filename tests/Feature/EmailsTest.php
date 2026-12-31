<?php

namespace Tests\Feature;

use App\Mail\BookingCancelled;
use App\Mail\BookingCreatedConfirmation;
use App\Mail\BookingUpdated;
use App\Mail\DepositUnderpaid;
use App\Mail\PaymentWarning;
use App\Mail\SystemCrashNotice;
use App\Models\Booking;
use App\Services\PaymentInstructions;
use App\Services\SystemStatus;
use App\Settings\GeneralSettings;
use App\Support\AdminAlert;
use App\Support\CrashReporter;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\ViewException;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class EmailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(GeneralSettings::class)->fill([
            'bank_account_number' => '19-2000145399', 'bank_code' => '0800', 'contact_email' => 'chata@example.com',
        ])->save();
    }

    public function test_every_system_email_can_be_sent(): void
    {
        $this->artisan('app:send-test-emails inspector@example.com')->assertSuccessful();

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(9, $messages);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_every_payment_request_has_the_account_amount_deadline_and_qr_code(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $booking = $this->booking(['paid_amount' => 280]);

        foreach ([BookingCreatedConfirmation::class, PaymentWarning::class, DepositUnderpaid::class, BookingUpdated::class] as $mail) {
            $html = (new $mail($booking))->render();
            foreach (['19-2000145399/0800', "1\u{00A0}000\u{00A0}Kč", $booking->variable_symbol, '15. 2. 2027', '<img', 'chata@example.com'] as $expected) {
                $this->assertStringContainsString($expected, $html, $mail);
            }
        }

        $this->assertTrue((new PaymentWarning($booking))->hasReplyTo('chata@example.com'));
    }

    public function test_qr_code_has_the_right_iban_and_nothing_typed_by_the_guest(): void
    {
        $booking = $this->booking(['customer_name' => 'Eva*AM:1.00*ACC:CZ0000000000000000000000']);

        $this->assertSame(
            "SPD*1.0*ACC:CZ6508000000192000145399*AM:1280.00*CC:CZK*MSG:Zaloha chata Devin*X-VS:{$booking->variable_symbol}",
            PaymentInstructions::for($booking)->qrText(),
        );
    }

    public function test_without_a_bank_account_no_made_up_payment_details_are_sent(): void
    {
        app(GeneralSettings::class)->fill(['bank_account_number' => '', 'bank_code' => ''])->save();

        $html = (new BookingCreatedConfirmation($this->booking()))->render();

        $this->assertStringNotContainsString('Číslo účtu', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('Platební údaje Vám pošleme', $html);
    }

    public function test_admin_changes_send_one_fitting_email_and_none_when_switched_off(): void
    {
        Mail::fake();
        $booking = $this->booking();

        $booking->update(['admin_notes' => 'internal']);
        Mail::assertQueuedCount(1); // only the confirmation

        $booking->update(['graduate_count' => 5]);
        Mail::assertQueued(BookingUpdated::class, 1);

        $booking->update(['status' => 'cancelled', 'graduate_count' => 6]);
        Mail::assertQueued(BookingCancelled::class, 1);
        Mail::assertQueuedCount(3);

        $silent = $this->booking(['send_confirmation_email' => false]);
        $silent->update(['graduate_count' => 5]);
        $silent->update(['status' => 'cancelled']);
        Mail::assertQueuedCount(3);
    }

    public function test_retried_email_goes_to_the_corrected_address(): void
    {
        config(['queue.default' => 'database']);
        $booking = $this->booking(['customer_email' => 'typo@example.com']);
        $booking->update(['customer_email' => 'right@example.com']);
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages); // the waiting confirmation and the current state of the booking
        foreach ($messages as $message) {
            $this->assertSame(['right@example.com'], array_map(fn ($to) => $to->getAddress(), $message->getEnvelope()->getRecipients()));
        }
    }

    public function test_guest_with_a_corrected_or_added_address_gets_the_payment_details(): void
    {
        $typo = $this->booking(['customer_email' => 'typo@example.com']);
        $missing = $this->booking(['customer_email' => null]);
        Mail::fake();

        $typo->fresh()->update(['customer_email' => 'right@example.com']);
        $missing->fresh()->update(['customer_email' => 'added@example.com', 'send_confirmation_email' => true]);
        $typo->fresh()->update(['customer_email' => null]);

        Mail::assertQueuedCount(2);
        foreach (['right@example.com', 'added@example.com'] as $address) {
            Mail::assertQueued(BookingUpdated::class, fn ($mail) => $mail->hasTo($address) && str_contains($mail->render(), '19-2000145399/0800'));
        }
    }

    public function test_corrected_address_of_a_cancelled_booking_gets_the_cancellation(): void
    {
        $booking = $this->booking(['customer_email' => 'typo@example.com']);
        $booking->fresh()->update(['status' => Booking::CANCELLED]);
        Mail::fake();

        $booking->fresh()->update(['admin_notes' => 'Volal host.']);
        $booking->fresh()->update(['customer_email' => 'right@example.com']);

        Mail::assertQueuedCount(1);
        Mail::assertQueued(BookingCancelled::class, fn ($mail) => $mail->hasTo('right@example.com'));
    }

    public function test_alert_that_cannot_be_queued_is_replaced_by_a_crash_notice(): void
    {
        Cache::store('file')->flush();
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'missing', 'mail.crash_emails' => ['admin@example.com']]);

        AdminAlert::send('Import selhal', ['Banka neodpovídá.'], onceKey: 'test');

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Neodeslané upozornění: Import selhal', $messages[0]->getOriginalMessage()->getSubject());
        $this->assertFalse(Cache::has('admin-alert:test')); // the next run may try again
    }

    public function test_guest_email_survives_an_hour_without_the_mail_server(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $this->booking();
        $work = fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--tries' => 3, '--backoff' => 60]); // as in compose.yaml

        foreach ([0, 1, 11] as $minutes) {
            $this->travelTo(now()->addMinutes($minutes));
            $work();
        }
        $this->travel(30)->minutes();
        $this->assertSame([1, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
        $this->assertStringNotContainsString('Fronta stojí', implode(app(SystemStatus::class)->problems())); // waiting on purpose

        config(['mail.mailers.smtp' => ['transport' => 'array']]); // the server is back
        Mail::purge('smtp');
        $this->travel(31)->minutes();
        $work();
        $this->assertCount(1, Mail::mailer('smtp')->getSymfonyTransport()->messages());
        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
    }

    public function test_failed_email_job_is_reported_without_guest_data(): void
    {
        Cache::store('file')->flush();
        Mail::fake();
        config(['mail.crash_emails' => ['admin@example.com']]);
        $booking = $this->booking();
        $job = $this->mock(Job::class, fn ($mock) => $mock->shouldReceive('payload')->andReturn([
            'displayName' => BookingUpdated::class,
            'data' => ['command' => serialize(new SendQueuedMailable(new BookingUpdated($booking)))],
        ]));
        $event = new JobFailed('database', $job, new RuntimeException('550 guest@example.com rejected'));

        CrashReporter::jobFailed($event);
        CrashReporter::jobFailed($event); // the same crash is reported once

        Mail::assertSent(SystemCrashNotice::class, 1);
        Mail::assertSent(SystemCrashNotice::class, function (SystemCrashNotice $mail) use ($booking) {
            $html = $mail->render();

            return str_contains($html, "rezervace č. {$booking->id}") && ! str_contains($html, 'guest@example.com') && ! str_contains($html, 'Test Guest');
        });
    }

    public function test_email_that_will_be_tried_again_is_not_a_crash(): void
    {
        Cache::store('file')->flush();
        config(['queue.default' => 'database', 'mail.crash_emails' => ['admin@example.com'], 'mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $this->booking();
        $this->app->detectEnvironment(fn () => 'production');
        $sending = [];
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$sending) {
            $sending[] = $event->message->getTo()[0]->getAddress();
        });

        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);

        $this->assertSame(['guest@example.com'], $sending);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_refused_email_is_logged_without_the_address(): void
    {
        $log = new TestHandler;
        Log::getLogger()->pushHandler($log);

        report(new TransportException('Expected response code "250" but got code "550": <guest@example.com> user unknown'));

        $this->assertCount(1, $log->getRecords());
        $this->assertStringContainsString('"550": <[e-mail]> user unknown', $log->getRecords()[0]->context['reason']);
        $this->assertStringNotContainsString('guest@example.com', json_encode($log->getRecords()));
    }

    public function test_failed_query_is_logged_without_its_values_even_from_a_template(): void
    {
        $log = new TestHandler;
        Log::getLogger()->pushHandler($log);

        try {
            Blade::render('{{ DB::select("select * from missing_table where customer_email = ?", ["guest@example.com"]) }}');
            $this->fail('The query must fail.');
        } catch (ViewException $exception) {
            report($exception);
        }

        $this->assertCount(1, $log->getRecords());
        $this->assertSame('select * from missing_table where customer_email = ?', $log->getRecords()[0]->context['sql']);
        $this->assertStringNotContainsString('guest@example.com', (new LineFormatter)->format($log->getRecords()[0]));
    }

    private function booking(array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'start_date' => today()->addDays(30),
            'end_date' => today()->addDays(32),
            'customer_name' => 'Test Guest',
            'customer_email' => 'guest@example.com',
            'graduate_count' => 2,
        ]);
    }
}
