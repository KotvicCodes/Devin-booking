<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use App\Support\Czech;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class BookingOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    // Every open dashboard repeats this; Filament's default is 5 seconds.
    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return BookingResource::canViewAny();
    }

    protected function getStats(): array
    {
        $active = Booking::query()->active()->where('end_date', '>=', today());
        $guests = $active->clone()->where('start_date', '<=', today())->where('end_date', '>', today())
            ->sum(DB::raw('graduate_count + student_count + child_count + external_count'));
        $arrivals = $active->clone()->whereBetween('start_date', [today(), today()->addDays(30)])->count();
        $unpaid = $active->clone()->where('status', Booking::PENDING);
        $soon = $unpaid->clone()->where('enforce_payment_deadline', true)->where('payment_due_at', '<=', now()->addDays(3))->count();

        return [
            Stat::make('Dnes v chatě', Czech::count((int) $guests, 'host', 'hosté', 'hostů')),
            Stat::make('Příjezdy v příštích 30 dnech', $arrivals),
            Stat::make('Čeká na zálohu', $unpaid->count())
                ->description($soon === 0 ? 'Nikomu se nekrátí lhůta' : $soon.' × splatnost do 3 dnů')
                ->color($soon === 0 ? 'gray' : 'warning'),
        ];
    }
}
