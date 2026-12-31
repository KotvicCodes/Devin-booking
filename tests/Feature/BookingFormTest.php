<?php

namespace Tests\Feature;

use App\Livewire\BookingForm;
use App\Mail\BookingCreatedConfirmation;
use App\Models\Booking;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Smoke tests for the public reservation flow. Default settings come from
 * database/settings: graduate 100, dog 50, wood 3000 Kč/night, 20 % deposit, 30 beds.
 */
class BookingFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_valid_submission_creates_pending_booking_with_price_deposit_and_confirmation(): void
    {
        $this->submit(['graduate_count' => 2, 'dog_count' => 1])
            ->assertHasNoErrors()
            ->assertRedirect(Booking::sole()->statusUrl());

        $booking = Booking::sole();
        $this->assertTrue($booking->show_name_publicly);
        $this->assertNotNull($booking->consented_at);

        $this->assertSame('pending', $booking->status);
        // (2 × 100 + 1 × 50 + 3000 wood) × 2 nights
        $this->assertSame(6500, $booking->total_price);
        $this->assertEquals(1300, $booking->deposit_amount);
        $this->assertMatchesRegularExpression('/^\d{8}$/', $booking->variable_symbol);
        $this->assertTrue($booking->enforce_payment_deadline);

        Mail::assertQueued(BookingCreatedConfirmation::class, fn ($mail) => $mail->hasTo('guest@example.com'));
    }

    public function test_requires_consents_and_at_least_one_guest(): void
    {
        $this->submit(['consent_privacy' => false])->assertHasErrors('consent_privacy');
        $this->submit(['graduate_count' => 0])->assertHasErrors('graduate_count');

        $this->assertSame(0, Booking::count());
    }

    public function test_rejects_dates_that_exceed_bed_capacity(): void
    {
        app(GeneralSettings::class)->fill(['bed_capacity' => 4])->save();
        $this->existingBooking(['graduate_count' => 3]);

        $this->submit(['graduate_count' => 2])->assertHasErrors('start_date');

        $this->assertSame(1, Booking::count());
    }

    public function test_dogs_do_not_count_toward_bed_capacity(): void
    {
        app(GeneralSettings::class)->fill(['bed_capacity' => 4])->save();
        $this->existingBooking(['graduate_count' => 3]);

        $this->submit(['graduate_count' => 1, 'dog_count' => 2])->assertHasNoErrors();

        $this->assertSame(2, Booking::count());
    }

    public function test_rejects_dates_overlapping_a_whole_cabin_booking(): void
    {
        $this->existingBooking(['graduate_count' => 1, 'reserve_whole' => true]);

        $this->submit(['graduate_count' => 1])->assertHasErrors('start_date');

        $this->assertSame(1, Booking::count());
    }

    public function test_a_stay_may_start_on_the_day_another_one_ends(): void
    {
        $this->existingBooking(['graduate_count' => 1, 'reserve_whole' => true]);

        $this->submit(['start_date' => today()->addDays(32)->toDateString(), 'end_date' => today()->addDays(33)->toDateString()])->assertHasNoErrors();
        $this->submit(['start_date' => today()->addDays(29)->toDateString(), 'end_date' => today()->addDays(30)->toDateString()])->assertHasNoErrors();
    }

    public function test_capacity_is_checked_for_every_night(): void
    {
        app(GeneralSettings::class)->fill(['bed_capacity' => 10])->save();
        $this->existingBooking(['graduate_count' => 6]);
        $this->existingBooking(['graduate_count' => 6, 'start_date' => today()->addDays(32), 'end_date' => today()->addDays(34)]);

        // The two bookings follow each other, so 4 beds are free every night.
        $stay = ['start_date' => today()->addDays(30)->toDateString(), 'end_date' => today()->addDays(34)->toDateString()];
        $this->submit($stay + ['graduate_count' => 5])->assertHasErrors('start_date');
        $this->submit($stay + ['graduate_count' => 4])->assertHasNoErrors();
    }

    public function test_cancelled_bookings_free_their_beds(): void
    {
        $this->existingBooking(['reserve_whole' => true, 'graduate_count' => 1, 'status' => 'cancelled']);

        $this->submit()->assertHasNoErrors();
    }

    public function test_absurd_input_is_a_validation_error_and_not_a_crash(): void
    {
        $this->submit(['graduate_count' => 2147483647])->assertHasErrors('graduate_count');
        $this->submit(['dog_count' => -5])->assertHasErrors('dog_count');
        $this->submit(['customer_notes' => str_repeat('x', 100000)])->assertHasErrors('customer_notes');
        $this->submit(['start_date' => today()->subDay()->toDateString()])->assertHasErrors('start_date');
        $this->submit(['end_date' => today()->addDays(30)->toDateString()])->assertHasErrors('end_date');

        $this->assertSame(0, Booking::count());
    }

    public function test_mistyped_email_is_caught_because_payment_details_go_there(): void
    {
        foreach (['jana@seznam', 'jana.seznam.cz', 'jana@seznam,cz', 'jana@@seznam.cz'] as $email) {
            $this->submit(['customer_email' => $email])->assertHasErrors('customer_email');
        }

        $this->submit(['customer_email' => 'jana.novakova+chata@seznam.cz'])->assertHasNoErrors();
    }

    public function test_crafted_dates_with_a_time_cannot_make_a_stay_without_a_night(): void
    {
        $day = today()->addDays(30)->toDateString();

        $this->submit(['start_date' => "$day 01:00", 'end_date' => "$day 23:00"])->assertHasErrors(['start_date', 'end_date']);

        $this->assertSame(0, Booking::count());
    }

    public function test_second_click_does_not_book_twice_but_another_stay_can_be_booked(): void
    {
        $form = $this->submit();
        $form->call('submitReservation')->assertRedirect(Booking::sole()->statusUrl());
        $this->assertSame(1, Booking::count());

        $form->set('end_date', today()->addDays(33)->toDateString())->call('submitReservation')->assertHasNoErrors();
        $this->assertSame(2, Booking::count());

        Booking::latest('id')->first()->update(['status' => 'cancelled']);
        $form->call('submitReservation')->assertHasNoErrors();
        $this->assertSame(3, Booking::count());
    }

    public function test_sending_again_after_a_lost_answer_does_not_book_twice(): void
    {
        $form = $this->filledForm();
        $unanswered = clone $form; // the browser never learned that the booking was made

        $form->call('submitReservation')->assertHasNoErrors();
        $unanswered->call('submitReservation')->assertRedirect(Booking::sole()->statusUrl());

        // Somebody else, or the same guest on a freshly opened page, still gets a booking of their own.
        $this->submit()->assertHasNoErrors();
        $this->assertSame(2, Booking::count());
    }

    public function test_address_of_the_visitor_is_not_stored_with_the_rate_limit(): void
    {
        RateLimiter::spy();

        $this->submit()->assertHasNoErrors();

        RateLimiter::shouldHaveReceived('hit')->twice()->withArgs(fn (string $key) => ! str_contains($key, '127.0.0.1'));
    }

    public function test_browser_does_not_refill_the_form_behind_the_back_of_livewire(): void
    {
        Livewire::test(BookingForm::class)
            ->assertSeeHtml('<form wire:submit="submitReservation" autocomplete="off"')
            ->assertSeeHtml('autocomplete="name"');
    }

    public function test_privacy_policy_is_linked_next_to_its_consent(): void
    {
        app(GeneralSettings::class)->fill(['privacy_policy_url' => 'https://example.com/soukromi'])->save();

        Livewire::test(BookingForm::class)->assertSee('https://example.com/soukromi');
    }

    private function submit(array $overrides = [])
    {
        return $this->filledForm($overrides)->call('submitReservation');
    }

    private function filledForm(array $overrides = [])
    {
        $fields = $overrides + [
            'start_date' => today()->addDays(30)->toDateString(),
            'end_date' => today()->addDays(32)->toDateString(),
            'graduate_count' => 1,
            'customer_name' => 'Jan Novák',
            'customer_email' => 'guest@example.com',
            'consent_acknowledgement' => true,
            'consent_privacy' => true,
            'consent_house_rules' => true,
        ];

        $component = Livewire::test(BookingForm::class);
        foreach ($fields as $name => $value) {
            $component->set($name, $value);
        }

        return $component;
    }

    private function existingBooking(array $attributes): Booking
    {
        return Booking::create($attributes + [
            'start_date' => today()->addDays(30),
            'end_date' => today()->addDays(32),
            'customer_name' => 'Existing Guest',
            'customer_email' => 'existing@example.com',
        ]);
    }
}
