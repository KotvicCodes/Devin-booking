<?php

namespace App\Mail;

class BookingCancelled extends BookingMail
{
    protected function title(): string
    {
        return 'Vaše rezervace chaty Děvín byla zrušena';
    }

    protected function template(): string
    {
        return 'emails.booking-cancelled';
    }
}
