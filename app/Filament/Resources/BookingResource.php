<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BookingResource\Pages;
use App\Models\Booking;
use App\Services\BookingPayments;
use App\Settings\GeneralSettings;
use App\Support\Czech;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BookingResource extends Resource
{
    protected static ?string $model = Booking::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-home-modern';

    // Sets the plural and singular names for the resource in the navigation menu
    protected static ?string $modelLabel = 'Rezervace';

    protected static ?string $pluralModelLabel = 'Rezervace';

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                // Customer contact details
                Section::make('Informace o hostovi')
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('customer_name')
                            ->label('Jméno a příjmení')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('customer_email')
                            ->label('E-mailová adresa')
                            ->email()
                            ->rule('email:filter') // the same check as on the public form
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, Set $set) {
                                if (empty($state)) {
                                    $set('send_confirmation_email', false);
                                    $set('enforce_payment_deadline', false);
                                }
                            }),

                        TextInput::make('customer_phone')
                            ->label('Telefonní číslo')
                            ->maxLength(255),

                        Toggle::make('show_name_publicly')
                            ->label('Zobrazit jméno ve veřejném kalendáři')
                            ->helperText('Zapněte jen se souhlasem hosta. Jinak se na webu ukáže „Obsazeno“.')
                            ->columnSpanFull()
                            ->default(false),
                    ])->columns(3),

                // Core scheduling and current state of the reservation
                Section::make('Termín a stav rezervace')
                    ->columnSpanFull()
                    ->schema([
                        DatePicker::make('start_date')
                            ->label('Datum příjezdu')
                            ->required()
                            ->native(false)
                            ->displayFormat('d.m.Y')
                            ->live(onBlur: true),

                        // Guests are counted and charged per night, so there must be at least one
                        DatePicker::make('end_date')
                            ->label('Datum odjezdu')
                            ->required()
                            ->native(false)
                            ->displayFormat('d.m.Y')
                            ->after('start_date')
                            ->minDate(fn (Get $get) => filled($get('start_date')) ? Carbon::parse($get('start_date'))->addDay() : null)
                            ->maxDate(fn (Get $get) => filled($get('start_date')) ? Carbon::parse($get('start_date'))->addYear() : null)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, Set $set) {
                                if (! empty($state) && Carbon::parse($state)->endOfDay()->isPast()) {
                                    $set('send_confirmation_email', false);
                                    $set('enforce_payment_deadline', false);
                                }
                            }),

                        Forms\Components\Select::make('status')
                            ->label('Stav')
                            ->options(Booking::STATUS_LABELS)
                            ->required()
                            ->selectablePlaceholder(false)
                            ->helperText('Po zaplacení zálohy se změní sám.')
                            ->default(Booking::PENDING),
                    ])->columns(3),

                // Manages the specific guest metrics required for capacity and pricing calculations
                Section::make('Rozpis hostů')
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('graduate_count')
                            ->label('Absolventi')
                            ->integer()
                            ->default(0)
                            ->minValue(0)
                            ->maxValue(500),

                        TextInput::make('student_count')
                            ->label('Studenti')
                            ->integer()
                            ->default(0)
                            ->minValue(0)
                            ->maxValue(500),

                        TextInput::make('child_count')
                            ->label('Děti')
                            ->integer()
                            ->default(0)
                            ->minValue(0)
                            ->maxValue(500),

                        TextInput::make('external_count')
                            ->label('Externisté')
                            ->integer()
                            ->default(0)
                            ->minValue(0)
                            ->maxValue(500),
                        TextInput::make('dog_count')
                            ->label('Psi')
                            ->integer()
                            ->default(0)
                            ->minValue(0)
                            ->maxValue(500),
                        Toggle::make('reserve_whole')
                            ->label('Rezervovat celou chatu')
                            ->helperText('Zabrání dalším hostům v rezervaci překrývajících se termínů bez ohledu na volnou kapacitu lůžek.')
                            ->default(false),
                    ])->columns(6),

                // Secures the financial identifiers and internal communication
                Section::make('Finance')
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('total_price')
                            ->label('Celková cena')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(10_000_000)
                            ->suffix('Kč')
                            ->placeholder('Vypočítáno automaticky')
                            ->nullable()
                            ->helperText('Prázdné pole = výpočet podle ceníku. Zadaná částka má přednost.')
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, $state) {
                                // The model changes the status when the booking is saved. Changing it here
                                // would leave the booking paid when the admin corrects the price before saving.
                                if (($state === '0' || $state === 0) && $get('status') !== Booking::CANCELLED) {
                                    Notification::make()
                                        ->title('Bezplatná rezervace')
                                        ->body('Cena byla nastavena na 0 Kč. Tato rezervace bude automaticky označena jako "Záloha zaplacena" a nebude u ní sledována splatnost.')
                                        ->warning()
                                        ->persistent()
                                        ->send();
                                }
                            }),

                        TextInput::make('deposit_amount')
                            ->label('Výše zálohy v Kč')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(10_000_000)
                            ->suffix('Kč')
                            ->nullable()
                            ->placeholder('Generováno automaticky')
                            ->helperText(function () {
                                $settings = app(GeneralSettings::class);
                                $percentage = $settings->deposit_percentage ?? 0;

                                return new HtmlString("Ponechte prázdné pro automatický výpočet při uložení rezervace<br>(<strong>{$percentage}%</strong> z celkové ceny).");
                            }),

                        TextInput::make('paid_amount')
                            ->label('Přijatá částka')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(10_000_000)
                            ->suffix('Kč')
                            ->default(0)
                            ->helperText('Celkem přijato. Novou platbu zapište raději tlačítkem „Zapsat platbu“.'),

                        TextInput::make('variable_symbol')
                            ->label('Variabilní symbol')
                            ->nullable()
                            ->unique(ignoreRecord: true)
                            ->regex('/^[1-9]\d{0,9}$/')
                            ->validationMessages(['regex' => 'Variabilní symbol má nejvýš 10 číslic a nezačíná nulou.'])
                            ->placeholder('Generováno automaticky')
                            ->helperText('Ponechte prázdné pro automatické vygenerování při uložení rezervace.'),
                    ])->columns(4),

                Section::make('Poznámky')
                    ->columnSpanFull()
                    ->schema([
                        // Textareas span the full width of the section to allow for longer paragraphs
                        Textarea::make('admin_notes')
                            ->label('Interní poznámky administrátora')
                            ->maxLength(10_000)
                            ->columnSpanFull(),

                        Textarea::make('customer_notes')
                            ->label('Poznámky hosta')
                            ->maxLength(10_000)
                            ->columnSpanFull(),
                    ]),

                // Controls the automated communication settings for this booking, allowing administrators to disable emails or payment enforcement on a per-booking basis
                Section::make('Komunikace a automatizace')
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('send_confirmation_email')
                            ->label('Odeslat e-mail při uložení/úpravě')
                            ->helperText(function (Get $get) {
                                if (! empty($get('end_date')) && Carbon::parse($get('end_date'))->endOfDay()->isPast()) {
                                    return new HtmlString('<span style="color: #dc2626;">U historických rezervací nelze odesílat notifikace.</span>');
                                } elseif (empty($get('customer_email'))) {
                                    return new HtmlString('<span style="color: #dc2626;">Zadejte e-mail hosta pro možnost odesílat notifikace.</span>');
                                }

                                return 'Okamžitě odešle e-mail hostovi při vytvoření nebo úpravě této rezervace.';
                            })
                            ->default(false)
                            ->disabled(fn (Get $get): bool => empty($get('customer_email')) || (! empty($get('end_date')) && Carbon::parse($get('end_date'))->endOfDay()->isPast()))
                            ->dehydrated(),

                        Toggle::make('enforce_payment_deadline')
                            ->label('Vymáhat automatické termíny plateb')
                            ->helperText(function (Get $get) {
                                if (! empty($get('end_date')) && Carbon::parse($get('end_date'))->endOfDay()->isPast()) {
                                    return new HtmlString('<span style="color: #dc2626;">U historických rezervací nelze vymáhat platby.</span>');
                                } elseif (empty($get('customer_email'))) {
                                    return new HtmlString('<span style="color: #dc2626;">Zadejte e-mail hosta pro možnost vymáhat termíny plateb.</span>');
                                }

                                return 'Automaticky odesílá upozornění na platbu a zruší rezervaci při nezaplacení.';
                            })
                            ->default(false)
                            ->disabled(fn (Get $get): bool => empty($get('customer_email')) || (filled($get('total_price')) && (int) $get('total_price') === 0) || (! empty($get('end_date')) && Carbon::parse($get('end_date'))->endOfDay()->isPast()))
                            ->dehydrated(),

                        DatePicker::make('payment_due_at')
                            ->label('Záloha splatná do')
                            ->native(false)
                            ->displayFormat('d.m.Y')
                            ->helperText('Prázdné pole = podle Obecného nastavení. Nezaplacená rezervace se zruší následující den v poledne, pokud pobyt ještě nezačal. Změnou datumu hostovi lhůtu prodloužíte, nejvýš do dne příjezdu.'),
                    ])->columns(1),
                Section::make('Historie')
                    ->columnSpanFull()
                    ->hiddenOn('create')
                    ->schema([
                        TextEntry::make('created_at')->label('Vytvořeno')->dateTime('j. n. Y H:i'),
                        TextEntry::make('updated_at')->label('Naposledy upraveno')->dateTime('j. n. Y H:i'),
                        TextEntry::make('last_warning_at')->label('Poslední upomínka')->dateTime('j. n. Y H:i')->placeholder('Žádná'),
                        TextEntry::make('consented_at')->label('Souhlas s podmínkami')->dateTime('j. n. Y H:i')->placeholder('Zadáno správcem'),
                    ])->columns(4),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Displays the start date formatted to a standard European layout
                TextColumn::make('start_date')
                    ->label('Příjezd')
                    ->date('d.m.Y')
                    ->sortable(),

                // Displays the end date formatted to a standard European layout
                TextColumn::make('end_date')
                    ->label('Odjezd')
                    ->date('d.m.Y')
                    ->sortable(),

                // Displays the customer's name and makes the column searchable via the top right search bar
                TextColumn::make('customer_name')
                    ->label('Host')
                    ->searchable()
                    ->sortable(),

                // Displays the current payment or approval status using visual color indicators
                TextColumn::make('status')
                    ->label('Stav')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Booking::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        Booking::PENDING => 'warning',
                        Booking::DEPOSIT_PAID => 'success',
                        default => 'danger',
                    })
                    ->description(fn (Booking $record): ?string => $record->remainingDeposit() > 0 && $record->enforce_payment_deadline
                        ? 'splatné '.$record->payment_due_at?->format('j. n. Y') : null),

                TextColumn::make('guests')
                    ->label('Hosté')
                    ->state(fn (Booking $record): string => $record->reserve_whole ? "{$record->guestCount()} (celá chata)" : (string) $record->guestCount()),

                // Displays the customer's email address
                TextColumn::make('customer_email')
                    ->label('E-mail')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('customer_phone')
                    ->label('Telefon')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('variable_symbol')
                    ->label('VS')
                    ->searchable()
                    ->copyable()
                    ->toggleable(),

                // Displays the total price paid with a currency suffix
                TextColumn::make('paid_amount')
                    ->label('Zaplaceno')
                    ->numeric()
                    ->sortable()
                    ->suffix(' Kč'),

                // Displays the total price with a currency suffix
                TextColumn::make('total_price')
                    ->label('Celková cena')
                    ->numeric()
                    ->sortable()
                    ->suffix(' Kč'),

                // Displays a truncated preview of the customer notes, hiding the column by default
                TextColumn::make('customer_notes')
                    ->label('Poznámky hosta')
                    ->limit(30)
                    ->tooltip(fn ($state) => $state)
                    ->toggleable(isToggledHiddenByDefault: true),

                // Displays a truncated preview of the admin notes, hiding the column by default to save screen space
                TextColumn::make('admin_notes')
                    ->label('Interní poznámky')
                    ->limit(30)
                    ->tooltip(fn ($state) => $state)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                Action::make('export_csv')
                    ->label('Exportovat CSV')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(fn () => static::exportCsv()),
            ])
            ->filters([
                // Allows administrators to filter the table by booking status using a dropdown
                SelectFilter::make('status')
                    ->label('Stav')
                    ->options(Booking::STATUS_LABELS),

                Filter::make('upcoming')
                    ->label('Jen probíhající a budoucí')
                    ->query(fn (Builder $query) => $query->where('end_date', '>=', today()))
                    ->default(),
            ])
            ->defaultSort('start_date')
            ->recordUrl(fn (Booking $record): string => static::getUrl(static::canEdit($record) ? 'edit' : 'view', ['record' => $record]))
            ->recordActions([
                static::recordPaymentAction()->iconButton(),
                ViewAction::make()->hidden(fn (Booking $record): bool => static::canEdit($record)),
                EditAction::make(),
            ])
            ->toolbarActions([
                // Allows administrators to delete multiple records simultaneously using the checkboxes
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** Adds one payment (cash, or a bank without an import) and lets the model and observer do the rest. */
    public static function recordPaymentAction(): Action
    {
        return Action::make('recordPayment')
            ->label('Zapsat platbu')
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->visible(fn (Booking $record): bool => static::canEdit($record) && $record->remainingPrice() > 0)
            ->modalDescription(fn (Booking $record): string => 'Zaplaceno '.Czech::money($record->paid_amount).' z '.Czech::money($record->total_price)
                .($record->remainingDeposit() > 0 ? ', do zálohy chybí '.Czech::money($record->remainingDeposit()) : '')
                .'. Platby stažené z banky sem znovu nezapisujte.')
            ->schema([
                TextInput::make('amount')
                    ->label('Přijatá částka')
                    ->integer()->required()->minValue(1)->maxValue(10_000_000)
                    ->suffix('Kč')
                    ->default(fn (Booking $record): int => $record->remainingDeposit() ?: $record->remainingPrice()),
                DatePicker::make('paid_on')
                    ->label('Datum platby')
                    ->required()->default(today())->maxDate(today()),
            ])
            ->modalSubmitActionLabel('Zapsat')
            ->action(function (Booking $record, array $data, BookingPayments $payments): void {
                $booking = $payments->creditManually($record, (int) $data['amount'], Carbon::parse($data['paid_on']));
                $record->refresh();

                Notification::make()->success()->title('Platba zapsána')
                    ->body('Zaplaceno '.Czech::money($booking->paid_amount).', stav: '.Booking::STATUS_LABELS[$booking->status].'.')
                    ->send();
            });
    }

    protected static function exportCsv(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\u{FEFF}"); // lets Excel recognise UTF-8

            // Text starting with these characters would run as a formula in a spreadsheet.
            $text = fn (?string $value): string => preg_match('/^[=+\-@\t\r]/', (string) $value) ? "'{$value}" : (string) $value;
            $write = fn (array $row) => fputcsv($handle, $row, separator: ';', escape: '');

            $write([
                'ID', 'Jméno', 'E-mail', 'Telefon', 'Příjezd', 'Odjezd', 'Stav', 'Absolventi', 'Studenti', 'Děti', 'Externisté', 'Psi',
                'Celá chata', 'Cena', 'Záloha', 'Zaplaceno', 'Variabilní symbol', 'Vytvořeno',
            ]);

            foreach (Booking::query()->orderBy('start_date')->cursor() as $booking) {
                $write([
                    $booking->id,
                    $text($booking->customer_name),
                    $text($booking->customer_email),
                    $text($booking->customer_phone),
                    $booking->start_date->toDateString(),
                    $booking->end_date->toDateString(),
                    Booking::STATUS_LABELS[$booking->status] ?? $booking->status,
                    $booking->graduate_count,
                    $booking->student_count,
                    $booking->child_count,
                    $booking->external_count,
                    $booking->dog_count,
                    $booking->reserve_whole ? 'ano' : 'ne',
                    $booking->total_price,
                    $booking->deposit_amount,
                    $booking->paid_amount,
                    $booking->variable_symbol,
                    $booking->created_at->toDateTimeString(),
                ]);
            }

            fclose($handle);
        }, 'rezervace-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBookings::route('/'),
            'create' => Pages\CreateBooking::route('/create'),
            'view' => Pages\ViewBooking::route('/{record}'),
            'edit' => Pages\EditBooking::route('/{record}/edit'),
        ];
    }
}
