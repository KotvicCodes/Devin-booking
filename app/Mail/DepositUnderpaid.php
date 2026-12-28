<?php

namespace App\Mail;

class DepositUnderpaid extends BookingMail
{
    protected function title(): string
    {
        return 'Nedoplatek zálohy - rezervace chaty Děvín';
    }

    protected function template(): string
    {
        return 'emails.deposit-underpaid';
    }
}
