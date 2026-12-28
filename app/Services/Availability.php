<?php

namespace App\Services;

use App\Models\Booking;
use App\Settings\GeneralSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
            ->toBase()
            ->get(['start_date', 'end_date', 'reserve_whole', DB::raw('graduate_count + student_count + child_count + external_count AS guests')]);

        if ($overlapping->contains('reserve_whole', true)) {
            return 'Zvolený termín koliduje s rezervací celé chaty.';
        }

        if ($wholeCabin && $overlapping->isNotEmpty()) {
            return 'Ve zvoleném termínu už jsou v chatě jiní hosté.';
        }

        if ($guests + $this->mostGuestsInOneNight($overlapping, $start->toDateString(), $end->toDateString()) > $this->settings->bed_capacity) {
            return 'Pro zvolený termín již nezbývá dostatek volných lůžek.';
        }

        return null;
    }

    /**
     * Follows arrivals and departures instead of checking every night against every booking: the
     * public form holds a lock meanwhile, so a long stay must not keep other guests waiting.
     *
     * @param  Collection<int, object>  $bookings
     */
    private function mostGuestsInOneNight(Collection $bookings, string $start, string $end): int
    {
        $changes = [];

        foreach ($bookings as $booking) {
            $arrival = max($booking->start_date, $start);
            $changes[$arrival] = ($changes[$arrival] ?? 0) + $booking->guests;
            $changes[$booking->end_date] = ($changes[$booking->end_date] ?? 0) - $booking->guests;
        }

        ksort($changes); // YYYY-MM-DD sorts by date
        $present = $most = 0;

        foreach ($changes as $day => $change) {
            if ($day >= $end) {
                break;
            }

            $most = max($most, $present += $change);
        }

        return $most;
    }
}
