<?php

namespace App\Mail;

class PaymentWarning extends BookingMail
{
    protected function title(): string
    {
        return 'Připomenutí platby za rezervaci chaty Děvín';
    }

    protected function template(): string
    {
        return 'emails.payment-warning';
    }
}
