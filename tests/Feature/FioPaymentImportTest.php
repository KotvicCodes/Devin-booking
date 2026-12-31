<?php

namespace Tests\Feature;

use App\Filament\Resources\ProcessedTransactionResource\Pages\ListProcessedTransactions;
use App\Mail\AdminAlertMail;
use App\Mail\DepositFullReceived;
use App\Mail\DepositUnderpaid;
use App\Models\Booking;
use App\Models\ProcessedTransaction;
use App\Models\User;
use App\Services\BookingPayments;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

/** The response shape follows the JSON example in the Fio API documentation. Deposit: 1280 Kč. */
class FioPaymentImportTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'secret-token-that-must-not-leak';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        config([
            'services.fio_bank.token' => self::TOKEN,
            'services.fio_bank.import_from' => today()->subDays(3)->toDateString(),
            'mail.crash_emails' => ['admin@example.com'],
        ]);
    }

    public function test_partial_payments_add_up_and_each_counts_once(): void
    {
        $booking = $this->booking();
        $this->bankReturns([$this->movement(1, 500, $booking->variable_symbol)]);
        $this->artisan('bookings:process-fio-payments')->assertSuccessful();

        $this->assertSame([500, 'pending'], [$booking->fresh()->paid_amount, $booking->fresh()->status]);
        Mail::assertQueued(DepositUnderpaid::class, 1);

        // The next download contains the old payment again, together with a new one.
        $this->bankReturns([$this->movement(1, 500, $booking->variable_symbol), $this->movement(2, 780, $booking->variable_symbol)]);
        $this->artisan('bookings:process-fio-payments')->assertSuccessful();
        $this->artisan('bookings:process-fio-payments')->assertSuccessful();

        $this->assertSame([1280, 'deposit_paid'], [$booking->fresh()->paid_amount, $booking->fresh()->status]);
        $this->assertSame(2, ProcessedTransaction::where('status', 'processed')->count());
        Mail::assertQueued(DepositFullReceived::class, 1);
    }

    public function test_payments_that_cannot_be_matched_wait_for_an_admin(): void
    {
        $booking = $this->booking();
        $this->bankReturns([
            $this->movement(1, 100, null),
            $this->movement(2, 200, '999'),
            $this->movement(3, 50, $booking->variable_symbol, currency: 'EUR'),
            $this->movement(4, -300, $booking->variable_symbol),
        ]);

        $this->artisan('bookings:process-fio-payments')->assertSuccessful();

        $this->assertSame(0, $booking->fresh()->paid_amount);
        $this->assertSame(['1', '2', '3'], ProcessedTransaction::where('status', 'unmatched')->orderBy('id')->pluck('transaction_id')->all());
        $this->assertDatabaseMissing('processed_transactions', ['transaction_id' => '4']); // outgoing payments are not stored

        // Somebody has to assign them before the unpaid booking is cancelled, but one e-mail is enough.
        Mail::assertQueued(AdminAlertMail::class, 1);
        $this->artisan('bookings:process-fio-payments')->assertSuccessful();
        Mail::assertQueued(AdminAlertMail::class, 1);
        Mail::assertQueued(AdminAlertMail::class, fn ($mail) => str_contains($mail->render(), 'přiřadit k rezervaci: 3.'));
    }

    public function test_leading_zeros_in_the_variable_symbol_do_not_matter(): void
    {
        $booking = $this->booking();
        $this->bankReturns([$this->movement(1, 1280, '00'.$booking->variable_symbol)]);

        $this->artisan('bookings:process-fio-payments');

        $this->assertSame(1280, $booking->fresh()->paid_amount);
    }

    public function test_payment_for_a_cancelled_booking_is_recorded_and_reported(): void
    {
        $booking = $this->booking();
        $booking->update(['status' => 'cancelled']);
        $this->bankReturns([$this->movement(1, 1280, $booking->variable_symbol)]);

        $this->artisan('bookings:process-fio-payments')->assertSuccessful();

        $this->assertSame([1280, 'cancelled'], [$booking->fresh()->paid_amount, $booking->fresh()->status]);
        Mail::assertQueued(AdminAlertMail::class, fn ($mail) => str_contains($mail->title, 'zrušené rezervaci'));
    }

    public function test_only_days_since_the_start_date_are_requested(): void
    {
        $this->bankReturns([]);
        $this->artisan('bookings:process-fio-payments')->assertSuccessful();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), sprintf('/periods/%s/%s/%s/transactions.json', self::TOKEN, today()->subDays(3)->toDateString(), today()->toDateString())));
    }

    public function test_import_stays_off_without_a_token_or_a_start_date(): void
    {
        Http::fake();
        config(['services.fio_bank.import_from' => null]);
        $this->artisan('bookings:process-fio-payments')->assertSuccessful();
        config(['services.fio_bank.import_from' => '2026-01-01', 'services.fio_bank.token' => null]);
        $this->artisan('bookings:process-fio-payments')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $booking = $this->booking();
        $this->bankReturns([$this->movement(1, 1280, $booking->variable_symbol), $this->movement(2, 10, null)]);

        $this->artisan('bookings:process-fio-payments --dry-run')->expectsOutputToContain('nic nebylo uloženo')->assertSuccessful();

        $this->assertSame(0, $booking->fresh()->paid_amount);
        $this->assertDatabaseCount('processed_transactions', 0);
    }

    public function test_failures_alert_admins_once_and_never_reveal_the_token(): void
    {
        $log = new TestHandler;
        Log::channel('bookings')->getLogger()->pushHandler($log);
        $responses = [
            fn ($request) => throw new ConnectionException('cURL error 28 for '.$request->url()),
            fn ($request) => Http::response('Error at '.$request->url(), 500),
            fn () => Http::response(['unexpected' => true]),
        ];

        foreach ($responses as $response) {
            Http::swap(new Factory);
            Http::fake($response);
            $this->artisan('bookings:process-fio-payments')->doesntExpectOutputToContain(self::TOKEN)->assertFailed();
        }

        $this->assertCount(3, $log->getRecords());
        $this->assertStringNotContainsString(self::TOKEN, json_encode($log->getRecords()));
        Mail::assertQueued(AdminAlertMail::class, 1);
        Mail::assertQueued(AdminAlertMail::class, fn ($mail) => ! str_contains($mail->render(), self::TOKEN));
    }

    public function test_the_same_transaction_can_never_be_credited_twice(): void
    {
        $booking = $this->booking();
        $payments = app(BookingPayments::class);
        $payments->credit($booking, 100, 'T-1');

        try {
            $payments->credit($booking, 100, 'T-1');
            $this->fail('The second credit must be rejected.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(100, $booking->fresh()->paid_amount);
        }
    }

    public function test_admin_assigns_an_unmatched_payment_to_a_booking(): void
    {
        $booking = $this->booking();
        $this->bankReturns([$this->movement(1, 1280, null)]);
        $this->artisan('bookings:process-fio-payments');
        $payment = ProcessedTransaction::sole();
        $this->actingAs(User::factory()->create(['can_manage_financials' => true]));

        Livewire::test(ListProcessedTransactions::class)
            ->callTableAction('assign', $payment, ['booking_id' => $booking->id])
            ->assertHasNoTableActionErrors()
            ->assertTableActionHidden('assign', $payment);

        $this->assertSame([1280, 'deposit_paid'], [$booking->fresh()->paid_amount, $booking->fresh()->status]);
        $this->assertSame(['processed', $booking->id], [$payment->fresh()->status, $payment->fresh()->booking_id]);
        Mail::assertQueued(DepositFullReceived::class, 1);

        // The next import must not add it again.
        $this->artisan('bookings:process-fio-payments')->assertSuccessful();
        $this->assertSame(1280, $booking->fresh()->paid_amount);
    }

    public function test_payment_in_another_currency_is_credited_with_its_value_in_crowns(): void
    {
        $booking = $this->booking();
        $this->bankReturns([$this->movement(1, 50, $booking->variable_symbol, currency: 'EUR')]);
        $this->artisan('bookings:process-fio-payments');
        $payment = ProcessedTransaction::sole();
        $this->actingAs(User::factory()->create(['can_manage_financials' => true]));

        Livewire::test(ListProcessedTransactions::class)
            ->assertTableColumnFormattedStateSet('amount', "50\u{00A0}EUR", $payment)
            ->callTableAction('assign', $payment, ['booking_id' => $booking->id])
            ->assertHasTableActionErrors(['crowns']);
        $this->assertSame(0, $booking->fresh()->paid_amount);

        Livewire::test(ListProcessedTransactions::class)
            ->callTableAction('assign', $payment, ['booking_id' => $booking->id, 'crowns' => 1280])
            ->assertHasNoTableActionErrors();
        $this->assertSame([1280, 'deposit_paid'], [$booking->fresh()->paid_amount, $booking->fresh()->status]);
        $this->assertSame([1280, 'CZK', "Přijato 50\u{00A0}EUR, přepočteno na koruny."], [$payment->fresh()->amount, $payment->fresh()->currency, $payment->fresh()->notes]);
    }

    public function test_simulated_payment_command_uses_the_same_path(): void
    {
        $booking = $this->booking();

        $this->artisan("bookings:test-fio-payment {$booking->variable_symbol} 1280")
            ->expectsConfirmation('Přičíst zkušební platbu 1280 Kč? Změna se zapíše do databáze a host může dostat e-mail.', 'yes')
            ->assertSuccessful();

        $this->assertSame('deposit_paid', $booking->fresh()->status);
        Mail::assertQueued(DepositFullReceived::class, 1);
    }

    private function booking(): Booking
    {
        return Booking::create([
            'start_date' => today()->addDays(30),
            'end_date' => today()->addDays(32),
            'customer_name' => 'Test Guest',
            'customer_email' => 'guest@example.com',
            'graduate_count' => 2,
        ]);
    }

    private function bankReturns(array $movements): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['fioapi.fio.cz/*' => Http::response(['accountStatement' => [
            'info' => ['currency' => 'CZK'],
            'transactionList' => ['transaction' => $movements],
        ]])]);
    }

    private function movement(int $id, float $amount, ?string $symbol, string $currency = 'CZK'): array
    {
        return [
            'column22' => ['value' => $id, 'name' => 'ID pohybu', 'id' => 22],
            'column0' => ['value' => today()->toDateString().'+0100', 'name' => 'Datum', 'id' => 0],
            'column1' => ['value' => $amount, 'name' => 'Objem', 'id' => 1],
            'column14' => ['value' => $currency, 'name' => 'Měna', 'id' => 14],
            'column5' => $symbol === null ? null : ['value' => $symbol, 'name' => 'VS', 'id' => 5],
            'column16' => null,
        ];
    }
}
