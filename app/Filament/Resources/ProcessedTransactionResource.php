<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProcessedTransactionResource\Pages;
use App\Models\Booking;
use App\Models\ProcessedTransaction;
use App\Services\BookingPayments;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class ProcessedTransactionResource extends Resource
{
    protected static ?string $model = ProcessedTransaction::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'Přijaté platby';

    protected static ?string $modelLabel = 'Přijatá platba';

    protected static ?string $pluralModelLabel = 'Přijaté platby';

    protected static ?int $navigationSort = 40;

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->is_super_admin || $user?->can_manage_financials);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('transaction_id')
                    ->label('ID Transakce')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable()
                    ->copyable()
                    ->size('sm'),

                Tables\Columns\TextColumn::make('variable_symbol')
                    ->label('VS')
                    ->sortable()
                    ->searchable()
                    ->size('sm'),

                Tables\Columns\TextColumn::make('booking_id')
                    ->label('Rezervace')
                    ->placeholder('žádná')
                    ->formatStateUsing(fn (int $state): string => "č. {$state}")
                    ->url(fn (ProcessedTransaction $record): ?string => $record->booking && BookingResource::canView($record->booking)
                        ? BookingResource::getUrl(BookingResource::canEdit($record->booking) ? 'edit' : 'view', ['record' => $record->booking])
                        : null)
                    ->sortable(),

                Tables\Columns\TextColumn::make('booking.customer_name')
                    ->label('Zákazník')
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Částka')
                    ->sortable()
                    ->formatStateUsing(fn (ProcessedTransaction $record): string => $record->formattedAmount())
                    ->alignment('right'),

                Tables\Columns\TextColumn::make('paid_on')
                    ->label('Datum platby')
                    ->date('d.m.Y')
                    ->placeholder('neuvedeno')
                    ->sortable(),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->label('Stav')
                    ->sortable()
                    ->color(fn (string $state): string => match ($state) {
                        ProcessedTransaction::PROCESSED => 'success',
                        ProcessedTransaction::UNMATCHED => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => ProcessedTransaction::STATUS_LABELS[$state] ?? $state),

                Tables\Columns\TextColumn::make('notes')
                    ->label('Poznámky')
                    ->limit(50)
                    ->tooltip(fn (ProcessedTransaction $record) => $record->notes)
                    ->wrap(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Zapsáno')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->dateTime('d.m.Y H:i:s')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Stav')
                    ->options(ProcessedTransaction::STATUS_LABELS),

                Tables\Filters\Filter::make('created_at')
                    ->schema([
                        Forms\Components\DatePicker::make('created_from')
                            ->label('Od'),
                        Forms\Components\DatePicker::make('created_until')
                            ->label('Do'),
                    ])
                    ->query(function ($query, array $data) {
                        return $query
                            ->when(
                                $data['created_from'] ?? null,
                                fn ($query, $date) => $query->whereDate('created_at', '>=', $date),
                            )
                            ->when(
                                $data['created_until'] ?? null,
                                fn ($query, $date) => $query->whereDate('created_at', '<=', $date),
                            );
                    }),
            ])
            ->recordActions([
                Action::make('assign')
                    ->label('Přiřadit')
                    ->icon('heroicon-o-link')
                    ->visible(fn (ProcessedTransaction $record): bool => $record->status !== ProcessedTransaction::PROCESSED && $record->amount > 0)
                    ->modalHeading('Přiřadit platbu k rezervaci')
                    ->modalDescription(fn (ProcessedTransaction $record): string => $record->formattedAmount().($record->isInCrowns() ? ' se přičte k zaplacené částce.' : ' není v korunách, zadejte proto částku, kterou banka připsala.').' Host dostane e-mail, pokud ho má rezervace zapnutý.')
                    ->schema([
                        Forms\Components\Select::make('booking_id')
                            ->label('Rezervace')
                            ->required()
                            ->searchable()
                            ->searchPrompt('Hledejte podle jména, čísla rezervace nebo VS')
                            ->getSearchResultsUsing(fn (string $search): array => Booking::query()
                                ->where(fn ($query) => $query->where('customer_name', 'like', "%{$search}%")
                                    ->orWhere('variable_symbol', 'like', "%{$search}%")
                                    ->when(ctype_digit($search), fn ($query) => $query->orWhere('id', $search)))
                                ->latest('start_date')->limit(20)->get()
                                ->mapWithKeys(fn (Booking $booking) => [$booking->id => static::describe($booking)])->all())
                            ->getOptionLabelUsing(fn ($value): ?string => ($booking = Booking::find($value)) ? static::describe($booking) : null),

                        Forms\Components\TextInput::make('crowns')
                            ->label('Částka v korunách')
                            ->integer()->required()->minValue(1)->maxValue(10_000_000)
                            ->suffix('Kč')
                            ->hidden(fn (ProcessedTransaction $record): bool => $record->isInCrowns()),
                    ])
                    ->action(function (ProcessedTransaction $record, array $data, BookingPayments $payments): void {
                        $payments->assign($record, Booking::findOrFail($data['booking_id']), isset($data['crowns']) ? (int) $data['crowns'] : null);
                        Notification::make()->success()->title('Platba je připsaná k rezervaci')->send();
                    }),

                Action::make('ignore')
                    ->label('Nesouvisí')
                    ->icon('heroicon-o-x-mark')
                    ->color('gray')
                    ->visible(fn (ProcessedTransaction $record): bool => $record->status === ProcessedTransaction::UNMATCHED)
                    ->requiresConfirmation()
                    ->modalDescription('Platba nepatří k žádné rezervaci, například dar, nebo už je vrácená.')
                    ->action(fn (ProcessedTransaction $record) => $record->update(['status' => ProcessedTransaction::SKIPPED])),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->striped();
    }

    private static function describe(Booking $booking): string
    {
        return "č. {$booking->id}: {$booking->customer_name}, {$booking->start_date->format('j. n. Y')}, "
            .Booking::STATUS_LABELS[$booking->status].', VS '.$booking->variable_symbol;
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = ProcessedTransaction::where('status', ProcessedTransaction::UNMATCHED)->count();

        return $waiting ? (string) $waiting : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Platby čekající na přiřazení';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProcessedTransactions::route('/'),
        ];
    }
}
