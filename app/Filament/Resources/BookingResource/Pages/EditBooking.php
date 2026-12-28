<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Livewire\Attributes\Locked;

class EditBooking extends EditRecord
{
    use WarnsAboutOverbooking;

    protected static string $resource = BookingResource::class;

    /**
     * State of the database row the form was filled from. Livewire reloads $record on every
     * request, so the record itself cannot tell that somebody changed the booking meanwhile.
     */
    #[Locked]
    public string $filledFrom = '';

    public function getTitle(): string
    {
        return 'Rezervace: '.$this->record->customer_name;
    }

    protected function getHeaderActions(): array
    {
        return [
            BookingResource::recordPaymentAction()->after(fn () => $this->fillForm()),
            DeleteAction::make(),
        ];
    }

    protected function afterFill(): void
    {
        $this->filledFrom = $this->fingerprint();
    }

    // Without this, a form opened before a payment arrived would overwrite it with the old amount.
    protected function beforeSave(): void
    {
        if ($this->fingerprint() === $this->filledFrom) {
            return;
        }

        $this->record->refresh();
        $this->fillForm();

        Notification::make()
            ->warning()
            ->title('Rezervace se mezitím změnila')
            ->body('Upravil ji někdo jiný nebo přišla platba. Formulář teď ukazuje aktuální údaje, zapište prosím své změny znovu.')
            ->persistent()
            ->send();

        $this->halt();
    }

    protected function afterSave(): void
    {
        $this->warnAboutOverbooking($this->record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    private function fingerprint(): string
    {
        return sha1((string) json_encode(Booking::query()->toBase()->find($this->record->getKey())));
    }
}
