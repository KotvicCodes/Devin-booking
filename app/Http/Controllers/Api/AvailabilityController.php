<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Settings\GeneralSettings;
use Illuminate\Http\JsonResponse;

class AvailabilityController extends Controller
{
    /** Feeds the public calendar and the price calculator. Everything returned here is public. */
    public function index(GeneralSettings $settings): JsonResponse
    {
        $bookings = Booking::query()->active()
            ->where('end_date', '>=', today())
            ->orderBy('start_date')
            ->get()
            ->map(fn (Booking $booking) => [
                // Published only with the guest's consent
                'customer_name' => $booking->show_name_publicly ? $booking->customer_name : null,
                'start_date' => $booking->start_date->toDateString(),
                'end_date' => $booking->end_date->toDateString(),
                'reserved_beds' => $booking->guestCount(),
                'reserve_whole' => $booking->reserve_whole,
                'status' => $booking->status,
            ]);

        return response()->json([
            'cabin_rules' => [
                'bed_capacity' => $settings->bed_capacity,
                'prices' => [
                    'graduate' => $settings->graduate_price,
                    'student' => $settings->student_price,
                    'child' => $settings->child_price,
                    'external' => $settings->external_price,
                    'dog' => $settings->dog_price,
                    'wood' => $settings->wood_price,
                ],
                'deposit_percentage' => $settings->deposit_percentage,
                'pending_window' => $settings->pending_window,
            ],
            'bookings' => $bookings,
        ]);
    }
}
