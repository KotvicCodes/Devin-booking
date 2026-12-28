<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use App\Support\Czech;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class BookingOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return BookingResource::canViewAny();
    }

    protected function getStats(): array
    {
        $active = Booking::query()->active()->where('end_date', '>=', today())->get();
        $present = $active->filter(fn (Booking $booking) => $booking->start_date->lte(today()) && $booking->end_date->gt(today()));
        $unpaid = $active->where('status', Booking::PENDING);
        $soon = $unpaid->filter(fn (Booking $booking) => $booking->enforce_payment_deadline && $booking->payment_due_at?->lte(now()->addDays(3)));

        return [
            Stat::make('Dnes v chatě', Czech::count($present->sum(fn (Booking $booking) => $booking->guestCount()), 'host', 'hosté', 'hostů')),
            Stat::make('Příjezdy v příštích 30 dnech', $active->filter(fn (Booking $booking) => $booking->start_date->between(today(), today()->addDays(30)))->count()),
            Stat::make('Čeká na zálohu', $unpaid->count())
                ->description($soon->isEmpty() ? 'Nikomu se nekrátí lhůta' : $soon->count().' × splatnost do 3 dnů')
                ->color($soon->isEmpty() ? 'gray' : 'warning'),
        ];
    }
}
