<?php

namespace Tests\Feature;

use App\Filament\Pages\GeneralSettings as SettingsPage;
use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Widgets\BookingOverview;
use App\Models\Booking;
use App\Models\User;
use App\Settings\GeneralSettings;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class AdminWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_stale_edit_form_does_not_overwrite_a_payment_recorded_meanwhile(): void
    {
        $this->actingAs($this->superAdmin());
        $booking = $this->booking();
        $form = Livewire::test(EditBooking::class, ['record' => $booking->id]);

        $this->travel(5)->seconds();
        $booking->fresh()->update(['paid_amount' => 1280]); // e.g. the bank import

        $form->fillForm(['admin_notes' => 'stale tab'])->call('save');

        $this->assertSame(1280, $booking->fresh()->paid_amount);
        $this->assertNull($booking->fresh()->admin_notes);

        // The form now holds fresh data, so a second save goes through.
        $form->fillForm(['admin_notes' => 'second try'])->call('save')->assertHasNoFormErrors();
        $this->assertSame([1280, 'second try'], [$booking->fresh()->paid_amount, $booking->fresh()->admin_notes]);
    }

    public function test_booking_form_rejects_a_stay_without_a_night(): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(CreateBooking::class)
            ->fillForm([
                'customer_name' => 'Test Guest',
                'start_date' => today()->addDays(5)->toDateString(),
                'end_date' => today()->addDays(5)->toDateString(),
                'graduate_count' => 1,
            ])
            ->call('create')
            ->assertHasFormErrors(['end_date']);
    }

    public function test_payment_deadline_can_be_enforced_on_an_automatically_priced_booking(): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(CreateBooking::class)
            ->fillForm(['customer_email' => 'guest@example.com', 'end_date' => today()->addDays(5)->toDateString()])
            ->assertFormFieldEnabled('enforce_payment_deadline');
    }

    public function test_super_admin_flag_alone_opens_every_admin_page(): void
    {
        $this->actingAs($this->superAdmin());

        $this->get('/admin/processed-transactions')->assertOk();
    }

    public function test_calendar_is_only_for_people_who_may_see_bookings(): void
    {
        $this->actingAs(User::factory()->create(['can_manage_users' => true]))
            ->get('/admin/calendar')->assertForbidden();
        $this->actingAs(User::factory()->create(['can_view_bookings' => true]))
            ->get('/admin/calendar')->assertOk();
    }

    public function test_booking_viewer_can_open_a_booking_read_only(): void
    {
        $booking = $this->booking();
        $this->actingAs(User::factory()->create(['can_view_bookings' => true]));

        $this->get("/admin/bookings/{$booking->id}")->assertOk()->assertSee('Test Guest');
        $this->get("/admin/bookings/{$booking->id}/edit")->assertForbidden();
    }

    public function test_user_manager_cannot_bulk_delete_a_super_admin(): void
    {
        $super = $this->superAdmin();
        $plain = User::factory()->create(['can_view_bookings' => true]);
        $this->actingAs(User::factory()->create(['can_manage_users' => true]));

        Livewire::test(ListUsers::class)
            ->selectTableRecords([$super->id, $plain->id])
            ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

        $this->assertModelExists($super);
        $this->assertModelMissing($plain);
    }

    public function test_nobody_can_delete_their_own_account(): void
    {
        $super = $this->superAdmin();

        $this->assertFalse($super->can('delete', $super));
        $this->assertTrue($super->can('delete', User::factory()->create()));
    }

    public function test_duplicate_admin_email_is_a_form_error(): void
    {
        $this->actingAs($this->superAdmin());
        User::factory()->create(['email' => 'taken@example.com']);

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Second', 'email' => 'taken@example.com', 'password' => 'long-enough-password'])
            ->call('create')
            ->assertHasFormErrors(['email']);
    }

    public function test_settings_reject_values_that_would_break_bookings_or_payments(): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(SettingsPage::class)
            ->fillForm([
                'deposit_percentage' => 150,
                'bed_capacity' => 0,
                'pending_window' => 1.5,
                'wood_price' => -1,
                'bank_account_number' => '123456789', // fails the bank checksum
                'bank_code' => '20',
            ])
            ->call('save')
            ->assertHasFormErrors(['deposit_percentage', 'bed_capacity', 'pending_window', 'wood_price', 'bank_account_number', 'bank_code']);

        $this->assertSame(30, app(GeneralSettings::class)->bed_capacity);
    }

    public function test_values_the_database_cannot_hold_are_form_errors(): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(EditBooking::class, ['record' => $this->booking()->id])
            ->fillForm([
                'admin_notes' => str_repeat('ř', 40000),
                'customer_notes' => str_repeat('ř', 40000),
                'end_date' => today()->addYears(90)->toDateString(),
            ])
            ->call('save')
            ->assertHasFormErrors(['admin_notes', 'customer_notes', 'end_date']);
    }

    public function test_zero_price_does_not_bring_a_cancelled_booking_back(): void
    {
        $this->actingAs($this->superAdmin());
        $booking = $this->booking(['status' => 'cancelled']);

        Livewire::test(EditBooking::class, ['record' => $booking->id])->set('data.total_price', '0')->call('save')->assertHasNoFormErrors();

        $this->assertSame(['cancelled', 0], [$booking->fresh()->status, $booking->fresh()->total_price]);
    }

    public function test_zero_price_corrected_before_saving_does_not_mark_the_deposit_as_paid(): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(CreateBooking::class)
            ->fillForm([
                'customer_name' => 'Test Guest',
                'start_date' => today()->addDays(5)->toDateString(),
                'end_date' => today()->addDays(7)->toDateString(),
                'graduate_count' => 1,
            ])
            ->set('data.total_price', '0')->assertNotified('Bezplatná rezervace')
            ->set('data.total_price', '5000')
            ->call('create')->assertHasNoFormErrors();

        $this->assertSame(['pending', 1000, 0], [Booking::sole()->status, Booking::sole()->deposit_amount, Booking::sole()->paid_amount]);
    }

    public function test_super_admin_cannot_remove_their_own_flag(): void
    {
        $super = $this->superAdmin();
        $other = $this->superAdmin();
        $this->actingAs($super);

        Livewire::test(EditUser::class, ['record' => $super->id])->set('data.is_super_admin', false)->call('save')->assertHasNoFormErrors();
        Livewire::test(EditUser::class, ['record' => $other->id])->fillForm(['is_super_admin' => false])->call('save')->assertHasNoFormErrors();

        $this->assertSame([true, false], [$super->fresh()->is_super_admin, $other->fresh()->is_super_admin]);
    }

    public function test_permission_to_edit_bookings_is_enough_to_work_with_them(): void
    {
        $booking = $this->booking();
        $this->actingAs(User::factory()->create(['can_edit_bookings' => true]));

        foreach (['/admin/bookings', '/admin/bookings/create', "/admin/bookings/{$booking->id}/edit", '/admin/calendar'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_mistyped_guest_email_is_a_form_error(): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(EditBooking::class, ['record' => $this->booking()->id])
            ->fillForm(['customer_email' => 'jana@seznam'])->call('save')->assertHasFormErrors(['customer_email'])
            ->fillForm(['customer_email' => 'jana@seznam.cz'])->call('save')->assertHasNoFormErrors();
    }

    public function test_dashboard_counts_guests_arrivals_and_unpaid_deposits(): void
    {
        $this->actingAs($this->superAdmin());
        $this->booking(['start_date' => today()->subDay(), 'end_date' => today()->addDay(), 'graduate_count' => 3, 'dog_count' => 2, 'paid_amount' => 9000]);
        $this->booking(['start_date' => today()->subDays(2), 'end_date' => today(), 'graduate_count' => 20, 'paid_amount' => 9000]); // leaves today
        $this->booking(['customer_email' => 'soon@example.com', 'payment_due_at' => today()->addDays(2)]);
        $this->booking(['start_date' => today()->addDays(31), 'end_date' => today()->addDays(33)]);
        $this->booking(['status' => 'cancelled']);

        Livewire::test(BookingOverview::class)->assertSeeInOrder(['Dnes v chatě', '3 hosté', 'Příjezdy v příštích 30 dnech', '1', 'Čeká na zálohu', '2', '1 × splatnost do 3 dnů']);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['is_super_admin' => true]);
    }

    private function booking(array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'customer_name' => 'Test Guest',
            'start_date' => today()->addDays(30),
            'end_date' => today()->addDays(32),
            'graduate_count' => 2,
        ]);
    }
}
