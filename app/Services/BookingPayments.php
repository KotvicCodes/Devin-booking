<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ProcessedTransaction;
use App\Support\AdminAlert;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The only place that adds money to a booking. The payment record and the new paid amount are
 * saved together, and the unique transaction ID guarantees that a payment counts only once.
 */
final class BookingPayments
{
    /** @throws UniqueConstraintViolationException when the payment was already recorded */
    public function credit(Booking $booking, int $amount, string $transactionId, ?CarbonInterface $paidOn = null, ?string $note = null): Booking
    {
        return $this->add($booking, $amount, new ProcessedTransaction([
            'transaction_id' => $transactionId,
            'paid_on' => $paidOn?->toDateString(),
            'notes' => $note,
        ]));
    }

    /** A payment typed in by an admin: cash, or a bank without an import. */
    public function creditManually(Booking $booking, int $amount, ?CarbonInterface $paidOn = null): Booking
    {
        return $this->credit($booking, $amount, 'MANUAL-'.Str::ulid(), $paidOn, 'Zapsáno ručně v administraci.');
    }

    /**
     * Gives an unmatched bank payment to the booking an admin picked.
     *
     * @param  ?int  $crowns  what the bank paid out; needed only for a payment in another currency
     */
    public function assign(ProcessedTransaction $transaction, Booking $booking, ?int $crowns = null): Booking
    {
        if ($transaction->isInCrowns()) {
            return $this->add($booking, $transaction->amount, $transaction);
        }

        if ($crowns === null) {
            throw new InvalidArgumentException('A payment in another currency needs its value in crowns.');
        }

        return $this->add($booking, $crowns, $transaction, "Přijato {$transaction->formattedAmount()}, přepočteno na koruny.");
    }

    private function add(Booking $booking, int $amount, ProcessedTransaction $transaction, ?string $note = null): Booking
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('A payment must be a positive amount.');
        }

        $booking = DB::transaction(function () use ($booking, $amount, $transaction, $note) {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->getKey());

            if ($transaction->exists) {
                $transaction = ProcessedTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

                if ($transaction->status === ProcessedTransaction::PROCESSED) {
                    throw new InvalidArgumentException('This payment was already credited to a booking.');
                }
            }

            $transaction->fill([
                'booking_id' => $booking->id,
                'variable_symbol' => $transaction->variable_symbol ?: $booking->variable_symbol,
                'amount' => $amount,
                'currency' => 'CZK',
                'status' => ProcessedTransaction::PROCESSED,
                'notes' => $note ?? $transaction->notes,
            ])->save();

            $booking->paid_amount += $amount;
            $booking->save(); // the model updates the status, the observer sends the e-mail

            return $booking;
        });

        Log::channel('bookings')->info('Payment credited', [
            'booking_id' => $booking->id,
            'amount' => $amount,
            'paid_amount' => $booking->paid_amount,
            'status' => $booking->status,
        ]);

        if ($booking->status === Booking::CANCELLED) {
            AdminAlert::send('Platba ke zrušené rezervaci', [
                "K rezervaci č. {$booking->id} přišla platba, ale rezervace je zrušená.",
                'Obnovte rezervaci, pokud je termín stále volný, nebo peníze vraťte.',
            ]);
        } elseif ($booking->paid_amount > $booking->total_price) {
            AdminAlert::send('Přeplatek rezervace', [
                "U rezervace č. {$booking->id} je přijato víc, než je celková cena.",
                'Zkontrolujte, zda platba není zapsaná dvakrát (ručně i z banky).',
            ]);
        }

        return $booking;
    }
}
