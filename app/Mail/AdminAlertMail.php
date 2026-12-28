<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class AdminAlertMail extends Mailable
{
    use Queueable, RetriesDelivery;

    /** @param list<string> $lines */
    public function __construct(public string $title, public array $lines) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "[Děvín Booking] {$this->title}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.system.admin-alert');
    }
}
