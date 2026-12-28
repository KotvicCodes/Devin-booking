<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Models\Booking;
use App\Services\Availability;
use Filament\Notifications\Notification;

/** Admins may overbook on purpose, but never without noticing. */
trait WarnsAboutOverbooking
{
    protected function warnAboutOverbooking(Booking $booking): void
    {
        if ($booking->status === Booking::CANCELLED || $booking->hasEnded()) {
            return;
        }

        $conflict = app(Availability::class)->conflict(
            $booking->start_date, $booking->end_date, $booking->guestCount(), $booking->reserve_whole, $booking->id,
        );

        if ($conflict) {
            Notification::make()->warning()->persistent()
                ->title('Rezervace je uložená, ale termín se překrývá')
                ->body($conflict)
                ->send();
        }
    }
}
