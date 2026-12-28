<?php

namespace App\Mail;

class BookingCancelledNotPaid extends BookingMail
{
    protected function title(): string
    {
        return 'Zrušení rezervace z důvodu nezaplacení';
    }

    protected function template(): string
    {
        return 'emails.booking-cancelled-not-paid';
    }
}
