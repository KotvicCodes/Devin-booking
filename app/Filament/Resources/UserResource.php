<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Password;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user';

    protected static string|\UnitEnum|null $navigationGroup = 'Správa';

    // Sets the plural and singular names for the resource in the navigation menu
    protected static ?string $modelLabel = 'Administrátor';

    protected static ?string $pluralModelLabel = 'Administrátoři';

    protected static ?string $navigationLabel = 'Správa administrátorů';

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->label('Jméno')
                    ->required()
                    ->maxLength(255),

                TextInput::make('email')
                    ->label('E-mail')
                    ->email()
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->maxLength(255),

                TextInput::make('password')
                    ->label('Heslo')
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->rule(Password::default())
                    ->helperText(fn (string $operation): string => $operation === 'edit' ? 'Ponechte prázdné, pokud se heslo nemění.' : 'Alespoň 12 znaků.')
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrated(fn ($state) => filled($state))
                    ->maxLength(255),

                Section::make('Systémová oprávnění')
                    ->columnSpanFull()
                    ->description('Co smí tento správce v administraci dělat.')
                    ->schema([
                        Toggle::make('is_super_admin')
                            ->label('Super administrátor')
                            ->helperText('Neomezený přístup ke všem funkcím systému.')
                            // Only an existing super admin may see or grant the super-admin flag.
                            // The value is also enforced server-side in CreateUser/EditUser so a
                            // crafted request cannot bypass this UI guard.
                            ->visible(fn (): bool => (bool) (auth()->user()?->is_super_admin))
                            // Nobody removes their own flag, so at least one super admin always remains.
                            ->disabled(fn (?User $record): bool => (bool) $record?->is(auth()->user()))
                            ->columnSpanFull(),

                        Toggle::make('can_manage_users')
                            ->label('Může spravovat uživatele'),

                        Toggle::make('can_view_bookings')
                            ->label('Může zobrazit rezervace'),

                        Toggle::make('can_edit_bookings')
                            ->label('Může upravovat rezervace'),

                        Toggle::make('can_manage_financials')
                            ->label('Může spravovat finance'),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Jméno')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('E-mail')
                    ->sortable()
                    ->searchable(),
                IconColumn::make('is_super_admin')
                    ->boolean()
                    ->label('Super administrátor'),
                IconColumn::make('can_manage_users')
                    ->boolean()
                    ->label('Správa uživatelů'),
                IconColumn::make('can_view_bookings')
                    ->boolean()
                    ->label('Zobrazení rezervací'),
                IconColumn::make('can_edit_bookings')
                    ->boolean()
                    ->label('Úprava rezervací'),
                IconColumn::make('can_manage_financials')
                    ->boolean()
                    ->label('Správa financí'),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(function (User $record): bool {
                        $user = auth()->user();

                        if (! $user) {
                            return false;
                        }

                        if ($record->is_super_admin && ! $user->is_super_admin) {
                            return false;
                        }

                        return true;
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
