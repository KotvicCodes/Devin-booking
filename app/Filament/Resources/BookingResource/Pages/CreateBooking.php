<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBooking extends CreateRecord
{
    use WarnsAboutOverbooking;

    protected static string $resource = BookingResource::class;

    protected function afterCreate(): void
    {
        $this->warnAboutOverbooking($this->record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
