<?php

namespace App\Console\Commands;

use App\Mail\BookingCancelledNotPaid;
use App\Mail\PaymentWarning;
use App\Models\Booking;
use App\Services\SystemStatus;
use App\Support\AdminAlert;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class ProcessPendingBookings extends Command
{
    /**
     * Payments are due by the end of a day, but the bank import only runs from the morning. The
     * grace period lets a payment sent on the last evening arrive before the booking is cancelled.
     */
    public const GRACE_HOURS = 12;

    protected $signature = 'bookings:process-pending';

    protected $description = 'Sends deposit reminders and cancels bookings whose payment deadline has passed';

    public function handle(SystemStatus $system): int
    {
        $failed = 0;

        Booking::query()
            ->where('status', Booking::PENDING)
            ->where('enforce_payment_deadline', true)
            ->where('start_date', '>', today()) // never cancel a stay under the guests who already arrived
            ->where('total_price', '>', 0)
            ->whereNotNull('customer_email')->where('customer_email', '!=', '')
            ->whereNotNull('payment_due_at')
            ->eachById(function (Booking $booking) use (&$failed, $system) {
                try {
                    $this->process($booking, $system);
                } catch (Throwable $e) {
                    $failed++;
                    Log::channel('bookings')->error('Pending booking could not be processed', ['booking_id' => $booking->id, 'exception' => $e::class]);
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function process(Booking $booking, SystemStatus $system): void
    {
        $due = $booking->payment_due_at;

        if ($due->copy()->addHours(self::GRACE_HOURS)->isPast()) {
            if ($this->paymentMayBeWaitingInTheBank($system, $due)) {
                AdminAlert::send('Rušení nezaplacených rezervací čeká na banku', [
                    'Některým rezervacím vypršela lhůta, ale import plateb od té doby neproběhl v pořádku.',
                    'Rezervace se zatím neruší, protože host mohl zaplatit. Zkontrolujte import plateb v části Zdraví systému.',
                ], onceKey: 'cancellation-on-hold', hours: 24);

                return;
            }

            // Checked again in the UPDATE itself: a payment may have arrived since the booking was loaded.
            $cancelled = Booking::whereKey($booking->id)->where('status', Booking::PENDING)
                ->where('paid_amount', $booking->paid_amount)->update(['status' => Booking::CANCELLED]);

            if ($cancelled) {
                Mail::to($booking->customer_email)->queue(new BookingCancelledNotPaid($booking));
                Log::channel('bookings')->info('Unpaid booking cancelled', ['booking_id' => $booking->id]);

                if ($booking->paid_amount > 0) {
                    AdminAlert::send('Zrušená rezervace s částečnou platbou', [
                        "Rezervace č. {$booking->id} byla zrušena, protože host nezaplatil celou zálohu.",
                        'Část peněz ale poslal, domluvte se s ním na vrácení nebo doplacení.',
                    ]);
                }
            }

            return;
        }

        if ($due->isPast()) {
            return;
        }

        // Two reminders, counted in calendar days: three days before the deadline and the day before it.
        $daysLeft = (int) today()->diffInDays($due->copy()->startOfDay());
        $warnedAt = $booking->last_warning_at;
        $lastReminderDay = $due->copy()->startOfDay()->subDay();

        $sendFirst = $daysLeft <= 3 && $warnedAt === null;
        $sendLast = $daysLeft <= 1 && $warnedAt?->lt($lastReminderDay);

        // A guest who booked today has just received the payment details.
        if (($sendFirst || $sendLast) && ! $booking->created_at?->isToday()) {
            // Quietly: a reminder is not a change the guest should get another e-mail about.
            $booking->updateQuietly(['last_warning_at' => now()]);
            Mail::to($booking->customer_email)->queue(new PaymentWarning($booking));
            Log::channel('bookings')->info('Deposit reminder queued', ['booking_id' => $booking->id]);
        }
    }

    /** True when the bank import is in use but has not succeeded since the deadline. */
    private function paymentMayBeWaitingInTheBank(SystemStatus $system, CarbonInterface $due): bool
    {
        return $system->fioIsConfigured() && ($system->fioLastSuccessAt()?->lte($due) ?? true);
    }
}
