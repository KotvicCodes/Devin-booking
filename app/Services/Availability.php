<?php

namespace App\Services;

use App\Models\Booking;
use App\Settings\GeneralSettings;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;

/** Decides whether a stay fits next to the bookings that already occupy the cabin. */
final class Availability
{
    public function __construct(private readonly GeneralSettings $settings) {}

    /** Returns the reason (in Czech) why the stay does not fit, or null when it does. */
    public function conflict(CarbonInterface $start, CarbonInterface $end, int $guests, bool $wholeCabin = false, ?int $ignoreBookingId = null): ?string
    {
        $overlapping = Booking::query()->active()
            ->where('start_date', '<', $end->toDateString())
            ->where('end_date', '>', $start->toDateString())
            ->when($ignoreBookingId, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->get();

        if ($overlapping->contains('reserve_whole', true)) {
            return 'Zvolený termín koliduje s rezervací celé chaty.';
        }

        if ($wholeCabin && $overlapping->isNotEmpty()) {
            return 'Ve zvoleném termínu už jsou v chatě jiní hosté.';
        }

        foreach (CarbonPeriod::create($start, $end->copy()->subDay()) as $night) {
            $reserved = $overlapping
                ->filter(fn (Booking $booking) => $night->gte($booking->start_date) && $night->lt($booking->end_date))
                ->sum(fn (Booking $booking) => $booking->guestCount());

            if ($reserved + $guests > $this->settings->bed_capacity) {
                return 'Pro zvolený termín již nezbývá dostatek volných lůžek.';
            }
        }

        return null;
    }
}
