<?php

namespace App\Observers;

use App\Mail\BookingCancelled;
use App\Mail\BookingCreatedConfirmation;
use App\Mail\BookingMail;
use App\Mail\BookingUpdated;
use App\Mail\DepositFullReceived;
use App\Mail\DepositUnderpaid;
use App\Models\Booking;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Tells the guest about their booking. At most one e-mail is sent per change. */
class BookingObserver
{
    public bool $afterCommit = true;

    /** Changes a guest should hear about even when the status stays the same. */
    private const ANNOUNCED = [
        'status', 'start_date', 'end_date', 'total_price', 'deposit_amount', 'payment_due_at', 'reserve_whole',
        'graduate_count', 'student_count', 'child_count', 'external_count', 'dog_count',
        'customer_email', // nothing sent to the old address may have reached the guest
    ];

    public function created(Booking $booking): void
    {
        // An admin may record a stay that is already cancelled; there is nothing to confirm.
        if ($booking->status !== Booking::CANCELLED) {
            $this->send($booking, new BookingCreatedConfirmation($booking));
        }
    }

    public function updated(Booking $booking): void
    {
        $paymentArrived = $booking->wasChanged('paid_amount')
            && $booking->paid_amount > (int) ($booking->getPrevious()['paid_amount'] ?? 0);

        $mail = match (true) {
            $booking->status === Booking::CANCELLED => $booking->wasChanged(['status', 'customer_email']) ? new BookingCancelled($booking) : null,
            // Without a deposit there is nothing to thank for, for example when the stay became free.
            $booking->wasChanged('status') && $booking->status === Booking::DEPOSIT_PAID && $booking->deposit_amount > 0 => new DepositFullReceived($booking),
            $paymentArrived && $booking->remainingDeposit() > 0 => new DepositUnderpaid($booking),
            $booking->wasChanged(self::ANNOUNCED) => new BookingUpdated($booking),
            default => null,
        };

        if ($mail) {
            $this->send($booking, $mail);
        }
    }

    private function send(Booking $booking, BookingMail $mail): void
    {
        if (! $booking->send_confirmation_email || blank($booking->customer_email) || $booking->hasEnded()) {
            return;
        }

        Mail::to($booking->customer_email)->queue($mail);
        Log::channel('bookings')->info('Guest e-mail queued', ['booking_id' => $booking->id, 'mail' => class_basename($mail)]);
    }
}
