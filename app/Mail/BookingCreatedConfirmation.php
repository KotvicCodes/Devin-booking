<?php

namespace App\Mail;

use App\Models\Booking;

class BookingCreatedConfirmation extends BookingMail
{
    protected function title(): string
    {
        return $this->booking->status === Booking::PENDING
            ? 'Rezervace chaty Děvín přijata - pokyny k platbě'
            : 'Potvrzení rezervace chaty Děvín';
    }

    protected function template(): string
    {
        return 'emails.booking-created-confirmation';
    }
}
