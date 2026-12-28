<?php

namespace App\Livewire;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use Saade\FilamentFullCalendar\Data\FetchInfo;
use Saade\FilamentFullCalendar\Widgets\FullCalendarWidget;

class BookingCalendarWidget extends FullCalendarWidget
{
    // Ensures the calendar stretches across the entire width of the screen
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return BookingResource::canViewAny();
    }

    public function config(): array
    {
        return [
            'locale' => 'cs',
            'firstDay' => 1,
            'initialView' => 'dayGridMonth',
            'mobileInitialView' => 'listMonth',
            'height' => 'auto',
            'displayEventTime' => false,
            'listDayFormat' => ['day' => 'numeric', 'month' => 'numeric'],
            'headerToolbar' => [
                'left' => 'prev,next today',
                'center' => 'title',
                'right' => 'dayGridMonth,listMonth',
            ],
            'titleFormat' => [
                'month' => 'long',
                'year' => 'numeric',
            ],
        ];
    }

    public function fetchEvents(FetchInfo $fetchInfo): array
    {
        abort_unless(static::canView(), 403);

        return Booking::query()
            ->active()
            // Filters the database query to only load bookings visible in the current month view
            ->where('start_date', '<=', $fetchInfo['end'])
            ->where('end_date', '>=', $fetchInfo['start'])
            ->get()
            ->map(fn (Booking $booking) => [
                'id' => $booking->id,
                'title' => $booking->customer_name.' ('.($booking->reserve_whole ? 'celá chata' : $booking->guestCount()).')',
                'start' => $booking->start_date->toDateString(),
                'end' => $booking->end_date->toDateString(),
                'url' => BookingResource::getUrl(BookingResource::canEdit($booking) ? 'edit' : 'view', ['record' => $booking]),
                'color' => $booking->status === Booking::DEPOSIT_PAID ? 'success' : 'warning',
            ])
            ->toArray();
    }
}
