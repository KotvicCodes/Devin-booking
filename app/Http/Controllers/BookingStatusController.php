<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Services\PaymentInstructions;
use App\Settings\GeneralSettings;
use Illuminate\Http\Response;

/** Private page behind a signed link. It shows no name or contact, because links get forwarded. */
class BookingStatusController extends Controller
{
    public function __invoke(Booking $booking, GeneralSettings $settings): Response
    {
        return response()
            ->view('booking-status', [
                'booking' => $booking,
                'payment' => PaymentInstructions::for($booking),
                'settings' => $settings,
            ])
            ->withHeaders([
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'no-referrer',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
    }
}
