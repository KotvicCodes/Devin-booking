<?php

namespace Tests\Feature;

use App\Mail\BookingUpdated;
use App\Mail\DepositFullReceived;
use App\Mail\DepositUnderpaid;
use App\Models\Booking;
use App\Models\ProcessedTransaction;
use App\Services\BookingPayments;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Price, deposit and status rules of the Booking model. Default settings: graduate 100,
 * wood 3000 Kč/night, 20 % deposit.
 */
class BookingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_price_entered_by_an_admin_is_kept(): void
    {
        $booking = $this->booking(['total_price' => 5000]);

        $this->assertSame(5000, $booking->fresh()->total_price);
        $this->assertSame(1000, $booking->fresh()->deposit_amount);
    }

    public function test_zero_price_makes_a_free_confirmed_booking(): void
    {
        $booking = $this->booking(['total_price' => 0])->fresh();

        $this->assertSame(0, $booking->total_price);
        $this->assertSame('deposit_paid', $booking->status);
        $this->assertFalse($booking->enforce_payment_deadline);
    }

    public function test_changing_the_price_list_does_not_reprice_existing_bookings(): void
    {
        $booking = $this->booking();
        app(GeneralSettings::class)->fill(['wood_price' => 9000])->save();

        $booking->fresh()->update(['paid_amount' => 100]);

        $this->assertSame(6400, $booking->fresh()->total_price);
    }

    public function test_changing_guests_recalculates_an_automatic_price_and_deposit(): void
    {
        $booking = $this->booking();
        $this->assertSame([6400, 1280], [$booking->total_price, $booking->deposit_amount]);

        $booking->fresh()->update(['graduate_count' => 12]);

        $booking = $booking->fresh();
        $this->assertSame([8400, 1680], [$booking->total_price, $booking->deposit_amount]);
    }

    public function test_changing_guests_keeps_a_manually_entered_price(): void
    {
        $booking = $this->booking(['total_price' => 5000]);

        $booking->fresh()->update(['graduate_count' => 12]);

        $this->assertSame(5000, $booking->fresh()->total_price);
    }

    public function test_clearing_a_manual_price_returns_to_automatic_pricing(): void
    {
        $booking = $this->booking(['total_price' => 5000]);

        $booking->fresh()->update(['total_price' => null, 'deposit_amount' => null]);

        $this->assertSame([6400, 1280], [$booking->fresh()->total_price, $booking->fresh()->deposit_amount]);
    }

    public function test_deposit_is_a_whole_number_of_crowns(): void
    {
        $booking = $this->booking(['total_price' => 6333]);

        $this->assertSame(1267, $booking->deposit_amount);
        $this->assertSame(1267, $booking->fresh()->deposit_amount);
    }

    public function test_paid_booking_can_be_cancelled(): void
    {
        $booking = $this->booking();
        $booking->update(['paid_amount' => 1280]);
        $this->assertSame('deposit_paid', $booking->fresh()->status);

        $booking->fresh()->update(['status' => 'cancelled']);

        $this->assertSame('cancelled', $booking->fresh()->status);
    }

    public function test_payment_on_a_cancelled_booking_does_not_reactivate_it(): void
    {
        $booking = $this->booking();
        $booking->update(['status' => 'cancelled']);

        $booking->fresh()->update(['paid_amount' => 6400]);

        $this->assertSame('cancelled', $booking->fresh()->status);
        Mail::assertNotQueued(DepositFullReceived::class);
    }

    public function test_correcting_a_payment_down_reopens_the_booking_without_a_payment_email(): void
    {
        $booking = $this->booking();
        $booking->update(['paid_amount' => 1280]);

        $booking->fresh()->update(['paid_amount' => 0]);

        $this->assertSame('pending', $booking->fresh()->status);
        Mail::assertNotQueued(DepositUnderpaid::class);
    }

    public function test_empty_optional_numbers_are_stored_as_zero(): void
    {
        $booking = $this->booking(['paid_amount' => null, 'dog_count' => null, 'child_count' => null]);

        $this->assertSame([0, 0, 0], [$booking->fresh()->paid_amount, $booking->fresh()->dog_count, $booking->fresh()->child_count]);
    }

    public function test_deposit_is_never_due_after_the_arrival(): void
    {
        $soon = $this->booking(['start_date' => today()->addDays(3), 'end_date' => today()->addDays(5)]);
        $ongoing = $this->booking(['start_date' => today()->subDay(), 'end_date' => today()->addDays(5)]);

        $this->assertSame(today()->addDays(3)->toDateString(), $soon->payment_due_at->toDateString());
        $this->assertSame(today()->toDateString(), $ongoing->payment_due_at->toDateString());
        $this->assertSame(today()->addDays(14)->toDateString(), $this->booking()->payment_due_at->toDateString());
    }

    public function test_deadline_moves_with_an_earlier_arrival_and_cannot_be_set_after_it(): void
    {
        $moved = $this->booking();
        $moved->fresh()->update(['start_date' => today()->addDays(3), 'end_date' => today()->addDays(5)]);
        $typed = $this->booking(['payment_due_at' => today()->addDays(60)]);

        $this->assertSame(today()->addDays(3)->toDateString(), $moved->fresh()->payment_due_at->toDateString());
        $this->assertSame(today()->addDays(30)->toDateString(), $typed->fresh()->payment_due_at->toDateString());
    }

    public function test_booking_can_be_reopened_with_a_deadline_today(): void
    {
        $booking = $this->booking(['status' => 'cancelled']);
        $booking->fresh()->update(['status' => 'pending', 'payment_due_at' => today()->toDateString()]);

        $this->assertSame(today()->toDateString(), $booking->fresh()->payment_due_at->toDateString());
    }

    public function test_booking_that_became_free_does_not_thank_for_a_deposit(): void
    {
        $this->booking()->fresh()->update(['total_price' => 0]);

        Mail::assertNotQueued(DepositFullReceived::class);
        Mail::assertQueued(BookingUpdated::class, 1);
    }

    public function test_free_booking_that_gets_a_price_waits_for_its_deposit(): void
    {
        $free = $this->booking(['total_price' => 0]);
        $free->fresh()->update(['total_price' => 5000]);
        $paid = $this->booking(['total_price' => 0, 'paid_amount' => 1000]);
        $paid->fresh()->update(['total_price' => 5000]);

        $manual = $this->booking(['total_price' => 5000, 'deposit_amount' => 2000]);
        $manual->fresh()->update(['total_price' => 0]);
        $manual->fresh()->update(['total_price' => 5000]);
        $chosen = $this->booking(['total_price' => 0]);
        $chosen->fresh()->update(['total_price' => 5000, 'deposit_amount' => 3000]);

        $this->assertSame(['pending', 1000], [$free->fresh()->status, $free->fresh()->deposit_amount]);
        $this->assertSame(['pending', 1000], [$manual->fresh()->status, $manual->fresh()->deposit_amount]);
        $this->assertSame(['pending', 3000], [$chosen->fresh()->status, $chosen->fresh()->deposit_amount]);
        $this->assertSame(['deposit_paid', 1000], [$paid->fresh()->status, $paid->fresh()->deposit_amount]);
    }

    public function test_removing_a_wrong_payment_brings_back_the_deadline_with_time_to_pay(): void
    {
        $booking = $this->booking(['start_date' => today()->addDays(90), 'end_date' => today()->addDays(92)]);
        $booking->update(['paid_amount' => 1280]);

        $this->travel(20)->days();
        $booking->fresh()->update(['paid_amount' => 0]);

        $this->assertTrue($booking->fresh()->enforce_payment_deadline);
        $this->assertSame(today()->addDays(14)->toDateString(), $booking->fresh()->payment_due_at->toDateString());
    }

    public function test_payments_of_a_deleted_booking_wait_for_an_admin_unless_the_stay_is_over(): void
    {
        $future = $this->booking();
        $past = $this->booking(['start_date' => today()->subDays(9), 'end_date' => today()->subDays(7)]);
        app(BookingPayments::class)->credit($future, 500, 'FUTURE');
        app(BookingPayments::class)->credit($past, 500, 'PAST');

        $future->delete();
        $past->delete();

        $this->assertSame(['FUTURE' => 'unmatched', 'PAST' => 'processed'], ProcessedTransaction::orderBy('id')->pluck('status', 'transaction_id')->all());
        app(BookingPayments::class)->assign(ProcessedTransaction::firstWhere('transaction_id', 'FUTURE'), $other = $this->booking());
        $this->assertSame(500, $other->fresh()->paid_amount);
    }

    private function booking(array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'start_date' => today()->addDays(30),
            'end_date' => today()->addDays(32),
            'customer_name' => 'Test Guest',
            'customer_email' => 'guest@example.com',
            'send_confirmation_email' => true,
            'enforce_payment_deadline' => true,
            'graduate_count' => 2,
        ]);
    }
}
