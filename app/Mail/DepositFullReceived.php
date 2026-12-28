<?php

namespace App\Mail;

class DepositFullReceived extends BookingMail
{
    protected function title(): string
    {
        return 'Záloha přijata - potvrzení rezervace chaty Děvín';
    }

    protected function template(): string
    {
        return 'emails.deposit-full-received';
    }
}
