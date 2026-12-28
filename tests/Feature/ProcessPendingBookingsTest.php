<?php

namespace Tests\Feature;

use App\Console\Commands\ProcessFioBankPayments;
use App\Mail\AdminAlertMail;
use App\Mail\BookingCancelledNotPaid;
use App\Mail\PaymentWarning;
use App\Models\Booking;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Default pending_window is 14 days (database/settings). */
class ProcessPendingBookingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2027-03-15 12:30:00');
    }

    public function test_cancels_unpaid_booking_after_pending_window(): void
    {
        $booking = $this->pendingBookingCreatedDaysAgo(15);

        $this->artisan('bookings:process-pending')->assertSuccessful();

        $this->assertSame('cancelled', $booking->fresh()->status);
        Mail::assertQueued(BookingCancelledNotPaid::class);
    }

    public function test_sends_three_day_warning_once(): void
    {
        $booking = $this->pendingBookingCreatedDaysAgo(11);

        $this->artisan('bookings:process-pending')->assertSuccessful();
        $this->artisan('bookings:process-pending')->assertSuccessful();

        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->last_warning_at);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(PaymentWarning::class);
    }

    public function test_leaves_fresh_booking_alone(): void
    {
        $booking = $this->pendingBookingCreatedDaysAgo(1);

        $this->artisan('bookings:process-pending')->assertSuccessful();

        $this->assertSame('pending', $booking->fresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_payment_sent_on_the_last_evening_still_has_the_morning_to_arrive(): void
    {
        $booking = $this->pendingBookingCreatedDaysAgo(14); // due today at midnight

        $this->travelTo('2027-03-16 08:00:00');
        $this->artisan('bookings:process-pending')->assertSuccessful();
        $this->assertSame('pending', $booking->fresh()->status);

        $this->travelTo('2027-03-16 12:00:00');
        $this->artisan('bookings:process-pending')->assertSuccessful();
        $this->assertSame('cancelled', $booking->fresh()->status);
    }

    public function test_second_reminder_comes_on_the_last_day_only(): void
    {
        $booking = $this->pendingBookingCreatedDaysAgo(11);

        foreach (range(0, 3) as $day) {
            foreach (['08:00', '12:00', '20:00'] as $time) {
                $this->travelTo(now()->parse('2027-03-15')->addDays($day)->setTimeFromTimeString($time));
                $this->artisan('bookings:process-pending');
            }
        }

        Mail::assertQueued(PaymentWarning::class, 2);
        $this->assertSame('pending', $booking->fresh()->status);
    }

    public function test_finished_stay_is_never_cancelled(): void
    {
        // Arrived two days after booking and probably paid in cash; nobody updated the record.
        $booking = $this->pendingBookingCreatedDaysAgo(20, ['start_date' => '2027-02-25', 'end_date' => '2027-02-27']);

        $this->artisan('bookings:process-pending')->assertSuccessful();

        $this->assertSame('pending', $booking->fresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_shorter_payment_window_does_not_apply_to_existing_bookings(): void
    {
        $booking = $this->pendingBookingCreatedDaysAgo(5);
        app(GeneralSettings::class)->fill(['pending_window' => 2])->save();

        $this->artisan('bookings:process-pending')->assertSuccessful();

        $this->assertSame('pending', $booking->fresh()->status);
    }

    public function test_extended_deadline_is_respected_and_reopened_booking_gets_a_new_one(): void
    {
        $booking = $this->pendingBookingCreatedDaysAgo(20);
        $booking->update(['payment_due_at' => '2027-03-25']);
        $this->artisan('bookings:process-pending');
        $this->assertSame('pending', $booking->fresh()->status);

        $this->travelTo('2027-04-01 12:00:00');
        $this->artisan('bookings:process-pending');
        $this->assertSame('cancelled', $booking->fresh()->status);

        $booking->fresh()->update(['status' => 'pending']);
        $this->artisan('bookings:process-pending');
        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertSame('2027-04-15 23:59:59', $booking->fresh()->payment_due_at->toDateTimeString());
    }

    public function test_guests_who_already_arrived_are_never_cancelled_or_reminded(): void
    {
        $booking = $this->pendingBookingCreatedDaysAgo(15, ['start_date' => '2027-03-13', 'end_date' => '2027-03-20']);

        $this->artisan('bookings:process-pending')->assertSuccessful();

        $this->assertSame('pending', $booking->fresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_no_reminder_on_the_day_of_booking(): void
    {
        $this->pendingBookingCreatedDaysAgo(0, ['start_date' => '2027-03-17', 'end_date' => '2027-03-19']);

        $this->artisan('bookings:process-pending')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->travelTo('2027-03-16 08:00:00');
        $this->artisan('bookings:process-pending')->assertSuccessful();
        Mail::assertQueued(PaymentWarning::class, 1);
    }

    public function test_nothing_is_cancelled_while_the_bank_import_is_behind(): void
    {
        config(['services.fio_bank.token' => 'x', 'services.fio_bank.import_from' => '2027-01-01', 'mail.crash_emails' => ['admin@example.com']]);
        $booking = $this->pendingBookingCreatedDaysAgo(15);
        Cache::forever(ProcessFioBankPayments::LAST_SUCCESS_KEY, now()->subDays(2)->timestamp);

        $this->artisan('bookings:process-pending')->assertSuccessful();
        $this->artisan('bookings:process-pending')->assertSuccessful();
        $this->assertSame('pending', $booking->fresh()->status);
        Mail::assertQueued(AdminAlertMail::class, 1);

        Cache::forever(ProcessFioBankPayments::LAST_SUCCESS_KEY, now()->subMinutes(10)->timestamp);
        $this->artisan('bookings:process-pending')->assertSuccessful();
        $this->assertSame('cancelled', $booking->fresh()->status);
    }

    private function pendingBookingCreatedDaysAgo(int $days, array $attributes = []): Booking
    {
        $now = now();
        $this->travelTo($now->copy()->subDays($days));
        $booking = Booking::create($attributes + [
            'start_date' => today()->addDays(60),
            'end_date' => today()->addDays(62),
            'customer_name' => 'Test Guest',
            'customer_email' => 'guest@example.com',
            'graduate_count' => 2,
        ]);
        $this->travelTo($now);
        Mail::fake(); // drop the confirmation e-mail queued on creation

        return $booking;
    }
}
