<?php

namespace App\Filament\Pages;

// Aliases the Spatie settings class to prevent a naming collision with the Filament page class
use App\Settings\GeneralSettings as BlueprintSettings;
use App\Support\BankAccount;
use Closure;
use Filament\Forms;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

// The class name must exactly match the file name (GeneralSettings.php) for Laravel's autoloader to find it
class GeneralSettings extends SettingsPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'Obecné nastavení';

    protected static ?string $title = 'Obecné nastavení';

    protected static string|\UnitEnum|null $navigationGroup = 'Správa';

    protected static ?int $navigationSort = 100;

    // Binds the visual form directly to the aliased Spatie blueprint class
    protected static string $settings = BlueprintSettings::class;

    // Evaluates access permissions before rendering the page or placing the link in the sidebar
    public static function canAccess(): bool
    {
        return auth()->check();
    }

    // Constructs the form layout and defines the input fields for the settings page
    public function form(Schema $form): Schema
    {
        $readOnly = ! $this->canEdit();

        return $form
            ->schema([
                Section::make('Cenové úrovně')
                    ->columnSpanFull()
                    ->schema([
                        Forms\Components\TextInput::make('graduate_price')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000)
                            ->required()
                            ->suffix('Kč')
                            ->label('Cena absolvent')
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('student_price')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000)
                            ->required()
                            ->suffix('Kč')
                            ->label('Cena student')
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('child_price')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000)
                            ->required()
                            ->suffix('Kč')
                            ->label('Cena dítě')
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('external_price')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000)
                            ->required()
                            ->suffix('Kč')
                            ->label('Cena externista')
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('dog_price')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000)
                            ->required()
                            ->suffix('Kč')
                            ->label('Cena pes')
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('wood_price')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000)
                            ->required()
                            ->suffix('Kč')
                            ->label('Cena dřevo')
                            ->disabled($readOnly),

                    ])->columns(6),

                Section::make('Bankovní údaje')
                    ->columnSpanFull()
                    ->schema([
                        Forms\Components\TextInput::make('bank_account_number')
                            ->required()
                            ->label('Číslo účtu')
                            ->placeholder('19-2000145399')
                            ->helperText('Bez kódu banky. Kontroluje se platnost čísla, aby platby nechodily na cizí účet.')
                            ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                                if (! BankAccount::isValidNumber((string) $value)) {
                                    $fail('Tohle není platné číslo českého účtu. Zkontrolujte překlepy.');
                                }
                            })
                            ->columnSpan(2)
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('bank_code')
                            ->required()
                            ->label('Kód banky')
                            ->regex('/^\d{4}$/')
                            ->validationMessages(['regex' => 'Kód banky má čtyři číslice.'])
                            ->prefix('/')
                            ->disabled($readOnly),
                    ])->columns(3),
                Section::make('Obecné')
                    ->columnSpanFull()
                    ->schema([
                        Forms\Components\TextInput::make('bed_capacity')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(1000)
                            ->required()
                            ->suffix('lůžek')
                            ->label('Kapacita')
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('pending_window')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(365)
                            ->helperText('Platí pro nové rezervace. Lhůta už vytvořených rezervací se nezmění.')
                            ->required()
                            ->suffix('dní')
                            ->label('Lhůta na zaplacení zálohy')
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('deposit_percentage')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100)
                            ->helperText('0 % = rezervace se potvrdí hned, bez zálohy.')
                            ->suffix('%')
                            ->required()
                            ->label('Záloha z ceny')
                            ->disabled($readOnly),
                    ])->columns(3),
                Section::make('Kontakt a dokumenty')
                    ->description('Zobrazí se hostům na webu a v e-mailech. Prázdná pole se vynechají.')
                    ->columnSpanFull()
                    ->schema([
                        Forms\Components\TextInput::make('contact_email')
                            ->label('Kontaktní e-mail')
                            ->helperText('Sem chodí i odpovědi hostů na automatické e-maily.')
                            ->email()
                            ->rule('email:filter')
                            ->maxLength(255)
                            ->dehydrateStateUsing(fn (?string $state): string => (string) $state)
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('contact_phone')
                            ->label('Kontaktní telefon')
                            ->maxLength(50)
                            ->dehydrateStateUsing(fn (?string $state): string => (string) $state)
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('house_rules_url')
                            ->label('Odkaz na podmínky ubytování')
                            ->url()
                            ->maxLength(500)
                            ->dehydrateStateUsing(fn (?string $state): string => (string) $state)
                            ->disabled($readOnly),

                        Forms\Components\TextInput::make('privacy_policy_url')
                            ->label('Odkaz na zásady ochrany osobních údajů')
                            ->url()
                            ->maxLength(500)
                            ->dehydrateStateUsing(fn (?string $state): string => (string) $state)
                            ->disabled($readOnly),
                    ])->columns(2),
            ]);
    }

    public function canEdit(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->is_super_admin || $user?->can_manage_financials);
    }
}
