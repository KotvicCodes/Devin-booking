<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Services\BookingPayments;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class TestFioBankPayment extends Command
{
    protected $signature = 'bookings:test-fio-payment {variableSymbol} {amount : Received amount in whole CZK}';

    protected $description = 'Simulates one incoming bank payment, including the status change and the guest e-mail';

    public function handle(BookingPayments $payments): int
    {
        $amount = filter_var($this->argument('amount'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($amount === false) {
            $this->error('Částka musí být kladné celé číslo.');

            return self::FAILURE;
        }

        $booking = Booking::findByVariableSymbol($this->argument('variableSymbol'));

        if (! $booking) {
            $this->error('Žádná rezervace nemá tento variabilní symbol.');

            return self::FAILURE;
        }

        $this->line("Rezervace č. {$booking->id}: zaplaceno {$booking->paid_amount} Kč, záloha {$booking->deposit_amount} Kč, cena {$booking->total_price} Kč.");

        if (! $this->confirm("Přičíst zkušební platbu {$amount} Kč? Změna se zapíše do databáze a host může dostat e-mail.")) {
            return self::SUCCESS;
        }

        $booking = $payments->credit($booking, $amount, 'TEST-'.Str::ulid(), today(), 'Zkušební platba.');
        $this->info("Hotovo: zaplaceno {$booking->paid_amount} Kč, stav {$booking->status}.");

        return self::SUCCESS;
    }
}
