<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Mail\AdminAlertMail;
use App\Mail\DepositFullReceived;
use App\Mail\SystemCrashNotice;
use App\Models\Booking;
use App\Models\ProcessedTransaction;
use App\Models\User;
use App\Services\SystemStatus;
use App\Settings\GeneralSettings;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    use RefreshDatabase;

    private string $backups;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->backups = storage_path('framework/testing/backups');
        File::ensureDirectoryExists($this->backups);
        config(['app.backup_path' => $this->backups, 'mail.crash_emails' => ['admin@example.com']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backups);
        parent::tearDown();
    }

    public function test_health_check_is_quiet_only_when_everything_runs(): void
    {
        touch($this->backups.'/backup-new.sql.gz');
        Cache::put(SystemStatus::SCHEDULER_KEY, now()->timestamp);
        app(GeneralSettings::class)->fill(['bank_account_number' => '19-2000145399', 'bank_code' => '0800', 'contact_email' => 'chata@example.com'])->save();

        $this->artisan('app:check-health --mail')->assertSuccessful();
        Mail::assertNothingOutgoing();

        touch($this->backups.'/backup-new.sql.gz', now()->subHours(31)->timestamp);
        Cache::put(SystemStatus::SCHEDULER_KEY, now()->subHour()->timestamp);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => now()->subHour()->timestamp]);

        $this->artisan('app:check-health --mail')
            ->expectsOutputToContain('starší než jeden den')
            ->expectsOutputToContain('Plánovač úloh neběží')
            ->expectsOutputToContain('Fronta stojí')
            ->assertFailed();
        Mail::assertOutgoingCount(1);
        Mail::assertSent(AdminAlertMail::class, 'admin@example.com');
    }

    public function test_health_check_reminds_of_payments_that_still_wait_for_an_admin(): void
    {
        $payment = ProcessedTransaction::create(['transaction_id' => 'T-1', 'variable_symbol' => '', 'amount' => 500, 'status' => ProcessedTransaction::UNMATCHED]);
        $this->artisan('app:check-health')->expectsOutputToContain('Platby čekající na přiřazení: 1.')->assertFailed();

        $payment->update(['status' => ProcessedTransaction::SKIPPED]);
        $this->artisan('app:check-health')->doesntExpectOutputToContain('Platby čekající na přiřazení');
    }

    public function test_health_check_tells_that_the_bank_import_is_set_up_wrong(): void
    {
        $message = 'Import plateb z Fio banky neběží';

        foreach ([['token', null], ['token', '1. 1. 2027'], ['token', '2027-02-30'], [null, '2027-01-01']] as [$token, $from]) {
            config(['services.fio_bank' => ['token' => $token, 'import_from' => $from]]);
            $this->artisan('app:check-health')->expectsOutputToContain($message)->assertFailed();
        }

        foreach ([[null, null], ['', ''], ['token', '2027-01-01']] as [$token, $from]) {
            config(['services.fio_bank' => ['token' => $token, 'import_from' => $from]]);
            $this->artisan('app:check-health')->doesntExpectOutputToContain($message);
        }
    }

    public function test_scheduled_health_check_that_finds_problems_is_not_a_crash(): void
    {
        Cache::store('file')->flush();
        $this->app->detectEnvironment(fn () => 'production');
        $this->travelTo(today()->setTime(9, 0));

        // The check runs in a process of its own, without a backup, so it ends with an error code.
        $this->artisan('schedule:run')->expectsOutputToContain('app:check-health')->assertSuccessful();
        Mail::assertNotSent(SystemCrashNotice::class);

        // Other scheduled commands have no other way to tell.
        report(new RuntimeException("Scheduled command ['artisan' bookings:process-pending] failed with exit code [1]."));
        Mail::assertSent(SystemCrashNotice::class, 1);
    }

    public function test_first_admin_is_created_from_the_command_line(): void
    {
        $this->artisan('app:create-admin', ['--name' => 'Test Admin', '--email' => 'new@example.com'])
            ->expectsQuestion('Heslo (alespoň 12 znaků)', 'short')
            ->assertFailed();
        $this->assertSame(0, User::count());

        $this->artisan('app:create-admin', ['--name' => 'Test Admin', '--email' => 'new@example.com'])
            ->expectsQuestion('Heslo (alespoň 12 znaků)', 'long enough password')
            ->assertSuccessful();

        $user = User::sole();
        $this->assertTrue($user->is_super_admin);
        $this->assertTrue(Hash::check('long enough password', $user->password));
    }

    public function test_demo_data_can_be_added_twice_but_never_to_production(): void
    {
        $this->seed(DatabaseSeeder::class);
        $counts = [User::count(), Booking::count(), ProcessedTransaction::count()];
        $this->seed(DatabaseSeeder::class);

        $this->assertSame($counts, [User::count(), Booking::count(), ProcessedTransaction::count()]);
        $this->assertGreaterThan(5, Booking::count());
        Mail::assertNothingOutgoing();

        $this->app->detectEnvironment(fn () => 'production');
        $this->expectException(RuntimeException::class);
        (new DatabaseSeeder)->run();
    }

    public function test_upgrade_keeps_the_deadline_and_public_name_of_existing_bookings(): void
    {
        $migration = require database_path('migrations/2026_12_28_000000_add_pricing_deadline_and_consent_to_bookings_table.php');
        $booking = $this->booking();
        DB::table('bookings')->where('id', $booking->id)->update(['created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-05 10:00:00']);

        try {
            $migration->down();
            $migration->up();

            $row = DB::table('bookings')->find($booking->id);
            $this->assertSame(['2026-12-15 23:59:59', '2026-12-05 10:00:00', 1], [$row->payment_due_at, $row->updated_at, $row->show_name_publicly]);

            // Two bookings with one symbol cannot be told apart by the bank import.
            $migration->down();
            DB::table('bookings')->insert(array_diff_key((array) $row, array_flip(['id', 'price_is_manual', 'deposit_is_manual', 'payment_due_at', 'show_name_publicly', 'consented_at'])));

            try {
                $migration->up();
                $this->fail('Shared variable symbols must stop the upgrade.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString("first booking IDs: {$booking->id}", $exception->getMessage());
            }
        } finally {
            // Changing the schema commits the test transaction, so clean up by hand.
            DB::table('bookings')->delete();
            $migration->up();
        }
    }

    public function test_upgrade_recognises_waiting_payments_in_another_currency(): void
    {
        $migration = require database_path('migrations/2026_12_31_000000_add_currency_to_processed_transactions_table.php');

        try {
            $migration->down();
            foreach (['T-1' => 'Platba je v jiné měně (EUR).', 'T-2' => 'Platba nemá variabilní symbol.', 'T-3' => null] as $id => $note) {
                DB::table('processed_transactions')->insert(['transaction_id' => $id, 'variable_symbol' => '', 'amount' => 50, 'status' => 'unmatched', 'notes' => $note]);
            }
            $migration->up();

            $this->assertSame(['EUR', 'CZK', 'CZK'], DB::table('processed_transactions')->orderBy('transaction_id')->pluck('currency')->all());
        } finally {
            DB::table('processed_transactions')->delete(); // changing the schema commits the test transaction
        }
    }

    public function test_recorded_payment_confirms_the_booking_and_leaves_a_trace(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        $booking = $this->booking();

        Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->callAction('recordPayment', ['amount' => $booking->deposit_amount, 'paid_on' => today()->toDateString()])
            ->assertHasNoActionErrors()
            ->assertFormSet(['paid_amount' => $booking->deposit_amount]);

        $this->assertSame(Booking::DEPOSIT_PAID, $booking->fresh()->status);
        $this->assertSame([$booking->id, $booking->deposit_amount], [ProcessedTransaction::sole()->booking_id, ProcessedTransaction::sole()->amount]);
        Mail::assertQueued(DepositFullReceived::class, 1);
    }

    public function test_exported_text_cannot_run_as_a_formula(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->booking(['customer_name' => '=HYPERLINK("https://example.com")']);

        $response = Livewire::test(ListBookings::class)->callAction(TestAction::make('export_csv')->table())->effects['download'];

        $this->assertStringEndsWith('.csv', $response['name']);
        $this->assertStringContainsString("\"'=HYPERLINK", base64_decode($response['content']));
    }

    private function booking(array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'customer_name' => 'Test Guest',
            'customer_email' => 'guest@example.com',
            'start_date' => today()->addDays(30),
            'end_date' => today()->addDays(32),
            'graduate_count' => 2,
        ]);
    }
}
