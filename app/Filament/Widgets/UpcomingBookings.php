<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use App\Support\Czech;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class UpcomingBookings extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return BookingResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Nejbližší pobyty')
            ->query(Booking::query()->active()->where('end_date', '>=', today()))
            ->defaultSort('start_date')
            ->paginated([10, 25])
            ->emptyStateHeading('Žádné nadcházející pobyty')
            ->recordUrl(fn (Booking $record): string => BookingResource::getUrl(BookingResource::canEdit($record) ? 'edit' : 'view', ['record' => $record]))
            ->columns([
                TextColumn::make('start_date')->label('Termín')->state(fn (Booking $record): string => Czech::stay($record)),
                TextColumn::make('customer_name')->label('Host'),
                TextColumn::make('guest_summary')->label('Hosté')->state(fn (Booking $record): string => Czech::guests($record)),
                TextColumn::make('status')->label('Stav')->badge()
                    ->formatStateUsing(fn (string $state): string => Booking::STATUS_LABELS[$state])
                    ->color(fn (string $state): string => $state === Booking::PENDING ? 'warning' : 'success'),
                TextColumn::make('remaining')->label('Zbývá doplatit')->state(fn (Booking $record): string => Czech::money($record->remainingPrice())),
            ]);
    }
}
