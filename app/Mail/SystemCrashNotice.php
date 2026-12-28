<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SystemCrashNotice extends Mailable
{
    use Queueable;

    public function __construct(
        public string $errorClass,
        public string $location,
        public string $source,
        public ?string $action = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "[Děvín Booking] Chyba systému: {$this->source}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.system.crash_notice');
    }
}
