<?php

namespace App\Mail;

class BookingUpdated extends BookingMail
{
    protected function title(): string
    {
        return 'Změna ve Vaší rezervaci chaty Děvín';
    }

    protected function template(): string
    {
        return 'emails.booking-updated';
    }
}
